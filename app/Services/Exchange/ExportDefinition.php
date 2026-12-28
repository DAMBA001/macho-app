<?php

namespace App\Services\Exchange;

use Closure;
use Illuminate\Database\Eloquent\Builder;

final readonly class ExportDefinition
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $headers
     */
    public function __construct(
        public string $name,
        public Builder $query,
        public array $filters,
        public array $headers,
        public Closure $row,
        public string $timezone,
    ) {}
}
