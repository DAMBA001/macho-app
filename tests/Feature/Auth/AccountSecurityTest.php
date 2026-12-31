<?php

namespace Tests\Feature\Auth;

use App\Models\Account;
use App\Models\User;
use App\Notifications\PlatformMailNotification;
use App\Services\Security\PlatformMail;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_sends_a_verification_email_and_blocks_the_console(): void
    {
        Notification::fake();

        $this->post('/register', $this->registration());

        $user = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    }

    public function test_registration_survives_a_mail_outage(): void
    {
        $this->breakMail();

        $this->post('/register', $this->registration())->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.registered']);

        $this->from(route('verification.notice'))->post(route('verification.send'))
            ->assertSessionHas('status', 'verification-link-failed');
    }

    public function test_registration_is_throttled(): void
    {
        config(['security.registration.per_minute' => 2]);

        $this->post('/register', $this->registration(['email' => 'invalid']));
        $this->post('/register', $this->registration(['email' => 'invalid']));

        $this->from('/register')->post('/register', $this->registration())
            ->assertRedirect('/register')
            ->assertSessionHasErrors('email');
        $this->assertDatabaseMissing('users', ['email' => 'owner@example.com']);

        $this->postJson('/register', $this->registration())->assertStatus(429);
    }

    public function test_sensitive_actions_require_password_confirmation(): void
    {
        $user = $this->owner();
        $member = [
            'name' => 'Tech',
            'email' => 'tech@example.com',
            'role' => 'technician',
            'password' => 'password123',
        ];

        $this->actingAs($user)->withoutPasswordConfirmation()
            ->from(route('team.index'))
            ->post(route('team.store'), $member)
            ->assertRedirect(route('password.confirm'));
        $this->assertDatabaseMissing('users', ['email' => 'tech@example.com']);

        $this->post('/confirm-password', ['password' => 'password'])
            ->assertRedirect(route('team.index'))
            ->assertSessionHas('password_confirmed');

        $this->post(route('team.store'), $member)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'tech@example.com']);

        $this->travel(16)->minutes();
        $this->postJson(route('team.store'), $member)->assertStatus(423);
    }

    public function test_changing_email_requires_confirmation_and_reverification(): void
    {
        Notification::fake();
        $user = $this->owner();
        $old = $user->email;

        $this->actingAs($user)->withoutPasswordConfirmation()
            ->patch('/profile', ['name' => $user->name, 'email' => 'new@example.com'])
            ->assertRedirect(route('password.confirm'));
        $this->assertSame($old, $user->fresh()->email);

        $this->post('/confirm-password', ['password' => 'password']);
        $this->patch('/profile', ['name' => $user->name, 'email' => 'new@example.com'])->assertRedirect('/profile');

        $user->refresh();
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
        Notification::assertSentOnDemand(PlatformMailNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === $old);
    }

    public function test_demo_account_is_refused_in_production(): void
    {
        Artisan::call('macho:seed-demo');
        $demo = User::where('email', DemoDataSeeder::DEMO_EMAIL)->firstOrFail();
        $this->assertTrue($demo->hasVerifiedEmail());

        $this->app['env'] = 'production';

        $this->withoutMiddleware(PreventRequestForgery::class)
            ->post('/login', ['email' => DemoDataSeeder::DEMO_EMAIL, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to seed demo data in production.');
        (new DemoDataSeeder)->run();
    }

    public function test_inactive_users_cannot_sign_in(): void
    {
        $user = $this->owner();
        $user->forceFill(['is_active' => false])->save();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_platform_emails_are_rendered(): void
    {
        $user = $this->owner();

        $verify = (new VerifyEmail)->toMail($user);
        $this->assertStringContainsString('Verify your email', $verify->subject);
        $this->assertStringContainsString('verify-email/'.$user->id, $verify->actionUrl);

        $reset = (new ResetPassword('token-123'))->toMail($user);
        $this->assertStringContainsString('reset-password/token-123', $reset->actionUrl);
    }

    public function test_mail_check_reports_configuration_problems(): void
    {
        $this->artisan('macho:mail-check')->assertFailed();

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.provider.test',
            'mail.mailers.smtp.username' => 'user',
            'mail.mailers.smtp.password' => 'secret',
            'mail.from.address' => 'no-reply@isp.test',
        ]);

        $this->assertSame([], app(PlatformMail::class)->problems());
        $this->artisan('macho:mail-check')->assertSuccessful();

        Mail::fake();
        $this->artisan('macho:mail-check', ['--to' => 'ops@isp.test'])->assertSuccessful();
    }

    private function owner(): User
    {
        $account = Account::create(['company_name' => 'Secure ISP', 'status' => 'trial']);

        return User::factory()->create(['account_id' => $account->id, 'role' => 'owner']);
    }

    private function registration(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Owner',
            'company_name' => 'New ISP',
            'email' => 'owner@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ], $overrides);
    }

    private function breakMail(): void
    {
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('SMTP unavailable');
            }

            public function __toString(): string
            {
                return 'broken://';
            }
        });

        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
    }
}
