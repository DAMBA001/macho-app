<?php

namespace App\Services\Exchange;

use App\Contracts\AuditLogger;
use App\Support\CsvCell;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CsvExport
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    public function maxRows(): int
    {
        return max(1, (int) config('exchange.exports.max_rows', 50_000));
    }

    public function chunkSize(): int
    {
        return max(1, (int) config('exchange.exports.chunk_size', 500));
    }

    /** Count matching rows, stopping one past the cap. */
    public function count(ExportDefinition $export): int
    {
        $query = $export->query->clone()->withoutEagerLoads()->reorder();
        $table = $query->getModel()->getTable();

        $capped = $query->toBase()->select("{$table}.id")->limit($this->maxRows() + 1);

        return $capped->newQuery()->fromSub($capped, 'capped')->count();
    }

    public function download(ExportDefinition $export, int $rows): StreamedResponse
    {
        $accountId = $this->tenant->require();
        $stamp = CarbonImmutable::now($export->timezone)->format('Y-m-d-His');
        $filename = "{$export->name}-{$stamp}.csv";

        $this->audit->record("export.{$export->name}", context: [
            'filters' => $export->filters,
            'rows' => $rows,
            'filename' => $filename,
        ]);

        return response()->streamDownload(
            fn () => $this->tenant->runAs($accountId, fn () => $this->write($export)),
            $filename,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function write(ExportDefinition $export): void
    {
        $handle = fopen('php://output', 'w');

        try {
            fputcsv($handle, CsvCell::row($export->headers), escape: '');

            $table = $export->query->getModel()->getTable();
            $remaining = $this->maxRows();
            $before = null;

            while ($remaining > 0) {
                $size = min($this->chunkSize(), $remaining);

                $chunk = $export->query->clone()
                    ->reorder()
                    ->when($before !== null, fn ($query) => $query->where("{$table}.id", '<', $before))
                    ->orderByDesc("{$table}.id")
                    ->limit($size)
                    ->get();

                foreach ($chunk as $record) {
                    fputcsv($handle, CsvCell::row(($export->row)($record)), escape: '');
                }

                $remaining -= $chunk->count();

                if ($chunk->count() < $size) {
                    break;
                }

                $before = $chunk->last()->getKey();
                fflush($handle);
            }
        } finally {
            fclose($handle);
        }
    }
}
