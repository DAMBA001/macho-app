<?php

namespace App\Contracts;

use App\Models\NetworkSession;
use App\Models\Subscriber;

interface SessionController
{
    public function disconnect(NetworkSession $session): void;

    public function disconnectSubscriber(Subscriber $subscriber): void;
}
