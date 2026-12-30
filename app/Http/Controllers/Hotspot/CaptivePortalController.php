<?php

namespace App\Http\Controllers\Hotspot;

use App\Contracts\AccessAuthorizer;
use App\Contracts\AuditLogger;
use App\Contracts\VoucherService;
use App\Data\AccessRequest;
use App\Enums\AccessDenialReason;
use App\Enums\AuditSource;
use App\Enums\PaymentStatus;
use App\Enums\SubscriberType;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Hotspot\CaptivePortal;
use App\Services\Hotspot\HotspotCatalog;
use App\Services\Hotspot\HotspotPhone;
use App\Services\Hotspot\HotspotPurchases;
use App\Services\Hotspot\PortalSession;
use App\Services\Hotspot\PortalTheme;
use App\Services\Payments\GatewayException;
use App\Services\Payments\PaymentException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class CaptivePortalController extends Controller
{
    public function __construct(
        private readonly Container $container,
        private readonly HotspotCatalog $catalog,
        private readonly HotspotPurchases $purchases,
        private readonly HotspotPhone $phones,
        private readonly PortalSession $session,
        private readonly PortalTheme $theme,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Request $request): View
    {
        $portal = CaptivePortal::of($request);
        $vouchers = $this->vouchersAvailable();
        $tab = $request->session()->get('hotspot_tab', $request->query('tab'));
        $tabs = $vouchers ? ['buy', 'login', 'voucher'] : ['buy', 'login'];

        return view('hotspot.portal.show', $this->layout($portal) + [
            'packages' => $this->catalog->packages($portal->account, $portal->router)
                ->map(fn ($package) => $this->catalog->present($package))->all(),
            'terms' => $this->terms($portal),
            'vouchers' => $vouchers,
            'tab' => in_array($tab, $tabs, true) ? $tab : 'buy',
            'preview' => false,
            'urls' => [
                'show' => $portal->url('captive.show'),
                'purchase' => $portal->url('captive.purchase'),
                'login' => $portal->url('captive.login'),
                'voucher' => $portal->url('captive.voucher'),
            ],
            'routerError' => $request->query('router-error') === '1',
            'resumeUrl' => $this->resumeUrl($request, $portal),
        ]);
    }

    public function logo(Request $request): Response
    {
        return $this->theme->logo(CaptivePortal::of($request)->account);
    }

    public function purchase(Request $request): RedirectResponse
    {
        $portal = CaptivePortal::of($request);
        $terms = $this->terms($portal);

        $validator = Validator::make($request->all(), [
            'package_id' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            'phone' => ['required', 'string', 'max:40'],
            'terms' => $terms === null ? ['nullable'] : ['accepted'],
        ], [
            'package_id.required' => 'Choose a package.',
            'package_id.integer' => 'Choose a package.',
            'phone.required' => 'Enter your mobile money number.',
            'terms.accepted' => 'Accept the terms to continue.',
        ]);

        if ($validator->fails()) {
            return $this->back($request, $portal, 'buy', $validator->errors()->toArray());
        }

        $package = $this->catalog->find($portal->account, $portal->router, (int) $request->input('package_id'));

        if ($package === null) {
            return $this->back($request, $portal, 'buy', ['package_id' => 'This package is no longer available. Choose another one.']);
        }

        try {
            $phone = $this->phones->normalize((string) $request->input('phone'), $portal->account->country_code);
        } catch (InvalidArgumentException $e) {
            return $this->back($request, $portal, 'buy', ['phone' => $e->getMessage()]);
        }

        try {
            ['payment' => $payment, 'subscriber' => $subscriber] = $this->purchases->start(
                $portal, $package, $phone, $this->session->handoff($request, $portal), $terms !== null,
            );
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $field = match (true) {
                isset($errors['payer_phone']) || isset($errors['phone']) => 'phone',
                isset($errors['package_id']) => 'package_id',
                default => 'purchase',
            };

            return $this->back($request, $portal, 'buy', [$field => (string) collect($errors)->flatten()->first()]);
        } catch (PaymentException|GatewayException) {
            return $this->back($request, $portal, 'buy', ['purchase' => 'Mobile money payments are unavailable right now. Please try again later.']);
        }

        $id = $this->session->remember($request, $portal, 'purchases', [
            'payment_id' => (int) $payment->getKey(),
            'subscriber_id' => (int) $subscriber->getKey(),
        ]);

        return redirect()->to($portal->url('captive.purchase.show', ['purchase' => $id]));
    }

    public function showPurchase(Request $request, string $slug, string $router, string $purchase): View
    {
        $portal = CaptivePortal::of($request);
        $payment = $this->purchases->refresh($this->ownedPayment($request, $portal, $purchase));
        $subscriber = $this->purchases->confirmedSubscriber($payment);

        return view('hotspot.portal.purchase', $this->layout($portal) + [
            'status' => $payment->status,
            'amount' => $payment->amount()->format(),
            'packageName' => $payment->package?->name,
            'phone' => $payment->payer_phone,
            'failure' => $payment->failure_reason,
            'access' => $subscriber === null ? null : $this->access($request, $portal, $subscriber, true),
            'statusUrl' => $portal->url('captive.purchase.status', ['purchase' => $purchase]),
            'selfUrl' => $portal->url('captive.purchase.show', ['purchase' => $purchase]),
            'backUrl' => $portal->url('captive.show'),
            'pollSeconds' => (int) config('hotspot.polling.seconds', 3),
            'pollTimeout' => (int) config('hotspot.polling.timeout_minutes', 10) * 60,
        ]);
    }

    public function purchaseStatus(Request $request, string $slug, string $router, string $purchase): JsonResponse
    {
        $portal = CaptivePortal::of($request);
        $payment = $this->purchases->refresh($this->ownedPayment($request, $portal, $purchase));

        return response()->json([
            'status' => $payment->status->value,
            'settled' => ! $payment->isPending(),
        ]);
    }

    public function login(Request $request, AccessAuthorizer $authorizer): RedirectResponse
    {
        $portal = CaptivePortal::of($request);

        $validator = Validator::make($request->all(), [
            'username' => ['required', 'string', 'max:128', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
            'password' => ['required', 'string', 'max:128'],
        ], [
            'username.required' => 'Enter your username.',
            'username.regex' => 'Enter a valid username.',
            'password.required' => 'Enter your password.',
        ]);

        if ($validator->fails()) {
            return $this->back($request, $portal, 'login', $validator->errors()->toArray());
        }

        $decision = $authorizer->authorize(new AccessRequest(
            router: $portal->router,
            username: trim((string) $request->input('username')),
            password: (string) $request->input('password'),
            macAddress: $this->session->handoff($request, $portal)['mac'],
            serviceType: 'hotspot',
        ));

        if (! $decision->accepted || $decision->subscriber === null) {
            return $this->back($request, $portal, 'login', ['login' => $this->denial($decision->reason)]);
        }

        $this->audit->record('hotspot.login', $decision->subscriber, [], [], [
            'mikrotik_device_id' => $portal->router->getKey(),
        ], AuditSource::Portal);

        return $this->openAccess($request, $portal, $decision->subscriber, 'login');
    }

    public function voucher(Request $request): RedirectResponse
    {
        abort_unless($this->vouchersAvailable(), 404);
        $portal = CaptivePortal::of($request);

        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:64', 'regex:/^[^\x00-\x1F\x7F]+$/u'],
        ], [
            'code.required' => 'Enter your voucher code.',
            'code.regex' => 'Enter a valid voucher code.',
        ]);

        if ($validator->fails()) {
            return $this->back($request, $portal, 'voucher', $validator->errors()->toArray());
        }

        try {
            $subscriber = $this->container->make(VoucherService::class)->redeem(
                trim((string) $request->input('code')),
                null,
                $portal->router,
                $this->session->handoff($request, $portal)['mac'],
            );
        } catch (ValidationException $e) {
            $message = $e->errors()['code'][0] ?? (string) collect($e->errors())->flatten()->first();

            return $this->back($request, $portal, 'voucher', ['code' => $message ?: 'This voucher could not be used.']);
        }

        $subscriber = Subscriber::query()
            ->where('account_id', $portal->account->getKey())
            ->find($subscriber->getKey());

        if ($subscriber === null || $subscriber->type === SubscriberType::Binding || blank($subscriber->access_password)) {
            return $this->back($request, $portal, 'voucher', ['code' => 'This voucher could not be used here. Please contact support.']);
        }

        $this->audit->record('hotspot.voucher_login', $subscriber, [], [], [
            'mikrotik_device_id' => $portal->router->getKey(),
        ], AuditSource::Portal);

        return $this->openAccess($request, $portal, $subscriber, 'voucher');
    }

    public function showAccess(Request $request, string $slug, string $router, string $access): View
    {
        $portal = CaptivePortal::of($request);
        $entry = $this->session->recall($request, $portal, 'access', $access);
        abort_if($entry === null, 404);

        $subscriber = Subscriber::query()
            ->where('account_id', $portal->account->getKey())
            ->find((int) ($entry['subscriber_id'] ?? 0));
        abort_if($subscriber === null, 404);

        $voucher = ($entry['via'] ?? null) === 'voucher';

        return view('hotspot.portal.access', $this->layout($portal) + [
            'voucher' => $voucher,
            'access' => $this->access($request, $portal, $subscriber, $voucher),
            'backUrl' => $portal->url('captive.show'),
        ]);
    }

    private function openAccess(Request $request, CaptivePortal $portal, Subscriber $subscriber, string $via): RedirectResponse
    {
        $id = $this->session->remember($request, $portal, 'access', [
            'subscriber_id' => (int) $subscriber->getKey(),
            'via' => $via,
        ]);

        return redirect()->to($portal->url('captive.access', ['access' => $id]));
    }

    /** @return array<string, mixed> */
    private function access(Request $request, CaptivePortal $portal, Subscriber $subscriber, bool $reveal): array
    {
        $active = $subscriber->hasAccess() && filled($subscriber->access_password);
        $timezone = $portal->account->timezone ?: (string) config('billing.defaults.timezone', 'UTC');

        return [
            'active' => $active,
            'reveal' => $reveal,
            'username' => (string) $subscriber->username,
            'password' => $active ? (string) $subscriber->access_password : null,
            'loginUrl' => $active ? $this->session->handoff($request, $portal)['login'] : null,
            'expires' => $subscriber->expires_at?->setTimezone($timezone)->format('j M Y, H:i'),
            'timezone' => $timezone,
            'delay' => (int) config('hotspot.auto_login_seconds', 6),
        ];
    }

    private function ownedPayment(Request $request, CaptivePortal $portal, string $id): Payment
    {
        $entry = $this->session->recall($request, $portal, 'purchases', $id);
        $payment = $entry === null ? null : $this->purchases->payment($portal, $entry);
        abort_if($payment === null, 404);

        return $payment;
    }

    private function resumeUrl(Request $request, CaptivePortal $portal): ?string
    {
        $latest = $this->session->latest($request, $portal, 'purchases');

        if ($latest === null) {
            return null;
        }

        [$id, $entry] = $latest;
        $payment = $this->purchases->payment($portal, $entry);

        if ($payment === null) {
            return null;
        }

        $open = $payment->isPending()
            || ($payment->status === PaymentStatus::Confirmed && ($this->purchases->confirmedSubscriber($payment)?->hasAccess() ?? false));

        return $open ? $portal->url('captive.purchase.show', ['purchase' => $id]) : null;
    }

    /** @return array{theme: array<string, mixed>, logoUrl: string} */
    private function layout(CaptivePortal $portal): array
    {
        return [
            'theme' => $this->theme->for($portal->account),
            'logoUrl' => $portal->url('captive.logo'),
        ];
    }

    private function terms(CaptivePortal $portal): ?string
    {
        $terms = $portal->account->terms;

        return is_string($terms) && trim($terms) !== '' ? $terms : null;
    }

    private function vouchersAvailable(): bool
    {
        return $this->container->bound(VoucherService::class);
    }

    /** @param  array<string, string|list<string>>  $errors */
    private function back(Request $request, CaptivePortal $portal, string $tab, array $errors): RedirectResponse
    {
        $input = array_filter(
            $request->only(['package_id', 'phone', 'terms', 'username']),
            fn ($value) => is_string($value) || is_int($value),
        );

        return redirect()->to($portal->url('captive.show'))
            ->withErrors($errors)
            ->withInput($input)
            ->with('hotspot_tab', $tab);
    }

    private function denial(?AccessDenialReason $reason): string
    {
        return match ($reason) {
            AccessDenialReason::Expired => 'Your package has expired. Buy a new one to get online.',
            AccessDenialReason::Paused, AccessDenialReason::Blocked => 'This account cannot connect right now. Please contact support.',
            AccessDenialReason::NoPackage, AccessDenialReason::WrongRouter => 'This account cannot be used on this Wi-Fi network.',
            AccessDenialReason::DeviceLimit => 'This account is already in use on the maximum number of devices.',
            AccessDenialReason::DataExhausted => 'Your data bundle is used up. Buy a new package to get online.',
            AccessDenialReason::MacMismatch => 'This account is linked to another device.',
            AccessDenialReason::WorkspaceSuspended => 'This network is temporarily unavailable. Please contact support.',
            default => 'The username or password is incorrect.',
        };
    }
}
