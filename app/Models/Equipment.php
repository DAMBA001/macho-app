<?php

namespace App\Models;

use App\Enums\EquipmentStatus;
use App\Enums\SubscriberStatus;
use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Carbon\CarbonInterface;
use Database\Factories\EquipmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Equipment extends Model
{
    /** @use HasFactory<EquipmentFactory> */
    use BelongsToAccount, HasFactory;

    protected $table = 'equipment';

    protected $fillable = [
        'account_id',
        'site_id',
        'subscriber_id',
        'name',
        'type',
        'status',
        'model',
        'serial_number',
        'mac_address',
        'supplier',
        'purchased_on',
        'warranty_ends_on',
        'price_minor',
        'paid_minor',
        'currency',
        'notes',
    ];

    protected $attributes = [
        'type' => 'other',
        'status' => 'in_stock',
        'price_minor' => 0,
        'paid_minor' => 0,
    ];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'paid_minor' => 'integer',
            'status' => EquipmentStatus::class,
            'purchased_on' => 'immutable_date',
            'warranty_ends_on' => 'immutable_date',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id');
    }

    /** Includes deleted subscribers, whose equipment still has to be recovered. */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id')->withTrashed();
    }

    /** Equipment held by a subscriber who is expired, blocked or deleted. */
    public function scopeToRecover(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where('equipment.status', EquipmentStatus::Assigned->value)
            ->whereHas('subscriber', function (Builder $subscriber) use ($at) {
                $subscriber->where(function (Builder $subscriber) use ($at) {
                    $subscriber->whereNotNull('subscribers.deleted_at')
                        ->orWhere('subscribers.status', SubscriberStatus::Blocked->value)
                        ->orWhere(function (Builder $expired) use ($at) {
                            $expired->whereNotNull('subscribers.expires_at')
                                ->where('subscribers.expires_at', '<=', $at)
                                ->where(fn (Builder $grace) => $grace->whereNull('subscribers.grace_until')
                                    ->orWhere('subscribers.grace_until', '<=', $at));
                        });
                });
            });
    }

    public function recoveryReason(): ?string
    {
        $subscriber = $this->subscriber;

        if ($this->status !== EquipmentStatus::Assigned || $subscriber === null) {
            return null;
        }

        return match (true) {
            $subscriber->trashed() => 'Deleted',
            $subscriber->status === SubscriberStatus::Blocked => 'Blocked',
            $subscriber->isExpired() => 'Expired',
            default => null,
        };
    }

    public function isAssigned(): bool
    {
        return $this->status === EquipmentStatus::Assigned;
    }

    public function canBeAssigned(): bool
    {
        return in_array($this->status, [EquipmentStatus::InStock, EquipmentStatus::Returned], true);
    }

    public function price(): Money
    {
        return new Money($this->price_minor, $this->currency);
    }

    public function paid(): Money
    {
        return new Money($this->paid_minor, $this->currency);
    }

    public function balance(): Money
    {
        return new Money(max(0, $this->price_minor - $this->paid_minor), $this->currency);
    }
}
