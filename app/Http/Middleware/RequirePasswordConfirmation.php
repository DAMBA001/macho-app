<?php

namespace App\Http\Middleware;

use App\Services\Security\PasswordConfirmation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks for the user's password again before a sensitive action.
 * Apply with ->middleware('reconfirm').
 */
class RequirePasswordConfirmation
{
    public function __construct(private readonly PasswordConfirmation $confirmation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $this->confirmation->isConfirmed($request)) {
            return $this->confirmation->challenge($request);
        }

        return $next($request);
    }
}
