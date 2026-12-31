<?php

namespace App\Services\Hotspot;

use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Enums\SubscriberType;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\Package;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** The packages a customer can buy on one hotspot router. */
class HotspotCatalog
{
    /** @return Collection<int, Package> */
    public function packages(Account $account, ?MikrotikDevice $router): Collection
    {
        return $this->query($account, $router)->ordered()->get();
    }

    public function find(Account $account, MikrotikDevice $router, int $id): ?Package
    {
        return $this->query($account, $router)->whereKey($id)->first();
    }

    /** @return Builder<Package> */
    private function query(Account $account, ?MikrotikDevice $router): Builder
    {
        $types = array_values(array_filter(PackageType::cases(), fn (PackageType $type) => $type->supports(SubscriberType::Hotspot)));
        $currency = strtoupper($account->currency ?: (string) config('billing.defaults.currency', 'UGX'));

        return Package::query()
            ->where('account_id', $account->getKey())
            ->where('status', PackageStatus::Live->value)
            ->whereIn('type', array_map(fn (PackageType $type) => $type->value, $types))
            ->where('price_minor', '>', 0)
            ->where('currency', $currency)
            ->when($router !== null, fn (Builder $query) => $query->where(fn (Builder $where) => $where
                ->whereDoesntHave('routers')
                ->orWhereHas('routers', fn (Builder $routers) => $routers->whereKey($router->getKey()))));
    }

    /** @return array{id: int, name: string, description: ?string, price: string, duration: string, speed: string, data: string} */
    public function present(Package $package): array
    {
        $unit = $package->duration_unit->value;
        $duration = $package->duration_value.' '.($package->duration_value === 1 ? $unit : $unit.'s');

        return [
            'id' => (int) $package->getKey(),
            'name' => (string) $package->name,
            'description' => filled($package->description) ? (string) $package->description : null,
            'price' => $package->price()->format(),
            'duration' => $duration,
            'speed' => $this->speed((int) $package->download_kbps).' down / '.$this->speed((int) $package->upload_kbps).' up',
            'data' => $package->data_cap_bytes === null ? 'Unlimited data' : $this->data((int) $package->data_cap_bytes),
        ];
    }

    private function speed(int $kbps): string
    {
        return $kbps >= 1000 ? $this->number($kbps / 1000).' Mbps' : $kbps.' kbps';
    }

    private function data(int $bytes): string
    {
        foreach (['TB' => 1_000_000_000_000, 'GB' => 1_000_000_000, 'MB' => 1_000_000, 'KB' => 1000] as $label => $factor) {
            if ($bytes >= $factor) {
                return $this->number($bytes / $factor).' '.$label;
            }
        }

        return $bytes.' bytes';
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
    }
}
