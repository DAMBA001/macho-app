<?php

namespace App\Services\Messaging;

use App\Contracts\MessageGateway;
use App\Data\DeliveryResult;
use App\Data\OutboundMessage;
use App\Enums\MessageStatus;
use App\Models\Integration;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Africa's Talking SMS, sandbox only. */
class AfricasTalkingGateway implements MessageGateway
{
    public const KEY = 'africastalking';

    private const ACCEPTED = [100, 101, 102];

    /**
     * Credentials saved on the integration, or else the environment's.
     *
     * @return array{username: string, api_key: string, sender_id: ?string, source: string}|null
     */
    public static function credentials(?Integration $integration): ?array
    {
        $stored = $integration?->credentials ?? [];
        $sender = $integration?->settings['sender_id'] ?? null;

        if (filled($stored['api_key'] ?? null)) {
            return [
                'username' => (string) ($stored['username'] ?? 'sandbox'),
                'api_key' => (string) $stored['api_key'],
                'sender_id' => filled($sender) ? (string) $sender : null,
                'source' => 'account',
            ];
        }

        $key = config('messaging.africastalking.api_key');

        if (filled($key)) {
            $sender = filled($sender) ? $sender : config('messaging.africastalking.sender_id');

            return [
                'username' => (string) (config('messaging.africastalking.username') ?: 'sandbox'),
                'api_key' => (string) $key,
                'sender_id' => filled($sender) ? (string) $sender : null,
                'source' => 'environment',
            ];
        }

        return null;
    }

    public function send(Integration $integration, OutboundMessage $message): DeliveryResult
    {
        $credentials = self::credentials($integration);

        if ($credentials === null) {
            return $this->failed('Africa\'s Talking credentials are not set.');
        }

        if ($integration->environment !== 'sandbox') {
            return $this->failed('Only the Africa\'s Talking sandbox is supported.');
        }

        $payload = [
            'username' => $credentials['username'],
            'to' => $message->recipient,
            'message' => $message->body,
        ];

        if ($credentials['sender_id'] !== null) {
            $payload['from'] = $credentials['sender_id'];
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->withHeaders(['apiKey' => $credentials['api_key']])
                ->withoutRedirecting()
                ->timeout(max(1, (int) config('messaging.africastalking.timeout', 15)))
                ->post((string) config('messaging.africastalking.endpoint'), $payload);
        } catch (ConnectionException) {
            return $this->failed('Could not reach Africa\'s Talking.');
        }

        if ($response->status() === 401 || $response->status() === 403) {
            return $this->failed('Africa\'s Talking rejected the credentials.');
        }

        if (! $response->successful()) {
            return $this->failed('Africa\'s Talking returned HTTP '.$response->status().'.');
        }

        $recipient = $response->json('SMSMessageData.Recipients.0');

        if (! is_array($recipient)) {
            $reason = $response->json('SMSMessageData.Message');

            return $this->failed(is_string($reason) && $reason !== '' ? $reason : 'Africa\'s Talking did not accept the message.');
        }

        $code = (int) ($recipient['statusCode'] ?? 0);
        $reference = $recipient['messageId'] ?? null;

        if (! in_array($code, self::ACCEPTED, true) || ! is_string($reference) || $reference === '' || $reference === 'None') {
            $status = is_string($recipient['status'] ?? null) ? $recipient['status'] : 'Unknown error';

            return $this->failed("Africa's Talking: {$status} ({$code}).");
        }

        return new DeliveryResult(
            status: MessageStatus::Sent,
            providerReference: Str::limit($reference, 128, ''),
            costMinor: $this->cost($recipient['cost'] ?? null, $integration),
        );
    }

    /** Map a delivery report status to a message status. */
    public static function reportStatus(string $status): ?MessageStatus
    {
        return match (strtolower(trim($status))) {
            'success' => MessageStatus::Delivered,
            'failed', 'rejected' => MessageStatus::Failed,
            'sent', 'submitted', 'buffered', 'queued' => MessageStatus::Sent,
            default => null,
        };
    }

    private function failed(string $error): DeliveryResult
    {
        return new DeliveryResult(MessageStatus::Failed, error: Str::limit($error, 250));
    }

    /** Costs are kept only in the account's currency, because messages store no currency. */
    private function cost(mixed $cost, Integration $integration): ?int
    {
        if (! is_string($cost) || ! preg_match('/^([A-Z]{3})\s+(\d+(?:\.\d+)?)$/', trim($cost), $parts)) {
            return null;
        }

        $currency = (string) $integration->account?->currency;

        if ($parts[1] !== $currency) {
            return null;
        }

        $exponent = Money::exponentFor($currency);

        return (int) round(((float) $parts[2]) * (10 ** $exponent));
    }
}
