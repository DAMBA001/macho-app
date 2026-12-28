<?php

namespace App\Services\Messaging;

use App\Contracts\AuditLogger;
use App\Contracts\MessageGateway;
use App\Enums\IntegrationKind;
use App\Models\Account;
use App\Models\Integration;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Chooses and configures the active account's SMS provider. */
class SmsProvider
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function settings(): ?Integration
    {
        return $this->find(AfricasTalkingGateway::KEY);
    }

    /**
     * Describe how the active account sends SMS, without creating records.
     *
     * @return array{provider: ?string, label: string, source: ?string, reason: ?string}
     */
    public function status(): array
    {
        $this->tenant->require();
        $settings = $this->settings();

        if ($settings !== null && ! $settings->is_active) {
            return ['provider' => null, 'label' => 'Off', 'source' => null, 'reason' => 'SMS sending is switched off.'];
        }

        $credentials = AfricasTalkingGateway::credentials($settings);

        if ($credentials !== null) {
            return [
                'provider' => AfricasTalkingGateway::KEY,
                'label' => 'Africa\'s Talking (sandbox)',
                'source' => $credentials['source'],
                'reason' => null,
            ];
        }

        if (SimulatorGateway::allowed()) {
            return ['provider' => SimulatorGateway::KEY, 'label' => 'Simulator', 'source' => null, 'reason' => null];
        }

        return ['provider' => null, 'label' => 'Not configured', 'source' => null, 'reason' => 'No SMS provider is configured.'];
    }

    public function available(): bool
    {
        return $this->status()['provider'] !== null;
    }

    /**
     * The integration and gateway to send with.
     *
     * @return array{0: Integration, 1: MessageGateway}
     */
    public function resolve(): array
    {
        $status = $this->status();

        if ($status['provider'] === null) {
            throw new RuntimeException((string) $status['reason']);
        }

        $class = config('billing.message_gateways.'.$status['provider']);

        if (! is_string($class) || ! is_a($class, MessageGateway::class, true)) {
            throw new RuntimeException('The SMS provider is not registered.');
        }

        return [$this->ensure($status['provider']), app($class)];
    }

    public function ensure(string $provider): Integration
    {
        $existing = $this->find($provider);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(fn () => Integration::query()->create([
                'account_id' => $this->tenant->require(),
                'kind' => IntegrationKind::Sms,
                'provider' => $provider,
                'environment' => 'sandbox',
                'is_active' => true,
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->find($provider) ?? throw new RuntimeException('The SMS provider could not be saved.');
        }
    }

    /**
     * @param  array{username?: ?string, api_key?: ?string, sender_id?: ?string, is_active: bool, clear_credentials?: bool}  $data
     */
    public function save(array $data): Integration
    {
        $accountId = $this->tenant->require();

        return DB::transaction(function () use ($accountId, $data): Integration {
            Account::query()->lockForUpdate()->findOrFail($accountId);

            $integration = $this->ensure(AfricasTalkingGateway::KEY);
            $stored = $integration->credentials ?? [];
            $before = $this->summary($integration);

            $apiKey = trim((string) ($data['api_key'] ?? ''));
            $username = trim((string) ($data['username'] ?? '')) ?: 'sandbox';

            if (! empty($data['clear_credentials'])) {
                $credentials = null;
            } elseif ($apiKey !== '') {
                $credentials = ['username' => $username, 'api_key' => $apiKey];
            } elseif (filled($stored['api_key'] ?? null)) {
                $credentials = ['username' => $username, 'api_key' => $stored['api_key']];
            } else {
                $credentials = null;
            }

            $credentialsChanged = ($credentials ?? []) != $stored;

            if ($credentialsChanged) {
                $integration->credentials = $credentials;
                $integration->last_verified_at = null;
            }

            $sender = trim((string) ($data['sender_id'] ?? ''));
            $integration->settings = array_merge($integration->settings ?? [], ['sender_id' => $sender === '' ? null : $sender]);
            $integration->is_active = (bool) $data['is_active'];
            $integration->environment = 'sandbox';
            $integration->save();

            $after = $this->summary($integration);

            if ($credentialsChanged || $before != $after) {
                $this->audit->record('messaging.provider.updated', $integration, $before, $after, [
                    'key_changed' => $credentialsChanged,
                ]);
            }

            return $integration;
        });
    }

    public function requireAvailable(): void
    {
        $status = $this->status();

        if ($status['provider'] === null) {
            throw ValidationException::withMessages(['recipient' => (string) $status['reason']]);
        }
    }

    private function find(string $provider): ?Integration
    {
        return Integration::query()
            ->where('account_id', $this->tenant->require())
            ->where('kind', IntegrationKind::Sms->value)
            ->where('provider', $provider)
            ->first();
    }

    /** @return array<string, mixed> */
    private function summary(Integration $integration): array
    {
        $credentials = $integration->credentials ?? [];

        return [
            'provider' => $integration->provider,
            'is_active' => (bool) $integration->is_active,
            'username' => $credentials['username'] ?? null,
            'has_account_key' => filled($credentials['api_key'] ?? null),
            'sender_id' => $integration->settings['sender_id'] ?? null,
        ];
    }
}
