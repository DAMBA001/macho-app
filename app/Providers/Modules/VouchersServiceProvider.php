<?php

namespace App\Providers\Modules;

use App\Contracts\VoucherService;
use App\Jobs\Vouchers\ExpireVouchers;
use App\Services\Vouchers\VoucherManager;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class VouchersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(VoucherService::class, VoucherManager::class);
    }

    public function boot(): void
    {
        RateLimiter::for('vouchers-sms', fn (Request $request) => Limit::perMinute(max(1, (int) config('vouchers.sms.per_minute')))
            ->by('vouchers-sms:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('vouchers-generate', fn (Request $request) => Limit::perMinute(20)
            ->by('vouchers-generate:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('vouchers-lookup', fn (Request $request) => Limit::perMinute(30)
            ->by('vouchers-lookup:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('vouchers.expiry.enabled')) {
                $schedule->call(fn () => ExpireVouchers::dispatchAll($this->app->make(TenantContext::class)))
                    ->name('vouchers:expire')->cron((string) config('vouchers.expiry.cron'))->withoutOverlapping(10)->onOneServer();
            }
        });
    }
}
