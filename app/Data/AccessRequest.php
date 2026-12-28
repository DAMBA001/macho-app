<?php

namespace App\Data;

use App\Models\MikrotikDevice;

final readonly class AccessRequest
{
    public function __construct(
        public MikrotikDevice $router,
        public string $username,
        public string $password,
        public ?string $macAddress = null,
        public ?string $serviceType = null,
    ) {}
}
