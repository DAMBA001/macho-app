<?php

namespace App\Services\Hotspot;

use App\Models\Account;
use App\Models\MikrotikDevice;
use App\Models\RouterConnection;
use Illuminate\Http\Request;

/** The workspace and router one captive portal request is for. */
final readonly class CaptivePortal
{
    public const ATTRIBUTE = 'hotspot.portal';

    public function __construct(
        public Account $account,
        public MikrotikDevice $router,
        public RouterConnection $connection,
    ) {}

    public static function of(Request $request): self
    {
        return $request->attributes->get(self::ATTRIBUTE);
    }

    /** @param  array<string, mixed>  $parameters */
    public function url(string $name, array $parameters = []): string
    {
        return route($name, ['slug' => $this->account->slug, 'router' => $this->router->getKey()] + $parameters, false);
    }

    public function key(): string
    {
        return 'hotspot.portal.'.$this->account->getKey().'-'.$this->router->getKey();
    }
}
