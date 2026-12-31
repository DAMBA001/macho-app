<?php

namespace App\Services\Operations;

use App\Contracts\AuditLogger;
use App\Enums\EquipmentStatus;
use App\Enums\SubscriberStatus;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\Site;
use App\Models\Subscriber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EquipmentInventory
{
    public const FIELDS = [
        'site_id', 'name', 'type', 'status', 'model', 'serial_number', 'mac_address', 'supplier',
        'purchased_on', 'warranty_ends_on', 'price_minor', 'paid_minor', 'currency', 'notes',
    ];

    /** Statuses staff can set directly. Assignment and returns have their own actions. */
    public const STOCK_STATUSES = [EquipmentStatus::InStock, EquipmentStatus::Returned, EquipmentStatus::Damaged, EquipmentStatus::Sold];

    public const RETURN_STATUSES = [EquipmentStatus::Returned, EquipmentStatus::Damaged];

    public function __construct(
        private readonly OperationsWorkspace $workspace,
        private readonly AuditLogger $audit,
    ) {}

    public static function normalizeMac(?string $mac): ?string
    {
        $mac = trim((string) $mac);

        if ($mac === '') {
            return null;
        }

        $hex = strtoupper((string) preg_replace('/[:\-.\s]/', '', $mac));

        return preg_match('/^[0-9A-F]{12}$/D', $hex) ? implode(':', str_split($hex, 2)) : $mac;
    }

    public static function isMac(?string $mac): bool
    {
        return $mac !== null && preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/D', $mac) === 1;
    }

    public static function statusLabel(EquipmentStatus $status): string
    {
        return match ($status) {
            EquipmentStatus::InStock => 'In stock',
            EquipmentStatus::Assigned => 'Assigned',
            EquipmentStatus::Returned => 'Returned',
            EquipmentStatus::Damaged => 'Damaged',
            EquipmentStatus::Sold => 'Sold',
        };
    }

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): Equipment
    {
        $account = $this->workspace->account();

        return DB::transaction(function () use ($account, $attributes) {
            $this->lockInventory($account);

            $equipment = new Equipment($this->clean($attributes, null, $this->workspace->currency($account)));
            $equipment->account_id = $account->id;
            $equipment->save();

            $this->audit->record('equipment.created', $equipment, new: $this->snapshot($equipment));

            return $equipment;
        });
    }

    /** @param  array<string, mixed>  $attributes */
    public function update(Equipment $equipment, array $attributes): Equipment
    {
        $account = $this->workspace->account();

        return DB::transaction(function () use ($account, $equipment, $attributes) {
            $this->lockInventory($account);

            $equipment = $this->locked($equipment);
            $before = $this->snapshot($equipment);

            $equipment->fill($this->clean($attributes, $equipment, $equipment->currency))->save();

            $after = $this->snapshot($equipment);
            $changed = array_filter(array_keys($after), fn (string $key) => $before[$key] !== $after[$key]);

            if ($changed !== []) {
                $keys = array_flip($changed);
                $this->audit->record('equipment.updated', $equipment, array_intersect_key($before, $keys), array_intersect_key($after, $keys));
            }

            return $equipment;
        });
    }

    public function assign(Equipment $equipment, Subscriber $subscriber, ?string $note = null): Equipment
    {
        $account = $this->workspace->account();

        return DB::transaction(function () use ($account, $equipment, $subscriber, $note) {
            $equipment = $this->locked($equipment);

            if (! $equipment->canBeAssigned()) {
                throw ValidationException::withMessages(['account_number' => 'Only equipment that is in stock or returned can be assigned.']);
            }

            $subscriber = Subscriber::query()->lockForUpdate()->find($subscriber->getKey());

            if ($subscriber === null || (int) $subscriber->account_id !== (int) $account->id) {
                throw ValidationException::withMessages(['account_number' => 'Choose one of your subscribers.']);
            }

            if ($subscriber->status === SubscriberStatus::Blocked) {
                throw ValidationException::withMessages(['account_number' => 'Unblock this subscriber before assigning equipment.']);
            }

            $previous = $equipment->status;
            $equipment->subscriber_id = $subscriber->id;
            $equipment->status = EquipmentStatus::Assigned;
            $equipment->save();

            $this->audit->record('equipment.assigned', $equipment,
                ['status' => $previous->value, 'subscriber_id' => null],
                ['status' => EquipmentStatus::Assigned->value, 'subscriber_id' => $subscriber->id],
                $this->context($subscriber, $note));

            return $equipment;
        });
    }

    public function returnToStock(Equipment $equipment, EquipmentStatus $condition = EquipmentStatus::Returned, ?string $note = null): Equipment
    {
        $this->workspace->account();

        if (! in_array($condition, self::RETURN_STATUSES, true)) {
            throw ValidationException::withMessages(['condition' => 'Choose whether the equipment came back in working order or damaged.']);
        }

        return DB::transaction(function () use ($equipment, $condition, $note) {
            $equipment = $this->locked($equipment);

            if (! $equipment->isAssigned()) {
                throw ValidationException::withMessages(['condition' => 'This equipment is not assigned to a subscriber.']);
            }

            $subscriber = $equipment->subscriber()->first();
            $previous = $equipment->subscriber_id;

            $equipment->subscriber_id = null;
            $equipment->status = $condition;
            $equipment->save();

            $this->audit->record('equipment.returned', $equipment,
                ['status' => EquipmentStatus::Assigned->value, 'subscriber_id' => $previous],
                ['status' => $condition->value, 'subscriber_id' => null],
                $this->context($subscriber, $note));

            return $equipment;
        });
    }

    public function delete(Equipment $equipment): void
    {
        $this->workspace->account();

        DB::transaction(function () use ($equipment) {
            $equipment = $this->locked($equipment);

            if ($equipment->isAssigned()) {
                throw ValidationException::withMessages(['equipment' => 'Record the return of this equipment before deleting it.']);
            }

            $this->audit->record('equipment.deleted', $equipment, old: $this->snapshot($equipment));
            $equipment->delete();
        });
    }

    /** @return Collection<int, AuditLog> */
    public function history(Equipment $equipment): Collection
    {
        return AuditLog::query()
            ->with('user')
            ->where('subject_type', $equipment->getMorphClass())
            ->where('subject_id', $equipment->id)
            ->whereIn('action', ['equipment.assigned', 'equipment.returned'])
            ->latest('id')
            ->limit(20)
            ->get();
    }

    /** @param  array<string, mixed>  $filters */
    public function filtered(array $filters, string $today): Builder
    {
        $query = Equipment::query();

        foreach (['type', 'status', 'site_id', 'subscriber_id'] as $column) {
            if (filled($filters[$column] ?? null)) {
                $query->where('equipment.'.$column, $filters[$column]);
            }
        }

        $soon = CarbonImmutable::parse($today)->addDays(max(0, (int) config('operations.equipment.warranty_warning_days')))->toDateString();

        match ($filters['warranty'] ?? null) {
            'active' => $query->whereDate('warranty_ends_on', '>=', $today),
            'expiring' => $query->whereDate('warranty_ends_on', '>=', $today)->whereDate('warranty_ends_on', '<=', $soon),
            'expired' => $query->whereDate('warranty_ends_on', '<', $today),
            default => null,
        };

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $term = OperationsWorkspace::search($search);
            $mac = self::normalizeMac($search);

            $query->where(function (Builder $query) use ($term, $mac) {
                foreach (['name', 'model', 'serial_number', 'mac_address', 'supplier'] as $column) {
                    $query->orWhereRaw("LOWER(equipment.{$column}) LIKE ? ESCAPE '!'", [$term]);
                }

                if (self::isMac($mac)) {
                    $query->orWhere('equipment.mac_address', $mac);
                }
            });
        }

        return $query;
    }

    public function subscriberByNumber(string $number): Subscriber
    {
        $matches = Subscriber::query()->whereRaw('LOWER(account_number) = ?', [Str::lower(trim($number))])->limit(2)->get();

        if ($matches->count() !== 1) {
            throw ValidationException::withMessages(['account_number' => 'No subscriber has this account number.']);
        }

        return $matches->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function clean(array $attributes, ?Equipment $existing, string $currency): array
    {
        $values = array_intersect_key($attributes, array_flip(self::FIELDS));
        $values['currency'] = $currency;

        if (filled($values['site_id'] ?? null) && ! Site::query()->whereKey($values['site_id'])->exists()) {
            throw ValidationException::withMessages(['site_id' => 'Choose one of your sites.']);
        }

        if ($existing?->isAssigned()) {
            unset($values['status']);
        } elseif (isset($values['status'])) {
            $status = $values['status'] instanceof EquipmentStatus ? $values['status'] : EquipmentStatus::tryFrom((string) $values['status']);

            if (! in_array($status, self::STOCK_STATUSES, true)) {
                throw ValidationException::withMessages(['status' => 'Use the assign action to give equipment to a subscriber.']);
            }
        }

        if (array_key_exists('mac_address', $values)) {
            $values['mac_address'] = self::normalizeMac($values['mac_address']);

            if ($values['mac_address'] !== null && ! self::isMac($values['mac_address'])) {
                throw ValidationException::withMessages(['mac_address' => 'Enter a MAC address such as AA:BB:CC:DD:EE:FF.']);
            }
        }

        foreach (['serial_number' => 'serial number', 'mac_address' => 'MAC address'] as $column => $label) {
            if (filled($values[$column] ?? null)) {
                $taken = Equipment::query()
                    ->whereRaw("LOWER({$column}) = ?", [Str::lower($values[$column])])
                    ->when($existing, fn (Builder $query) => $query->whereKeyNot($existing->getKey()))
                    ->exists();

                if ($taken) {
                    throw ValidationException::withMessages([$column => "Other equipment already has this {$label}."]);
                }
            }
        }

        $price = (int) ($values['price_minor'] ?? $existing?->price_minor ?? 0);
        $paid = (int) ($values['paid_minor'] ?? $existing?->paid_minor ?? 0);

        if ($price < 0 || $paid < 0) {
            throw ValidationException::withMessages([$price < 0 ? 'price' : 'paid' => 'Enter zero or a positive amount.']);
        }

        if ($paid > $price) {
            throw ValidationException::withMessages(['paid' => 'The amount paid cannot be more than the price.']);
        }

        $purchased = $values['purchased_on'] ?? null;
        $warranty = $values['warranty_ends_on'] ?? null;

        if ($purchased && $warranty && (string) $warranty < (string) $purchased) {
            throw ValidationException::withMessages(['warranty_ends_on' => 'The warranty cannot end before the purchase date.']);
        }

        return $values;
    }

    private function lockInventory(Account $account): void
    {
        Account::query()->whereKey($account->id)->lockForUpdate()->first();
    }

    private function locked(Equipment $equipment): Equipment
    {
        return Equipment::query()->lockForUpdate()->findOrFail($equipment->getKey());
    }

    /** @return array<string, mixed> */
    private function context(?Subscriber $subscriber, ?string $note): array
    {
        $note = trim((string) $note);

        return array_filter([
            'subscriber_id' => $subscriber?->id,
            'subscriber_name' => $subscriber?->name,
            'account_number' => $subscriber?->account_number,
            'note' => $note === '' ? null : $note,
        ], fn ($value) => $value !== null);
    }

    /** @return array<string, mixed> */
    private function snapshot(Equipment $equipment): array
    {
        return OperationsWorkspace::snapshot($equipment, self::FIELDS);
    }
}
