<?php

namespace App\Contracts;

use App\Data\DeliveryResult;
use App\Data\OutboundMessage;
use App\Models\Integration;

interface MessageGateway
{
    public function send(Integration $integration, OutboundMessage $message): DeliveryResult;
}
