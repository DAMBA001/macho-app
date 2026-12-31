<?php

namespace App\Services\Portal;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use Illuminate\Database\Eloquent\Model;

class PortalAudit
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $context
     */
    public function record(PortalContext $portal, string $action, ?Model $subject = null, array $old = [], array $new = [], array $context = []): void
    {
        $subscriber = $portal->subscriber();

        $this->audit->record(
            'portal.'.$action,
            $subject ?? $subscriber,
            $old,
            $new,
            ['subscriber_id' => (int) $subscriber->getKey()] + $context,
            AuditSource::Portal,
        );
    }
}
