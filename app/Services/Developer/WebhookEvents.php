<?php

namespace App\Services\Developer;

class WebhookEvents
{
    public const PAYMENT_CONFIRMED = 'payment.confirmed';

    public const PAYMENT_REVERSED = 'payment.reversed';

    public const SUBSCRIBER_CREATED = 'subscriber.created';

    public const SUBSCRIBER_RENEWED = 'subscriber.renewed';

    public const SUBSCRIBER_EXPIRED = 'subscriber.expired';

    public const TEST = 'webhook.test';

    /** @var array<string, string> */
    public const ALL = [
        self::PAYMENT_CONFIRMED => 'Payment confirmed',
        self::PAYMENT_REVERSED => 'Payment reversed',
        self::SUBSCRIBER_CREATED => 'Subscriber created',
        self::SUBSCRIBER_RENEWED => 'Subscriber renewed',
        self::SUBSCRIBER_EXPIRED => 'Subscriber expired',
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    public static function label(string $event): string
    {
        return $event === self::TEST ? 'Test event' : (self::ALL[$event] ?? $event);
    }
}
