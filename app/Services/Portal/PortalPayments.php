<?php

namespace App\Services\Portal;

use App\Contracts\PaymentService;
use App\Data\PaymentRequest;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentPackages;
use App\Services\Subscribers\PhoneNumber;
use App\Support\Money;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Renewals and invoice payments started from the customer portal. */
class PortalPayments
{
    public const CHANNEL = 'portal';

    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentPackages $packages,
        private readonly PhoneNumber $phones,
        private readonly PortalAudit $audit,
    ) {}

    /**
     * What renewing the current package costs right now, or null when it
     * cannot be renewed here.
     *
     * @return array{package: Package, invoice: ?Invoice, amount: Money}|null
     */
    public function renewalOffer(PortalContext $portal, ?Subscriber $subscriber = null): ?array
    {
        $subscriber ??= $portal->subscriber();
        $package = $portal->package($subscriber);

        if ($package === null || $this->packages->problem($package, self::CHANNEL, $subscriber, $portal->router($subscriber)) !== null) {
            return null;
        }

        $invoice = $portal->invoices()->where('renews_service', true)->open()->orderBy('id')->first();
        $amount = $invoice !== null ? $invoice->balance() : $this->packages->price($package, $subscriber);

        if (! $this->payable($portal, $amount)) {
            return null;
        }

        return ['package' => $package, 'invoice' => $invoice, 'amount' => $amount];
    }

    public function canPayInvoice(PortalContext $portal, Invoice $invoice): bool
    {
        return $invoice->isOpen() && $this->payable($portal, $invoice->balance());
    }

    public function phone(PortalContext $portal, string $phone): string
    {
        try {
            return $this->phones->toE164($phone, $portal->account->country_code);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payer_phone' => $e->getMessage()]);
        }
    }

    /** Must run outside a database transaction. */
    public function renew(PortalContext $portal, string $phone, ?string $token): Payment
    {
        return $this->once($portal, $token, function (Subscriber $subscriber) use ($portal, $phone): Payment {
            $offer = $this->renewalOffer($portal, $subscriber);

            if ($offer === null) {
                throw ValidationException::withMessages(['payment' => 'Your package cannot be renewed here right now. Please contact support.']);
            }

            if ($offer['invoice'] !== null) {
                return $this->startInvoice($portal, $subscriber, $offer['invoice'], $phone, 'renewal.started');
            }

            if ($pending = $this->pending($portal, null)) {
                return $pending;
            }

            $payment = $this->payments->initiate(new PaymentRequest(
                amount: $offer['amount'],
                method: PaymentMethod::MobileMoney,
                purpose: PaymentPurpose::Renewal,
                subscriber: $subscriber,
                package: $offer['package'],
                router: $portal->router($subscriber),
                payerPhone: $phone,
                channel: self::CHANNEL,
                renewsService: true,
            ));

            $this->record($portal, 'renewal.started', $payment);

            return $payment;
        });
    }

    /** Must run outside a database transaction. */
    public function payInvoice(PortalContext $portal, Invoice $invoice, string $phone, ?string $token): Payment
    {
        return $this->once($portal, $token, function (Subscriber $subscriber) use ($portal, $invoice, $phone): Payment {
            $fresh = $portal->invoices()->findOrFail($invoice->getKey());

            if (! $this->canPayInvoice($portal, $fresh)) {
                throw ValidationException::withMessages(['payment' => 'This invoice has nothing left to pay here.']);
            }

            return $this->startInvoice($portal, $subscriber, $fresh, $phone, 'invoice.payment_started');
        });
    }

    /** Ask the gateway about a payment that has been waiting for a while. */
    public function refresh(Payment $payment): Payment
    {
        if (! $payment->isPending() || $payment->isManual()) {
            return $payment;
        }

        $seconds = (int) config('portal.polling.gateway_check_seconds', 10);
        $since = $payment->last_checked_at ?? $payment->created_at;

        if ($since !== null && $since->gt(now()->subSeconds($seconds))) {
            return $payment;
        }

        if (! Cache::add('portal:gateway-check:'.$payment->getKey(), true, $seconds)) {
            return $payment;
        }

        try {
            return $this->payments->refresh($payment);
        } catch (ValidationException|PaymentException|GatewayException) {
            return $payment->fresh() ?? $payment;
        }
    }

    private function startInvoice(PortalContext $portal, Subscriber $subscriber, Invoice $invoice, string $phone, string $action): Payment
    {
        if ($pending = $this->pending($portal, $invoice)) {
            return $pending;
        }

        $payment = $this->payments->initiate(new PaymentRequest(
            amount: $invoice->balance(),
            method: PaymentMethod::MobileMoney,
            purpose: PaymentPurpose::Invoice,
            subscriber: $subscriber,
            invoice: $invoice,
            router: $portal->router($subscriber),
            payerPhone: $phone,
            channel: self::CHANNEL,
            renewsService: (bool) $invoice->renews_service,
        ));

        $this->record($portal, $action, $payment);

        return $payment;
    }

    private function pending(PortalContext $portal, ?Invoice $invoice): ?Payment
    {
        $minutes = (int) config('portal.pending_payment_minutes', 5);

        return $portal->payments()
            ->where('channel', self::CHANNEL)
            ->where('status', PaymentStatus::Pending->value)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->when(
                $invoice !== null,
                fn ($query) => $query->where('invoice_id', $invoice->getKey()),
                fn ($query) => $query->whereNull('invoice_id')->where('purpose', PaymentPurpose::Renewal->value),
            )
            ->latest('id')
            ->first();
    }

    /** @param  Closure(Subscriber): Payment  $start */
    private function once(PortalContext $portal, ?string $token, Closure $start): Payment
    {
        $scope = $portal->account->getKey().':'.$portal->subscriber()->getKey();
        $key = $token === null ? null : 'portal:payment:'.$scope.':'.$token;

        try {
            return Cache::lock('portal:pay:'.$scope, 60)->block(10, function () use ($portal, $key, $start): Payment {
                if ($key !== null && ($id = Cache::get($key)) !== null && ($existing = $portal->payments()->find($id))) {
                    return $existing;
                }

                $subscriber = Subscriber::query()
                    ->where('account_id', $portal->account->getKey())
                    ->findOrFail($portal->subscriber()->getKey());

                $payment = $start($subscriber);

                if ($key !== null) {
                    Cache::put($key, $payment->getKey(), now()->addHour());
                }

                return $payment;
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['payment' => 'Another payment is still being started. Please wait a moment.']);
        }
    }

    private function payable(PortalContext $portal, Money $amount): bool
    {
        return $amount->minor > 0
            && $amount->currency === $portal->currency()
            && $amount->minor <= (int) config('payments.max_amount_minor', PHP_INT_MAX);
    }

    private function record(PortalContext $portal, string $action, Payment $payment): void
    {
        $this->audit->record($portal, $action, $payment, [], [
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'package_id' => $payment->package_id,
            'invoice_id' => $payment->invoice_id,
        ]);
    }
}
