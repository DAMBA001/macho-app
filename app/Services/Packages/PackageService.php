<?php

namespace App\Services\Packages;

use App\Contracts\AuditLogger;
use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Tenancy\TenantContext;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PackageService
{
    private const FIELDS = [
        'name',
        'description',
        'type',
        'status',
        'price_minor',
        'currency',
        'duration_value',
        'duration_unit',
        'download_kbps',
        'upload_kbps',
        'burst_download_kbps',
        'burst_upload_kbps',
        'burst_threshold_download_kbps',
        'burst_threshold_upload_kbps',
        'burst_seconds',
        'data_cap_bytes',
        'device_limit',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    public function listing(?PackageType $type = null, ?PackageStatus $status = null): Builder
    {
        return Package::query()
            ->when($type, fn (Builder $query) => $query->where('type', $type->value))
            ->when($status, fn (Builder $query) => $query->where('status', $status->value))
            ->ordered();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>  $routerIds
     */
    public function create(array $attributes, array $routerIds = []): Package
    {
        return DB::transaction(function () use ($attributes, $routerIds): Package {
            $this->lockCatalog();
            $this->ensureAccountCurrency($attributes);

            $package = new Package($this->only($attributes));
            $last = Package::query()->max('sort_order');
            $package->sort_order = $last === null ? 0 : (int) $last + 1;
            $package->save();
            $package->routers()->sync($this->routerIds($routerIds));

            $this->audit->record('package.created', $package, new: $this->snapshot($package));

            return $package;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>  $routerIds
     */
    public function update(Package $package, array $attributes, array $routerIds = []): Package
    {
        return DB::transaction(function () use ($package, $attributes, $routerIds): Package {
            $this->lockCatalog();
            $this->ensureAccountCurrency($attributes);

            $package = Package::query()->lockForUpdate()->findOrFail($package->getKey());
            $before = $this->snapshot($package);

            $package->fill($this->only($attributes))->save();
            $package->routers()->sync($this->routerIds($routerIds));

            $after = $this->snapshot($package);
            $changed = array_filter(array_keys($after), fn (string $key) => $before[$key] !== $after[$key]);

            if ($changed !== []) {
                $keys = array_flip($changed);
                $this->audit->record('package.updated', $package, array_intersect_key($before, $keys), array_intersect_key($after, $keys));
            }

            return $package;
        });
    }

    public function changeStatus(Package $package, PackageStatus $status): void
    {
        DB::transaction(function () use ($package, $status): void {
            $package = Package::query()->lockForUpdate()->findOrFail($package->getKey());
            $previous = $package->status;

            if ($previous === $status) {
                return;
            }

            $package->update(['status' => $status]);
            $this->audit->record('package.status_changed', $package, ['status' => $previous->value], ['status' => $status->value]);
        });
    }

    /**
     * Swap a package with its neighbour among the packages matching the filters.
     */
    public function move(Package $package, string $direction, ?PackageType $type = null, ?PackageStatus $status = null): bool
    {
        return DB::transaction(function () use ($package, $direction, $type, $status): bool {
            $this->lockCatalog();

            $all = Package::query()->ordered()->lockForUpdate()->get()->values()->all();
            $visible = array_values(array_filter(
                array_keys($all),
                fn (int $index) => ($type === null || $all[$index]->type === $type) && ($status === null || $all[$index]->status === $status),
            ));

            $position = null;
            foreach ($visible as $offset => $index) {
                if ($all[$index]->is($package)) {
                    $position = $offset;
                    break;
                }
            }

            $neighbour = $position === null ? null : ($visible[$position + ($direction === 'up' ? -1 : 1)] ?? null);

            if ($neighbour === null) {
                return false;
            }

            $index = $visible[$position];
            $moved = $all[$index];
            $previous = $moved->sort_order;
            [$all[$index], $all[$neighbour]] = [$all[$neighbour], $all[$index]];

            foreach ($all as $order => $item) {
                if ($item->sort_order !== $order) {
                    $item->forceFill(['sort_order' => $order])->save();
                }
            }

            $this->audit->record('package.reordered', $moved, ['sort_order' => $previous], ['sort_order' => $moved->sort_order], ['direction' => $direction]);

            return true;
        });
    }

    public function archive(Package $package): void
    {
        DB::transaction(function () use ($package): void {
            $package = Package::query()->lockForUpdate()->findOrFail($package->getKey());
            $subscribers = $package->subscribers()->count();
            $package->delete();

            $this->audit->record('package.archived', $package, context: ['name' => $package->name, 'subscribers' => $subscribers]);
        });
    }

    public function restore(Package $package): void
    {
        DB::transaction(function () use ($package): void {
            $this->lockCatalog();
            $package = Package::onlyTrashed()->lockForUpdate()->findOrFail($package->getKey());
            $package->restore();

            $this->audit->record('package.restored', $package, context: ['name' => $package->name]);
        });
    }

    /** Serialize ordering changes within one account. */
    private function lockCatalog(): void
    {
        Account::query()->whereKey($this->tenant->require())->lockForUpdate()->value('id');
    }

    private function ensureAccountCurrency(array $attributes): void
    {
        $currency = $attributes['currency'] ?? null;

        if ($currency !== null && $currency !== Account::query()->whereKey($this->tenant->require())->value('currency')) {
            throw ValidationException::withMessages([
                'price' => 'The workspace currency just changed. Enter the price again.',
            ]);
        }
    }

    private function only(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(self::FIELDS));
    }

    /** @return list<int> */
    private function routerIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids !== [] && MikrotikDevice::query()->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['router_ids' => 'Choose routers that belong to this workspace.']);
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function snapshot(Package $package): array
    {
        $values = [];

        foreach (self::FIELDS as $field) {
            $value = $package->getAttribute($field);
            $values[$field] = $value instanceof BackedEnum ? $value->value : $value;
        }

        $values['router_ids'] = $package->routers()->orderBy('mikrotik_devices.id')->pluck('mikrotik_devices.id')->map(fn ($id) => (int) $id)->all();

        return $values;
    }
}
