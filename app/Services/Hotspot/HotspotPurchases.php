<?php

namespace App\Services\Hotspot;

use App\Contracts\AuditLogger;
use App\Contracts\PaymentService;
use App\Contracts\SubscriberService;
use App\Data\PaymentRequest;
use App\Enums\AuditSource;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\SubscriberType;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class HotspotPurchases
{
    public function __construct(
        private readonly SubscriberService $subscribers,
        private readonly PaymentService $payments,
        private readonly HotspotSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Start a purchase for a brand-new hotspot subscriber. Must run outside
     * a database transaction.
     *
     * @param  array{mac: ?string, ip: ?string, login: ?string}  $handoff
     * @return array{payment: Payment, subscriber: Subscriber}
     */
    public function start(CaptivePortal $portal, Package $package, string $phone, array $handoff, bool $acceptedTerms): array
    {
        $subscriber = $this->createSubscriber($portal, $package, $phone);

        $metadata = array_filter([
            'hotspot_mac' => $handoff['mac'],
            'hotspot_ip' => $handoff['ip'],
            'terms_accepted_at' => $acceptedTerms ? now()->toIso8601String() : null,
        ]);

        try {
            $payment = $this->payments->initiate(new PaymentRequest(
                amount: $package->price(),
                method: PaymentMethod::MobileMoney,
                purpose: PaymentPurpose::Renewal,
                subscriber: $subscriber,
                package: $package,
                router: $portal->router,
                payerPhone: $phone,
                channel: 'hotspot',
                renewsService: true,
                metadata: $metadata,
            ));
        } catch (ValidationException|PaymentException|GatewayException $e) {
            $this->discard($subscriber);

            throw $e;
        }

        $this->audit->record('hotspot.purchase.started', $payment, [], [
            'subscriber_id' => $subscriber->getKey(),
            'package_id' => $package->getKey(),
            'mikrotik_device_id' => $portal->router->getKey(),
        ], $metadata, AuditSource::Portal);

        return ['payment' => $payment, 'subscriber' => $subscriber];
    }

    /** @param  array<string, mixed>  $entry */
    public function payment(CaptivePortal $portal, array $entry): ?Payment
    {
        return Payment::query()
            ->where('account_id', $portal->account->getKey())
            ->where('mikrotik_device_id', $portal->router->getKey())
            ->where('subscriber_id', (int) ($entry['subscriber_id'] ?? 0))
            ->where('channel', 'hotspot')
            ->find((int) ($entry['payment_id'] ?? 0));
    }

    /** Ask the gateway about a payment that has been waiting for a while. */
    public function refresh(Payment $payment): Payment
    {
        if (! $payment->isPending()) {
            return $payment;
        }

        $seconds = (int) config('hotspot.polling.gateway_check_seconds', 10);
        $since = $payment->last_checked_at ?? $payment->created_at;

        if ($since !== null && $since->gt(now()->subSeconds($seconds))) {
            return $payment;
        }

        if (! Cache::add('hotspot:gateway-check:'.$payment->getKey(), true, $seconds)) {
            return $payment;
        }

        try {
            return $this->payments->refresh($payment);
        } catch (ValidationException|PaymentException|GatewayException) {
            return $payment->fresh() ?? $payment;
        }
    }

    /** The subscriber whose credentials may be shown for this payment. */
    public function confirmedSubscriber(Payment $payment): ?Subscriber
    {
        if ($payment->status !== PaymentStatus::Confirmed || $payment->applied_at === null) {
            return null;
        }

        return Subscriber::query()
            ->where('account_id', $payment->account_id)
            ->find($payment->subscriber_id);
    }

    private function createSubscriber(CaptivePortal $portal, Package $package, string $phone): Subscriber
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->subscribers->create([
                    'type' => SubscriberType::Hotspot,
                    'name' => 'Hotspot '.$phone,
                    'username' => $this->settings->username($portal->account),
                    'phone' => $phone,
                    'package_id' => $package->getKey(),
                    'mikrotik_device_id' => $portal->router->getKey(),
                ]);
            } catch (ValidationException $e) {
                if ($attempt >= 3 || ! array_key_exists('username', $e->errors())) {
                    throw $e;
                }
            }
        }
    }

    private function discard(Subscriber $subscriber): void
    {
        $hasPayment = Payment::query()
            ->where('account_id', $subscriber->account_id)
            ->where('subscriber_id', $subscriber->getKey())
            ->exists();

        if (! $hasPayment) {
            $this->subscribers->delete($subscriber);
        }
    }
}
