# VPS Production Deployment Runbook

This runbook is for a controlled MACHO APP / RouterWatch Pro deployment to a public VPS. It is documentation only. It does not provision a server, configure DNS, install RouterOS scripts, run scans, or change `.env`.

Use placeholders such as `your-domain.example`, `deploy`, `/var/www/macho-app`, and `macho_prod`. Do not paste real secrets into this file.

## Recommended Stack

- Ubuntu LTS VPS
- Nginx
- PHP-FPM matching the project PHP constraint, currently PHP 8.3 or newer
- Composer
- Node.js and npm for `npm ci` and `npm run build`
- MySQL or PostgreSQL
- Redis optional, recommended later for cache/queue at scale
- Supervisor for queue workers
- Cron for Laravel scheduler
- Let's Encrypt / Certbot for HTTPS
- Git-based deploy
- Backups for database, `.env`, storage, and logs

## Server Prerequisites

1. Create a non-root deploy user.
2. Add SSH key access for the deploy user.
3. Configure firewall rules for SSH, HTTP, and HTTPS.
4. Install Nginx, PHP-FPM, Composer, database server/client, Node.js, npm, Supervisor, and Certbot.
5. Install Laravel-friendly PHP extensions, adjusting names for your Ubuntu/PHP version:

```bash
sudo apt update
sudo apt install nginx supervisor certbot python3-certbot-nginx
sudo apt install php8.3-fpm php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath php8.3-intl php8.3-mysql php8.3-pgsql php8.3-sqlite3 php8.3-gd
```

## Domain And DNS

1. Choose a domain or subdomain, for example `routerwatch.your-domain.example`.
2. Create DNS `A` and/or `AAAA` records pointing to the VPS public IP.
3. Wait for DNS propagation before requesting HTTPS certificates.
4. Do not copy any local `127.0.0.1` endpoint into RouterOS scripts.

## Database Setup

Use a database name, username, and password generated for production. The values below are placeholders.

MySQL example:

```sql
CREATE DATABASE macho_prod CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'macho_user'@'localhost' IDENTIFIED BY 'replace-with-strong-password';
GRANT ALL PRIVILEGES ON macho_prod.* TO 'macho_user'@'localhost';
FLUSH PRIVILEGES;
```

PostgreSQL example:

```bash
sudo -u postgres createuser --pwprompt macho_user
sudo -u postgres createdb -O macho_user macho_prod
```

## Clone And Install

```bash
sudo mkdir -p /var/www/macho-app
sudo chown deploy:www-data /var/www/macho-app
cd /var/www
git clone <repo-url> macho-app
cd /var/www/macho-app
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```

## Production Environment File

Create the production `.env` on the server only. Never commit it.

```bash
cp .env.example .env
nano .env
```

Use placeholder-shaped values like:

```dotenv
APP_NAME="MACHO APP"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.example

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=macho_prod
DB_USERNAME=macho_user
DB_PASSWORD=replace-with-strong-password

CACHE_STORE=file
SESSION_DRIVER=database
QUEUE_CONNECTION=database
MIKROTIK_SCANNER_MODE=mock
PYTHON_BINARY=/usr/bin/python3
```

Generate an app key only if the production `.env` does not already have one:

```bash
php artisan key:generate
```

## Laravel Setup Commands

```bash
php artisan migrate --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Set safe ownership and writable paths:

```bash
sudo chown -R deploy:www-data /var/www/macho-app
sudo chmod -R ug+rwX /var/www/macho-app/storage /var/www/macho-app/bootstrap/cache
```

## Nginx Server Block

Example only. Replace placeholders before use.

```nginx
server {
    listen 80;
    server_name your-domain.example;
    root /var/www/macho-app/public;

    index index.php index.html;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

Enable and reload:

```bash
sudo ln -s /etc/nginx/sites-available/macho-app /etc/nginx/sites-enabled/macho-app
sudo nginx -t
sudo systemctl reload nginx
```

## HTTPS Certificate

After DNS points to the VPS:

```bash
sudo certbot --nginx -d your-domain.example
sudo systemctl reload nginx
```

Confirm `APP_URL=https://your-domain.example` after HTTPS is active.

## Laravel Scheduler Cron

Install under the deploy user:

```bash
crontab -e
```

Add:

```cron
* * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1
```

For this app, `/path/to/artisan` is usually `/var/www/macho-app/artisan`.

## Queue Worker With Supervisor

Example `/etc/supervisor/conf.d/macho-app-worker.conf`:

```ini
[program:macho-app-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/macho-app/artisan queue:work --queue=payments,network,messaging,default --sleep=3 --tries=3 --timeout=90
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=deploy
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/macho-app/storage/logs/worker.log
stopwaitsecs=120
```

Reload Supervisor:

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status
```

## Deployment Or Update Commands

```bash
cd /var/www/macho-app
php artisan down
git pull --ff-only
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan up
sudo supervisorctl restart macho-app-worker:*
```

## Rollback Checklist

- Put the app in maintenance mode if needed.
- Revert to the previous known-good Git revision.
- Run `composer install --no-dev --optimize-autoloader` if dependencies changed.
- Restore previous built assets if needed.
- Restore the latest database backup if a migration rollback is unsafe.
- Run cache commands again.
- Restart PHP-FPM and Supervisor workers.
- Verify `/health` and key authenticated pages.

## Backup Checklist

- Database dump on a schedule.
- Copy of production `.env` stored in a secure secret vault, not Git.
- `storage/app` and any uploaded/report files.
- Nginx site config and Supervisor config.
- Off-server backup retention and restore drills.

## Log Locations

- Laravel: `/var/www/macho-app/storage/logs/laravel.log`
- Queue worker: `/var/www/macho-app/storage/logs/worker.log`
- Nginx access/error logs: `/var/log/nginx/`
- PHP-FPM logs: distribution-specific, usually under `/var/log/php*/`
- Supervisor logs: `/var/log/supervisor/`

## First Smoke Test Checklist

1. `curl https://your-domain.example/health`
2. `php artisan macho:production-smoke-test`
3. `php artisan macho:deployment-readiness`
4. Sign in to the deployed app.
5. Open `/sites/9#push-snapshot-monitoring` or the target production site page.
6. Confirm public HTTPS readiness no longer reports `127.0.0.1`.
7. Rotate or generate push tokens after deployment.
8. Copy RouterOS scripts only from the deployed HTTPS app.
9. Start any field MikroTik work with heartbeat script verification only.
