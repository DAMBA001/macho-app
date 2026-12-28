<?php

namespace App\Providers\Modules;

use App\Http\Middleware\Foundation\AuditStaffActions;
use App\Http\Middleware\Foundation\RequireMonitoringAccess;
use App\Http\Middleware\Foundation\ResolvePushGatewayTenant;
use App\Services\Foundation\ActionAuditRecorder;
use App\Services\Foundation\AuthAuditListener;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class FoundationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ActionAuditRecorder::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(HttpKernel::class, function (HttpKernel $kernel): void {
            $kernel->prependMiddlewareToGroup('api', ResolvePushGatewayTenant::class);
            $kernel->appendMiddlewareToGroup('web', RequireMonitoringAccess::class);
            $kernel->appendMiddlewareToGroup('web', AuditStaffActions::class);
        });

        foreach (ActionAuditRecorder::watchedModels() as $model) {
            $model::created(fn (Model $record) => $this->app->make(ActionAuditRecorder::class)->created($record));
            $model::updated(fn (Model $record) => $this->app->make(ActionAuditRecorder::class)->updated($record));
            $model::deleting(fn (Model $record) => $this->app->make(ActionAuditRecorder::class)->deleting($record));
        }

        Event::listen(Login::class, [AuthAuditListener::class, 'login']);
        Event::listen(Logout::class, [AuthAuditListener::class, 'logout']);
        Event::listen(Registered::class, [AuthAuditListener::class, 'registered']);
        Event::listen(PasswordReset::class, [AuthAuditListener::class, 'passwordReset']);
        Event::listen(Verified::class, [AuthAuditListener::class, 'verified']);
    }
}
