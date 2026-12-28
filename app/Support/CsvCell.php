<?php

namespace App\Support;

final class CsvCell
{
    /**
     * Stop spreadsheet programs from running a cell as a formula.
     */
    public static function sanitize(mixed $value): mixed
    {
        if ($value === null || is_int($value) || is_float($value)) {
            return $value;
        }

        $text = (string) $value;

        if (preg_match('/^(?:[\s\x{00A0}\x{200B}\x{FEFF}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|[\t\r\n])/u', $text) === 1) {
            return "'".$text;
        }

        if (! mb_check_encoding($text, 'UTF-8') && preg_match('/^(?:\s*[=+\-@]|[\t\r\n])/', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    public static function row(array $row): array
    {
        return array_map(self::sanitize(...), $row);
    }
}
