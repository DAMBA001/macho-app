<?php

namespace App\Services;

use App\Models\MikrotikDevice;

class RouterOsPushScriptGenerator
{
    public const TOKEN_PLACEHOLDER = 'TOKEN_PLACEHOLDER_ROTATE_TOKEN_TO_VIEW_ONCE';

    public function bundle(MikrotikDevice $device, ?string $oneTimeToken = null): array
    {
        return [
            'endpoint_url' => $this->endpointUrl($device),
            'basic_script' => $this->basicHeartbeatScript($device, $oneTimeToken),
            'full_script' => $this->fullSnapshotScript($device, $oneTimeToken),
            'scheduler_snippet' => $this->schedulerSnippet(),
            'token_placeholder' => self::TOKEN_PLACEHOLDER,
            'has_one_time_token' => $this->hasOneTimeToken($oneTimeToken),
        ];
    }

    public function endpointUrl(MikrotikDevice $device): string
    {
        return route('api.mikrotik.snapshots.store', $device);
    }

    public function basicHeartbeatScript(MikrotikDevice $device, ?string $oneTimeToken = null): string
    {
        $endpoint = $this->routerOsString($this->endpointUrl($device));
        $token = $this->routerOsString($this->tokenForScript($oneTimeToken));

        return $this->replaceTemplate(<<<'ROUTEROS'
# MACHO APP basic heartbeat push snapshot.
# Safe default: posts router identity/resource fields only.
# Manually review and paste this on the MikroTik. Laravel does not install it.
:local endpoint "{{ENDPOINT}}"
:local token "{{TOKEN}}"

:local jsonEscape do={
    :local value [:tostr $1]
    :local output ""
    :for i from=0 to=([:len $value] - 1) do={
        :local char [:pick $value $i ($i + 1)]
        :if ($char = "\\") do={
            :set output ($output . "\\\\")
        } else={
            :if ($char = "\"") do={
                :set output ($output . "\\\"")
            } else={
                :set output ($output . $char)
            }
        }
    }
    :return $output
}

:local identity [/system identity get name]
:local version [/system resource get version]
:local board [/system resource get board-name]
:local uptime [/system resource get uptime]
:local cpu [/system resource get cpu-load]
:local freeMemory [/system resource get free-memory]
:local totalMemory [/system resource get total-memory]

:local payload ("{\"identity\":\"" . [$jsonEscape $identity] . "\",\"routeros_version\":\"" . [$jsonEscape $version] . "\",\"model\":\"" . [$jsonEscape $board] . "\",\"uptime\":\"" . [$jsonEscape $uptime] . "\",\"cpu_load\":" . $cpu . ",\"free_memory\":" . $freeMemory . ",\"total_memory\":" . $totalMemory . ",\"interfaces\":[],\"bridge_hosts\":[],\"arp_entries\":[],\"dhcp_leases\":[],\"captured_at\":null}")

# The certificate authority that issued the endpoint certificate must be trusted on this router.
:if ([:pick $endpoint 0 8] != "https://") do={
    :error "MACHO APP push requires an HTTPS endpoint."
}
/tool fetch url=$endpoint check-certificate=yes http-method=post http-header-field=("Authorization: Bearer " . $token . ",Content-Type: application/json") http-data=$payload output=none
ROUTEROS, $endpoint, $token);
    }

