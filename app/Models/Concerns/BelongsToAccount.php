<?php

namespace App\Models\Concerns;

use App\Models\Account;
use App\Tenancy\AccountScope;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToAccount
{
    public static function bootBelongsToAccount(): void
    {
        static::addGlobalScope(new AccountScope);

        static::creating(function (Model $model): void {
            $context = app(TenantContext::class);
            $current = $context->isBypassed() ? null : $context->id();
            $given = $model->getAttribute('account_id');

            if ($given === null) {
                $model->setAttribute('account_id', $current ?? throw new MissingTenantException(
                    'Cannot create '.$model::class.' without an account.'
                ));

                return;
            }

            if ($current !== null && (int) $given !== $current) {
                throw new MissingTenantException('Cannot create '.$model::class.' for another account.');
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('account_id')) {
                throw new MissingTenantException('A record cannot be moved to another account.');
            }
        });
    }

    /**
     * Queued jobs restore models before their handle method can set a tenant.
     */
    public function newQueryForRestoration($ids)
    {
        return parent::newQueryForRestoration($ids)->withoutGlobalScope(AccountScope::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
