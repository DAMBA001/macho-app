<?php

namespace App\Console\Commands;

use App\Services\MonitoringDataPruner;
use Illuminate\Console\Command;

class PruneMonitoringData extends Command
{
    protected $signature = 'macho:prune-monitoring-data';

    protected $description = 'Delete monitoring history older than the configured retention periods';

    public function handle(MonitoringDataPruner $pruner): int
    {
        $deleted = $pruner->prune();

        $this->table(['Table', 'Rows removed'], collect($deleted)->map(fn ($count, $table) => [$table, $count])->values());

        return self::SUCCESS;
    }
}
