<?php

namespace App\Http\Controllers\Network;

use App\Contracts\AuditLogger;
use App\Enums\RouterConnectionStatus;
use App\Enums\RouterOperationStatus;
use App\Http\Controllers\Controller;
use App\Models\MikrotikDevice;
use App\Models\RouterBackup;
use App\Models\RouterConnection;
use App\Services\Network\NetworkException;
use App\Services\Network\RouterBackups;
use App\Services\Network\RouterLogs;
use App\Services\Network\RouterOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RouterOperationController extends Controller
{
    public function reboot(MikrotikDevice $router, RouterOperations $operations): RedirectResponse
    {
        return $this->run($router, $operations, RouterOperations::REBOOT, 'Reboot command sent to the router.');
    }

    public function syncTime(MikrotikDevice $router, RouterOperations $operations): RedirectResponse
    {
        return $this->run($router, $operations, RouterOperations::SYNC_TIME, 'Router time synced.');
    }

    public function backup(MikrotikDevice $router, RouterOperations $operations): RedirectResponse
    {
        return $this->run($router, $operations, RouterOperations::BACKUP, 'Configuration backup stored.');
    }

    public function download(MikrotikDevice $router, int $backup, RouterBackups $backups, AuditLogger $audit): Response|RedirectResponse
    {
        $record = RouterBackup::query()->where('mikrotik_device_id', $router->id)->findOrFail($backup);

        try {
            $content = $backups->contents($record);
        } catch (NetworkException $exception) {
            return redirect()->route('routers.show', $router)->with('error', $exception->getMessage());
        }

        $audit->record('router.backup_downloaded', $record, context: ['mikrotik_device_id' => $router->id]);

        $name = (Str::slug($router->name) ?: 'router').'-'.$record->created_at->copy()->utc()->format('Ymd-His').'.rsc';

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function logs(MikrotikDevice $router, RouterLogs $logs): View
    {
        $connection = $this->connection($router);
        $entries = [];
        $error = null;

        if ($connection->setup_token_hash !== null || $connection->status !== RouterConnectionStatus::Online) {
            $error = 'The router must be online over the tunnel to read its log.';
        } else {
            try {
                $entries = $logs->recent($connection);
            } catch (NetworkException $exception) {
                $error = $exception->getMessage();
            }
        }

        return view('network.logs', [
            'router' => $router,
            'entries' => $entries,
            'error' => $error,
            'limit' => $logs->limit(),
        ]);
    }

    private function run(MikrotikDevice $router, RouterOperations $operations, string $kind, string $done): RedirectResponse
    {
        $connection = $this->connection($router);
        $redirect = redirect()->route('routers.show', $router);

        try {
            $operation = $operations->queue($connection, $kind);
        } catch (NetworkException $exception) {
            return $redirect->with('error', $exception->getMessage());
        }

        return match ($operation->status) {
            RouterOperationStatus::Succeeded => $redirect->with('success', $done),
            RouterOperationStatus::Failed => $redirect->with('error', $operation->error ?? 'The router operation failed.'),
            default => $redirect->with('success', RouterOperations::label($kind).' queued. Refresh this page to see the result.'),
        };
    }

    private function connection(MikrotikDevice $router): RouterConnection
    {
        return $router->routerConnection ?? abort(404);
    }
}
