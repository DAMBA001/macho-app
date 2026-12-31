# MACHO APP Deployment Guide

MACHO APP is a multi-tenant Laravel platform for ISP operators. It covers subscribers, packages, payments, invoices, vouchers, RADIUS access control, captive and customer portals, SMS and operations, alongside MikroTik gateway monitoring, AP inventory, AP chains, scans, alerts and reports.

For a step-by-step staging installation, follow [STAGING.md](STAGING.md). Environment values are listed in [PRODUCTION_ENV_CHECKLIST.md](PRODUCTION_ENV_CHECKLIST.md). The current build is a staging prototype; see [HANDOVER.md](HANDOVER.md) for its known limits.

## Requirements

- PHP 8.3 or newer with the `bcmath`, `curl`, `gd`, `intl`, `mbstring`, `pdo_pgsql`, `sodium`, `xml` and `zip` extensions. `sodium` creates WireGuard keys and `gd` handles logos in PDFs.
- Composer.
- Node.js 22 and npm for Vite assets.
- PostgreSQL 16, which CI tests against. SQLite is suitable for local development.
- A web server configured for Laravel's `public` directory and served over HTTPS.
- An SMTP provider for email verification, password resets and staff invitations.
- A queue worker and a cron entry for the Laravel scheduler.
- WireGuard and FreeRADIUS 3.2 on the same server for router connections and subscriber access.
- Python 3 and Paramiko for real MikroTik monitoring scans:
  ```bash
  python3 -m pip install 'paramiko>=5.1,<6'
  ```

## Installation

```bash
cp .env.example .env
composer install --no-dev --optimize-autoloader
php artisan key:generate
npm ci
npm run build
```

For this Laragon machine, the PHP binary is:

```bash
/c/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe
```

## Environment Setup

Set production values in `.env`:

```env
APP_NAME="MACHO APP"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.example

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=macho_app
DB_USERNAME=macho_app
DB_PASSWORD=change-me

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=180

MAIL_MAILER=smtp
MAIL_HOST=smtp.your-provider.example
MAIL_PORT=587
MAIL_FROM_ADDRESS=no-reply@your-domain.example

NETWORK_WIREGUARD_DRIVER=command
NETWORK_WIREGUARD_COMMAND="sudo -n /usr/bin/wg"
NETWORK_WIREGUARD_ENDPOINT_HOST=vpn.your-domain.example
NETWORK_ROUTER_CLIENT=api
RADIUS_BRIDGE_SECRET=replace-with-generated-secret
RADIUS_BRIDGE_ALLOWED_IPS=127.0.0.1
SESSIONS_DISCONNECT_DRIVER=udp

MIKROTIK_SCANNER_MODE=mock
PYTHON_BINARY=/usr/bin/python3
```

`APP_ENV=production` refuses the payment and SMS simulators and the fake router drivers. Use `APP_ENV=staging` on a staging server to keep the simulators available when sandbox credentials are absent.

Use `MIKROTIK_SCANNER_MODE=mock` until the server is ready for real read-only MikroTik scanning. Use `MIKROTIK_SCANNER_MODE=real` only after Python and Paramiko are installed.

## Database

Run migrations and seed plans:

```bash
php artisan migrate --force
php artisan db:seed --class=PlanSeeder --force
```

New workspaces start on a Starter trial. Do not run `migrate:fresh` in production.

## Demo Data

MACHO APP includes a local/sandbox demo account command:

```bash
php artisan macho:seed-demo
```

The demo account uses fictional data and a known password for easy walkthroughs. Seeding it and signing in with it are refused when `APP_ENV=production`. Do not seed it on a public staging server.

To remove only the demo account in non-production:

```bash
php artisan macho:reset-demo
```

In production, the reset command refuses to run unless `--force` is supplied.

## Storage, Cache, and Assets

```bash
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
npm run build
```

`storage:link` serves workspace logos. Router backups, subscriber import uploads and expense receipts stay in private folders under `storage/app`. Allow uploads of at least 5 MB in PHP and the web server for expense receipts.

If you change environment values, clear and rebuild caches and restart the workers:

```bash
php artisan config:clear
php artisan config:cache
php artisan queue:restart
```

## Email

```bash
php artisan macho:mail-check --to=you@your-domain
```

See [ACCOUNT_SECURITY.md](ACCOUNT_SECURITY.md).

## Queue and Scheduler

