# MACHO APP

MACHO APP is becoming a multi-tenant ISP billing and network management platform. It started as a MikroTik and access-point monitoring tool for small wireless ISPs and now also covers subscribers, packages, payments, RADIUS access control, invoices, vouchers, a captive portal, a customer portal, SMS and day-to-day operations.

The billing work lives on the `cursor/billing-shared-schema-e14c` branch and is proposed for `master` in [#1](https://github.com/DAMBA001/macho-app/pull/1). This is a staging prototype for demonstration and internal testing.

## End goal

The long-term goal is a complete ISP billing system with the full range of capabilities offered by Centipid Billing, plus improvements of its own. One platform should handle both sides of running an ISP:

- **Business operations:** leads, subscribers, packages, invoices, payments, vouchers, support, messaging, expenses and reporting.
- **Network operations:** router setup, RADIUS authentication, live sessions, monitoring, outage response, equipment and customer devices.

At the center is a reliable payment-to-access loop. A customer pays, the payment is recorded once in an append-only ledger, the customer gets online, and access ends at expiry without staff intervention.

The planned improvements include linking wireless AP-chain outages to the subscribers behind them, a visible payment pipeline, trustworthy money records with reversals, narrower router permissions, fallback access during outages, easier migration, a stable versioned API, and Uganda-first payments and pricing. The interface, wording and code are original.

The first milestone is a seven-day build of a working staging prototype. Of the 235 capabilities in the inventory, 27 are planned in full, 97 as basic versions and 111 are deferred until after this week.

## History

### Monitoring MVP (May to December 2026)

| Period | Work |
| --- | --- |
| May 2026 | Initial Laravel application and mock MikroTik scanning. |
| June 2026 | MVP modules, demo data, UI redesign, guided setup, public product site and the first real MikroTik field trials. The `v0.1.0-rc1` release candidate was tagged on 25 June. |
| July 2026 | Device observation history, push and pull monitoring, fault intelligence, alert rules and VPS deployment readiness. The `routerwatch-standalone-v1` tag marks this checkpoint. |
| September to December 2026 | Passive RouterOS evidence, HotSpot and PPPoE evidence, neighbor and manufacturer intelligence, and evidence-aware AP classification. |

At that point `master` was a working monitoring MVP. Operators added a read-only MikroTik gateway, scanned the network, confirmed likely access points, arranged them in physical chains and checked for breaks. Payments and external notifications were placeholders, and there was no CI.

### ISP billing (from 28 December 2026)

On 28 December 2026 the repository was reviewed alongside an analysis of Centipid Billing. `macho-app` was chosen as the base for the billing system over `isp-platform`, an older copy of the same codebase. The existing Laravel stack, accounts, sites, gateways and monitoring features were kept, and billing was added as new modules.

A shared schema and service contracts were written first on `cursor/billing-shared-schema-e14c`. Each sprint is then split across parallel agents. Every agent opens a pull request into that branch, and the pull requests are integrated together at the end of the sprint.

## Current progress

Days 1 to 5 are integrated, and CI passes on PostgreSQL 16. Day 6 is in progress:

| Day 6 area | Status |
| --- | --- |
| Dashboard and analytics | In progress in [#29](https://github.com/DAMBA001/macho-app/pull/29) |
| Search and exports | In progress in [#28](https://github.com/DAMBA001/macho-app/pull/28) |
| Subscriber import | In progress |
| API and webhooks | In progress |
| Subscriber profile and audit log | In progress in [#27](https://github.com/DAMBA001/macho-app/pull/27) |

Day 7 has not started.

## Sprints

Each day of the seven-day plan is one sprint.

| Sprint | Focus | Status |
| --- | --- | --- |
| Day 1 | Foundation and shared contracts | Integrated |
| Day 2 | Workspace, packages, subscribers and router connection | Integrated |
| Day 3 | RADIUS, payments and messaging | Integrated |
| Day 4 | Captive portal, vouchers and invoices | Integrated |
| Day 5 | Customer portal and operations | Integrated |
| Day 6 | Reporting, data exchange and API | In progress |
| Day 7 | Integration, testing and handover | Not started |

### Day 1: Foundation and shared contracts

**Status:** Integrated. Secured the existing application and defined the interfaces every module shares.

- Shared billing schema, models, contracts and events ([billing contracts](docs/BILLING_CONTRACTS.md)).
- [#3](https://github.com/DAMBA001/macho-app/pull/3): updated dependencies and PostgreSQL CI.
- [#7](https://github.com/DAMBA001/macho-app/pull/7): central tenant isolation, permission-based roles and audit entries.
- [#5](https://github.com/DAMBA001/macho-app/pull/5): verified email, two-factor authentication, password re-confirmation and platform email.
- [#2](https://github.com/DAMBA001/macho-app/pull/2): pinned SSH host keys, restricted router endpoints, a throttled push API and queued scans.
- [#6](https://github.com/DAMBA001/macho-app/pull/6): monitoring data integrity and retention, fault recovery, site and gateway editing, and enforced plan entitlements.

### Day 2: Workspace, packages, subscribers and router connection

**Status:** Integrated. Created the core records and the connection to a router.

- [#10](https://github.com/DAMBA001/macho-app/pull/10): workspace registration, branding, settings and a role-aware sidebar.
- [#8](https://github.com/DAMBA001/macho-app/pull/8): staff invitations, deactivation and password resets.
- [#9](https://github.com/DAMBA001/macho-app/pull/9): Hotspot, PPPoE and data bundle packages.
- [#11](https://github.com/DAMBA001/macho-app/pull/11): subscriber service and subscriber screens.
- [#12](https://github.com/DAMBA001/macho-app/pull/12): WireGuard router setup and PPPoE and Hotspot provisioning.

### Day 3: RADIUS, payments and messaging

**Status:** Integrated. Connected payments to network access.

- [#13](https://github.com/DAMBA001/macho-app/pull/13): RADIUS authentication and session accounting.
- [#14](https://github.com/DAMBA001/macho-app/pull/14): live sessions, disconnects and automatic expiry.
- [#17](https://github.com/DAMBA001/macho-app/pull/17): payments, the append-only ledger, manual payments and reversals.
- [#16](https://github.com/DAMBA001/macho-app/pull/16): SMS templates, expiry reminders and a delivery log.
- [#15](https://github.com/DAMBA001/macho-app/pull/15): subscriber pause, block and delete, static IPs and IP/MAC bindings.

### Day 4: Captive portal, vouchers and invoices

**Status:** Integrated. Let customers buy access and receive bills.

- [#20](https://github.com/DAMBA001/macho-app/pull/20): captive portal for hotspot purchases and logins.
- [#19](https://github.com/DAMBA001/macho-app/pull/19): voucher batches, redemption, SMS delivery and printing.
- [#21](https://github.com/DAMBA001/macho-app/pull/21): recurring invoices, tax, partial payments and receipts.
- [#18](https://github.com/DAMBA001/macho-app/pull/18): bulk messaging, credentials and payment instructions.

### Day 5: Customer portal and operations

**Status:** Integrated. Added the screens operators and subscribers use every day.

- [#24](https://github.com/DAMBA001/macho-app/pull/24): customer portal where PPPoE subscribers renew, view usage and invoices, and open tickets.
- [#22](https://github.com/DAMBA001/macho-app/pull/22): support tickets and a lead pipeline that converts leads into subscribers.
- [#25](https://github.com/DAMBA001/macho-app/pull/25): router health, reboot, logs and backups, outage alerts and outage compensation.
- [#23](https://github.com/DAMBA001/macho-app/pull/23): expense ledger and equipment inventory.
- [#26](https://github.com/DAMBA001/macho-app/pull/26): PPPoE grace periods, fair use, subscriber discounts and statements.

### Day 6: Reporting, data exchange and API

**Status:** In progress. Makes billing data visible and portable.

- Dashboard figures, revenue and subscriber analytics, payments per router, profit per site and a daily sales email.
- Global search and CSV exports for subscribers, payments and sessions.
- Subscriber CSV import with a preview.
- Read-only API tokens and signed payment and subscriber webhooks.
- Subscriber profile tabs, bulk messaging and compensation, and a filterable audit log.

Done when dashboard revenue matches the ledger, a 1,000-row import previews and completes, and API tokens cannot read another ISP's data.

### Day 7: Integration, testing and handover

**Status:** Not started. Stabilizes the build and demonstrates it end to end.

- An end-to-end test of the full loop from signup to payment, access and expiry.
- Security and UI fixes for blocking issues.
- An onboarding checklist and a basic platform admin page for listing and suspending workspaces.
- A staging deployment and handover notes that list what is deferred.

Done when the full flow passes on staging and no known critical security issues remain open.

### After this week

Deferred work includes additional payment and SMS providers, WhatsApp, TR-069 customer-device management, fiber mapping, voucher agents, the AI assistant, platform billing and localization. Before live customer use, the project needs live payment-provider approval, testing on physical routers, a security review, backups and monitoring, a real pilot and a legal check.

## Current features

### Billing and operations

- Workspaces with their own country, timezone, currency and branding.
- Built-in roles for owner, admin, finance, support, sales, technician and viewer, with an audit trail.
- Packages, subscribers, static IPs and IP/MAC bindings.
- RADIUS authentication and accounting, live sessions and expiry cut-off ([RADIUS](docs/RADIUS.md)).
- Router setup over WireGuard ([router setup](docs/ROUTER_SETUP.md)) and router operations and alerts ([router operations](docs/ROUTER_OPERATIONS.md)).
- Payments through the iOtec sandbox or a local simulator, plus manual payments ([payments](docs/PAYMENTS.md)).
- SMS through the Africa's Talking sandbox or a local simulator ([messaging](docs/MESSAGING.md)).
- Invoices and receipts ([invoicing](docs/INVOICING.md)), vouchers ([vouchers](docs/VOUCHERS.md)) and a captive portal ([hotspot](docs/HOTSPOT.md)).
- A customer portal at `/portal/{slug}` ([portal](docs/PORTAL.md)).
- Tickets and leads ([support](docs/SUPPORT.md)), expenses and equipment ([operations](docs/OPERATIONS.md)).

### Monitoring

- Sites and MikroTik gateway management.
- Mock scanning for local development and a read-only MikroTik scanner.
- Scan results, confirmed AP inventory and confirm or ignore workflows.
- AP chain builder, network maps and fault detection.
- Continuous, pull and push monitoring, scan history, activity timeline, alerts and reports with CSV exports.

### Accounts and public site

- Email verification and two-factor authentication ([account security](docs/ACCOUNT_SECURITY.md)).
- The public landing page is at `/`, with product pages at `/features`, `/pricing` and `/about`. Operational routes require sign-in.
- Owners and admins can follow `/setup` to create a site, add a dedicated read-only MikroTik gateway, test the connection, scan, field-verify APs, enter the physical chain order and run a fault check.

### Known limits

- Payments and SMS have been checked with simulators and faked sandbox responses. Live payments are not enabled.
- The WireGuard tunnel, RouterOS disconnects, router operations and the captive portal handoff still need checking on a RouterOS virtual machine and on physical hardware.

## Platform plans and entitlements

MACHO APP's own platform plans are separate from the packages an ISP sells to its customers:

- Starter: 1 site, 1 MikroTik gateway, 20 confirmed APs, manual scan workflow.
- Growth ISP: 3 sites, 3 MikroTik gateways, 50 confirmed APs, continuous monitoring and alerts.
- Pro ISP: 10 sites, 5 MikroTik gateways, 200 confirmed APs, monitoring, alerts and reports.

A workspace needs an active or trial subscription to use the console. Platform subscription payments are not connected yet. See [monitoring data and entitlements](docs/MONITORING_DATA_AND_ENTITLEMENTS.md).

## Notifications

In-app alerts appear at `/alerts`. Router outage alerts can also go to chosen staff by email and SMS. WhatsApp and push notifications are not connected. See [notification readiness](docs/NOTIFICATION_READINESS.md) for background on the monitoring alerts.

## Mobile and PWA readiness

MACHO APP is a mobile-friendly web app with lightweight PWA metadata, a web app manifest and a safe SVG app icon. No service worker or push notification provider is connected yet, and authenticated pages are not intentionally cached for offline use. See [docs/MOBILE_PWA_READINESS.md](docs/MOBILE_PWA_READINESS.md).

## Architecture

The application is a Laravel 13 monolith on PHP 8.3 with Blade, Tailwind CSS and Alpine.js. Local development uses SQLite by default, and CI runs on PostgreSQL 16. FreeRADIUS configuration is in `deploy/freeradius/`.

Billing modules follow one layout: `routes/modules/<module>.php`, `app/Providers/Modules/<Module>ServiceProvider.php`, `app/Http/Controllers/<Module>/`, `app/Services/<Module>/`, `resources/views/<module>/` and `tests/Feature/<Module>/`. Modules communicate through the contracts in `app/Contracts/` and the events in `app/Events/`. See [billing contracts](docs/BILLING_CONTRACTS.md) before changing shared code.

## Local setup

Requires PHP 8.3 with the `gd`, `intl` and `bcmath` extensions, Composer and Node.js.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed --class=PlanSeeder
php artisan storage:link
```

Seed the plans before signing up, because a workspace without a subscription cannot use the console.

Start the server, queue worker, logs and Vite together:

```bash
composer dev
```

Or run them separately:

```bash
php artisan serve
php artisan queue:work --queue=payments,network,messaging,default
php artisan schedule:work
npm run dev
```

The queue worker is needed for payments, router work and messages. The scheduler runs expiry, reminders, recurring invoices and monitoring.

Outside production, payments and SMS use local simulators when no sandbox credentials are set, and router connections are faked in local development. `.env.example` lists the optional settings for each module.

### Local setup with Laragon and Git Bash

From the project directory:

```bash
cd /c/laragon/www/macho-app
composer install
npm install
cp .env.example .env
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan key:generate
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan migrate
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan db:seed --class=PlanSeeder
npm run dev
```

On that machine, replace `php` in the commands below with:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe
```

## Common commands

```bash
php artisan serve
php artisan migrate
php artisan test
php artisan macho:check
php artisan macho:run-monitoring-scans
```

Clear local caches:

```bash
php artisan config:clear
php artisan route:clear
php artisan view:clear
```

## Scanner modes

Mock mode is the default and is safest for local development:

```env
MIKROTIK_SCANNER_MODE=mock
PYTHON_BINARY=python
```

Real scanner mode requires Python and Paramiko:

```bash
python -m pip install paramiko
```

Then set:

```env
MIKROTIK_SCANNER_MODE=real
PYTHON_BINARY=python
```

Routers on private addresses must be allowed with `MIKROTIK_ALLOWED_NETWORKS`. The allowed SSH ports are set in `MIKROTIK_ALLOWED_PORTS`.

The monitoring scanner is read-only and must not be extended with MikroTik write or configuration commands. Router configuration for billing goes through the separate managed router connection described in [router setup](docs/ROUTER_SETUP.md).

## Testing

Run the full test suite:

```bash
php artisan test
```

Focused examples:

```bash
php artisan test tests/Feature/SecurityHardeningTest.php
php artisan test tests/Feature/ReportTest.php
php artisan test tests/Feature/Foundation/BillingLoopTest.php
```

Run the Python scanner tests:

```bash
python -m unittest discover -s scanner
```

CI runs both suites and builds the frontend on every pull request.

## Demo mode

For local testing or a walkthrough, seed the demo account:

```bash
php artisan macho:seed-demo
```

Demo login:

- Email: `demo@macho.test`
- Password: `password`

These credentials are for local and demo environments only. Seeding is refused in production.

Pages to review:

- `/dashboard`
- `/sites`
- `/access-points`
- `/chains`
- `/faults`
- `/alerts`
- `/reports`
- `/packages`, `/subscribers`, `/routers`, `/sessions`, `/payments`, `/invoices`, `/vouchers`, `/hotspot`, `/messages`, `/tickets`, `/leads`, `/expenses`, `/equipment` and `/customer-portal`

Demo data creates a fictional company with gateways, AP chains, scans, alerts, reports and fault detections. Create packages and subscribers yourself to try the billing pages.

To remove only the demo account and demo-owned records:

```bash
php artisan macho:reset-demo
```

The reset command targets only `demo@macho.test` / `Makarios Fastnet Demo`.

## Deployment

See [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md). Staging also needs a queue worker for `payments,network,messaging,default`, the scheduler, SMTP, WireGuard and FreeRADIUS.

Before production deployment or a GitHub push, follow [docs/PRODUCTION_CHECKLIST.md](docs/PRODUCTION_CHECKLIST.md) and [docs/GITHUB_PUSH_CHECKLIST.md](docs/GITHUB_PUSH_CHECKLIST.md).

## Demo and showcase

For a structured presentation of the monitoring product, use the [demo script](docs/DEMO_SCRIPT.md), [product one-pager](docs/PRODUCT_ONE_PAGER.md), [screenshot checklist](docs/SCREENSHOT_CHECKLIST.md), [customer pitch](docs/CUSTOMER_PITCH.md) and [investor/mentor pitch](docs/INVESTOR_PITCH.md).
