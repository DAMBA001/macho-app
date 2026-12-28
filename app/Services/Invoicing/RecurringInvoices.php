<?php

namespace App\Services\Invoicing;

use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Models\Invoice;
use App\Models\Subscriber;
use App\Services\PlanLimitService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Issues renewal invoices for PPPoE subscribers whose service ends soon. */
class RecurringInvoices
{
    public function __construct(
        private readonly InvoiceManager $invoices,
        private readonly InvoicingSettings $settings,
        private readonly RenewalPackages $packages,
        private readonly PlanLimitService $plans,
    ) {}

    public function generate(): int
    {
        $account = $this->settings->account();
        $options = $this->settings->for($account);

        if (! $options['recurring_enabled'] || ! $this->plans->hasAccess($account)) {
            return 0;
        }

        $currency = $this->settings->currency($account);
        $now = now();
        $count = 0;

        Subscriber::query()
            ->where('account_id', $account->id)
            ->where('type', SubscriberType::Pppoe->value)
            ->where('status', SubscriberStatus::Active->value)
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->copy()->addDays($options['recurring_lead_days']))
            ->whereHas('package', fn (Builder $package) => $package
                ->whereNull('packages.deleted_at')
                ->whereIn('packages.status', RenewalPackages::sellableStatuses())
                ->where('packages.price_minor', '>', 0)
                ->where('packages.currency', $currency))
            ->whereDoesntHave('invoices', fn (Builder $invoice) => $invoice
                ->where('invoices.renews_service', true)
                ->whereIn('invoices.status', Invoice::openStatuses()))
            ->with('package')
            ->chunkById(200, function ($subscribers) use ($currency, &$count) {
                foreach ($subscribers as $subscriber) {
                    if ($this->packages->problem($subscriber, $subscriber->package, $currency) !== null || $this->alreadyBilled($subscriber)) {
                        continue;
                    }

                    try {
                        $invoice = $this->invoices->createRenewal($subscriber);
                        $count += $invoice->wasRecentlyCreated ? 1 : 0;
                    } catch (ValidationException) {
                        continue;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }

    /** A renewal invoice for this same expiry was already issued, even if staff later cancelled it. */
    private function alreadyBilled(Subscriber $subscriber): bool
    {
        return Invoice::query()
            ->where('account_id', $subscriber->account_id)
            ->where('subscriber_id', $subscriber->id)
            ->where('renews_service', true)
            ->where('period_start', $subscriber->expires_at->utc())
            ->exists();
    }
}
