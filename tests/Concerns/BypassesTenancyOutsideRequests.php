<?php

namespace Tests\Concerns;

use App\Tenancy\TenantContext;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Event;

/**
 * Lets older tests set up and inspect records directly. Requests and
 * commands still run with the real tenant scoping.
 */
trait BypassesTenancyOutsideRequests
{
    protected function setUpBypassesTenancyOutsideRequests(): void
    {
        $context = new class($this->app->make(AuthFactory::class)) extends TenantContext
        {
            public bool $inTestCode = true;

            public function isBypassed(): bool
            {
                return $this->inTestCode || parent::isBypassed();
            }
        };

        $this->app->instance(TenantContext::class, $context);

        $this->app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();

        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($context): void {
            if (str_starts_with($event->command, 'macho:')) {
                $context->inTestCode = false;
            }
        });

        Event::listen(CommandFinished::class, function () use ($context): void {
            $context->inTestCode = true;
        });
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $context = $this->app->make(TenantContext::class);
        $context->inTestCode = false;

        try {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            $context->inTestCode = true;
        }
    }
}