    public function fullSnapshotScript(MikrotikDevice $device, ?string $oneTimeToken = null): string
    {
        $endpoint = $this->routerOsString($this->endpointUrl($device));
        $token = $this->routerOsString($this->tokenForScript($oneTimeToken));

        return $this->replaceTemplate(<<<'ROUTEROS'
# MACHO APP RouterOS v7 full snapshot script.
# Beta/manual-review: gathers read-only interface, bridge, ARP, and DHCP evidence.
# Field-test on one gateway before scheduling broadly. Laravel does not install it.
:local endpoint "{{ENDPOINT}}"
:local token "{{TOKEN}}"

:local jsonEscape do={
    :local value [:tostr $1]
    :local output ""
    :for i from=0 to=([:len $value] - 1) do={
        :local char [:pick $value $i ($i + 1)]
        :if ($char = "\\") do={
            :set output ($output . "\\\\")
        } else={
            :if ($char = "\"") do={
                :set output ($output . "\\\"")
            } else={
                :set output ($output . $char)
            }
        }
    }
    :return $output
}

:local identity [/system identity get name]
:local version [/system resource get version]
:local board [/system resource get board-name]
:local uptime [/system resource get uptime]
:local cpu [/system resource get cpu-load]
:local freeMemory [/system resource get free-memory]
:local totalMemory [/system resource get total-memory]

:local interfaces [:toarray ""]
:foreach item in=[/interface print as-value] do={
    :set ($interfaces->[:len $interfaces]) {"name"=($item->"name");"running"=($item->"running");"disabled"=($item->"disabled");"type"=($item->"type")}
}

:local bridgeHosts [:toarray ""]
:foreach item in=[/interface bridge host print as-value] do={
    :set ($bridgeHosts->[:len $bridgeHosts]) {"mac_address"=($item->"mac-address");"interface"=($item->"interface");"bridge"=($item->"bridge")}
}

:local arpEntries [:toarray ""]
:foreach item in=[/ip arp print as-value] do={
    :set ($arpEntries->[:len $arpEntries]) {"mac_address"=($item->"mac-address");"ip_address"=($item->"address");"interface"=($item->"interface")}
}

:local dhcpLeases [:toarray ""]
:foreach item in=[/ip dhcp-server lease print as-value] do={
    :set ($dhcpLeases->[:len $dhcpLeases]) {"mac_address"=($item->"mac-address");"ip_address"=($item->"address");"hostname"=($item->"host-name");"status"=($item->"status")}
}

:local interfacesJson [:serialize $interfaces to=json]
:local bridgeHostsJson [:serialize $bridgeHosts to=json]
:local arpEntriesJson [:serialize $arpEntries to=json]
:local dhcpLeasesJson [:serialize $dhcpLeases to=json]

:local payload ("{\"identity\":\"" . [$jsonEscape $identity] . "\",\"routeros_version\":\"" . [$jsonEscape $version] . "\",\"model\":\"" . [$jsonEscape $board] . "\",\"uptime\":\"" . [$jsonEscape $uptime] . "\",\"cpu_load\":" . $cpu . ",\"free_memory\":" . $freeMemory . ",\"total_memory\":" . $totalMemory . ",\"interfaces\":" . $interfacesJson . ",\"bridge_hosts\":" . $bridgeHostsJson . ",\"arp_entries\":" . $arpEntriesJson . ",\"dhcp_leases\":" . $dhcpLeasesJson . ",\"captured_at\":null}")

# The certificate authority that issued the endpoint certificate must be trusted on this router.
:if ([:pick $endpoint 0 8] != "https://") do={
    :error "MACHO APP push requires an HTTPS endpoint."
}
/tool fetch url=$endpoint check-certificate=yes http-method=post http-header-field=("Authorization: Bearer " . $token . ",Content-Type: application/json") http-data=$payload output=none
ROUTEROS, $endpoint, $token);
    }

    public function schedulerSnippet(string $scriptName = 'macho-push-snapshot', string $interval = '10m'): string
    {
        return '/system scheduler add name=macho-push-snapshot interval=' . $this->routerOsAtom($interval)
            . ' on-event="/system script run ' . $this->routerOsAtom($scriptName)
            . '" comment="Manual optional MACHO APP read-only push snapshot; recommended interval 5m to 15m"';
    }

    public function tokenForScript(?string $oneTimeToken = null): string
    {
        return $this->hasOneTimeToken($oneTimeToken) ? trim($oneTimeToken) : self::TOKEN_PLACEHOLDER;
    }

    private function hasOneTimeToken(?string $oneTimeToken): bool
    {
        return is_string($oneTimeToken) && trim($oneTimeToken) !== '';
    }

    private function replaceTemplate(string $template, string $endpoint, string $token): string
    {
        return str_replace(
            ['{{ENDPOINT}}', '{{TOKEN}}'],
            [$endpoint, $token],
            trim($template)
        );
    }

    private function routerOsString(string $value): string
    {
        return str_replace(
            ["\\", '"', '$', '?', "\r", "\n"],
            ["\\\\", '\"', '\\$', '\\?', '', ''],
            $value
        );
    }

    private function routerOsAtom(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_.-]/', '', $value) ?: 'macho-push-snapshot';
    }
}
