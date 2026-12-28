<?php

namespace App\Tenancy;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Lets operator commands find a record by ID and work as its account.
 */
class OperatorCommandTenant
{
    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  list<string>  $with
     * @return T|null
     */
    public static function find(string $model, mixed $id, array $with = []): ?Model
    {
        return app(TenantContext::class)->acrossAccounts(
            fn () => $model::query()->with($with)->find((int) $id)
        );
    }

    public static function run(Model|int $record, Closure $callback): mixed
    {
        $accountId = $record instanceof Model ? (int) $record->getAttribute('account_id') : $record;

        return app(TenantContext::class)->runAs($accountId, $callback);
    }
}
