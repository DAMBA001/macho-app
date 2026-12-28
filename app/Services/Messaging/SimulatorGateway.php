<?php

namespace App\Services\Messaging;

use App\Contracts\MessageGateway;
use App\Data\DeliveryResult;
use App\Data\OutboundMessage;
use App\Enums\MessageStatus;
use App\Models\Integration;
use Illuminate\Support\Str;
use RuntimeException;

/** Records messages as delivered without contacting a provider. */
class SimulatorGateway implements MessageGateway
{
    public const KEY = 'simulator';

    public static function allowed(): bool
    {
        return ! app()->isProduction();
    }

    public function send(Integration $integration, OutboundMessage $message): DeliveryResult
    {
        if (! self::allowed()) {
            throw new RuntimeException('The SMS simulator cannot be used in production.');
        }

        return new DeliveryResult(
            status: MessageStatus::Delivered,
            providerReference: 'sim_'.Str::uuid(),
            costMinor: 0,
        );
    }
}
