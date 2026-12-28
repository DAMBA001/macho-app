<?php

namespace App\Services\Invoicing;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Payment;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Builds the branded invoice and receipt documents and renders them to PDF. */
class BillingDocuments
{
    public function __construct(private readonly InvoicingSettings $settings) {}

    /** @return array{name: string, color: string, logo: ?string, contact: list<string>, terms: ?string, timezone: string} */
    public function brand(Account $account): array
    {
        $contact = array_values(array_filter([
            trim(implode(', ', array_filter([$account->city, $account->country]))),
            $account->support_phone ?: $account->phone,
            $account->support_email ?: $account->email,
        ], 'filled'));

        return [
            'name' => $account->displayName(),
            'color' => $account->brandColor() ?? (string) config('workspace.default_brand_color', '#0891b2'),
            'logo' => $account->logoUrl(),
            'contact' => $contact,
            'terms' => filled($account->terms) ? (string) $account->terms : null,
            'timezone' => $this->settings->timezone($account),
        ];
    }

    public function invoicePdf(Invoice $invoice, Account $account): Response
    {
        $invoice->loadMissing(['subscriber', 'package']);
        $invoice->load(['items' => fn ($items) => $items->orderBy('id')]);

        return $this->download('invoicing.pdf.invoice', [
            'invoice' => $invoice,
            'brand' => $this->pdfBrand($account),
        ], $invoice->number);
    }

    public function receiptPdf(Payment $payment, Account $account): Response
    {
        $payment->loadMissing(['subscriber', 'package', 'invoice']);

        return $this->download('invoicing.pdf.receipt', [
            'payment' => $payment,
            'brand' => $this->pdfBrand($account),
        ], 'receipt-'.self::receiptReference($payment));
    }

    public static function receiptReference(Payment $payment): string
    {
        return (string) ($payment->receipt_number ?: $payment->reference);
    }

    public function render(string $html): string
    {
        $dompdf = new Dompdf($this->options());
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper((string) config('invoicing.pdf.paper', 'A4'));
        $dompdf->render();

        return (string) $dompdf->output();
    }

    public function options(): Options
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols(['data://']);
        $options->setChroot([storage_path('framework')]);
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsFontSubsettingEnabled(true);

        return $options;
    }

    /** The workspace logo as a data URI, so the PDF never fetches it. */
    public function logoData(Account $account): ?string
    {
        if (blank($account->logo_path)) {
            return null;
        }

        try {
            $disk = Storage::disk((string) config('workspace.logo.disk', 'public'));

            if (! $disk->exists($account->logo_path)) {
                return null;
            }

            $bytes = (string) $disk->get($account->logo_path);
            $info = @getimagesizefromstring($bytes);
            $mime = $info['mime'] ?? null;

            if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                return null;
            }

            $image = @imagecreatefromstring($bytes);

            if ($image === false) {
                return null;
            }

            $max = max(64, (int) config('invoicing.pdf.logo_max_pixels', 400));
            [$width, $height] = [imagesx($image), imagesy($image)];

            if (max($width, $height) > $max) {
                $scale = $max / max($width, $height);
                $resized = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                imagecopyresampled($resized, $image, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $width, $height);
                $image = $resized;
            }

            imagesavealpha($image, true);
            ob_start();
            imagepng($image);
            $png = (string) ob_get_clean();

            return 'data:image/png;base64,'.base64_encode($png);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function pdfBrand(Account $account): array
    {
        return ['logo' => $this->logoData($account)] + $this->brand($account);
    }

    private function download(string $view, array $data, string $name): Response
    {
        $pdf = $this->render(view($view, $data)->render());
        $filename = (Str::slug($name) ?: 'document').'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
