# Production Environment Checklist

This checklist documents production `.env` values for MACHO APP, including the billing modules. For staging, use [STAGING.md](STAGING.md) and [`deploy/staging/env.example`](../deploy/staging/env.example). Use placeholder values only in docs. Never commit a real `.env`, APP_KEY, database password, push token, token hash, or decrypted secret.

## Required Application Values

```dotenv
APP_NAME="MACHO APP"
APP_ENV=production
APP_KEY=base64:replace-with-generated-production-key
APP_DEBUG=false
APP_URL=https://your-domain.example
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=info
```

Notes:

- Generate `APP_KEY` on the server if it does not already exist. Do not replace it later, because stored credentials are encrypted with it.
- `APP_ENV=production` refuses the payment and SMS simulators and the fake router drivers.
- Keep `APP_DEBUG=false` on public servers.
- `APP_URL` must be the public HTTPS domain before copying RouterOS push scripts, router setup commands or portal links.
- Do not use `http://127.0.0.1:8080` or any local endpoint for field MikroTik scripts.

## Database Values

Use PostgreSQL 16, the database CI tests against, with production-only credentials.

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=macho_prod
DB_USERNAME=macho_user
DB_PASSWORD=replace-with-strong-password
```

## Cache, Session, And Queue

```dotenv
CACHE_STORE=database
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=180
FILESYSTEM_DISK=local
```

Notes:

- Use a cache store that supports locks. Schedules and several jobs rely on them.
- Run a worker with `--queue=payments,network,messaging,default`.
- Keep `DB_QUEUE_RETRY_AFTER` above the longest job timeout of 120 seconds.

Redis can be introduced later:

```dotenv
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
```

## Platform Email

Email verification, password resets, staff invitations, router alerts and the daily sales email need a working SMTP provider. Do not commit credentials.

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.your-provider.example
MAIL_PORT=587
MAIL_USERNAME=your-smtp-username
MAIL_PASSWORD=your-smtp-password
MAIL_TIMEOUT=10
MAIL_FROM_ADDRESS=no-reply@your-domain.example
MAIL_FROM_NAME="${APP_NAME}"
MAIL_REPLY_TO_ADDRESS=support@your-domain.example
```

Use `MAIL_SCHEME=smtps` with port 465 if your provider requires implicit TLS. Verify with `php artisan macho:mail-check --to=you@your-domain`. See [ACCOUNT_SECURITY.md](ACCOUNT_SECURITY.md).

## Account Security And Workspace

```dotenv
REGISTRATION_PER_MINUTE=5
REGISTRATION_PER_HOUR=20
RECONFIRM_TIMEOUT=900
PLATFORM_TRIAL_DAYS=30
STAFF_INVITATION_EXPIRES_HOURS=72
WORKSPACE_LOGO_DISK=public
SUBSCRIBER_ACCOUNT_PREFIX=SUB-
```

`WORKSPACE_LOGO_DISK=public` needs `php artisan storage:link`.

## Router Connections

```dotenv
NETWORK_WIREGUARD_DRIVER=command
NETWORK_WIREGUARD_INTERFACE=wg0
NETWORK_WIREGUARD_COMMAND="sudo -n /usr/bin/wg"
NETWORK_WIREGUARD_ENDPOINT_HOST=vpn.your-domain.example
NETWORK_WIREGUARD_ENDPOINT_PORT=51820
NETWORK_TUNNEL_RANGE=10.200.0.0/16
NETWORK_SETUP_ALLOW_HTTP=false
NETWORK_ROUTER_CLIENT=api
NETWORK_RADIUS_ADDRESS=10.200.0.1
NETWORK_STATUS_CHECKS=true
NETWORK_BACKUP_DISK=local
```

Notes:

- `NETWORK_WIREGUARD_ENDPOINT_HOST` is required. Router setup fails without it.
- `NETWORK_SETUP_BASE_URL` defaults to `APP_URL` and must be HTTPS.
- `NETWORK_WIREGUARD_COMMAND` must match the sudoers rule for `wg`.
- Fake drivers are refused in production.
- See [ROUTER_SETUP.md](ROUTER_SETUP.md) and [ROUTER_OPERATIONS.md](ROUTER_OPERATIONS.md) for every `NETWORK_*` setting.

## RADIUS And Sessions

```dotenv
RADIUS_BRIDGE_SECRET=replace-with-64-hex-characters
RADIUS_BRIDGE_ALLOWED_IPS=127.0.0.1
RADIUS_STALE_CLEANUP=true
RADIUS_ENFORCE_ASSIGNED_ROUTER=true
SESSIONS_DISCONNECT_DRIVER=udp
SESSIONS_EXPIRY_ENABLED=true
SESSIONS_RESUME_ENABLED=true
```

Notes:

- Generate `RADIUS_BRIDGE_SECRET` with `openssl rand -hex 32` and give the same value to `deploy/freeradius/install.sh`. The bridge answers 503 while it is empty.
- Set `RADIUS_BRIDGE_ALLOWED_IPS`. When it is empty, any address that reaches the bridge may try the secret.
- The fake disconnect driver is refused in production.
- See [RADIUS.md](RADIUS.md).

