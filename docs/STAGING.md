# Staging deployment

This guide deploys the `cursor/billing-shared-schema-e14c` branch to one Ubuntu 24.04 LTS server with Nginx, PHP-FPM 8.3, PostgreSQL 16, HTTPS, WireGuard and FreeRADIUS.

**This guide has not been run on a server.** The example configuration files were checked locally, but the full installation and the smoke test below have not been carried out on a staging host or a RouterOS virtual machine. Treat the first run as a trial and correct this guide as you go.

All hostnames, paths and secrets here are placeholders. Replace `staging.example.com`, `vpn.staging.example.com` and every `replace-with-…` value on the server. Never commit a filled-in `.env`.

## Example files

| File | Install as |
| --- | --- |
| [`deploy/staging/env.example`](../deploy/staging/env.example) | `/var/www/macho-app/.env` |
| [`deploy/staging/nginx.conf`](../deploy/staging/nginx.conf) | `/etc/nginx/sites-available/macho-staging` |
| [`deploy/staging/php-fpm-pool.conf`](../deploy/staging/php-fpm-pool.conf) | `/etc/php/8.3/fpm/pool.d/macho-staging.conf` |
| [`deploy/staging/supervisor.conf`](../deploy/staging/supervisor.conf) | `/etc/supervisor/conf.d/macho-staging-worker.conf` |
| [`deploy/staging/wg0.conf`](../deploy/staging/wg0.conf) | `/etc/wireguard/wg0.conf` |
| [`deploy/staging/sudoers-macho-wg`](../deploy/staging/sudoers-macho-wg) | `/etc/sudoers.d/macho-wg` |

## Services the billing loop needs

| Service | Why it is needed |
| --- | --- |
| Nginx and PHP-FPM 8.3 | Serve the console, the captive and customer portals, callbacks, the router setup download, `/api/v1` and the RADIUS bridge |
| PostgreSQL 16 | Holds application data, sessions, cache locks and queued jobs |
| HTTPS | Router setup downloads, secure sessions, API tokens and provider callbacks |
| SMTP | Email verification, password resets, staff invitations, router alerts and the daily sales email |
| Supervisor queue worker | Payments, router operations, disconnects, expiry, SMS, imports and webhooks |
| Cron scheduler | Expiry, stale sessions, router status, payment polling, reminders and invoices |
| WireGuard | The management tunnel to each router |
| FreeRADIUS 3.2 | Subscriber logins and session accounting |

The web server, the queue worker, the scheduler and FreeRADIUS all run on the server that holds the WireGuard interface.

## Staging and production behaviour

`APP_ENV=staging` keeps the payment and SMS simulators available when no sandbox credentials are configured. New payments use the simulator when neither the workspace nor the server has iOtec credentials, and SMS uses the simulator when no Africa's Talking key is set.

`APP_ENV=production` refuses both simulators and refuses the fake router drivers: `NETWORK_WIREGUARD_DRIVER=fake`, `NETWORK_ROUTER_CLIENT=fake` and `SESSIONS_DISCONNECT_DRIVER=fake`. In production, a workspace without a payment gateway cannot start mobile-money payments, and automatic SMS notifications are skipped until an SMS provider is configured.

On staging, the router drivers already default to the real ones, because only `local` and `testing` default to the fake drivers. The example environment sets the real drivers explicitly.

The iOtec adapter sends collections in the `ITX` test currency and the Africa's Talking adapter uses the sandbox endpoint in every environment, so neither moves real money or sends live SMS. See [PAYMENTS.md](PAYMENTS.md) and [MESSAGING.md](MESSAGING.md).

Registration is open to anyone who can reach the site, and simulated payments grant access. Keep staging for internal testing and use test data only. Do not seed the demo account on a public staging server, because its known password works outside production.

## 1. Prepare the server

Start from a fresh Ubuntu 24.04 LTS server with a public IPv4 address and an administrator account that uses SSH keys and `sudo`. Point DNS `A` records for `staging.example.com` and `vpn.staging.example.com` at that address.

