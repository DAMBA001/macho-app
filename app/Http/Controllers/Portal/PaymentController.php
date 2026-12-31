<?php

namespace App\Http\Controllers\Portal;

use App\Contracts\VoucherService;
use App\Models\Payment;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use App\Services\Portal\PortalAudit;
use App\Services\Portal\PortalContext;
use App\Services\Portal\PortalPayments;
use App\Services\Subscribers\SubscriberActionException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PaymentController extends PortalController
{
    public function __construct(
        private readonly PortalPayments $payments,
        private readonly PortalAudit $audit,
    ) {}

    public function renew(Request $request): View
    {
        $portal = $this->portal($request);

        return view('portal.renew', [
            'package' => $portal->package(),
            'offer' => $this->payments->renewalOffer($portal),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function storeRenewal(Request $request): RedirectResponse
    {
        $portal = $this->portal($request);

        return $this->start($request, $portal, $portal->url('renew'),
            fn (string $phone, ?string $token) => $this->payments->renew($portal, $phone, $token));
    }

    public function payInvoice(Request $request, string $invoice): RedirectResponse
    {
        $portal = $this->portal($request);
        $model = $portal->invoices()->findOrFail((int) $invoice);

        return $this->start($request, $portal, $portal->url('invoices.show', ['invoice' => $model->getKey()]),
            fn (string $phone, ?string $token) => $this->payments->payInvoice($portal, $model, $phone, $token));
    }

    public function show(Request $request, string $payment): View
    {
        $portal = $this->portal($request);
        $model = $this->payments->refresh($portal->payments()->findOrFail((int) $payment));
        $model->load(['package', 'invoice']);
        $portal->subscriber()->refresh();

        return view('portal.payment', [
            'payment' => $model,
            'pollSeconds' => (int) config('portal.polling.seconds', 3),
            'pollTimeout' => (int) config('portal.polling.timeout_minutes', 10) * 60,
        ]);
    }

    public function status(Request $request, string $payment): JsonResponse
    {
        $model = $this->payments->refresh($this->portal($request)->payments()->findOrFail((int) $payment));

        return response()->json([
            'status' => $model->status->value,
            'settled' => ! $model->isPending(),
        ]);
    }

    public function voucher(Request $request, VoucherService $vouchers): RedirectResponse
    {
        $portal = $this->portal($request);
        $back = $portal->url('renew');

        $data = $this->validated($request, $back, [
            'code' => ['required', 'string', 'max:64'],
        ], [
            'code.required' => 'Enter your voucher code.',
            'code.string' => 'This voucher code is not valid.',
            'code.max' => 'This voucher code is not valid.',
        ]);

        if ($data instanceof RedirectResponse) {
            return $data;
        }

        try {
            $vouchers->redeem(trim($data['code']), $portal->subscriber(), $portal->router());
        } catch (ValidationException $e) {
            $message = $e->errors()['code'][0] ?? $this->firstError($e, 'This voucher could not be used.');

            return $this->failed($request, $back, ['code' => $message]);
        } catch (SubscriberActionException $e) {
            return $this->failed($request, $back, ['code' => $e->getMessage()]);
        }

        $this->audit->record($portal, 'voucher.redeemed');

        return $this->to($portal, 'home')->with('portal_status', 'Voucher redeemed. Your service has been extended.');
    }

    /** @param  Closure(string, ?string): Payment  $start */
    private function start(Request $request, PortalContext $portal, string $back, Closure $start): RedirectResponse
    {
        $data = $this->validated($request, $back, [
            'payer_phone' => ['required', 'string', 'max:40'],
            'submission_token' => ['nullable', 'uuid'],
        ], [
            'payer_phone.required' => 'Enter the mobile money number to pay with.',
            'payer_phone.string' => 'Enter a valid phone number.',
            'submission_token.uuid' => 'Reload the page and try again.',
        ]);

        if ($data instanceof RedirectResponse) {
            return $data;
        }

        try {
            $phone = $this->payments->phone($portal, $data['payer_phone']);
            $payment = $start($phone, $data['submission_token'] ?? null);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $field = isset($errors['payer_phone']) || isset($errors['phone']) ? 'payer_phone' : 'payment';

            return $this->failed($request, $back, [$field => $this->firstError($e, 'The payment could not be started.')], ['payer_phone']);
        } catch (PaymentException|GatewayException) {
            return $this->failed($request, $back, ['payment' => 'Mobile money payments are unavailable right now. Please try again later.'], ['payer_phone']);
        }

        return $this->to($portal, 'payments.show', ['payment' => $payment->getKey()]);
    }
}
