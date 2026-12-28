<?php

namespace App\Services\Payments;

use App\Enums\IntegrationKind;
use App\Models\Integration;
use App\Models\Payment;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Verifies a provider callback and applies its result. */
class PaymentCallbackHandler
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly GatewayRegistry $gateways,
        private readonly PaymentMatcher $matcher,
        private readonly PaymentManager $payments,
        private readonly PaymentLog $log,
    ) {}

    /** @return array{0: int, 1: string} HTTP status and message */
    public function handle(string $callbackKey, Request $request): array
    {
        if (! Str::isUuid($callbackKey)) {
            return [404, 'Unknown callback.'];
        }

        $integration = $this->tenant->acrossAccounts(fn () => Integration::query()
            ->where('callback_key', strtolower($callbackKey))
            ->where('kind', IntegrationKind::Payment->value)
            ->first());

        if ($integration === null) {
            return [404, 'Unknown callback.'];
        }

        return $this->tenant->runAs((int) $integration->account_id, fn () => $this->process($integration, $request));
    }

    private function process(Integration $integration, Request $request): array
    {
        $claimed = $this->claimedPayment($integration, $request);

        try {
            $gateway = $this->gateways->gateway($integration->provider);
            [$reference, $result] = $gateway->parseCallback($integration, $request);
        } catch (UntrustedCallback $e) {
            if ($claimed !== null) {
                $this->log->record($claimed, 'callback_rejected', ['reason' => $e->getMessage(), 'ip' => $request->ip()]);
            }

            Log::warning('Payment callback rejected.', ['integration_id' => $integration->id, 'reason' => $e->getMessage()]);

            return [401, 'Callback could not be verified.'];
        } catch (GatewayException $e) {
            if ($claimed !== null) {
                $this->log->record($claimed, 'callback_deferred', ['reason' => $e->getMessage()]);
            }

            return [503, 'The payment provider could not confirm this callback.'];
        }

        $payment = $this->matcher->payment($integration, $reference, $result->providerReference)
            ?? $this->payments->receiveByAccountNumber($integration, $reference, $result);

        if ($payment === null) {
            Log::info('Payment callback matched no payment.', ['integration_id' => $integration->id]);

            return [404, 'No matching payment.'];
        }

        $this->log->record($payment, 'callback_received', ['ip' => $request->ip()]);
        $this->log->record($payment, 'callback_verified', $this->log->describe($result));

        $before = $payment->status;

        try {
            $payment = $this->payments->applyResult($payment, $result);
        } catch (PaymentResultRejected) {
            return [422, 'Callback does not match the payment.'];
        }

        $this->log->record($payment, 'callback_processed', [
            'previous_status' => $before->value,
            'status' => $payment->status->value,
            'changed' => $before !== $payment->status,
        ]);

        return [200, 'Callback processed.'];
    }

    /** The payment an unverified callback names, used only for logging. */
    private function claimedPayment(Integration $integration, Request $request): ?Payment
    {
        $data = json_decode($request->getContent(), true);

        if (! is_array($data)) {
            return null;
        }

        foreach (['externalId', 'reference', 'id'] as $field) {
            if (is_string($data[$field] ?? null) && ($payment = $this->matcher->payment($integration, $data[$field]))) {
                return $payment;
            }
        }

        return null;
    }
}