Billing and monitoring work runs on four queues: `payments`, `network`, `messaging` and `default`. Run a supervised queue worker that listens to all of them:

```bash
php artisan queue:work --queue=payments,network,messaging,default --tries=3 --timeout=120
```

Keep `DB_QUEUE_RETRY_AFTER` longer than the longest job timeout, which is 120 seconds.

Expiry, stale-session cleanup, router status checks, payment polling, reminders, recurring invoices and continuous monitoring are scheduled through Laravel's scheduler. Production needs a cron entry that runs Laravel's scheduler every minute:

```bash
* * * * * cd /path/to/macho-app && php artisan schedule:run >> /dev/null 2>&1
```

List the scheduled tasks:

```bash
php artisan schedule:list
```

Manual scheduler check:

```bash
php artisan schedule:run
```

Manual monitoring scan command:

```bash
php artisan macho:run-monitoring-scans
```

[HANDOVER.md](HANDOVER.md#queues) lists every job and scheduled task.

## Routers and RADIUS

- Create the WireGuard interface with the first address of `NETWORK_TUNNEL_RANGE` and open its UDP port.
- Let the web, queue and scheduler processes run `wg set` and `wg show` on that interface through a narrow sudoers rule.
- Install the FreeRADIUS bridge with `deploy/freeradius/install.sh` and serve `/api/radius` only on a local address.
- Allow RADIUS ports 1812 and 1813 only on the tunnel interface.
- Pass the `Authorization` header to PHP so the RADIUS bridge and `/api/v1` can authenticate requests.

See [ROUTER_SETUP.md](ROUTER_SETUP.md) and [RADIUS.md](RADIUS.md).

Routers added to the platform must use a public address and an allowed SSH port. Set `MIKROTIK_ALLOWED_NETWORKS` to open a management VPN range and `MIKROTIK_ALLOWED_PORTS` to change the allowed ports. The first successful SSH connection pins the router's SSH host key. If a router is replaced, clear the pin with `php artisan macho:reset-ssh-host-key {id}`.

## Payments, SMS and Portals

- Configure payment and SMS credentials per workspace in the console, or server-wide in `.env`. Register the callback URLs shown on those settings pages. See [PAYMENTS.md](PAYMENTS.md) and [MESSAGING.md](MESSAGING.md).
- The captive portal, customer portal and router setup download use `APP_URL` unless `HOTSPOT_PORTAL_URL`, `PORTAL_URL` or `NETWORK_SETUP_BASE_URL` is set. See [HOTSPOT.md](HOTSPOT.md) and [PORTAL.md](PORTAL.md).
- Webhooks need outbound HTTPS access. See [API.md](API.md).

## Readiness Check

Run:

```bash
php artisan macho:check
php artisan macho:mail-check
php artisan macho:scanner-check
```

`macho:check` checks APP_KEY, database connectivity, scanner configuration, active plans, and writable storage/cache directories.
It also checks required tables and the public landing, setup, and health routes without changing application or router state. It does not check the billing services, so also complete the smoke test in [STAGING.md](STAGING.md).

## Real MikroTik Scanner Safety

Real scanner mode is read-only. It must only run these MikroTik commands:

- `/system identity print`
- `/system resource print`
- `/interface print terse`
- `/interface ethernet print terse`
- `/interface bridge host print terse`
- `/ip dhcp-server lease print terse`
- `/ip arp print terse`

Use a dedicated restricted MikroTik user where possible. Do not grant write/configuration permissions to scanner credentials.

Router configuration for billing goes through the separate managed router connection described in [ROUTER_SETUP.md](ROUTER_SETUP.md).

## Testing

```bash
php artisan test
```

## Backups

- Back up the database before every deployment.
- Back up `.env` securely outside the repository. Stored credentials cannot be decrypted without its `APP_KEY`.
- Back up `storage/app`, which holds logos, router backups and expense receipts.
- Back up the WireGuard interface configuration and the FreeRADIUS settings.
- Test restore procedures before relying on backups.

## Security Notes

- Set `APP_DEBUG=false` in production.
- Use a strong generated `APP_KEY`.
- Serve the app over HTTPS.
- Keep `.env` out of source control.
- Restrict server SSH and database access.
- Keep `/api/radius` and the RADIUS ports off the public internet.
- Use read-only MikroTik credentials for scanner access.
- Do not expose MikroTik passwords in logs, views, or command-line arguments.
