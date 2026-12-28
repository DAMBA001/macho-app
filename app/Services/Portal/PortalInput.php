<?php

namespace App\Services\Portal;

use Illuminate\Http\Request;

/** Keeps request input to text the database can store. */
final class PortalInput
{
    public static function clean(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return null;
        }

        return $value;
    }

    /**
     * The named fields, with anything unreadable replaced by an invalid marker
     * so validation reports it.
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function only(Request $request, array $fields): array
    {
        $input = [];

        foreach ($fields as $field) {
            $value = $request->input($field);

            $input[$field] = match (true) {
                $value === null => null,
                self::clean($value) === null => [],
                default => $value,
            };
        }

        return $input;
    }
}
