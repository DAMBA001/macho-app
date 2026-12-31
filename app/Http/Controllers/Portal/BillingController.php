<?php

namespace App\Http\Controllers\Portal;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\Invoicing\BillingDocuments;
use App\Services\Portal\PortalContext;
use App\Services\Portal\PortalPayments;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

class BillingController extends PortalController
{
    public function index(Request $request): View
    {
        $portal = $this->portal($request);
        $perPage = (int) config('portal.per_page', 15);

        return view('portal.billing', [
            'invoices' => $portal->invoices()->latest('id')->paginate($perPage, ['*'], 'invoices')->withQueryString(),
            'receipts' => $portal->payments()
                ->where('status', PaymentStatus::Confirmed->value)
                ->with('package')
                ->latest('id')
                ->paginate($perPage, ['*'], 'receipts')
                ->withQueryString(),
        ]);
    }

    public function invoice(Request $request, string $invoice, PortalPayments $payments): View
    {
        $portal = $this->portal($request);
        $model = $portal->invoices()->with(['package', 'items' => fn ($items) => $items->orderBy('id')])->findOrFail((int) $invoice);

        return view('portal.invoice', [
            'invoice' => $model,
            'payable' => $payments->canPayInvoice($portal, $model),
            'receipts' => $portal->payments()
                ->where('invoice_id', $model->getKey())
                ->where('status', PaymentStatus::Confirmed->value)
                ->latest('id')
                ->get(),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function invoicePdf(Request $request, string $invoice, BillingDocuments $documents): Response
    {
        $portal = $this->portal($request);

        return $documents->invoicePdf($portal->invoices()->findOrFail((int) $invoice), $portal->account);
    }

    public function receipt(Request $request, string $payment): View
    {
        $model = $this->confirmed($this->portal($request), $payment);
        $model->load(['package', 'invoice']);

        return view('portal.receipt', [
            'payment' => $model,
            'reference' => BillingDocuments::receiptReference($model),
        ]);
    }

    public function receiptPdf(Request $request, string $payment, BillingDocuments $documents): Response
    {
        $portal = $this->portal($request);

        return $documents->receiptPdf($this->confirmed($portal, $payment), $portal->account);
    }

    private function confirmed(PortalContext $portal, string $payment): Payment
    {
        return $portal->payments()->where('status', PaymentStatus::Confirmed->value)->findOrFail((int) $payment);
    }
}
