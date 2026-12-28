<?php

namespace App\Http\Controllers\Hotspot;

use App\Contracts\VoucherService;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Services\Hotspot\HotspotCatalog;
use App\Services\Hotspot\HotspotSettings;
use App\Services\Hotspot\PortalAddress;
use App\Services\Hotspot\PortalTheme;
use App\Services\Hotspot\RouterHandoff;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class HotspotSettingsController extends Controller
{
    public function __construct(
        private readonly Container $container,
        private readonly TenantContext $tenant,
        private readonly HotspotSettings $settings,
        private readonly HotspotCatalog $catalog,
        private readonly PortalAddress $address,
        private readonly PortalTheme $theme,
        private readonly RouterHandoff $handoff,
    ) {}

    public function index(Request $request): View
    {
        $account = $this->account($request);
        $routers = $this->routers($account)->with(['routerConnection', 'site'])->orderBy('name')->orderBy('id')->get();

        $rows = $routers->map(fn (MikrotikDevice $router) => [
            'router' => $router,
            'url' => filled($account->slug) ? $this->address->for($account, $router) : null,
            'gateway' => $this->handoff->gateway($router->routerConnection),
            'packages' => $this->catalog->packages($account, $router)->count(),
        ]);

        return view('hotspot.index', [
            'account' => $account,
            'rows' => $rows,
            'prefix' => $this->settings->prefix($account),
            'maxPrefix' => $this->settings->maxPrefixLength(),
            'example' => $this->settings->prefix($account).str_repeat('x', max(6, (int) config('hotspot.username.random_length', 8))),
            'portalHost' => $this->address->host(),
            'vouchers' => $this->container->bound(VoucherService::class),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->account($request);

        $data = $request->validate([
            'username_prefix' => ['nullable', 'string', 'max:'.$this->settings->maxPrefixLength(), 'regex:'.HotspotSettings::PREFIX_PATTERN],
        ], [
            'username_prefix.regex' => 'Use only letters, digits and . _ @ + -.',
        ]);

        $this->settings->updatePrefix((string) ($data['username_prefix'] ?? ''));

        return redirect()->route('hotspot.index')->with('status', 'Captive portal settings saved.');
    }

    public function preview(Request $request): Response
    {
        $account = $this->account($request);
        $routerId = $request->query('router');

        $router = is_string($routerId) && preg_match('/^[0-9]{1,18}$/', $routerId) === 1
            ? $this->routers($account)->whereKey((int) $routerId)->firstOrFail()
            : $this->routers($account)->orderBy('name')->orderBy('id')->first();

        $nonce = Vite::useCspNonce();
        $terms = $account->terms;
        $vouchers = $this->container->bound(VoucherService::class);
        $tab = $request->query('tab');
        $tabs = $vouchers ? ['buy', 'login', 'voucher'] : ['buy', 'login'];
        $self = route('hotspot.preview', $router ? ['router' => $router->getKey()] : [], false);

        $response = response()->view('hotspot.portal.show', [
            'nonce' => $nonce,
            'theme' => $this->theme->for($account),
            'logoUrl' => route('hotspot.logo', [], false),
            'packages' => $this->catalog->packages($account, $router)->map(fn ($package) => $this->catalog->present($package))->all(),
            'terms' => is_string($terms) && trim($terms) !== '' ? $terms : null,
            'vouchers' => $vouchers,
            'tab' => in_array($tab, $tabs, true) ? $tab : 'buy',
            'preview' => true,
            'urls' => ['show' => $self, 'purchase' => '#', 'login' => '#', 'voucher' => '#'],
            'routerError' => false,
            'resumeUrl' => null,
        ]);

        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'none'",
            "style-src 'nonce-{$nonce}'",
            "script-src 'nonce-{$nonce}'",
            "img-src 'self' data:",
            "form-action 'none'",
            "base-uri 'none'",
            "frame-ancestors 'self'",
        ]));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function logo(Request $request): Response
    {
        return $this->theme->logo($this->account($request));
    }

    public function loginPage(Request $request, string $router): Response
    {
        $account = $this->account($request);
        $device = $this->routers($account)->whereKey((int) $router)->firstOrFail();
        abort_if(blank($account->slug) || $this->address->host() === null, 404);

        return response($this->address->loginPage($account, $device), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="login.html"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function account(Request $request): Account
    {
        abort_if($request->user()?->account_id === null, 404);

        return $this->tenant->account();
    }

    /** @return Builder<MikrotikDevice> */
    private function routers(Account $account): Builder
    {
        return MikrotikDevice::query()
            ->where('account_id', $account->getKey())
            ->whereHas('routerConnection', fn (Builder $query) => $query
                ->where('account_id', $account->getKey())
                ->where('hotspot_enabled', true));
    }
}
