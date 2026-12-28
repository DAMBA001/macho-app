# Production Environment Checklist

This checklist documents production `.env` values for MACHO APP / RouterWatch Pro. Use placeholder values only in docs. Never commit a real `.env`, APP_KEY, database password, push token, token hash, or decrypted secret.

## Required Application Values

```dotenv
APP_NAME="MACHO APP"
APP_ENV=production
APP_KEY=base64:replace-with-generated-production-key
APP_DEBUG=false
APP_URL=https://your-domain.example
LOG_CHANNEL=stack
```

Notes:

- Generate `APP_KEY` on the server if it does not already exist.
- Keep `APP_DEBUG=false` on public servers.
- `APP_URL` must be the public HTTPS domain before copying RouterOS push scripts.
- Do not use `http://127.0.0.1:8080` or any local endpoint for field MikroTik scripts.

## Database Values

Choose MySQL or PostgreSQL and use production-only credentials.

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=macho_prod
DB_USERNAME=macho_user
DB_PASSWORD=replace-with-strong-password
```

PostgreSQL example:

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=macho_prod
DB_USERNAME=macho_user
DB_PASSWORD=replace-with-strong-password
```

## Cache, Session, And Queue

Laravel versions may use `CACHE_STORE` or `CACHE_DRIVER`; keep the key supported by this project checkout.

```dotenv
CACHE_STORE=file
CACHE_DRIVER=file
SESSION_DRIVER=database
QUEUE_CONNECTION=database
```

Redis can be introduced later:

```dotenv
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
```

## Platform Email

Email verification and password resets need a working SMTP provider. Do not commit credentials.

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

## MACHO APP / MikroTik Values

```dotenv
MIKROTIK_SCANNER_MODE=mock
PYTHON_BINARY=/usr/bin/python3
```

Notes:

- Keep scanner mode `mock` until production pull-scan readiness is intentionally reviewed.
- Push snapshot ingestion does not require exposing SSH publicly.
- If scheduled pull scans are later enabled, confirm Python and scanner dependencies on the VPS with read-only tooling.
- Do not store RouterOS passwords in docs.

## Production Safety Reminders

- Never commit `.env`.
- Never paste real secrets into Markdown docs, tickets, screenshots, or chat.
- Rotate push tokens after moving from local development to production.
- Local `127.0.0.1` endpoints must not be copied into RouterOS scripts.
- Copy RouterOS scripts only from the deployed HTTPS app.
- Keep all RouterOS scheduler/script installation manual and operator-reviewed.
- Run `php artisan macho:production-smoke-test` and `php artisan macho:deployment-readiness` before field MikroTik push trials.
