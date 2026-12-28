<?php

namespace App\Services\Staff;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends every browser session of a staff member.
 */
class StaffSessions
{
    /**
     * Delete the member's stored sessions. Returns how many were deleted.
     */
    public function revoke(User $user): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->delete();
    }

    /**
     * Sign out any remaining session that belongs to an inactive member.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');

        if ($request->hasSession() && ($request->session()->has($guard->getName()) || $request->cookies->has($guard->getRecallerName()))) {
            $user = $guard->user();

            if ($user instanceof User && ! $user->isActiveStaff()) {
                $guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Unauthenticated.'], 401);
                }

                return redirect()->route('login');
            }
        }

        return $next($request);
    }
}
