<?php

namespace App\Services\Audit;

use App\Enums\AuditSource;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Message;
use App\Models\MikrotikDevice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

/** Turns stored audit entries into values that are safe to display. */
class AuditEntryPresenter
{
    public const REDACTED = '[redacted]';

    private const SECRET_PATTERN = '/password|passwd|secret|token|credential|recovery_codes|private_key|api_key|voucher_code|authorization|callback_key|(^|_)(pin|otp|hash)($|_)/i';

    private const LABELS = [
        'MikrotikDevice' => 'Router',
        'NetworkSession' => 'Session',
        'Account' => 'Workspace',
        'User' => 'Staff member',
        'ApiToken' => 'API token',
    ];

    private const LINKS = [
        Subscriber::class => ['subscribers.show', Permission::SubscribersView],
        Payment::class => ['payments.show', Permission::PaymentsView],
        Invoice::class => ['invoices.show', Permission::InvoicesView],
        Message::class => ['messages.show', Permission::MessagesView],
        MikrotikDevice::class => ['routers.show', Permission::RoutersView],
        Ticket::class => ['tickets.show', Permission::TicketsView],
        Lead::class => ['leads.show', Permission::LeadsView],
        Expense::class => ['expenses.show', Permission::ExpensesView],
        Equipment::class => ['equipment.show', Permission::EquipmentView],
    ];

    public static function action(string $action): string
    {
        return Str::ucfirst(str_replace(['.', '_'], [' ', ' '], $action));
    }

    public static function recordType(?string $type): string
    {
        if (blank($type)) {
            return 'No record';
        }

        $name = class_basename($type);

        return self::LABELS[$name] ?? Str::ucfirst(Str::lower(Str::headline($name)));
    }

    public static function record(AuditLog $entry): string
    {
        if (blank($entry->subject_type)) {
            return '—';
        }

        return self::recordType($entry->subject_type).($entry->subject_id !== null ? ' #'.$entry->subject_id : '');
    }

    public static function source(AuditSource $source): string
    {
        return match ($source) {
            AuditSource::User => 'Staff',
            AuditSource::System => 'System',
            AuditSource::Api => 'API',
            AuditSource::Portal => 'Portal',
            AuditSource::Ai => 'AI',
        };
    }

    public static function operator(AuditLog $entry): string
    {
        if ($entry->user !== null && (int) $entry->user->account_id === (int) $entry->account_id) {
            return $entry->user->name;
        }

        return $entry->source === AuditSource::User ? 'Former staff member' : self::source($entry->source);
    }

    public function link(AuditLog $entry, User $viewer): ?string
    {
        $target = self::LINKS[$entry->subject_type] ?? null;

        if ($target === null || $entry->subject_id === null || ! Route::has($target[0]) || ! $viewer->can($target[1]->value)) {
            return null;
        }

        $subject = $entry->subject_type::query()
            ->where('account_id', $entry->account_id)
            ->find($entry->subject_id);

        return $subject === null ? null : route($target[0], $subject);
    }

    /** @return list<array{field: string, old: ?string, new: ?string}> */
    public function changes(AuditLog $entry, string $timezone): array
    {
        $old = $this->redact((array) ($entry->old_values ?? []));
        $new = $this->redact((array) ($entry->new_values ?? []));
        $changes = [];

        foreach (array_keys($old + $new) as $key) {
            $changes[] = [
                'field' => self::field($key),
                'old' => array_key_exists($key, $old) ? $this->value($old[$key], $timezone) : null,
                'new' => array_key_exists($key, $new) ? $this->value($new[$key], $timezone) : null,
            ];
        }

        return $changes;
    }

    /** @return array<string, string> */
    public function context(AuditLog $entry, string $timezone): array
    {
        $context = [];

        foreach ($this->redact((array) ($entry->context ?? [])) as $key => $value) {
            $context[self::field($key)] = $this->value($value, $timezone);
        }

        return $context;
    }

    private static function field(int|string $key): string
    {
        return Str::ucfirst(str_replace('_', ' ', (string) $key));
    }

    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (preg_match(self::SECRET_PATTERN, (string) $key)) {
                $values[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }

    private function value(mixed $value, string $timezone): string
    {
        return match (true) {
            $value === null => 'None',
            is_bool($value) => $value ? 'Yes' : 'No',
            is_array($value) => $value === [] ? 'None' : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            $value === '' => 'Empty',
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value) => $this->date($value, $timezone),
            default => (string) $value,
        };
    }

    private function date(string $value, string $timezone): string
    {
        try {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone($timezone)->format('j M Y, H:i');
        } catch (Throwable) {
            return $value;
        }
    }
}
