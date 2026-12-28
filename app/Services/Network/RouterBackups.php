<?php

namespace App\Services\Network;

use App\Contracts\RouterClient;
use App\Models\RouterBackup;
use App\Models\RouterConnection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class RouterBackups
{
    public function __construct(
        private readonly RouterClient $client,
        private readonly RouterSecretRedactor $redactor,
    ) {}

    public function create(RouterConnection $connection): RouterBackup
    {
        if (! $this->client instanceof GuardedRouterClient) {
            throw new NetworkException('This router client cannot export a configuration.');
        }

        $disk = $this->disk();
        $export = $this->client->exportConfiguration($connection);
        $max = max(1024, (int) config('network.backups.max_bytes', 1_000_000));

        if (strlen($export) > $max) {
            throw new NetworkException('The configuration export is larger than the backup limit.');
        }

        $content = "# Configuration backup. Passwords, keys and script bodies are left out.\n"
            .$this->redactor->export($export, $connection);

        $path = sprintf('router-backups/%d/%d/%s-%s.rsc', $connection->account_id, $connection->mikrotik_device_id, now()->utc()->format('Ymd-His'), Str::lower(Str::random(8)));

        if (! Storage::disk($disk)->put($path, $content, ['visibility' => 'private'])) {
            throw new NetworkException('The backup could not be stored.');
        }

        try {
            $backup = RouterBackup::query()->create([
                'account_id' => $connection->account_id,
                'mikrotik_device_id' => $connection->mikrotik_device_id,
                'disk' => $disk,
                'path' => $path,
                'size_bytes' => strlen($content),
                'checksum' => hash('sha256', $content),
            ]);
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }

        $this->prune($backup);

        return $backup;
    }

    public function contents(RouterBackup $backup): string
    {
        $content = Storage::disk($backup->disk)->get($backup->path);

        if (! is_string($content)) {
            throw new NetworkException('This backup file is missing.');
        }

        if ($backup->checksum !== null && ! hash_equals($backup->checksum, hash('sha256', $content))) {
            throw new NetworkException('This backup file failed its integrity check.');
        }

        return $content;
    }

    public function deleteFile(RouterBackup $backup): void
    {
        rescue(fn () => Storage::disk($backup->disk)->delete($backup->path));
    }

    private function prune(RouterBackup $latest): void
    {
        $keep = max(1, (int) config('network.backups.keep', 20));

        $old = RouterBackup::query()
            ->where('account_id', $latest->account_id)
            ->where('mikrotik_device_id', $latest->mikrotik_device_id)
            ->latest('id')
            ->skip($keep)
            ->take(100)
            ->get();

        foreach ($old as $backup) {
            $backup->delete();
            $this->deleteFile($backup);
        }
    }

    private function disk(): string
    {
        $disk = (string) config('network.backups.disk', 'local');
        $settings = config("filesystems.disks.{$disk}");

        if (! is_array($settings) || $disk === 'public' || ($settings['visibility'] ?? null) === 'public' || strlen($disk) > 32) {
            throw new NetworkException('Router backups need a private storage disk.');
        }

        return $disk;
    }
}
