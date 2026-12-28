<?php

namespace App\Services\Messaging;

/** Fills {{variable}} placeholders with plain text. Templates are never evaluated as code. */
class TemplateRenderer
{
    private const PATTERN = '/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/';

    /** @return list<string> */
    public function placeholders(string $template): array
    {
        preg_match_all(self::PATTERN, $template, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param  array<string, scalar|null>  $variables
     * @param  list<string>  $verbatim  Variables inserted exactly as given, such as passwords.
     */
    public function render(string $template, array $variables, array $verbatim = []): string
    {
        $values = [];

        foreach ($variables as $name => $value) {
            $values[(string) $name] = in_array((string) $name, $verbatim, true)
                ? (string) $value
                : $this->value($value);
        }

        // One pass, so a value that contains a placeholder is left as written.
        $body = preg_replace_callback(
            self::PATTERN,
            fn (array $match): string => $values[$match[1]] ?? '',
            $this->text($template),
        );

        return trim((string) $body);
    }

    public function text(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text));
    }

    private function value(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if (! is_scalar($value)) {
            return '';
        }

        $text = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1\s*>/is', '', $text);
        $text = (string) preg_replace('/<!--.*?-->|<\/?[a-z!][^>]*>/is', '', $text);
        $text = $this->text($text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
