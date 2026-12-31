<?php

namespace App\Services\Payments;

use App\Contracts\Ledger;
use App\Enums\LedgerEntryType;
use App\Enums\PaymentStatus;
use App\Models\LedgerEntry;
use App\Models\Payment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseLedger implements Ledger
{
    public function __construct(private readonly PaymentActor $actor) {}

    public function postPayment(Payment $payment): LedgerEntry
    {
        $account = $this->actor->account();
        $this->actor->assertOwned($payment, $account);

        if ($payment->status !== PaymentStatus::Confirmed) {
            throw new PaymentException('Only confirmed payments can be posted to the ledger.');
        }

        if ($payment->amount_minor <= 0) {
            throw new PaymentException('A ledger payment must be a positive amount.');
        }

        return $this->once($account->id, 'payment:'.$payment->id, fn () => [
            'payment_id' => $payment->id,
            'subscriber_id' => $payment->subscriber_id,
            'invoice_id' => $payment->invoice_id,
            'user_id' => $payment->recorded_by ?? $this->actor->userId((int) $account->id),
            'type' => LedgerEntryType::Payment,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'description' => Str::limit(ucfirst(str_replace('_', ' ', $payment->method->value)).' payment '.$payment->reference, 255, ''),
            'occurred_at' => $payment->confirmed_at ?? now(),
        ]);
    }

    public function reverse(LedgerEntry $entry, string $reason): LedgerEntry
    {
        $account = $this->actor->account();
        $this->actor->assertOwned($entry, $account);

        $entry = LedgerEntry::query()->where('account_id', $account->id)->findOrFail($entry->getKey());

        if ($entry->type === LedgerEntryType::Reversal) {
            throw new PaymentException('A reversal entry cannot be reversed.');
        }

        return $this->once($account->id, 'reversal:'.$entry->id, fn () => [
            'payment_id' => $entry->payment_id,
            'subscriber_id' => $entry->subscriber_id,
            'invoice_id' => $entry->invoice_id,
            'reverses_entry_id' => $entry->id,
            'user_id' => $this->actor->userId((int) $account->id),
            'type' => LedgerEntryType::Reversal,
            'amount_minor' => -$entry->amount_minor,
            'currency' => $entry->currency,
            'description' => Str::limit('Reversal: '.trim($reason), 255, ''),
            'occurred_at' => now(),
        ]);
    }

    private function once(int $accountId, string $key, callable $attributes): LedgerEntry
    {
        $find = fn () => LedgerEntry::query()->where('account_id', $accountId)->where('idempotency_key', $key)->first();

        if ($existing = $find()) {
            return $existing;
        }

        try {
            return DB::transaction(fn () => LedgerEntry::query()->create($attributes() + [
                'account_id' => $accountId,
                'idempotency_key' => $key,
            ]));
        } catch (UniqueConstraintViolationException $e) {
            return $find() ?? throw $e;
        }
    }
}
