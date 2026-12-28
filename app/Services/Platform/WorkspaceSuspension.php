<?php

namespace App\Services\Platform;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Suspends and restores workspaces. The status to restore is kept in the
 * workspace's audit log.
 */
class WorkspaceSuspension
{
    public const SUSPENDED = 'suspended';

    public const SUSPENDED_ACTION = 'workspace.suspended';

    public const RESTORED_ACTION = 'workspace.restored';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function isOwnWorkspace(Account $workspace, User $admin): bool
    {
        return ($admin->account_id !== null && (int) $admin->account_id === (int) $workspace->getKey())
            || ($workspace->owner_user_id !== null && (int) $workspace->owner_user_id === (int) $admin->getKey());
    }

    public function suspend(Account $workspace, User $admin, string $reason): Account
    {
        if ($this->isOwnWorkspace($workspace, $admin)) {
            throw ValidationException::withMessages(['workspace' => 'You cannot suspend your own workspace.']);
        }

        return $this->change($workspace, function (Account $locked) use ($reason): void {
            $previous = (string) $locked->status;

            if ($previous === self::SUSPENDED) {
                throw ValidationException::withMessages(['workspace' => 'This workspace is already suspended.']);
            }

            $this->apply($locked, self::SUSPENDED_ACTION, self::SUSPENDED, [
                'reason' => $reason,
                'previous_status' => $previous,
                'performed_by' => 'Platform admin',
            ]);
        });
    }

    public function restore(Account $workspace, string $reason): Account
    {
        return $this->change($workspace, function (Account $locked) use ($reason): void {
            if ($locked->status !== self::SUSPENDED) {
                throw ValidationException::withMessages(['workspace' => 'This workspace is not suspended.']);
            }

            $status = $this->restoreStatus($locked);

            $this->apply($locked, self::RESTORED_ACTION, $status, [
                'reason' => $reason,
                'previous_status' => $status,
                'performed_by' => 'Platform admin',
            ]);
        });
    }

    /** The suspension entry behind a suspended workspace, if it was suspended here. */
    public function suspension(Account $workspace): ?AuditLog
    {
        $latest = $this->tenant->runAs($workspace, fn () => AuditLog::query()
            ->where('account_id', $workspace->getKey())
            ->whereIn('action', [self::SUSPENDED_ACTION, self::RESTORED_ACTION])
            ->latest('id')
            ->first());

        return $latest?->action === self::SUSPENDED_ACTION ? $latest : null;
    }

    public function restoreStatus(Account $workspace): string
    {
        $previous = $this->suspension($workspace)?->context['previous_status'] ?? null;

        if (is_string($previous) && $previous !== '' && $previous !== self::SUSPENDED) {
            return $previous;
        }

        return (string) config('platform.fallback_restore_status', 'trial');
    }

    /** @param  Closure(Account): void  $change */
    private function change(Account $workspace, Closure $change): Account
    {
        return DB::transaction(fn () => $this->tenant->runAs($workspace, function () use ($workspace, $change): Account {
            $locked = Account::query()->lockForUpdate()->findOrFail($workspace->getKey());
            $change($locked);

            return $locked;
        }));
    }

    /** @param  array<string, string>  $context */
    private function apply(Account $workspace, string $action, string $status, array $context): void
    {
        $old = (string) $workspace->status;
        $workspace->update(['status' => $status]);

        // The admin belongs to another workspace, so the entry is shown as a system action.
        $this->audit->record($action, $workspace, ['status' => $old], ['status' => $status], $context, AuditSource::System);
    }
}
