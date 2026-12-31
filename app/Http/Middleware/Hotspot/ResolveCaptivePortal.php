<?php

namespace App\Http\Middleware\Hotspot;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Services\Hotspot\CaptivePortal;
use App\Services\Hotspot\PortalSession;
use App\Services\Hotspot\PortalTheme;
use App\Services\PlanLimitService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class ResolveCaptivePortal
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PlanLimitService $plans,
        private readonly PortalSession $session,
        private readonly PortalTheme $theme,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = (string) $request->route('slug');
        $routerId = (int) $request->route('router');

        $account = Account::query()->where('slug', $slug)->first();
        abort_if($account === null, 404);

        $this->tenant->set($account);

        $router = MikrotikDevice::query()->where('account_id', $account->getKey())->find($routerId);
        abort_if($router === null, 404);

        $connection = RouterConnection::query()
            ->where('account_id', $account->getKey())
            ->where('mikrotik_device_id', $router->getKey())
            ->where('hotspot_enabled', true)
            ->first();
        abort_if($connection === null, 404);

        $portal = new CaptivePortal($account, $router, $connection);
        $request->attributes->set(CaptivePortal::ATTRIBUTE, $portal);

        $nonce = Vite::useCspNonce();
        view()->share('nonce', $nonce);

        if (! $this->plans->hasAccess($account)) {
            $response = $request->expectsJson()
                ? response()->json(['message' => 'This Wi-Fi service is unavailable right now.'], 403)
                : response()->view('hotspot.portal.message', [
                    'theme' => $this->theme->for($account),
                    'logoUrl' => null,
                    'heading' => 'Wi-Fi is unavailable',
                    'message' => 'This Wi-Fi service is not available right now. Please try again later.',
                    'backUrl' => null,
                ], 403);

            return $this->secure($response, $nonce);
        }

        if ($request->routeIs('captive.show')) {
            $this->session->capture($request, $portal);
        }

        return $this->secure($next($request), $nonce);
    }

    private function secure(Response $response, string $nonce): Response
    {
        // form-action is left open: browsers apply it to the redirect the router
        // sends after login, which goes to the customer's original destination.
        $headers = $response->headers;
        $headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'none'",
            "style-src 'nonce-{$nonce}'",
            "script-src 'nonce-{$nonce}'",
            "img-src 'self' data:",
            "connect-src 'self'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
        ]));
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');

        if (! str_starts_with((string) $headers->get('Content-Type'), 'image/')) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
