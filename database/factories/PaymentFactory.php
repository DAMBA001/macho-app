<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Account;
use App\Models\Payment;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Payment> */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'provider' => 'manual',
            'method' => PaymentMethod::Cash,
            'amount_minor' => 50000,
            'currency' => 'UGX',
        ];
    }

    public function simulated(): static
    {
        return $this->state([
            'provider' => 'simulator',
            'method' => PaymentMethod::MobileMoney,
            'payer_phone' => '+256700123456',
        ]);
    }

    public function failed(): static
    {
        return $this->state(['status' => PaymentStatus::Failed, 'failure_reason' => 'Declined']);
    }

    public function confirmed(): static
    {
        return $this->state(['status' => PaymentStatus::Confirmed, 'confirmed_at' => now()]);
    }
}
