<?php

namespace App\Listeners\Messaging;

use App\Enums\InvoiceStatus;
use App\Enums\MessageEvent;
use App\Events\InvoiceIssued;
use App\Models\Invoice;
use App\Models\Subscriber;
use App\Services\Messaging\EventNotifier;
use App\Services\Messaging\MessageTemplates;
use App\Tenancy\TenantContext;

class SendInvoiceIssuedMessage
{
    public function __construct(
        private readonly EventNotifier $notifier,
        private readonly MessageTemplates $templates,
        private readonly TenantContext $tenant,
    ) {}

    public function notify(InvoiceIssued $event): void
    {
        $invoiceId = $event->invoice->getKey();

        $this->notifier->run((int) $event->invoice->account_id, MessageEvent::InvoiceIssued, function (EventNotifier $notifier) use ($invoiceId): void {
            $invoice = Invoice::query()->with('package')->find($invoiceId);

            if ($invoice === null || $invoice->subscriber_id === null || $invoice->status === InvoiceStatus::Cancelled) {
                return;
            }

            $subscriber = Subscriber::query()->find($invoice->subscriber_id);

            if ($subscriber === null) {
                return;
            }

            $variables = [
                'invoice_number' => $invoice->number,
                'amount' => $invoice->total()->format(),
                'due_at' => $invoice->due_at === null ? 'on receipt' : $this->templates->time($invoice->due_at, $this->tenant->account()),
            ];

            if ($invoice->package !== null) {
                $variables['package'] = $invoice->package->name;
            }

            $notifier->send($subscriber, MessageEvent::InvoiceIssued, "invoice_issued:{$invoice->getKey()}", $variables);
        });
    }
}
