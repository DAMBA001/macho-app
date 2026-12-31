# Handover notes

MACHO APP on `cursor/billing-shared-schema-e14c` is a staging prototype of a multi-tenant ISP billing and network management platform. It adds billing modules to the existing MikroTik and access-point monitoring application. It is meant for demonstration and internal testing.

The core loop is: an operator signs up, creates packages and subscribers, connects a MikroTik router, takes a payment, the subscriber gets online, and access ends at expiry.

## What was built

Read [BILLING_CONTRACTS.md](BILLING_CONTRACTS.md) before changing shared code. It covers tenancy, money and time conventions, permissions, contracts, events, idempotency and the module layout.

### Foundation

- Shared billing schema, models, contracts and events.
- Central tenant isolation through `BelongsToAccount` and `TenantContext`.
- Permission-based built-in roles: owner, admin, finance, support, sales, technician and viewer, with a separate `revenue.view` permission.
- Audit entries with before-and-after values, and a filterable audit log at `/audit`.
- Background queues, non-overlapping schedules and CI on PostgreSQL 16.

Documents: [BILLING_CONTRACTS.md](BILLING_CONTRACTS.md).

### Account security

Email verification, registration throttling, authenticator-app two-factor authentication with recovery codes, password re-confirmation for sensitive actions, password reset and platform email.

Documents: [ACCOUNT_SECURITY.md](ACCOUNT_SECURITY.md).

### Workspace and console

- Registration at `/register` creates a workspace with a unique slug and the country's timezone and currency.
- `/workspace` sets the name, logo, brand colour, support contacts, terms, timezone and currency. The currency is locked once billing records use it.
- A role-aware sidebar and a mobile layout.

Code: `app/Services/Workspace/`, `routes/modules/workspace.php`, `config/workspace.php`.

### Staff

`/team` lists staff. Managers invite staff by email, change roles and phone numbers, deactivate and reactivate members, and send password resets. The last active owner is protected.

Code: `app/Services/Staff/`, `routes/modules/staff.php`, `config/staff.php`.

### Packages

`/packages` manages Hotspot, PPPoE and data bundle packages with price, duration from minutes to years, speeds, burst, data cap and device limit. Packages can be live, hidden or off, reordered, limited to selected routers, archived and restored. PPPoE packages can have a grace period, and packages can have a fair-use policy that throttles or blocks.

Code: `app/Services/Packages/`, `routes/modules/packages.php`. Grace and fair use are described in [RADIUS.md](RADIUS.md).

### Subscribers

- `/subscribers` manages PPPoE, Hotspot and IP/MAC-binding subscribers with generated account numbers and credentials. A new subscriber starts expired until the first renewal.
- The list filters by type, status, package and router.
- Lifecycle actions: pause until a date, resume, block, unblock, delete, change expiry with a reason, and compensate.
- Static IPs for PPPoE subscribers and IP/MAC bindings pushed to managed routers.
- Percentage or fixed discounts and a PDF account statement.
- Profile tabs for sessions, payments, invoices, messages and notes.
- Bulk messaging and bulk compensation from the list.

Code: `app/Services/Subscribers/`, `routes/modules/subscribers.php`, `config/subscribers.php`.

### Routers

`/routers` connects RouterOS 7 routers over WireGuard with a one-time setup command. Routers run in read-only or managed mode, and managed routers can be given PPPoE and Hotspot services. The router page also shows health and availability, and offers reboot, time sync, configuration backups, logs, outage alerts and outage compensation.

Documents: [ROUTER_SETUP.md](ROUTER_SETUP.md), [ROUTER_OPERATIONS.md](ROUTER_OPERATIONS.md).

### RADIUS and sessions

FreeRADIUS forwards logins and accounting to the application's bridge. The application enforces package limits and records usage. `/sessions` lists online and ended sessions and recent refused logins, and can disconnect a session. Expired subscribers are cut off automatically.

Documents: [RADIUS.md](RADIUS.md). Session code: `app/Services/Sessions/`, `config/sessions.php`.

### Payments

