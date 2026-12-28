<?php

namespace App\Services\Vouchers;

use App\Contracts\AuditLogger;
use App\Contracts\SubscriberService;
use App\Contracts\VoucherService;
use App\Data\VoucherBatchRequest;
use App\Enums\AuditSource;
use App\Enums\ServiceExtensionReason;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Enums\VoucherStatus;
use App\Events\VoucherRedeemed;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\Hotspot\HotspotSettings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class VoucherManager implements VoucherService
{
    private const INSERT_CHUNK = 200;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SubscriberService $subscribers,
        private readonly AuditLogger $audit,
        private readonly VoucherCodes $codes,
        private readonly VoucherPackages $packages,
        private readonly HotspotSettings $hotspot,
    ) {}

    public function generate(VoucherBatchRequest $request): VoucherBatch
    {
        $account = $this->tenant->account();
        $accountId = (int) $account->id;

        $package = $request->package->exists
            ? Package::withTrashed()->where('account_id', $accountId)->find($request->package->getKey())
            : null;

        if ($package === null) {
            throw ValidationException::withMessages(['package_id' => 'Choose a package.']);
        }

        if ($problem = $this->packages->problem($package)) {
            throw ValidationException::withMessages(['package_id' => $problem]);
        }

        $prefix = $this->validateBatch($request);
        $expiresAt = $request->expiresAt?->utc()->startOfSecond();
        $now = $this->now();
        $timezone = $account->timezone ?: config('billing.defaults.timezone');
        $name = trim((string) $request->name) ?: $package->name.' '.$now->setTimezone($timezone)->format('j M Y H:i');

        try {
            return DB::transaction(function () use ($request, $accountId, $package, $prefix, $expiresAt, $now, $name) {
                $this->lockGeneration($accountId);

                $batch = VoucherBatch::query()->create([
                    'account_id' => $accountId,
                    'package_id' => $package->id,
                    'created_by' => $this->actorId($accountId),
                    'name' => Str::limit($name, 255, ''),
                    'quantity' => $request->quantity,
                    'unit_price_minor' => $package->price_minor,
                    'currency' => strtoupper($package->currency),
                    'expires_at' => $expiresAt,
                ]);

                $this->insertCodes($batch, $request, $prefix, $expiresAt, $now);

                $this->audit->record('voucher_batch.created', $batch, [], [
                    'name' => $batch->name,
                    'package_id' => $package->id,
                    'quantity' => $batch->quantity,
                    'unit_price_minor' => $batch->unit_price_minor,
                    'currency' => $batch->currency,
                    'expires_at' => $expiresAt?->toIso8601String(),
                ], [
                    'code_type' => $request->numericOnly ? 'numeric' : 'alphanumeric',
                    'length' => $request->length,
                    'prefix' => $prefix === '' ? null : $prefix,
                ]);

                return $batch;
            });
        } catch (QueryException $e) {
            // Query exceptions carry their bindings, which would expose codes in logs.
            throw new RuntimeException('Could not generate the voucher batch (SQLSTATE '.$e->getCode().').');
        }
    }

    public function redeem(string $code, ?Subscriber $subscriber = null, ?MikrotikDevice $router = null, ?string $macAddress = null): Subscriber
    {
        $accountId = $this->tenant->id();
        $normalized = $this->codes->normalize($code);

        if ($accountId === null || $normalized === null) {
            throw $this->refuse('This voucher code is not valid.');
        }

        $redeemed = null;
        $level = DB::transactionLevel();

        try {
            return DB::transaction(function () use ($accountId, $normalized, $subscriber, $router, $macAddress, &$redeemed) {
                return $redeemed = $this->redeemLocked($accountId, $normalized, $subscriber, $router, $macAddress);
            });
        } catch (Throwable $e) {
            // A listener that fails after the commit must not report the redemption as failed.
            if ($redeemed !== null && $level === 0 && $this->committed($accountId, $normalized, $redeemed)) {
                Log::error('A listener failed after a voucher redemption.', ['exception' => $e::class]);

                return $redeemed;
            }

            throw $this->translate($e);
        }
    }

    private function redeemLocked(int $accountId, string $code, ?Subscriber $subscriber, ?MikrotikDevice $router, ?string $macAddress): Subscriber
    {
        $voucher = Voucher::query()
            ->where('account_id', $accountId)
            ->where('code', $code)
            ->lockForUpdate()
            ->first();

        if ($voucher === null) {
            throw $this->refuse('This voucher code is not valid.');
        }

        $now = $this->now();

        match ($voucher->effectiveStatus($now)) {
            VoucherStatus::Unused => null,
            VoucherStatus::Redeemed => throw $this->refuse('This voucher has already been used.'),
            VoucherStatus::Expired => throw $this->refuse('This voucher has expired.'),
            VoucherStatus::Void => throw $this->refuse('This voucher is no longer valid.'),
        };

        $package = Package::withTrashed()->where('account_id', $accountId)->find($voucher->package_id);

        if ($package === null || $this->packages->problem($package) !== null) {
            throw $this->refuse('The package for this voucher is no longer available.');
        }

        if ($router !== null) {
            $router = $this->owned($router, $accountId) ? MikrotikDevice::query()->where('account_id', $accountId)->find($router->getKey()) : null;

            if ($router === null || ! $package->isAvailableOn($router)) {
                throw $this->refuse('This voucher cannot be used on this network.');
            }
        }

        if ($subscriber !== null) {
            $subscriber = $this->existingSubscriber($subscriber, $accountId, $package, $router);
        } else {
            $subscriber = $this->newSubscriber($package, $router);
        }

        $mac = $this->mac($macAddress);

        $voucher->forceFill([
            'status' => VoucherStatus::Redeemed,
            'subscriber_id' => $subscriber->id,
            'redeemed_at' => $now,
            'redeemed_mac' => $mac,
        ])->save();

        $extension = $this->subscribers->renew($subscriber, $package, ServiceExtensionReason::Voucher, $voucher);

        $this->audit->record('voucher.redeemed', $voucher, ['status' => VoucherStatus::Unused->value], [
            'status' => VoucherStatus::Redeemed->value,
            'subscriber_id' => $subscriber->id,
            'redeemed_mac' => $mac,
        ], [
            'voucher_batch_id' => $voucher->voucher_batch_id,
            'package_id' => $package->id,
            'mikrotik_device_id' => $router?->id,
            'service_extension_id' => $extension->id,
        ], $this->actorId($accountId) === null ? AuditSource::Portal : AuditSource::User);

        VoucherRedeemed::dispatch($voucher, $subscriber);

        return $subscriber;
    }

    private function existingSubscriber(Subscriber $given, int $accountId, Package $package, ?MikrotikDevice $router): Subscriber
    {
        $subscriber = $this->owned($given, $accountId)
            ? Subscriber::query()->where('account_id', $accountId)->lockForUpdate()->find($given->getKey())
            : null;

        if ($subscriber === null) {
            throw $this->refuse('This voucher cannot be used on this account.');
        }

        if ($subscriber->status !== SubscriberStatus::Active) {
            throw $this->refuse('This account is '.$subscriber->status->value.' and cannot redeem vouchers.');
        }

        if (! $package->supports($subscriber->type)) {
            throw $this->refuse('This voucher is for a different type of service.');
        }

        if ($router === null && $subscriber->mikrotik_device_id !== null) {
            $home = MikrotikDevice::query()->where('account_id', $accountId)->find($subscriber->mikrotik_device_id);

            if ($home !== null && ! $package->isAvailableOn($home)) {
                throw $this->refuse('This voucher cannot be used on this network.');
            }
        }

        return $subscriber;
    }

    private function newSubscriber(Package $package, ?MikrotikDevice $router): Subscriber
    {
        if (! $package->supports(SubscriberType::Hotspot)) {
            throw $this->refuse('This voucher must be redeemed on an existing account.');
        }

        if ($router === null && $package->routers()->exists()) {
            throw $this->refuse('Redeem this voucher on one of the networks it is sold for.');
        }

        return $this->subscribers->create([
            'type' => SubscriberType::Hotspot,
            'name' => (string) config('vouchers.subscriber_name'),
            'username' => $this->hotspot->username($this->tenant->account()),
            'package_id' => $package->id,
            'mikrotik_device_id' => $router?->id,
        ]);
    }

    private function committed(int $accountId, string $code, Subscriber $subscriber): bool
    {
        try {
            return Voucher::query()
                ->where('account_id', $accountId)
                ->where('code', $code)
                ->where('status', VoucherStatus::Redeemed->value)
                ->where('subscriber_id', $subscriber->id)
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private function translate(Throwable $e): ValidationException
    {
        if ($e instanceof ValidationException) {
            $message = collect($e->errors())->flatten()->first();

            return $this->refuse(is_string($message) && $message !== '' ? $message : 'This voucher could not be redeemed.');
        }

        if ($e instanceof DomainException) {
            return $this->refuse($e->getMessage() ?: 'This voucher could not be redeemed.');
        }

        if ($e instanceof ModelNotFoundException) {
            return $this->refuse('This voucher could not be redeemed.');
        }

        Log::error('Voucher redemption failed.', [
            'exception' => $e::class,
            'sqlstate' => $e instanceof QueryException ? $e->getCode() : null,
        ]);

        return $this->refuse('This voucher could not be redeemed right now. Please try again.');
    }

    private function validateBatch(VoucherBatchRequest $request): string
    {
        $max = max(1, (int) config('vouchers.max_batch_size'));

        if ($request->quantity < 1 || $request->quantity > $max) {
            throw ValidationException::withMessages(['quantity' => "Generate between 1 and {$max} vouchers at a time."]);
        }

        $min = $this->codes->minLength();
        $longest = $this->codes->maxLength();

        if ($request->length < $min || $request->length > $longest) {
            throw ValidationException::withMessages(['length' => "The code length must be between {$min} and {$longest}."]);
        }

        $prefix = strtoupper(trim((string) $request->prefix));
        $prefixMax = $this->codes->maxPrefixLength();

        if ($prefix !== '' && (! preg_match('/^[A-Z0-9]+$/D', $prefix) || strlen($prefix) > $prefixMax)) {
            throw ValidationException::withMessages(['prefix' => "Use up to {$prefixMax} letters or digits for the prefix."]);
        }

        if (strlen($prefix) + $request->length > $longest) {
            throw ValidationException::withMessages(['length' => "The prefix and code together can be at most {$longest} characters."]);
        }

        if ($this->codes->space($request->length, $request->numericOnly) < $request->quantity * 100) {
            throw ValidationException::withMessages(['length' => 'Use a longer code for a batch of this size.']);
        }

        if ($request->expiresAt !== null && $request->expiresAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['expires_at' => 'The expiry must be in the future.']);
        }

        if (mb_strlen(trim((string) $request->name)) > 255) {
            throw ValidationException::withMessages(['name' => 'Use 255 characters or fewer.']);
        }

        return $prefix;
    }

    private function insertCodes(VoucherBatch $batch, VoucherBatchRequest $request, string $prefix, ?CarbonImmutable $expiresAt, CarbonImmutable $now): void
    {
        $model = new Voucher;
        $stamp = $model->fromDateTime($now);
        $expiry = $expiresAt === null ? null : $model->fromDateTime($expiresAt);
        $remaining = $request->quantity;
        $attempts = 0;

        while ($remaining > 0) {
            if (++$attempts > 20) {
                throw ValidationException::withMessages(['length' => 'Too many codes of this length already exist. Use a longer code or another prefix.']);
            }

            $codes = [];
            while (count($codes) < $remaining) {
                $codes[$this->codes->generate($prefix, $request->length, $request->numericOnly)] = true;
            }

            foreach (array_chunk(array_map('strval', array_keys($codes)), self::INSERT_CHUNK) as $chunk) {
                $rows = array_map(fn (string $code) => [
                    'account_id' => $batch->account_id,
                    'voucher_batch_id' => $batch->id,
                    'package_id' => $batch->package_id,
                    'code' => $code,
                    'status' => VoucherStatus::Unused->value,
                    'expires_at' => $expiry,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ], $chunk);

                $remaining -= DB::table('vouchers')->insertOrIgnore($rows);
            }
        }
    }

    private function lockGeneration(int $accountId): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['voucher-codes:'.$accountId]);

            return;
        }

        Account::query()->whereKey($accountId)->lockForUpdate()->value('id');
    }

    private function mac(?string $value): ?string
    {
        $hex = strtoupper((string) preg_replace('/[:\-.]/', '', trim((string) $value)));

        return preg_match('/^[0-9A-F]{12}$/D', $hex) ? implode(':', str_split($hex, 2)) : null;
    }

    private function owned(Model $model, int $accountId): bool
    {
        return $model->exists && (int) $model->getAttribute('account_id') === $accountId;
    }

    private function actorId(int $accountId): ?int
    {
        $user = Auth::guard('web')->user();

        return $user !== null && (int) $user->getAttribute('account_id') === $accountId ? (int) $user->getAuthIdentifier() : null;
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['code' => $message]);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(now())->utc()->startOfSecond();
    }
}
