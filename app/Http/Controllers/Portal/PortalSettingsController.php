<?php

namespace App\Http\Controllers\Portal;

use App\Contracts\TicketService;
use App\Enums\SubscriberStatus;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Subscriber;
use App\Services\Portal\PortalSettings;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PortalSettingsController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PortalSettings $settings,
    ) {}

    public function index(Request $request, Container $container): View
    {
        $account = $this->account($request);

        return view('portal.settings', [
            'account' => $account,
            'enabled' => $this->settings->enabled($account),
            'url' => $this->settings->url($account),
            'eligible' => Subscriber::query()
                ->where('account_id', $account->getKey())
                ->where('type', SubscriberType::Pppoe->value)
                ->where('status', '!=', SubscriberStatus::Blocked->value)
                ->count(),
            'tickets' => $container->bound(TicketService::class),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->account($request);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN);

        $this->settings->setEnabled($enabled);

        return redirect()->route('portal-settings.index')
            ->with('status', $enabled ? 'The customer portal is on.' : 'The customer portal is off.');
    }

    private function account(Request $request): Account
    {
        abort_if($request->user()?->account_id === null, 404);

        return $this->tenant->account();
    }
}