`/payments` takes mobile-money payments through the iOtec sandbox or a simulator, records cash and bank payments, posts to an append-only ledger, renews service once per payment and supports reversals. Pending payments are polled.

Documents: [PAYMENTS.md](PAYMENTS.md).

### Invoices and receipts

`/invoices` issues numbered itemized and renewal invoices with one tax rate, PDFs, full and partial payments, cancellation and overdue marking. Renewal invoices for PPPoE subscribers are generated automatically. Confirmed payments have PDF receipts.

Documents: [INVOICING.md](INVOICING.md).

### SMS messaging

`/messages` shows the delivery log. The module sends automatic event messages and expiry reminders, lets staff compose messages to selected subscribers and send credentials or payment instructions, and uses the Africa's Talking sandbox or a simulator.

Documents: [MESSAGING.md](MESSAGING.md).

### Captive portal

Each Hotspot router has a public portal at `/captive/{slug}/{router}` where customers buy a package, log in or redeem a voucher. Staff manage it at `/hotspot`.

Documents: [HOTSPOT.md](HOTSPOT.md).

### Vouchers

`/vouchers` generates batches of single-use codes, prints them, sends them by SMS and tracks redemption and expiry.

Documents: [VOUCHERS.md](VOUCHERS.md).

### Customer portal

PPPoE subscribers sign in at `/portal/{slug}` to see their service and usage, renew, redeem vouchers, pay invoices, download receipts, edit their profile and open support requests. Staff control it at `/customer-portal`.

Documents: [PORTAL.md](PORTAL.md).

### Support and leads

`/tickets` tracks support tickets with priority, assignee, due dates and public or internal comments. `/leads` tracks prospective customers and converts them into subscribers.

Documents: [SUPPORT.md](SUPPORT.md).

### Expenses and equipment

`/expenses` is an expense ledger with receipts and totals. `/equipment` is an inventory with assignment, returns and a recovery list.

Documents: [OPERATIONS.md](OPERATIONS.md).

### Reporting

Dashboard figures for revenue, active, online and expiring subscribers, `/analytics` for revenue and subscriber charts, payments per router and profit per site, and a daily sales email.

Documents: [REPORTING.md](REPORTING.md).

### Search, exports and imports

`/search` finds subscribers, payments and routers. `/exports` downloads filtered CSV files of subscribers, payments and sessions. `/imports` creates subscribers from a CSV file after a preview.

Documents: [EXPORTS.md](EXPORTS.md), [IMPORTS.md](IMPORTS.md).

### API and webhooks

`/developer` manages read-only API tokens for `/api/v1` and signed webhooks for payment and subscriber events.

Documents: [API.md](API.md).

### Monitoring and platform plans

The earlier monitoring features remain: sites, gateways, scans, access points, chains, faults, alerts and reports. Scans are queued, SSH host keys are pinned, router addresses are restricted and monitoring history is pruned. A workspace needs an active or trial platform subscription.

Documents: [MONITORING_DATA_AND_ENTITLEMENTS.md](MONITORING_DATA_AND_ENTITLEMENTS.md), [SCANNER_EVIDENCE_CONTRACT.md](SCANNER_EVIDENCE_CONTRACT.md), [REAL_MIKROTIK_TESTING.md](REAL_MIKROTIK_TESTING.md).

### Deployment

Documents: [STAGING.md](STAGING.md), [DEPLOYMENT.md](DEPLOYMENT.md), [PRODUCTION_ENV_CHECKLIST.md](PRODUCTION_ENV_CHECKLIST.md).

### Day 7 integration work

All five Day 7 areas are integrated on `cursor/billing-shared-schema-e14c`:

- End-to-end tests in `tests/Feature/EndToEnd/`, described in [END_TO_END.md](END_TO_END.md).
- Security fixes, described in [SECURITY_REVIEW.md](SECURITY_REVIEW.md).
- UI fixes, described in [UI_REVIEW.md](UI_REVIEW.md).
- An onboarding checklist at `/getting-started` and a platform admin page at `/platform` for listing and suspending workspaces, described in [PLATFORM_ADMIN.md](PLATFORM_ADMIN.md).
- Staging deployment and handover, described in [STAGING.md](STAGING.md) and this document.

