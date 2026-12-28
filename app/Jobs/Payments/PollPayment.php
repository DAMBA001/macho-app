<?php

namespace App\Jobs\Payments;

use App\Contracts\PaymentService;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentLog;
use App\Services\Payments\PaymentResultRejected;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class PollPayment implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $accountId,
        public readonly int $paymentId,
    ) {
        $this->onQueue(config('billing.queues.payments', 'payments'));
    }

    public function uniqueId(): string
    {
        return (string) $this->paymentId;
    }

    public function handle(TenantContext $tenant, PaymentService $payments, PaymentLog $log): void
    {
        $tenant->runAs($this->accountId, function () use ($payments, $log) {
            $payment = Payment::query()->where('account_id', $this->accountId)->find($this->paymentId);

            if ($payment === null || ! $payment->isPending() || $payment->isManual()) {
                return;
            }

            try {
                $payments->refresh($payment);
            } catch (PaymentResultRejected) {
                // Already recorded on the payment.
            } catch (GatewayException $e) {
                $last = $payment->events()->latest('id')->first();

                if ($last?->type !== 'poll_failed' || ($last->payload['reason'] ?? null) !== $e->getMessage()) {
                    $log->record($payment, 'poll_failed', ['reason' => $e->getMessage()]);
                }
            }
        });
    }

    /** Queue a status check for every pending gateway payment that is due. */
    public static function dispatchDue(TenantContext $tenant): int
    {
        $config = config('payments.polling');
        $providers = array_keys((array) config('billing.payment_gateways', []));

        $due = $tenant->acrossAccounts(fn () => Payment::query()
            ->where('status', PaymentStatus::Pending->value)
            ->whereIn('provider', $providers)
            ->whereNotNull('integration_id')
            ->where('created_at', '<=', now()->subSeconds((int) $config['min_age_seconds']))
            ->where('created_at', '>=', now()->subHours((int) $config['max_age_hours']))
            ->where(fn ($query) => $query
                ->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<=', now()->subSeconds((int) $config['interval_seconds'])))
            ->orderBy('id')
            ->limit((int) $config['batch'])
            ->get(['id', 'account_id']));

        foreach ($due as $payment) {
            self::dispatch((int) $payment->account_id, (int) $payment->id);
        }

        return $due->count();
    }
}
