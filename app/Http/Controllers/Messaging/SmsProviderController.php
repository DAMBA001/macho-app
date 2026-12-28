<?php

namespace App\Http\Controllers\Messaging;

use App\Contracts\AuditLogger;
use App\Contracts\Messenger;
use App\Data\OutboundMessage;
use App\Enums\MessageChannel;
use App\Enums\MessageEvent;
use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Services\Messaging\AfricasTalkingGateway;
use App\Services\Messaging\MessageDelivery;
use App\Services\Messaging\SimulatorGateway;
use App\Services\Messaging\SmsProvider;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SmsProviderController extends Controller
{
    public function __construct(
        private readonly SmsProvider $provider,
        private readonly TenantContext $tenant,
    ) {}

    public function edit(): View
    {
        $account = $this->tenant->account();
        $settings = $this->provider->settings();

        if ($settings === null && $this->provider->status()['provider'] === AfricasTalkingGateway::KEY) {
            $settings = $this->provider->ensure(AfricasTalkingGateway::KEY);
        }
        $credentials = $settings?->credentials ?? [];

        return view('messaging.provider', [
            'status' => $this->provider->status(),
            'active' => $settings?->is_active ?? true,
            'username' => $credentials['username'] ?? 'sandbox',
            'hasKey' => filled($credentials['api_key'] ?? null),
            'senderId' => $settings?->settings['sender_id'] ?? '',
            'callbackUrl' => $settings !== null && AfricasTalkingGateway::credentials($settings) !== null
                ? route('api.messaging.callbacks', $settings->callback_key)
                : null,
            'verifiedAt' => $settings?->last_verified_at,
            'timezone' => $account->timezone ?: config('billing.defaults.timezone'),
            'testRecipient' => $account->support_phone ?? '',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'api_key' => ['nullable', 'string', 'min:8', 'max:255', 'regex:/^\S+$/'],
            'sender_id' => ['nullable', 'string', 'max:11', 'regex:/^[A-Za-z0-9 _.\-]+$/'],
            'is_active' => ['nullable', 'boolean'],
            'clear_credentials' => ['nullable', 'boolean'],
        ]);

        $this->provider->save([
            'username' => $data['username'] ?? null,
            'api_key' => $data['api_key'] ?? null,
            'sender_id' => $data['sender_id'] ?? null,
            'is_active' => $request->boolean('is_active'),
            'clear_credentials' => $request->boolean('clear_credentials'),
        ]);

        return redirect()->route('messages.provider.edit')->with('success', 'SMS provider settings saved.');
    }

    public function test(Request $request, Messenger $messenger, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'recipient' => ['required', 'string', 'max:32'],
        ]);

        $this->provider->requireAvailable();
        $account = $this->tenant->account();

        $message = $messenger->send(new OutboundMessage(
            channel: MessageChannel::Sms,
            recipient: $data['recipient'],
            body: $account->displayName().': This is a test message.',
            subject: 'Test message',
            event: MessageEvent::Manual,
            dedupeKey: MessageDelivery::TEST_PREFIX.Str::uuid(),
        ));

        $audit->record('messaging.test_sent', $message, [], ['recipient' => $message->recipient]);

        $message->load('integration');
        $redirect = redirect()->route('messages.provider.edit');

        if ($message->status === MessageStatus::Failed) {
            return $redirect->with('error', 'Test message failed: '.$message->error);
        }

        $simulated = $message->isSimulated() || $this->provider->status()['provider'] === SimulatorGateway::KEY;

        return $redirect->with('success', $simulated
            ? "Simulated test message to {$message->recipient} was recorded. No SMS was sent."
            : "Test message to {$message->recipient} was queued.");
    }
}
