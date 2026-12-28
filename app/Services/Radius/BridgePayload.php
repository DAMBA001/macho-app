<?php

namespace App\Services\Radius;

use Illuminate\Http\Request;

/**
 * Reads the JSON that FreeRADIUS rlm_rest sends, or a flat JSON object
 * keyed by RADIUS attribute names.
 */
final class BridgePayload
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, true>  $binary
     */
    private function __construct(private readonly array $values, private readonly array $binary = []) {}

    public static function from(Request $request): ?self
    {
        // Read the raw body so trimming middleware cannot alter passwords.
        $body = $request->getContent();

        if ($body === '') {
            return new self([]);
        }

        $data = json_decode($body, true, 8);

        if (! is_array($data)) {
            return null;
        }

        $values = [];
        $binary = [];

        foreach ($data as $name => $value) {
            $key = strtolower((string) $name);

            if (is_array($value)) {
                if (($value['type'] ?? null) === 'octets') {
                    $binary[$key] = true;
                }

                $value = $value['value'] ?? $value;
                $value = is_array($value) ? ($value[0] ?? null) : $value;
            }

            if (is_string($value) || is_int($value) || is_float($value)) {
                $values[$key] = $value;
            }
        }

        return new self($values, $binary);
    }

    public function has(string $name): bool
    {
        return isset($this->values[strtolower($name)]);
    }

    public function string(string ...$names): ?string
    {
        foreach ($names as $name) {
            $value = $this->values[strtolower($name)] ?? null;

            if ($value !== null) {
                return (string) $value;
            }
        }

        return null;
    }

    public function int(string ...$names): int
    {
        $value = $this->string(...$names);

        if ($value === null || preg_match('/^\d{1,18}$/', $value) !== 1) {
            return 0;
        }

        return (int) $value;
    }

    public function octets(string $name): ?string
    {
        $value = $this->string($name);

        if ($value !== null && isset($this->binary[strtolower($name)])) {
            // rlm_rest writes each byte of an octets attribute as one code point.
            $bytes = mb_convert_encoding($value, 'ISO-8859-1', 'UTF-8');

            return mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1') === $value ? $bytes : null;
        }

        if ($value === null || preg_match('/^0x((?:[0-9a-fA-F]{2})+)$/', $value, $match) !== 1) {
            return null;
        }

        return hex2bin($match[1]);
    }

    public function bytes(string $direction): int
    {
        $octets = min($this->int("Acct-{$direction}-Octets"), 0xFFFFFFFF);
        $gigawords = min($this->int("Acct-{$direction}-Gigawords"), 0x7FFFFFFF);

        return ($gigawords << 32) | $octets;
    }

    public function serviceType(): ?string
    {
        $explicit = RadiusValues::service($this->string('service_type', 'Service-Type'));

        if ($explicit !== null) {
            return $explicit;
        }

        return strcasecmp((string) $this->string('Framed-Protocol'), 'PPP') === 0 ? 'pppoe' : null;
    }

    public function mac(): ?string
    {
        return RadiusValues::mac($this->string('Calling-Station-Id', 'mac_address'));
    }

    public function username(): string
    {
        return (string) $this->string('User-Name', 'username');
    }
}
