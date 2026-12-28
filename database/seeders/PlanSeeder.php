<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Plan;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [

            // ── PLAN 1: STARTER ────────────────────────────────────
            // Good for a single community WiFi operator.
            // One site, one MikroTik, up to 20 APs.
            // No continuous monitoring — manual scans only.
            [
                'name'                          => 'Starter',
                'slug'                          => 'starter',
                'monthly_price'                 => 50000,   // 50,000 UGX
                'currency'                      => 'UGX',
                'max_sites'                     => 1,
                'max_mikrotiks'                 => 1,
                'max_aps'                       => 20,
                'supports_continuous_monitoring' => false,
                'supports_alerts'               => false,
                'supports_reports'              => false,
                'is_active'                     => true,
            ],

            // ── PLAN 2: GROWTH ISP ─────────────────────────────────
            // For a growing ISP with multiple sites.
            // 3 sites, 3 MikroTiks, up to 50 APs.
            // Includes continuous monitoring and email alerts.
            [
                'name'                          => 'Growth ISP',
                'slug'                          => 'growth',
                'monthly_price'                 => 120000,  // 120,000 UGX
                'currency'                      => 'UGX',
                'max_sites'                     => 3,
                'max_mikrotiks'                 => 3,
                'max_aps'                       => 50,
                'supports_continuous_monitoring' => true,
                'supports_alerts'               => true,
                'supports_reports'              => false,
                'is_active'                     => true,
            ],

            // ── PLAN 3: PRO ISP ────────────────────────────────────
            // For established ISPs with many chains and sites.
            // 10 sites, 5 MikroTiks, up to 200 APs.
            // Full monitoring, alerts, and reports.
            [
                'name'                          => 'Pro ISP',
                'slug'                          => 'pro_isp',
                'monthly_price'                 => 300000,  // 300,000 UGX
                'currency'                      => 'UGX',
                'max_sites'                     => 10,
                'max_mikrotiks'                 => 5,
                'max_aps'                       => 200,
                'supports_continuous_monitoring' => true,
                'supports_alerts'               => true,
                'supports_reports'              => true,
                'is_active'                     => true,
            ],
        ];

        foreach ($plans as $planData) {
            // updateOrCreate means:
            // - If a plan with this slug already exists, update it.
            // - If it does not exist, create it.
            // This way running the seeder twice does NOT duplicate plans.
            Plan::updateOrCreate(
                ['slug' => $planData['slug']],
                $planData
            );
        }

        $this->command?->info('✅ Plans seeded: Starter, Growth ISP, Pro ISP');
    }
}
