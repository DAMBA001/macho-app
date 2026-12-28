<?php

namespace App\Services\Workspace;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkspaceSlug
{
    public const MAX_LENGTH = 63;

    public function generate(string $name): string
    {
        $base = Str::slug($name);
        $base = rtrim(substr($base, 0, self::MAX_LENGTH), '-') ?: 'workspace';

        if (! $this->taken($base)) {
            return $base;
        }

        for ($number = 2; $number <= 50; $number++) {
            $candidate = $this->withSuffix($base, (string) $number);

            if (! $this->taken($candidate)) {
                return $candidate;
            }
        }

        do {
            $candidate = $this->withSuffix($base, Str::lower(Str::random(8)));
        } while ($this->taken($candidate));

        return $candidate;
    }

    private function withSuffix(string $base, string $suffix): string
    {
        return rtrim(substr($base, 0, self::MAX_LENGTH - strlen($suffix) - 1), '-').'-'.$suffix;
    }

    private function taken(string $slug): bool
    {
        return DB::table('accounts')->where('slug', $slug)->exists();
    }
}
