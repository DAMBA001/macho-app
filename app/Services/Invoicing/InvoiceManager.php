<?php

namespace App\Services\Invoicing;

use App\Contracts\AuditLogger;
use App\Contracts\InvoiceService;
use App\Contracts\SequenceGenerator;
use App\Contracts\SubscriberService;
use App\Data\InvoiceLine;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceExtensionReason;
use App\Events\InvoiceIssued;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Package;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class InvoiceManager implements InvoiceService
{
    private const REVERSED_FLAG = 'invoice_reversed_at';

    public function __construct(
        private readonly InvoicingSettings $settings,
        private readonly RenewalPackages $packages,
        private readonly SequenceGenerator $sequences,
        private readonly SubscriberService $subscribers,
        private readonly AuditLogger $audit,
    ) {}

    public function create(Subscriber $subscriber, array $lines, CarbonInterface $dueAt, ?string $notes = null): Invoice
    {
        $account = $this->settings->account();
        $this->assertOwned($subscriber, $account);
        $subscriber = Subscriber::query()->where('account_id', $account->id)->findOrFail($subscriber->id);
        $totals = $this->totals($lines, $account);

        return DB::transaction(fn () => $this->issue($account, $subscriber, $lines, $totals, $dueAt, $notes));
    }

    /**
     * Work out an invoice's amounts without saving it.
     *
     * @param  list<InvoiceLine>  $lines
     * @return array{subtotal: Money, tax_rate_bps: int, tax: Money, total: Money}
     */
    public function totals(array $lines, ?Account $account = null): array
    {
        $account ??= $this->settings->account();
        $currency = $this->settings->currency($account);
        $max = (int) config('invoicing.max_total_minor');

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line to the invoice.']);
        }

        if (count($lines) > (int) config('invoicing.max_lines')) {
            throw ValidationException::withMessages(['lines' => 'An invoice can have at most '.config('invoicing.max_lines').' lines.']);
        }

        $subtotal = Money::zero($currency);

        foreach (array_values($lines) as $index => $line) {
            if (! $line instanceof InvoiceLine) {
                throw new InvalidArgumentException('Invoice lines must be InvoiceLine objects.');
            }

            $description = trim($line->description);

            if ($description === '' || mb_strlen($description) > 255) {
                throw ValidationException::withMessages(["lines.{$index}.description" => 'Describe each line in 255 characters or fewer.']);
            }

            if ($line->quantity < 1 || $line->quantity > (int) config('invoicing.max_quantity')) {
                throw ValidationException::withMessages(["lines.{$index}.quantity" => 'Enter a quantity from 1 to '.config('invoicing.max_quantity').'.']);
            }

            if ($line->unitPrice->currency !== $currency) {
                throw ValidationException::withMessages(["lines.{$index}.unit_price" => "Invoice lines must be priced in {$currency}."]);
            }

            if ($line->unitPrice->minor < 0 || $line->unitPrice->minor > intdiv($max, $line->quantity)) {
                throw ValidationException::withMessages(["lines.{$index}.unit_price" => 'Enter a valid price.']);
            }

            $subtotal = $subtotal->add($line->unitPrice->multiply($line->quantity));

            if ($subtotal->minor > $max) {
                throw ValidationException::withMessages(['lines' => 'The invoice total is too large.']);
            }
        }

        $rate = $this->settings->for($account)['tax_rate_bps'];
        $tax = $subtotal->percentage($rate);
        $total = $subtotal->add($tax);

        if ($total->minor <= 0) {
            throw ValidationException::withMessages(['lines' => 'The invoice total must be more than zero.']);
        }

        if ($total->minor > $max) {
            throw ValidationException::withMessages(['lines' => 'The invoice total is too large.']);
        }

        return ['subtotal' => $subtotal, 'tax_rate_bps' => $rate, 'tax' => $tax, 'total' => $total];
    }

    public function createRenewal(Subscriber $subscriber): Invoice
    {
        $account = $this->settings->account();
        $this->assertOwned($subscriber, $account);

        return DB::transaction(function () use ($account, $subscriber) {
            $locked = Subscriber::query()->where('account_id', $account->id)->whereKey($subscriber->id)->lockForUpdate()->firstOrFail();

            if ($open = $this->openRenewal($locked)) {
                return $open;
            }

            $package = $locked->package_id === null
                ? null
                : Package::withTrashed()->where('account_id', $account->id)->find($locked->package_id);

            if ($problem = $this->packages->problem($locked, $package, $this->settings->currency($account))) {
                throw ValidationException::withMessages(['package_id' => $problem]);
            }

            $lines = [new InvoiceLine($this->packages->description($package), $this->packages->price($package, $locked))];
            $totals = $this->totals($lines, $account);
            $timezone = $this->settings->timezone($account);
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            $expires = $locked->expires_at === null ? null : CarbonImmutable::instance($locked->expires_at)->utc();
            $ahead = $expires !== null && $expires->greaterThan($now);

            $start = $ahead ? $expires : $now;
            $end = $package->expiryFrom($start->setTimezone($timezone))->utc();
            $due = $ahead ? $expires : $this->defaultDueAt($account);

            return $this->issue($account, $locked, $lines, $totals, $due, null, [
                'package_id' => $package->id,
                'renews_service' => true,
                'period_start' => $start,
                'period_end' => $end,
            ]);
        });
    }

    public function openRenewal(Subscriber $subscriber): ?Invoice
    {
        return Invoice::query()
            ->where('account_id', $subscriber->account_id)
            ->where('subscriber_id', $subscriber->id)
            ->where('renews_service', true)
            ->open()
            ->orderBy('id')
            ->first();
    }

    /** The end of the day, in the workspace timezone, that falls the default number of days from now. */
    public function defaultDueAt(Account $account): CarbonImmutable
    {
        $days = $this->settings->for($account)['due_days'];

        return CarbonImmutable::now($this->settings->timezone($account))->addDays($days)->endOfDay()->startOfSecond()->utc();
    }

    public function applyPayment(Invoice $invoice, Payment $payment): Invoice
    {
        $account = $this->settings->account();
        $this->assertOwned($invoice, $account);
        $this->assertOwned($payment, $account);

        return DB::transaction(function () use ($account, $invoice, $payment) {
            $lockedPayment = Payment::query()->where('account_id', $account->id)->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $locked = $this->lock($invoice, $account);

            if ((int) $lockedPayment->invoice_id !== (int) $locked->id) {
                throw new InvalidArgumentException('This payment belongs to another invoice.');
            }

            if ($lockedPayment->applied_at !== null) {
                return $this->sync($invoice, $locked);
            }

            if ($lockedPayment->status !== PaymentStatus::Confirmed) {
                throw new InvalidArgumentException('Only confirmed payments can be applied to an invoice.');
            }

            if ($lockedPayment->currency !== $locked->currency) {
                throw new InvalidArgumentException('The payment and invoice use different currencies.');
            }

            $old = $this->snapshot($locked);
            $previous = $locked->status;
            $context = ['payment_id' => $lockedPayment->id, 'amount_minor' => $lockedPayment->amount_minor];

            $locked->paid_minor += $lockedPayment->amount_minor;
            $lockedPayment->forceFill(['applied_at' => now()])->save();
            $payment->setRawAttributes($lockedPayment->getAttributes(), true);

            if (! $locked->isOpen()) {
                $locked->save();
                $this->audit->record('invoice.late_payment', $locked, $old, $this->snapshot($locked), $context + [
                    'reason' => "Payment received after the invoice was {$previous->value}.",
                ]);

                return $this->sync($invoice, $locked);
            }

            $settled = $locked->paid_minor >= $locked->total_minor;
            $locked->status = $settled ? InvoiceStatus::Paid : InvoiceStatus::Partial;
            $locked->paid_at = $settled ? now() : null;
            $locked->save();

            $this->audit->record('invoice.payment_applied', $locked, $old, $this->snapshot($locked), $context);

            if ($locked->paid_minor > $locked->total_minor) {
                $this->audit->record('invoice.overpaid', $locked, [], $this->snapshot($locked), $context + [
                    'overpaid_minor' => $locked->paid_minor - $locked->total_minor,
                ]);
            }

            if ($settled && $lockedPayment->renews_service) {
                $this->renew($locked, $lockedPayment, $account);
            }

            return $this->sync($invoice, $locked);
        });
    }

    /** Take a reversed payment off its invoice. Safe to call more than once. */
    public function reversePayment(Payment $payment): ?Invoice
    {
        $account = $this->settings->account();
        $this->assertOwned($payment, $account);

        if ($payment->invoice_id === null) {
            return null;
        }

        return DB::transaction(function () use ($account, $payment) {
            $lockedPayment = Payment::query()->where('account_id', $account->id)->whereKey($payment->id)->lockForUpdate()->first();

            if ($lockedPayment === null || $lockedPayment->status !== PaymentStatus::Reversed || $lockedPayment->applied_at === null) {
                return null;
            }

            $metadata = $lockedPayment->metadata ?? [];

            if (isset($metadata[self::REVERSED_FLAG])) {
                return null;
            }

            $invoice = Invoice::query()->where('account_id', $account->id)->whereKey($lockedPayment->invoice_id)->lockForUpdate()->first();

            if ($invoice === null) {
                return null;
            }

            $old = $this->snapshot($invoice);
            $invoice->paid_minor = max(0, $invoice->paid_minor - $lockedPayment->amount_minor);

            if ($invoice->status !== InvoiceStatus::Cancelled) {
                $invoice->status = $this->statusFor($invoice);
                $invoice->paid_at = $invoice->status === InvoiceStatus::Paid ? ($invoice->paid_at ?? now()) : null;
            }

            $invoice->save();
            $lockedPayment->forceFill(['metadata' => $metadata + [self::REVERSED_FLAG => now()->toIso8601String()]])->save();

            $this->audit->record('invoice.payment_reversed', $invoice, $old, $this->snapshot($invoice), [
                'payment_id' => $lockedPayment->id,
                'amount_minor' => $lockedPayment->amount_minor,
            ]);

            return $invoice;
        });
    }

    public function cancel(Invoice $invoice): Invoice
    {
        $account = $this->settings->account();
        $this->assertOwned($invoice, $account);

        return DB::transaction(function () use ($account, $invoice) {
            $locked = $this->lock($invoice, $account);

            if (! $locked->canBeCancelled()) {
                throw ValidationException::withMessages(['invoice' => 'Only unpaid invoices can be cancelled.']);
            }

            $old = $this->snapshot($locked);
            $locked->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()])->save();
            $this->audit->record('invoice.cancelled', $locked, $old, $this->snapshot($locked));

            return $this->sync($invoice, $locked);
        });
    }

    /** Mark the active account's unpaid invoices that are past due as overdue. */
    public function markOverdue(): int
    {
        $account = $this->settings->account();
        $statuses = [InvoiceStatus::Pending->value, InvoiceStatus::Partial->value];
        $count = 0;

        Invoice::query()
            ->where('account_id', $account->id)
            ->whereIn('status', $statuses)
            ->where('due_at', '<', now())
            ->select('id')
            ->chunkById(200, function ($invoices) use ($account, $statuses, &$count) {
                foreach ($invoices as $row) {
                    $count += DB::transaction(function () use ($account, $statuses, $row) {
                        $invoice = Invoice::query()->where('account_id', $account->id)->whereKey($row->id)->lockForUpdate()->first();

                        if ($invoice === null || ! in_array($invoice->status->value, $statuses, true) || ! $invoice->isPastDue()) {
                            return 0;
                        }

                        $old = $this->snapshot($invoice);
                        $invoice->forceFill(['status' => InvoiceStatus::Overdue])->save();
                        $this->audit->record('invoice.overdue', $invoice, $old, $this->snapshot($invoice));

                        return 1;
                    });
                }
            });

        return $count;
    }

    /**
     * @param  list<InvoiceLine>  $lines
     * @param  array{subtotal: Money, tax_rate_bps: int, tax: Money, total: Money}  $totals
     */
    private function issue(Account $account, Subscriber $subscriber, array $lines, array $totals, CarbonInterface $dueAt, ?string $notes, array $extra = []): Invoice
    {
        $notes = trim((string) $notes);

        $invoice = Invoice::query()->create($extra + [
            'account_id' => $account->id,
            'subscriber_id' => $subscriber->id,
            'number' => $this->nextNumber($account),
            'status' => InvoiceStatus::Pending,
            'currency' => $totals['total']->currency,
            'subtotal_minor' => $totals['subtotal']->minor,
            'tax_rate_bps' => $totals['tax_rate_bps'],
            'tax_minor' => $totals['tax']->minor,
            'total_minor' => $totals['total']->minor,
            'paid_minor' => 0,
            'renews_service' => false,
            'issued_at' => now(),
            'due_at' => CarbonImmutable::instance($dueAt)->utc(),
            'notes' => $notes === '' ? null : $notes,
        ]);

        foreach ($lines as $line) {
            InvoiceItem::query()->create([
                'account_id' => $account->id,
                'invoice_id' => $invoice->id,
                'description' => trim($line->description),
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unitPrice->minor,
                'total_minor' => $line->unitPrice->multiply($line->quantity)->minor,
            ]);
        }

        $this->audit->record('invoice.issued', $invoice, [], $this->snapshot($invoice) + [
            'number' => $invoice->number,
            'subscriber_id' => $subscriber->id,
            'package_id' => $invoice->package_id,
            'renews_service' => $invoice->renews_service,
            'tax_rate_bps' => $invoice->tax_rate_bps,
            'due_at' => $invoice->due_at->toIso8601String(),
        ]);

        InvoiceIssued::dispatch($invoice);

        return $invoice;
    }

    private function nextNumber(Account $account): string
    {
        $prefix = $this->settings->for($account)['prefix'];

        do {
            $number = $this->sequences->next($account, (string) config('invoicing.sequence'), $prefix, (int) config('invoicing.number_padding'));
        } while (Invoice::query()->where('account_id', $account->id)->where('number', $number)->exists());

        return $number;
    }

    private function renew(Invoice $invoice, Payment $payment, Account $account): void
    {
        $subscriber = $invoice->subscriber_id === null
            ? null
            : Subscriber::query()->where('account_id', $account->id)->find($invoice->subscriber_id);

        $packageId = $invoice->package_id ?? $payment->package_id ?? $subscriber?->package_id;
        $package = $packageId === null ? null : Package::withTrashed()->where('account_id', $account->id)->find($packageId);

        $skip = match (true) {
            $subscriber === null => 'No active subscriber is linked to this invoice.',
            $package === null => 'No package is linked to this invoice.',
            ! $package->supports($subscriber->type) => 'The package no longer supports the subscriber type.',
            $this->alreadyRenewed($invoice, $payment) => 'An earlier payment on this invoice already renewed service.',
            default => null,
        };

        if ($skip !== null) {
            $this->audit->record('invoice.renewal_skipped', $invoice, [], [], ['payment_id' => $payment->id, 'reason' => $skip]);

            return;
        }

        $this->subscribers->renew($subscriber, $package, ServiceExtensionReason::Payment, $payment);
    }

    /** Whether another payment on this invoice still holds a renewal. */
    private function alreadyRenewed(Invoice $invoice, Payment $payment): bool
    {
        $others = Payment::query()
            ->where('account_id', $invoice->account_id)
            ->where('invoice_id', $invoice->id)
            ->whereKeyNot($payment->id)
            ->pluck('id');

        if ($others->isEmpty()) {
            return false;
        }

        $extensions = ServiceExtension::query()
            ->where('account_id', $invoice->account_id)
            ->where('source_type', $payment->getMorphClass())
            ->whereIn('source_id', $others)
            ->whereIn('reason', [ServiceExtensionReason::Payment->value, ServiceExtensionReason::Reversal->value])
            ->get(['source_id', 'reason']);

        $reversed = $extensions->where('reason', ServiceExtensionReason::Reversal)->pluck('source_id');

        return $extensions->where('reason', ServiceExtensionReason::Payment)
            ->contains(fn (ServiceExtension $extension) => ! $reversed->contains($extension->source_id));
    }

    private function statusFor(Invoice $invoice): InvoiceStatus
    {
        return match (true) {
            $invoice->paid_minor >= $invoice->total_minor && $invoice->total_minor > 0 => InvoiceStatus::Paid,
            $invoice->isPastDue() => InvoiceStatus::Overdue,
            $invoice->paid_minor > 0 => InvoiceStatus::Partial,
            default => InvoiceStatus::Pending,
        };
    }

    private function lock(Invoice $invoice, Account $account): Invoice
    {
        return Invoice::query()->where('account_id', $account->id)->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

    private function sync(Invoice $invoice, Invoice $locked): Invoice
    {
        $invoice->setRawAttributes($locked->getAttributes(), true);
        $invoice->setRelations([]);

        return $invoice;
    }

    private function assertOwned(Model $model, Account $account): void
    {
        if (! $model->exists || (int) $model->getAttribute('account_id') !== (int) $account->id) {
            throw (new ModelNotFoundException)->setModel($model::class, [$model->getKey()]);
        }
    }

    private function snapshot(Invoice $invoice): array
    {
        return [
            'status' => $invoice->status->value,
            'total_minor' => $invoice->total_minor,
            'paid_minor' => $invoice->paid_minor,
            'currency' => $invoice->currency,
        ];
    }
}
