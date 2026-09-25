# Scanner Evidence Contract

Sprint 49 introduces evidence metadata without changing device classification.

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

Future HotSpot, PPP Active and IP Neighbor sources use the optional-command path. Sprint 49 does not configure or execute those commands. They are reported as `not_collected`.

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

The allow-list currently prepares these future optional read-only menus without enabling them:

- `/ip hotspot active`
- `/ip hotspot host`
- `/ip hotspot ip-binding`
- `/ppp active`
- `/ip neighbor`

## Privacy and sanitization

Optional evidence uses an explicit safe-field projection. Arbitrary RouterOS fields are not copied into persisted scan JSON. Passwords, secrets, tokens, credentials and private keys are never approved evidence fields.

Laravel applies a second field allow-list before evidence enters `ScanResult.raw_summary_json`. Error text is redacted, and invalid scanner JSON is not returned as raw diagnostic output.

## Backward compatibility

The contract is additive JSON and requires no database migration. Existing detected-device rendering, rescoring, observations, push snapshots and old scan records continue to use their previous fields. Missing optional evidence has no effect on classification.

Sprint 49 does not apply HotSpot or PPP penalties, neighbor bonuses, new device roles or score changes.
