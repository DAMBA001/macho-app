<?php

namespace Database\Factories;

use App\Enums\DurationUnit;
use App\Enums\PackageType;
use App\Models\Account;
use App\Models\Package;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Package> */
class PackageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'name' => 'Home '.fake()->unique()->numberBetween(1, 100000),
            'type' => PackageType::Pppoe,
            'price_minor' => 50000,
            'currency' => 'UGX',
            'duration_value' => 1,
            'duration_unit' => DurationUnit::Month,
            'download_kbps' => 10000,
            'upload_kbps' => 5000,
        ];
    }

    public function hotspot(): static
    {
        return $this->state([
            'type' => PackageType::Hotspot,
            'price_minor' => 1000,
            'duration_value' => 1,
            'duration_unit' => DurationUnit::Day,
        ]);
    }
}
