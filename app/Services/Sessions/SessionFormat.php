<?php

namespace App\Services\Sessions;

use App\Enums\AccessDenialReason;
use App\Enums\SubscriberType;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

final class SessionFormat
{
    public static function reason(?string $reason): string
    {
        return match (AccessDenialReason::tryFrom((string) $reason)) {
            AccessDenialReason::UnknownUser => 'Unknown username',
            AccessDenialReason::BadCredentials => 'Wrong password',
            AccessDenialReason::Expired => 'Service expired',
            AccessDenialReason::Paused => 'Service paused',
            AccessDenialReason::Blocked => 'Subscriber blocked',
            AccessDenialReason::NoPackage => 'No suitable package',
            AccessDenialReason::WrongRouter => 'Package not available on this router',
            AccessDenialReason::DeviceLimit => 'Device limit reached',
            AccessDenialReason::DataExhausted => 'Data allowance used up',
            AccessDenialReason::MacMismatch => 'Device MAC address does not match',
            AccessDenialReason::WorkspaceSuspended => 'Workspace suspended',
            null => filled($reason) ? Str::headline($reason) : 'Refused',
        };
    }

    public static function type(?SubscriberType $type): string
    {
        return match ($type) {
            SubscriberType::Pppoe => 'PPPoE',
            SubscriberType::Hotspot => 'Hotspot',
            SubscriberType::Binding => 'Binding',
            null => '—',
        };
    }

    public static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) max(0, $bytes);
        $unit = 0;

        while ($value >= 1000 && $unit < count($units) - 1) {
            $value /= 1000;
            $unit++;
        }

        return $unit === 0 ? "{$bytes} B" : number_format($value, $value >= 100 ? 0 : 1).' '.$units[$unit];
    }

    public static function duration(CarbonInterface $from, ?CarbonInterface $to = null): string
    {
        $seconds = max(0, (int) $from->diffInSeconds($to ?? now(), true));
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return match (true) {
            $days > 0 => "{$days}d {$hours}h",
            $hours > 0 => "{$hours}h {$minutes}m",
            $minutes > 0 => "{$minutes}m",
            default => "{$seconds}s",
        };
    }
}
