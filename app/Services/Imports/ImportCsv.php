<?php

namespace App\Services\Imports;

use App\Support\CsvCell;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImportCsv
{
    public const COLUMNS = ['type', 'name', 'username', 'password', 'phone', 'email', 'address', 'package', 'router', 'expires_at'];

    public static function maxRows(): int
    {
        return max(1000, (int) config('imports.max_rows'));
    }

    public static function maxKilobytes(): int
    {
        return max(256, (int) config('imports.max_kilobytes'));
    }

    public function template(): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, CsvCell::row(self::COLUMNS), ',', '"', '', "\r\n");
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * @return list<array{row: int, values: array<string, string>, malformed: bool}>
     */
    public function parse(string $contents, ?int $max = null): array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (trim($contents) === '') {
            $this->fail('The file is empty.');
        }

        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            $this->fail('Save the file as a UTF-8 CSV and upload it again.');
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        try {
            $header = $this->header(fgetcsv($stream, null, ',', '"', '') ?: []);
            $width = count($header);
            $max ??= self::maxRows();
            $rows = [];
            $number = 1;

            while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $number++;

                if ($this->isBlank($cells)) {
                    continue;
                }

                if (count($rows) >= $max) {
                    $this->fail('A file can hold at most '.number_format($max).' subscribers. Split it into smaller files.');
                }

                $extra = array_slice($cells, $width);
                $malformed = count($cells) < $width || ! $this->isBlank($extra);
                $values = [];

                foreach ($header as $index => $column) {
                    $values[$column] = (string) ($cells[$index] ?? '');
                }

                $rows[] = ['row' => $number, 'values' => $values, 'malformed' => $malformed];
            }
        } finally {
            fclose($stream);
        }

        if ($rows === []) {
            $this->fail('The file has no subscriber rows below the header.');
        }

        return $rows;
    }

    /** @return list<string> */
    private function header(array $cells): array
    {
        $header = array_map(fn ($cell) => Str::lower(trim((string) $cell)), $cells);

        if (count($header) === 1 && preg_match('/[;\t]/', $header[0])) {
            $this->fail('Separate the columns with commas.');
        }

        $unknown = array_values(array_diff($header, self::COLUMNS));
        $missing = array_values(array_diff(self::COLUMNS, $header));

        if ($missing !== []) {
            $this->fail('The header is missing '.implode(', ', $missing).'. Use the columns from the template.');
        }

        if ($unknown !== []) {
            $names = implode(', ', array_map(fn ($name) => $name === '' ? '(blank)' : Str::limit($name, 30), array_slice($unknown, 0, 5)));
            $this->fail('The header has unknown columns: '.$names.'. Use only the columns from the template.');
        }

        if (count(array_unique($header)) !== count($header)) {
            $this->fail('The header repeats a column.');
        }

        return $header;
    }

    private function isBlank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
