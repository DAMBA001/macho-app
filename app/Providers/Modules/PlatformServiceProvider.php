<?php

namespace App\Providers\Modules;

use App\Console\Commands\Platform\GrantPlatformAdmin;
use App\Console\Commands\Platform\RevokePlatformAdmin;
use Illuminate\Support\ServiceProvider;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind this module's contracts here.
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                GrantPlatformAdmin::class,
                RevokePlatformAdmin::class,
            ]);
        }
    }
}
