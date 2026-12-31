<?php

namespace App\Services\Portal;

use App\Models\Package;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

final class PortalFormat
{
    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_000_000_000_000 => self::number($bytes / 1_000_000_000_000).' TB',
            $bytes >= 1_000_000_000 => self::number($bytes / 1_000_000_000).' GB',
            $bytes >= 1_000_000 => self::number($bytes / 1_000_000).' MB',
            $bytes >= 1_000 => self::number($bytes / 1_000).' KB',
            default => max(0, $bytes).' B',
        };
    }

    public static function speed(?int $kbps): ?string
    {
        if ($kbps === null || $kbps <= 0) {
            return null;
        }

        return $kbps >= 1000 ? self::number($kbps / 1000).' Mbps' : $kbps.' kbps';
    }

    public static function duration(Package $package): string
    {
        return $package->duration_value.' '.Str::plural($package->duration_unit->value, $package->duration_value);
    }

    public static function date(?CarbonInterface $at, string $timezone, string $format = 'j M Y, H:i'): string
    {
        return $at === null ? '—' : $at->copy()->setTimezone($timezone)->format($format);
    }

    public static function span(CarbonInterface $from, CarbonInterface $to): string
    {
        $minutes = max(0, intdiv($to->getTimestamp() - $from->getTimestamp(), 60));

        return match (true) {
            $minutes < 1 => 'Under a minute',
            $minutes < 60 => $minutes.' min',
            $minutes < 1440 => intdiv($minutes, 60).' h '.($minutes % 60).' min',
            default => intdiv($minutes, 1440).' d '.intdiv($minutes % 1440, 60).' h',
        };
    }

    public static function label(BackedEnum|string $value): string
    {
        $text = $value instanceof BackedEnum ? (string) $value->value : $value;

        return ucfirst(str_replace('_', ' ', $text));
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ','), '0'), '.');
    }
}
