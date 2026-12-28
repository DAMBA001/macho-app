<?php

namespace App\Services\Network;

use App\Contracts\RouterClient;
use App\Models\RouterConnection;

class RouterLogs
{
    public function __construct(
        private readonly RouterClient $client,
        private readonly RouterSecretRedactor $redactor,
    ) {}

    public function limit(): int
    {
        return max(1, min(1000, (int) config('network.logs.limit', 200)));
    }

    /**
     * The most recent log entries, newest first.
     *
     * @return list<array{time: string, topics: string, message: string}>
     */
    public function recent(RouterConnection $connection): array
    {
        $rows = $this->client->execute($connection, '/log/print', ['.proplist' => '.id,time,topics,message']);
        $rows = array_values(array_filter($rows, fn (array $row) => isset($row['message'])));
        $rows = array_reverse(array_slice($rows, -$this->limit()));

        return array_map(fn (array $row) => [
            'time' => $this->text($row['time'] ?? '', 40),
            'topics' => $this->text($row['topics'] ?? '', 120),
            'message' => mb_substr($this->redactor->text(is_scalar($row['message']) ? (string) $row['message'] : '', $connection), 0, 1000),
        ], $rows);
    }

    private function text(mixed $value, int $length): string
    {
        return is_scalar($value) ? mb_substr(mb_scrub((string) $value, 'UTF-8'), 0, $length) : '';
    }
}