```bash
sudo apt update
sudo apt upgrade -y
sudo apt install -y git curl unzip ufw nginx supervisor certbot cron \
  postgresql-16 postgresql-client-16 wireguard-tools \
  php8.3-fpm php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml \
  php8.3-curl php8.3-zip php8.3-bcmath php8.3-intl php8.3-gd \
  composer
```

PHP needs the `sodium` extension to create WireGuard keys. Ubuntu's PHP 8.3 includes it. Check with `php -m | grep -E 'sodium|gd|pdo_pgsql|pcntl'`. Leave `proc_open` enabled, because the application runs `wg` through it.

Install Node.js 22 from your preferred source. Vite needs Node.js 20.19 or 22.12 or later, and the `nodejs` package in Ubuntu 24.04 is older.

```bash
node --version
```

Create one application user. PHP-FPM, the queue worker and the scheduler all run as this user, so they share file permissions and the WireGuard sudoers rule.

```bash
sudo adduser --disabled-password --gecos "" macho
sudo mkdir -p /var/www/macho-app
sudo chown macho:macho /var/www/macho-app
sudo chmod 755 /var/www/macho-app
```

The rest of this guide runs application commands as `macho`. Open a shell for that user with `sudo -iu macho`.

## 2. Firewall

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing

# SSH. Limit it to your administration address where you can.
sudo ufw allow from <admin-ip> to any port 22 proto tcp

sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw allow 51820/udp

# RADIUS only from routers inside the tunnel.
sudo ufw allow in on wg0 from 10.200.0.0/16 to 10.200.0.1 port 1812 proto udp
sudo ufw allow in on wg0 from 10.200.0.0/16 to 10.200.0.1 port 1813 proto udp

