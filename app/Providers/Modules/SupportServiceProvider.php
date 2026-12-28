<?php

namespace App\Providers\Modules;

use App\Contracts\TicketService;
use App\Services\Support\TicketManager;
use Illuminate\Support\ServiceProvider;

class SupportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TicketService::class, TicketManager::class);
    }

    public function boot(): void
    {
        // This module has no listeners or schedules.
    }
}
