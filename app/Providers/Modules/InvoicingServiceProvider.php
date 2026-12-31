<?php

namespace App\Providers\Modules;

use App\Contracts\InvoiceService;
use App\Events\PaymentReversed;
use App\Jobs\Invoicing\GenerateRenewalInvoices;
use App\Jobs\Invoicing\MarkOverdueInvoices;
use App\Listeners\Invoicing\ReverseInvoicePayment;
use App\Services\Invoicing\InvoiceManager;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class InvoicingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceService::class, InvoiceManager::class);
    }

    public function boot(): void
    {
        Event::listen(PaymentReversed::class, [ReverseInvoicePayment::class, 'reverse']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('invoicing.schedule.recurring')) {
                $schedule->call(fn () => GenerateRenewalInvoices::dispatchAll($this->app->make(TenantContext::class)))
                    ->name('invoicing:generate-renewals')
                    ->hourly()
                    ->withoutOverlapping(30)
                    ->onOneServer();
            }

            if (config('invoicing.schedule.overdue')) {
                $schedule->call(fn () => MarkOverdueInvoices::dispatchAll($this->app->make(TenantContext::class)))
                    ->name('invoicing:mark-overdue')
                    ->everyFifteenMinutes()
                    ->withoutOverlapping(10)
                    ->onOneServer();
            }
        });
    }
}