sudo ufw enable
sudo ufw status verbose
```

| Port | Protocol | Reachable from | Purpose |
| --- | --- | --- | --- |
| 22 | TCP | Administrators | SSH |
| 80 | TCP | Internet | Certificate validation and redirect to HTTPS |
| 443 | TCP | Internet | Console, portals, callbacks, router setup and `/api/v1` |
| 51820 | UDP | Internet | WireGuard |
| 1812, 1813 | UDP | `wg0` only | RADIUS authentication and accounting |
| 5432 | TCP | Local only | PostgreSQL |
| 8080 | TCP | Local only | RADIUS bridge |

Mirror these rules in any cloud firewall. Keep PostgreSQL on `localhost` and do not open 5432, 8080, 1812 or 1813 to the internet.

Outbound traffic must be allowed for:

- TCP 8728 and UDP 3799 to router addresses over `wg0`, for the RouterOS API and disconnect requests.
- SMTP to the email provider.
- HTTPS to the payment and SMS providers and to webhook receivers on the ports in `DEVELOPER_WEBHOOK_PORTS` (443 and 8443 by default).

If you restrict public access to the console by IP address, leave `/api/callbacks/`, `/router-setup/`, `/captive/`, `/portal/` and `/api/v1/` reachable by the systems that use them.

## 3. PostgreSQL

```bash
sudo -u postgres createuser --pwprompt macho_staging
sudo -u postgres createdb -O macho_staging macho_staging
sudo -u postgres psql -c 'show server_version;' -c 'show listen_addresses;'
```

## 4. WireGuard

Write `/etc/wireguard/wg0.conf` from [`deploy/staging/wg0.conf`](../deploy/staging/wg0.conf), with a key generated on the server:

```bash
sudo sh -c 'umask 077; cat > /etc/wireguard/wg0.conf <<EOF
[Interface]
Address = 10.200.0.1/16
ListenPort = 51820
PrivateKey = $(wg genkey)
MTU = 1420
EOF'
sudo systemctl enable --now wg-quick@wg0
ip -4 addr show wg0
sudo wg show wg0 public-key
```

`Address` is the first host of `NETWORK_TUNNEL_RANGE`. Leave `[Peer]` sections out and do not set `SaveConfig`. The application adds router peers at runtime, and `network:check-router-connections` restores missing peers within a minute after a restart.

### Sudoers rule for wg

`CommandTunnelPeerManager` runs four commands:

```text
wg show wg0 public-key
wg show wg0 latest-handshakes
wg set wg0 peer <public-key> allowed-ips <tunnel-ip>/32
wg set wg0 peer <public-key> remove
```

Allow only those commands. After checking out the code:

```bash
sudo visudo -cf /var/www/macho-app/deploy/staging/sudoers-macho-wg
sudo install -m 0440 -o root -g root /var/www/macho-app/deploy/staging/sudoers-macho-wg /etc/sudoers.d/macho-wg
sudo visudo -c
sudo -u macho sudo -n /usr/bin/wg show wg0 public-key
```

The rule uses regular expressions, which need sudo 1.9.10 or later. If you change the interface name or `NETWORK_TUNNEL_RANGE`, update the rule to match. Set `NETWORK_WIREGUARD_COMMAND="sudo -n /usr/bin/wg"` in `.env`.

PHP-FPM must be able to call `sudo`. Do not enable `NoNewPrivileges=yes` on the `php8.3-fpm` service.

## 5. Check out the code and install dependencies

As `macho`:

```bash
cd /var/www/macho-app
git clone --branch cursor/billing-shared-schema-e14c <repository-url> .
git rev-parse HEAD
```

Use a read-only deploy key if the repository is private.

Create the environment file before installing dependencies:

```bash
cp deploy/staging/env.example .env
chmod 600 .env
```

Fill in `.env` as described in the next section, then install the PHP dependencies and build the frontend:

```bash
composer install --no-dev --optimize-autoloader --no-interaction
php artisan key:generate
npm ci
npm run build
```

`npm run build` reads `VITE_APP_NAME` from `.env`, so rebuild the assets if that value changes. Run `php artisan key:generate` only on the first installation. Stored credentials are encrypted with `APP_KEY`, and replacing it makes them unreadable.

## 6. Staging environment settings

[`deploy/staging/env.example`](../deploy/staging/env.example) holds the full set. These are the values to review:

| Setting | Staging value | Notes |
| --- | --- | --- |
| `APP_ENV` | `staging` | Keeps simulators available |
| `APP_DEBUG` | `false` | Never expose debug pages |
| `APP_URL` | `https://staging.example.com` | Public HTTPS address |
| `DB_CONNECTION` | `pgsql` | With the database created in step 3 |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` | `database` | Cache locks and schedules rely on a shared store |
| `SESSION_SECURE_COOKIE` | `true` | Cookies only over HTTPS |
| `DB_QUEUE_RETRY_AFTER` | `180` | Longer than the 120-second `CloseStaleSessions` timeout |
| `MAIL_*` | SMTP provider | See step 8 |
| `NETWORK_WIREGUARD_DRIVER` | `command` | Real peer management |
| `NETWORK_WIREGUARD_COMMAND` | `"sudo -n /usr/bin/wg"` | Matches the sudoers rule |
| `NETWORK_WIREGUARD_ENDPOINT_HOST` | `vpn.staging.example.com` | Required outside local development |
| `NETWORK_TUNNEL_RANGE` | `10.200.0.0/16` | Must match `wg0` |
| `NETWORK_RADIUS_ADDRESS` | `10.200.0.1` | The server's tunnel address |
| `NETWORK_ROUTER_CLIENT` | `api` | RouterOS API over the tunnel |
| `NETWORK_SETUP_BASE_URL` | `${APP_URL}` | Must be HTTPS |
| `RADIUS_BRIDGE_SECRET` | Output of `openssl rand -hex 32` | 32 to 128 letters, digits, `-` or `_` |
| `RADIUS_BRIDGE_ALLOWED_IPS` | `127.0.0.1` | Only the local FreeRADIUS may call the bridge |
| `SESSIONS_DISCONNECT_DRIVER` | `udp` | Sends RADIUS Disconnect-Requests |
| `MIKROTIK_ALLOWED_NETWORKS` | `10.200.0.0/16` | Lets a router be added with a tunnel-range address |
| `HOTSPOT_PORTAL_URL`, `PORTAL_URL` | `${APP_URL}` | Public portal addresses |
| `WORKSPACE_LOGO_DISK` | `public` | Served through `storage:link` |
| `NETWORK_BACKUP_DISK`, `IMPORTS_DISK` | `local` | Private storage |

Leave the `IOTEC_*` and `MESSAGING_AFRICASTALKING_*` lines commented out to use the simulators. To try a sandbox, save credentials for one workspace at **Payments → Gateway settings** or `/messages/provider`, or uncomment the server-wide lines. Server-wide credentials apply to every workspace that has none of its own.

Optional settings for each module are listed in `.env.example` and in the module documents. Keep optional lines commented out when you want the default, because an empty value overrides the default.

## 7. Migrations, plans and storage

As `macho` in `/var/www/macho-app`:

```bash
php artisan migrate --force
php artisan db:seed --class=PlanSeeder --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

