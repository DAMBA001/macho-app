<?php

namespace App\Console\Commands\Platform;

class GrantPlatformAdmin extends PlatformAdminCommand
{
    protected $signature = 'platform:grant-admin {email : The email of an existing user}';

    protected $description = 'Give a user access to the platform admin console';

    protected function grants(): bool
    {
        return true;
    }
}
