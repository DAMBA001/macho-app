<?php

namespace Tests\Feature\Monitoring;

use App\Models\Event;
use App\Models\FaultDetection;
use App\Support\CsvCell;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataHygieneTest extends TestCase
{
    use BuildsNetwork, RefreshDatabase;

    public function test_monitoring_rows_need_existing_parents(): void
    {
        [, $account] = $this->owner();
        [$site] = $this->network($account);

        $this->expectException(QueryException::class);
        DB::table('scan_results')->insert([
            'account_id' => $account->id,
            'site_id' => $site->id,
            'mikrotik_device_id' => 999999,
            'scan_type' => 'field_scan',
            'scan_status' => 'success',
            'started_at' => now(),
        ]);
    }

    public function test_lists_are_paginated(): void
    {
        config(['monitoring.per_page' => 2]);
        [$user, $account] = $this->owner();
        [, $device] = $this->network($account);

        foreach (range(1, 3) as $i) {
            $scan = $this->scan($device);
            $this->accessPoint($device, "AA:BB:CC:00:00:0{$i}", "AP {$i}");
            Event::log($account->id, $device->site_id, 'test', 'warning', "Event {$i}", 'Message')->update(['is_alert' => true]);
            FaultDetection::create([
                'account_id' => $account->id, 'site_id' => $device->site_id, 'mikrotik_device_id' => $device->id,
                'scan_result_id' => $scan->id, 'fault_type' => 'chain_break', 'severity' => 'critical',
            ]);
        }

        $this->actingAs($user);
        foreach ([
            'scans.index' => 'scanResults',
            'activity.index' => 'events',
            'faults.index' => 'faultDetections',
            'alerts.index' => 'alerts',
            'access-points.index' => 'accessPoints',
            'reports.access-points' => 'accessPoints',
            'reports.scans' => 'scanResults',
            'reports.faults' => 'faultDetections',
        ] as $route => $key) {
            $this->get(route($route))->assertOk()
                ->assertViewHas($key, fn ($items) => $items->count() === 2 && $items->total() === 3);
            $this->get(route($route, ['page' => 2]))->assertOk()
                ->assertViewHas($key, fn ($items) => $items->count() === 1);
        }

        foreach (['sites.index', 'chains.index', 'reports.site-health', 'reports.chain-maps'] as $route) {
            $this->get(route($route))->assertOk();
        }

        $this->get(route('alerts.index'))->assertViewHas('alertStats', fn ($stats) => $stats['warning'] === 3);
    }

    public function test_pruning_removes_old_history_and_keeps_what_is_needed(): void
    {
        [, $account] = $this->owner();
        [, $device] = $this->network($account);
        $ids = ['account_id' => $account->id, 'site_id' => $device->site_id, 'mikrotik_device_id' => $device->id];

        $this->travelTo(now()->subDays(200));
        $old = $this->scan($device, ['AA:BB:CC:00:00:01']);
        $withOpenFault = $this->scan($device);
        $oldEvent = Event::log($account->id, $device->site_id, 'test', 'info', 'Old', 'Old');
        $closed = FaultDetection::create($ids + ['scan_result_id' => $old->id, 'fault_type' => 'chain_break', 'severity' => 'critical', 'status' => 'resolved']);
        FaultDetection::create($ids + ['scan_result_id' => $withOpenFault->id, 'fault_type' => 'chain_break', 'severity' => 'critical', 'status' => 'open']);
        $latest = $this->scan($device);
        $this->travelBack();

        $this->artisan('macho:prune-monitoring-data')->assertSuccessful();

        $this->assertDatabaseMissing('scan_results', ['id' => $old->id]);
        $this->assertDatabaseCount('detected_devices', 0);
        $this->assertDatabaseHas('scan_results', ['id' => $withOpenFault->id]);
        $this->assertDatabaseHas('scan_results', ['id' => $latest->id]);
        $this->assertDatabaseMissing('events', ['id' => $oldEvent->id]);
        $this->assertDatabaseHas('fault_detections', ['id' => $closed->id, 'scan_result_id' => null]);

        $scheduled = collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'macho:prune-monitoring-data'));
        $this->assertTrue($scheduled);
    }

    public function test_csv_exports_neutralize_formulas(): void
    {
        [$user, $account] = $this->owner();
        [, $device] = $this->network($account);
        $this->accessPoint($device, 'AA:BB:CC:00:00:01', '=HYPERLINK("http://x")');

        $csv = $this->actingAs($user)->get(route('reports.access-points.csv'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);

        foreach (['=1+1', '+1', '-1', '@SUM(A1)', "\t=1", "\r1", '  =1'] as $value) {
            $this->assertSame("'".$value, CsvCell::sanitize($value));
        }
        $this->assertSame('Plain', CsvCell::sanitize('Plain'));
        $this->assertSame(-5, CsvCell::sanitize(-5));
        $this->assertNull(CsvCell::sanitize(null));
    }

    public function test_customers_do_not_see_deployment_details(): void
    {
        config(['app.url' => 'http://127.0.0.1:8080']);
        [$user, $account] = $this->owner();
        [$site] = $this->network($account);

        $this->actingAs($user)->get(route('sites.show', $site))->assertOk()
            ->assertDontSee('Public HTTPS deployment readiness')
            ->assertDontSee('APP_ENV')
            ->assertDontSee('APP_DEBUG')
            ->assertDontSee('APP_URL')
            ->assertDontSee('php artisan');

        $this->get(route('scanner-readiness.index'))->assertOk()
            ->assertDontSee('PYTHON_BINARY')
            ->assertDontSee('MIKROTIK_SCANNER_MODE')
            ->assertDontSee('mikrotik_scanner.py')
            ->assertDontSee('artisan');
    }
}
