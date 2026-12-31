<?php

namespace App\Http\Controllers\Onboarding;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class GettingStartedController extends Controller
{
    /**
     * The steps from a new workspace to its first paid subscriber.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: Permission}>
     */
    private const STEPS = [
        [
            'Set up workspace branding',
            'Add your logo, brand colour and support contacts so customers recognise your portal and receipts.',
            'workspace.settings',
            'Open workspace settings',
            Permission::WorkspaceManage,
        ],
        [
            'Create a package',
            'Define what you sell: the speed, how long access lasts and the price.',
            'packages.create',
            'Create package',
            Permission::PackagesManage,
        ],
        [
            'Connect a router',
            'Add your MikroTik router and run its setup so it can check customer logins here.',
            'routers.index',
            'Open routers',
            Permission::RoutersView,
        ],
        [
            'Add a test subscriber',
            'Create a customer connection you can use to try the full flow before inviting real customers.',
            'subscribers.create',
            'Add subscriber',
            Permission::SubscribersCreate,
        ],
        [
            'Configure payments',
            'Connect the payment gateway that collects mobile money from your customers.',
            'payments.gateway.edit',
            'Set up payments',
            Permission::IntegrationsManage,
        ],
        [
            'Configure SMS',
            'Connect your SMS provider so customers receive payment confirmations and reminders.',
            'messages.provider.edit',
            'Set up SMS',
            Permission::IntegrationsManage,
        ],
        [
            'Take a test payment',
            'Record or collect a payment for your test subscriber to activate their access.',
            'payments.create',
            'Record payment',
            Permission::PaymentsCreate,
        ],
        [
            'Check the subscriber is online',
            'Log in as the test subscriber through your router and confirm their session appears.',
            'sessions.index',
            'View sessions',
            Permission::SessionsView,
        ],
    ];

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user->account_id === null, 404);

        $steps = array_map(fn (array $step) => [
            'title' => $step[0],
            'explanation' => $step[1],
            'route' => $step[2],
            'action' => $step[3],
            'url' => Route::has($step[2]) && $user->hasPermission($step[4]) ? route($step[2]) : null,
        ], self::STEPS);

        return view('onboarding.index', ['steps' => $steps]);
    }
}
