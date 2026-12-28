<?php

namespace App\Services\Network;

/**
 * Builds RouterOS script lines with every value quoted and escaped.
 */
final class RouterOsScript
{
    /** @var list<string> */
    private array $lines = [];

    public static function quote(string|int|bool $value): string
    {
        if (is_bool($value)) {
            $value = $value ? 'yes' : 'no';
        }

        $value = (string) $value;
        $escaped = '';

        for ($i = 0, $length = strlen($value); $i < $length; $i++) {
            $char = $value[$i];
            $byte = ord($char);

            $escaped .= match (true) {
                $char === '\\' => '\\\\',
                $char === '"' => '\\"',
                $char === '$' => '\\$',
                $char === '?' => '\\?',
                $byte < 0x20 || $byte === 0x7F => sprintf('\\%02X', $byte),
                default => $char,
            };
        }

        return '"'.$escaped.'"';
    }

    public function comment(string $text): self
    {
        $this->lines[] = '# '.preg_replace('/[\x00-\x1F\x7F]/', ' ', $text);

        return $this;
    }

    public function blank(): self
    {
        $this->lines[] = '';

        return $this;
    }

    /** @param array<string, string|int|bool> $arguments */
    public function command(string $command, array $arguments = [], string $suffix = ''): self
    {
        $line = $command;

        foreach ($arguments as $name => $value) {
            $line .= ' '.$name.'='.self::quote($value);
        }

        $this->lines[] = $line.$suffix;

        return $this;
    }

    /** Append a fixed line that contains no outside values. */
    public function raw(string $line): self
    {
        $this->lines[] = $line;

        return $this;
    }

    public function toString(): string
    {
        return implode("\n", $this->lines)."\n";
    }
}
