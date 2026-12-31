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
    public const PASSWORD_KEY = 'auth.password_fingerprint';

    /**
     * Delete the member's stored sessions, optionally keeping one. Returns how many were deleted.
     */
    public function revoke(User $user, ?string $except = null): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))
            ->delete();
    }

    /**
     * Sign out any remaining session that belongs to an inactive member
     * or that was opened before the member's password changed.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $user = null;

        if ($request->hasSession() && ($request->session()->has($guard->getName()) || $request->cookies->has($guard->getRecallerName()))) {
            $user = $guard->user();

            if ($user instanceof User && (! $user->isActiveStaff() || $this->passwordChanged($request, $user))) {
                $guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Unauthenticated.'], 401);
                }

                return redirect()->route('login');
            }
        }

        $response = $next($request);

        // Record the password this session was opened with, including a change made by this same session.
        if ($request->hasSession() && $request->session()->has($guard->getName())) {
            $current = $guard->user();

            if ($current instanceof User) {
                $request->session()->put(self::PASSWORD_KEY, $this->fingerprint($current));
            }
        }

        return $response;
    }

    private function passwordChanged(Request $request, User $user): bool
    {
        $stored = $request->session()->get(self::PASSWORD_KEY);

        if (! is_array($stored) || (int) ($stored['user'] ?? 0) !== (int) $user->getKey()) {
            return false;
        }

        return ! hash_equals((string) ($stored['hash'] ?? ''), $this->fingerprint($user)['hash']);
    }

    /** @return array{user: int, hash: string} */
    private function fingerprint(User $user): array
    {
        return [
            'user' => (int) $user->getKey(),
            'hash' => hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key')),
        ];
    }
}
