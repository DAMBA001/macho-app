<?php

namespace App\Listeners\Network;

use App\Enums\RouterConnectionStatus;
use App\Events\RouterCameOnline;
use App\Events\RouterWentOffline;
use App\Models\MikrotikDevice;
use App\Services\Network\RouterStatusHistory;
use App\Tenancy\TenantContext;
use Throwable;

class RecordRouterStatus
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly RouterStatusHistory $history,
    ) {}

    public function offline(RouterWentOffline $event): void
    {
        $this->record($event->router, RouterConnectionStatus::Offline);
    }

    public function online(RouterCameOnline $event): void
    {
        $this->record($event->router, RouterConnectionStatus::Online);
    }

    private function record(MikrotikDevice $router, RouterConnectionStatus $status): void
    {
        try {
            $this->tenant->runAs((int) $router->account_id, fn () => $this->history->record((int) $router->getKey(), $status));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
