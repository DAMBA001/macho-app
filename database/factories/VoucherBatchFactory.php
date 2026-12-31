<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Package;
use App\Models\VoucherBatch;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VoucherBatch> */
class VoucherBatchFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'package_id' => fn (array $attributes) => Package::factory()->hotspot()->create(['account_id' => $attributes['account_id']])->id,
            'name' => 'Batch '.fake()->unique()->numberBetween(1, 100000),
            'quantity' => 1,
            'unit_price_minor' => 1000,
            'currency' => 'UGX',
        ];
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subDay()]);
    }
}
