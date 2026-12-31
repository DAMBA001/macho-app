<?php

namespace App\Services\Vouchers;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Enums\VoucherStatus;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Removes and expires vouchers. */
class VoucherInventory
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function deleteVoucher(Voucher $voucher): void
    {
        $accountId = $this->tenant->require();

        DB::transaction(function () use ($voucher, $accountId) {
            $locked = Voucher::query()->where('account_id', $accountId)->lockForUpdate()->findOrFail($voucher->getKey());

            if (! $locked->isUsable()) {
                throw ValidationException::withMessages(['voucher' => 'Only unused vouchers can be deleted.']);
            }

            $this->audit->record('voucher.deleted', $locked, [
                'voucher_batch_id' => $locked->voucher_batch_id,
                'package_id' => $locked->package_id,
                'status' => $locked->status->value,
            ]);

            $locked->delete();
        });
    }

    public function deleteBatch(VoucherBatch $batch): void
    {
        $accountId = $this->tenant->require();

        DB::transaction(function () use ($batch, $accountId) {
            $locked = VoucherBatch::query()->where('account_id', $accountId)->lockForUpdate()->findOrFail($batch->getKey());

            $statuses = Voucher::query()
                ->where('account_id', $accountId)
                ->where('voucher_batch_id', $locked->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('status');

            if ($statuses->contains(VoucherStatus::Redeemed)) {
                throw ValidationException::withMessages(['batch' => 'A batch with redeemed vouchers cannot be deleted.']);
            }

            $this->audit->record('voucher_batch.deleted', $locked, [
                'name' => $locked->name,
                'package_id' => $locked->package_id,
                'quantity' => $locked->quantity,
                'unit_price_minor' => $locked->unit_price_minor,
                'currency' => $locked->currency,
            ], [], ['vouchers_deleted' => $statuses->count()]);

            Voucher::query()->where('account_id', $accountId)->where('voucher_batch_id', $locked->id)->delete();
            $locked->delete();
        });
    }

    /** Mark the active account's unused vouchers that are past their expiry. */
    public function expireDue(): int
    {
        $accountId = $this->tenant->require();

        return DB::transaction(function () use ($accountId) {
            $count = Voucher::query()
                ->where('account_id', $accountId)
                ->where('status', VoucherStatus::Unused->value)
                ->where('expires_at', '<=', now())
                ->update(['status' => VoucherStatus::Expired->value, 'updated_at' => now()]);

            if ($count > 0) {
                $this->audit->record('voucher.expired', null, [], ['status' => VoucherStatus::Expired->value], ['count' => $count], AuditSource::System);
            }

            return $count;
        });
    }

    /** @return list<int> */
    public static function accountsDue(TenantContext $tenant): array
    {
        return $tenant->acrossAccounts(fn () => Voucher::query()
            ->where('status', VoucherStatus::Unused->value)
            ->where('expires_at', '<=', now())
            ->distinct()
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }
}
