<?php

namespace App\Services\Sessions;

interface DisconnectTransport
{
    /**
     * Send a RADIUS Disconnect-Request and return the router's verified answer.
     *
     * @throws SessionDisconnectException when the router cannot be reached or does not answer
     */
    public function send(DisconnectRequest $request): DisconnectReply;
}
