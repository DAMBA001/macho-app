<?php

namespace Tests\Feature\Workspace;

use App\Models\Account;
use App\Models\User;

trait CreatesWorkspace
{
    private function workspace(string $name = 'Acme Networks', array $attributes = []): Account
    {
        return Account::query()->create(['company_name' => $name, 'status' => 'trial', ...$attributes]);
    }

    private function staff(Account $account, string $role = 'owner'): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role]);
    }
}
