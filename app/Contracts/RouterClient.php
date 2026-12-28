<?php

namespace App\Contracts;

use App\Models\RouterConnection;

interface RouterClient
{
    /**
     * Run one RouterOS command and return its rows.
     * Implementations must refuse writes unless the connection is managed.
     *
     * @param  array<string, scalar>  $arguments
     * @return list<array<string, mixed>>
     */
    public function execute(RouterConnection $connection, string $command, array $arguments = []): array;
}
