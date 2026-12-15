<?php

namespace App\Services;

class DeviceIdentityService
{
    public function __construct(private ?MacManufacturerRegistryService $manufacturers = null)
    {
        $this->manufacturers ??= new MacManufacturerRegistryService;
    }

    /**
     * @param array<string,mixed> $device
     * @param array<string,mixed> $subscriberEvidence
     * @param array<string,mixed> $neighborEvidence
     * @param array<string,mixed> $manufacturerEvidence
     * @return array{device_type:string,network_role:string,ownership_confidence:string,identification_confidence:string,signals:array<int,string>}
     */
    public function identify(array $device, array $subscriberEvidence = [], array $neighborEvidence = [], array $manufacturerEvidence = []): array
    {
        $signals = [];
        $hostname = strtolower(trim((string) ($device['dhcp_hostname'] ?? '')));
        $vendor = trim((string) ($device['vendor'] ?? ''));
        $manufacturer = $this->manufacturerName($manufacturerEvidence);
        $neighbor = $this->neighborProfile($neighborEvidence);
        $isGateway = (bool) ($device['is_gateway'] ?? false);
        $category = (string) ($device['device_category'] ?? 'unknown');
        $hasSubscriber = $this->hasSubscriberAssociation($subscriberEvidence);

        if ($isGateway || $category === 'router' || $category === 'gateway') {
            $signals[] = 'Gateway/router classification or gateway MAC match.';
            if ($neighbor['platform_mikrotik']) {
                $signals[] = 'Neighbor/platform evidence indicates MikroTik RouterOS.';
            }
            return [
                'device_type' => $neighbor['platform_mikrotik'] ? 'mikrotik_router' : 'router',
                'network_role' => 'gateway',
                'ownership_confidence' => 'isp_owned_candidate',
                'identification_confidence' => 'high',
                'signals' => $signals,
            ];
        }

        $clientLike = $this->isClientLike($hostname, $vendor);
        $apLikeHostname = preg_match('/(^|[-_.])(ap|cpe|ubnt|radio|tower|ew\d+|eap|wap|omada)([-_.]|$)|nanostation|litebeam|powerbeam|airgrid|airmax|rocket|sector/i', $hostname) === 1;
        $routerLikeHostname = preg_match('/router|gateway|mikrotik|rb\d|gw[-_.]/i', $hostname) === 1;
        $networkVendor = $this->isNetworkVendor($vendor) || $this->isNetworkManufacturer($manufacturer);
        $neighborNetwork = $neighbor['network_device'];
        $osClue = $this->osClue($hostname);
        $interfaceClue = $this->interfaceClue((string) ($device['bridge_interface'] ?? ''));

        if ($clientLike && ! $apLikeHostname && ! $routerLikeHostname && ! $neighborNetwork) {
            $signals[] = $hostname !== '' ? 'Hostname/vendor resembles an endpoint client.' : 'Vendor resembles an endpoint client.';
            if ($osClue !== null) $signals[] = $osClue;
            return [
                'device_type' => 'client_device',
                'network_role' => 'endpoint_client',
                'ownership_confidence' => $hasSubscriber ? 'subscriber_associated' : 'unknown',
                'identification_confidence' => $hostname !== '' ? 'medium' : 'low',
                'signals' => $this->withSubscriberSignal($signals, $hasSubscriber),
            ];
        }

        if ($routerLikeHostname || $neighbor['platform_mikrotik']) {
            $signals[] = $routerLikeHostname ? 'Hostname resembles router/gateway equipment.' : 'Neighbor evidence indicates MikroTik/RouterOS.';
            if ($networkVendor) {
                $signals[] = 'Manufacturer/vendor indicates network equipment.';
            }
            return [
                'device_type' => $neighbor['platform_mikrotik'] ? 'mikrotik_router' : 'router',
                'network_role' => $hasSubscriber ? 'subscriber_associated_network_device' : 'isp_infrastructure_candidate',
                'ownership_confidence' => $hasSubscriber ? 'subscriber_associated' : 'unknown',
                'identification_confidence' => ($routerLikeHostname && $neighbor['platform_mikrotik']) ? 'high' : 'medium',
                'signals' => $this->withSubscriberSignal($signals, $hasSubscriber),
            ];
        }

        if ($apLikeHostname || (($category === 'likely_ap' || $category === 'possible_ap') && ($networkVendor || $neighborNetwork))) {
            if ($apLikeHostname) {
                $signals[] = 'Hostname resembles AP/CPE/radio equipment.';
            }
            if ($networkVendor) {
                $signals[] = 'Manufacturer/vendor indicates network equipment.';
            }
            if ($neighborNetwork) {
                $signals[] = 'Neighbor discovery indicates network-device capabilities.';
            }
            if ($interfaceClue !== null) $signals[] = $interfaceClue;
            $type = preg_match('/cpe|radio|nanostation|litebeam|powerbeam|airgrid|airmax|rocket|sector/i', $hostname) === 1 ? 'cpe_radio' : 'access_point_candidate';
            return [
                'device_type' => $type,
                'network_role' => $hasSubscriber ? 'subscriber_associated_network_device' : 'isp_infrastructure_candidate',
                'ownership_confidence' => $hasSubscriber ? 'subscriber_associated' : 'unknown',
                'identification_confidence' => $apLikeHostname && $networkVendor ? 'high' : 'medium',
                'signals' => $this->withSubscriberSignal($signals, $hasSubscriber),
            ];
        }

        if ($neighborNetwork || $networkVendor) {
            if ($networkVendor) {
                $signals[] = 'Manufacturer/vendor indicates network equipment.';
            }
            if ($neighborNetwork) {
                $signals[] = 'Neighbor discovery indicates network-device capabilities.';
            }
            return [
                'device_type' => 'unknown_network_device',
                'network_role' => $hasSubscriber ? 'subscriber_associated_network_device' : 'unknown_network_device',
                'ownership_confidence' => $hasSubscriber ? 'subscriber_associated' : 'unknown',
                'identification_confidence' => 'low',
                'signals' => $this->withSubscriberSignal($signals, $hasSubscriber),
            ];
        }

        if ($hasSubscriber) {
            $signals[] = 'Subscriber evidence exists, but device type is not proven.';
            return [
                'device_type' => 'unknown',
                'network_role' => 'subscriber_associated_unknown',
                'ownership_confidence' => 'subscriber_associated',
                'identification_confidence' => 'low',
                'signals' => $signals,
            ];
        }

        return [
            'device_type' => 'unknown',
            'network_role' => 'unknown',
            'ownership_confidence' => 'unknown',
            'identification_confidence' => 'unknown',
            'signals' => ['Insufficient evidence to identify device type or ownership.'],
        ];
    }

