<?php

namespace Tests\Feature\Security;

use App\Models\Account;
use App\Models\User;
use App\Services\Staff\StaffSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountSessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $account = Account::query()->create(['company_name' => 'Secure ISP', 'status' => 'trial']);
        $this->user = User::factory()->create(['account_id' => $account->id, 'role' => 'owner']);
    }

    public function test_password_reset_ends_existing_sessions(): void
    {
        $this->signIn();
        $stolen = $this->app['session']->all();

        $this->forgetSession();
        $this->resetPassword();

        $this->resume($stolen);
        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_password_reset_deletes_stored_sessions(): void
    {
        config(['session.driver' => 'database']);
        $this->storedSession($this->user);
        $other = User::factory()->create(['account_id' => $this->user->account_id, 'role' => 'support']);
        $this->storedSession($other);

        $this->resetPassword();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_password_change_ends_other_sessions_and_keeps_the_current_one(): void
    {
        $this->signIn();
        $stolen = $this->app['session']->all();

        $this->changePassword();

        Auth::forgetGuards();
        $this->get(route('profile.edit'))->assertOk();
        $this->assertAuthenticatedAs($this->user);

        $this->resume($stolen);
        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_password_change_deletes_other_stored_sessions(): void
    {
        config(['session.driver' => 'database']);
        $stored = $this->storedSession($this->user);

        $this->actingAs($this->user);
        $this->changePassword();

        $this->assertFalse(DB::table('sessions')->where('id', $stored)->exists());
    }

    public function test_account_deletion_password_attempts_are_limited(): void
    {
        config(['security.account_deletion.max_attempts' => 3]);
        User::factory()->create(['account_id' => $this->user->account_id, 'role' => 'owner']);
        $this->actingAs($this->user);

        for ($i = 0; $i < 3; $i++) {
            $this->from('/profile')->delete('/profile', ['password' => 'wrong'])
                ->assertSessionHasErrorsIn('userDeletion', 'password');
        }

        $this->from('/profile')->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', 'password');
        $this->assertNotNull($this->user->fresh());

        $this->travel(16)->minutes();
        $this->delete('/profile', ['password' => 'password'])->assertRedirect('/');
        $this->assertNull($this->user->fresh());
    }

    public function test_web_responses_carry_security_headers(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'same-origin');

        $this->actingAs($this->user)->get(route('hotspot.preview'))
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $this->withoutPasswordConfirmation()->from(route('team.index'))->post(route('team.store'))
            ->assertRedirect(route('password.confirm'))
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    private function signIn(): void
    {
        $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($this->user);
        $this->assertIsArray($this->app['session']->get(StaffSessions::PASSWORD_KEY));
    }

    private function forgetSession(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
    }

    private function resume(array $session): void
    {
        $this->forgetSession();
        $this->withSession($session);
    }

    private function resetPassword(): void
    {
        $this->post(route('password.store'), [
            'token' => Password::broker()->createToken($this->user),
            'email' => $this->user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
    }

    private function changePassword(): void
    {
        $this->from(route('profile.edit'))->put(route('password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));
    }

    private function storedSession(User $user): string
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
        ]);

        return $id;
    }
}
