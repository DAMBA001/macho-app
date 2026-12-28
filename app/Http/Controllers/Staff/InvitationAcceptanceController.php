<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Services\Staff\StaffInvitationService;
use App\Services\Staff\StaffPhone;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

class InvitationAcceptanceController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly StaffInvitationService $invitations,
    ) {}

    public function show(Request $request, string $token): Response
    {
        return $this->withinAccount($request, $token, function () use ($token): Response {
            $invitation = $this->invitations->find($token);

            if (! $invitation) {
                return $this->unavailable();
            }

            $account = $this->tenant->account();

            return response()->view('staff.accept-invitation', [
                'invitation' => $invitation,
                'token' => $token,
                'workspace' => $account->brand_name ?: $account->company_name,
                'timezone' => $account->timezone ?: 'UTC',
            ]);
        });
    }

    public function store(Request $request, string $token, StaffPhone $phones): Response
    {
        return $this->withinAccount($request, $token, function () use ($request, $token, $phones): Response {
            if (! $this->invitations->find($token)) {
                return $this->unavailable();
            }

            $country = $this->tenant->account()->country_code;

            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'phone' => $phones->rules($country),
                'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
            ]);

            $user = $this->invitations->accept($token, [
                'name' => $validated['name'],
                'password' => $validated['password'],
                'phone' => $phones->normalize($validated['phone'] ?? null, $country),
            ]);

            if (! $user) {
                return $this->unavailable();
            }

            return redirect()->route('login')->with('status', 'Your account is ready. Sign in to continue.');
        });
    }

    private function withinAccount(Request $request, string $token, Closure $handle): Response
    {
        if ($request->user()) {
            $response = response()->view('staff.invitation-unavailable', ['signedIn' => true], 409);
        } else {
            $accountId = $this->invitations->accountIdFor($token);
            $response = $accountId === null ? $this->unavailable() : $this->tenant->runAs($accountId, $handle);
        }

        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function unavailable(): Response
    {
        return response()->view('staff.invitation-unavailable', ['signedIn' => false], 410);
    }
}
