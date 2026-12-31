<?php

namespace Database\Factories;

use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\Subscriber;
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

    public function renewal(Subscriber $subscriber): static
    {
        return $this->state([
            'account_id' => $subscriber->account_id,
            'subscriber_id' => $subscriber->id,
            'package_id' => $subscriber->package_id,
            'renews_service' => true,
        ]);
    }

    public function overdue(): static
    {
        return $this->state(['status' => InvoiceStatus::Overdue, 'issued_at' => now()->subWeek(), 'due_at' => now()->subDay()]);
    }

    public function paid(): static
    {
        return $this->state([
            'status' => InvoiceStatus::Paid,
            'paid_minor' => fn (array $attributes) => $attributes['total_minor'],
            'paid_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()]);
    }
}
