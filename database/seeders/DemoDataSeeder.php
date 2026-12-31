<?php

namespace Database\Seeders;

use App\Models\AccessPoint;
use App\Models\Account;
use App\Models\Chain;
use App\Models\ChainNode;
use App\Models\DetectedDevice;
use App\Models\Event;
use App\Models\FaultDetection;
use App\Models\GatewayHealth;
use App\Models\MikrotikDevice;
use App\Models\Plan;
use App\Models\ScanResult;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoDataSeeder extends Seeder
{
    public const DEMO_EMAIL = 'demo@macho.test';
    public const DEMO_COMPANY = 'Makarios Fastnet Demo';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Refusing to seed demo data in production.');
        }

        $this->call(PlanSeeder::class);

        $account = $this->account();

        app(TenantContext::class)->runAs($account, fn () => $this->seedAccount($account));
    }

    private function seedAccount(Account $account): void
    {
        $owner = $this->owner($account);
        $account->update(['owner_user_id' => $owner->id]);

        $plan = Plan::where('slug', 'pro_isp')->first()
            ?: Plan::where('slug', 'growth')->first()
            ?: Plan::active()->first();

        if ($plan) {
            Subscription::updateOrCreate(
                ['account_id' => $account->id, 'status' => 'active'],
                [
                    'plan_id' => $plan->id,
                    'starts_at' => now()->subDays(10),
                    'renews_at' => now()->addMonth(),
                    'ends_at' => null,
                    'payment_provider' => 'demo',
                    'payment_reference' => 'demo-showcase',
                ]
            );
        }

        [$mainSite, $mainGateway] = $this->siteAndGateway(
            $account,
            'Kiwanga Market Zone',
            'Kiwanga Market, Main Road',
            'Kiwanga Core MikroTik',
            '10.42.0.1'
        );

        [$ridgeSite, $ridgeGateway] = $this->siteAndGateway(
            $account,
            'Buwambo Ridge',
            'Buwambo Ridge Tower',
            'Buwambo Edge MikroTik',
            '10.42.10.1'
        );

        $mainAps = [
            $this->accessPoint($account, $mainSite, $mainGateway, 'Kiwanga Market AP 1', 'C0:25:E9:10:11:01', 'TP-Link', 'Market entrance pole', 'online'),
            $this->accessPoint($account, $mainSite, $mainGateway, 'Kiwanga Market AP 2', 'C0:25:E9:10:11:02', 'TP-Link', 'Produce lane pole', 'online'),
            $this->accessPoint($account, $mainSite, $mainGateway, 'Kiwanga Clinic AP', 'C0:25:E9:10:11:03', 'TP-Link', 'Clinic rooftop', 'missing'),
            $this->accessPoint($account, $mainSite, $mainGateway, 'Kiwanga School AP', '58:D9:D5:20:21:04', 'Tenda', 'School block mast', 'missing'),
        ];

        $ridgeAps = [
            $this->accessPoint($account, $ridgeSite, $ridgeGateway, 'Buwambo Ridge AP 1', '58:D9:D5:20:21:05', 'Tenda', 'Ridge tower sector A', 'online'),
            $this->accessPoint($account, $ridgeSite, $ridgeGateway, 'Buwambo Valley AP', '58:D9:D5:20:21:06', 'Tenda', 'Valley relay pole', 'online'),
        ];

        $mainScan = $this->scan($account, $mainSite, $mainGateway, 'scheduled_scan', 'success', 8400, 'Demo scheduled scan - Kiwanga');
        $ridgeScan = $this->scan($account, $ridgeSite, $ridgeGateway, 'scheduled_scan', 'success', 6200, 'Demo scheduled scan - Buwambo');

        $this->gatewayHealth($account, $mainSite, $mainGateway, $mainScan, 42, 61, 'Makarios-Kiwanga-Core');
        $this->gatewayHealth($account, $ridgeSite, $ridgeGateway, $ridgeScan, 23, 48, 'Makarios-Buwambo-Edge');

        foreach ($mainAps as $index => $ap) {
            $this->detectedDevice($account, $mainSite, $mainGateway, $mainScan, $ap, 94 - ($index * 5), $ap->status === 'missing');
        }

        foreach ($ridgeAps as $index => $ap) {
            $this->detectedDevice($account, $ridgeSite, $ridgeGateway, $ridgeScan, $ap, 91 - ($index * 4), false);
        }

        $this->clientDevice($account, $mainSite, $mainGateway, $mainScan, '3C:2E:FF:91:10:01', 'Apple', '192.168.42.101', 'customer-phone-101');
        $this->clientDevice($account, $mainSite, $mainGateway, $mainScan, '7A:1B:44:80:10:02', 'Samsung', '192.168.42.118', 'shop-tablet');

        $mainChain = $this->chain($account, $mainSite, $mainGateway, 'Market Road Chain', 'Core gateway to market, clinic, and school APs.', 1);
        $ridgeChain = $this->chain($account, $ridgeSite, $ridgeGateway, 'Ridge Relay Chain', 'Ridge tower to valley AP.', 2);

        $this->chainNodes($account, $mainSite, $mainChain, $mainAps);
        $this->chainNodes($account, $ridgeSite, $ridgeChain, $ridgeAps);

        $this->healthyFault($account, $ridgeSite, $ridgeGateway, $ridgeScan, $ridgeChain);
        $fault = $this->chainBreakFault($account, $mainSite, $mainGateway, $mainScan, $mainChain, $mainAps);

        $this->events($account, $mainSite, $mainGateway, $mainScan, $fault);
        $this->events($account, $ridgeSite, $ridgeGateway, $ridgeScan, null);

        $this->command?->info('Demo account ready: ' . self::DEMO_EMAIL . ' / password');
    }

    private function account(): Account
    {
        return Account::updateOrCreate(
            ['company_name' => self::DEMO_COMPANY],
            [
                'country' => 'Uganda',
                'city' => 'Kampala',
                'phone' => '+256 700 000 000',
                'email' => self::DEMO_EMAIL,
                'status' => 'trial',
            ]
        );
    }

    private function owner(Account $account): User
    {
        $owner = User::updateOrCreate(
            ['email' => self::DEMO_EMAIL],
            [
                'account_id' => $account->id,
                'name' => 'Demo Owner',
                'password' => Hash::make('password'),
                'role' => 'owner',
            ]
        );

        $owner->forceFill(['email_verified_at' => $owner->email_verified_at ?? now()])->save();

        return $owner;
    }

    private function siteAndGateway(Account $account, string $siteName, string $location, string $gatewayName, string $host): array
    {
        $site = Site::updateOrCreate(
            ['account_id' => $account->id, 'name' => $siteName],
            [
                'location' => $location,
                'description' => 'Demo site for MVP showcase.',
                'status' => 'active',
            ]
        );

        $gateway = MikrotikDevice::updateOrCreate(
            ['account_id' => $account->id, 'site_id' => $site->id, 'name' => $gatewayName],
            [
                'host' => $host,
                'ssh_port' => 22,
                'username' => 'demo-readonly',
                'encrypted_password' => 'demo-password',
                'connection_type' => 'ssh',
                'routeros_version' => '7.15.2',
                'board_name' => 'RB4011iGS+',
                'router_identity' => $gatewayName,
                'gateway_mac' => $this->gatewayMac($host),
                'status' => 'online',
                'last_seen_at' => now()->subMinutes(8),
                'last_scan_at' => now()->subMinutes(10),
                'monitoring_enabled' => true,
                'scan_interval_minutes' => 60,
                'last_scheduled_scan_at' => now()->subMinutes(10),
                'next_scheduled_scan_at' => now()->addMinutes(50),
            ]
        );

        return [$site, $gateway];
    }

    private function gatewayMac(string $host): string
    {
        $last = str_pad(dechex((int) str($host)->afterLast('.')->toString()), 2, '0', STR_PAD_LEFT);

        return strtoupper('AA:BB:CC:DD:EE:' . $last);
    }

    private function accessPoint(
        Account $account,
        Site $site,
        MikrotikDevice $gateway,
        string $name,
        string $mac,
        string $vendor,
        string $location,
        string $status
    ): AccessPoint {
        return AccessPoint::updateOrCreate(
            ['site_id' => $site->id, 'mac_address' => $mac],
            [
                'account_id' => $account->id,
                'mikrotik_device_id' => $gateway->id,
                'name' => $name,
                'vendor' => $vendor,
                'location' => $location,
                'notes' => 'Demo AP for showcase data.',
                'status' => $status,
                'confirmed' => true,
                'manually_added' => false,
                'first_seen_at' => now()->subDays(21),
                'last_seen_at' => $status === 'missing' ? now()->subHours(3) : now()->subMinutes(12),
            ]
        );
    }

    private function scan(Account $account, Site $site, MikrotikDevice $gateway, string $type, string $status, int $duration, string $label): ScanResult
    {
        return ScanResult::updateOrCreate(
            ['account_id' => $account->id, 'site_id' => $site->id, 'mikrotik_device_id' => $gateway->id, 'scan_type' => $type],
            [
                'scan_status' => $status,
                'started_at' => now()->subMinutes(12),
                'finished_at' => now()->subMinutes(11),
                'duration_ms' => $duration,
                'raw_summary_json' => [
                    'demo' => true,
                    'label' => $label,
                    'mode' => 'seeded',
                ],
                'error_message' => null,
            ]
        );
    }

    private function gatewayHealth(Account $account, Site $site, MikrotikDevice $gateway, ScanResult $scan, int $cpu, int $memory, string $identity): void
    {
        GatewayHealth::updateOrCreate(
            ['scan_result_id' => $scan->id],
            [
                'account_id' => $account->id,
                'site_id' => $site->id,
                'mikrotik_device_id' => $gateway->id,
                'status' => 'online',
                'cpu_usage_percent' => $cpu,
                'memory_total' => 1073741824,
                'memory_free' => (int) (1073741824 * ((100 - $memory) / 100)),
                'memory_used_percent' => $memory,
                'uptime' => '18d4h22m',
                'routeros_version' => '7.15.2',
                'board_name' => 'RB4011iGS+',
                'router_identity' => $identity,
                'dhcp_lease_count' => 38,
                'arp_count' => 67,
                'interface_count' => 11,
            ]
        );
    }

    private function detectedDevice(Account $account, Site $site, MikrotikDevice $gateway, ScanResult $scan, AccessPoint $ap, int $score, bool $missing): void
    {
        DetectedDevice::updateOrCreate(
            ['scan_result_id' => $scan->id, 'mac_address' => $ap->mac_address],
            [
                'account_id' => $account->id,
                'site_id' => $site->id,
                'mikrotik_device_id' => $gateway->id,
                'vendor' => $ap->vendor,
                'source_bridge' => ! $missing,
                'source_dhcp' => ! $missing,
                'source_arp' => ! $missing,
                'dhcp_ip' => $missing ? null : '192.168.42.' . (20 + $ap->id),
                'dhcp_hostname' => str($ap->name)->slug('-')->toString(),
                'arp_ip' => $missing ? null : '192.168.42.' . (20 + $ap->id),
                'confidence_score' => $score,
                'device_category' => 'likely_ap',
                'first_seen_at' => now()->subDays(21),
                'last_seen_at' => $missing ? now()->subHours(3) : now()->subMinutes(12),
                'ignored' => false,
            ]
        );
    }

    private function clientDevice(Account $account, Site $site, MikrotikDevice $gateway, ScanResult $scan, string $mac, string $vendor, string $ip, string $hostname): void
    {
        DetectedDevice::updateOrCreate(
            ['scan_result_id' => $scan->id, 'mac_address' => $mac],
            [
                'account_id' => $account->id,
                'site_id' => $site->id,
                'mikrotik_device_id' => $gateway->id,
                'vendor' => $vendor,
                'source_bridge' => true,
                'source_dhcp' => true,
                'source_arp' => true,
                'dhcp_ip' => $ip,
                'dhcp_hostname' => $hostname,
                'arp_ip' => $ip,
                'confidence_score' => 22,
                'device_category' => 'client_unknown',
                'first_seen_at' => now()->subDays(1),
                'last_seen_at' => now()->subMinutes(15),
                'ignored' => false,
            ]
        );
    }

    private function chain(Account $account, Site $site, MikrotikDevice $gateway, string $name, string $description, int $sortOrder): Chain
    {
        return Chain::updateOrCreate(
            ['account_id' => $account->id, 'site_id' => $site->id, 'name' => $name],
            [
                'mikrotik_device_id' => $gateway->id,
                'description' => $description,
                'sort_order' => $sortOrder,
                'status' => 'active',
            ]
        );
    }

    private function chainNodes(Account $account, Site $site, Chain $chain, array $aps): void
    {
        $parentId = null;
        foreach (array_values($aps) as $index => $ap) {
            $node = ChainNode::updateOrCreate(
                ['chain_id' => $chain->id, 'access_point_id' => $ap->id],
                [
                    'account_id' => $account->id,
                    'site_id' => $site->id,
                    'position' => $index + 1,
                    'parent_node_id' => $parentId,
                ]
            );

            $parentId = $node->id;
        }
    }

    private function healthyFault(Account $account, Site $site, MikrotikDevice $gateway, ScanResult $scan, Chain $chain): void
    {
        FaultDetection::updateOrCreate(
            ['account_id' => $account->id, 'scan_result_id' => $scan->id, 'chain_id' => $chain->id, 'fault_type' => 'healthy'],
            [
                'site_id' => $site->id,
                'mikrotik_device_id' => $gateway->id,
                'severity' => 'info',
                'last_working_ap_id' => null,
                'first_missing_ap_id' => null,
                'affected_ap_ids_json' => [],
                'suggested_action' => 'No action needed. This demo chain is healthy.',
                'confidence_score' => 96,
                'status' => 'resolved',
            ]
        );
    }

    private function chainBreakFault(Account $account, Site $site, MikrotikDevice $gateway, ScanResult $scan, Chain $chain, array $aps): FaultDetection
    {
        return FaultDetection::updateOrCreate(
            ['account_id' => $account->id, 'scan_result_id' => $scan->id, 'chain_id' => $chain->id, 'fault_type' => 'chain_break'],
            [
                'site_id' => $site->id,
                'mikrotik_device_id' => $gateway->id,
                'severity' => 'critical',
                'last_working_ap_id' => $aps[1]->id,
                'first_missing_ap_id' => $aps[2]->id,
                'affected_ap_ids_json' => [$aps[2]->id, $aps[3]->id],
                'suggested_action' => 'Check power, cable, or radio link at ' . $aps[2]->name . ' before visiting downstream APs.',
                'confidence_score' => 91,
                'status' => 'open',
            ]
        );
    }

    private function events(Account $account, Site $site, MikrotikDevice $gateway, ScanResult $scan, ?FaultDetection $fault): void
    {
        Event::updateOrCreate(
            ['account_id' => $account->id, 'site_id' => $site->id, 'event_type' => 'ap_scan_completed', 'related_type' => 'ScanResult', 'related_id' => $scan->id],
            [
                'mikrotik_device_id' => $gateway->id,
                'severity' => 'info',
                'is_alert' => false,
                'read_at' => now(),
                'title' => 'Demo AP scan completed',
                'message' => 'Demo scan data was generated for ' . $gateway->name . '.',
            ]
        );

        if ($fault) {
            Event::updateOrCreate(
                ['account_id' => $account->id, 'site_id' => $site->id, 'event_type' => 'fault_detected', 'related_type' => 'FaultDetection', 'related_id' => $fault->id],
                [
                    'mikrotik_device_id' => $gateway->id,
                    'severity' => 'critical',
                    'is_alert' => true,
                    'read_at' => null,
                    'title' => 'Demo fault detected',
                    'message' => 'Likely break point identified in the Market Road Chain.',
                ]
            );
        }
    }
}
