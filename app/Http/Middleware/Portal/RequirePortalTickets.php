<?php

namespace App\Http\Middleware\Portal;

use App\Contracts\TicketService;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePortalTickets
{
    public function __construct(private readonly Container $container) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->container->bound(TicketService::class), 404);

        return $next($request);
    }
}
