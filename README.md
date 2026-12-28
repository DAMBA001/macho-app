# MACHO APP

MACHO APP helps ISP operators manage MikroTik gateways, scan for access points, confirm AP inventory, build AP chains, detect likely fault paths, monitor sites, review alerts, export reports, and manage team access by role.

## Public product site and local demo

The public landing page is available at `/`, with lightweight product pages at `/features`, `/pricing`, and `/about`. These routes expose product information only; operational routes remain authenticated.

For local/demo usage, seed the demo account and sign in with `demo@macho.test` / `password`. These credentials are for local/demo environments only and must not be used in production.

New owner/admin accounts can follow `/setup`: create a site, add a dedicated read-only MikroTik gateway, test connection, scan, field-verify APs, enter physical chain order, and run Fault Check.

## Current Features

- Breeze authentication with account/team scoping, email verification and two-factor authentication ([details](docs/ACCOUNT_SECURITY.md)).
- Sites and MikroTik gateway management.
- Mock Scan for APs for local development.
- Real read-only MikroTik scanner foundation.
- Scan results, confirmed AP inventory, and ignore/confirm workflows.
- AP Chain Builder and fault detection.
- Scan history, activity timeline, alerts, billing/plan limits, onboarding, continuous monitoring, reports/CSV exports, visual network maps, team members, and role-based access.

## Business and subscription readiness

MACHO APP uses three product tiers consistently across seed data, billing, and public pricing:

- Starter: first monitored site, 1 site, 1 MikroTik gateway, 20 confirmed APs, manual/read-only scan workflow.
- Growth ISP: expanding operators, 3 sites, 3 MikroTik gateways, 50 confirmed APs, continuous monitoring and alerts.
- Pro ISP: multi-site operators, 10 sites, 5 MikroTik gateways, 200 confirmed APs, monitoring, alerts, and reports.

Payment integration is not connected yet. Billing surfaces plan usage, subscription status, capacity warnings, and upgrade/contact-sales placeholders only.

The free scan is one per MikroTik fingerprint, not just one per email/account. Changing account details should not bypass fingerprint protection. Demo credentials remain local/demo only.

## Notification readiness

In-app alerts are active today through `/alerts`. Email, WhatsApp, SMS, and push/mobile notifications are placeholders only and are not connected to external providers yet. See [docs/NOTIFICATION_READINESS.md](docs/NOTIFICATION_READINESS.md) for the future escalation plan and safety notes.

## Mobile and PWA readiness

MACHO APP is a mobile-friendly web app with lightweight PWA metadata, a web app manifest, and a safe SVG app icon. No service worker or push notification provider is connected yet, and authenticated pages are not intentionally cached for offline use. See [docs/MOBILE_PWA_READINESS.md](docs/MOBILE_PWA_READINESS.md).

## Local Setup With Laragon / Git Bash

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

Use this PHP binary on this machine:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe
```

## Common Commands

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan serve
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan migrate
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan test
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan macho:check
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan macho:run-monitoring-scans
```

Clear local caches:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan config:clear
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan route:clear
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan view:clear
```

## Scanner Modes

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

Real scanner mode is read-only and must not be extended with MikroTik write/configuration commands.

## Testing

Run the full test suite:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan test
```

Focused examples:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan test tests/Feature/SecurityHardeningTest.php
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan test tests/Feature/ReportTest.php
```

## Demo Mode

For local testing or an MVP walkthrough, seed the safe demo account:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan macho:seed-demo
```

Demo login:

- Email: `demo@macho.test`
- Password: `password`

Pages to review:

- `/dashboard`
- `/sites`
- `/access-points`
- `/chains`
- `/faults`
- `/alerts`
- `/reports`

Demo data is for local/testing/sandbox use only. It creates a fictional company, demo gateways, AP chains, scans, alerts, reports, and fault detections.

To remove only the demo account and demo-owned records:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe artisan macho:reset-demo
```

The reset command targets only `demo@macho.test` / `Makarios Fastnet Demo`.

## Deployment

See [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

Before production deployment or a GitHub push, follow [docs/PRODUCTION_CHECKLIST.md](docs/PRODUCTION_CHECKLIST.md) and [docs/GITHUB_PUSH_CHECKLIST.md](docs/GITHUB_PUSH_CHECKLIST.md).

## Demo and Showcase

Use the local/demo account only after `php artisan macho:seed-demo`; `demo@macho.test` / `password` are not production credentials. For a structured presentation, use the [demo script](docs/DEMO_SCRIPT.md), [product one-pager](docs/PRODUCT_ONE_PAGER.md), [screenshot checklist](docs/SCREENSHOT_CHECKLIST.md), [customer pitch](docs/CUSTOMER_PITCH.md), and [investor/mentor pitch](docs/INVESTOR_PITCH.md).
