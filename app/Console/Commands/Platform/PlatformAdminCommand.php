<?php

namespace App\Console\Commands\Platform;

use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

abstract class PlatformAdminCommand extends Command
{
    abstract protected function grants(): bool;

    public function handle(TenantContext $tenant): int
    {
        $email = trim((string) $this->argument('email'));
        $user = User::query()->whereRaw('LOWER(email) = ?', [Str::lower($email)])->first();

        if ($user === null) {
            $this->error("No user has the email {$email}.");

            return self::FAILURE;
        }

        $grant = $this->grants();

        if ($grant && ! $user->isActiveStaff()) {
            $this->error("{$user->email} is inactive and cannot be a platform admin.");

            return self::FAILURE;
        }

        if ((bool) $user->is_platform_admin === $grant) {
            $this->info($grant ? "{$user->email} is already a platform admin." : "{$user->email} is not a platform admin.");

            return self::SUCCESS;
        }

        $update = fn () => $user->forceFill(['is_platform_admin' => $grant])->save();
        $user->account_id === null ? $update() : $tenant->runAs((int) $user->account_id, $update);

        $this->info($grant ? "Granted platform admin access to {$user->email}." : "Revoked platform admin access from {$user->email}.");

        if ($grant && ! $user->hasVerifiedEmail()) {
            $this->warn('This user must verify their email before opening the platform admin console.');
        }

        return self::SUCCESS;
    }
}
