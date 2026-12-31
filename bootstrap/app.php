<?php

use App\Http\Middleware\ProtectSensitiveRoutes;
use App\Http\Middleware\RequirePasswordConfirmation;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['reconfirm' => RequirePasswordConfirmation::class]);
        $middleware->web(append: [ProtectSensitiveRoutes::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
