<?php

namespace App\Listeners\Messaging;

use App\Enums\MessageEvent;
use App\Events\PaymentConfirmed;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Messaging\EventNotifier;

class SendPaymentReceivedMessage
{
    public function __construct(private readonly EventNotifier $notifier) {}

    public function notify(PaymentConfirmed $event): void
    {
        $paymentId = $event->payment->getKey();

        $this->notifier->run((int) $event->payment->account_id, MessageEvent::PaymentReceived, function (EventNotifier $notifier) use ($paymentId): void {
            $payment = Payment::query()->with('package')->find($paymentId);

            if ($payment === null || $payment->subscriber_id === null) {
                return;
            }

            $subscriber = Subscriber::query()->find($payment->subscriber_id);

            if ($subscriber === null) {
                return;
            }

            $variables = [
                'amount' => $payment->amount()->format(),
                'reference' => $payment->receipt_number ?: $payment->reference,
            ];

            if ($payment->package !== null) {
                $variables['package'] = $payment->package->name;
            }

            $notifier->send($subscriber, MessageEvent::PaymentReceived, "payment_received:{$payment->getKey()}", $variables);
        });
    }
}
