# Security review

This review covers tenant isolation, authorization, public routes, secrets, file handling, outbound requests, output escaping and dependencies. Each fix has a regression test in `tests/Feature/Security/`.

## Reviewed

| Area | What was checked |
| --- | --- |
| Tenant isolation | `BelongsToAccount` coverage, raw `DB::table` queries, every `TenantContext::acrossAccounts` call, related-ID validation rules, `User` lookups, and tenant context in jobs and listeners. |
| Authorization | Every route in `routes/modules/` and `routes/web.php`, `reconfirm` on sensitive actions, and download landing routes. |
| Public routes | Rate limits, token entropy, callback checks and exposed data on the captive portal, customer portal, router setup download, staff invitations, RADIUS bridge, payment and SMS callbacks, push snapshots and `/api/v1`. |
| Secrets | Hidden model attributes, logs, audit entries, CSV exports, API records and webhook payloads. |
| Files | Workspace logos, expense receipts, router backups and CSV imports. |
| Outbound requests | SSH router endpoints, the RouterOS API and RADIUS disconnects over the WireGuard tunnel, webhooks, and payment and SMS gateways. |
| Output escaping | Raw `{!! !!}` output in Blade views. The only use is the two-factor QR code, which is built from numeric path data. |
| Dependencies | `composer audit` and `npm audit` reported no known vulnerabilities. |

## Fixed

| Severity | Issue | Fix |
| --- | --- | --- |
| High | Other browser sessions stayed signed in after a password reset or change. | Reset deletes the user's stored sessions. A change deletes every other session and renews the current one. Each session also remembers a fingerprint of the password it was opened with, so an older session is signed out on any session driver. |
| High | When an operator approved the WireGuard tunnel range in `MIKROTIK_ALLOWED_NETWORKS`, any workspace could point SSH monitoring at the tunnel server or at another workspace's router. | Inside the tunnel range, SSH endpoints must be a tunnel address assigned to one of the same workspace's routers. The RouterOS API and RADIUS disconnects still use each router's stored tunnel address. |
| Medium | A staff member signed in to one workspace could be recorded as the actor of another workspace's audit entry, for example on that workspace's customer portal. | `DatabaseAuditLogger` records the signed-in user only when they belong to the entry's workspace. |
| Medium | The password check for deleting your own account had no attempt limit. | Five wrong passwords lock the check for 15 minutes (`security.account_deletion`). |
| Medium | Console pages could be framed by other sites. | Web responses now send `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin` unless the response sets its own (`security.headers`). |
| Low | `Integration.callback_key`, which is the only credential on SMS delivery reports, was serialized with the model. | The key is hidden from serialization and redacted in audit entries. Audit storage also redacts voucher codes and authorization values. |
| Low | After confirming a password for a router backup download, the browser stayed on the confirmation page. | `routers.backups.download` uses `reconfirm:routers.show`. `reconfirm` now carries matching route parameters to its landing route. |
| Low | A few reserved address ranges that webhooks block were still accepted as router endpoints. | `192.31.196.0/24`, `192.52.193.0/24`, `192.175.48.0/24` and `3fff::/20` are blocked. |

`ModuleRoutePermissionTest` fails when a route in `routes/modules/` has no `can:` permission middleware. `search.index` and `platform.*` are allowed because they check access themselves.

## Open

No known critical issue remains open.

| Severity | Issue | Reason it remains |
| --- | --- | --- |
| Medium | Short numeric voucher codes can be guessed. Six digits from the 8-digit alphabet give 262,144 codes, and captive voucher attempts are limited per IP only. | Raising the minimum length or the batch size ratio changes existing voucher behaviour and tests. Operators can raise `VOUCHERS_MIN_CODE_LENGTH`. |
| Medium | Staff with `payments.create` can record a manual payment of any amount and renew service with it, without reconfirmation. | This is a business rule for the payments module. Entries are audited. |
| Medium | Message bodies that contain subscriber passwords or voucher codes are stored in plain text. The console hides them from staff without permission. | Encrypting or clearing sent bodies needs a messaging change and a data migration. |
| Medium | The session cookie is not marked secure by default and session data is not encrypted. | Deployments should set `SESSION_SECURE_COOKIE=true` behind HTTPS. Changing the default would break plain HTTP setups. |
| Medium | The RADIUS bridge accepts calls from any address that knows its secret unless `RADIUS_BRIDGE_ALLOWED_IPS` is set. | Deployments should set the allow-list, as `docs/RADIUS.md` shows. |
| Low | `team.store` creates a verified user for any email address without proving ownership of it. | Existing tests and the team page rely on it. Staff invitations are the safer path. |
| Low | The password reset request reveals whether an email address has an account. | Login and registration are throttled, and registration reveals the same fact. |
| Low | Africa's Talking delivery reports are unsigned. The callback key in the URL protects them. | The provider offers no signature. A report can only change the delivery status of a sent message. |
| Low | The push snapshot endpoint shows whether a device ID exists before checking the token. | Existing tests expect 404 for unknown devices. |
| Low | Invoice and receipt PDFs, expense receipts, the hotspot login page and monitoring CSV reports download without reconfirmation. | These are routine single-record or monitoring downloads. Bulk subscriber, payment and session exports and router backups require reconfirmation. |
| Low | The console has no Content Security Policy. | Inline Alpine expressions need a UI change first. |
| Low | The captive portal logo is served from the stored `logo_path` without checking the workspace folder. | Only the workspace settings service writes that path, and logos are public branding. |
| Low | The SSH scanner process inherits the application's environment variables. | The scanner is trusted code. Restricting its environment needs a check against the deployed Python setup. |
