<?php

namespace Tests\Feature\Staff;

use App\Models\Account;
use App\Models\User;
use App\Tenancy\TenantContext;

trait CreatesStaff
{
    /** @return array{User, Account} */
    private function workspace(string $name = 'Acme'): array
    {
        $account = Account::query()->create(['company_name' => $name, 'status' => 'trial']);
        $owner = $this->staff($account, 'owner');
        $account->update(['owner_user_id' => $owner->id]);

        return [$owner, $account];
    }

    private function staff(Account $account, string $role): User
    {
        return User::factory()->create(['account_id' => $account->id, 'role' => $role])->fresh();
    }

    private function tenant(Account $account): void
    {
        app(TenantContext::class)->set($account);
    }
}
