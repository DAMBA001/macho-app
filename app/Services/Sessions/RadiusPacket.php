<?php

namespace App\Services\Sessions;

/**
 * Encodes RFC 5176 Disconnect-Requests and verifies their answers.
 */
final class RadiusPacket
{
    public const DISCONNECT_REQUEST = 40;

    public const DISCONNECT_ACK = 41;

    public const DISCONNECT_NAK = 42;

    public const USER_NAME = 1;

    public const FRAMED_IP_ADDRESS = 8;

    public const ACCT_SESSION_ID = 44;

    public const MESSAGE_AUTHENTICATOR = 80;

    public const ERROR_CAUSE = 101;

    /** @param  array<int, string>  $attributes */
    public static function disconnectRequest(int $identifier, array $attributes, #[\SensitiveParameter] string $secret, bool $messageAuthenticator = false): string
    {
        $body = '';

        foreach ($attributes as $type => $value) {
            $length = strlen($value);

            if ($length < 1 || $length > 253) {
                throw new SessionDisconnectException('This session cannot be identified in a disconnect request.');
            }

            $body .= chr($type).chr($length + 2).$value;
        }

        $zero = str_repeat("\0", 16);
        $length = 20 + strlen($body) + ($messageAuthenticator ? 18 : 0);
        $header = chr(self::DISCONNECT_REQUEST).chr($identifier & 0xFF).pack('n', $length);

        if ($messageAuthenticator) {
            $unsigned = $header.$zero.$body.chr(self::MESSAGE_AUTHENTICATOR).chr(18).$zero;
            $body .= chr(self::MESSAGE_AUTHENTICATOR).chr(18).hash_hmac('md5', $unsigned, $secret, true);
        }

        return $header.md5($header.$zero.$body.$secret, true).$body;
    }

    /**
     * Returns null when the packet is not a valid answer to $request.
     */
    public static function disconnectReply(string $packet, string $request, #[\SensitiveParameter] string $secret): ?DisconnectReply
    {
        if (strlen($packet) < 20) {
            return null;
        }

        $code = ord($packet[0]);
        $length = unpack('n', substr($packet, 2, 2))[1];

        if (! in_array($code, [self::DISCONNECT_ACK, self::DISCONNECT_NAK], true)
            || $packet[1] !== $request[1]
            || $length < 20 || $length > strlen($packet)) {
            return null;
        }

        $header = substr($packet, 0, 4);
        $authenticator = substr($packet, 4, 16);
        $body = substr($packet, 20, $length - 20);
        $requestAuthenticator = substr($request, 4, 16);

        if (! hash_equals(md5($header.$requestAuthenticator.$body.$secret, true), $authenticator)) {
            return null;
        }

        $errorCause = null;
        $offset = 0;
        $size = strlen($body);

        while ($offset < $size) {
            if ($offset + 2 > $size) {
                return null;
            }

            $type = ord($body[$offset]);
            $attributeLength = ord($body[$offset + 1]);

            if ($attributeLength < 2 || $offset + $attributeLength > $size) {
                return null;
            }

            $value = substr($body, $offset + 2, $attributeLength - 2);

            if ($type === self::MESSAGE_AUTHENTICATOR) {
                if ($attributeLength !== 18) {
                    return null;
                }

                $unsigned = $header.$requestAuthenticator.substr_replace($body, str_repeat("\0", 16), $offset + 2, 16);

                if (! hash_equals(hash_hmac('md5', $unsigned, $secret, true), $value)) {
                    return null;
                }
            }

            if ($type === self::ERROR_CAUSE && $attributeLength === 6) {
                $errorCause = unpack('N', $value)[1];
            }

            $offset += $attributeLength;
        }

        return new DisconnectReply($code === self::DISCONNECT_ACK, $errorCause);
    }
}
