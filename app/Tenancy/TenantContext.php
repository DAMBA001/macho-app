<?php

namespace App\Tenancy;

use App\Models\Account;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

/**
 * Holds the ISP account the current request or job is acting for.
 *
 * An explicitly set account wins. Otherwise the signed-in staff user's
 * account is used. With neither, tenant-owned models return no rows.
 */
class TenantContext
{
    private ?int $accountId = null;

    private bool $bypassed = false;

    public function __construct(private readonly AuthFactory $auth) {}

    public function id(): ?int
    {
        if ($this->accountId !== null) {
            return $this->accountId;
        }

        $user = $this->auth->guard('web')->user();
        $accountId = $user?->getAttribute('account_id');

        return $accountId === null ? null : (int) $accountId;
    }

    public function require(): int
    {
        return $this->id() ?? throw new MissingTenantException('No account is active for this operation.');
    }

    public function account(): Account
    {
        return Account::query()->findOrFail($this->require());
    }

    public function set(Account|int|null $account): void
    {
        $this->accountId = $account instanceof Account ? (int) $account->getKey() : $account;
    }

    public function isBypassed(): bool
    {
        return $this->bypassed;
    }

    /**
     * Run a callback as one account. Use this in jobs, commands and callbacks.
     */
    public function runAs(Account|int $account, Closure $callback): mixed
    {
        [$previousId, $previousBypass] = [$this->accountId, $this->bypassed];
        $this->set($account);
        $this->bypassed = false;

        try {
            return $callback();
        } finally {
            [$this->accountId, $this->bypassed] = [$previousId, $previousBypass];
        }
    }

    /**
     * Run a callback across every account. Only for platform-level work
     * such as schedulers and lookups by an unguessable callback key.
     */
    public function acrossAccounts(Closure $callback): mixed
    {
        $previous = $this->bypassed;
        $this->bypassed = true;

        try {
            return $callback();
        } finally {
            $this->bypassed = $previous;
        }
    }
}
