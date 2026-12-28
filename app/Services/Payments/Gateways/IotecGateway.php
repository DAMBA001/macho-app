<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\PaymentGateway;
use App\Data\GatewayResult;
use App\Enums\PaymentStatus;
use App\Models\Integration;
use App\Models\Payment;
use App\Services\Payments\GatewayException;
use App\Services\Payments\UntrustedCallback;
use App\Support\Money;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * iOtec Pay collections in sandbox mode. Every collection is sent in iOtec's
 * test currency, which is mapped back to the payment's currency.
 */
class IotecGateway implements PaymentGateway
{
    public const PROVIDER = 'iotec';

    public function __construct(private readonly IotecCredentials $credentials) {}

    public function initiate(Integration $integration, Payment $payment): GatewayResult
    {
        $credentials = $this->require($integration);
        $this->assertSupported($payment);

        $body = [
            'category' => 'MobileMoney',
            'currency' => $this->sandboxCurrency(),
            'walletId' => $credentials['wallet_id'],
            'externalId' => $payment->reference,
            'payer' => ltrim((string) $payment->payer_phone, '+'),
            'amount' => $payment->amount_minor,
            'payerNote' => 'Internet payment',
            'transactionChargesCategory' => 'ChargeWallet',
        ];

        if ($payment->payer_reference) {
            $body['payeeNote'] = Str::limit($payment->payer_reference, 100, '');
        }

        $response = $this->call($credentials, 'post', '/collections/collect', $body);

        if (in_array($response->status(), [400, 401, 403, 404, 422], true)) {
            throw new GatewayException($this->errorMessage($response), definitive: true);
        }

        $data = $this->collection($response, $credentials);

        if (isset($data['externalId']) && $data['externalId'] !== $payment->reference) {
            throw new GatewayException('iOtec returned a different collection.');
        }

        $result = $this->result($data, $payment->currency);

        // The create response may omit the amount, so confirmations are read back.
        if ($result->status === PaymentStatus::Confirmed && $result->amount === null) {
            return new GatewayResult(PaymentStatus::Pending, $result->providerReference, raw: $result->raw);
        }

        return $result;
    }

    public function status(Integration $integration, Payment $payment): GatewayResult
    {
        $credentials = $this->require($integration);

        $path = $payment->provider_reference !== null && Str::isUuid($payment->provider_reference)
            ? '/collections/status/'.$payment->provider_reference
            : '/collections/external-id/'.rawurlencode($payment->reference);

        $response = $this->call($credentials, 'get', $path);

        if ($response->status() === 404) {
            throw new GatewayException('iOtec has no record of this collection.');
        }

        $data = $this->collection($response, $credentials);

        if ($payment->provider_reference === null && ($data['externalId'] ?? null) !== $payment->reference) {
            throw new GatewayException('iOtec returned a different collection.');
        }

        if ($payment->provider_reference !== null && strcasecmp((string) $data['id'], $payment->provider_reference) !== 0) {
            throw new GatewayException('iOtec returned a different collection.');
        }

        return $this->result($data, $payment->currency);
    }

    public function parseCallback(Integration $integration, Request $request): array
    {
        $credentials = $this->credentials->for($integration);

        if ($credentials === null) {
            throw new UntrustedCallback('iOtec credentials are not configured.');
        }

        $secret = $credentials['callback_secret'];
        $given = (string) $request->header((string) config('payments.iotec.callback_header'), '');

        if ($secret === '' || $given === '' || ! hash_equals($secret, $given)) {
            throw new UntrustedCallback('The callback secret is missing or wrong.');
        }

        $id = $request->input('id');

        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new UntrustedCallback('The callback has no collection ID.');
        }

        // The callback body is only a hint. The state comes from iOtec itself.
        $response = $this->call($credentials, 'get', '/collections/status/'.$id);

        if ($response->status() === 404) {
            throw new UntrustedCallback('iOtec has no such collection.');
        }

        try {
            $data = $this->collection($response, $credentials);
        } catch (GatewayException $e) {
            throw $e->definitive ? new UntrustedCallback($e->getMessage()) : $e;
        }

        if (strcasecmp((string) $data['id'], $id) !== 0) {
            throw new UntrustedCallback('iOtec returned a different collection.');
        }

        $reference = trim((string) ($data['externalId'] ?? ''));
        $currency = (string) ($integration->account?->currency ?? config('billing.defaults.currency'));

