<?php

namespace App\Events;

use App\Models\ServiceExtension;
use App\Models\Subscriber;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SubscriberRenewed implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Subscriber $subscriber,
        public ServiceExtension $extension,
    ) {}
}
