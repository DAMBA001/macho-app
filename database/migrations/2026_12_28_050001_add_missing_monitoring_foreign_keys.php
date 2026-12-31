<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * [table, column, referenced table, on delete]
     *
     * Parents come before children so orphan cleanup cascades correctly.
     */
    private const KEYS = [
        ['accounts', 'owner_user_id', 'users', 'null'],
        ['scan_results', 'account_id', 'accounts', 'cascade'],
        ['scan_results', 'site_id', 'sites', 'cascade'],
        ['scan_results', 'mikrotik_device_id', 'mikrotik_devices', 'cascade'],
        ['gateway_health', 'account_id', 'accounts', 'cascade'],
        ['gateway_health', 'site_id', 'sites', 'cascade'],
        ['gateway_health', 'mikrotik_device_id', 'mikrotik_devices', 'cascade'],
        ['gateway_health', 'scan_result_id', 'scan_results', 'cascade'],
        ['detected_devices', 'account_id', 'accounts', 'cascade'],
        ['detected_devices', 'site_id', 'sites', 'cascade'],
        ['detected_devices', 'mikrotik_device_id', 'mikrotik_devices', 'cascade'],
        ['detected_devices', 'scan_result_id', 'scan_results', 'cascade'],
        ['access_points', 'account_id', 'accounts', 'cascade'],
        ['access_points', 'site_id', 'sites', 'cascade'],
        ['access_points', 'mikrotik_device_id', 'mikrotik_devices', 'cascade'],
        ['access_points', 'replaced_by_ap_id', 'access_points', 'null'],
        ['chains', 'account_id', 'accounts', 'cascade'],
        ['chains', 'mikrotik_device_id', 'mikrotik_devices', 'cascade'],
        ['chain_nodes', 'account_id', 'accounts', 'cascade'],
        ['chain_nodes', 'site_id', 'sites', 'cascade'],
        ['chain_nodes', 'parent_node_id', 'chain_nodes', 'null'],
        ['fault_detections', 'account_id', 'accounts', 'cascade'],
        ['fault_detections', 'site_id', 'sites', 'cascade'],
        ['fault_detections', 'mikrotik_device_id', 'mikrotik_devices', 'cascade'],
        ['fault_detections', 'scan_result_id', 'scan_results', 'null'],
        ['fault_detections', 'chain_id', 'chains', 'cascade'],
        ['fault_detections', 'last_working_ap_id', 'access_points', 'null'],
        ['fault_detections', 'first_missing_ap_id', 'access_points', 'null'],
        ['events', 'account_id', 'accounts', 'cascade'],
        ['events', 'site_id', 'sites', 'cascade'],
        ['events', 'mikrotik_device_id', 'mikrotik_devices', 'null'],
        ['device_observations', 'account_id', 'accounts', 'cascade'],
        ['device_observations', 'site_id', 'sites', 'cascade'],
        ['device_observations', 'mikrotik_device_id', 'mikrotik_devices', 'cascade'],
        ['device_observations', 'scan_result_id', 'scan_results', 'null'],
    ];

    /** Columns that need an index so deletes and retention queries stay cheap. */
    private const INDEXES = [
        'scan_results' => ['site_id', 'created_at'],
        'gateway_health' => ['account_id', 'site_id'],
        'detected_devices' => ['account_id', 'site_id', 'mikrotik_device_id'],
        'access_points' => ['mikrotik_device_id', 'replaced_by_ap_id'],
        'chains' => ['mikrotik_device_id'],
        'chain_nodes' => ['account_id', 'site_id', 'parent_node_id'],
        'fault_detections' => ['site_id', 'mikrotik_device_id', 'chain_id', 'last_working_ap_id', 'first_missing_ap_id'],
        'events' => ['site_id', 'mikrotik_device_id'],
        'device_observations' => ['site_id', 'mikrotik_device_id', 'last_seen_at'],
    ];

    public function up(): void
    {
        // Fault history outlives the scan that produced it.
        Schema::table('fault_detections', function (Blueprint $table) {
            $table->unsignedBigInteger('scan_result_id')->nullable()->change();
        });

        foreach (self::KEYS as [$table, $column, $references, $onDelete]) {
            $existing = $table === $references
                ? DB::query()->fromSub(DB::table($references)->select('id'), 'existing')->select('id')
                : DB::table($references)->select('id');

            $orphans = DB::table($table)
                ->whereNotNull($column)
                ->whereNotIn($column, $existing);

            $onDelete === 'null' ? $orphans->update([$column => null]) : $orphans->delete();
        }

        foreach ($this->keysByTable() as $table => $keys) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $keys) {
                foreach (self::INDEXES[$table] ?? [] as $column) {
                    $blueprint->index($column, $this->indexName($table, $column));
                }

                foreach ($keys as [, $column, $references, $onDelete]) {
                    $foreign = $blueprint->foreign($column)->references('id')->on($references);
                    $onDelete === 'null' ? $foreign->nullOnDelete() : $foreign->cascadeOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->keysByTable(), true) as $table => $keys) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $keys) {
                foreach ($keys as [, $column]) {
                    $blueprint->dropForeign([$column]);
                }

                foreach (self::INDEXES[$table] ?? [] as $column) {
                    $blueprint->dropIndex($this->indexName($table, $column));
                }
            });
        }

        DB::table('fault_detections')->whereNull('scan_result_id')->delete();

        Schema::table('fault_detections', function (Blueprint $table) {
            $table->unsignedBigInteger('scan_result_id')->nullable(false)->change();
        });
    }

    private function keysByTable(): array
    {
        $grouped = [];

        foreach (self::KEYS as $key) {
            $grouped[$key[0]][] = $key;
        }

        return $grouped;
    }

    private function indexName(string $table, string $column): string
    {
        return "{$table}_{$column}_fk_idx";
    }
};
