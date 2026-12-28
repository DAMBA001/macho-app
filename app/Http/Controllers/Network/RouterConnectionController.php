<?php

namespace App\Http\Controllers\Network;

use App\Contracts\RouterProvisioner;
use App\Enums\RouterConnectionStatus;
use App\Enums\RouterMode;
use App\Enums\RouterOperationStatus;
use App\Http\Controllers\Controller;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterConnectionMonitor;
use App\Services\Network\RouterServiceTemplates;
use App\Services\Network\WireGuardRouterProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

class RouterConnectionController extends Controller
{
    public function setup(Request $request, MikrotikDevice $router, WireGuardRouterProvisioner $provisioner): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['nullable', Rule::enum(RouterMode::class)],
        ]);

        try {
            $command = $provisioner->issueSetupCommand(
                $router,
                isset($validated['mode']) ? RouterMode::from($validated['mode']) : null,
            );
        } catch (NetworkException $exception) {
            return redirect()->route('routers.show', $router)->with('error', $exception->getMessage());
        }

        return redirect()->route('routers.show', $router)->with('router_setup_command', [
            'router' => $router->id,
            'command' => Crypt::encryptString($command),
        ]);
    }

    public function mode(Request $request, MikrotikDevice $router, WireGuardRouterProvisioner $provisioner): RedirectResponse
    {
        $validated = $request->validate(['mode' => ['required', Rule::enum(RouterMode::class)]]);
        $connection = $this->connection($router);
        $mode = RouterMode::from($validated['mode']);
        $previous = $connection->mode;

        $connection = $provisioner->changeMode($connection, $mode);

        $message = $mode === RouterMode::Managed ? 'Router switched to managed mode.' : 'Router switched to read-only mode.';

        if ($previous !== $mode && $connection->setup_token_hash === null) {
            $message .= ' Create and run a new setup command to apply the matching permissions on the router itself.';
        }

        return redirect()->route('routers.show', $router)->with('success', $message);
    }

    public function check(MikrotikDevice $router, RouterConnectionMonitor $monitor): RedirectResponse
    {
        $connection = $this->connection($router);

        try {
            $connection = $monitor->check($connection);
        } catch (NetworkException $exception) {
            return redirect()->route('routers.show', $router)->with('error', $exception->getMessage());
        }

        $redirect = redirect()->route('routers.show', $router);

        return $connection->status === RouterConnectionStatus::Online
            ? $redirect->with('success', 'The router is online over the tunnel.')
            : $redirect->with('error', $connection->last_error ?? 'The router is not online yet.');
    }

    public function services(Request $request, MikrotikDevice $router, RouterProvisioner $provisioner): RedirectResponse
    {
        $connection = $this->connection($router);

        $validated = $request->validate([
            'services' => ['required', 'array', 'min:1'],
            'services.*' => ['string', Rule::in(RouterServiceTemplates::SERVICES)],
            'ports' => ['required', 'string', 'max:1000'],
            'subnet' => ['nullable', 'string', 'max:43'],
        ]);

        $ports = preg_split('/[\s,]+/', trim($validated['ports']), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        try {
            $operation = $provisioner->configureServices($connection, array_values($validated['services']), $ports, $validated['subnet'] ?? null);
        } catch (NetworkException $exception) {
            return redirect()->route('routers.show', $router)->withInput()->with('error', $exception->getMessage());
        }

        $redirect = redirect()->route('routers.show', $router);

        return match ($operation->status) {
            RouterOperationStatus::Succeeded => $redirect->with('success', 'Services configured on the router.'),
            RouterOperationStatus::Failed => $redirect->with('error', $operation->error ?? 'The service configuration failed.'),
            default => $redirect->with('success', 'Service configuration queued. Refresh this page to see the result.'),
        };
    }

    public function release(MikrotikDevice $router, RouterProvisioner $provisioner): RedirectResponse
    {
        $connection = $this->connection($router);

        try {
            $provisioner->release($connection);
        } catch (NetworkException $exception) {
            return redirect()->route('routers.show', $router)->with('error', $exception->getMessage());
        }

        return redirect()->route('routers.show', $router)->with('success', 'Tunnel connection released.');
    }

    private function connection(MikrotikDevice $router): RouterConnection
    {
        return $router->routerConnection ?? abort(404);
    }
}
