<?php

namespace App\Http\Controllers\Vouchers;

use App\Models\Account;
use App\Models\Package;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

trait ResolvesVoucherWorkspace
{
    private function owned(string $table, Account $account): Exists
    {
        return Rule::exists($table, 'id')->where('account_id', $account->id);
    }

    private function timezone(Account $account): string
    {
        return $account->timezone ?: config('billing.defaults.timezone');
    }

    private function like(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';
    }

    /** @return Collection<int, Package> */
    private function filterPackages(Account $account): Collection
    {
        return Package::withTrashed()->where('account_id', $account->id)->ordered()->get(['id', 'account_id', 'name', 'deleted_at']);
    }
}
