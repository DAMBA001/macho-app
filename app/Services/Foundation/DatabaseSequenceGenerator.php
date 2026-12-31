<?php

namespace App\Services\Foundation;

use App\Contracts\SequenceGenerator;
use App\Models\Account;
use Illuminate\Support\Facades\DB;

class DatabaseSequenceGenerator implements SequenceGenerator
{
    public function next(Account $account, string $name, string $prefix, int $padding = 6): string
    {
        $value = DB::transaction(function () use ($account, $name): int {
            $key = ['account_id' => $account->getKey(), 'name' => $name];

            DB::table('number_sequences')->insertOrIgnore($key + ['next_value' => 1]);

            $current = (int) DB::table('number_sequences')->where($key)->lockForUpdate()->value('next_value');

            DB::table('number_sequences')->where($key)->update(['next_value' => $current + 1]);

            return $current;
        });

        return $prefix.str_pad((string) $value, $padding, '0', STR_PAD_LEFT);
    }
}