`PlanSeeder` creates the Starter, Growth ISP and Pro ISP platform plans and can be run again safely. New workspaces start on a Starter trial, which allows one router. `storage:link` publishes workspace logos from `storage/app/public`.

After any later change to `.env`, rebuild the configuration cache and restart the processes. As `macho`:

```bash
php artisan config:cache
php artisan queue:restart
```

Then, as an administrator, run `sudo systemctl reload php8.3-fpm`.

## 8. SMTP

Email verification is required before staff can use the console, so signup cannot finish without working email. Set `MAIL_MAILER=smtp` and the provider's host, port and credentials. Use `MAIL_SCHEME=smtp` with port 587, or `MAIL_SCHEME=smtps` with port 465. Publish SPF and DKIM records for the sending domain.

```bash
php artisan macho:mail-check
php artisan macho:mail-check --to=you@your-domain
```

`macho:mail-check` reports a `log` mailer, a local SMTP host, missing credentials or a placeholder sender address. With `--to` it also sends a test email. See [ACCOUNT_SECURITY.md](ACCOUNT_SECURITY.md).

## 9. PHP-FPM, Nginx and HTTPS

Install the PHP-FPM pool:

```bash
sudo cp /var/www/macho-app/deploy/staging/php-fpm-pool.conf /etc/php/8.3/fpm/pool.d/macho-staging.conf
sudo php-fpm8.3 -t
sudo systemctl restart php8.3-fpm
```

The pool allows 8 MB uploads. Expense receipts accept 5 MB by default (`OPERATIONS_RECEIPT_MAX_KB`), subscriber imports 2 MB (`IMPORTS_MAX_KILOBYTES`) and logos 1 MB. Raise `upload_max_filesize`, `post_max_size` and Nginx's `client_max_body_size` together if you increase those limits.

Obtain the certificate with a temporary web root:

```bash
sudo mkdir -p /var/www/letsencrypt
sudo tee /etc/nginx/sites-available/macho-acme > /dev/null <<'EOF'
server {
    listen 80;
    server_name staging.example.com;
    root /var/www/letsencrypt;
}
EOF
sudo rm -f /etc/nginx/sites-enabled/default
sudo ln -s /etc/nginx/sites-available/macho-acme /etc/nginx/sites-enabled/macho-acme
sudo nginx -t && sudo systemctl reload nginx
sudo certbot certonly --webroot -w /var/www/letsencrypt -d staging.example.com \
  --deploy-hook "systemctl reload nginx"
```

Then install the site:

```bash
sudo cp /var/www/macho-app/deploy/staging/nginx.conf /etc/nginx/sites-available/macho-staging
sudo sed -i 's/staging\.example\.com/<your-staging-hostname>/g' /etc/nginx/sites-available/macho-staging
sudo rm /etc/nginx/sites-enabled/macho-acme
sudo ln -s /etc/nginx/sites-available/macho-staging /etc/nginx/sites-enabled/macho-staging
sudo nginx -t && sudo systemctl reload nginx
sudo certbot renew --dry-run
curl -fsS https://staging.example.com/health
```

