# Scanner Evidence Contract

Sprint 49 introduced evidence metadata and command safety. Sprint 50 enabled passive HotSpot and PPP Active evidence. Sprint 51 enabled passive IP Neighbor evidence and separate manufacturer metadata. Sprint 52 conservatively uses those normalized signals in pull-scan classification.

## Version

New scanner results include:

```json
{
  "evidence_schema_version": 1
}
```

Historical results without this field remain valid. Missing metadata means the evidence contract was not available for that scan; it must not be interpreted as an empty successful collection.

## Required and optional sources

The existing identity, resource, interface, bridge, bridge-host, IP-address, ARP and DHCP commands remain the core scanner sources.

Sprint 50 enables these exact optional read-only commands:

- `/ip hotspot active print terse without-paging proplist=mac-address,address,server,login-by`
- `/ip hotspot host print terse without-paging proplist=mac-address,address,to-address,server,bridge-port`
- `/ip hotspot ip-binding print terse without-paging proplist=mac-address,address,to-address,server,type,disabled`
- `/ppp active print terse without-paging proplist=caller-id,address,service`
- `/ip neighbor print terse without-paging proplist=mac-address,address,identity,interface,interface-name,platform,board,version,discovered-by,system-caps,system-caps-enabled,running`

All optional sources use the same bounded timeout, output limit, row limit and failure isolation.

`/ppp secret print` is not allowed. Active diagnostics such as Torch, IP Scan, MAC Scan, packet sniffing, bandwidth tests and wireless scans are also excluded.

## Source status

`source_status` describes collection state without duplicating evidence rows:

- `collected`: the source returned output successfully.
- `empty`: the source ran successfully and returned no rows.
- `unsupported`: RouterOS does not support the command or menu.
- `denied`: the scanner account cannot read the source.
- `timed_out`: the optional command exceeded its per-command limit.
- `error`: another bounded collection error occurred.
- `not_collected`: the source was not requested or configured.

Entries may contain a non-negative `row_count`, `duration_ms` and a short non-sensitive `error_category`. Raw exceptions and command output do not belong in `source_status`.

## Failure semantics

Core commands retain their existing required behavior. Optional commands execute sequentially and independently. An optional failure records its status and does not fail the complete scan.

Optional commands have a shorter per-command timeout and a bounded output size. The Laravel Symfony Process still has a 60-second global timeout for the complete Python scanner process.

## Read-only safety

Every configured scanner command must use an explicitly approved RouterOS menu followed by `print`. Mutation operations, router file output, continuous `follow`/`interval` output, scripts, provisioning, session disconnection and configuration changes are rejected.

The exact allow-list permits only the enabled canonical commands above.

Additional arguments, alternative field lists, abbreviations, command separators, scripts and trailing syntax are rejected. The same exact command is checked before network activity and immediately before Paramiko execution.

## Sprint 50 source semantics

HotSpot Active contains currently authenticated sessions. It is evidence only: an authenticated device may still be a router or CPE.

HotSpot Hosts contains endpoints known by the HotSpot service. A row does not prove payment or authentication, and absence does not imply infrastructure. Authentication state comes only from HotSpot Active.

HotSpot IP Binding preserves `regular`, `bypassed`, `blocked` or other safely returned binding types without assigning classification meaning. In particular, `bypassed` does not mean subscriber.

PPP Active is passive session evidence. `caller_id` is indexed as a MAC only when `service` is exactly `pppoe` (case-insensitive) and the value is a syntactically valid MAC. Other PPP services and malformed caller IDs remain safe contextual rows but do not become MAC evidence.

Missing, empty, unavailable, denied, timed-out or uncollected subscriber evidence is neutral. Absence never raises infrastructure confidence.

## Sprint 51 IP Neighbor semantics

IP Neighbor is positive evidence that a device advertises through MNDP, CDP or LLDP. It does not establish ISP ownership, subscriber ownership, device role or access-point status. Subscriber-owned routers and switches can appear in this table. Missing neighbor evidence is neutral.

The safe fields are `mac_address`, `address`, `identity`, `interface`, `interface_name`, `platform`, `board`, `version`, `discovered_by`, `system_caps`, `system_caps_enabled` and `running`. `software-id`, comments and arbitrary RouterOS fields are excluded.

`neighbor_evidence` is a separate MAC-keyed index. Duplicate advertisements are merged into deterministic value lists so conflicting identities or interfaces remain visible. It is not merged into subscriber `mac_evidence`.

