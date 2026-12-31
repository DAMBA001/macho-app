<?php

namespace App\Services\Developer;

use App\Models\Package;
use App\Models\Payment;
use App\Models\ServiceExtension;
use App\Models\Subscriber;
use BackedEnum;
use Carbon\CarbonInterface;

/**
 * The explicit fields shared by API responses and webhook payloads.
 * Credentials, gateway payloads and internal notes are never included.
 */
class ApiRecords
{
    /** @return array<string, mixed> */
    public static function subscriber(Subscriber $subscriber): array
    {
        return [
            'id' => (int) $subscriber->id,
            'account_number' => $subscriber->account_number,
            'type' => self::value($subscriber->type),
            'status' => self::value($subscriber->status),
            'name' => $subscriber->name,
            'username' => $subscriber->username,
            'phone' => $subscriber->phone,
            'email' => $subscriber->email,
            'address' => $subscriber->address,
            'package_id' => self::id($subscriber->package_id),
            'site_id' => self::id($subscriber->site_id),
            'router_id' => self::id($subscriber->mikrotik_device_id),
            'static_ip' => $subscriber->static_ip,
            'mac_address' => $subscriber->mac_address,
            'has_access' => $subscriber->hasAccess(),
            'expires_at' => self::time($subscriber->expires_at),
            'grace_until' => self::time($subscriber->grace_until),
            'paused_until' => self::time($subscriber->paused_until),
            'data_used_bytes' => (int) $subscriber->data_used_bytes,
            'last_online_at' => self::time($subscriber->last_online_at),
            'created_at' => self::time($subscriber->created_at),
            'updated_at' => self::time($subscriber->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function package(Package $package): array
    {
        return [
            'id' => (int) $package->id,
            'name' => $package->name,
            'description' => $package->description,
            'type' => self::value($package->type),
            'status' => self::value($package->status),
            'price_minor' => (int) $package->price_minor,
            'currency' => $package->currency,
            'duration_value' => (int) $package->duration_value,
            'duration_unit' => self::value($package->duration_unit),
            'download_kbps' => self::int($package->download_kbps),
            'upload_kbps' => self::int($package->upload_kbps),
            'data_cap_bytes' => self::int($package->data_cap_bytes),
            'device_limit' => self::int($package->device_limit),
            'grace_minutes' => (int) $package->grace_minutes,
            'fup_limit_bytes' => self::int($package->fup_limit_bytes),
            'fup_action' => $package->fup_action,
            'archived' => $package->trashed(),
            'created_at' => self::time($package->created_at),
            'updated_at' => self::time($package->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function payment(Payment $payment): array
    {
        return [
            'id' => (int) $payment->id,
            'reference' => $payment->reference,
            'receipt_number' => $payment->receipt_number,
            'subscriber_id' => self::id($payment->subscriber_id),
            'package_id' => self::id($payment->package_id),
            'invoice_id' => self::id($payment->invoice_id),
            'router_id' => self::id($payment->mikrotik_device_id),
            'provider' => $payment->provider,
            'method' => self::value($payment->method),
            'purpose' => self::value($payment->purpose),
            'channel' => $payment->channel,
            'status' => self::value($payment->status),
            'amount_minor' => (int) $payment->amount_minor,
            'currency' => $payment->currency,
            'payer_phone' => $payment->payer_phone,
            'renews_service' => (bool) $payment->renews_service,
            'confirmed_at' => self::time($payment->confirmed_at),
            'reversed_at' => self::time($payment->reversed_at),
            'created_at' => self::time($payment->created_at),
            'updated_at' => self::time($payment->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function extension(ServiceExtension $extension): array
    {
        return [
            'id' => (int) $extension->id,
            'package_id' => self::id($extension->package_id),
            'reason' => self::value($extension->reason),
            'previous_expires_at' => self::time($extension->previous_expires_at),
            'new_expires_at' => self::time($extension->new_expires_at),
            'created_at' => self::time($extension->created_at),
        ];
    }

    public static function time(?CarbonInterface $time): ?string
    {
        return $time?->copy()->utc()->toIso8601ZuluString();
    }

    private static function value(BackedEnum|string|null $value): string|int|null
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    private static function id(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
