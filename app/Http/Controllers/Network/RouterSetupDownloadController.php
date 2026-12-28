<?php

namespace App\Http\Controllers\Network;

use App\Http\Controllers\Controller;
use App\Services\Network\NetworkException;
use App\Services\Network\WireGuardRouterProvisioner;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class RouterSetupDownloadController extends Controller
{
    public function __invoke(Request $request, string $token, WireGuardRouterProvisioner $provisioner): Response
    {
        // A HEAD request must not use up the token.
        abort_if($request->isMethod('HEAD'), 405);

        try {
            $script = $provisioner->redeemSetupToken($token);
        } catch (NetworkException $exception) {
            report($exception);

            return $this->text('Router setup is unavailable right now.', 503);
        }

        if ($script === null) {
            return $this->text('This setup link has expired or was already used.', 404);
        }

        return $this->text($script, 200);
    }

    private function text(string $body, int $status): Response
    {
        return response($body, $status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