## Privacy and sanitization

Optional evidence uses these explicit safe-field projections:

- `hotspot_active`: `mac_address`, `address`, `server`, `login_by`
- `hotspot_hosts`: `mac_address`, `address`, `to_address`, `server`, `bridge_port`
- `hotspot_ip_bindings`: `mac_address`, `address`, `to_address`, `server`, `type`, `disabled`
- `ppp_active`: `service`, `caller_id`, `address`

HotSpot usernames, PPP usernames, passwords, secrets, comments, credentials and arbitrary RouterOS fields are not persisted. `/ppp secret` is never collected.

Laravel applies a second field allow-list before evidence enters `ScanResult.raw_summary_json`. Error text is redacted, and invalid scanner JSON is not returned as raw diagnostic output.

Valid MACs are normalized to uppercase colon-separated form. Invalid values are omitted from physical MAC fields and never guessed from IP addresses.

## Normalized MAC evidence index

`mac_evidence` is a lightweight JSON index derived from safe evidence rows. Each valid MAC may record `hotspot_active`, `hotspot_host`, `hotspot_ip_binding_types` and `pppoe_active`. Sprint 52 consumes this index for pull-scan score suppression only. It is not used for topology or fault inference.

## Manufacturer evidence

`manufacturer_evidence` is produced by the offline IEEE registry resolver described in `MAC_MANUFACTURER_REGISTRY.md`. Manufacturer results remain separate from the legacy vendor field. Sprint 52 uses a matched, recognized network-equipment organization only as weak supporting context and never as role or ownership proof.

## Sprint 52 evidence-aware classification

Sprint 52 preserves the legacy score and the existing thresholds: 70 or more is `likely_ap`, 50-69 is `possible_ap`, and below 50 is `unknown`. Gateway and strong known-client rules run first and remain absolute. Evidence adjustments apply only to other pull-scan candidates.

Positive subscriber associations suppress AP confidence as follows:

- HotSpot Active: **-55**
- HotSpot Host: **-10**
- regular HotSpot IP binding: **-5**
- blocked HotSpot IP binding: **-20**
- bypassed HotSpot IP binding: **0** (neutral)
- PPPoE Active with a valid MAC caller ID: **-65**

Recognized signals may stack. Unknown binding types are neutral. A suppression can move a candidate below an AP threshold, but it does not force the device into `client`; a customer router or CPE remains plausible.

Absence is always neutral. `empty`, `unsupported`, `denied`, `timed_out`, `error` and `not_collected` source states never add AP or infrastructure points. No score is awarded merely because a MAC is missing from HotSpot or PPP evidence.

Strong network-device neighbor evidence adds **+10** only when the legacy classifier already produced at least 50 points or an equivalent AP/infrastructure signal. Strong evidence means a network-device platform or identity, or board/capability evidence accompanied by discovery metadata. A neighbor row alone cannot promote a weak unknown device.

A matched IEEE organization recognized conservatively as a network-equipment manufacturer adds **+5** under the same existing-candidate condition. Manufacturer alone cannot establish role. The +5 is omitted when the legacy OUI path already awarded the network-vendor bonus, preventing the same TP-Link, Tenda, Ubiquiti or MikroTik vendor fact from being counted twice.

Network-device and subscriber evidence may coexist. The classifier preserves both score reasons and emits an ownership-neutral conflict warning. A MikroTik/RouterOS neighbor with PPPoE association is therefore treated as plausible subscriber-associated network equipment, not automatically as ISP-owned equipment. Manufacturer likewise does not prove device role or ownership.

Every applied adjustment is recorded in `detection_reasons`. The bypassed-binding reason explicitly records a zero adjustment. Conflict context is recorded without usernames, secrets, comments, postal addresses, software IDs or arbitrary RouterOS fields.

`macho:rescore-scan` applies the same rules to persisted `mac_evidence`, `neighbor_evidence` and `manufacturer_evidence`. Historical payloads without those maps continue to use the legacy score. Rescoring never queries a router or IEEE service.

Sprint 52 does not add historical or repeated-observation weighting. `DeviceObservation` continues to record the current classification and reasons. The push snapshot classifier is unchanged, so pull scans are temporarily more evidence-aware than push monitoring; push parity remains future work.

## Backward compatibility

The contract remains additive JSON and requires no database migration. Existing detected-device rendering, observations, push snapshots and old scan records continue to use their previous fields. Missing optional evidence has no effect on classification, and no new role taxonomy is introduced.
