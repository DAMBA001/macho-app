<?php

namespace App\Http\Middleware;

use App\Services\Security\PasswordConfirmation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks for the user's password again before a sensitive action.
 * Apply with ->middleware('reconfirm').
 *
 * Downloads use ->middleware('reconfirm:<landing route>'). After confirming,
 * the browser opens that page with the same query string, because a file
 * download would otherwise leave the browser on the confirmation page.
 */
class RequirePasswordConfirmation
{
    public function __construct(private readonly PasswordConfirmation $confirmation) {}

    public function handle(Request $request, Closure $next, ?string $landing = null): Response
    {
        if ($request->user() && ! $this->confirmation->isConfirmed($request)) {
            $response = $this->confirmation->challenge($request);

            if ($landing !== null && ! $request->expectsJson()) {
                $query = $request->getQueryString();
                $request->session()->put('url.intended', route($landing, $this->landingParameters($request, $landing)).($query ? '?'.$query : ''));
            }

            return $response;
        }

        return $next($request);
    }

    /** Carry over the route parameters the landing route shares with this one. */
    private function landingParameters(Request $request, string $landing): array
    {
        $target = Route::getRoutes()->getByName($landing);
        $current = $request->route();

        if ($target === null || $current === null) {
            return [];
        }

        return array_intersect_key($current->parameters(), array_flip($target->parameterNames()));
    }
}
