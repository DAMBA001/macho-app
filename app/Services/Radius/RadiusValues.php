<?php

namespace App\Services\Radius;

use App\Enums\PackageType;
use App\Enums\SubscriberType;
use App\Models\MikrotikDevice;
use App\Models\Package;
use App\Models\Subscriber;
use App\Tenancy\MissingTenantException;
use App\Tenancy\TenantContext;

final class RadiusValues
{
    public static function accountFor(TenantContext $tenant, MikrotikDevice $router): int
    {
        $accountId = $tenant->require();

        if ((int) $router->account_id !== $accountId) {
            throw new MissingTenantException('The router belongs to another account.');
        }

        return $accountId;
    }

    public static function subscriber(int $accountId, string $username): ?Subscriber
    {
        if ($username === '' || mb_strlen($username) > 128 || ! self::isClean($username)) {
            return null;
        }

        return Subscriber::query()
            ->where('account_id', $accountId)
            ->where('username', $username)
            ->first();
    }

    public static function mac(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $hex = strtoupper(str_replace([':', '-', '.'], '', trim($value)));

        return preg_match('/^[0-9A-F]{12}$/', $hex) === 1 ? implode(':', str_split($hex, 2)) : null;
    }

    public static function ip(?string $value): ?string
    {
        return $value !== null && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    /** Map a RADIUS Service-Type or a plain name to pppoe or hotspot. */
    public static function service(?string $value): ?string
    {
        return match (strtolower(trim((string) $value))) {
            'pppoe', 'ppp', 'framed-user', '2' => 'pppoe',
            'hotspot', 'login-user', '1' => 'hotspot',
            default => null,
        };
    }

    public static function serviceFits(SubscriberType $type, ?string $service): bool
    {
        return match ($service) {
            'pppoe' => $type === SubscriberType::Pppoe,
            'hotspot' => $type !== SubscriberType::Pppoe,
            default => true,
        };
    }

    public static function text(string $value, int $length): string
    {
        $value = str_replace("\0", '', mb_scrub($value, 'UTF-8'));

        return mb_substr($value, 0, $length);
    }

    public static function interim(?Package $package): int
    {
        $default = (int) config('radius.interim_seconds.default', config('billing.radius.interim_seconds', 300));
        $type = $package?->type instanceof PackageType ? $package->type->value : 'default';

        return max(60, (int) config('radius.interim_seconds.'.$type, $default));
    }

    private static function isClean(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && ! str_contains($value, "\0");
    }
}
