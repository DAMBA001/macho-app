<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Services\Payments\GatewaySettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GatewaySettingsController extends Controller
{
    public function __construct(private readonly GatewaySettings $settings) {}

    public function edit(): View
    {
        return view('payments.gateway', [
            'settings' => $this->settings->summary(),
            'callbackHeader' => config('payments.iotec.callback_header'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'clear_credentials' => ['sometimes', 'boolean'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:512'],
            'wallet_id' => ['nullable', 'uuid'],
            'callback_secret' => ['nullable', 'string', 'min:16', 'max:255', 'regex:/^[\x21-\x7E]+$/'],
        ], [
            'callback_secret.regex' => 'Use letters, numbers and symbols without spaces.',
        ]);

        $this->settings->save($request->boolean('enabled'), $data, $request->boolean('clear_credentials'));

        return redirect()->route('payments.gateway.edit')->with('success', 'Payment gateway settings saved.');
    }
}
