# RADIUS authentication and accounting

Routers authenticate PPPoE and Hotspot subscribers through FreeRADIUS 3.2. FreeRADIUS forwards each request to the application's `/api/radius` bridge, which decides whether the subscriber may connect and records usage.

## How it fits together

1. The router setup script adds a RADIUS client that sends from the router's `tunnel_ip` and signs packets with `router_connections.radius_secret`. See `docs/ROUTER_SETUP.md`.
2. FreeRADIUS listens on the server's tunnel address. When a router first sends a packet, FreeRADIUS asks `/api/radius/client` for that router's secret and caches it for five minutes.
3. Logins go to `/api/radius/authorize`. PAP, CHAP and MS-CHAPv2 are checked inside the application, so subscriber passwords are never sent back to FreeRADIUS.
4. Accounting records go to `/api/radius/accounting`.

The router is identified by the source address of the RADIUS packet. `NAS-IP-Address` is ignored.

## Login rules

A login is accepted when all of these hold. Otherwise the refusal is stored in `access_attempts` with the reason shown. Passwords are never stored there.

| Check | Reason when it fails |
| --- | --- |
| The username exists in the router's account | `unknown_user` |
| The password matches | `bad_credentials` |
| The subscriber is active and not expired, including grace | `paused`, `blocked`, `expired` |
| The package exists and supports the subscriber type and the service used | `no_package` |
| The package is available on this router, and this is the subscriber's assigned router if one is set | `wrong_router` |
| The device MAC matches the subscriber's MAC if one is set | `mac_mismatch` |
| Fewer sessions are open than the package's device limit | `device_limit` |
| The data cap is not used up, and a blocking fair-use limit is not reached | `data_exhausted` |

Existing subscribers keep access on archived, hidden and switched-off packages. A device that reconnects with the same MAC address on the same router replaces its earlier session and is not counted twice.

## Attributes returned

| Attribute | Value |
| --- | --- |
| `Mikrotik-Rate-Limit` | Upload/download speed, followed by burst speed, burst threshold and burst time when burst is set. Over a throttling fair-use limit, the fair-use speed without burst |
| `Mikrotik-Total-Limit` | Bytes left under the data cap, with `Mikrotik-Total-Limit-Gigawords` above 4 GiB |
| `Framed-IP-Address` | The subscriber's static IPv4 address |
| `Session-Timeout` | Seconds until access ends, including grace |
| `Acct-Interim-Interval` | Accounting interval for the package type |
| `Port-Limit` | The package's device limit |

RouterOS applies `Mikrotik-Total-Limit` only to Hotspot. When accounting shows that a subscriber has used up the cap, the application also asks `SessionController` to disconnect that subscriber.

Hotspot uses `Acct-Interim-Interval` only when the Hotspot profile has `radius-interim-update=received`. The router service template sets this. Routers set up before this change need the template applied again or this command:

```
/ip hotspot profile set [find name=macho-hotspot] radius-interim-update=received
```

## Accounting

Start, Interim-Update and Stop records update one `network_sessions` row per router and session. Repeated or out-of-order records do not count bytes twice. Only the increase is added to `subscribers.data_used_bytes`, and `last_online_at` moves forward.

Each accepted login carries a `Class` value that the router returns in its accounting records. FreeRADIUS builds a unique session key from it, so reused RouterOS session IDs do not collide.

Every minute, `CloseStaleSessions` closes sessions that have missed several updates. They get the cause `Stale-Session`, and a later Interim-Update reopens them. A session replaced by a reconnect gets `Replaced-Session`. A session ended by a disconnect request gets `Admin-Reset` and stays closed, while the router's later records still add its final usage.

## Grace and fair use

PPPoE packages can have a grace period (`packages.grace_minutes`). Whenever a subscriber's expiry moves, `subscribers.grace_until` is set to the new expiry plus that period, or cleared when the package has no grace. Subscribers created already expired get no grace until their first renewal. Changing a package's grace period updates subscribers who still have time left.

A package's fair-use policy compares `subscribers.data_used_bytes` with `packages.fup_limit_bytes`. Renewal resets `data_used_bytes`, so the limit applies per billing cycle. Once the limit is reached, `fup_action` decides what happens at login:

- `throttle`: the login is accepted at `fup_download_kbps` and `fup_upload_kbps`.
- `block`: the login is refused with `data_exhausted`.

The accounting record that crosses the limit queues `FairUseDisconnect`, which ends the sessions open at that moment so the next login gets this treatment. Later records in the same cycle do not disconnect again. Renewing a throttled subscriber, moving a subscriber onto a package whose limit they have already reached, or editing a package's fair-use policy also reconnects the affected open sessions.

