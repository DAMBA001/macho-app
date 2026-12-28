<?php

namespace App\Services\Network;

use App\Models\RouterConnection;

/**
 * Removes credentials from router configuration exports and log lines.
 */
class RouterSecretRedactor
{
    private const SECRET_NAME = '(?:[a-z0-9.-]*(?:password|passwd|passphrase|secret|token|api-key|apikey|private-key|preshared-key|pre-shared-key|shared-key|auth-key|authentication-key|encryption-key|static-key[0-9]*|tcp-md5-key|wps-pin|credential)[a-z0-9.-]*|key|pin|community|trap-community|http-header-field|http-auth-scheme)';

    /** Attributes that hold free-form scripts, which often embed credentials. */
    private const SCRIPT_NAME = '(?:on-event|on-up|on-down|up-script|down-script|lease-script|script|on-login|on-logout|on-master|on-backup|on-fail|on-success|on-error|on-change|on-alert|on-connect|on-disconnect|on-trigger|script-source|contents|http-data)';

    private const VALUE = '(?:"(?:\\\\.|[^"\\\\])*"|[^\s]+)';

    public function export(string $export, RouterConnection $connection): string
    {
        $lines = [];

        foreach (explode("\n", $this->utf8($export)) as $line) {
            if (str_starts_with($line, '/snmp community') || str_starts_with($line, '/snmp/community')) {
                $lines[] = '# /snmp community entry removed';

                continue;
            }

            if (preg_match('#^/system[ /]script\s#', $line)) {
                $line = $this->strip($line, 'source');
            }

            $line = $this->strip($line, self::SCRIPT_NAME);
            $line = $this->strip($line, self::SECRET_NAME);
            $line = $this->urls($line);
            $lines[] = $this->known($line, $connection);
        }

        return rtrim(implode("\n", $lines))."\n";
    }

    public function text(string $text, RouterConnection $connection): string
    {
        $text = $this->utf8($text);
        $text = preg_replace('/(?<![a-z0-9.-])('.self::SECRET_NAME.')\s*[=:]\s*'.self::VALUE.'/i', '$1=[redacted]', $text) ?? '';
        $text = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 [redacted]', $text) ?? '';

        return $this->known($this->urls($text), $connection);
    }

    private function strip(string $line, string $names): string
    {
        // Walk the line so a quoted value is consumed whole and only top-level attributes match.
        $result = preg_replace_callback(
            '/(?<=\s)([a-z0-9.-]+)=('.self::VALUE.')/i',
            function (array $match) use ($names): string {
                if (preg_match('/^'.$names.'$/i', $match[1])) {
                    return "\0";
                }

                if ($names === self::SECRET_NAME && str_starts_with($match[2], '"')
                    && preg_match('/(?<![a-z0-9.-])'.self::SECRET_NAME.'\s*[=:]/i', $match[2])) {
                    return "\0";
                }

                return $match[0];
            },
            $line,
        ) ?? '';

        return str_replace(" \0", '', $result);
    }

    private function urls(string $text): string
    {
        $text = preg_replace('#([a-z][a-z0-9+.-]*://)[^/\s"@]+@#i', '$1[redacted]@', $text) ?? '';

        return preg_replace('/([?&](?:token|key|secret|password|pass|auth|api[_-]?key|access_token)=)[^&\s"]+/i', '$1[redacted]', $text) ?? '';
    }

    private function known(string $text, RouterConnection $connection): string
    {
        foreach ([$connection->api_password, $connection->radius_secret, $connection->tunnel_private_key, $connection->api_username] as $secret) {
            if (is_string($secret) && strlen($secret) >= 4) {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }

        return $text;
    }

    private function utf8(string $text): string
    {
        $text = str_replace("\0", '', $text);

        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
