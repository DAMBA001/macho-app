<?php

namespace App\Services\Workspace;

use App\Contracts\AuditLogger;
use App\Models\Account;
use App\Tenancy\TenantContext;
use DateTimeZone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class WorkspaceSettings
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function account(): Account
    {
        return $this->tenant->account();
    }

    /** @return list<string> */
    public function currencies(Account $account): array
    {
        $currencies = array_merge(
            array_column(config('workspace.countries'), 'currency'),
            array_keys(config('billing.currency_exponents', [])),
            [(string) $account->currency],
        );
        $currencies = array_values(array_unique(array_filter($currencies)));
        sort($currencies);

        return $currencies;
    }

    /** @return list<string> */
    public function timezones(Account $account): array
    {
        $timezones = DateTimeZone::listIdentifiers();

        if (filled($account->timezone) && ! in_array($account->timezone, $timezones, true)) {
            $timezones[] = $account->timezone;
        }

        return $timezones;
    }

    public function currencyLocked(Account $account): bool
    {
        // Archived packages and other billing records still hold amounts in this currency.
        foreach (['packages', 'payments', 'invoices', 'ledger_entries', 'expenses', 'equipment'] as $table) {
            if (DB::table($table)->where('account_id', $account->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(array $data, ?UploadedFile $logo = null, bool $removeLogo = false): Account
    {
        $accountId = $this->tenant->require();
        $newLogo = $logo ? $this->storeLogo($accountId, $logo) : null;
        $obsoleteLogo = null;

        try {
            $account = DB::transaction(function () use ($accountId, $data, $newLogo, $removeLogo, &$obsoleteLogo): Account {
                $account = Account::query()->lockForUpdate()->findOrFail($accountId);

                $currency = $data['currency'] ?? $account->currency;

                if ($currency !== $account->currency && $this->currencyLocked($account)) {
                    throw ValidationException::withMessages([
                        'currency' => 'Currency cannot change once packages or billing records exist.',
                    ]);
                }

                $account->fill([
                    'company_name' => $data['name'],
                    'brand_name' => $data['name'],
                    'brand_color' => $data['brand_color'] ?? null,
                    'support_phone' => $data['support_phone'] ?? null,
                    'support_email' => $data['support_email'] ?? null,
                    'terms' => $this->plainText($data['terms'] ?? null),
                    'timezone' => $data['timezone'],
                    'currency' => $currency,
                ]);

                if ($newLogo !== null || $removeLogo) {
                    $obsoleteLogo = $account->logo_path;
                    $account->logo_path = $newLogo;
                }

                $changes = $account->getDirty();

                if ($changes === []) {
                    return $account;
                }

                $old = [];
                foreach (array_keys($changes) as $key) {
                    $old[$key] = $account->getOriginal($key);
                }

                $account->save();
                $this->audit->record('workspace.settings.updated', $account, $old, $changes);

                return $account;
            });
        } catch (Throwable $exception) {
            $this->deleteLogo($accountId, $newLogo);

            throw $exception;
        }

        $this->deleteLogo($accountId, $obsoleteLogo);

        return $account;
    }

    /**
     * Return the stored extension for a raster image, or null when the file is not one.
     */
    public function logoExtension(UploadedFile $file): ?string
    {
        $info = @getimagesize($file->getRealPath());

        if ($info === false) {
            return null;
        }

        $types = config('workspace.logo.types');
        $mime = $info['mime'] ?? '';

        if (! isset($types[$mime]) || $file->getMimeType() !== $mime) {
            return null;
        }

        $limit = (int) config('workspace.logo.max_dimension');

        if ($info[0] < 1 || $info[1] < 1 || $info[0] > $limit || $info[1] > $limit) {
            return null;
        }

        return $types[$mime];
    }

    public function normalizePhone(string $phone, Account $account): ?string
    {
        $value = preg_replace('/[\s().\-]/', '', trim($phone));

        if (str_starts_with($value, '00')) {
            $value = '+'.substr($value, 2);
        }

        if (! str_starts_with($value, '+')) {
            $dial = config('workspace.countries.'.$account->country_code.'.dial');

            if ($dial === null || ! ctype_digit($value)) {
                return null;
            }

            if (str_starts_with($value, '0') && $account->country_code !== 'IT') {
                $value = substr($value, 1);
            } elseif (str_starts_with($value, $dial) && strlen($value) >= 11) {
                $value = substr($value, strlen($dial));
            }

            $value = '+'.$dial.$value;
        }

        return preg_match('/^\+[1-9]\d{7,14}$/D', $value) ? $value : null;
    }

    public function plainText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1\s*>/is', '', $text);
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<\/(p|div|li|h[1-6])\s*>/i', "\n", $text);
        // Remove markup tags while keeping comparisons such as "a < b".
        $text = preg_replace('/<!--.*?-->|<\/?[a-z!][^>]*>/is', '', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    private function storeLogo(int $accountId, UploadedFile $file): string
    {
        $extension = $this->logoExtension($file)
            ?? throw ValidationException::withMessages(['logo' => 'Upload a PNG, JPEG or WebP image.']);

        $path = Storage::disk(config('workspace.logo.disk'))->putFileAs(
            $this->logoDirectory($accountId),
            $file,
            Str::uuid()->toString().'.'.$extension,
        );

        if ($path === false) {
            throw new RuntimeException('The workspace logo could not be stored.');
        }

        return $path;
    }

    private function deleteLogo(int $accountId, ?string $path): void
    {
        if ($path !== null && str_starts_with($path, $this->logoDirectory($accountId).'/')) {
            Storage::disk(config('workspace.logo.disk'))->delete($path);
        }
    }

    private function logoDirectory(int $accountId): string
    {
        return 'workspace/'.$accountId;
    }
}