    private function manufacturerName(array $manufacturerEvidence): ?string
    {
        if (($manufacturerEvidence['status'] ?? null) !== 'matched') {
            return null;
        }
        $name = trim((string) ($manufacturerEvidence['organization'] ?? ''));
        return $name !== '' ? $name : null;
    }

    private function neighborProfile(array $neighborEvidence): array
    {
        $platformIdentity = strtolower(implode(' ', array_merge(
            $this->stringList($neighborEvidence['platforms'] ?? []),
            $this->stringList($neighborEvidence['identities'] ?? [])
        )));
        $caps = strtolower(implode(' ', array_merge(
            $this->stringList($neighborEvidence['system_caps'] ?? []),
            $this->stringList($neighborEvidence['system_caps_enabled'] ?? [])
        )));
        $hasDiscovery = $this->stringList($neighborEvidence['discovered_by'] ?? []) !== [];
        $platformMikrotik = preg_match('/mikrotik|routeros/i', $platformIdentity) === 1;
        $networkTerms = preg_match('/routeros|mikrotik|router|switch|wireless|access[ -]?point|ubiquiti|tenda|tp[ -]?link|cambium|cisco|aruba|ruckus|ruijie|netgear/i', $platformIdentity) === 1;
        $capsNetwork = $hasDiscovery && preg_match('/router|bridge|switch|wlan|access[ -]?point/i', $caps) === 1;
        $boardNetwork = $hasDiscovery && $this->stringList($neighborEvidence['boards'] ?? []) !== [];

        return [
            'platform_mikrotik' => $platformMikrotik,
            'network_device' => $networkTerms || $capsNetwork || $boardNetwork,
        ];
    }

    private function hasSubscriberAssociation(array $subscriberEvidence): bool
    {
        if (($subscriberEvidence['hotspot_active'] ?? false) === true) return true;
        if (($subscriberEvidence['hotspot_host'] ?? false) === true) return true;
        if (($subscriberEvidence['pppoe_active'] ?? false) === true) return true;
        foreach ((array) ($subscriberEvidence['hotspot_ip_binding_types'] ?? []) as $type) {
            $t = strtolower(trim((string) $type));
            if (in_array($t, ['regular', 'blocked', 'bypassed'], true)) {
                // bypassed is neutral in scoring but still a HotSpot association signal; keep ownership cautious
                return $t !== 'bypassed';
            }
        }
        return false;
    }

    private function isClientLike(string $hostname, string $vendor): bool
    {
        if (preg_match('/phone|iphone|android|laptop|notebook|tablet|printer|samsung|macbook|galaxy|infinix|tecno|itel|spark|redmi|huawei|oppo|vivo|xiaomi|hot[-_. ]?\d/i', $hostname) === 1) {
            return true;
        }
        return in_array($vendor, ['Apple', 'Samsung'], true);
    }

    private function isNetworkVendor(string $vendor): bool
    {
        return in_array($vendor, ['TP-Link', 'Tenda', 'Ubiquiti', 'MikroTik'], true);
    }

    private function isNetworkManufacturer(?string $organization): bool
    {
        if ($organization === null) return false;
        return preg_match('/mikrotik|ubiquiti|\bubnt\b|cambium|cisco|tp[ -]?link|tenda|d[ -]?link|ruijie|aruba|ruckus|grandstream|netgear|huawei|\bzte\b/i', $organization) === 1;
    }

    private function withSubscriberSignal(array $signals, bool $hasSubscriber): array
    {
        if ($hasSubscriber) {
            $signals[] = 'Subscriber association evidence present; ownership not proven as ISP infrastructure.';
        }
        return $signals;
    }

    private function osClue(string $hostname): ?string
    {
        if (preg_match('/android|iphone|ipad|ios|galaxy|tecno|infinix|itel|redmi|huawei|oppo|vivo|xiaomi/i', $hostname) === 1) return 'Hostname suggests a mobile OS/device family.';
        if (preg_match('/windows|win10|win11|macbook|imac|laptop|notebook|desktop|pc-/i', $hostname) === 1) return 'Hostname suggests a desktop/laptop OS.';
        return null;
    }

    private function interfaceClue(string $bridgeInterface): ?string
    {
        $iface = strtolower(trim($bridgeInterface));
        if ($iface === '') return null;
        if (str_starts_with($iface, 'wlan') || str_starts_with($iface, 'wifi')) return 'Bridge interface suggests wireless attachment.';
        if (str_starts_with($iface, 'ether') || str_starts_with($iface, 'sfp')) return 'Bridge interface suggests wired attachment.';
        return null;
    }

    private function stringList(mixed $values): array
    {
        if (! is_array($values)) return [];
        return array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $values), fn (string $v) => $v !== ''));
    }
}
