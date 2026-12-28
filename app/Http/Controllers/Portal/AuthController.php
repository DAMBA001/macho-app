<?php

namespace App\Http\Controllers\Portal;

use App\Services\Portal\PortalAudit;
use App\Services\Portal\PortalAuth;
use App\Services\Portal\PortalInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuthController extends PortalController
{
    private const REFUSED = 'The username or password is incorrect.';

    public function __construct(
        private readonly PortalAuth $auth,
        private readonly PortalAudit $audit,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        $portal = $this->portal($request);

        if ($portal->guest() !== null) {
            return $this->to($portal, 'home');
        }

        return view('portal.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $portal = $this->portal($request);
        $username = trim(PortalInput::clean($request->input('username')) ?? '');
        $password = PortalInput::clean($request->input('password')) ?? '';

        $valid = $username !== '' && mb_strlen($username) <= 128 && $password !== '' && strlen($password) <= 256;
        $subscriber = $valid ? $this->auth->attempt($portal->account, $username, $password) : null;

        if ($subscriber === null) {
            return $this->failed($request, $portal->url('login'), ['login' => self::REFUSED], ['username']);
        }

        $this->auth->login($request, $subscriber);
        $portal->signIn($subscriber);
        $this->audit->record($portal, 'login');

        return $this->to($portal, 'home');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $portal = $this->portal($request);
        $this->audit->record($portal, 'logout');
        $this->auth->logout($request);

        return $this->to($portal, 'login')->with('portal_status', 'You have signed out.');
    }
}