The site redirects HTTP to HTTPS, serves `public/`, passes the `Authorization` header to PHP for `/api/v1` and the RADIUS bridge, and returns 404 for `/api/radius` on the public address. A second server block listens on `127.0.0.1:8080` and serves only `/api/radius/`.

Nginx access logs record request paths, including the one-time paths under `/router-setup/` and `/staff/invitations/`. Limit who can read those logs.

## 10. Queue worker

```bash
sudo cp /var/www/macho-app/deploy/staging/supervisor.conf /etc/supervisor/conf.d/macho-staging-worker.conf
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status
```

The worker runs `php artisan queue:work database --queue=payments,network,messaging,default`. Two processes keep a slow router operation from holding up payments. Jobs that set their own `tries` and `timeout` override the worker's defaults. Keep `DB_QUEUE_RETRY_AFTER` above the longest timeout and `stopwaitsecs` above it as well.

Check for failures with `php artisan queue:failed` and read `storage/logs/worker.log`. [HANDOVER.md](HANDOVER.md#queues) lists the jobs on each queue.

## 11. Scheduler

```bash
echo '* * * * * macho cd /var/www/macho-app && /usr/bin/php artisan schedule:run >> /dev/null 2>&1' \
  | sudo tee /etc/cron.d/macho-staging
sudo chmod 644 /etc/cron.d/macho-staging
sudo systemctl enable --now cron
```

Run it as `macho`, because `network:check-router-connections` calls `wg` from the scheduler process. Confirm the tasks with:

```bash
sudo -u macho php /var/www/macho-app/artisan schedule:list
```

[HANDOVER.md](HANDOVER.md#scheduled-tasks) describes each task.

## 12. FreeRADIUS and the local RADIUS bridge

Install FreeRADIUS 3.2 on the same server:

```bash
sudo apt install -y freeradius freeradius-rest freeradius-utils
freeradius -v | head -1
```

Check that the local bridge answers before connecting FreeRADIUS. An unknown router address returns 404 when the secret is accepted:

```bash
RADIUS_BRIDGE_SECRET="$(sudo sed -n 's/^RADIUS_BRIDGE_SECRET=//p' /var/www/macho-app/.env)"
curl -s -o /dev/null -w '%{http_code}\n' -X POST \
  "http://127.0.0.1:8080/api/radius/client?tunnel_ip=10.200.255.254" \
  -H "Authorization: Bearer $RADIUS_BRIDGE_SECRET"
```

Install the bridge configuration. Pass the secret through the environment so it does not appear in the process list:

```bash
cd /var/www/macho-app
export RADIUS_BRIDGE_SECRET
sudo --preserve-env=RADIUS_BRIDGE_SECRET env \
  MACHO_APP_URL=http://127.0.0.1:8080 \
  MACHO_RADIUS_LISTEN_IP=10.200.0.1 \
  MACHO_TUNNEL_RANGE=10.200.0.0/16 \
  bash deploy/freeradius/install.sh
unset RADIUS_BRIDGE_SECRET
```

`MACHO_RADIUS_LISTEN_IP` must equal `NETWORK_RADIUS_ADDRESS`, and `MACHO_TUNNEL_RANGE` must equal `NETWORK_TUNNEL_RANGE`. Set `MACHO_RADIUS_AUTH_PORT` and `MACHO_RADIUS_ACCT_PORT` if you changed the RADIUS ports. The script writes the secret to `/etc/freeradius/3.0/macho-settings.conf`.

The bridge does not proxy requests, so turn off FreeRADIUS's proxy socket:

```bash
sudo sed -i 's/^proxy_requests\s*=\s*yes/proxy_requests  = no/' /etc/freeradius/3.0/radiusd.conf
```

Start FreeRADIUS after the tunnel:

```bash
sudo mkdir -p /etc/systemd/system/freeradius.service.d
printf '[Unit]\nAfter=wg-quick@wg0.service\nWants=wg-quick@wg0.service\n' \
  | sudo tee /etc/systemd/system/freeradius.service.d/wireguard.conf
sudo systemctl daemon-reload
sudo freeradius -XC
sudo systemctl enable freeradius
sudo systemctl restart freeradius
sudo ss -ulpn | grep -E ':181[23]'
```

FreeRADIUS should listen only on `10.200.0.1`. Confirm that the public site hides the bridge:

```bash
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://staging.example.com/api/radius/client
```

Expect 404. If you rotate `RADIUS_BRIDGE_SECRET`, update `.env`, run `php artisan config:cache`, rerun `install.sh` and restart FreeRADIUS. `freeradius -X` prints secrets, so use it only while troubleshooting. See [RADIUS.md](RADIUS.md).

## 13. Readiness checks

As `macho`:

```bash
cd /var/www/macho-app
php artisan macho:check
php artisan macho:mail-check
php artisan schedule:list
php artisan queue:failed
```

As an administrator:

```bash
sudo supervisorctl status
systemctl is-active nginx php8.3-fpm postgresql cron wg-quick@wg0 freeradius
```

`macho:check` warns that the application is not running in production. That warning is expected on staging. `macho:check` covers the base application only, so use the smoke test below for the billing services.

## 14. Module setup after deployment

- **Routers.** Routers connect with a one-time setup command. See [ROUTER_SETUP.md](ROUTER_SETUP.md).
- **Payments.** With the simulator, nothing else is needed. For the iOtec sandbox, register the callback URL shown on the gateway settings page with the `X-Callback-Secret` header. See [PAYMENTS.md](PAYMENTS.md).
- **SMS.** With the simulator, messages are recorded as delivered. For the Africa's Talking sandbox, register the delivery report URL shown on `/messages/provider`. See [MESSAGING.md](MESSAGING.md).
- **Captive portal.** Apply the Hotspot service to a router, then upload that router's `login.html` from **Captive portal**. See [HOTSPOT.md](HOTSPOT.md).
- **Reporting.** Choose recipients on `/analytics` to receive the daily sales email. See [REPORTING.md](REPORTING.md).
- **Imports.** Subscriber imports run on the `default` queue and are cleaned up by `imports:prune`. See [IMPORTS.md](IMPORTS.md).
- **API and webhooks.** Create tokens and webhooks at `/developer`. Webhook receivers must be public HTTPS addresses. See [API.md](API.md).
- **Platform admin.** Grant access to the `/platform` console from the server with `php artisan platform:grant-admin admin@example.com` (revoke with `php artisan platform:revoke-admin admin@example.com`). Confirm `SESSION_SECURE_COOKIE=true` in `.env` before going live. See [PLATFORM_ADMIN.md](PLATFORM_ADMIN.md).

## 15. Smoke test on a RouterOS CHR virtual machine

Use a RouterOS 7 Cloud Hosted Router (CHR) virtual machine with two network interfaces:

- `ether1` is the uplink and can reach the staging server over HTTPS and UDP 51820.
- `ether2` connects to an isolated virtual network shared with a client virtual machine that can dial PPPoE.

The CHR can sit behind NAT, because it dials out to the WireGuard endpoint. Make sure the CHR has working DNS and a correct clock. The setup command downloads its script with certificate checking, so the CHR must trust the issuer of the staging certificate. Recent RouterOS 7 releases include a built-in trust store. On releases without one, import the issuer's root certificate with `/certificate import` and mark it trusted.

### Signup

- [ ] Open `https://staging.example.com/register` and create a workspace with a name, company name, country, email and password.
- [ ] Receive the verification email and open its link. The dashboard loads.
- [ ] Open `/workspace`, upload a logo and confirm that it displays.

### Package

- [ ] At `/packages/create`, create a live PPPoE package with a price, a duration of 10 minutes, download and upload speeds, and no grace period.

### Router

- [ ] At `/routers`, add the CHR. Enter an address from the tunnel range, such as `10.200.0.2`, and SSH port 22. The tunnel address used later is assigned separately.
- [ ] On the router's page, choose the managed access mode and create a setup command.
- [ ] Paste the command into the CHR terminal. It prints `Router setup finished.`
- [ ] On the server, `sudo wg show wg0 latest-handshakes` shows a recent handshake.
- [ ] Choose **Check connection** on the router page. The router is online and shows CPU, memory and uptime.
- [ ] Under **Subscriber services**, enable PPPoE on `ether2` with the default subnet `10.10.0.0/22`. Refresh until the operation succeeds.
- [ ] On the CHR, `/radius print` shows `10.200.0.1` and `/interface pppoe-server server print` shows the PPPoE server.

### Subscriber before payment

- [ ] At `/subscribers/create`, add a PPPoE subscriber with a phone number, the test package and the CHR. Note the username and password.
- [ ] Dial PPPoE from the client virtual machine. The login is refused.
- [ ] `/sessions` lists the refusal as "Service expired".

### Payment

- [ ] At `/payments/create`, start a mobile-money renewal for the subscriber's account number and the package price. Leave renewal switched on and use a payer number that does not end in `0000`.
- [ ] Within a few seconds the payment is confirmed and labelled as simulated.
- [ ] The payment page shows one ledger entry.
- [ ] The subscriber's expiry has moved forward once.
- [ ] `/messages` shows one payment-received SMS.
- [ ] The dashboard's revenue today includes the payment.

### Access

- [ ] Dial PPPoE again. The client connects and receives an address from the first half of `10.10.0.0/22`.
- [ ] `/sessions` shows the subscriber online.
- [ ] On the CHR, `/queue simple print` shows the package speed for the session.
- [ ] Disconnect the session from `/sessions`. The client drops off. Reconnect and see a new session.

### Expiry

- [ ] Wait for the package to expire. Within about a minute the client is disconnected.
- [ ] The session appears as ended on `/sessions`, and `/messages` shows an expired SMS.
- [ ] Dial PPPoE once more. The login is refused as "Service expired".

### Further checks

- [ ] Create a live Hotspot package, apply PPPoE and Hotspot together on `ether2`, upload `login.html` and complete a purchase from the client through the captive portal.
- [ ] Generate a voucher batch at `/vouchers` and redeem one code.
- [ ] Sign in to `/portal/{slug}` as the PPPoE subscriber and renew.
- [ ] Sync the router's time, create and download a configuration backup, and open its logs.
- [ ] Import a small subscriber CSV at `/imports` and export subscribers at `/exports`.
- [ ] Create an API token at `/developer` and call `/api/v1/subscribers`.
- [ ] Open `/getting-started` and work through the checklist.
- [ ] Grant platform admin with `php artisan platform:grant-admin admin@example.com`, open `/platform`, suspend a workspace and restore it.
- [ ] Reboot the staging server and confirm that the router comes back online without manual steps.
- [ ] `php artisan queue:failed` is empty.

### Troubleshooting

| Symptom | Check |
| --- | --- |
| "The tunnel server could not be updated" | The sudoers rule, `NETWORK_WIREGUARD_COMMAND` and `storage/logs` |
| Setup command fails on the CHR | DNS, clock, certificate trust and whether the token expired after 15 minutes |
| Router stays offline | UDP 51820, `NETWORK_WIREGUARD_ENDPOINT_HOST` and whether the CHR's API service allows `10.200.0.1` |
| Logins time out with no refusal on `/sessions` | FreeRADIUS, the `wg0` firewall rules and `RADIUS_BRIDGE_SECRET` |
| Payment stays pending or SMS stays queued | The Supervisor worker |
| Expired subscriber stays online | The scheduler cron and the disconnect path. If the CHR ignores disconnects, try `SESSIONS_DISCONNECT_MESSAGE_AUTHENTICATOR=true` |

## 16. Updating staging

Run these as `macho`, except the `sudo` command, which an administrator runs.

```bash
cd /var/www/macho-app
git rev-parse HEAD > /var/backups/macho/previous-commit
# Take a backup as described in the next section.
php artisan down
git pull --ff-only origin cursor/billing-shared-schema-e14c
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build
php artisan migrate --force
php artisan db:seed --class=PlanSeeder --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan up
php artisan queue:restart
sudo systemctl reload php8.3-fpm
```

While the application is in maintenance mode, router logins and payment callbacks are refused. If `deploy/freeradius/` changed, rerun `install.sh` and restart FreeRADIUS.

## 17. Backups

Back up these items together:

| Item | Location |
| --- | --- |
| Database | `macho_staging` |
| Environment and `APP_KEY` | `/var/www/macho-app/.env` |
| Uploaded and generated files | `/var/www/macho-app/storage/app` |
| WireGuard key | `/etc/wireguard/wg0.conf` |
| FreeRADIUS settings | `/etc/freeradius/3.0/macho-settings.conf` |
| Service configuration | Nginx, PHP-FPM pool, Supervisor, cron and sudoers files |

`storage/app` holds logos (`public`), router backups and import uploads (`private`) and expense receipts (`operations`). A database backup is only useful with the `APP_KEY` that encrypted its credentials. Store `.env` and the WireGuard key in a secret store, apart from the database dumps.

```bash
sudo install -d -m 0700 -o macho -g macho /var/backups/macho
stamp=$(date -u +%Y%m%dT%H%M%SZ)
sudo -u postgres pg_dump -Fc macho_staging > /tmp/macho-$stamp.dump
sudo install -m 0600 -o macho -g macho /tmp/macho-$stamp.dump /var/backups/macho/
rm /tmp/macho-$stamp.dump
sudo tar -czf /var/backups/macho/storage-$stamp.tar.gz -C /var/www/macho-app storage/app
sudo chown macho:macho /var/backups/macho/storage-$stamp.tar.gz
```

Schedule a daily dump, copy backups off the server and delete old ones on a fixed schedule. Restore a backup onto a separate machine from time to time to prove it works.

## 18. Rollback

Run application commands as `macho` and `sudo` commands as an administrator.

1. Stop traffic and background work:

   ```bash
   cd /var/www/macho-app
   php artisan down
   sudo supervisorctl stop 'macho-staging-worker:*'
   sudo mv /etc/cron.d/macho-staging /root/macho-staging.cron
   ```

2. Return to the previous commit:

   ```bash
   git checkout "$(cat /var/backups/macho/previous-commit)"
   composer install --no-dev --optimize-autoloader --no-interaction
   npm ci
   npm run build
   ```

3. Restore the database from the backup taken before the update when migrations ran. `migrate:rollback` can drop billing data, so prefer the backup.

   ```bash
   sudo -u postgres pg_restore -d macho_staging --clean --if-exists --single-transaction < /var/backups/macho/macho-<stamp>.dump
   ```

   If files in `storage/app` must match that point in time, restore the matching storage archive.

4. Rebuild caches and resume service:

   ```bash
   php artisan optimize:clear
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   php artisan event:cache
   php artisan up
   sudo systemctl reload php8.3-fpm
   sudo supervisorctl start 'macho-staging-worker:*'
   sudo mv /root/macho-staging.cron /etc/cron.d/macho-staging
   ```

5. If the FreeRADIUS configuration changed, rerun `deploy/freeradius/install.sh` from the restored commit and restart FreeRADIUS. If the WireGuard interface was recreated with a new key, every router needs a new setup command.
6. Check `/health`, sign in and confirm that routers are online and a test login succeeds.

## Related documents

[DEPLOYMENT.md](DEPLOYMENT.md), [VPS_PRODUCTION_DEPLOYMENT_RUNBOOK.md](VPS_PRODUCTION_DEPLOYMENT_RUNBOOK.md), [PRODUCTION_ENV_CHECKLIST.md](PRODUCTION_ENV_CHECKLIST.md) and [HANDOVER.md](HANDOVER.md).