Grant platform admin access from the server with `php artisan platform:grant-admin admin@example.com` (and revoke it with `php artisan platform:revoke-admin admin@example.com`). On HTTPS staging deployments set `SESSION_SECURE_COOKIE=true` so session cookies are only sent over HTTPS.

## Running the project

You need PHP 8.3 with the `bcmath`, `curl`, `gd`, `intl`, `mbstring`, `pdo_pgsql` or `pdo_sqlite`, `sodium`, `xml` and `zip` extensions, Composer, and Node.js 22.

```bash
git clone <repository-url> macho-app
cd macho-app
git checkout cursor/billing-shared-schema-e14c
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed --class=PlanSeeder
php artisan storage:link
npm ci
npm run build
```

Start everything with `composer dev`, or run the parts separately:

```bash
php artisan serve
php artisan queue:work --queue=payments,network,messaging,default
php artisan schedule:work
npm run dev
```

With `APP_ENV=local`, router connections and disconnects are faked, payments and SMS use simulators, and email is written to `storage/logs/laravel.log`. Open the verification link from that log after registering.

To deploy a staging server, follow [STAGING.md](STAGING.md).

## Testing

```bash
php artisan test
php artisan test tests/Feature/Payments
php artisan test tests/Feature/Foundation/BillingLoopTest.php
python3 -m unittest discover -s scanner -v
```

The PHP tests use an in-memory SQLite database by default. Build the frontend assets first. To run them on PostgreSQL as CI does, point them at an empty test database:

```bash
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 \
DB_DATABASE=macho_test DB_USERNAME=macho DB_PASSWORD=macho DB_URL= \
php artisan test
```

The tests reset that database, so never point them at a database you want to keep.

CI in `.github/workflows/ci.yml` builds the assets, checks that migrations run, roll back and run again, runs the PHP tests on PostgreSQL 16, audits Composer and npm dependencies and runs the Python scanner tests.

Cross-module flows are covered by `BillingLoopTest`, `SalesFlowTest`, `OperationsFlowTest` and `ReportingFlowTest` in `tests/Feature/Foundation/`.

## Queues

Queue names are defined in `config/billing.php`. One worker listens to all four with `--queue=payments,network,messaging,default`.

| Queue | Jobs |
| --- | --- |
| `payments` | `SettleSimulatedPayment`, `PollPayment`, `GenerateRenewalInvoices`, `MarkOverdueInvoices` |
| `network` | `CheckRouterConnection`, `ConfigureRouterServices`, `RunRouterOperation`, `SyncRouterBinding`, `ExpireSubscribers`, `DisconnectSubscriberSessions`, `DisconnectExhaustedSubscriber`, `FairUseDisconnect`, `CloseStaleSessions`, and the monitoring scans `RunManualScan`, `RunMonitoringScan` and `RunPullMonitoringScan` |
| `messaging` | `SendMessage`, `SendExpiryReminders`, `SendRouterAlert` |
| `default` | `ResumePausedSubscribers`, `ExpireVouchers`, `RunSubscriberImport`, `PruneSubscriberImports`, `SendDailySalesReport`, `DeliverWebhook`, `PruneWebhookDeliveries` |

Jobs live in `app/Jobs/`. Event listeners in `app/Listeners/` run in the process that raised the event and queue their follow-up work. `CloseStaleSessions` has a 120-second timeout, so set `DB_QUEUE_RETRY_AFTER` above that on servers.

## Scheduled tasks

`php artisan schedule:list` shows these tasks with the default settings. Times are UTC.

