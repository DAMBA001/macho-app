<?php

namespace App\Services\Sessions;

use Closure;

/**
 * Records Disconnect-Requests instead of contacting a router.
 */
class FakeDisconnectTransport implements DisconnectTransport
{
    /** @var list<DisconnectRequest> */
    public array $requests = [];

    public bool $offline = false;

    /** @var (Closure(DisconnectRequest): DisconnectReply)|null */
    public ?Closure $responder = null;

    public function send(DisconnectRequest $request): DisconnectReply
    {
        $this->requests[] = $request;

        if ($this->offline) {
            throw new SessionDisconnectException('The router did not answer the disconnect request.', unreachable: true);
        }

        return $this->responder !== null ? ($this->responder)($request) : new DisconnectReply(true);
    }

    /** @return list<int> */
    public function sessionIds(): array
    {
        return array_map(fn (DisconnectRequest $request) => $request->sessionId, $this->requests);
    }
}
