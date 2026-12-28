<?php

namespace App\Data;

use App\Models\MikrotikDevice;
use Carbon\CarbonImmutable;

final readonly class AccountingUpdate
{
    public function __construct(
        public MikrotikDevice $router,
        public string $statusType,
        public string $sessionKey,
        public string $acctSessionId,
        public string $username,
        public CarbonImmutable $occurredAt,
        public int $uploadBytes = 0,
        public int $downloadBytes = 0,
        public ?string $framedIp = null,
        public ?string $macAddress = null,
        public ?string $serviceType = null,
        public ?string $terminateCause = null,
    ) {}
}
