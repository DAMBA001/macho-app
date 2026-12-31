<?php

namespace App\Services\Developer;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class WebhookSender
{
    public function __construct(private readonly WebhookUrls $urls) {}

    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /** @param  array<string, mixed>  $payload */
    public static function body(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{status: ?int, error: ?string, retryable: bool}
     */
    public function send(Webhook $webhook, WebhookDelivery $delivery): array
    {
        try {
            $target = $this->urls->check($webhook->url);
        } catch (WebhookUrlException $exception) {
            return ['status' => null, 'error' => $exception->getMessage(), 'retryable' => $exception->retryable];
        }

        $body = self::body((array) $delivery->payload);
        $timestamp = (string) now()->getTimestamp();

        $curl = [
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
        ];

        if (! $target['literal']) {
            $address = str_contains($target['address'], ':') ? '['.$target['address'].']' : $target['address'];
            $curl[CURLOPT_RESOLVE] = ["{$target['host']}:{$target['port']}:{$address}"];
        }

        $status = null;

        try {
            $response = Http::withoutRedirecting()
                ->connectTimeout(max(1, (int) config('developer.webhooks.connect_timeout')))
                ->timeout(max(1, min(30, (int) config('developer.webhooks.timeout'))))
                ->withOptions([
                    'proxy' => '',
                    'protocols' => ['https'],
                    'verify' => true,
                    'curl' => $curl,
                    // Only the status matters, so stop before reading the body.
                    'on_headers' => function (ResponseInterface $response) use (&$status): void {
                        $status = $response->getStatusCode();

                        throw new RuntimeException('Webhook response received.');
                    },
                ])
                ->withHeaders([
                    'User-Agent' => 'MACHO-Webhooks/1.0',
                    'X-Macho-Event' => $delivery->event,
                    'X-Macho-Event-Id' => $delivery->event_id,
                    'X-Macho-Delivery' => (string) $delivery->id,
                    'X-Macho-Timestamp' => $timestamp,
                    'X-Macho-Signature' => self::sign((string) $webhook->secret, $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($target['url']);

            $status ??= $response->status();
        } catch (Throwable) {
            if ($status === null) {
                return ['status' => null, 'error' => 'The webhook endpoint could not be reached.', 'retryable' => true];
            }
        }

        return match (true) {
            $status >= 200 && $status < 300 => ['status' => $status, 'error' => null, 'retryable' => false],
            $status >= 300 && $status < 400 => ['status' => $status, 'error' => 'Redirects are not followed.', 'retryable' => false],
            default => ['status' => $status, 'error' => "The endpoint responded with HTTP {$status}.", 'retryable' => true],
        };
    }
}
