<?php

namespace App\Services\Developer;

use App\Enums\Permission;
use App\Models\User;

/** Read-only abilities an API token can hold, each tied to a staff permission. */
class ApiAbilities
{
    public const SUBSCRIBERS = 'subscribers.read';

    public const PACKAGES = 'packages.read';

    public const PAYMENTS = 'payments.read';

    /** @return array<string, array{label: string, permission: Permission}> */
    public static function all(): array
    {
        return [
            self::SUBSCRIBERS => ['label' => 'Read subscribers', 'permission' => Permission::SubscribersView],
            self::PACKAGES => ['label' => 'Read packages', 'permission' => Permission::PackagesView],
            self::PAYMENTS => ['label' => 'Read payments', 'permission' => Permission::PaymentsView],
        ];
    }

    /** @return array<string, string> */
    public static function availableTo(User $user): array
    {
        $available = [];

        foreach (self::all() as $ability => $details) {
            if ($user->hasPermission($details['permission'])) {
                $available[$ability] = $details['label'];
            }
        }

        return $available;
    }

    public static function permission(string $ability): ?Permission
    {
        return self::all()[$ability]['permission'] ?? null;
    }

    public static function label(string $ability): string
    {
        return self::all()[$ability]['label'] ?? $ability;
    }
}
