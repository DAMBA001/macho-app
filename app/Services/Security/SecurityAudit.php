<?php

namespace App\Services\Security;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Models\User;
use App\Tenancy\TenantContext;

class SecurityAudit
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    public function record(User $user, string $action, array $context = []): void
    {
        if ($user->account_id === null) {
            return;
        }

        $this->tenant->runAs((int) $user->account_id, fn () => $this->audit->record(
            $action,
            $user,
            context: $context,
            source: AuditSource::User,
        ));
    }
}
