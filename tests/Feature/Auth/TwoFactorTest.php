<?php

namespace Tests\Feature\Auth;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Security\QrCode;
use App\Services\Security\Totp;
use App\Services\Security\TwoFactorService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_totp_matches_the_rfc_6238_test_vector(): void
    {
        $totp = new Totp;
        // "12345678901234567890" in base32; RFC 6238 gives 94287082 at T=59.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

        $this->assertSame('287082', $totp->code($secret, $totp->step(59)));
        $this->assertSame('081804', $totp->code($secret, $totp->step(1111111109)));
        $this->assertSame(32, strlen($totp->generateSecret()));
    }

    public function test_qr_code_renders_as_svg(): void
    {
        $svg = (new QrCode)->svg('otpauth://totp/Test:user@example.com?secret=ABCDEF');

        $this->assertStringStartsWith('<svg', $svg);
    }

    public function test_user_can_set_up_two_factor_authentication(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post(route('two-factor.store'))->assertRedirect(route('two-factor.show'));
        $user->refresh();
        $this->assertNotNull($user->two_factor_secret);
        $this->assertFalse($user->hasTwoFactorEnabled());
        $this->assertNotSame($user->two_factor_secret, $user->getRawOriginal('two_factor_secret'));

        $this->get(route('two-factor.show'))->assertOk()->assertSee('Setup key')->assertSee('<svg', false);

        $this->post(route('two-factor.confirm'), ['code' => 'abcdef'])->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());

        $response = $this->post(route('two-factor.confirm'), ['code' => $this->code($user)]);
        $response->assertRedirect(route('two-factor.show'));

        $user->refresh();
        $this->assertTrue($user->hasTwoFactorEnabled());

        $codes = json_decode(Crypt::decryptString(session('two_factor.recovery_codes')), true);
        $this->assertCount(8, $codes);
        $this->assertNotContains($codes[0], $user->two_factor_recovery_codes);

        $this->get(route('two-factor.show'))->assertSee($codes[0]);
        $this->get(route('two-factor.show'))->assertDontSee($codes[0]);

        $this->assertTrue($this->audited('auth.two_factor_enabled'));
    }

    public function test_login_requires_a_valid_code(): void
    {
        [$user] = $this->enabledUser();

        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => 'on'])
            ->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));

        $this->get(route('two-factor.challenge'))->assertOk();
        $this->post(route('two-factor.challenge'), ['code' => $this->wrongCode($user)])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->travel(31)->seconds();
        $this->post(route('two-factor.challenge'), ['code' => $this->code($user)])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_a_code_cannot_be_reused(): void
    {
        [$user] = $this->enabledUser();
        $service = app(TwoFactorService::class);

        $this->travel(31)->seconds();
        $code = $this->code($user);

        $this->assertTrue($service->verifyCode($user, $code));
        $this->assertFalse($service->verifyCode($user, $code));
    }

    public function test_recovery_codes_work_once(): void
    {
        [$user, $codes] = $this->enabledUser();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post(route('two-factor.challenge'), ['recovery_code' => strtoupper($codes[0])])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->assertCount(7, $user->fresh()->two_factor_recovery_codes);
        $this->assertTrue($this->audited('auth.recovery_code_used'));

        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post(route('two-factor.challenge'), ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_repeated_failures_lock_out_the_user(): void
    {
        [$user] = $this->enabledUser();
        $this->travel(31)->seconds();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        for ($i = 0; $i < 4; $i++) {
            $this->post(route('two-factor.challenge'), ['code' => $this->wrongCode($user)])->assertSessionHasErrors('code');
        }
        $this->post(route('two-factor.challenge'), ['code' => $this->wrongCode($user)])
            ->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertTrue($this->audited('auth.two_factor_locked'));

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post(route('two-factor.challenge'), ['code' => $this->code($user)])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->travel(16)->minutes();
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post(route('two-factor.challenge'), ['code' => $this->code($user)]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_challenge_expires_and_can_be_cancelled(): void
    {
        [$user] = $this->enabledUser();

        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->travel(11)->minutes();
        $this->post(route('two-factor.challenge'), ['code' => $this->code($user)])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->delete(route('two-factor.challenge.cancel'))->assertRedirect(route('login'));
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    }

    public function test_user_can_regenerate_codes_and_turn_off_two_factor(): void
    {
        [$user, $codes] = $this->enabledUser();

        $this->actingAs($user)->post(route('two-factor.recovery-codes'))->assertRedirect(route('two-factor.show'));
        $this->assertFalse(app(TwoFactorService::class)->useRecoveryCode($user->fresh(), $codes[0]));

        $this->delete(route('two-factor.destroy'))->assertRedirect(route('two-factor.show'));
        $user->refresh();
        $this->assertFalse($user->hasTwoFactorEnabled());
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertTrue($this->audited('auth.two_factor_disabled'));
    }

    public function test_managing_two_factor_requires_password_confirmation(): void
    {
        [$user] = $this->enabledUser();

        $this->actingAs($user)->withoutPasswordConfirmation()
            ->delete(route('two-factor.destroy'))
            ->assertRedirect(route('password.confirm'));
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_unconfirmed_setup_does_not_block_login(): void
    {
        $user = $this->user();
        app(TwoFactorService::class)->begin($user);

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($user);
    }

    private function user(): User
    {
        $account = Account::create(['company_name' => 'Secure ISP', 'status' => 'trial']);

        return User::factory()->create(['account_id' => $account->id, 'role' => 'owner']);
    }

    private function enabledUser(): array
    {
        $user = $this->user();
        $service = app(TwoFactorService::class);
        $service->begin($user);
        $codes = $service->confirm($user, $this->code($user));

        return [$user->fresh(), $codes];
    }

    private function code(User $user): string
    {
        return app(Totp::class)->code($user->two_factor_secret);
    }

    private function wrongCode(User $user): string
    {
        $totp = app(Totp::class);
        for ($i = 0; ; $i++) {
            $code = str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            if ($totp->match($user->two_factor_secret, $code) === null) {
                return $code;
            }
        }
    }

    private function audited(string $action): bool
    {
        return app(TenantContext::class)->acrossAccounts(fn () => AuditLog::query()->where('action', $action)->exists());
    }
}
