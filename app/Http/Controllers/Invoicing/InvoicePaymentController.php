<?php

namespace App\Http\Controllers\Invoicing;

use App\Contracts\PaymentService;
use App\Data\PaymentRequest;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use App\Support\Money;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class InvoicePaymentController extends Controller
{
    private const METHODS = [PaymentMethod::MobileMoney, PaymentMethod::Cash, PaymentMethod::Bank];

    public function __construct(private readonly PaymentService $payments) {}

    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(array_map(fn (PaymentMethod $m) => $m->value, self::METHODS))],
            'amount' => ['required', 'string', 'max:24'],
            'payer_phone' => ['nullable', 'string', 'max:32'],
            'receipt_number' => ['nullable', 'string', 'max:64'],
            'submission_token' => ['nullable', 'uuid'],
        ]);

        $method = PaymentMethod::from($data['method']);
        $mobile = $method === PaymentMethod::MobileMoney;
        $token = $data['submission_token'] ?? null;

        try {
            $amount = Money::fromDecimal(str_replace(',', '', $data['amount']), $invoice->currency);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        try {
            $payment = Cache::lock('invoicing:pay:'.$invoice->account_id.':'.$invoice->id, 60)->block(15, function () use ($invoice, $data, $method, $mobile, $token, $amount) {
                $key = $token === null ? null : 'invoicing:payment:'.$invoice->account_id.':'.$invoice->id.':'.$token;

                if ($key !== null && ($id = Cache::get($key)) !== null && ($existing = Payment::query()->find($id))) {
                    return $existing;
                }

                $invoice = Invoice::query()->findOrFail($invoice->id);

                if (! $invoice->isOpen()) {
                    throw ValidationException::withMessages(['amount' => 'This invoice is already settled or cancelled.']);
                }

                $balance = $invoice->balance();

                if ($amount->minor <= 0) {
                    throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
                }

                if ($amount->minor > $balance->minor) {
                    throw ValidationException::withMessages(['amount' => 'The amount cannot be more than the balance of '.$balance->format().'.']);
                }

                $paymentRequest = new PaymentRequest(
                    amount: $amount,
                    method: $method,
                    purpose: PaymentPurpose::Invoice,
                    invoice: $invoice,
                    payerPhone: $mobile ? ($data['payer_phone'] ?? null) : null,
                    channel: 'console',
                    renewsService: $invoice->renews_service,
                    receiptNumber: $mobile ? null : ($data['receipt_number'] ?? null),
                    metadata: $token === null ? [] : ['idempotency_key' => 'invoice-'.$invoice->id.'-'.$token],
                );

                $payment = $mobile ? $this->payments->initiate($paymentRequest) : $this->payments->recordManual($paymentRequest);

                if ($key !== null) {
                    Cache::put($key, $payment->id, now()->addDay());
                }

                return $payment;
            });
        } catch (PaymentException|GatewayException $e) {
            throw ValidationException::withMessages(['method' => $e->getMessage()]);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['method' => 'Another payment for this invoice is still being processed. Reload the page before trying again.']);
        }

        [$flash, $message] = match ($payment->status) {
            PaymentStatus::Confirmed => ['success', 'Payment of '.$payment->amount()->format().' received.'],
            PaymentStatus::Pending => ['success', 'Payment prompt sent. Waiting for the payer to approve it.'],
            default => ['error', 'The payment was not completed: '.($payment->failure_reason ?: 'please try again.')],
        };

        return redirect()->route('invoices.show', $invoice)->with($flash, $message);
    }

    public function refresh(Invoice $invoice, Payment $payment): RedirectResponse
    {
        abort_unless((int) $payment->invoice_id === (int) $invoice->id, 404);

        try {
            $payment = $this->payments->refresh($payment);
        } catch (PaymentException|GatewayException $e) {
            return redirect()->route('invoices.show', $invoice)->with('error', $e->getMessage());
        }

        $message = $payment->isPending()
            ? 'The payment is still pending.'
            : 'Payment is now '.$payment->status->value.'.';

        return redirect()->route('invoices.show', $invoice)->with('success', $message);
    }
}
