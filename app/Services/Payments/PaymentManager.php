<?php

namespace App\Services\Payments;

use App\Contracts\AuditLogger;
use App\Contracts\InvoiceService;
use App\Contracts\Ledger;
use App\Contracts\PaymentService;
use App\Contracts\SequenceGenerator;
use App\Contracts\SubscriberService;
use App\Data\GatewayResult;
use App\Data\PaymentRequest;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ServiceExtensionReason;
use App\Events\PaymentConfirmed;
use App\Events\PaymentFailed;
use App\Events\PaymentReversed;
use App\Jobs\Payments\SettleSimulatedPayment;
use App\Models\Account;
use App\Models\Integration;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Payments\Gateways\IotecCredentials;
use App\Services\Payments\Gateways\IotecGateway;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class PaymentManager implements PaymentService
{
    private const RESERVED_METADATA = ['payer_reference', 'idempotency_key', 'reversal_reason', 'reversed_by', 'simulated'];

    public function __construct(
        private readonly Container $container,
        private readonly PaymentActor $actor,
        private readonly Ledger $ledger,
        private readonly AuditLogger $audit,
        private readonly SequenceGenerator $sequences,
        private readonly GatewayRegistry $gateways,
        private readonly PaymentLog $log,
        private readonly PaymentMatcher $matcher,
        private readonly PaymentPackages $packages,
        private readonly PayerPhone $phones,
        private readonly IotecCredentials $iotec,
    ) {}

    public function initiate(PaymentRequest $request): Payment
    {
        $account = $this->actor->account();

        if ($request->method !== PaymentMethod::MobileMoney) {
            throw ValidationException::withMessages(['method' => 'Gateway payments must use mobile money.']);
        }

        $attributes = $this->attributes($request, $account);

        if ($attributes['payer_phone'] === null) {
            throw ValidationException::withMessages(['payer_phone' => 'Enter the phone number that will receive the payment prompt.']);
        }

        $integration = $this->gateways->active();
        $gateway = $this->gateways->gateway($integration->provider);

        $payment = DB::transaction(function () use ($attributes, $integration) {
            $payment = Payment::query()->create($attributes + [
                'integration_id' => $integration->id,
                'provider' => $integration->provider,
                'status' => PaymentStatus::Pending,
            ]);

            $this->log->record($payment, 'created', ['provider' => $payment->provider, 'channel' => $payment->channel]);
            $this->audit->record('payment.initiated', $payment, [], $this->snapshot($payment));

            return $payment;
        });

        try {
            $result = $gateway->initiate($integration, $payment);
        } catch (GatewayException $e) {
            $this->log->record($payment, 'gateway_error', ['reason' => $e->getMessage()]);

            if ($e->definitive) {
                return $this->applyResult($payment, new GatewayResult(PaymentStatus::Failed, failureReason: $e->getMessage()));
            }

            // The provider may have accepted the request, so polling settles it.
            return $payment;
        }

        $this->log->record($payment, 'gateway_accepted', $this->log->describe($result));

        try {
            $payment = $this->applyResult($payment, $result);
        } catch (PaymentResultRejected) {
            return $payment->fresh();
        }

        if ($payment->isPending() && $payment->isSimulated() && config('payments.simulator.auto_settle')) {
            SettleSimulatedPayment::dispatch((int) $payment->account_id, (int) $payment->id)
                ->delay(now()->addSeconds(max(0, (int) config('payments.simulator.settle_after_seconds'))))
                ->afterCommit();

            $payment->refresh();
        }

        return $payment;
    }

    public function recordManual(PaymentRequest $request): Payment
    {
        $account = $this->actor->account();
        $attributes = $this->attributes($request, $account);

        $receipt = trim((string) $request->receiptNumber);
        $receipt = $receipt === '' ? null : $receipt;

        if ($receipt !== null && mb_strlen($receipt) > 64) {
            throw ValidationException::withMessages(['receipt_number' => 'Use 64 characters or fewer.']);
        }

        $key = $request->metadata['idempotency_key'] ?? null;
        $key = is_string($key) && $key !== '' ? Str::limit($key, 128, '') : null;

        if ($key !== null && ($existing = $this->manualByKey($account, $key))) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($account, $attributes, $receipt, $key) {
                if ($receipt !== null && $this->receiptTaken($account, $receipt)) {
                    throw ValidationException::withMessages(['receipt_number' => 'A payment with this receipt number is already recorded.']);
                }

                $payment = Payment::query()->create($attributes + [
                    'provider' => 'manual',
                    'provider_reference' => $key,
                    'receipt_number' => $receipt ?? $this->nextReceipt($account),
                    'status' => PaymentStatus::Pending,
                ]);

                $this->log->record($payment, 'created', ['provider' => 'manual', 'channel' => $payment->channel]);
                $this->audit->record('payment.recorded', $payment, [], $this->snapshot($payment));

                return $this->locked($payment, function (Payment $locked) {
                    $this->confirm($locked);

                    return $locked;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($key !== null && ($existing = $this->manualByKey($account, $key))) {
                return $existing;
            }

            if ($receipt !== null && $this->receiptTaken($account, $receipt)) {
                throw ValidationException::withMessages(['receipt_number' => 'A payment with this receipt number is already recorded.']);
            }

            throw $e;
        }
    }

    public function applyResult(Payment $payment, GatewayResult $result): Payment
    {
        $account = $this->actor->account();
        $this->actor->assertOwned($payment, $account);

        if ($payment->isManual()) {
            throw new PaymentException('Manual payments do not take gateway results.');
        }

        try {
            return $this->locked($payment, function (Payment $locked) use ($account, $result) {
                $this->assertMatches($locked, $result);

                $current = $locked->status;
                $next = $result->status;

                if ($current === PaymentStatus::Pending) {
                    $this->remember($locked, $result, $account);

                    match ($next) {
                        PaymentStatus::Pending => $locked->save(),
                        PaymentStatus::Confirmed => $this->confirm($locked),
                        PaymentStatus::Failed, PaymentStatus::Cancelled => $this->fail($locked, $next, $result->failureReason),
                        PaymentStatus::Reversed => throw new PaymentResultRejected('A pending payment cannot be reversed by the gateway.'),
                    };

                    return $locked;
                }

                // Money that arrives after a failure is still money received.
                if (in_array($current, [PaymentStatus::Failed, PaymentStatus::Cancelled], true) && $next === PaymentStatus::Confirmed) {
                    $this->remember($locked, $result, $account);
                    $this->log->record($locked, 'late_confirmation', ['previous_status' => $current->value]);
                    $this->confirm($locked);

                    return $locked;
                }

                if ($next !== $current && $next !== PaymentStatus::Pending) {
                    $this->log->record($locked, 'result_ignored', ['current_status' => $current->value] + $this->log->describe($result));
                }

                return $locked;
            });
        } catch (PaymentResultRejected $e) {
            $this->log->record($payment, 'result_rejected', ['reason' => $e->getMessage(), 'result' => array_filter($this->log->describe($result))]);

            throw $e;
        }
    }

    public function refresh(Payment $payment): Payment
    {
        $account = $this->actor->account();
        $this->actor->assertOwned($payment, $account);

        $payment = Payment::query()->where('account_id', $account->id)->findOrFail($payment->id);

        if (! $payment->isPending() || $payment->isManual()) {
            return $payment;
        }

        Payment::query()->whereKey($payment->id)->update(['last_checked_at' => now()]);
        $payment->last_checked_at = now();

        $integration = $this->gateways->forPayment($payment);
        $result = $this->gateways->gateway($payment->provider)->status($integration, $payment);

        if ($result->status !== PaymentStatus::Pending) {
            $this->log->record($payment, 'status_checked', $this->log->describe($result));
        }

        return $this->applyResult($payment, $result);
    }

    public function reverse(Payment $payment, string $reason): Payment
    {
        $account = $this->actor->account();
        $this->actor->assertOwned($payment, $account);

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the reversal in 255 characters or fewer.']);
        }

        return $this->locked($payment, function (Payment $locked) use ($account, $reason) {
            if ($locked->status !== PaymentStatus::Confirmed) {
                throw new PaymentException('Only confirmed payments can be reversed.');
            }

            $entry = $this->ledger->postPayment($locked);
            $reversal = $this->ledger->reverse($entry, $reason);

            $locked->forceFill([
                'status' => PaymentStatus::Reversed,
                'reversed_at' => now(),
                'metadata' => ($locked->metadata ?? []) + [
                    'reversal_reason' => $reason,
                    'reversed_by' => $this->actor->userId((int) $account->id),
                ],
            ])->save();

            $this->log->record($locked, 'reversed', ['reason' => $reason, 'ledger_entry_id' => $reversal->id]);
            $this->audit->record('payment.reversed', $locked, ['status' => PaymentStatus::Confirmed->value], ['status' => PaymentStatus::Reversed->value], [
                'reason' => $reason,
                'ledger_entry_id' => $reversal->id,
            ]);

            PaymentReversed::dispatch($locked);

            return $locked;
        });
    }

    /**
     * Record a confirmed collection that was started at the provider with a
     * subscriber's account number as its reference.
     */
    public function receiveByAccountNumber(Integration $integration, string $reference, GatewayResult $result): ?Payment
    {
        $account = $this->actor->account();
        $this->actor->assertOwned($integration, $account);

        if ($result->status !== PaymentStatus::Confirmed || $result->amount === null || $result->providerReference === null) {
            return null;
        }

        // Shared environment credentials could deliver one collection to several accounts.
        if ($integration->provider === IotecGateway::PROVIDER && $this->iotec->stored($integration) === null) {
            return null;
        }

        $subscriber = $this->matcher->subscriber((int) $account->id, $reference);

        if ($subscriber === null || $result->amount->currency !== $this->currency($account) || $result->amount->minor <= 0) {
            return null;
        }

        $package = $subscriber->package;
        $router = $subscriber->router;

        if ($package !== null && ($this->packages->problem($package, 'callback', $subscriber, $router) !== null || $package->currency !== $result->amount->currency)) {
            $package = null;
        }

        $renews = $package !== null && $result->amount->minor >= $this->packages->price($package, $subscriber)->minor;

        $phone = null;
        if (is_string($result->raw['payer'] ?? null)) {
            try {
                $phone = $this->phones->normalize($result->raw['payer'], $account->country_code);
            } catch (InvalidArgumentException) {
                $phone = null;
            }
        }

        try {
            $payment = DB::transaction(function () use ($account, $integration, $subscriber, $package, $router, $renews, $phone, $reference, $result) {
                $payment = Payment::query()->create([
                    'account_id' => $account->id,
                    'subscriber_id' => $subscriber->id,
                    'package_id' => $package?->id,
                    'mikrotik_device_id' => $router?->id,
                    'integration_id' => $integration->id,
                    'provider' => $integration->provider,
                    'provider_reference' => Str::limit($result->providerReference, 128, ''),
                    'method' => PaymentMethod::MobileMoney,
                    'purpose' => PaymentPurpose::Renewal,
                    'channel' => 'callback',
                    'status' => PaymentStatus::Pending,
                    'amount_minor' => $result->amount->minor,
                    'currency' => $result->amount->currency,
                    'payer_phone' => $phone,
                    'payer_reference' => $reference,
                    'renews_service' => $renews,
                ]);

                $this->log->record($payment, 'matched', ['by' => 'account_number', 'account_number' => $subscriber->account_number]);
                $this->audit->record('payment.matched', $payment, [], $this->snapshot($payment));

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->matcher->payment($integration, $reference, $result->providerReference) ?? throw $e;
        }

        return $payment;
    }

    private function attributes(PaymentRequest $request, Account $account): array
    {
        foreach ([$request->subscriber, $request->package, $request->invoice, $request->router] as $model) {
            $this->actor->assertOwned($model, $account);
        }

        $currency = $this->currency($account);

        if ($request->amount->currency !== $currency) {
            throw ValidationException::withMessages(['amount' => "Payments must be in {$currency}."]);
        }

        if ($request->amount->minor <= 0 || $request->amount->minor > (int) config('payments.max_amount_minor')) {
            throw ValidationException::withMessages(['amount' => 'Enter a valid payment amount.']);
        }

        $channel = trim($request->channel);
        if ($channel === '' || strlen($channel) > 24) {
            throw new InvalidArgumentException('A payment channel must be 1 to 24 characters.');
        }

        $payerReference = $request->metadata['payer_reference'] ?? null;
        $payerReference = is_string($payerReference) && trim($payerReference) !== '' ? Str::limit(trim($payerReference), 128, '') : null;

        $invoice = $request->invoice === null ? null : Invoice::query()->where('account_id', $account->id)->findOrFail($request->invoice->id);
        $purpose = $request->purpose;

        if ($invoice !== null) {
            $purpose = PaymentPurpose::Invoice;

            if ($invoice->currency !== $currency) {
                throw ValidationException::withMessages(['invoice_id' => 'The invoice uses another currency.']);
            }

            if (in_array($invoice->status, [InvoiceStatus::Paid, InvoiceStatus::Cancelled], true)) {
                throw ValidationException::withMessages(['invoice_id' => 'This invoice is already settled or cancelled.']);
            }
        } elseif ($purpose === PaymentPurpose::Invoice) {
            throw ValidationException::withMessages(['invoice_id' => 'Choose the invoice this payment settles.']);
        }

        $subscriber = $request->subscriber === null
            ? null
            : Subscriber::query()->where('account_id', $account->id)->find($request->subscriber->id);

        if ($request->subscriber !== null && $subscriber === null) {
            throw ValidationException::withMessages(['subscriber_id' => 'This subscriber has been deleted.']);
        }

        if ($invoice?->subscriber_id !== null) {
            if ($subscriber !== null && (int) $subscriber->id !== (int) $invoice->subscriber_id) {
                throw ValidationException::withMessages(['invoice_id' => 'This invoice belongs to another subscriber.']);
            }

            $subscriber ??= Subscriber::query()->where('account_id', $account->id)->find($invoice->subscriber_id);
        }

        $subscriber ??= $this->matcher->subscriber((int) $account->id, $payerReference);

        $renews = match ($purpose) {
            PaymentPurpose::Renewal => $request->renewsService,
            PaymentPurpose::Invoice => $request->renewsService && (bool) $invoice->renews_service,
            PaymentPurpose::Installation, PaymentPurpose::Other => false,
        };

        $router = $request->router ?? $subscriber?->router;

        $package = null;

        if ($purpose === PaymentPurpose::Invoice) {
            $package = $request->package ?? $invoice->package;
        } elseif ($purpose === PaymentPurpose::Renewal) {
            $packageId = $request->package?->id ?? ($renews ? $subscriber?->package_id : null);
            $package = $packageId === null ? null : Package::withTrashed()->where('account_id', $account->id)->findOrFail($packageId);

            if ($package === null && $renews && $subscriber !== null) {
                throw ValidationException::withMessages(['package_id' => 'Choose the package this payment renews.']);
            }

            if ($package !== null) {
                if ($problem = $this->packages->problem($package, $channel, $subscriber, $router)) {
                    throw ValidationException::withMessages(['package_id' => $problem]);
                }

                if ($package->currency !== $currency) {
                    throw ValidationException::withMessages(['package_id' => 'This package uses another currency.']);
                }
            }
        }

        $phone = null;
        $given = trim((string) $request->payerPhone);

        if ($given !== '') {
            try {
                $phone = $this->phones->normalize($given, $account->country_code);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['payer_phone' => $e->getMessage()]);
            }
        } elseif ($request->method === PaymentMethod::MobileMoney && $subscriber?->phone) {
            $phone = $subscriber->phone;
        }

        $metadata = array_diff_key($request->metadata, array_flip(self::RESERVED_METADATA));

        return [
            'account_id' => $account->id,
            'subscriber_id' => $subscriber?->id,
            'package_id' => $package?->id,
            'invoice_id' => $invoice?->id,
            'mikrotik_device_id' => $router?->id,
            'recorded_by' => $this->actor->userId((int) $account->id),
            'method' => $request->method,
            'purpose' => $purpose,
            'channel' => $channel,
            'amount_minor' => $request->amount->minor,
            'currency' => $currency,
            'payer_phone' => $phone,
            'payer_reference' => $payerReference ?? $subscriber?->account_number,
            'renews_service' => $renews,
            'metadata' => $metadata === [] ? null : $metadata,
        ];
    }

    private function assertMatches(Payment $payment, GatewayResult $result): void
    {
        if ($result->amount !== null && ! $result->amount->equals($payment->amount())) {
            throw new PaymentResultRejected('The gateway reported '.$result->amount->format().' but the payment is '.$payment->amount()->format().'.');
        }

        if ($result->status === PaymentStatus::Confirmed && $result->amount === null) {
            throw new PaymentResultRejected('The gateway confirmed the payment without an amount.');
        }

        $reference = $result->providerReference;

        if ($reference === null) {
            return;
        }

        if (strlen($reference) > 128) {
            throw new PaymentResultRejected('The gateway reference is too long.');
        }

        if ($payment->provider_reference !== null && $payment->provider_reference !== $reference) {
            throw new PaymentResultRejected('The gateway result belongs to another collection.');
        }

        if ($payment->provider_reference === null && Payment::query()
            ->where('account_id', $payment->account_id)
            ->where('provider', $payment->provider)
            ->where('provider_reference', $reference)
            ->whereKeyNot($payment->id)
            ->exists()) {
            throw new PaymentResultRejected('This gateway collection is already linked to another payment.');
        }
    }

    private function remember(Payment $payment, GatewayResult $result, Account $account): void
    {
        $payment->provider_reference ??= $result->providerReference;

        if ($result->checkoutUrl !== null && strlen($result->checkoutUrl) <= 2048
            && filter_var($result->checkoutUrl, FILTER_VALIDATE_URL) && str_starts_with(strtolower($result->checkoutUrl), 'https://')) {
            $payment->checkout_url = $result->checkoutUrl;
        }

        $receipt = $result->receiptNumber === null ? '' : Str::limit(trim($result->receiptNumber), 64, '');

        if ($receipt !== '' && $payment->receipt_number === null && ! $this->receiptTaken($account, $receipt)) {
            $payment->receipt_number = $receipt;
        }
    }

    private function confirm(Payment $payment): void
    {
        $payment->forceFill([
            'status' => PaymentStatus::Confirmed,
            'confirmed_at' => now(),
            'failure_reason' => null,
        ])->save();

        $entry = $this->ledger->postPayment($payment);
        $this->log->record($payment, 'confirmed', ['ledger_entry_id' => $entry->id]);

        $this->apply($payment);

        $this->audit->record('payment.confirmed', $payment, [], [
            'status' => PaymentStatus::Confirmed->value,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'applied' => $payment->applied_at !== null,
        ]);

        PaymentConfirmed::dispatch($payment);
    }

    private function apply(Payment $payment): void
    {
        if ($payment->applied_at !== null) {
            return;
        }

        if ($payment->isInvoicePayment()) {
            $invoice = $payment->invoice_id === null ? null : Invoice::query()->where('account_id', $payment->account_id)->find($payment->invoice_id);

            if ($invoice === null || ! $this->container->bound(InvoiceService::class)) {
                $this->log->record($payment, 'invoice_deferred', ['invoice_id' => $payment->invoice_id]);

                return;
            }

            $this->container->make(InvoiceService::class)->applyPayment($invoice, $payment);
            $payment->forceFill(['applied_at' => now()])->save();
            $this->log->record($payment, 'invoice_applied', ['invoice_id' => $invoice->id]);

            return;
        }

        if (! $payment->renews_service || $payment->purpose !== PaymentPurpose::Renewal) {
            return;
        }

        $subscriber = $payment->subscriber_id === null ? null : Subscriber::query()->where('account_id', $payment->account_id)->find($payment->subscriber_id);
        $package = $payment->package_id === null ? null : Package::withTrashed()->where('account_id', $payment->account_id)->find($payment->package_id);

        $skip = match (true) {
            $subscriber === null => 'No active subscriber is linked to this payment.',
            $package === null => 'No package is linked to this payment.',
            ! $package->supports($subscriber->type) => 'The package no longer supports the subscriber type.',
            default => null,
        };

        if ($skip !== null) {
            $this->log->record($payment, 'renewal_skipped', ['reason' => $skip]);

            return;
        }

        $extension = $this->container->make(SubscriberService::class)
            ->renew($subscriber, $package, ServiceExtensionReason::Payment, $payment);

        $payment->forceFill(['applied_at' => now()])->save();
        $this->log->record($payment, 'renewed', [
            'service_extension_id' => $extension->getKey(),
            'new_expires_at' => $extension->new_expires_at?->toIso8601String(),
        ]);
    }

    private function fail(Payment $payment, PaymentStatus $status, ?string $reason): void
    {
        $payment->forceFill([
            'status' => $status,
            'failure_reason' => Str::limit(trim((string) $reason) ?: 'The payment was not completed.', 255, ''),
        ])->save();

        $this->log->record($payment, $status->value, ['reason' => $payment->failure_reason]);
        $this->audit->record('payment.failed', $payment, ['status' => PaymentStatus::Pending->value], [
            'status' => $status->value,
            'failure_reason' => $payment->failure_reason,
        ]);

        PaymentFailed::dispatch($payment);
    }

    private function locked(Payment $payment, Closure $callback): Payment
    {
        return DB::transaction(function () use ($payment, $callback) {
            $locked = Payment::query()
                ->where('account_id', $payment->account_id)
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $callback($locked);

            $payment->setRawAttributes($locked->getAttributes(), true);
            $payment->setRelations([]);

            return $payment;
        });
    }

    private function manualByKey(Account $account, string $key): ?Payment
    {
        return Payment::query()
            ->where('account_id', $account->id)
            ->where('provider', 'manual')
            ->where('provider_reference', $key)
            ->first();
    }

    private function receiptTaken(Account $account, string $receipt): bool
    {
        return Payment::query()->where('account_id', $account->id)->where('receipt_number', $receipt)->exists();
    }

    private function nextReceipt(Account $account): string
    {
        $config = config('payments.receipt');

        do {
            $receipt = $this->sequences->next($account, $config['sequence'], $config['prefix'], $config['padding']);
        } while ($this->receiptTaken($account, $receipt));

        return $receipt;
    }

    private function currency(Account $account): string
    {
        return strtoupper($account->currency ?: config('billing.defaults.currency'));
    }

    private function snapshot(Payment $payment): array
    {
        return [
            'reference' => $payment->reference,
            'provider' => $payment->provider,
            'method' => $payment->method->value,
            'purpose' => $payment->purpose->value,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'subscriber_id' => $payment->subscriber_id,
            'package_id' => $payment->package_id,
            'invoice_id' => $payment->invoice_id,
            'renews_service' => $payment->renews_service,
        ];
    }
}