## Setup

Install FreeRADIUS on the server that holds the WireGuard tunnel:

```bash
sudo apt install freeradius freeradius-rest freeradius-utils
```

Generate a bridge secret and add it to the application's `.env`:

```bash
openssl rand -hex 32
```

```dotenv
RADIUS_BRIDGE_SECRET=<the generated value>
RADIUS_BRIDGE_ALLOWED_IPS=127.0.0.1
```

Serve the application to FreeRADIUS on a local address. For example, add an nginx server block that listens on `127.0.0.1:8080` and passes requests to the same PHP-FPM pool, and block `/api/radius` on the public site. The `Authorization` header must reach PHP.

Install the FreeRADIUS configuration:

```bash
sudo env RADIUS_BRIDGE_SECRET=<the generated value> \
  MACHO_APP_URL=http://127.0.0.1:8080 \
  MACHO_RADIUS_LISTEN_IP=10.200.0.1 \
  MACHO_TUNNEL_RANGE=10.200.0.0/16 \
  bash deploy/freeradius/install.sh

sudo freeradius -XC
sudo systemctl restart freeradius
```

`MACHO_RADIUS_LISTEN_IP` is the first address of `NETWORK_TUNNEL_RANGE`, or `NETWORK_RADIUS_ADDRESS` when that is set. Set `MACHO_RADIUS_AUTH_PORT` and `MACHO_RADIUS_ACCT_PORT` if you changed the RADIUS ports. `FREERADIUS_DIR` defaults to `/etc/freeradius/3.0`.

The script disables the default FreeRADIUS sites and the EAP module, and writes the secret to `macho-settings.conf`, readable only by root and the FreeRADIUS group.

Make FreeRADIUS start after the tunnel interface:

```bash
sudo systemctl edit freeradius
```

```ini
[Unit]
After=wg-quick@wg0.service
Wants=wg-quick@wg0.service
```

Allow UDP 1812 and 1813 only on the tunnel interface. Run the Laravel scheduler and a queue worker for the `network` queue so stale sessions are closed.

`freeradius -X` prints secrets and passwords in its debug output. Use it only while troubleshooting.

## Bridge endpoints

All endpoints take `POST` with `tunnel_ip` in the query string or the JSON body. Authenticate with `Authorization: Bearer <secret>` or with HTTP Basic using the secret as the password. Bodies use the `rlm_rest` JSON format or a flat JSON object keyed by RADIUS attribute names.

| Endpoint | Success | Other responses |
| --- | --- | --- |
| `/api/radius/client` | `200` with the router's client secret | `404` unknown router |
| `/api/radius/authorize` | `200` with reply attributes | `401` refused login or bad bridge secret |
| `/api/radius/accounting` | `204` | `422` unsupported record |

The bridge answers `503` while `RADIUS_BRIDGE_SECRET` is empty. Routers whose setup script has not been downloaded are treated as unknown.

```bash
curl -X POST "http://127.0.0.1:8080/api/radius/authorize?tunnel_ip=10.200.0.2" \
  -H "Authorization: Bearer $RADIUS_BRIDGE_SECRET" \
  -H "Content-Type: application/json" \
  -d '{"User-Name":"alice","User-Password":"example"}'
```

## Environment variables

| Variable | Default | Purpose |
| --- | --- | --- |
| `RADIUS_BRIDGE_SECRET` | empty | Shared secret for the bridge. Use 32 to 128 letters, digits, `-` or `_` |
| `RADIUS_BRIDGE_ALLOWED_IPS` | empty | Comma-separated addresses or CIDR ranges allowed to call the bridge |
| `RADIUS_BRIDGE_FAILED_ATTEMPTS` | `30` | Failed bridge authentications allowed per minute from one address |
| `RADIUS_INTERIM_SECONDS` | `300` | Default accounting interval |
| `RADIUS_INTERIM_PPPOE` | default interval | Accounting interval for PPPoE packages |
| `RADIUS_INTERIM_HOTSPOT` | `120` | Accounting interval for Hotspot packages |
| `RADIUS_INTERIM_DATA_BUNDLE` | `60` | Accounting interval for data bundles |
| `RADIUS_INTERIM_TRIAL` | `60` | Accounting interval for trial packages |
| `RADIUS_INTERIM_TV` | default interval | Accounting interval for TV packages |
| `RADIUS_STALE_CLEANUP` | `true` | Close stale sessions every minute |
| `RADIUS_STALE_MISSED_UPDATES` | `4` | Missed updates before a session is closed |
| `RADIUS_ENFORCE_ASSIGNED_ROUTER` | `true` | Refuse logins on a router other than the subscriber's assigned router |