| Task | Schedule | What it does | Switch |
| --- | --- | --- | --- |
| `subscribers:reconcile-bindings` | Every minute | Keeps IP/MAC bindings on routers in line with subscriber access | `SUBSCRIBER_BINDING_RECONCILE` |
| `network:check-router-connections` | Every minute | Restores missing WireGuard peers and checks router status | `NETWORK_STATUS_CHECKS` |
| `network:prune-router-history` | Daily at 00:00 | Removes old router availability history | |
| `radius:close-stale-sessions` | Every minute | Closes sessions that stopped sending updates | `RADIUS_STALE_CLEANUP` |
| `sessions:resume-paused-subscribers` | Every minute | Resumes subscribers whose pause has ended | `SESSIONS_RESUME_ENABLED` |
| `sessions:expire-subscribers` | Every minute | Disconnects expired subscribers and raises `SubscriberExpired` | `SESSIONS_EXPIRY_ENABLED` |
| `payments:poll-pending` | Every minute | Asks the gateway about pending payments | `PAYMENTS_POLLING_ENABLED` |
| `messaging:expiry-reminders` | Every 15 minutes | Sends expiry reminders | `MESSAGING_REMINDERS_ENABLED`, `MESSAGING_REMINDER_CRON` |
| `invoicing:generate-renewals` | Hourly | Issues renewal invoices for PPPoE subscribers | `INVOICING_SCHEDULE_RECURRING` |
| `invoicing:mark-overdue` | Every 15 minutes | Marks unpaid invoices past their due date as overdue | `INVOICING_SCHEDULE_OVERDUE` |
| `vouchers:expire` | Every 5 minutes | Marks lapsed vouchers expired | `VOUCHERS_EXPIRY_ENABLED`, `VOUCHERS_EXPIRY_CRON` |
| `reporting:daily-sales` | Every 15 minutes | Queues the daily sales email for workspaces that are due | `REPORTING_DAILY_SALES_ENABLED` |
| `imports:prune` | Every 10 minutes | Expires previews, stops stalled imports and removes old summaries | |
| `developer:prune-webhook-deliveries` | Daily at 03:40 | Removes old webhook deliveries | |
| `macho:prune-monitoring-data` | Daily at 01:30 | Removes old monitoring history | `RETENTION_*_DAYS` |
| `macho:run-monitoring-scans` | Every minute | Runs due continuous monitoring scans | |
| `macho:run-pull-monitoring --limit=10` | Every 5 minutes | Runs due pull monitoring scans | |

Most tasks are named callbacks registered in `app/Providers/Modules/`. Only the `macho:*` entries are Artisan commands that can be run by hand.

## Known limits

- Payments and SMS were checked with simulators and faked sandbox responses. The iOtec adapter only uses the `ITX` test currency, and the Africa's Talking adapter only uses the sandbox.
- The WireGuard tunnel, RouterOS disconnects, router operations and the captive portal handoff need checking on a RouterOS virtual machine and on physical hardware.
- The staging guide in [STAGING.md](STAGING.md) has not been run on a server.
- Many modules are basic versions of the planned capability. For example, only Hotspot, PPPoE and data bundle packages can be created, staff use built-in roles only, sessions can be disconnected but not changed in place, and the customer portal serves PPPoE subscribers only.
- Platform subscription payments are not connected. New workspaces get a Starter trial with one router, and access ends when the trial ends.
- The retention windows in `billing.retention_days` for sessions, access attempts, messages, audit logs and ledger entries are not enforced by any scheduled task.
- `php artisan macho:check` checks the base application and does not check the billing services.
- Some older documents, such as [BUSINESS_MODEL.md](BUSINESS_MODEL.md), [SALES_FAQ.md](SALES_FAQ.md) and [NOTIFICATION_READINESS.md](NOTIFICATION_READINESS.md), still describe the monitoring-only product.

## Remaining verification

- Run [STAGING.md](STAGING.md) on a server and complete its smoke test on a RouterOS CHR virtual machine.
- Repeat the router checks on physical MikroTik hardware.
- Test the iOtec and Africa's Talking sandboxes with real sandbox accounts and callbacks.
- Enable and verify live payments after payment-provider approval.
- Carry out a penetration test.
- Run a real pilot with an ISP.
- Obtain a legal review, including data protection and payment handling.
- Set up and rehearse backups and monitoring for a production deployment.

