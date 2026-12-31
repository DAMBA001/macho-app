<?php

namespace App\Providers\Modules;

use App\Contracts\Messenger;
use App\Events\InvoiceIssued;
use App\Events\PaymentConfirmed;
use App\Events\SubscriberExpired;
use App\Events\VoucherRedeemed;
use App\Jobs\Messaging\SendExpiryReminders;
use App\Listeners\Messaging\SendExpiredMessage;
use App\Listeners\Messaging\SendInvoiceIssuedMessage;
use App\Listeners\Messaging\SendPaymentReceivedMessage;
use App\Listeners\Messaging\SendVoucherMessage;
use App\Services\Messaging\AfricasTalkingGateway;
use App\Services\Messaging\SimulatorGateway;
use App\Services\Messaging\SmsMessenger;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class MessagingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Messenger::class, SmsMessenger::class);

        config(['billing.message_gateways' => array_merge(config('billing.message_gateways', []), [
            AfricasTalkingGateway::KEY => AfricasTalkingGateway::class,
            SimulatorGateway::KEY => SimulatorGateway::class,
        ])]);
    }

    public function boot(): void
    {
        // Listener methods are named notify so event discovery does not add them twice.
        Event::listen(PaymentConfirmed::class, [SendPaymentReceivedMessage::class, 'notify']);
        Event::listen(VoucherRedeemed::class, [SendVoucherMessage::class, 'notify']);
        Event::listen(SubscriberExpired::class, [SendExpiredMessage::class, 'notify']);
        Event::listen(InvoiceIssued::class, [SendInvoiceIssuedMessage::class, 'notify']);

        RateLimiter::for('messaging-callbacks', function (Request $request): array {
            $limit = max(1, (int) config('messaging.callbacks.rate_limit_per_minute', 300));
            $key = substr((string) $request->route('callbackKey'), 0, 36);

            return [
                Limit::perMinute($limit)->by('messaging-callback:key:'.$key),
                Limit::perMinute($limit * 4)->by('messaging-callback:ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('messaging-test', fn (Request $request): Limit => Limit::perMinute(
            max(1, (int) config('messaging.test_sends_per_minute', 5))
        )->by('messaging-test:'.$request->user()?->getAttribute('account_id')));

        RateLimiter::for('messaging-compose', fn (Request $request): Limit => Limit::perMinute(
            max(1, (int) config('messaging.compose.sends_per_minute', 10))
        )->by('messaging-compose:'.$request->user()?->getAttribute('account_id')));

        $handler = $this->app->make(ExceptionHandler::class);

        if ($handler instanceof Handler) {
            $handler->dontFlash('api_key');
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('messaging.reminders.enabled')) {
                $schedule->call(fn () => SendExpiryReminders::dispatchAll($this->app->make(TenantContext::class)))
                    ->name('messaging:expiry-reminders')
                    ->cron((string) config('messaging.reminders.cron'))
                    ->withoutOverlapping(15)
                    ->onOneServer();
            }
        });
    }
}
