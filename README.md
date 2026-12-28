# MACHO APP

MACHO APP is becoming a multi-tenant ISP billing and network management platform. It started as a MikroTik and access-point monitoring tool for small wireless ISPs and now also covers subscribers, packages, payments, RADIUS access control, invoices, vouchers, a captive portal, a customer portal, SMS and day-to-day operations.

The billing work lives on the `cursor/billing-shared-schema-e14c` branch and is proposed for `master` in [#1](https://github.com/DAMBA001/macho-app/pull/1). This is a staging prototype for demonstration and internal testing.

## Checkpoint

Days 1 to 6 are integrated on `cursor/billing-shared-schema-e14c`. Day 7 is partly done. `master` has not been changed, and nothing has been deployed.

| Day 7 area | Pull request | Branch | Status |
| --- | --- | --- | --- |
| End-to-end tests | [#32](https://github.com/DAMBA001/macho-app/pull/32) | `cursor/end-to-end-tests-6795` | Merged into `cursor/billing-shared-schema-e14c` |
| Security fixes | [#34](https://github.com/DAMBA001/macho-app/pull/34) | `cursor/security-hardening-61aa` | Merged into `cursor/billing-shared-schema-e14c` |
| Onboarding checklist and platform admin | [#35](https://github.com/DAMBA001/macho-app/pull/35) | `cursor/onboarding-platform-admin-ab13` | Merged into `cursor/billing-shared-schema-e14c` |
| Staging deployment and handover | [#33](https://github.com/DAMBA001/macho-app/pull/33) | `cursor/staging-handover-5864` | Merged into `cursor/billing-shared-schema-e14c` |
| UI fixes | [#36](https://github.com/DAMBA001/macho-app/pull/36) | `cursor/ui-fixes-74a1` | Open, partial work |

### Known issue

RADIUS still authorizes subscribers of a suspended workspace. Suspension blocks the console, customer portal, captive portal, API and webhooks through `PlanLimitService`, but `app/Services/Radius/RadiusAccessAuthorizer.php` does not check it.

### Remaining steps

1. Finish the UI fixes on `cursor/ui-fixes-74a1` (#36), following the Day 7 area 3 prompt below. Recheck the existing fixes in a browser at 1440px and 390px and run the full test suite.
2. Complete the 390px layout review after each page has finished laying out. Review empty-data console pages, the captive portal, the customer portal, and pages reached only through forms: receipts, the export ready page, message review, compensation and bulk compensation, and the hotspot preview. Check in a browser that forms show validation errors and keep entered values.
3. Write `docs/UI_REVIEW.md` and add tests in `tests/Feature/Ui/`. Once #36 has green CI, merge it with `git merge --no-ff origin/cursor/ui-fixes-74a1 -m "Merge pull request #36 from DAMBA001/cursor/ui-fixes-74a1"`.
4. In `resources/views/dashboard.blade.php`, hide setup-step links to create pages that the user's role cannot open, and add a `label` to its two empty states.
5. Decide whether RADIUS should refuse subscribers of a suspended workspace. If so, add the check in `app/Services/Radius/RadiusAccessAuthorizer.php` with a test. Otherwise record the behavior in `docs/PLATFORM_ADMIN.md` and `docs/HANDOVER.md`.
6. Rerun `php artisan test tests/Feature/EndToEnd tests/Feature/Security tests/Feature/Platform` after merging the UI fixes. These suites already pass together on the merged #32 to #35.
7. Update the "Day 7 integration work" section of `docs/HANDOVER.md` to link `docs/END_TO_END.md`, `docs/SECURITY_REVIEW.md`, `docs/UI_REVIEW.md` and `docs/PLATFORM_ADMIN.md`. Add `php artisan platform:grant-admin {email}` and `SESSION_SECURE_COOKIE=true` to `docs/STAGING.md` and `docs/HANDOVER.md` where they are missing.
8. Raise the default `DB_QUEUE_RETRY_AFTER` in `config/queue.php` above the 120-second timeout of `CloseStaleSessions`, for example to 180.
9. Run the full suite with `php artisan test`, preferably on PostgreSQL, plus `python -m unittest discover -s scanner` and `npm run build`.
10. In a browser, check `/getting-started` and `/platform`, including suspending and restoring a workspace.
11. Update this README to mark Day 7 integrated, link `docs/STAGING.md` and `docs/HANDOVER.md` from the Deployment section, and remove this checkpoint.
12. Push `cursor/billing-shared-schema-e14c`, update the description of [#1](https://github.com/DAMBA001/macho-app/pull/1) and wait for CI to pass. Do not touch `master`.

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

Days 1 to 6 are integrated, and CI passes on PostgreSQL 16. Day 7, integration, testing and handover, is in progress. See the [checkpoint](#checkpoint) for its status.

## Sprints

Each day of the seven-day plan is one sprint.

| Sprint | Focus | Status |
| --- | --- | --- |
| Day 1 | Foundation and shared contracts | Integrated |
| Day 2 | Workspace, packages, subscribers and router connection | Integrated |
| Day 3 | RADIUS, payments and messaging | Integrated |
| Day 4 | Captive portal, vouchers and invoices | Integrated |
| Day 5 | Customer portal and operations | Integrated |
| Day 6 | Reporting, data exchange and API | Integrated |
| Day 7 | Integration, testing and handover | In progress |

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

**Status:** Integrated. Made billing data visible and portable.

- [#29](https://github.com/DAMBA001/macho-app/pull/29): dashboard figures, revenue and subscriber analytics, payments per router, profit per site and a daily sales email.
- [#28](https://github.com/DAMBA001/macho-app/pull/28): global search and CSV exports for subscribers, payments and sessions.
- [#31](https://github.com/DAMBA001/macho-app/pull/31): subscriber CSV import with a preview.
- [#30](https://github.com/DAMBA001/macho-app/pull/30): read-only API tokens and signed payment and subscriber webhooks.
- [#27](https://github.com/DAMBA001/macho-app/pull/27): subscriber profile tabs, bulk messaging and compensation, and a filterable audit log.

### Day 7: Integration, testing and handover

**Status:** In progress. Stabilizes the build and demonstrates it end to end.

- An end-to-end test of the full loop from signup to payment, access and expiry.
- Security and UI fixes for blocking issues.
- An onboarding checklist and a basic platform admin page for listing and suspending workspaces.
- A staging deployment and handover notes that list what is deferred.

Done when the full flow passes on staging and no known critical security issues remain open.

### After this week

Deferred work includes additional payment and SMS providers, WhatsApp, TR-069 customer-device management, fiber mapping, voucher agents, the AI assistant, platform billing and localization. Before live customer use, the project needs live payment-provider approval, testing on physical routers, a security review, backups and monitoring, a real pilot and a legal check.

## Handoff prompts for Day 6 and Day 7

Each prompt below can be pasted on its own into another AI coding agent. The agent needs access to this repository. Day 6 is finished, so skip its prompts and start with Day 7.

### Day 6 prompts

Day 6 is integrated. These prompts are kept for reference.

| Area | Status |
| --- | --- |
| Dashboard and analytics | Integrated from [#29](https://github.com/DAMBA001/macho-app/pull/29) |
| Search and exports | Integrated from [#28](https://github.com/DAMBA001/macho-app/pull/28) |
| Subscriber import | Integrated from [#31](https://github.com/DAMBA001/macho-app/pull/31) |
| API and webhooks | Integrated from [#30](https://github.com/DAMBA001/macho-app/pull/30) |
| Subscriber profile and audit log | Integrated from [#27](https://github.com/DAMBA001/macho-app/pull/27) |
| Day 6 integration | Done |

<details>
<summary>Day 6 area 1: Dashboard and analytics (#29, integrated)</summary>

Integrated from [#29](https://github.com/DAMBA001/macho-app/pull/29).

```text
Build Day 6 area 1, Dashboard and analytics, for the MACHO APP ISP billing system.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day6/reporting-analytics from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 6 rules:
- Five areas are built in parallel: dashboard and analytics, search and exports, subscriber import, API and webhooks, and subscriber profile and audit log. Change only the files this area owns. If you need a change elsewhere, describe it in your pull request.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/api.php, routes/console.php, config/billing.php, config/security.php, config/auth.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, app/Support/, app/Models/Account.php, app/Models/User.php, app/Models/MikrotikDevice.php, app/Models/Package.php, app/Models/Payment.php, app/Models/LedgerEntry.php, app/Services/Workspace/ConsoleNavigation.php, app/Http/Controllers/DashboardController.php, resources/views/dashboard.blade.php, resources/views/foundation/, resources/views/layouts/, resources/views/payments/, resources/css/app.css, resources/js/, tests/TestCase.php, tests/Feature/Workspace/ConsoleNavigationTest.php, tests/Feature/Foundation/ and docs/BILLING_CONTRACTS.md.
- Module route files in routes/modules/ already run inside auth, verified and EnsureActiveSubscription.
- Put new settings in your own config/<module>.php. Store per-workspace settings under one key named after your module in accounts.settings, merging it into the existing array inside a transaction with a row lock. Read them with Account::setting('<module>.<key>').
- Register bindings, listeners and schedules in your own service provider. Give listener methods a name other than handle, so Laravel's event discovery does not register them twice.
- Avoid new migrations. If one is needed, name it database/migrations/2027_01_02_0100xx_*.php.
- Draw charts with inline SVG or CSS, without adding a JavaScript library.
- Use the exact route names below. The sidebar and existing pages already link to them once they exist.
- Talk to other modules through app/Contracts/ and app/Events/. You may read other modules' models and call the helper services named here without editing them.
- Revenue is the sum of ledger_entries.amount_minor by occurred_at in the workspace currency, so reversals reduce it.
- Write CSV files with App\Support\CsvCell::row so cells cannot run spreadsheet formulas.
- Tests must include permission checks and a cross-account check.
- Verify UI changes in a browser at desktop and mobile widths.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Entry points:
- /analytics with route name analytics.index, guarded by reports.view. /reports and reports.* already belong to monitoring reports.

Tasks:
- Create resources/views/reporting/partials/dashboard.blade.php. Both resources/views/dashboard.blade.php and resources/views/foundation/limited-dashboard.blade.php already include it with @includeIf. Load its data with a view composer registered in ReportingServiceProvider, and render nothing for users without an account.
- Show revenue today and this month, active subscribers, online subscribers and subscribers expiring in the next 7 days. Show each figure only to users with the matching permission: revenue.view, subscribers.view or sessions.view. Use Subscriber::hasAccess() for active subscribers and NetworkSession::online() for online sessions. Refresh these figures by polling a JSON endpoint that applies the same permission checks.
- Build an analytics page with a date range, revenue and new-subscriber charts, top packages and payment methods. Resolve archived packages with withTrashed().
- Show payments collected per router from payments.mikrotik_device_id.
- Show profit and loss per site as revenue minus expenses. Attribute revenue to the subscriber's site_id, falling back to the site of the payment's router, and group the rest as unassigned. Expenses use expenses.site_id and expenses.incurred_at. Require expenses.view and revenue.view for this section.
- Send a daily sales email for the previous day to chosen staff with revenue.view, using App\Services\Security\PlatformMail::send($address, $mail->message($subject)->line(...)). Send it once per day in the workspace timezone. No email is sent until someone is chosen.
- Keep queries aggregated in SQL and compatible with both SQLite and PostgreSQL.

Owned files: routes/modules/reporting.php, app/Providers/Modules/ReportingServiceProvider.php, app/Http/Controllers/Reporting/, app/Services/Reporting/, app/Jobs/Reporting/, config/reporting.php, resources/views/reporting/, docs/REPORTING.md, tests/Feature/Reporting/.

Acceptance checks:
- Dashboard revenue for today and this month equals the ledger sum over the same local-day boundaries, including reversals.
- A role without revenue.view sees no revenue on the dashboard or in the polling response.
- Data from another workspace never appears.
- The daily sales email goes out once per day and only to chosen recipients.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 6 area 2: Search and exports (#28, integrated)</summary>

Integrated from [#28](https://github.com/DAMBA001/macho-app/pull/28).

```text
Build Day 6 area 2, Search and exports, for the MACHO APP ISP billing system.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day6/search-exports from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 6 rules:
- Five areas are built in parallel: dashboard and analytics, search and exports, subscriber import, API and webhooks, and subscriber profile and audit log. Change only the files this area owns. If you need a change elsewhere, describe it in your pull request.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/api.php, routes/console.php, config/billing.php, config/security.php, config/auth.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, app/Support/, app/Models/Account.php, app/Models/User.php, app/Models/MikrotikDevice.php, app/Models/Package.php, app/Models/Payment.php, app/Models/LedgerEntry.php, app/Services/Workspace/ConsoleNavigation.php, app/Http/Controllers/DashboardController.php, resources/views/dashboard.blade.php, resources/views/foundation/, resources/views/layouts/, resources/views/payments/, resources/css/app.css, resources/js/, tests/TestCase.php, tests/Feature/Workspace/ConsoleNavigationTest.php, tests/Feature/Foundation/ and docs/BILLING_CONTRACTS.md.
- Module route files in routes/modules/ already run inside auth, verified and EnsureActiveSubscription.
- Put new settings in your own config/<module>.php. Store per-workspace settings under one key named after your module in accounts.settings, merging it into the existing array inside a transaction with a row lock. Read them with Account::setting('<module>.<key>').
- Register bindings, listeners and schedules in your own service provider. Give listener methods a name other than handle, so Laravel's event discovery does not register them twice.
- Avoid new migrations. If one is needed, name it database/migrations/2027_01_02_0200xx_*.php.
- Draw charts with inline SVG or CSS, without adding a JavaScript library.
- Use the exact route names below. The sidebar and existing pages already link to them once they exist.
- Talk to other modules through app/Contracts/ and app/Events/. You may read other modules' models and call the helper services named here without editing them.
- Revenue is the sum of ledger_entries.amount_minor by occurred_at in the workspace currency, so reversals reduce it.
- Write CSV files with App\Support\CsvCell::row so cells cannot run spreadsheet formulas.
- Tests must include permission checks and a cross-account check.
- Verify UI changes in a browser at desktop and mobile widths.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Entry points:
- /search with route name search.index, open to signed-in staff.
- /exports with route name exports.index, guarded by reports.view.
- /exports/subscribers with route name exports.subscribers, guarded by subscribers.export.
- /exports/payments with route name exports.payments, guarded by payments.export.

Tasks:
- Add a search page that reads ?q=. The sidebar already submits a search box there. Search subscribers, payments and routers, including each group only when the user has subscribers.view, payments.view or routers.view. Limit the number of results and escape LIKE wildcards.
- Add an exports page and streamed CSV downloads for subscribers, payments and sessions.
- exports.subscribers must accept the subscriber list filters q, type, status, package_id and mikrotik_device_id, matching app/Http/Controllers/Subscribers/SubscriberController.php.
- exports.payments must accept the payment list filters q, status, method, purpose, provider, subscriber_id, from and to, matching app/Http/Controllers/Payments/PaymentController.php.
- Export sessions for a date range with the filters q, type, mikrotik_device_id and subscriber_id. Require sessions.view and reports.view.
- Stream rows in chunks, cap the row count, and record each export with AuditLogger.
- Leave out access passwords and raw gateway payloads.

Owned files: routes/modules/exchange.php, app/Providers/Modules/ExchangeServiceProvider.php, app/Http/Controllers/Exchange/, app/Services/Exchange/, config/exchange.php, resources/views/exchange/, docs/EXPORTS.md, tests/Feature/Exchange/.

Acceptance checks:
- Search and exports return only the current workspace's records.
- Each export contains the same records as its list page for the same filters.
- Formula-like cells are neutralized and no secrets are exported.
- Users without the export permission get 403.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 6 area 3: Subscriber import (#31, integrated)</summary>

Integrated from [#31](https://github.com/DAMBA001/macho-app/pull/31).

```text
Build Day 6 area 3, Subscriber import, for the MACHO APP ISP billing system.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day6/subscriber-import from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 6 rules:
- Five areas are built in parallel: dashboard and analytics, search and exports, subscriber import, API and webhooks, and subscriber profile and audit log. Change only the files this area owns. If you need a change elsewhere, describe it in your pull request.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/api.php, routes/console.php, config/billing.php, config/security.php, config/auth.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, app/Support/, app/Models/Account.php, app/Models/User.php, app/Models/MikrotikDevice.php, app/Models/Package.php, app/Models/Payment.php, app/Models/LedgerEntry.php, app/Services/Workspace/ConsoleNavigation.php, app/Http/Controllers/DashboardController.php, resources/views/dashboard.blade.php, resources/views/foundation/, resources/views/layouts/, resources/views/payments/, resources/css/app.css, resources/js/, tests/TestCase.php, tests/Feature/Workspace/ConsoleNavigationTest.php, tests/Feature/Foundation/ and docs/BILLING_CONTRACTS.md.
- Module route files in routes/modules/ already run inside auth, verified and EnsureActiveSubscription.
- Put new settings in your own config/<module>.php. Store per-workspace settings under one key named after your module in accounts.settings, merging it into the existing array inside a transaction with a row lock. Read them with Account::setting('<module>.<key>').
- Register bindings, listeners and schedules in your own service provider. Give listener methods a name other than handle, so Laravel's event discovery does not register them twice.
- Avoid new migrations. If one is needed, name it database/migrations/2027_01_02_0300xx_*.php.
- Draw charts with inline SVG or CSS, without adding a JavaScript library.
- Use the exact route names below. The sidebar and existing pages already link to them once they exist.
- Talk to other modules through app/Contracts/ and app/Events/. You may read other modules' models and call the helper services named here without editing them.
- Revenue is the sum of ledger_entries.amount_minor by occurred_at in the workspace currency, so reversals reduce it.
- Write CSV files with App\Support\CsvCell::row so cells cannot run spreadsheet formulas.
- Tests must include permission checks and a cross-account check.
- Verify UI changes in a browser at desktop and mobile widths.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Entry points:
- /imports with route name imports.create, guarded by subscribers.import. The subscriber list already links to imports.create.

Tasks:
- Add a CSV import at imports.create with a downloadable template. Use fixed columns: type, name, username, password, phone, email, address, package, router and expires_at.
- Accept the types pppoe and hotspot. Match packages and routers by name within the account. Use App\Services\Subscribers\SubscriberPackages::assignable($accountId) for unarchived live or hidden packages, and check isAvailableOn() and supportedTypes(). Treat an ambiguous name as a row error.
- Preview the file before importing, showing valid rows and each row's errors. Reject duplicate usernames within the file and usernames that already exist. Mirror the validation in app/Services/Subscribers/SubscriberManager.php: usernames match ^[A-Za-z0-9._@+\-]+$ up to 128 characters, and passwords are 4 to 64 characters. A blank username or password is generated by the subscriber service.
- Create subscribers with App\Contracts\SubscriberService::create(array $attributes) in a queued job on the default queue. Map password to access_password, package to package_id and router to mikrotik_device_id.
- Omit expires_at when it is blank, so the subscriber starts expired. Parse dates in accounts.timezone and pass a DateTimeInterface, because SubscriberService reads plain strings as UTC.
- Importing the same preview twice must not create duplicates. Process rows in batches so a 1,000-row import fits within worker limits, and make retries safe.
- Keep the uploaded file on a private disk, delete it when the import finishes, and never store passwords in plain text in the database, cache, queue payload or session. Encrypt any stored copy of the rows.
- Accept at least 1,000 rows. Show progress and a summary of created and failed rows.

Owned files: routes/modules/imports.php, app/Providers/Modules/ImportsServiceProvider.php, app/Http/Controllers/Imports/, app/Services/Imports/, app/Jobs/Imports/, config/imports.php, resources/views/imports/, docs/IMPORTS.md, tests/Feature/Imports/.

Acceptance checks:
- A 1,000-row CSV previews and completes in a test.
- Invalid and duplicate rows are reported and skipped.
- Confirming the same preview twice creates each subscriber once.
- Another workspace cannot open or confirm an import, and its packages and routers are never matched.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 6 area 4: API and webhooks (#30, integrated)</summary>

Integrated from [#30](https://github.com/DAMBA001/macho-app/pull/30).

```text
Build Day 6 area 4, API and webhooks, for the MACHO APP ISP billing system.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day6/developer-api-webhooks from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 6 rules:
- Five areas are built in parallel: dashboard and analytics, search and exports, subscriber import, API and webhooks, and subscriber profile and audit log. Change only the files this area owns. If you need a change elsewhere, describe it in your pull request.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/api.php, routes/console.php, config/billing.php, config/security.php, config/auth.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, app/Support/, app/Models/Account.php, app/Models/User.php, app/Models/MikrotikDevice.php, app/Models/Package.php, app/Models/Payment.php, app/Models/LedgerEntry.php, app/Services/Workspace/ConsoleNavigation.php, app/Http/Controllers/DashboardController.php, resources/views/dashboard.blade.php, resources/views/foundation/, resources/views/layouts/, resources/views/payments/, resources/css/app.css, resources/js/, tests/TestCase.php, tests/Feature/Workspace/ConsoleNavigationTest.php, tests/Feature/Foundation/ and docs/BILLING_CONTRACTS.md.
- Module route files in routes/modules/ already run inside auth, verified and EnsureActiveSubscription.
- Put new settings in your own config/<module>.php. Store per-workspace settings under one key named after your module in accounts.settings, merging it into the existing array inside a transaction with a row lock. Read them with Account::setting('<module>.<key>').
- Register bindings, listeners and schedules in your own service provider. Give listener methods a name other than handle, so Laravel's event discovery does not register them twice.
- Avoid new migrations. If one is needed, name it database/migrations/2027_01_02_0400xx_*.php.
- Draw charts with inline SVG or CSS, without adding a JavaScript library.
- Use the exact route names below. The sidebar and existing pages already link to them once they exist.
- Talk to other modules through app/Contracts/ and app/Events/. You may read other modules' models and call the helper services named here without editing them.
- Revenue is the sum of ledger_entries.amount_minor by occurred_at in the workspace currency, so reversals reduce it.
- Write CSV files with App\Support\CsvCell::row so cells cannot run spreadsheet formulas.
- Tests must include permission checks and a cross-account check.
- Verify UI changes in a browser at desktop and mobile widths.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Entry points:
- /developer with route name developer.index, guarded by developer.manage.
- /api/v1 with route names api.v1.*, authenticated by API token. /api/v1/mikrotik/... is already taken by the monitoring push endpoint.

Existing tables: api_tokens (account_id, user_id, name, token_hash, abilities, expires_at, last_used_at, revoked_at), webhooks (account_id, name, url, secret, events, is_active) and webhook_deliveries (webhook_id, event_id, event, payload, status, attempts, response_status, error, delivered_at, unique on webhook_id and event_id).

Tasks:
- Let staff create read-only API tokens with chosen read abilities and an optional expiry. Show the token once, store only its SHA-256 hash, and allow revoking it. Protect creation with reconfirm.
- Serve GET /api/v1/subscribers, /api/v1/packages and /api/v1/payments, plus a show endpoint for each, from routes/public/api-developer.php, which is already served under /api. Authenticate with a bearer token, set TenantContext from the token, paginate results and rate limit per token. Return JSON errors.
- Refuse revoked and expired tokens, tokens whose user is inactive or no longer has developer.manage, and workspaces without platform access (App\Services\PlanLimitService::hasAccess). Each endpoint also needs the matching token ability.
- Return explicit fields only. Never serialize whole models.
- Add webhooks for the events PaymentConfirmed, PaymentReversed, SubscriberCreated, SubscriberRenewed and SubscriberExpired in app/Events/. Sign each delivery with HMAC-SHA256 over the timestamp and body, deliver on the default queue with retries, and record attempts in webhook_deliveries.
- Accept only HTTPS webhook URLs on public addresses. Check the resolved address again before each delivery and do not follow redirects.
- Show recent deliveries with their status.

Owned files: routes/modules/developer.php, routes/public/api-developer.php, app/Providers/Modules/DeveloperServiceProvider.php, app/Http/Controllers/Developer/, app/Http/Middleware/Developer/, app/Services/Developer/, app/Jobs/Developer/, app/Listeners/Developer/, app/Models/ApiToken.php, app/Models/Webhook.php, app/Models/WebhookDelivery.php, config/developer.php, resources/views/developer/, docs/API.md, tests/Feature/Developer/.

Acceptance checks:
- A token cannot list or read another workspace's subscribers, packages or payments.
- Revoked, expired and unscoped tokens are refused.
- Webhook signatures verify, and private or non-HTTPS URLs are refused.
- No API response or webhook payload contains secrets.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 6 area 5: Subscriber profile and audit log (#27, integrated)</summary>

Integrated from [#27](https://github.com/DAMBA001/macho-app/pull/27).

```text
Build Day 6 area 5, Subscriber profile and audit log, for the MACHO APP ISP billing system.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day6/subscriber-profile-audit from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 6 rules:
- Five areas are built in parallel: dashboard and analytics, search and exports, subscriber import, API and webhooks, and subscriber profile and audit log. Change only the files this area owns. If you need a change elsewhere, describe it in your pull request.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/api.php, routes/console.php, config/billing.php, config/security.php, config/auth.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, app/Support/, app/Models/Account.php, app/Models/User.php, app/Models/MikrotikDevice.php, app/Models/Package.php, app/Models/Payment.php, app/Models/LedgerEntry.php, app/Services/Workspace/ConsoleNavigation.php, app/Http/Controllers/DashboardController.php, resources/views/dashboard.blade.php, resources/views/foundation/, resources/views/layouts/, resources/views/payments/, resources/css/app.css, resources/js/, tests/TestCase.php, tests/Feature/Workspace/ConsoleNavigationTest.php, tests/Feature/Foundation/ and docs/BILLING_CONTRACTS.md.
- Module route files in routes/modules/ already run inside auth, verified and EnsureActiveSubscription.
- Put new settings in your own config/<module>.php. Store per-workspace settings under one key named after your module in accounts.settings, merging it into the existing array inside a transaction with a row lock. Read them with Account::setting('<module>.<key>').
- Register bindings, listeners and schedules in your own service provider. Give listener methods a name other than handle, so Laravel's event discovery does not register them twice.
- Avoid new migrations. If one is needed, name it database/migrations/2027_01_02_0500xx_*.php.
- Draw charts with inline SVG or CSS, without adding a JavaScript library.
- Use the exact route names below. The sidebar and existing pages already link to them once they exist.
- Talk to other modules through app/Contracts/ and app/Events/. You may read other modules' models and call the helper services named here without editing them.
- Revenue is the sum of ledger_entries.amount_minor by occurred_at in the workspace currency, so reversals reduce it.
- Write CSV files with App\Support\CsvCell::row so cells cannot run spreadsheet formulas.
- Tests must include permission checks and a cross-account check.
- Verify UI changes in a browser at desktop and mobile widths.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Entry points:
- /subscribers with the existing subscribers.* routes, guarded by subscribers.view.
- /audit with route name audit.index, guarded by audit.view.

Tasks:
- Add tabs on the subscriber page for sessions, payments, invoices, messages and notes. Show each tab only to users with its *.view permission. Respect Message::hiddenReason($viewer) for message bodies.
- Let staff with subscribers.update add notes to a subscriber using SubscriberNote.
- Let staff select subscribers on the subscriber list and send them a message. Validate the selection with App\Services\Messaging\MessageComposer::subscribers($ids) and redirect to messages.compose with ->withInput(['subscriber_ids' => $ids]), which preselects them in the existing compose flow. Require messages.send.
- Let staff compensate selected subscribers with App\Contracts\SubscriberService::compensate($subscriber, $minutes, $note) after a preview. Apply each run once. Require subscribers.change_expiry and reconfirm.
- Keep the existing Import and Export CSV links in the subscriber list header, and keep the existing links from the subscriber page to payments.index, sessions.index and messages.index with subscriber_id.
- Build a filterable audit log at audit.index with filters for action, record type, operator, source and date. Show the old and new values of an entry. AuditLog fields are user_id, source, action, subject_type, subject_id, old_values, new_values, context, ip_address and user_agent.
- Register audit routes in routes/modules/foundation.php. If you need a binding for the audit log, register it in SubscribersServiceProvider.

Owned files: routes/modules/subscribers.php, routes/modules/foundation.php, app/Providers/Modules/SubscribersServiceProvider.php, app/Http/Controllers/Subscribers/, app/Http/Controllers/Audit/, app/Services/Subscribers/, app/Services/Audit/, app/Jobs/Subscribers/, app/Models/Subscriber.php, app/Models/SubscriberNote.php, config/subscribers.php, resources/views/subscribers/, resources/views/audit/, tests/Feature/Subscribers/, tests/Feature/Audit/.

Acceptance checks:
- Each tab is hidden and inaccessible without its permission.
- Bulk compensation applies once even if the form is submitted twice.
- Audit filters work and show only the current workspace's entries.
- Existing subscriber tests and tests/Feature/Foundation/ still pass.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 6 integration (done)</summary>

Day 6 integration is done.

```text
Integrate Day 6 of the MACHO APP ISP billing system.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Work directly on cursor/billing-shared-schema-e14c. This is the only task allowed to push to it.
- Never touch master and never merge pull request #1, which proposes cursor/billing-shared-schema-e14c into master.
- Merge each area's pull request with git merge --no-ff <branch> -m "Merge pull request #<number> from DAMBA001/<branch>" so GitHub shows it as merged.
- Resolve conflicts, commit the integration fixes, and push cursor/billing-shared-schema-e14c once at the end.

Pull requests to integrate:
- Area 1, dashboard and analytics: #29 (cursor/reporting-analytics-7b5e)
- Area 2, search and exports: #28 (cursor/search-exports-d84b)
- Area 3, subscriber import: #31 (cursor/subscriber-import-62cc)
- Area 4, API and webhooks: #30 (cursor/developer-api-webhooks-5882)
- Area 5, subscriber profile and audit log: #27 (cursor/subscriber-profile-audit-6792)
If an area was rebuilt in a different pull request, use that one. If an area is missing, report it before integrating.

Steps:
1. Read each pull request description for integration notes.
2. Merge the five branches in order and resolve conflicts.
3. Confirm these routes exist: analytics.index, search.index, exports.index, exports.subscribers, exports.payments, imports.create, developer.index, api.v1.* and audit.index.
4. Check that the subscriber export filters still match the subscriber list filters after area 5's changes.
5. Add an Export CSV link on the sessions page to the sessions export route, shown only to users with sessions.view and reports.view.
6. Append the new environment variables from config/reporting.php, config/exchange.php, config/imports.php, config/developer.php and config/subscribers.php to .env.example as commented entries.
7. Add tests/Feature/Foundation/ReportingFlowTest.php covering the three acceptance checks below. Follow the style of tests/Feature/Foundation/OperationsFlowTest.php.
8. Run the full test suite, preferably on PostgreSQL, and fix failures.
9. In a browser, check the dashboard figures, analytics, sidebar search, exports, the import flow, the developer page, subscriber tabs, bulk actions and the audit log at desktop and mobile widths.
10. Update the progress and sprint status in README.md.
11. Push cursor/billing-shared-schema-e14c, confirm the five pull requests show as merged, update the title and description of #1, and wait for CI to pass.

Acceptance checks:
- Dashboard revenue matches the sum of ledger_entries for the same period.
- A 1,000-row subscriber import previews and completes.
- API tokens cannot read another ISP's data.
- CI is green on cursor/billing-shared-schema-e14c.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.
```

</details>

### Day 7 prompts

Day 6 is integrated. Areas 1 to 5 can run in parallel with separate file ownership, followed by the Day 7 integration.

<details>
<summary>Day 7 area 1: End-to-end tests</summary>

```text
Build Day 7 area 1, End-to-end tests, for the MACHO APP ISP billing system. Day 7 stabilizes the staging prototype and shows it working end to end.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day7/end-to-end-tests from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 7 rules:
- Start only after Day 6 has been integrated into cursor/billing-shared-schema-e14c. Check that analytics.index, imports.create and developer.index exist. If they do not, stop and report that Day 6 integration is still needed.
- Five Day 7 areas run in parallel: end-to-end tests, security fixes, UI fixes, onboarding checklist and platform admin, and staging deployment and handover. Change only the files this area owns. Describe any needed change elsewhere in your pull request.
- Do not add new product features beyond this area's tasks, and do not add Composer or npm dependencies.
- Do not deploy anywhere, create cloud resources or spend money.
- If a migration is needed, name it database/migrations/2027_01_03_0100xx_*.php.
- Keep the existing tests passing. Do not weaken or delete a test to make it pass.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/console.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, tests/TestCase.php and docs/BILLING_CONTRACTS.md.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. For file downloads use reconfirm:<landing route>. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Tasks:
- Add tests/Feature/EndToEnd/FullLoopTest.php. Drive the flow through HTTP routes as a new operator would:
  1. Register at /register with name, company_name, country_code, email and password, and verify the email.
  2. Create a package through packages.store.
  3. Add a router through routers.store and set up its connection through routers.setup and routers.services.
  4. Create a subscriber through subscribers.store and confirm RADIUS refuses the login.
  5. Start a mobile-money payment through payments.store and deliver the simulator callback twice.
  6. Confirm one ledger entry, one service extension and one payment SMS.
  7. Authorize and start a RADIUS session and see it on sessions.index.
  8. Check that dashboard revenue from analytics.dashboard matches the ledger.
  9. Travel past expiry, run the sessions:expire-subscribers schedule and confirm the session is disconnected and RADIUS refuses the next login.
- Add tests/Feature/EndToEnd/CustomerJourneyTest.php covering a captive portal purchase, a one-time voucher login, an invoice paid in part and in full, and a customer portal renewal and support ticket.
- Add tests/Feature/EndToEnd/TenantIsolationTest.php that creates two workspaces with billing data and checks that every module's show routes return 404 or 403 for the other workspace's records.
- Reuse the helpers in tests/Feature/Radius/BuildsRadius.php and tests/Feature/Portal/BuildsPortal.php, and follow tests/Feature/Foundation/BillingLoopTest.php, SalesFlowTest.php, OperationsFlowTest.php and ReportingFlowTest.php.
- If a test exposes a product bug, describe the bug and a suggested fix in your report. Mark that test incomplete with $this->markTestIncomplete() so CI stays green, and leave the fix to the integrator.
- Describe the covered flows and how to run them in docs/END_TO_END.md.

Owned files:
- tests/Feature/EndToEnd/
- docs/END_TO_END.md

Acceptance checks:
- The full loop from signup to payment, access and expiry passes on SQLite and PostgreSQL.
- A repeated payment callback renews the subscriber once.
- No module exposes another workspace's records.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 7 area 2: Security fixes</summary>

```text
Build Day 7 area 2, Security fixes, for the MACHO APP ISP billing system. Day 7 stabilizes the staging prototype and shows it working end to end.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day7/security-fixes from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 7 rules:
- Start only after Day 6 has been integrated into cursor/billing-shared-schema-e14c. Check that analytics.index, imports.create and developer.index exist. If they do not, stop and report that Day 6 integration is still needed.
- Five Day 7 areas run in parallel: end-to-end tests, security fixes, UI fixes, onboarding checklist and platform admin, and staging deployment and handover. Change only the files this area owns. Describe any needed change elsewhere in your pull request.
- Do not add new product features beyond this area's tasks, and do not add Composer or npm dependencies.
- Do not deploy anywhere, create cloud resources or spend money.
- If a migration is needed, name it database/migrations/2027_01_03_0200xx_*.php.
- Keep the existing tests passing. Do not weaken or delete a test to make it pass.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/console.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, tests/TestCase.php and docs/BILLING_CONTRACTS.md.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. For file downloads use reconfirm:<landing route>. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Tasks:
- Review the application for blocking security issues and fix the critical and high-severity ones. Cover:
  - Tenant isolation: queries that bypass BelongsToAccount, uses of TenantContext::acrossAccounts, and validation rules for related IDs that are not limited to the current account.
  - Authorization: every route in routes/modules/ and routes/web.php has a permission check, and sensitive actions use reconfirm. For file downloads use reconfirm:<landing route>.
  - Public routes in routes/public/: rate limiting, token entropy, callback signature checks and data exposure on the captive portal, customer portal, router setup download, RADIUS bridge and /api/v1.
  - Secrets: model serialization, logs, audit entries, exports, API responses and webhook payloads.
  - File uploads and downloads: logos, expense receipts, router backups and CSV imports.
  - Outbound requests: router endpoints and webhooks must not reach private addresses.
  - Output escaping: raw {!! !!} output in Blade views. Report any view fix for the UI area.
  - Dependencies: run composer audit and npm audit and report findings.
- Add a regression test in tests/Feature/Security/ for each fix.
- Add a test that walks the registered staff routes and fails when a module route has no permission middleware. Allow-list search.index and routes named platform.*, which use their own platform admin check.
- Write docs/SECURITY_REVIEW.md listing what was reviewed, what was fixed and what remains open with its severity.

Owned files:
- tests/Feature/Security/
- docs/SECURITY_REVIEW.md
- config/security.php
- config/router_access.php
- config/auth.php
- config/session.php
- routes/auth.php
- routes/api.php
- routes/public/
- routes/modules/ except routes/modules/onboarding.php and routes/modules/platform.php
- app/Http/Middleware/ except app/Http/Middleware/Platform/
- app/Http/Requests/
- app/Http/Controllers/ except app/Http/Controllers/Platform/ and app/Http/Controllers/Onboarding/
- app/Services/ except app/Services/Platform/ and app/Services/Workspace/ConsoleNavigation.php
- app/Jobs/
- app/Listeners/
- app/Models/
- app/Support/

Acceptance checks:
- Every fixed issue has a regression test.
- No known critical security issue remains open, or any that remains is listed with the reason.
- The full test suite passes.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 7 area 3: UI fixes</summary>

```text
Build Day 7 area 3, UI fixes, for the MACHO APP ISP billing system. Day 7 stabilizes the staging prototype and shows it working end to end.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day7/ui-fixes from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 7 rules:
- Start only after Day 6 has been integrated into cursor/billing-shared-schema-e14c. Check that analytics.index, imports.create and developer.index exist. If they do not, stop and report that Day 6 integration is still needed.
- Five Day 7 areas run in parallel: end-to-end tests, security fixes, UI fixes, onboarding checklist and platform admin, and staging deployment and handover. Change only the files this area owns. Describe any needed change elsewhere in your pull request.
- Do not add new product features beyond this area's tasks, and do not add Composer or npm dependencies.
- Do not deploy anywhere, create cloud resources or spend money.
- If a migration is needed, name it database/migrations/2027_01_03_0300xx_*.php.
- Keep the existing tests passing. Do not weaken or delete a test to make it pass.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/console.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, tests/TestCase.php and docs/BILLING_CONTRACTS.md.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. For file downloads use reconfirm:<landing route>. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Tasks:
- Open every console page, the captive portal and the customer portal in a browser at desktop (1440px) and mobile (390px) widths, with both empty and populated data.
- Check the console as owner, finance, support and technician. Look for links to pages the role cannot open, clipped tables, overflowing content, unreadable text, missing labels and broken empty states.
- Fix blocking and clearly visible layout and usability problems. Use macho-table-stacked and data-label for wide tables.
- Make sure forms show validation errors and keep entered values.
- Keep existing wording, links and attributes that tests rely on.
- Report needed controller or route changes in your report.
- Record what you checked and fixed in docs/UI_REVIEW.md.

Owned files:
- resources/views/ except resources/views/dashboard.blade.php, resources/views/foundation/, resources/views/layouts/, resources/views/platform/ and resources/views/onboarding/
- resources/css/app.css
- resources/js/
- docs/UI_REVIEW.md
- tests/Feature/Ui/

Acceptance checks:
- No reviewed page scrolls horizontally at 390px or clips its actions at 1440px.
- npm run build succeeds and the full test suite passes.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 7 area 4: Onboarding checklist and platform admin</summary>

```text
Build Day 7 area 4, Onboarding checklist and platform admin, for the MACHO APP ISP billing system. Day 7 stabilizes the staging prototype and shows it working end to end.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day7/onboarding-platform-admin from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 7 rules:
- Start only after Day 6 has been integrated into cursor/billing-shared-schema-e14c. Check that analytics.index, imports.create and developer.index exist. If they do not, stop and report that Day 6 integration is still needed.
- Five Day 7 areas run in parallel: end-to-end tests, security fixes, UI fixes, onboarding checklist and platform admin, and staging deployment and handover. Change only the files this area owns. Describe any needed change elsewhere in your pull request.
- Do not add new product features beyond this area's tasks, and do not add Composer or npm dependencies.
- Do not deploy anywhere, create cloud resources or spend money.
- If a migration is needed, name it database/migrations/2027_01_03_0400xx_*.php.
- Keep the existing tests passing. Do not weaken or delete a test to make it pass.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/console.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, tests/TestCase.php and docs/BILLING_CONTRACTS.md.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. For file downloads use reconfirm:<landing route>. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Tasks:
- Onboarding checklist: add a static checklist page at /getting-started with route name getting-started.index in routes/modules/onboarding.php, guarded by workspace.manage. The sidebar already links to it once the route exists.
- List the steps from first package to first paid test, each with a short explanation and a link: set up workspace branding (workspace.settings), create a package (packages.create), connect a router (routers.index), add a test subscriber (subscribers.create), configure payments (payments.gateway.edit), configure SMS (messages.provider.edit), take a test payment (payments.create), and check the subscriber is online (sessions.index).
- Create resources/views/onboarding/partials/dashboard.blade.php with a link to the checklist for users with workspace.manage. resources/views/dashboard.blade.php already includes it with @includeIf.
- Leave the existing monitoring setup at /setup unchanged.
- Platform admin: add routes at /platform named platform.*, starting with platform.index, in routes/modules/platform.php. That file already runs inside auth and verified, outside the workspace subscription check. The sidebar already shows a Platform admin link to platform admins once platform.index exists.
- Allow access only to active users with is_platform_admin set. Return 404 to everyone else. is_platform_admin is not mass-assignable, so add Artisan commands platform:grant-admin {email} and platform:revoke-admin {email} in app/Console/Commands/Platform/ and register them in PlatformServiceProvider.
- List workspaces with company name, slug, owner email, status, plan, and subscriber and router counts. Paginate and allow searching by name or slug. Count tenant records with TenantContext::acrossAccounts.
- Let a platform admin suspend a workspace by setting accounts.status to suspended and restore it to its previous status. PlanLimitService already denies access to suspended accounts. Require reconfirm and a reason. Prevent suspending the admin's own workspace.
- Record each suspension and restoration with AuditLogger inside TenantContext::runAs($workspace, ...), and keep the previous status in the audit context.

Owned files:
- routes/modules/platform.php
- routes/modules/onboarding.php
- app/Providers/Modules/PlatformServiceProvider.php
- app/Http/Controllers/Platform/
- app/Http/Controllers/Onboarding/
- app/Http/Middleware/Platform/
- app/Services/Platform/
- app/Console/Commands/Platform/
- config/platform.php
- resources/views/platform/
- resources/views/onboarding/
- resources/views/dashboard.blade.php
- resources/views/layouts/navigation.blade.php
- app/Services/Workspace/ConsoleNavigation.php
- tests/Feature/Workspace/ConsoleNavigationTest.php
- tests/Feature/Platform/
- docs/PLATFORM_ADMIN.md

Acceptance checks:
- Every checklist link opens for an owner.
- A workspace owner who is not a platform admin cannot reach /platform.
- Suspending a workspace locks its staff out of the console, and restoring it brings access back.
- Both actions appear in that workspace's audit log.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 7 area 5: Staging deployment and handover</summary>

```text
Build Day 7 area 5, Staging deployment and handover, for the MACHO APP ISP billing system. Day 7 stabilizes the staging prototype and shows it working end to end.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Create a new branch named day7/staging-handover from the latest origin/cursor/billing-shared-schema-e14c.
- Open one pull request with cursor/billing-shared-schema-e14c as its base.
- Do not merge any pull request. Do not push to cursor/billing-shared-schema-e14c or master.
- Get CI green on your pull request.

Day 7 rules:
- Start only after Day 6 has been integrated into cursor/billing-shared-schema-e14c. Check that analytics.index, imports.create and developer.index exist. If they do not, stop and report that Day 6 integration is still needed.
- Five Day 7 areas run in parallel: end-to-end tests, security fixes, UI fixes, onboarding checklist and platform admin, and staging deployment and handover. Change only the files this area owns. Describe any needed change elsewhere in your pull request.
- Do not add new product features beyond this area's tasks, and do not add Composer or npm dependencies.
- Do not deploy anywhere, create cloud resources or spend money.
- If a migration is needed, name it database/migrations/2027_01_03_0500xx_*.php.
- Keep the existing tests passing. Do not weaken or delete a test to make it pass.
- Leave these shared files alone: README.md, composer.*, package*.json, .github/, .env.example, bootstrap/app.php, bootstrap/providers.php, routes/web.php, routes/modules.php, routes/console.php, app/Contracts/, app/Data/, app/Events/, app/Enums/, app/Tenancy/, tests/TestCase.php and docs/BILLING_CONTRACTS.md.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. For file downloads use reconfirm:<landing route>. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Tasks:
- Write docs/STAGING.md as a complete guide for deploying cursor/billing-shared-schema-e14c to an Ubuntu server with Nginx, PHP-FPM 8.3, PostgreSQL 16, HTTPS, WireGuard and FreeRADIUS.
- Base it on docs/DEPLOYMENT.md, docs/VPS_PRODUCTION_DEPLOYMENT_RUNBOOK.md, docs/ROUTER_SETUP.md, docs/RADIUS.md, docs/ACCOUNT_SECURITY.md, docs/PAYMENTS.md, docs/MESSAGING.md, docs/HOTSPOT.md, docs/REPORTING.md, docs/IMPORTS.md and docs/API.md.
- Cover: installing dependencies and building assets, the .env settings for staging, migrations and PlanSeeder, storage:link, SMTP and php artisan macho:mail-check, a Supervisor worker for --queue=payments,network,messaging,default, the scheduler cron, the WireGuard interface and a narrow sudoers rule for wg, deploy/freeradius/install.sh with a local-only RADIUS bridge, firewall rules, backups and rollback.
- Explain that APP_ENV=staging keeps the payment and SMS simulators available when sandbox credentials are absent, while APP_ENV=production refuses simulators and fake router drivers.
- Add example configuration files under deploy/staging/ for Nginx, Supervisor and the environment variables, using placeholders only.
- Add a staging smoke-test checklist that walks from signup to payment, access and expiry on a RouterOS CHR virtual machine.
- Do not deploy anywhere, create cloud resources or spend money. State in docs/STAGING.md that the guide has not been run on a server.
- Write docs/HANDOVER.md covering what was built in each module with links to the module docs, how to run and test the project, the queues and scheduled tasks (list them with php artisan schedule:list), known limits, and the deferred work below.
- Known limits to carry over: payments and SMS were checked with simulators and faked sandbox responses; the WireGuard tunnel, RouterOS disconnects, router operations and the captive portal handoff need checking on a RouterOS virtual machine and physical hardware; live payments, a penetration test, a real pilot and legal review are still outstanding.
- Update docs/DEPLOYMENT.md and docs/PRODUCTION_ENV_CHECKLIST.md where they are out of date for the billing modules. Keep the strings "php artisan macho:check" and "php artisan macho:run-monitoring-scans" in docs/DEPLOYMENT.md, because tests check for them.

Deferred capabilities to list in docs/HANDOVER.md:
- Workspace, onboarding and console:
  - W03: Per-ISP subdomain and a switch to a new address that keeps the old one working
  - W09: Custom domains, in-app domain purchase, DNS record management and automatic HTTPS
  - W10: Installable operator app with back and refresh controls
  - W11: Interface and portal languages: English, French, Swahili, Bengali, Indonesian and Urdu
  - W12: In-app changelog with unread marker, monthly digest, feedback board with upvotes, and a year-in-review page
- Security, staff and audit:
  - S02: Passkeys
  - S04: New-device sign-in alerts and alerts for signs of staff misuse
  - S08: Read-only impersonation of staff and of a subscriber's portal view, with a visible banner
  - S11: Branches that group subscribers, staff and activity, with a combined owner view
- Packages:
  - P05: Sales schedules by time of day and weekday
  - P08: Off-peak speed boost applied to live sessions without disconnecting
  - P10: Free-trial eligibility per device and browser, with a repeat interval
  - P11: Package detail with 30-day revenue, and a printable hotspot price sign
  - P12: Advance notice to PPPoE subscribers before a price change
  - P13: Dual-currency price display for markets that need it
- Subscribers:
  - C08: Recurring add-ons with pause, resume and cancel
  - C10: Mid-cycle plan changes with proration, scheduled plan changes and first-cycle proration
  - C11: Contracts with commitment term, auto-renewal and early termination fee
  - C12: Billing and technical contacts with notification preferences, ID documents, and linked sub-accounts with a billing mode
  - C15: Custom subscriber segments for messaging
  - C16: Automatic pruning of inactive subscribers and a free trial for new PPPoE subscribers
  - C17: Weekend and holiday cut-off hold until the next business morning
  - C18: Live speed graph for a subscriber, including binding queues
- Access control and sessions:
  - A06: Disconnect until the next purchase
  - A10: Fallback RADIUS and a documented way for customers to keep connecting during an outage
- Routers:
  - R04: Support for low-end boards such as hAP lite, and up to 500 devices per workspace
  - R07: Diagnostics with passed and failed checks and one-click fixes
  - R09: Hotspot on/off, anti-sharing, hotspot timeouts, per-router portal theme and support number
  - R11: On-demand remote WinBox access and a proxied WebFig console with single-use links
  - R13: Router scheduler tasks, including scheduled reboots
  - R14: Outdated and vulnerable RouterOS warnings with a filter
  - R16: Multi-WAN load balancing and failover for 2 to 5 links, including PPPoE uplinks, with automatic rollback
  - R17: LibreQoS export
  - R18: TP-Link Omada and Ruijie hotspot access
- Monitoring, alerts and outages:
  - M02: Offline cause: power loss or lost internet
  - M04: Owner alerts for renewals and payments, expiry changes and payout failures
  - M07: Automatic outage compensation capped at remaining time, with an exportable credit log
  - M08: Shared upstream outage detection across ISPs
  - M09: Maintenance mode with hotspot screen, portal banner, automatic end and subscriber notices
  - M10: Public status page with per-router visibility and labels
  - M11: Wireless AP-chain outages linked to affected subscribers
- Payments:
  - Y09: Payment accounts per service and per router
  - Y11: Fixed outbound IP for providers that require allow-listing, and a provider go-live evidence pack
- Invoices and billing rules:
  - B06: Numbered credit notes with PDF, and excess credit moved to the wallet
  - B07: Quotes for leads or subscribers, sent by email or WhatsApp and converted to invoices
  - B08: Subscriber wallet credit with automatic renewal
  - B09: Reconnection fees and overdue penalties
  - B10: Service-impact indicator on unpaid invoices
  - B11: Loyalty points with earning rules by service and router, redemption for a package, and a report
- Expenses and accounting:
  - E02: Recurring expenses and automatic entries for platform and SMS costs
  - E04: Staff expense requests with approval
  - E05: Zoho Books and Sage sync for contacts, invoices, payments, credit notes and expenses
- Captive portal:
  - H06: Seasonal decorations that switch on by date
  - H08: Buying for another device by discovery or MAC entry
  - H09: TV payment page with remote-control navigation, status and renewal prompts
  - H10: Voucher balance lookup showing data and time left
  - H11: Promo banners as text, image or video with schedule, placement and view and click counts
  - H12: Ad-funded Wi-Fi with per-router enablement, location, daily limits, impressions and earnings
- Vouchers and agents:
  - V04: Import of existing codes with preview
  - V06: Voucher design templates with QR code and field toggles
  - V07: Lock a voucher to its first device, with reset
  - V08: Voucher agents with a reduced workspace, prepaid float and ledger
  - V09: Issue or assign batches against float, refund float for deleted unused codes, and sell single vouchers
  - V10: Agent sales reports, commissions based on issue price, and ledger export
- Customer portal:
  - U06: Immediate or scheduled plan switch
  - U07: Optional self-pause for PPPoE
  - U09: Home Wi-Fi settings, router restart and connected devices
  - U10: Subscriber mobile app
- Messaging:
  - G03: Bundle usage, bundle exhausted and fair-use warnings
  - G06: Overnight quiet hours for reminders
  - G08: WhatsApp sending with SMS fallback for automatic messages
  - G09: Scheduled and recurring SMS and email campaigns
  - G10: Platform-provided SMS with prepaid balance, top-up and low-balance alerts
  - G11: Sender ID request, payment and status tracking
- Support and sales:
  - T04: Incident grouping with cascading replies and status
  - T05: Checklists and checklist templates, saved replies and technician scheduling
  - T06: Customer ratings, ticket analytics and export
  - T07: AI ticket summary and reply draft
  - T08: Ticket attachments
  - L02: Pipeline metrics, filters and export
  - L03: Public and embeddable sign-up form, optionally linked from the hotspot
- Equipment, addressing and plant:
  - I03: Online monitoring of equipment through its router, with alerts
  - I05: IPv4 pools with reservations, next free address and clash detection
  - I06: Fiber map with nodes, routes, strands, ports and subscriber drops
  - I07: Downstream impact of a fiber fault and coverage zones with a coverage check
  - I08: SmartOLT connection, ONU authorization, signal and ONU actions
- Customer devices (TR-069):
  - D01: Per-workspace ACS credentials and enrollment by serial number
  - D02: Device status, optical signal, Wi-Fi networks, connected devices and PPPoE state
  - D03: Link to subscribers and push updated PPPoE credentials
  - D04: Refresh, reboot, Wi-Fi change, password change and factory reset, singly or in bulk
  - D05: Ping, traceroute and speed-test diagnostics
  - D06: Firmware library and rollouts with pause, resume and cancel
  - D07: Immediate command delivery through connection requests
- Reporting, search and data:
  - N04: Daily revenue against data used, revenue per GB, period comparison and drill-down
  - N05: Monthly targets and analytics export
  - N08: Import of PPPoE and hotspot users from a MikroTik, optionally disabling them on the router
  - N10: Import of opening balances and payment history, and a full workspace export
  - N11: Three-year retention of accounting records
- Automation and AI:
  - X04: In-app AI assistant over billing, subscriber, support and network data
  - X05: AI-proposed changes that run only after a permitted person confirms
  - X06: Per-ISP AI provider and key, daily usage limits, and Ask AI in search and router logs
  - X07: MCP server with API-key and OAuth connections
- Platform business:
  - Z01: Usage-based or flat platform invoices with a monthly minimum, trial, PDF and usage breakdown
  - Z02: Paying the platform invoice by mobile money, card or wallet, with prepaid credit, shortfall top-up and autopay
  - Z03: Renewal reminders, grace period, lockout after lapse and automatic restore
  - Z04: Billing-day change, anniversary discount, win-back offer and paid add-ons such as SmartOLT
  - Z06: Managed collections with an ISP wallet, withdrawals, fee bands and fraud alerts
  - Z07: Shared platform paybill payments routed to each ISP's account
  - Z08: ISP-to-ISP referral discounts
  - Z09: Affiliate and partner programme with referral links, tracking and payouts
  - Z10: Assisted till-number application request
- Integrations: every payment gateway other than iOtec and every SMS provider other than Africa's Talking, plus WhatsApp, per-ISP SMTP, Telegram, Zoho Books, Sage, SmartOLT, Omada, Ruijie and LibreQoS.

Owned files:
- docs/STAGING.md
- docs/HANDOVER.md
- docs/DEPLOYMENT.md
- docs/PRODUCTION_ENV_CHECKLIST.md
- deploy/staging/

Acceptance checks:
- docs/STAGING.md covers every service the billing loop needs.
- docs/HANDOVER.md lists the deferred capabilities and the remaining verification work.
- No real secrets or hostnames are committed, and tests/Feature/ProductionReadinessTest.php passes.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.

Pull request description:
Include what you built, the route names and their permissions, test results, any environment variables, new audit actions, and anything the integrator must connect after merging.
```

</details>

<details>
<summary>Day 7 integration</summary>

Run this after all five Day 7 pull requests are ready.

```text
Integrate Day 7 of the MACHO APP ISP billing system.

Repository: https://github.com/DAMBA001/macho-app
Integration branch: cursor/billing-shared-schema-e14c
Project: MACHO APP is a multi-tenant ISP billing system built with Laravel 13, PHP 8.3, Blade, Tailwind CSS and Alpine.js. Local tests use SQLite by default and CI runs them on PostgreSQL 16. Read docs/BILLING_CONTRACTS.md before changing code.

Branching:
- Work directly on cursor/billing-shared-schema-e14c. This is the only task allowed to push to it.
- Never touch master and never merge pull request #1, which proposes cursor/billing-shared-schema-e14c into master.
- Merge each area's pull request with git merge --no-ff <branch> -m "Merge pull request #<number> from DAMBA001/<branch>" so GitHub shows it as merged.
- Resolve conflicts, commit the integration fixes, and push cursor/billing-shared-schema-e14c once at the end.

Pull requests to integrate:
Find the five open pull requests into cursor/billing-shared-schema-e14c for the Day 7 areas: end-to-end tests, security fixes, UI fixes, onboarding checklist and platform admin, and staging deployment and handover. If an area is missing, report it before integrating.

Steps:
1. Read each pull request description for integration notes and reported bugs.
2. Merge in this order: security fixes, onboarding checklist and platform admin, UI fixes, end-to-end tests, staging deployment and handover. Resolve conflicts.
3. Fix the cross-area bugs and view or controller changes that the area pull requests reported.
4. Check that the new getting-started and platform routes satisfy the security route test, and re-enable any tests marked incomplete.
5. Update docs/HANDOVER.md and docs/STAGING.md with the final state, including the platform admin command and any remaining security findings.
6. Run the full test suite on PostgreSQL, python -m unittest discover -s scanner and npm run build.
7. In a browser, walk through signup, package, router, subscriber, payment, session and expiry, and check the getting-started page and the platform admin page.
8. Update README.md with the final sprint status and links to docs/STAGING.md and docs/HANDOVER.md.
9. Push cursor/billing-shared-schema-e14c, confirm the five pull requests show as merged, update the title and description of #1, and wait for CI to pass.
10. Do not deploy anywhere or spend money. Report what is verified and what still needs a staging server or a RouterOS virtual machine.

Acceptance checks:
- The whole flow from signup to payment, access and expiry passes in the end-to-end tests.
- No known critical security issues remain open.
- CI is green on cursor/billing-shared-schema-e14c.

Conventions:
- An ISP is an Account. Tenant models use BelongsToAccount. Run jobs, listeners, commands and callbacks inside App\Tenancy\TenantContext::runAs($account, fn () => ...). In tests, call app(TenantContext::class)->set($account) before querying tenant models outside a request.
- Money is stored as integer minor units in *_minor columns next to a currency. Use App\Support\Money. Times are stored in UTC and shown and grouped in accounts.timezone.
- Permissions are listed in app/Enums/Permission.php and granted by app/Enums/Role.php. Guard staff routes with can:<permission>. Add the reconfirm middleware to sensitive actions. Show revenue totals only to users with revenue.view.
- When validating a related ID, limit it to the current account. Plain exists: rules skip tenant scoping.
- Record changes with App\Contracts\AuditLogger::record($action, $subject, $old, $new, $context).
- Use the queues payments, network, messaging and default.
- Never put access passwords, voucher codes, gateway credentials or other secrets in reports, exports, API responses, webhook payloads or logs.
- Build staff pages with <x-app-layout> and the components in resources/views/components/ui/. Pass a label to x-ui.empty-state. For wide tables, add macho-table-stacked to the macho-table wrapper and a data-label to each cell so rows stack below 1280px.
- Use original interface, wording and code.

Setup and testing:
- Install with composer install and npm ci, copy .env.example to .env and run php artisan key:generate. PHP needs the gd, intl and bcmath extensions.
- Run php artisan test. If PostgreSQL is available, also run the suite against it by setting DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD and an empty DB_URL.
- For browser checks, run php artisan migrate, php artisan db:seed --class=PlanSeeder and php artisan macho:seed-demo, then php artisan serve with QUEUE_CONNECTION=sync and APP_ENV=local. Sign in as demo@macho.test with the password password. The demo workspace has no billing records, so create the packages and subscribers you need.
- tests/TestCase.php gives new accounts a subscription and pre-confirms the password in actingAs(). Set $subscribeNewAccounts = false on a test class to opt out of the subscription.
```

</details>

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
- Dashboard figures and analytics ([reporting](docs/REPORTING.md)), search and CSV exports ([exports](docs/EXPORTS.md)) and subscriber import ([imports](docs/IMPORTS.md)).
- A read-only API and signed webhooks ([API](docs/API.md)), subscriber profile tabs, bulk actions and an audit log.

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
- `/packages`, `/subscribers`, `/routers`, `/sessions`, `/payments`, `/invoices`, `/vouchers`, `/hotspot`, `/messages`, `/tickets`, `/leads`, `/expenses`, `/equipment`, `/customer-portal`, `/analytics`, `/exports`, `/imports`, `/audit` and `/developer`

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
