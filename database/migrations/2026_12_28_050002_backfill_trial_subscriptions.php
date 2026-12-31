<?php

use Database\Seeders\PlanSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Accounts created before subscriptions were enforced get a fresh trial,
     * so enabling enforcement does not lock them out immediately.
     */
    public function up(): void
    {
        $accountIds = DB::table('accounts')
            ->whereNotIn('id', DB::table('subscriptions')->select('account_id'))
            ->pluck('id');

        if ($accountIds->isEmpty()) {
            return;
        }

        $planId = DB::table('plans')->where('slug', 'starter')->value('id');

        if (! $planId) {
            (new PlanSeeder)->run();
            $planId = DB::table('plans')->where('slug', 'starter')->value('id');
        }

        $now = now();
        $endsAt = $now->copy()->addDays(max(1, (int) config('monitoring.trial_days', 30)));

        foreach ($accountIds->chunk(500) as $chunk) {
            DB::table('subscriptions')->insert($chunk->map(fn ($accountId) => [
                'account_id' => $accountId,
                'plan_id' => $planId,
                'status' => 'trial',
                'starts_at' => $now,
                'renews_at' => $endsAt,
                'ends_at' => $endsAt,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all());
        }
    }

    public function down(): void
    {
        // Subscriptions are kept; they cannot be told apart from normal trials.
    }
};