## Payments

```dotenv
IOTEC_CLIENT_ID=replace-with-iotec-client-id
IOTEC_CLIENT_SECRET=replace-with-iotec-client-secret
IOTEC_WALLET_ID=replace-with-iotec-wallet-id
IOTEC_CALLBACK_SECRET=replace-with-iotec-callback-secret
PAYMENTS_POLLING_ENABLED=true
```

Notes:

- These server-wide credentials are optional. Each workspace can save its own under **Payments → Gateway settings**.
- In production the simulator is refused, so a workspace without credentials cannot start mobile-money payments.
- The iOtec adapter only sends collections in the `ITX` test currency. Live payments are not supported yet.
- See [PAYMENTS.md](PAYMENTS.md).

## SMS Messaging

```dotenv
MESSAGING_AFRICASTALKING_API_KEY=replace-with-africastalking-key
MESSAGING_AFRICASTALKING_USERNAME=sandbox
MESSAGING_REMINDERS_ENABLED=true
MESSAGING_REMINDER_HOURS=24
```

Notes:

- The server-wide key is optional. Each workspace can save its own at `/messages/provider`.
- In production the simulator is refused, and automatic notifications are skipped until a provider is configured.
- The Africa's Talking adapter only uses the sandbox.
- See [MESSAGING.md](MESSAGING.md).

## Portals, Vouchers And Invoices

```dotenv
HOTSPOT_PORTAL_URL="${APP_URL}"
PORTAL_URL="${APP_URL}"
PORTAL_ENABLED_BY_DEFAULT=true
VOUCHERS_EXPIRY_ENABLED=true
INVOICING_PREFIX=INV-
INVOICING_TAX_RATE_BPS=0
INVOICING_DUE_DAYS=7
INVOICING_RECURRING_ENABLED=true
```

See [HOTSPOT.md](HOTSPOT.md), [PORTAL.md](PORTAL.md), [VOUCHERS.md](VOUCHERS.md) and [INVOICING.md](INVOICING.md).

## Operations, Reporting And Data Exchange

```dotenv
OPERATIONS_RECEIPT_MAX_KB=5120
REPORTING_DAILY_SALES_ENABLED=true
REPORTING_DAILY_SALES_HOUR=7
EXCHANGE_EXPORT_MAX_ROWS=50000
IMPORTS_DISK=local
IMPORTS_MAX_ROWS=5000
IMPORTS_MAX_KILOBYTES=2048
```

Notes:

- Keep `IMPORTS_DISK` and `NETWORK_BACKUP_DISK` on a private disk.
- Leave `OPERATIONS_RECEIPT_PATH` unset to store expense receipts in `storage/app/operations`.
- PHP and the web server must accept uploads as large as `OPERATIONS_RECEIPT_MAX_KB`.
- See [OPERATIONS.md](OPERATIONS.md), [REPORTING.md](REPORTING.md), [EXPORTS.md](EXPORTS.md) and [IMPORTS.md](IMPORTS.md).

## API And Webhooks

```dotenv
DEVELOPER_API_RATE_LIMIT=120
DEVELOPER_API_FAILED_AUTH_LIMIT=30
DEVELOPER_WEBHOOK_PORTS=443,8443
DEVELOPER_WEBHOOK_RETENTION_DAYS=30
```

The web server must pass the `Authorization` header to PHP. See [API.md](API.md).

## Monitoring Scanner Values

```dotenv
MIKROTIK_SCANNER_MODE=mock
PYTHON_BINARY=/usr/bin/python3
MIKROTIK_ALLOWED_NETWORKS=10.200.0.0/16
MIKROTIK_ALLOWED_PORTS=22,2222
```

Notes:

- Keep scanner mode `mock` until production pull-scan readiness is intentionally reviewed.
- Push snapshot ingestion does not require exposing SSH publicly.
- If scheduled pull scans are later enabled, confirm Python and scanner dependencies on the VPS with read-only tooling.
- `MIKROTIK_ALLOWED_NETWORKS` lists the private ranges routers may be added with.
- Do not store RouterOS passwords in docs.

## Production Safety Reminders

- Never commit `.env`.
- Never paste real secrets into Markdown docs, tickets, screenshots, or chat.
- Rotate push tokens after moving from local development to production.
- Local `127.0.0.1` endpoints must not be copied into RouterOS scripts.
- Copy RouterOS scripts only from the deployed HTTPS app.
- Keep all RouterOS scheduler/script installation manual and operator-reviewed.
- Leave optional settings commented out to keep their defaults. An empty value overrides the default.
- Run `php artisan config:cache` and `php artisan queue:restart` after changing `.env`.
- `.env.example` lists the remaining optional module settings.
- Run `php artisan macho:production-smoke-test` and `php artisan macho:deployment-readiness` before field MikroTik push trials.
