<?php

namespace App\Http\Controllers\Network;

use App\Http\Controllers\Controller;
use App\Services\Network\RouterAlertSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RouterAlertController extends Controller
{
    public function edit(Request $request, RouterAlertSettings $settings): View
    {
        $account = $request->user()->account;
        $staff = $settings->staff($account);

        return view('network.alerts', [
            'staff' => $staff,
            'phones' => $staff->mapWithKeys(fn ($user) => [$user->id => $settings->phone($user, $account)]),
            'chosen' => $settings->chosen($account),
            'cooldown' => max(0, (int) config('network.alerts.cooldown_minutes', 15)),
        ]);
    }

    public function update(Request $request, RouterAlertSettings $settings): RedirectResponse
    {
        $member = Rule::exists('users', 'id')->where('account_id', $request->user()->account_id);

        $validated = $request->validate([
            'email' => ['nullable', 'array'],
            'email.*' => ['integer', $member],
            'sms' => ['nullable', 'array'],
            'sms.*' => ['integer', $member],
        ]);

        $settings->update(
            array_values(array_map('intval', $validated['email'] ?? [])),
            array_values(array_map('intval', $validated['sms'] ?? [])),
        );

        return redirect()->route('routers.alerts')->with('success', 'Router alert recipients saved.');
    }
}
