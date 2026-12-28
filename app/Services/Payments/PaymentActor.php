<?php

namespace App\Services\Payments;

use App\Models\Account;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;

/** Resolves the active account and the staff member acting for it. */
class PaymentActor
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function account(): Account
    {
        if ($this->tenant->isBypassed()) {
            throw new MissingTenantException('Payments must run for one account.');
        }

        return $this->tenant->account();
    }

    public function assertOwned(?Model $model, Account $account): void
    {
        if ($model === null) {
            return;
        }

        if (! $model->exists || (int) $model->getAttribute('account_id') !== (int) $account->id) {
            throw (new ModelNotFoundException)->setModel($model::class, [$model->getKey()]);
        }
    }

    public function userId(int $accountId): ?int
    {
        $user = Auth::guard('web')->user();

        return $user !== null && (int) $user->getAttribute('account_id') === $accountId
            ? (int) $user->getAuthIdentifier()
            : null;
    }
}
