<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Enums\IntegrationKind;
use App\Models\Integration;
use App\Models\Payment;
use App\Services\Payments\Gateways\IotecCredentials;
use App\Services\Payments\Gateways\IotecGateway;
use App\Services\Payments\Gateways\SimulatorGateway;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Chooses and builds the payment gateway for the active account. */
class GatewayRegistry
{
    public function __construct(
        private readonly Container $container,
        private readonly IotecCredentials $iotec,
        private readonly PaymentActor $actor,
    ) {}

    /** @return array<string, class-string<PaymentGateway>> */
    public function registered(): array
    {
        return (array) config('billing.payment_gateways', []);
    }

    public function gateway(string $provider): PaymentGateway
    {
        $class = $this->registered()[$provider] ?? null;

        if ($class === null) {
            throw new GatewayException('This payment gateway is not available.', definitive: true);
        }

        if ($provider === SimulatorGateway::PROVIDER && app()->isProduction()) {
            throw new GatewayException('The payment simulator cannot be used in production.', definitive: true);
        }

        return $this->container->make($class);
    }

    /**
     * The provider new payments would use, without creating anything.
     * Returns null when no gateway can be used.
     */
    public function activeProvider(): ?string
    {
        try {
            return $this->choose();
        } catch (PaymentException) {
            return null;
        }
    }

    /** The integration new payments go through, created on first use. */
    public function active(): Integration
    {
        $provider = $this->choose();

        return $this->find($provider) ?? $this->create($provider);
    }

    public function forPayment(Payment $payment): Integration
    {
        $integration = $payment->integration_id === null
            ? null
            : Integration::query()->where('account_id', $payment->account_id)->find($payment->integration_id);

        if ($integration === null || $integration->provider !== $payment->provider) {
            throw new GatewayException('The gateway for this payment is no longer configured.');
        }

        return $integration;
    }

    public function find(string $provider): ?Integration
    {
        return Integration::query()
            ->where('account_id', $this->actor->account()->id)
            ->where('kind', IntegrationKind::Payment->value)
            ->where('provider', $provider)
            ->first();
    }

    public function create(string $provider, array $attributes = []): Integration
    {
        $account = $this->actor->account();
        $simulator = $provider === SimulatorGateway::PROVIDER;

        try {
            return DB::transaction(fn () => Integration::query()->create($attributes + [
                'account_id' => $account->id,
                'kind' => IntegrationKind::Payment,
                'provider' => $provider,
                'environment' => $simulator ? 'simulator' : 'sandbox',
                'is_active' => true,
                'credentials' => $simulator ? ['signing_secret' => Str::random(48)] : null,
            ]));
        } catch (UniqueConstraintViolationException $e) {
            return $this->find($provider) ?? throw $e;
        }
    }

    private function choose(): string
    {
        $account = $this->actor->account();
        $integrations = Integration::query()
            ->where('account_id', $account->id)
            ->where('kind', IntegrationKind::Payment->value)
            ->get()
            ->keyBy('provider');

        $iotec = $integrations->get(IotecGateway::PROVIDER);

        if ($iotec !== null && ! $iotec->is_active) {
            throw new PaymentException('The payment gateway is switched off.');
        }

        if ($this->iotec->for($iotec) !== null) {
            return IotecGateway::PROVIDER;
        }

        foreach ($integrations as $provider => $integration) {
            if (! in_array($provider, [IotecGateway::PROVIDER, SimulatorGateway::PROVIDER], true)
                && $integration->is_active && isset($this->registered()[$provider])) {
                return $provider;
            }
        }

        if (app()->isProduction()) {
            throw new PaymentException('No payment gateway is configured for this workspace.');
        }

        return SimulatorGateway::PROVIDER;
    }
}
