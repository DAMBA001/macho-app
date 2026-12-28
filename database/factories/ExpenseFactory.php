<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Expense;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Expense> */
class ExpenseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'category' => 'bandwidth',
            'description' => 'Monthly uplink',
            'amount_minor' => 100000,
            'currency' => 'UGX',
            'method' => 'bank',
            'reference' => fake()->unique()->numerify('EXP-######'),
            'incurred_at' => now(),
        ];
    }
}
