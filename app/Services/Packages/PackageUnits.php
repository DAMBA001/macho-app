<?php

namespace App\Services\Packages;

use App\Enums\DurationUnit;
use App\Enums\PackageStatus;
use App\Enums\PackageType;
use App\Models\Package;
use InvalidArgumentException;

/**
 * Converts between the units staff type and the kbps and bytes stored on packages.
 * Every step is a factor of 1000.
 */
final class PackageUnits
{
    /** @var array<string, array{label: string, factor: int}> */
    public const SPEEDS = [
        'mbps' => ['label' => 'Mbps', 'factor' => 1000],
        'kbps' => ['label' => 'kbps', 'factor' => 1],
    ];

    /** @var array<string, array{label: string, factor: int}> */
    public const DATA = [
        'gb' => ['label' => 'GB', 'factor' => 1_000_000_000],
        'mb' => ['label' => 'MB', 'factor' => 1_000_000],
        'tb' => ['label' => 'TB', 'factor' => 1_000_000_000_000],
        'kb' => ['label' => 'KB', 'factor' => 1000],
        'bytes' => ['label' => 'bytes', 'factor' => 1],
    ];

    /** @return list<PackageType> */
    public static function types(): array
    {
        return [PackageType::Hotspot, PackageType::Pppoe, PackageType::DataBundle];
    }

    public static function typeLabel(PackageType $type): string
    {
        return match ($type) {
            PackageType::Hotspot => 'Hotspot',
            PackageType::Pppoe => 'PPPoE',
            PackageType::DataBundle => 'Data bundle',
            PackageType::Trial => 'Trial',
            PackageType::Tv => 'TV',
        };
    }

    public static function statusLabel(PackageStatus $status): string
    {
        return ucfirst($status->value);
    }

    public static function statusHelp(PackageStatus $status): string
    {
        return match ($status) {
            PackageStatus::Live => 'Live: available for sale.',
            PackageStatus::Hidden => 'Hidden: kept out of public lists.',
            PackageStatus::Off => 'Off: switched off.',
        };
    }

    public static function isCalendar(DurationUnit $unit): bool
    {
        return in_array($unit, [DurationUnit::Month, DurationUnit::Year], true);
    }

    public static function durationUnitLabel(DurationUnit $unit): string
    {
        return match ($unit) {
            DurationUnit::Month => 'Calendar months',
            DurationUnit::Year => 'Calendar years',
            default => ucfirst($unit->value).'s',
        };
    }

    public static function duration(int $value, DurationUnit $unit): string
    {
        $name = $value === 1 ? $unit->value : $unit->value.'s';

        return $value.' '.(self::isCalendar($unit) ? 'calendar ' : '').$name;
    }

    /**
     * Parse a decimal amount in the given unit into the base unit.
     *
     * @param  array<string, array{label: string, factor: int}>  $units
     */
    public static function parse(string|int|float $amount, string $unit, array $units): int
    {
        $factor = $units[$unit]['factor'] ?? throw new InvalidArgumentException('Choose a unit.');
        $value = trim((string) $amount);

        if (! preg_match('/^(\d{1,15})(?:\.(\d+))?$/', $value, $parts)) {
            throw new InvalidArgumentException('Enter a number.');
        }

        $digits = strlen((string) $factor) - 1;
        $fraction = rtrim($parts[2] ?? '', '0');

        if (strlen($fraction) > $digits) {
            throw new InvalidArgumentException($digits === 0
                ? 'Enter a whole number of '.$units[$unit]['label'].'.'
                : 'Use at most '.$digits.' decimal places for '.$units[$unit]['label'].'.');
        }

        $whole = (int) $parts[1];

        if ($whole > intdiv(PHP_INT_MAX - $factor, $factor)) {
            throw new InvalidArgumentException('This number is too large.');
        }

        return $whole * $factor + ($digits === 0 ? 0 : (int) str_pad($fraction, $digits, '0'));
    }

    /** @param  array<string, array{label: string, factor: int}>  $units */
    public static function toInput(int $base, string $unit, array $units): string
    {
        $factor = $units[$unit]['factor'];
        $digits = strlen((string) $factor) - 1;
        $whole = (string) intdiv($base, $factor);

        if ($digits === 0) {
            return $whole;
        }

        $fraction = rtrim(str_pad((string) ($base % $factor), $digits, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }

    /**
     * Pick the largest unit that shows every value with at most three decimals.
     *
     * @param  list<int|null>  $values
     * @param  array<string, array{label: string, factor: int}>  $units
     */
    public static function bestUnit(array $values, array $units, string $default): string
    {
        $values = array_values(array_filter($values, fn ($value) => $value !== null));

        if ($values === []) {
            return $default;
        }

        uasort($units, fn (array $a, array $b) => $b['factor'] <=> $a['factor']);

        foreach ($units as $unit => ['factor' => $factor]) {
            $step = max(1, intdiv($factor, 1000));
            $fits = array_filter($values, fn (int $value) => $value % $step !== 0) === [];

            if ($fits && max($values) >= $factor) {
                return $unit;
            }
        }

        return (string) array_key_last($units);
    }

    public static function speed(int $kbps): string
    {
        $unit = self::bestUnit([$kbps], self::SPEEDS, 'mbps');

        return self::toInput($kbps, $unit, self::SPEEDS).' '.self::SPEEDS[$unit]['label'];
    }

    public static function data(?int $bytes): string
    {
        if ($bytes === null) {
            return 'Unlimited';
        }

        $unit = self::bestUnit([$bytes], self::DATA, 'gb');

        return self::toInput($bytes, $unit, self::DATA).' '.self::DATA[$unit]['label'];
    }

    public static function hasBurst(Package $package): bool
    {
        return $package->burst_download_kbps !== null || $package->burst_upload_kbps !== null;
    }
}
