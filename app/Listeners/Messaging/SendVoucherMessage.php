<?php

namespace App\Listeners\Messaging;

use App\Enums\MessageEvent;
use App\Events\VoucherRedeemed;
use App\Models\Subscriber;
use App\Models\Voucher;
use App\Services\Messaging\EventNotifier;

class SendVoucherMessage
{
    public function __construct(private readonly EventNotifier $notifier) {}

    public function notify(VoucherRedeemed $event): void
    {
        $accountId = (int) $event->voucher->account_id;

        if ((int) $event->subscriber->account_id !== $accountId) {
            return;
        }

        $voucherId = $event->voucher->getKey();
        $subscriberId = $event->subscriber->getKey();

        $this->notifier->run($accountId, MessageEvent::VoucherIssued, function (EventNotifier $notifier) use ($voucherId, $subscriberId): void {
            $voucher = Voucher::query()->with('package')->find($voucherId);
            $subscriber = Subscriber::query()->find($subscriberId);

            if ($voucher === null || $subscriber === null) {
                return;
            }

            $variables = ['voucher_code' => $voucher->code];

            if ($voucher->package !== null) {
                $variables['package'] = $voucher->package->name;
            }

            $notifier->send($subscriber, MessageEvent::VoucherIssued, "voucher_redeemed:{$voucher->getKey()}", $variables);
        });
    }
}
