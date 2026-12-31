<?php

namespace App\Contracts;

use App\Enums\AuditSource;
use Illuminate\Database\Eloquent\Model;

interface AuditLogger
{
    /**
     * Record an action for the active account. Implementations must redact secrets.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $context
     */
    public function record(string $action, ?Model $subject = null, array $old = [], array $new = [], array $context = [], ?AuditSource $source = null): void;
}
