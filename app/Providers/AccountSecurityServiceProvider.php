<?php

namespace App\Providers;

use App\Services\Security\PlatformMail;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AccountSecurityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A mail outage must not stop the other Registered listeners, such as trial setup and audit.
        $this->app->bind(SendEmailVerificationNotification::class, fn ($app) => new class($app->make(PlatformMail::class)) extends SendEmailVerificationNotification
        {
            public function __construct(private readonly PlatformMail $mail) {}

            public function handle(Registered $event)
            {
                $this->mail->attempt(fn () => parent::handle($event));
            }
        });
    }

    public function boot(): void
    {
        RateLimiter::for('registration', function (Request $request) {
            $response = function (Request $request, array $headers) {
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Too many registration attempts.'], 429, $headers);
                }

                $minutes = max(1, (int) ceil(((int) ($headers['Retry-After'] ?? 60)) / 60));

                return back()
                    ->withInput($request->except(['password', 'password_confirmation']))
                    ->withErrors(['email' => "Too many sign-up attempts. Please try again in {$minutes} minute(s)."]);
            };

            return [
                Limit::perMinute(config('security.registration.per_minute'))->by('registration:minute:'.$request->ip())->response($response),
                Limit::perHour(config('security.registration.per_hour'))->by('registration:hour:'.$request->ip())->response($response),
            ];
        });

        VerifyEmail::toMailUsing(function ($notifiable, string $url) {
            $app = config('app.name');

            return $this->app->make(PlatformMail::class)
                ->message("Verify your email for {$app}")
                ->greeting('Hello '.($notifiable->name ?? 'there').',')
                ->line("Confirm this email address to finish setting up your {$app} account.")
                ->action('Verify email address', $url)
                ->line('This link expires in '.config('auth.verification.expire', 60).' minutes.')
                ->line('If you did not create an account, you can ignore this email.');
        });

        ResetPassword::toMailUsing(function ($notifiable, string $token) {
            $app = config('app.name');
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false));
            $expire = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return $this->app->make(PlatformMail::class)
                ->message("Reset your {$app} password")
                ->greeting('Hello '.($notifiable->name ?? 'there').',')
                ->line("We received a request to reset the password for your {$app} account.")
                ->action('Choose a new password', $url)
                ->line("This link expires in {$expire} minutes.")
                ->line('If you did not ask for a reset, you can ignore this email.');
        });
    }
}
