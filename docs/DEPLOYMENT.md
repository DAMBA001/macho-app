# MACHO APP Deployment Guide

MACHO APP is a Laravel SaaS-style tool for ISP operators managing MikroTik gateways, AP inventory, AP chains, scans, alerts, reports, team roles, and continuous monitoring.

## Requirements

- PHP 8.3 or newer with common Laravel extensions.
- Composer.
- Node.js and npm for Vite assets.
- A supported database such as MySQL/MariaDB, PostgreSQL, or SQLite for small/local installs.
- Python 3 for real MikroTik scanning.
- Paramiko for real scanner mode:
  ```bash
  python -m pip install paramiko
  ```
- A web server configured for Laravel's `public` directory.

## Installation

```bash
composer install --no-dev --optimize-autoloader
npm install
npm run build
cp .env.example .env
php artisan key:generate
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

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=macho_app
DB_USERNAME=macho_app
DB_PASSWORD=change-me

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database

MIKROTIK_SCANNER_MODE=mock
PYTHON_BINARY=python
```

Use `MIKROTIK_SCANNER_MODE=mock` until the server is ready for real read-only MikroTik scanning. Use `MIKROTIK_SCANNER_MODE=real` only after Python and Paramiko are installed.

## Database

Run migrations and seed plans:

```bash
php artisan migrate --force
php artisan db:seed --class=PlanSeeder --force
```

Do not run `migrate:fresh` in production.

## Demo Data

MACHO APP includes a local/sandbox demo account command:

```bash
php artisan macho:seed-demo
```

Do not seed demo data on production unless you are intentionally preparing a sandbox or sales demo environment. The demo account uses fictional data and a known password for easy walkthroughs.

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

If you change environment values, clear and rebuild caches:

```bash
php artisan config:clear
php artisan config:cache
```

## Queue and Scheduler

Router scans run on the `network` queue. If `QUEUE_CONNECTION=database`, run a queue worker that listens to it:

```bash
php artisan queue:work --queue=network,default --tries=3
```

Routers must use a public address and an allowed SSH port. Set `MIKROTIK_ALLOWED_NETWORKS` to open a management VPN range and `MIKROTIK_ALLOWED_PORTS` to change the allowed ports. The first successful connection pins the router's SSH host key. If a router is replaced, clear the pin with `php artisan macho:reset-ssh-host-key {id}`.

Continuous monitoring is scheduled through Laravel's scheduler. Production needs a cron entry that runs Laravel's scheduler every minute:

```bash
* * * * * cd /path/to/macho-app && php artisan schedule:run >> /dev/null 2>&1
```

Manual scheduler check:

```bash
php artisan schedule:run
```

Manual monitoring scan command:

```bash
php artisan macho:run-monitoring-scans
```

## Readiness Check

Run:

```bash
php artisan macho:check
php artisan macho:scanner-check
```

This checks APP_KEY, database connectivity, scanner configuration, active plans, and writable storage/cache directories.
It also checks required tables and the public landing, setup, and health routes without changing application or router state.

## Real MikroTik Scanner Safety

Real scanner mode is read-only. It must only run these MikroTik commands:

- `/system identity print`
- `/system resource print`
- `/interface print terse`
- `/interface ethernet print terse`
- `/interface bridge host print terse`
- `/ip dhcp-server lease print terse`
- `/ip arp print terse`

Use a dedicated restricted MikroTik user where possible. Do not grant write/configuration permissions.

## Testing

```bash
php artisan test
```

## Backups

- Back up the database before every deployment.
- Back up `.env` securely outside the repository.
- Back up uploaded/storage data if the deployment uses persistent local storage.
- Test restore procedures before relying on backups.

## Security Notes

- Set `APP_DEBUG=false` in production.
- Use a strong generated `APP_KEY`.
- Serve the app over HTTPS.
- Keep `.env` out of source control.
- Restrict server SSH and database access.
- Use read-only MikroTik credentials for scanner access.
- Do not expose MikroTik passwords in logs, views, or command-line arguments.
