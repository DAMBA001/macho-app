<?php

namespace App\Jobs\Payments;

use App\Models\Payment;
use App\Services\Payments\GatewayException;
use App\Services\Payments\GatewayRegistry;
use App\Services\Payments\Gateways\SimulatorGateway;
use App\Services\Payments\PaymentCallbackHandler;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Delivers the simulator's signed callback through the normal callback path. */
class SettleSimulatedPayment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $accountId,
        public readonly int $paymentId,
    ) {
        $this->onQueue(config('billing.queues.payments', 'payments'));
    }

    public function handle(TenantContext $tenant, GatewayRegistry $gateways, SimulatorGateway $simulator, PaymentCallbackHandler $callbacks): void
    {
        if (app()->isProduction()) {
            return;
        }

        $tenant->runAs($this->accountId, function () use ($gateways, $simulator, $callbacks) {
            $payment = Payment::query()->where('account_id', $this->accountId)->find($this->paymentId);

            if ($payment === null || ! $payment->isPending() || ! $payment->isSimulated()) {
                return;
            }

            try {
                $integration = $gateways->forPayment($payment);
            } catch (GatewayException) {
                return;
            }

            $callbacks->handle($integration->callback_key, $simulator->callbackFor($integration, $payment));
        });
    }
}
