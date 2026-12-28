<?php

namespace App\Services\Security;

use App\Models\User;
use App\Notifications\PlatformMailNotification;
use Closure;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * The platform's shared transactional email.
 */
class PlatformMail
{
    /**
     * Problems that would stop production email from being delivered.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        $mailer = (string) config('mail.default');
        $settings = config("mail.mailers.{$mailer}");

        if (! is_array($settings)) {
            return ["Mailer [{$mailer}] is not configured."];
        }

        $transport = $settings['transport'] ?? null;

        if (in_array($transport, ['log', 'array'], true)) {
            $problems[] = "MAIL_MAILER is [{$mailer}], so email is not delivered.";
        }

        if ($transport === 'smtp' && empty($settings['url'])) {
            $host = (string) ($settings['host'] ?? '');
            if ($host === '' || in_array($host, ['127.0.0.1', 'localhost'], true)) {
                $problems[] = 'MAIL_HOST must point to your email provider.';
            }
            if (empty($settings['username']) || empty($settings['password'])) {
                $problems[] = 'MAIL_USERNAME and MAIL_PASSWORD are required for SMTP.';
            }
        }

        $from = (string) config('mail.from.address');
        if (! filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/@(example\.(com|org|net)|.*\.example)$/i', $from)) {
            $problems[] = 'MAIL_FROM_ADDRESS must be a real address on your sending domain.';
        }

        return $problems;
    }

    public function message(string $subject): MailMessage
    {
        return (new MailMessage)->subject($subject);
    }

    /**
     * Send a message to any address through the platform mailer.
     */
    public function send(string $address, MailMessage $message): void
    {
        Notification::route('mail', $address)->notifyNow(new PlatformMailNotification($message));
    }

    /**
     * Run a delivery without failing the request. Returns whether it succeeded.
     */
    public function attempt(Closure $delivery): bool
    {
        try {
            $delivery();

            return true;
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return false;
        }
    }

    public function notifySecurityChange(User $user, string $subject, string $line, ?string $address = null): void
    {
        $message = $this->message($subject)
            ->greeting("Hello {$user->name},")
            ->line($line)
            ->line('If this was not you, reset your password and contact your account owner right away.');

        $this->attempt(fn () => $this->send($address ?? $user->email, $message));
    }

    public function sendTest(string $address): void
    {
        Mail::raw('This is a test message from '.config('app.name').'. Platform email is working.', function ($mail) use ($address) {
            $mail->to($address)->subject('Platform email test');
        });
    }
}
