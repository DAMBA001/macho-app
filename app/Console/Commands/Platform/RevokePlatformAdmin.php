<?php

namespace App\Console\Commands\Platform;

class RevokePlatformAdmin extends PlatformAdminCommand
{
    protected $signature = 'platform:revoke-admin {email : The email of a platform admin}';

    protected $description = 'Remove a user\'s access to the platform admin console';

    protected function grants(): bool
    {
        return false;
    }
}
