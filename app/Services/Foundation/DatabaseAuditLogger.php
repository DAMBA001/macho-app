<?php

namespace App\Services\Foundation;

use App\Contracts\AuditLogger;
use App\Enums\AuditSource;
use App\Models\AuditLog;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class DatabaseAuditLogger implements AuditLogger
{
    private const SECRET_PATTERN = '/password|secret|token|credential|recovery_codes|private_key|api_key|(^|_)(pin|otp)($|_)/i';

    public function __construct(private readonly TenantContext $tenant) {}

    public function record(string $action, ?Model $subject = null, array $old = [], array $new = [], array $context = [], ?AuditSource $source = null): void
    {
        $user = Auth::guard('web')->user();
        $request = app()->runningInConsole() ? null : app(Request::class);
        $hidden = $subject?->getHidden() ?? [];

        AuditLog::query()->create([
            'account_id' => $subject?->getAttribute('account_id') ?? $this->tenant->require(),
            'user_id' => $user?->getAuthIdentifier(),
            'source' => $source ?? ($user ? AuditSource::User : AuditSource::System),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'old_values' => $old === [] ? null : $this->redact($old, $hidden),
            'new_values' => $new === [] ? null : $this->redact($new, $hidden),
            'context' => $context === [] ? null : $this->redact($context, []),
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent() ? Str::limit($request->userAgent(), 500, '') : null,
        ]);
    }

    private function redact(array $values, array $hidden): array
    {
        foreach ($values as $key => $value) {
            if (in_array($key, $hidden, true) || preg_match(self::SECRET_PATTERN, (string) $key)) {
                $values[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value, []);
            }
        }

        return $values;
    }
}
