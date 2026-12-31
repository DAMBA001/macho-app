<?php

namespace Database\Factories;

use App\Enums\SubscriberType;
use App\Models\Account;
use App\Models\Package;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Subscriber> */
class SubscriberFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'package_id' => fn (array $attributes) => Package::factory()->create(['account_id' => $attributes['account_id']])->id,
            'type' => SubscriberType::Pppoe,
            'account_number' => fake()->unique()->numerify('AC######'),
            'username' => fake()->unique()->userName(),
            'access_password' => 'secret-pass',
            'name' => fake()->name(),
            'phone' => fake()->numerify('+2567########'),
            'expires_at' => now()->addMonth(),
        ];
    }

    public function hotspot(): static
    {
        return $this->state([
            'type' => SubscriberType::Hotspot,
            'package_id' => fn (array $attributes) => Package::factory()->hotspot()->create(['account_id' => $attributes['account_id']])->id,
        ]);
    }

    public function binding(): static
    {
        return $this->state([
            'type' => SubscriberType::Binding,
            'package_id' => fn (array $attributes) => Package::factory()->hotspot()->create(['account_id' => $attributes['account_id']])->id,
            'access_password' => null,
            'mac_address' => strtoupper(fake()->unique()->macAddress()),
        ]);
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subDay()]);
    }
}
