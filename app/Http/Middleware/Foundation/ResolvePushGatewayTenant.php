<?php

namespace App\Http\Middleware\Foundation;

use App\Models\MikrotikDevice;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routers push snapshots without a signed-in user. This finds the gateway
 * across accounts and runs the request as its owner, so route binding and
 * ingestion see that account. The push controller still checks the token.
 */
class ResolvePushGatewayTenant
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if ($route?->getName() !== 'api.mikrotik.snapshots.store') {
            return $next($request);
        }

        $id = $route->parameter('mikrotikDevice');

        abort_unless(is_scalar($id) && ctype_digit((string) $id) && strlen((string) $id) <= 18, 404);

        $accountId = $this->tenant->acrossAccounts(
            fn () => MikrotikDevice::query()->whereKey($id)->value('account_id')
        );

        if ($accountId === null) {
            return $next($request);
        }

        return $this->tenant->runAs((int) $accountId, fn () => $next($request));
    }
}