        return [$reference !== '' ? $reference : (string) $data['id'], $this->result($data, $currency)];
    }

    private function require(Integration $integration): array
    {
        return $this->credentials->for($integration)
            ?? throw new GatewayException('iOtec credentials are not configured.', definitive: true);
    }

    private function assertSupported(Payment $payment): void
    {
        if (! in_array($payment->currency, config('payments.iotec.currencies'), true)) {
            throw new GatewayException("iOtec does not collect {$payment->currency}.", definitive: true);
        }

        $min = (int) config('payments.iotec.min_amount');
        $max = (int) config('payments.iotec.max_amount');

        if ($payment->amount_minor < $min || $payment->amount_minor > $max) {
            throw new GatewayException('iOtec collects between '.number_format($min).' and '.number_format($max).'.', definitive: true);
        }
    }

    private function call(array $credentials, string $method, string $path, array $body = []): Response
    {
        $send = function (bool $fresh) use ($credentials, $method, $path, $body) {
            $client = Http::withToken($this->token($credentials, $fresh))
                ->acceptJson()
                ->timeout((int) config('payments.iotec.timeout'))
                ->withoutRedirecting();
            $url = rtrim((string) config('payments.iotec.base_url'), '/').$path;

            try {
                return $method === 'post' ? $client->asJson()->post($url, $body) : $client->get($url);
            } catch (ConnectionException) {
                throw new GatewayException('iOtec could not be reached.');
            }
        };

        $response = $send(false);

        return $response->status() === 401 ? $send(true) : $response;
    }

    private function token(array $credentials, bool $fresh): string
    {
        $key = 'payments:iotec:token:'.hash_hmac('sha256', $credentials['client_id']."\0".$credentials['client_secret'], (string) config('app.key'));

        if (! $fresh && is_string($cached = Cache::get($key))) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                Cache::forget($key);
            }
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout((int) config('payments.iotec.timeout'))
                ->withoutRedirecting()
                ->post((string) config('payments.iotec.auth_url'), [
                    'client_id' => $credentials['client_id'],
                    'client_secret' => $credentials['client_secret'],
                    'grant_type' => 'client_credentials',
                ]);
        } catch (ConnectionException) {
            throw new GatewayException('iOtec could not be reached.', definitive: true);
        }

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new GatewayException('iOtec rejected the API credentials.', definitive: true);
        }

        $token = $response->successful() ? $response->json('access_token') : null;

        if (! is_string($token) || $token === '') {
            throw new GatewayException('iOtec did not issue an access token.', definitive: true);
        }

        $ttl = min(280, (int) $response->json('expires_in', 300) - 20);

        if ($ttl > 0) {
            Cache::put($key, Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    private function collection(Response $response, array $credentials): array
    {
        $data = $response->successful() ? $response->json() : null;

        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! Str::isUuid($data['id'])) {
            throw new GatewayException('iOtec returned an unexpected response.');
        }

        $wallet = $data['walletId'] ?? ($data['wallet']['id'] ?? null);

        if (is_string($wallet) && $wallet !== '' && strcasecmp($wallet, $credentials['wallet_id']) !== 0) {
            throw new GatewayException('The collection belongs to another iOtec wallet.', definitive: true);
        }

        return $data;
    }

    private function result(array $data, string $currency): GatewayResult
    {
        $providerStatus = (string) ($data['status'] ?? '');

        $status = match ($providerStatus) {
            'Success' => PaymentStatus::Confirmed,
            'Failed', 'Rejected', 'RolledBack' => PaymentStatus::Failed,
            'Cancelled' => PaymentStatus::Cancelled,
            default => PaymentStatus::Pending,
        };

        $message = is_string($data['statusMessage'] ?? null) ? trim($data['statusMessage']) : '';
        $receipt = $data['vendorTransactionId'] ?? null;
        $checkout = $data['cardRedirectUrl'] ?? null;

        return new GatewayResult(
            status: $status,
            providerReference: strtolower($data['id']),
            receiptNumber: is_string($receipt) && trim($receipt) !== '' ? Str::limit(trim($receipt), 64, '') : null,
            amount: $this->amount($data, $currency),
            checkoutUrl: is_string($checkout) && $checkout !== '' ? $checkout : null,
            failureReason: in_array($status, [PaymentStatus::Failed, PaymentStatus::Cancelled], true)
                ? ($message !== '' ? $message : 'iOtec reported '.$providerStatus.'.')
                : null,
            raw: array_filter([
                'status' => $providerStatus,
                'statusCode' => $data['statusCode'] ?? null,
                'vendor' => $data['vendor'] ?? null,
                'payer' => $data['payer'] ?? null,
                'currency' => $data['currency'] ?? null,
            ], 'is_scalar'),
        );
    }

    private function amount(array $data, string $currency): ?Money
    {
        $amount = $data['amount'] ?? null;
        $reported = $data['currency'] ?? null;

        if ((! is_int($amount) && ! is_float($amount) && ! is_numeric($amount)) || ! is_string($reported)) {
            return null;
        }

        $reported = strtoupper($reported);
        $mapped = $reported === $this->sandboxCurrency() ? $currency : $reported;

        try {
            $value = is_float($amount) ? rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.') : (string) $amount;

            return Money::fromDecimal($value, $mapped);
        } catch (InvalidArgumentException) {
            throw new GatewayException('iOtec returned an unreadable amount.');
        }
    }

    private function errorMessage(Response $response): string
    {
        $message = $response->json('message');

        return is_string($message) && trim($message) !== ''
            ? 'iOtec refused the payment: '.Str::limit(trim($message), 200)
            : 'iOtec refused the payment.';
    }

    private function sandboxCurrency(): string
    {
        return (string) config('payments.iotec.sandbox_currency');
    }
}
