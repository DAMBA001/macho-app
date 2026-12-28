<?php

namespace App\Services\Imports;

use App\Contracts\AuditLogger;
use App\Contracts\SubscriberService;
use App\Enums\AuditSource;
use App\Enums\Permission;
use App\Jobs\Imports\RunSubscriberImport;
use App\Models\SubscriberImport;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SubscriberImporter
{
    /** Seconds one job spends creating subscribers before handing over. */
    private const TIME_BUDGET = 30;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ImportCsv $csv,
        private readonly ImportValidator $validator,
        private readonly SubscriberService $subscribers,
        private readonly AuditLogger $audit,
    ) {}

    public function upload(UploadedFile $file, User $user): SubscriberImport
    {
        $account = $this->tenant->account();
        $contents = (string) file_get_contents($file->getRealPath());
        $rows = $this->validator->validate($account, $this->csv->parse($contents), $user);
        $valid = count(array_filter($rows, fn (array $row) => $row['errors'] === []));

        $disk = $this->diskName();
        $path = sprintf('imports/%d/%s.enc', $account->id, Str::uuid());

        if (! $this->disk($disk)->put($path, Crypt::encryptString($contents), ['visibility' => 'private'])) {
            throw ValidationException::withMessages(['file' => 'The file could not be stored. Try again.']);
        }

        try {
            return DB::transaction(function () use ($account, $user, $file, $disk, $path, $rows, $valid) {
                $import = SubscriberImport::query()->create([
                    'account_id' => $account->id,
                    'user_id' => $user->id,
                    'status' => SubscriberImport::PREVIEW,
                    'filename' => $this->filename($file),
                    'disk' => $disk,
                    'path' => $path,
                    'total_rows' => count($rows),
                    'valid_rows' => $valid,
                    'skipped_rows' => count($rows) - $valid,
                    'expires_at' => now()->addMinutes(max(5, (int) config('imports.preview_minutes'))),
                ]);

                $this->audit->record('import.previewed', $import, [], [
                    'filename' => $import->filename,
                    'total_rows' => $import->total_rows,
                    'valid_rows' => $import->valid_rows,
                ]);

                return $import;
            });
        } catch (Throwable $e) {
            $this->disk($disk)->delete($path);

            throw $e;
        }
    }

    /**
     * The checked rows of a preview, without passwords.
     *
     * @return list<array{row: int, display: array<string, string|null>, errors: list<string>}>
     */
    public function preview(SubscriberImport $import, User $user): array
    {
        $rows = $this->read($import);

        if ($rows === null) {
            $this->expire($import);

            return [];
        }

        return array_map(
            fn (array $row) => ['row' => $row['row'], 'display' => $row['display'], 'errors' => $row['errors']],
            $this->validator->validate($this->tenant->account(), $rows, $user),
        );
    }

    /**
     * Queue a preview once. Returns false when the preview was already used or is no longer available.
     */
    public function confirm(SubscriberImport $import, User $user): bool
    {
        $account = $this->tenant->account();

        $queued = DB::transaction(function () use ($import, $user, $account) {
            $locked = $this->lock($import->id);

            if (! $locked->isPreview()) {
                return false;
            }

            if ($locked->expires_at !== null && $locked->expires_at->isPast()) {
                $this->close($locked, SubscriberImport::EXPIRED);

                return false;
            }

            $parsed = $this->read($locked);

            if ($parsed === null) {
                $this->close($locked, SubscriberImport::EXPIRED);

                return false;
            }

            $rows = $this->validator->validate($account, $parsed, $user);
            $accepted = [];
            $skipped = [];

            foreach ($rows as $row) {
                if ($row['errors'] === []) {
                    $accepted[] = $row['row'];
                } else {
                    $skipped[] = $this->failure($row, $row['errors'], 'skipped');
                }
            }

            if ($accepted === []) {
                throw ValidationException::withMessages(['import' => 'This file has no valid rows to import.']);
            }

            $locked->update([
                'status' => SubscriberImport::QUEUED,
                'confirmed_by' => $user->id,
                'valid_rows' => count($accepted),
                'skipped_rows' => count($skipped),
                'accepted_rows' => $accepted,
                'failures' => $skipped,
                'expires_at' => null,
                'started_at' => now(),
            ]);

            $this->audit->record('import.started', $locked, ['status' => SubscriberImport::PREVIEW], [
                'status' => SubscriberImport::QUEUED,
                'valid_rows' => count($accepted),
                'skipped_rows' => count($skipped),
            ]);

            return true;
        });

        if ($queued) {
            try {
                RunSubscriberImport::dispatch((int) $account->id, (int) $import->id);
            } catch (Throwable $e) {
                $this->logFailure($import->id, $e);
                $this->abort($import->id, 'The import could not be queued.');
            }
        }

        $import->refresh();

        return $queued;
    }

    public function discard(SubscriberImport $import): bool
    {
        $discarded = DB::transaction(function () use ($import) {
            $locked = $this->lock($import->id);

            if (! $locked->isPreview()) {
                return false;
            }

            $this->close($locked, SubscriberImport::DISCARDED);
            $this->audit->record('import.discarded', $locked, ['status' => SubscriberImport::PREVIEW], ['status' => SubscriberImport::DISCARDED]);

            return true;
        });

        $import->refresh();

        return $discarded;
    }

    /**
     * Create the next chunk of subscribers. Returns true when more rows remain.
     */
    public function runChunk(int $importId): bool
    {
        $import = SubscriberImport::query()->where('account_id', $this->tenant->require())->find($importId);

        if ($import === null || ! $import->isActive()) {
            return false;
        }

        $actor = $import->confirmed_by === null ? null : User::query()
            ->where('account_id', $import->account_id)
            ->find($import->confirmed_by);

        if ($actor === null || ! Gate::forUser($actor)->allows(Permission::SubscribersImport->value)) {
            $this->abort($importId, 'The staff member who started this import can no longer import subscribers.');

            return false;
        }

        $parsed = $this->read($import);

        if ($parsed === null) {
            $this->abort($importId, 'The uploaded file is no longer available.');

            return false;
        }

        $accepted = $import->accepted_rows ?? [];
        $start = $import->processed_rows;
        $size = max(1, (int) config('imports.chunk_size'));
        $chunk = array_slice($accepted, $start, $size);
        $rows = [];

        foreach ($this->validator->validate($this->tenant->account(), $parsed, $actor, $chunk) as $row) {
            $rows[$row['row']] = $row;
        }

        return $this->actingAs($actor, function () use ($importId, $chunk, $rows, $start) {
            $deadline = microtime(true) + self::TIME_BUDGET;

            foreach ($chunk as $offset => $number) {
                if (! $this->processRow($importId, $start + $offset, $rows[$number] ?? null)) {
                    return false;
                }

                if (microtime(true) >= $deadline) {
                    break;
                }
            }

            return $this->finishIfDone($importId);
        });
    }

    public function abort(int $importId, string $reason): void
    {
        DB::transaction(function () use ($importId, $reason) {
            $locked = SubscriberImport::query()->where('account_id', $this->tenant->require())->lockForUpdate()->find($importId);

            if ($locked === null || ! $locked->isActive()) {
                return;
            }

            $previous = $locked->status;
            $remaining = max(0, $locked->valid_rows - $locked->processed_rows);
            $locked->failed_rows += $remaining;
            $locked->error = Str::limit($reason, 255, '');
            $this->close($locked, SubscriberImport::FAILED);

            $this->audit->record('import.failed', $locked, ['status' => $previous], [
                'status' => SubscriberImport::FAILED,
                'created_rows' => $locked->created_rows,
                'failed_rows' => $locked->failed_rows,
                'error' => $locked->error,
            ], ['confirmed_by' => $locked->confirmed_by], AuditSource::System);
        });
    }

    /** Expire stale previews, stop stalled imports and drop old summaries for the active account. */
    public function prune(): void
    {
        $accountId = $this->tenant->require();
        $stall = now()->subMinutes(max(5, (int) config('imports.stall_minutes')));

        SubscriberImport::query()
            ->where('account_id', $accountId)
            ->where('status', SubscriberImport::PREVIEW)
            ->where('expires_at', '<=', now())
            ->get()
            ->each(fn (SubscriberImport $import) => $this->expire($import));

        SubscriberImport::query()
            ->where('account_id', $accountId)
            ->whereIn('status', [SubscriberImport::QUEUED, SubscriberImport::RUNNING])
            ->where('updated_at', '<=', $stall)
            ->pluck('id')
            ->each(fn ($id) => $this->abort((int) $id, 'The import stopped making progress.'));

        SubscriberImport::query()
            ->where('account_id', $accountId)
            ->whereIn('status', [SubscriberImport::COMPLETED, SubscriberImport::FAILED, SubscriberImport::DISCARDED, SubscriberImport::EXPIRED])
            ->where('updated_at', '<=', now()->subDays(max(1, (int) config('imports.retention_days'))))
            ->delete();
    }

    /** @return list<int> */
    public static function accountsToPrune(TenantContext $tenant): array
    {
        $stall = now()->subMinutes(max(5, (int) config('imports.stall_minutes')));
        $retention = now()->subDays(max(1, (int) config('imports.retention_days')));

        return $tenant->acrossAccounts(fn () => SubscriberImport::query()
            ->where(fn ($query) => $query->where('status', SubscriberImport::PREVIEW)->where('expires_at', '<=', now()))
            ->orWhere(fn ($query) => $query->whereIn('status', [SubscriberImport::QUEUED, SubscriberImport::RUNNING])->where('updated_at', '<=', $stall))
            ->orWhere(fn ($query) => $query->whereIn('status', [SubscriberImport::COMPLETED, SubscriberImport::FAILED, SubscriberImport::DISCARDED, SubscriberImport::EXPIRED])->where('updated_at', '<=', $retention))
            ->distinct()
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    private function processRow(int $importId, int $position, ?array $row): bool
    {
        return DB::transaction(function () use ($importId, $position, $row) {
            $locked = $this->lock($importId);

            // Another worker may have taken this row, or the import may have been stopped.
            if (! $locked->isActive() || $locked->processed_rows !== $position) {
                return false;
            }

            $errors = $row === null ? ['This row is missing from the file.'] : $row['errors'];

            if ($errors === []) {
                try {
                    DB::transaction(fn () => $this->subscribers->create($row['attributes']));
                } catch (ValidationException $e) {
                    $errors = collect($e->errors())->flatten()->map(fn ($message) => (string) $message)->values()->all();
                } catch (Throwable $e) {
                    $this->logFailure($importId, $e, $row['row']);
                    $errors = ['This subscriber could not be created.'];
                }
            }

            $locked->status = SubscriberImport::RUNNING;
            $locked->processed_rows = $position + 1;

            if ($errors === []) {
                $locked->created_rows++;
            } else {
                $locked->failed_rows++;
                $locked->failures = [...($locked->failures ?? []), $this->failure($row ?? ['row' => 0, 'display' => []], $errors, 'failed')];
            }

            $locked->save();

            return true;
        });
    }

    private function finishIfDone(int $importId): bool
    {
        return DB::transaction(function () use ($importId) {
            $locked = $this->lock($importId);

            if (! $locked->isActive()) {
                return false;
            }

            if ($locked->processed_rows < $locked->valid_rows) {
                return true;
            }

            $previous = $locked->status;
            $this->close($locked, SubscriberImport::COMPLETED);

            $this->audit->record('import.completed', $locked, ['status' => $previous], [
                'status' => SubscriberImport::COMPLETED,
                'created_rows' => $locked->created_rows,
                'failed_rows' => $locked->failed_rows,
                'skipped_rows' => $locked->skipped_rows,
            ], ['confirmed_by' => $locked->confirmed_by]);

            return false;
        });
    }

    private function expire(SubscriberImport $import): void
    {
        DB::transaction(function () use ($import) {
            $locked = $this->lock($import->id);

            if ($locked->isPreview()) {
                $this->close($locked, SubscriberImport::EXPIRED);
            }
        });

        $import->refresh();
    }

    private function close(SubscriberImport $import, string $status): void
    {
        $disk = $import->disk;
        $path = $import->path;

        $import->forceFill([
            'status' => $status,
            'disk' => null,
            'path' => null,
            'accepted_rows' => null,
            'expires_at' => null,
            'finished_at' => now(),
        ])->save();

        if ($disk !== null && $path !== null) {
            DB::afterCommit(fn () => rescue(fn () => Storage::disk($disk)->delete($path)));
        }
    }

    private function read(SubscriberImport $import): ?array
    {
        if ($import->disk === null || $import->path === null) {
            return null;
        }

        try {
            $stored = Storage::disk($import->disk)->get($import->path);

            return $stored === null ? null : $this->csv->parse(Crypt::decryptString($stored), $import->total_rows);
        } catch (Throwable $e) {
            $this->logFailure($import->id, $e);

            return null;
        }
    }

    private function failure(array $row, array $errors, string $stage): array
    {
        return [
            'row' => $row['row'],
            'stage' => $stage,
            'name' => Str::limit((string) ($row['display']['name'] ?? ''), 80),
            'username' => Str::limit((string) ($row['display']['username'] ?? ''), 80),
            'errors' => array_values($errors),
        ];
    }

    private function lock(int $importId): SubscriberImport
    {
        return SubscriberImport::query()
            ->where('account_id', $this->tenant->require())
            ->lockForUpdate()
            ->findOrFail($importId);
    }

    /** Attribute the created subscribers' audit entries to the staff member who confirmed the import. */
    private function actingAs(User $actor, callable $callback): mixed
    {
        $guard = Auth::guard('web');
        $previous = $guard->hasUser() ? $guard->user() : null;
        $guard->setUser($actor);

        try {
            return $callback();
        } finally {
            $previous === null ? $guard->forgetUser() : $guard->setUser($previous);
        }
    }

    private function diskName(): string
    {
        $disk = (string) config('imports.disk', 'local');
        $settings = config("filesystems.disks.{$disk}");

        if (! is_array($settings) || $disk === 'public' || ($settings['visibility'] ?? null) === 'public' || strlen($disk) > 32) {
            throw new RuntimeException('Subscriber imports need a private storage disk.');
        }

        return $disk;
    }

    private function disk(string $name): Filesystem
    {
        return Storage::disk($name);
    }

    private function filename(UploadedFile $file): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $file->getClientOriginalName()) ?? '';

        return Str::limit(trim($name) ?: 'subscribers.csv', 200, '');
    }

    /** Log only the exception type, because messages can carry row values. */
    private function logFailure(int $importId, Throwable $e, ?int $row = null): void
    {
        Log::warning('Subscriber import error.', ['import_id' => $importId, 'row' => $row, 'exception' => $e::class]);
    }
}
