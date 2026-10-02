<?php

namespace Tests\Unit;

use App\Models\MikrotikDevice;
use App\Services\FreeScanService;
use App\Services\ScannerReadinessService;
use PHPUnit\Framework\TestCase;

class Sprint49EvidenceContractTest extends TestCase
{
    public function test_mock_scan_is_deterministic_and_uses_evidence_contract(): void
    {
        $device = new MikrotikDevice();
        $device->id = 7;
        $service = new FreeScanService();

        $first = $service->mockScanData($device);
        $second = $service->mockScanData($device);

        $this->assertSame($first, $second);
        $this->assertSame(1, $first['evidence_schema_version']);
        $this->assertSame('collected', $first['source_status']['bridge_hosts']['status']);
        $this->assertSame(8, $first['source_status']['bridge_hosts']['row_count']);
        $this->assertSame('collected', $first['source_status']['hotspot_active']['status']);
        $this->assertSame('collected', $first['source_status']['ppp_active']['status']);
        $this->assertSame('collected', $first['source_status']['ip_neighbors']['status']);
        $this->assertNotEmpty($first['evidence']);
        $this->assertNotEmpty($first['mac_evidence']);
    }

    public function test_command_safety_accepts_only_approved_read_only_print_paths(): void
    {
        $readiness = new ScannerReadinessService();

        $this->assertSame([], $readiness->commandSafetyFindings([
            'hotspot_active' => '/ip hotspot active print terse without-paging proplist=mac-address,address,server,login-by',
            'ppp_active' => '/ppp active print terse without-paging proplist=caller-id,address,service',
            'ip_neighbors' => '/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running',
        ]));
    }

    public function test_command_safety_accepts_every_current_core_command(): void
    {
        $readiness = new ScannerReadinessService();

        $this->assertSame([], $readiness->commandSafetyFindings(
            ScannerReadinessService::ALLOWED_COMMANDS
        ));
    }

    public function test_command_safety_rejects_writes_sensitive_tables_and_heavy_tools(): void
    {
        $readiness = new ScannerReadinessService();
        $findings = $readiness->commandSafetyFindings([
            'disconnect' => '/ip hotspot active remove 0',
            'ppp_secrets' => '/ppp secret print terse',
            'firewall' => '/ip firewall filter add chain=input action=accept',
            'torch' => '/tool torch interface=ether1',
            'router_file' => '/ip neighbor print file=neighbors',
            'unbounded' => '/ip neighbor print follow',
            'reboot' => '/system reboot',
        ]);

        $this->assertNotEmpty($findings);
        $this->assertTrue(collect($findings)->contains(fn (string $finding) => str_contains($finding, 'disconnect')));
        $this->assertTrue(collect($findings)->contains(fn (string $finding) => str_contains($finding, 'ppp_secrets')));
        $this->assertTrue(collect($findings)->contains(fn (string $finding) => str_contains($finding, 'torch')));
        $this->assertTrue(collect($findings)->contains(fn (string $finding) => str_contains($finding, 'router_file')));
        $this->assertTrue(collect($findings)->contains(fn (string $finding) => str_contains($finding, 'unbounded')));
    }

    public function test_command_safety_rejects_chains_abbreviations_scripts_and_trailing_syntax(): void
    {
        $readiness = new ScannerReadinessService();
        $commands = [
            'reported_firewall_bypass' => '/ip neighbor print terse; /ip firewall filter a chain=input action=accept',
            'reported_reboot_bypass' => '/ip neighbor print terse ; /system reb',
            'tight_semicolon' => '/ip arp print terse;/system reboot',
            'newline' => "/ip arp print terse\n/system reboot",
            'crlf' => "/ip arp print terse\r\n/system reboot",
            'substitution' => '/ip arp print terse [/system reboot]',
            'script_block' => '/ip arp print terse { /system reboot }',
            'abbreviated_print_p' => '/ip arp p terse',
            'abbreviated_print_pr' => '/ip arp pr terse',
            'trailing_garbage' => '/ip arp print terse trailing-garbage',
            'extra_whitespace' => '/ip arp print terse  ',
        ];
        $findings = $readiness->commandSafetyFindings($commands);

        $this->assertCount(count($commands), $findings);

        foreach (array_keys($commands) as $key) {
            $this->assertTrue(collect($findings)->contains(
                fn (string $finding) => str_starts_with($finding, $key . ':')
            ));
        }
    }
}
