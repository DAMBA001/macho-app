<?php

namespace App\Services\Exchange;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\NetworkSession;
use App\Models\Payment;
use App\Models\Subscriber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Query filters for search and exports. The subscriber, payment and session
 * filters match the list pages, so an export holds the rows those pages show.
 */
class RecordFilters
{
    public static function timezone(Account $account): string
    {
        return $account->timezone ?: (string) config('billing.defaults.timezone');
    }

    /** A LIKE pattern that matches the text literally. */
    public static function pattern(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';
    }

    /** @param  list<string>  $columns */
    public static function match(Builder $query, array $columns, string $pattern): void
    {
        $table = $query->getModel()->getTable();

        foreach ($columns as $column) {
            $query->orWhereRaw("LOWER({$table}.{$column}) LIKE ? ESCAPE '!'", [$pattern]);
        }
    }

    public static function day(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);
    }

    public function subscribers(array $filters): Builder
    {
        $query = Subscriber::query();

        $this->equals($query, $filters, ['type', 'status', 'package_id', 'mikrotik_device_id']);

        $search = $this->search($filters);

        if ($search !== '') {
            $pattern = self::pattern($search);

            $query->where(function (Builder $query) use ($pattern, $search): void {
                self::match($query, ['name', 'username', 'account_number', 'phone', 'email', 'static_ip', 'mac_address'], $pattern);
                $this->phone($query, 'phone', $search);
            });
        }

        return $query;
    }

    public function payments(array $filters, string $timezone): Builder
    {
        $query = Payment::query();

        $this->equals($query, $filters, ['status', 'method', 'purpose', 'provider', 'subscriber_id']);
        $this->between($query, 'created_at', $filters, $timezone);

        $search = $this->search($filters);

        if ($search !== '') {
            $pattern = self::pattern($search);

            $query->where(function (Builder $query) use ($pattern, $search): void {
                self::match($query, ['receipt_number', 'provider_reference', 'payer_reference', 'payer_phone'], $pattern);

                if (Str::isUuid($search)) {
                    $query->orWhere('reference', strtolower($search));
                }

                $this->phone($query, 'payer_phone', $search);

                $query->orWhereHas('subscriber', fn (Builder $subscriber) => $subscriber->where(
                    fn (Builder $inner) => self::match($inner, ['name', 'account_number', 'username'], $pattern)
                ));
            });
        }

        return $query;
    }

    public function sessions(array $filters, string $timezone): Builder
    {
        $query = NetworkSession::query();

        $this->equals($query, $filters, ['mikrotik_device_id', 'subscriber_id']);
        $this->between($query, 'started_at', $filters, $timezone);

        if (filled($filters['type'] ?? null)) {
            $query->whereHas('subscriber', fn (Builder $subscriber) => $subscriber->withTrashed()->where('type', $filters['type']));
        }

        $search = $this->search($filters);

        if ($search !== '') {
            $pattern = self::pattern($search);

            $query->where(function (Builder $query) use ($pattern): void {
                self::match($query, ['username', 'framed_ip', 'mac_address'], $pattern);

                $query->orWhereHas('subscriber', fn (Builder $subscriber) => $subscriber->withTrashed()->where(
                    fn (Builder $inner) => self::match($inner, ['name', 'account_number'], $pattern)
                ));
            });
        }

        return $query;
    }

    public function routers(string $search): Builder
    {
        $pattern = self::pattern($search);

        return MikrotikDevice::query()->where(function (Builder $query) use ($pattern): void {
            self::match($query, ['name', 'host', 'router_identity', 'board_name', 'gateway_mac'], $pattern);

            $query->orWhereHas('site', fn (Builder $site) => $site->where(
                fn (Builder $inner) => self::match($inner, ['name'], $pattern)
            ));
        });
    }

    /** @param  list<string>  $fields */
    private function equals(Builder $query, array $filters, array $fields): void
    {
        foreach ($fields as $field) {
            if (filled($filters[$field] ?? null)) {
                $query->where($field, $filters[$field]);
            }
        }
    }

    private function between(Builder $query, string $column, array $filters, string $timezone): void
    {
        if (filled($filters['from'] ?? null)) {
            $query->where($column, '>=', self::day($filters['from'], $timezone)->utc());
        }

        if (filled($filters['to'] ?? null)) {
            $query->where($column, '<', self::day($filters['to'], $timezone)->addDay()->utc());
        }
    }

    private function phone(Builder $query, string $column, string $search): void
    {
        $digits = preg_replace('/\D/', '', $search);

        if (strlen($digits) >= 6 && preg_match('/^[\d\s\-+()]+$/', $search)) {
            $query->orWhere($column, 'like', '%'.ltrim($digits, '0').'%');
        }
    }

    private function search(array $filters): string
    {
        return trim((string) ($filters['q'] ?? ''));
    }
}
