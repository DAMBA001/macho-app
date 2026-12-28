<?php

namespace App\Services\Platform;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Subscriber;
use App\Models\Subscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Lists every workspace on the platform with its plan and size.
 */
class WorkspaceDirectory
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @return LengthAwarePaginator<int, Account> */
    public function paginate(string $search = ''): LengthAwarePaginator
    {
        $query = Account::query()->with('owner:id,email');

        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($search)).'%';

            $query->where(function ($query) use ($term) {
                foreach (['company_name', 'slug'] as $column) {
                    $query->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$term]);
                }
            });
        }

        return $query->latest('id')
            ->paginate(max(1, (int) config('platform.per_page', 25)))
            ->appends($search === '' ? [] : ['q' => $search]);
    }

    public function find(int $id): Account
    {
        return Account::query()->with('owner:id,email')->findOrFail($id);
    }

    /**
     * @param  iterable<Account>  $workspaces
     * @return array<int, array{owner_email: ?string, plan: ?string, subscribers: int, routers: int}>
     */
    public function summaries(iterable $workspaces): array
    {
        $byId = [];
        foreach ($workspaces as $workspace) {
            $byId[(int) $workspace->getKey()] = $workspace;
        }

        if ($byId === []) {
            return [];
        }

        $ids = array_keys($byId);

        [$subscribers, $routers, $subscriptions] = $this->tenant->acrossAccounts(fn () => [
            $this->counts(Subscriber::class, $ids),
            $this->counts(MikrotikDevice::class, $ids),
            Subscription::query()
                ->whereIn('id', Subscription::query()->whereIn('account_id', $ids)->groupBy('account_id')->selectRaw('MAX(id)'))
                ->with('plan:id,name')
                ->get()
                ->keyBy('account_id'),
        ]);

        // The earliest owner wins when a workspace has no recorded owner.
        $owners = User::query()
            ->whereIn('account_id', $ids)
            ->where('role', 'owner')
            ->orderByDesc('id')
            ->pluck('email', 'account_id');

        $summaries = [];
        foreach ($byId as $id => $workspace) {
            $summaries[$id] = [
                'owner_email' => $workspace->owner?->email ?? $owners->get($id),
                'plan' => $subscriptions->get($id)?->plan?->name,
                'subscribers' => (int) ($subscribers[$id] ?? 0),
                'routers' => (int) ($routers[$id] ?? 0),
            ];
        }

        return $summaries;
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function counts(string $model, array $ids): array
    {
        return $model::query()
            ->whereIn('account_id', $ids)
            ->groupBy('account_id')
            ->selectRaw('account_id, COUNT(*) AS total')
            ->toBase()
            ->pluck('total', 'account_id')
            ->all();
    }
}
