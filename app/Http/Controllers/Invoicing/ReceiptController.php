<?php

namespace App\Http\Controllers\Invoicing;

use App\Contracts\AuditLogger;
use App\Contracts\Messenger;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Invoicing\BillingDocuments;
use App\Services\Invoicing\InvoicingSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReceiptController extends Controller
{
    public function __construct(
        private readonly BillingDocuments $documents,
        private readonly InvoicingSettings $settings,
    ) {}

    public function show(Payment $payment): View
    {
        $this->ensureConfirmed($payment);
        $payment->load(['subscriber', 'package', 'invoice']);

        return view('invoicing.receipt', [
            'payment' => $payment,
            'reference' => BillingDocuments::receiptReference($payment),
            'brand' => $this->documents->brand($this->settings->account()),
            'submissionToken' => (string) Str::uuid(),
        ]);
    }

    public function pdf(Payment $payment): Response
    {
        $this->ensureConfirmed($payment);

        return $this->documents->receiptPdf($payment, $this->settings->account());
    }

    public function resend(Request $request, Payment $payment, Messenger $messenger, AuditLogger $audit): RedirectResponse
    {
        $this->ensureConfirmed($payment);
        $data = $request->validate(['submission_token' => ['nullable', 'uuid']]);
        $back = redirect()->route('receipts.show', $payment);

        $subscriber = $payment->subscriber;

        if ($subscriber === null || $subscriber->trashed()) {
            return $back->with('error', 'This payment has no active subscriber to send the receipt to.');
        }

        $token = $data['submission_token'] ?? (string) Str::uuid();

        try {
            $message = $messenger->notify($subscriber, MessageEvent::PaymentReceived, [
                'amount' => $payment->amount()->format(),
                'reference' => BillingDocuments::receiptReference($payment),
            ], "receipt_resend:{$payment->id}:{$token}");
        } catch (ValidationException $e) {
            return $back->with('error', 'The receipt could not be sent: '.$e->validator->errors()->first());
        }

        if ($message === null) {
            return $back->with('error', 'The receipt could not be sent. Check that the subscriber has a phone number and that the payment received message is turned on.');
        }

        $message->refresh();

        if ($message->status === MessageStatus::Failed) {
            return $back->with('error', 'The receipt SMS failed to send. Check the message log for details.');
        }

        $audit->record('receipt.resent', $payment, [], [], ['message_id' => $message->id]);

        return $back->with('success', "Receipt sent by SMS to {$message->recipient}.");
    }

    private function ensureConfirmed(Payment $payment): void
    {
        abort_unless($payment->status === PaymentStatus::Confirmed, 404, 'Receipts are only available for confirmed payments.');
    }
}
