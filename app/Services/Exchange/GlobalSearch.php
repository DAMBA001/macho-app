<?php

namespace App\Services\Exchange;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class GlobalSearch
{
    /** @var array<string, Permission> */
    public const GROUPS = [
        'subscribers' => Permission::SubscribersView,
        'payments' => Permission::PaymentsView,
        'routers' => Permission::RoutersView,
    ];

    public function __construct(private readonly RecordFilters $filters) {}

    /** @return list<string> */
    public function groups(User $user): array
    {
        return array_keys(array_filter(self::GROUPS, fn (Permission $permission) => $user->can($permission->value)));
    }

    public function limit(): int
    {
        return max(1, (int) config('exchange.search.limit', 10));
    }

    /**
     * @return array<string, array{items: Collection, more: bool}>
     */
    public function search(User $user, string $search, string $timezone): array
    {
        $results = [];

        foreach ($this->groups($user) as $group) {
            $query = match ($group) {
                'subscribers' => $this->filters->subscribers(['q' => $search])
                    ->select(['id', 'account_id', 'package_id', 'type', 'status', 'account_number', 'username', 'name', 'phone', 'email', 'expires_at', 'grace_until'])
                    ->with('package:id,name,deleted_at')
                    ->latest('id'),
                'payments' => $this->filters->payments(['q' => $search], $timezone)
                    ->select(['id', 'account_id', 'subscriber_id', 'reference', 'receipt_number', 'provider', 'method', 'purpose', 'status', 'amount_minor', 'currency', 'payer_phone', 'payer_reference', 'created_at'])
                    ->with('subscriber:id,account_number,name,deleted_at')
                    ->latest('id'),
                'routers' => $this->filters->routers($search)
                    ->select(['id', 'account_id', 'site_id', 'name', 'host', 'router_identity', 'board_name', 'routeros_version'])
                    ->with(['site:id,name', 'routerConnection:id,mikrotik_device_id,status,mode'])
                    ->orderBy('name')
                    ->orderBy('id'),
            };

            $results[$group] = $this->limited($query);
        }

        return $results;
    }

    private function limited(Builder $query): array
    {
        $limit = $this->limit();
        $items = $query->limit($limit + 1)->get();

        return ['items' => $items->take($limit)->values(), 'more' => $items->count() > $limit];
    }
}
