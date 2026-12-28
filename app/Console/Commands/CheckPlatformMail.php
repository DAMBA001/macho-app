<?php

namespace App\Console\Commands;

use App\Services\Security\PlatformMail;
use Illuminate\Console\Command;
use Throwable;

class CheckPlatformMail extends Command
{
    protected $signature = 'macho:mail-check {--to= : Send a test email to this address}';

    protected $description = 'Check the platform email configuration and optionally send a test email';

    public function handle(PlatformMail $mail): int
    {
        $this->line('Mailer: '.config('mail.default'));
        $this->line('From: '.config('mail.from.name').' <'.config('mail.from.address').'>');

        $problems = $mail->problems();

        foreach ($problems as $problem) {
            $this->warn($problem);
        }

        if ($problems === []) {
            $this->info('Platform email configuration looks ready.');
        }

        if ($to = $this->option('to')) {
            if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $this->error('--to must be a valid email address.');

                return self::FAILURE;
            }

            try {
                $mail->sendTest($to);
            } catch (Throwable $exception) {
                $this->error('Test email failed: '.$exception->getMessage());

                return self::FAILURE;
            }

            $this->info("Test email handed to the mailer for {$to}.");
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