## Deferred capabilities

### Workspace, onboarding and console

- W03: Per-ISP subdomain and a switch to a new address that keeps the old one working
- W09: Custom domains, in-app domain purchase, DNS record management and automatic HTTPS
- W10: Installable operator app with back and refresh controls
- W11: Interface and portal languages: English, French, Swahili, Bengali, Indonesian and Urdu
- W12: In-app changelog with unread marker, monthly digest, feedback board with upvotes, and a year-in-review page

### Security, staff and audit

- S02: Passkeys
- S04: New-device sign-in alerts and alerts for signs of staff misuse
- S08: Read-only impersonation of staff and of a subscriber's portal view, with a visible banner
- S11: Branches that group subscribers, staff and activity, with a combined owner view

### Packages

- P05: Sales schedules by time of day and weekday
- P08: Off-peak speed boost applied to live sessions without disconnecting
- P10: Free-trial eligibility per device and browser, with a repeat interval
- P11: Package detail with 30-day revenue, and a printable hotspot price sign
- P12: Advance notice to PPPoE subscribers before a price change
- P13: Dual-currency price display for markets that need it

### Subscribers

- C08: Recurring add-ons with pause, resume and cancel
- C10: Mid-cycle plan changes with proration, scheduled plan changes and first-cycle proration
- C11: Contracts with commitment term, auto-renewal and early termination fee
- C12: Billing and technical contacts with notification preferences, ID documents, and linked sub-accounts with a billing mode
- C15: Custom subscriber segments for messaging
- C16: Automatic pruning of inactive subscribers and a free trial for new PPPoE subscribers
- C17: Weekend and holiday cut-off hold until the next business morning
- C18: Live speed graph for a subscriber, including binding queues

### Access control and sessions

- A06: Disconnect until the next purchase
- A10: Fallback RADIUS and a documented way for customers to keep connecting during an outage

### Routers

- R04: Support for low-end boards such as hAP lite, and up to 500 devices per workspace
- R07: Diagnostics with passed and failed checks and one-click fixes
- R09: Hotspot on/off, anti-sharing, hotspot timeouts, per-router portal theme and support number
- R11: On-demand remote WinBox access and a proxied WebFig console with single-use links
- R13: Router scheduler tasks, including scheduled reboots
- R14: Outdated and vulnerable RouterOS warnings with a filter
- R16: Multi-WAN load balancing and failover for 2 to 5 links, including PPPoE uplinks, with automatic rollback
- R17: LibreQoS export
- R18: TP-Link Omada and Ruijie hotspot access

### Monitoring, alerts and outages

- M02: Offline cause: power loss or lost internet
- M04: Owner alerts for renewals and payments, expiry changes and payout failures
- M07: Automatic outage compensation capped at remaining time, with an exportable credit log
- M08: Shared upstream outage detection across ISPs
- M09: Maintenance mode with hotspot screen, portal banner, automatic end and subscriber notices
- M10: Public status page with per-router visibility and labels
- M11: Wireless AP-chain outages linked to affected subscribers

### Payments

- Y09: Payment accounts per service and per router
- Y11: Fixed outbound IP for providers that require allow-listing, and a provider go-live evidence pack

### Invoices and billing rules

- B06: Numbered credit notes with PDF, and excess credit moved to the wallet
- B07: Quotes for leads or subscribers, sent by email or WhatsApp and converted to invoices
- B08: Subscriber wallet credit with automatic renewal
- B09: Reconnection fees and overdue penalties
- B10: Service-impact indicator on unpaid invoices
- B11: Loyalty points with earning rules by service and router, redemption for a package, and a report

### Expenses and accounting

- E02: Recurring expenses and automatic entries for platform and SMS costs
- E04: Staff expense requests with approval
- E05: Zoho Books and Sage sync for contacts, invoices, payments, credit notes and expenses

### Captive portal

- H06: Seasonal decorations that switch on by date
- H08: Buying for another device by discovery or MAC entry
- H09: TV payment page with remote-control navigation, status and renewal prompts
- H10: Voucher balance lookup showing data and time left
- H11: Promo banners as text, image or video with schedule, placement and view and click counts
- H12: Ad-funded Wi-Fi with per-router enablement, location, daily limits, impressions and earnings

