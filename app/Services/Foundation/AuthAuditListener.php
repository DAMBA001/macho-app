<?php

namespace App\Services\Foundation;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;

class AuthAuditListener
{
    public function __construct(
        private readonly AuditLogger $logger,
        private readonly TenantContext $tenant,
    ) {}

    public function login(Login $event): void
    {
        $this->record('auth.login', $event->user, ['remember' => $event->remember]);
    }

    public function logout(Logout $event): void
    {
        $this->record('auth.logout', $event->user);
    }

    public function registered(Registered $event): void
    {
        $this->record('account.registered', $event->user);
    }

    public function passwordReset(PasswordReset $event): void
    {
        $this->record('password.reset', $event->user);
    }

    public function verified(Verified $event): void
    {
        $this->record('auth.email_verified', $event->user);
    }

    private function record(string $action, mixed $user, array $context = []): void
    {
        if (! $user instanceof User || $user->account_id === null) {
            return;
        }

        $this->tenant->runAs((int) $user->account_id, fn () => $this->logger->record(
            $action, $user, [], [], ['email' => $user->email, ...$context], AuditSource::User
        ));
    }
}
