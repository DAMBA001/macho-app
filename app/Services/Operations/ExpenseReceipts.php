<?php

namespace App\Services\Operations;

use App\Models\Expense;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Keeps expense receipts on a private disk. */
class ExpenseReceipts
{
    public function disk(): Filesystem
    {
        return Storage::disk((string) config('operations.expenses.receipts.disk'));
    }

    public function maxKilobytes(): int
    {
        return max(1, (int) config('operations.expenses.receipts.max_kilobytes'));
    }

    /** The MIME type read from the file's contents, when it is an accepted type. */
    public function mimeOf(UploadedFile $file): ?string
    {
        if (! $file->isValid()) {
            return null;
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $extension = config('operations.expenses.receipts.types')[$mime] ?? null;

        if ($extension === null) {
            return null;
        }

        $given = strtolower($file->getClientOriginalExtension());
        $allowed = $extension === 'jpg' ? ['jpg', 'jpeg'] : [$extension];

        if (! in_array($given, $allowed, true)) {
            return null;
        }

        if ($mime === 'application/pdf') {
            return str_starts_with((string) file_get_contents($file->getRealPath(), false, null, 0, 5), '%PDF-') ? $mime : null;
        }

        return @getimagesize($file->getRealPath()) !== false ? $mime : null;
    }

    /** @return array{receipt_path: string, receipt_name: string, receipt_mime: string, receipt_size: int} */
    public function store(UploadedFile $file, int $accountId): array
    {
        $mime = $this->mimeOf($file);

        if ($mime === null) {
            throw ValidationException::withMessages(['receipt' => 'Upload a JPEG, PNG or WebP image, or a PDF.']);
        }

        if ($file->getSize() > $this->maxKilobytes() * 1024) {
            throw ValidationException::withMessages(['receipt' => 'This receipt is larger than the '.$this->maxKilobytes().' KB limit.']);
        }

        $extension = config('operations.expenses.receipts.types')[$mime];
        $path = $this->prefix($accountId).Str::uuid().'.'.$extension;
        $stream = fopen($file->getRealPath(), 'rb');

        try {
            $this->disk()->writeStream($path, $stream);
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['receipt' => 'The receipt could not be saved. Try again.']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [
            'receipt_path' => $path,
            'receipt_name' => $this->displayName($file->getClientOriginalName(), $extension),
            'receipt_mime' => $mime,
            'receipt_size' => (int) $file->getSize(),
        ];
    }

    public function delete(?string $path, int $accountId): void
    {
        if ($path === null || ! $this->owns($path, $accountId)) {
            return;
        }

        try {
            $this->disk()->delete($path);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function response(Expense $expense, bool $download = false): StreamedResponse
    {
        $path = $expense->receipt_path;
        $extension = config('operations.expenses.receipts.types')[$expense->receipt_mime] ?? null;

        abort_if($path === null || $extension === null || ! $this->owns($path, (int) $expense->account_id), 404);
        abort_unless($this->disk()->exists($path), 404);

        $inline = ! $download && $expense->receiptIsImage();
        $filename = 'expense-'.$expense->id.'-receipt.'.$extension;

        $headers = [
            'Content-Type' => $expense->receipt_mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ];

        return $this->disk()->response($path, $filename, $headers, $inline ? 'inline' : 'attachment');
    }

    private function prefix(int $accountId): string
    {
        return "accounts/{$accountId}/expense-receipts/";
    }

    private function owns(string $path, int $accountId): bool
    {
        return str_starts_with($path, $this->prefix($accountId)) && ! str_contains($path, '..');
    }

    private function displayName(string $original, string $extension): string
    {
        $base = pathinfo(basename(str_replace('\\', '/', $original)), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN ._()-]+/u', '', $base));

        return (Str::limit($base, 120, '') ?: 'receipt').'.'.$extension;
    }
}
