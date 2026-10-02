# MAC Manufacturer Registry

Sprint 51 adds an offline manufacturer-evidence resolver. It is separate from the legacy vendor lookup used by device classification and does not change AP scores or roles.

## Supported IEEE registries

The importer supports official IEEE CSV layouts for:

- MA-L: 24-bit assignments
- MA-M: 28-bit assignments
- MA-S: 36-bit assignments
- legacy IAB: 36-bit assignments

CID is intentionally unsupported because it is not an EUI-48 or EUI-64 manufacturer allocation registry.

Only `Registry`, `Assignment` and `Organization Name` are retained. Organization postal addresses and all other CSV columns are discarded.

## Import process

Download the required CSVs manually from the official IEEE public registry and pass their local paths explicitly:

```text
php artisan macho:import-mac-registry --ma-l=/path/oui.csv --ma-m=/path/mam.csv --ma-s=/path/oui36.csv --iab=/path/iab.csv
```

The command never downloads data. Each successful import replaces the complete cache, so supply every registry that should remain available. The cache is written to `storage/app/macho/mac-manufacturer-registry.json` using a temporary file and atomic rename.

Malformed rows, wrong registry labels, invalid prefix lengths and conflicting duplicate assignments fail before replacement. A prior valid cache remains untouched. Identical duplicate assignments are deduplicated.

No production IEEE registry data is tracked in this repository. Until an administrator imports official data, globally administered MAC lookups report `registry_unavailable` and scans continue normally.

## Resolution rules

Lookup checks only three indexed prefix lengths in this order:

1. 36-bit MA-S or IAB
2. 28-bit MA-M
3. 24-bit MA-L

The most-specific assignment wins. The registry is never scanned linearly for each device.

Locally administered or randomized MACs remain valid device evidence but return `local` without IEEE attribution. Multicast/group MACs return `multicast`. Valid globally administered addresses without a match return `unresolved`. Malformed values return `invalid` and are not added to MAC-keyed evidence indexes.

## Evidence boundaries

Manufacturer lookup uses the normalized union of MACs already observed through bridge, ARP, DHCP, HotSpot, PPPoE and IP Neighbor evidence. It does not create DetectedDevice records.

Manufacturer identity, neighbor capabilities and subscriber association can conflict. Sprint 51 preserves those independent evidence structures and does not resolve ownership or role. Missing registry data and missing neighbor data are neutral.
