<?php

namespace App\Http\Controllers\Portal;

use App\Services\Hotspot\PortalTheme;
use App\Services\Portal\PortalPayments;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class AccountController extends PortalController
{
    public function home(Request $request, PortalPayments $payments): View
    {
        $portal = $this->portal($request);

        return view('portal.home', [
            'package' => $portal->package(),
            'online' => $portal->sessions()->online()->orderBy('started_at')->first(),
            'payments' => $portal->payments()->with('package')->latest('id')->limit(5)->get(),
            'offer' => $payments->renewalOffer($portal),
            'openInvoices' => $portal->invoices()->open()->count(),
        ]);
    }

    public function usage(Request $request): View
    {
        $portal = $this->portal($request);

        return view('portal.usage', [
            'package' => $portal->package(),
            'sessions' => $portal->sessions()
                ->orderByDesc('started_at')
                ->orderByDesc('id')
                ->limit((int) config('portal.usage_sessions', 50))
                ->get(),
        ]);
    }

    public function logo(Request $request, PortalTheme $theme): Response
    {
        return $theme->logo($this->portal($request)->account);
    }
}
