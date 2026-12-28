<?php

namespace Database\Factories;

use App\Enums\LeadStage;
use App\Models\Account;
use App\Models\Lead;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Lead> */
class LeadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'name' => fake()->name(),
            'phone' => fake()->numerify('+2567########'),
            'email' => fake()->safeEmail(),
            'address' => fake()->streetAddress(),
            'source' => 'Referral',
            'stage' => LeadStage::New,
            'next_action' => 'Call back',
            'next_action_at' => now()->addDay(),
        ];
    }

    public function stage(LeadStage $stage): static
    {
        return $this->state(['stage' => $stage]);
    }
}