### Vouchers and agents

- V04: Import of existing codes with preview
- V06: Voucher design templates with QR code and field toggles
- V07: Lock a voucher to its first device, with reset
- V08: Voucher agents with a reduced workspace, prepaid float and ledger
- V09: Issue or assign batches against float, refund float for deleted unused codes, and sell single vouchers
- V10: Agent sales reports, commissions based on issue price, and ledger export

### Customer portal

- U06: Immediate or scheduled plan switch
- U07: Optional self-pause for PPPoE
- U09: Home Wi-Fi settings, router restart and connected devices
- U10: Subscriber mobile app

### Messaging

- G03: Bundle usage, bundle exhausted and fair-use warnings
- G06: Overnight quiet hours for reminders
- G08: WhatsApp sending with SMS fallback for automatic messages
- G09: Scheduled and recurring SMS and email campaigns
- G10: Platform-provided SMS with prepaid balance, top-up and low-balance alerts
- G11: Sender ID request, payment and status tracking

### Support and sales

- T04: Incident grouping with cascading replies and status
- T05: Checklists and checklist templates, saved replies and technician scheduling
- T06: Customer ratings, ticket analytics and export
- T07: AI ticket summary and reply draft
- T08: Ticket attachments
- L02: Pipeline metrics, filters and export
- L03: Public and embeddable sign-up form, optionally linked from the hotspot

### Equipment, addressing and plant

- I03: Online monitoring of equipment through its router, with alerts
- I05: IPv4 pools with reservations, next free address and clash detection
- I06: Fiber map with nodes, routes, strands, ports and subscriber drops
- I07: Downstream impact of a fiber fault and coverage zones with a coverage check
- I08: SmartOLT connection, ONU authorization, signal and ONU actions

### Customer devices (TR-069)

- D01: Per-workspace ACS credentials and enrollment by serial number
- D02: Device status, optical signal, Wi-Fi networks, connected devices and PPPoE state
- D03: Link to subscribers and push updated PPPoE credentials
- D04: Refresh, reboot, Wi-Fi change, password change and factory reset, singly or in bulk
- D05: Ping, traceroute and speed-test diagnostics
- D06: Firmware library and rollouts with pause, resume and cancel
- D07: Immediate command delivery through connection requests

### Reporting, search and data

- N04: Daily revenue against data used, revenue per GB, period comparison and drill-down
- N05: Monthly targets and analytics export
- N08: Import of PPPoE and hotspot users from a MikroTik, optionally disabling them on the router
- N10: Import of opening balances and payment history, and a full workspace export
- N11: Three-year retention of accounting records

### Automation and AI

- X04: In-app AI assistant over billing, subscriber, support and network data
- X05: AI-proposed changes that run only after a permitted person confirms
- X06: Per-ISP AI provider and key, daily usage limits, and Ask AI in search and router logs
- X07: MCP server with API-key and OAuth connections

### Platform business

- Z01: Usage-based or flat platform invoices with a monthly minimum, trial, PDF and usage breakdown
- Z02: Paying the platform invoice by mobile money, card or wallet, with prepaid credit, shortfall top-up and autopay
- Z03: Renewal reminders, grace period, lockout after lapse and automatic restore
- Z04: Billing-day change, anniversary discount, win-back offer and paid add-ons such as SmartOLT
- Z06: Managed collections with an ISP wallet, withdrawals, fee bands and fraud alerts
- Z07: Shared platform paybill payments routed to each ISP's account
- Z08: ISP-to-ISP referral discounts
- Z09: Affiliate and partner programme with referral links, tracking and payouts
- Z10: Assisted till-number application request

### Integrations

Every payment gateway other than iOtec and every SMS provider other than Africa's Talking, plus WhatsApp, per-ISP SMTP, Telegram, Zoho Books, Sage, SmartOLT, Omada, Ruijie and LibreQoS.
