<?php

namespace Database\Factories;

use App\Enums\VoucherStatus;
use App\Models\Account;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Voucher> */
class VoucherFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => fn () => app(TenantContext::class)->id() ?? Account::query()->create(['company_name' => fake()->company()])->id,
            'voucher_batch_id' => fn (array $attributes) => VoucherBatch::factory()->create(['account_id' => $attributes['account_id']])->id,
            'package_id' => fn (array $attributes) => VoucherBatch::query()->withoutGlobalScopes()->whereKey($attributes['voucher_batch_id'])->value('package_id'),
            'code' => strtoupper(fake()->unique()->bothify('VC########??')),
            'status' => VoucherStatus::Unused,
        ];
    }

    public function redeemed(): static
    {
        return $this->state(['status' => VoucherStatus::Redeemed, 'redeemed_at' => now()]);
    }

    public function expired(): static
    {
        return $this->state(['status' => VoucherStatus::Expired, 'expires_at' => now()->subDay()]);
    }

    public function void(): static
    {
        return $this->state(['status' => VoucherStatus::Void]);
    }
}
