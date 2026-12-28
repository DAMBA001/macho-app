<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Invoice;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Invoice> */
class InvoiceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'number' => fake()->unique()->numerify('INV-######'),
            'currency' => 'UGX',
            'subtotal_minor' => 50000,
            'total_minor' => 50000,
            'issued_at' => now(),
            'due_at' => now()->addDays(3),
        ];
    }
}
