<?php

namespace App\Contracts;

use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Models\RouterOperation;

interface RouterProvisioner
{
    /** Create or reset a connection and return the one-time setup command. */
    public function issueSetupCommand(MikrotikDevice $router): string;

    /**
     * @param  list<string>  $services  'pppoe' and/or 'hotspot'
     * @param  list<string>  $ports
     */
    public function configureServices(RouterConnection $connection, array $services, array $ports, ?string $subnet = null): RouterOperation;

    public function release(RouterConnection $connection): void;
}
