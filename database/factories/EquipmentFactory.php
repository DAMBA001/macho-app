<?php

namespace Database\Factories;

use App\Enums\EquipmentStatus;
use App\Models\Account;
use App\Models\Equipment;
use App\Models\Subscriber;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Equipment> */
class EquipmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'name' => 'Customer router',
            'type' => 'router',
            'status' => EquipmentStatus::InStock,
            'model' => 'hAP lite',
            'serial_number' => fake()->unique()->bothify('SN-########'),
            'mac_address' => strtoupper(fake()->unique()->macAddress()),
            'supplier' => fake()->company(),
            'purchased_on' => now()->subMonth()->toDateString(),
            'warranty_ends_on' => now()->addYear()->toDateString(),
            'price_minor' => 150000,
            'paid_minor' => 150000,
            'currency' => 'UGX',
        ];
    }

    public function assignedTo(Subscriber $subscriber): static
    {
        return $this->state([
            'account_id' => $subscriber->account_id,
            'subscriber_id' => $subscriber->id,
            'status' => EquipmentStatus::Assigned,
        ]);
    }
}
