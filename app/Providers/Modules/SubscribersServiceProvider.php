<?php

namespace App\Providers\Modules;

use App\Contracts\SubscriberService;
use App\Services\Subscribers\SubscriberManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\ServiceProvider;

class SubscribersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SubscriberService::class, SubscriberManager::class);
    }

    public function boot(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        if ($handler instanceof Handler) {
            $handler->dontFlash('access_password');
        }
    }
}
