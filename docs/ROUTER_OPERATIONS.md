# Router operations and alerts

The router page at `/routers/{router}` shows the router's health and availability and offers day-to-day operations. Connecting a router is described in `docs/ROUTER_SETUP.md`.

## Health

CPU, memory and uptime come from `/system/resource/print`. Each status check stores the reading in the cache. The router page reuses it while it is fresh and otherwise reads it again from an online router.

## Reboot and time sync

Both need `routers.operate` and a managed router that is online. Each is a `RouterOperation` run by `RunRouterOperation` on the `network` queue.

- **Reboot** also needs `reconfirm`. It sends `/system/reboot` once. The job has one attempt and only claims an operation that has never started, so a reboot is never retried. A reboot that waited longer than `NETWORK_REBOOT_MAX_AGE` minutes is cancelled. The management user needs the `reboot` policy, which new managed setup commands grant.
- **Sync time** sets the router's time zone to the workspace time zone, sets its clock to the current time and turns on the NTP client. `NETWORK_NTP_SERVERS` is used only when the router has no NTP server.

Only one of these operations, a backup or a service configuration runs on a router at a time.

## Configuration backups

Users with `routers.manage` can create an on-demand backup of an online router in either mode. `GuardedRouterClient::exportConfiguration` runs a fixed `/export terse` through `/execute` with `as-string`. Callers cannot change that script.

RouterOS 7 leaves sensitive values out of a plain export. `RouterSecretRedactor` also removes password, key and token attributes, SNMP communities, script bodies, credentials in URLs and the connection's own credentials.

Backups are stored on the private disk named by `NETWORK_BACKUP_DISK` and recorded in `router_backups` with a SHA-256 checksum. The newest `NETWORK_BACKUP_KEEP` backups of each router are kept. Downloading needs `routers.manage` and `reconfirm`, and checks the checksum. Deleting a router removes its backup files.

## Log viewer

`/routers/{router}/logs` shows the newest `NETWORK_LOG_LIMIT` entries from `/log/print` to users with `routers.view`. Credentials in log lines are redacted.

## Availability history and alerts

`RecordRouterStatus` listens to `RouterWentOffline` and `RouterCameOnline` and stores each change in `router_status_events`. The router page lists recent changes and how long each state lasted. History older than `NETWORK_HISTORY_RETENTION_DAYS` is removed daily, keeping each router's latest change.

Users with `routers.manage` choose alert recipients at `/routers/alerts`. Recipients are active staff who can view routers, each with email, SMS or both. The choice is stored in `accounts.settings.network.alert_recipients`.

- Email goes through `PlatformMail`. SMS goes through `Messenger::send` with the `router_offline` or `router_online` event.
- The first time a router comes online after a setup is recorded without an alert.
- A router sends at most one outage alert within `NETWORK_ALERT_COOLDOWN` minutes. A recovery alert is sent only for an outage that was alerted. If an outage held back by the cooldown is still going on when the cooldown ends, the next status check sends its alert.
- Alerts are delivered by `SendRouterAlert` on the `messaging` queue.

## Outage compensation

`/routers/{router}/compensation` needs `routers.view` and `subscribers.change_expiry`. Staff select subscribers of the router, a number of minutes and a reason, and review who will be compensated. Applying needs `reconfirm` and calls `SubscriberService::compensate` once for each subscriber.

Only active subscribers with an expiry are compensated. Each run is an `outage_compensation` `RouterOperation` keyed by its preview token, so submitting the same preview again does not compensate anyone twice.

## Environment variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `NETWORK_REBOOT_MAX_AGE` | `10` | Minutes a queued reboot stays valid |
| `NETWORK_NTP_SERVERS` | `pool.ntp.org` | NTP servers added when the router has none |
| `NETWORK_HEALTH_CACHE_SECONDS` | `90` | Seconds a health reading stays fresh |
| `NETWORK_BACKUP_DISK` | `local` | Private filesystem disk for backups |
| `NETWORK_BACKUP_MAX_BYTES` | `1000000` | Largest export that is stored |
| `NETWORK_BACKUP_KEEP` | `20` | Backups kept per router |
| `NETWORK_LOG_LIMIT` | `200` | Log entries shown, at most 1000 |
| `NETWORK_ALERT_COOLDOWN` | `15` | Minutes between outage alerts for one router |
| `NETWORK_ALERT_MAX_RECIPIENTS` | `20` | Most alert recipients |
| `NETWORK_HISTORY_LIMIT` | `20` | History entries on the router page |
| `NETWORK_HISTORY_RETENTION_DAYS` | `180` | Days history is kept |
| `NETWORK_COMPENSATION_MAX_SUBSCRIBERS` | `500` | Most subscribers in one run |
| `NETWORK_COMPENSATION_MAX_MINUTES` | `44640` | Most minutes in one run |
| `NETWORK_COMPENSATION_PREVIEW_MINUTES` | `30` | Minutes a preview stays valid |

## Local development

`FakeRouterClient` answers the resource, clock, NTP, reboot, log and export commands, so every action can be tried without a router. Set `$export` on the fake to replace its configuration export.
