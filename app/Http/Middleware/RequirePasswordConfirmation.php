<?php

namespace App\Http\Middleware;

use App\Services\Security\PasswordConfirmation;
use Closure;
use Illuminate\Http\Request;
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
                $request->session()->put('url.intended', route($landing).($query ? '?'.$query : ''));
            }

            return $response;
        }

        return $next($request);
    }
}
