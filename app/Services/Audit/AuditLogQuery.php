<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AuditLogQuery
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @return Builder<AuditLog> */
    public function entries(): Builder
    {
        return AuditLog::query()->where('account_id', $this->tenant->require());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<AuditLog>
     */
    public function filtered(array $filters, string $timezone): Builder
    {
        $query = $this->entries();

        foreach (['action' => 'action', 'record_type' => 'subject_type', 'user_id' => 'user_id', 'source' => 'source'] as $filter => $column) {
            if (filled($filters[$filter] ?? null)) {
                $query->where($column, $filters[$filter]);
            }
        }

        if (filled($filters['from'] ?? null)) {
            $query->where('created_at', '>=', $this->day($filters['from'], $timezone)->utc());
        }

        if (filled($filters['to'] ?? null)) {
            $query->where('created_at', '<', $this->day($filters['to'], $timezone)->addDay()->utc());
        }

        return $query;
    }

    /** @return list<string> */
    public function actions(): array
    {
        return $this->distinct('action');
    }

    /** @return list<string> */
    public function recordTypes(): array
    {
        return $this->distinct('subject_type');
    }

    /** @return Collection<int, User> */
    public function operators(): Collection
    {
        return User::query()
            ->where('account_id', $this->tenant->require())
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);
    }

    /** @return list<string> */
    private function distinct(string $column): array
    {
        return $this->entries()
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->all();
    }

    private function day(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);
    }
}
