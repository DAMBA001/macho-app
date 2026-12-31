<?php

namespace App\Providers\Modules;

use App\Contracts\Ledger;
use App\Contracts\PaymentService;
use App\Jobs\Payments\PollPayment;
use App\Services\Payments\DatabaseLedger;
use App\Services\Payments\Gateways\IotecCredentials;
use App\Services\Payments\Gateways\IotecGateway;
use App\Services\Payments\Gateways\SimulatorGateway;
use App\Services\Payments\PaymentManager;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Ledger::class, DatabaseLedger::class);
        $this->app->bind(PaymentService::class, PaymentManager::class);

        $config = $this->app->make('config');
        $config->set('billing.payment_gateways', array_merge((array) $config->get('billing.payment_gateways', []), [
            IotecGateway::PROVIDER => IotecGateway::class,
            SimulatorGateway::PROVIDER => SimulatorGateway::class,
        ]));
    }

    public function boot(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        if ($handler instanceof Handler) {
            $handler->dontFlash(IotecCredentials::FIELDS);
        }

        RateLimiter::for('payment-callbacks', function (Request $request): array {
            $key = substr((string) $request->route('callbackKey'), 0, 36);

            return [
                Limit::perMinute(max(1, (int) config('payments.callbacks.per_ip_per_minute')))
                    ->by('payment-callbacks:ip:'.$request->ip()),
                Limit::perMinute(max(1, (int) config('payments.callbacks.per_key_per_minute')))
                    ->by('payment-callbacks:key:'.$key),
            ];
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('payments.polling.enabled')) {
                $schedule->call(fn () => PollPayment::dispatchDue($this->app->make(TenantContext::class)))
                    ->name('payments:poll-pending')
                    ->everyMinute()
                    ->withoutOverlapping(10)
                    ->onOneServer();
            }
        });
    }
}
