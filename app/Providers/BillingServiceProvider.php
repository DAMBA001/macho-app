<?php

namespace App\Providers;

use App\Contracts\AuditLogger;
use App\Contracts\SequenceGenerator;
use App\Enums\Permission;
use App\Models\User;
use App\Services\Foundation\DatabaseAuditLogger;
use App\Services\Foundation\DatabaseSequenceGenerator;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->bind(AuditLogger::class, DatabaseAuditLogger::class);
        $this->app->bind(SequenceGenerator::class, DatabaseSequenceGenerator::class);
    }

    public function boot(): void
    {
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user): bool => $user->hasPermission($permission));
        }
    }
}
