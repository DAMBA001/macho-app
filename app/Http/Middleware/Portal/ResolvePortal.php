<?php

namespace App\Http\Middleware\Portal;

use App\Contracts\TicketService;
use App\Models\Account;
use App\Services\Hotspot\PortalTheme;
use App\Services\PlanLimitService;
use App\Services\Portal\PortalAuth;
use App\Services\Portal\PortalContext;
use App\Services\Portal\PortalSettings;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class ResolvePortal
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PlanLimitService $plans,
        private readonly PortalSettings $settings,
        private readonly PortalAuth $auth,
        private readonly PortalTheme $theme,
        private readonly Container $container,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = Account::query()->where('slug', (string) $request->route('slug'))->first();
        abort_if($account === null, 404);

        $this->tenant->set($account);

        $portal = new PortalContext($account);
        $request->attributes->set(PortalContext::ATTRIBUTE, $portal);
        URL::defaults(['slug' => $account->slug]);
        $request->route()->forgetParameter('slug');

        $nonce = Vite::useCspNonce();
        view()->share([
            'nonce' => $nonce,
            'portal' => $portal,
            'theme' => $this->theme->for($account),
            'logoUrl' => $portal->url('logo'),
            'subscriber' => null,
            'ticketsEnabled' => $this->container->bound(TicketService::class),
        ]);

        if (! $this->plans->hasAccess($account) || ! $this->settings->enabled($account)) {
            view()->share('logoUrl', null);

            $response = $request->expectsJson()
                ? response()->json(['message' => 'The customer portal is unavailable right now.'], 403)
                : response()->view('portal.message', [
                    'heading' => 'Portal unavailable',
                    'message' => 'The customer portal is not available right now. Please contact support or try again later.',
                    'backUrl' => null,
                ], 403);

            return $this->secure($response, $nonce);
        }

        $subscriber = $this->auth->current($request, $account);
        $portal->signIn($subscriber);
        view()->share('subscriber', $subscriber);

        return $this->secure($next($request), $nonce);
    }

    private function secure(Response $response, string $nonce): Response
    {
        $headers = $response->headers;
        $type = (string) $headers->get('Content-Type');

        if (! str_starts_with($type, 'application/pdf')) {
            $headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'none'",
                "style-src 'nonce-{$nonce}'",
                "script-src 'nonce-{$nonce}'",
                "img-src 'self' data:",
                "connect-src 'self'",
                "form-action 'self'",
                "base-uri 'none'",
                "frame-ancestors 'none'",
            ]));
        }

        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');

        if (! str_starts_with($type, 'image/')) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
