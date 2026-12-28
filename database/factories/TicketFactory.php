<?php

namespace Database\Factories;

use App\Enums\TicketStatus;
use App\Models\Account;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Ticket> */
class TicketFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'number' => fake()->unique()->numerify('TKT-9#####'),
            'subject' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'category' => 'connectivity',
        ];
    }

    public function forSubscriber(Subscriber $subscriber): static
    {
        return $this->state(['account_id' => $subscriber->account_id, 'subscriber_id' => $subscriber->id]);
    }

    public function overdue(): static
    {
        return $this->state(['due_at' => now()->subHours(2)]);
    }

    public function resolved(): static
    {
        return $this->state(['status' => TicketStatus::Resolved, 'resolved_at' => now(), 'resolution' => 'Connection restored.']);
    }
}
