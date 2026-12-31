<?php

namespace App\Services\Payments;

use App\Contracts\AuditLogger;
use App\Models\Integration;
use App\Services\Payments\Gateways\IotecCredentials;
use App\Services\Payments\Gateways\IotecGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Stores the account's iOtec sandbox settings. */
class GatewaySettings
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly IotecCredentials $credentials,
        private readonly AuditLogger $audit,
    ) {}

    /** A summary that is safe to show. It never contains credential values. */
    public function summary(): array
    {
        $integration = $this->gateways->find(IotecGateway::PROVIDER);
        $stored = $integration?->credentials ?? [];
        $effective = $this->credentials->for($integration);

        return [
            'enabled' => $integration?->is_active ?? true,
            'source' => $this->credentials->source($integration),
            'stored' => collect(IotecCredentials::FIELDS)->mapWithKeys(fn ($field) => [$field => filled($stored[$field] ?? null)])->all(),
            'callbacks_enabled' => filled($effective['callback_secret'] ?? null),
            'callback_url' => $integration === null ? null : route('api.callbacks.payments', $integration->callback_key),
            'active_provider' => $this->gateways->activeProvider(),
        ];
    }

    public function save(bool $enabled, array $input, bool $clear = false): Integration
    {
        return DB::transaction(function () use ($enabled, $input, $clear) {
            $integration = $this->gateways->find(IotecGateway::PROVIDER)
                ?? $this->gateways->create(IotecGateway::PROVIDER);

            $integration = Integration::query()->whereKey($integration->id)->lockForUpdate()->firstOrFail();

            $before = $this->state($integration);
            $credentials = $clear ? [] : ($integration->credentials ?? []);
            $changed = [];

            if (! $clear) {
                foreach (IotecCredentials::FIELDS as $field) {
                    $value = trim((string) ($input[$field] ?? ''));

                    if ($value !== '') {
                        $credentials[$field] = $value;
                        $changed[] = $field;
                    }
                }

                if ($credentials !== []) {
                    $missing = array_filter(IotecCredentials::REQUIRED, fn ($field) => blank($credentials[$field] ?? null));

                    if ($missing !== []) {
                        throw ValidationException::withMessages(array_fill_keys($missing, 'Enter this value to use your own iOtec credentials.'));
                    }
                }
            }

            $integration->forceFill([
                'is_active' => $enabled,
                'environment' => 'sandbox',
                'credentials' => $credentials === [] ? null : $credentials,
            ])->save();

            $this->audit->record('payment_gateway.updated', $integration, $before, $this->state($integration), [
                'updated_fields' => $changed,
                'cleared' => $clear,
            ]);

            return $integration;
        });
    }

    private function state(Integration $integration): array
    {
        return [
            'provider' => $integration->provider,
            'environment' => $integration->environment,
            'is_active' => (bool) $integration->is_active,
            'source' => $this->credentials->source($integration),
        ];
    }
}
