# Router setup

The Routers pages at `/routers` connect MikroTik routers running RouterOS 7 over a WireGuard tunnel. Each router gets a tunnel address, its own management user and a RADIUS client.

## How a router connects

1. Staff add a router on `/routers` and create a setup command on its detail page.
2. The platform allocates a tunnel address, adds the router's peer to the server's WireGuard interface and shows a one-time command.
3. An administrator pastes the command into the router's terminal. The router downloads the setup script from `/router-setup/{token}` and imports it.
4. The router dials out to the WireGuard endpoint. The platform then reaches the RouterOS API on the router's tunnel address.

The setup token is stored only as a SHA-256 hash. It expires after `NETWORK_SETUP_TOKEN_TTL` minutes and works once. The router's WireGuard private key is deleted from the database once the script has been served.

## Access modes

- **Read-only** is the default. `RouterClient` only allows `print` and `get` commands, and the setup script gives the management user `read,test,api`.
- **Managed** allows changes. The setup script gives the management user `read,write,test,sensitive,reboot,api`. Routers set up before `reboot` was added need a new setup command before they can be rebooted.

The router-side permissions are fixed when the script is downloaded. After switching a connected router to managed mode, create and run a new setup command. Switching to read-only takes effect in the platform immediately.

The management user can only log in from the server's tunnel address.

## Service templates

`configureServices` queues a `RouterOperation` on the `network` queue. PPPoE uses the first half of the subscriber subnet and Hotspot the second half. Hotspot puts the chosen ports into a `macho-hotspot` bridge, and PPPoE shares that bridge when both run on the same ports. Both templates authenticate through RADIUS. A masquerade rule is added for the subnet.

## Environment variables

Settings live in `config/network.php`.

| Variable | Default | Purpose |
| --- | --- | --- |
| `NETWORK_WIREGUARD_DRIVER` | `fake` in local and testing, otherwise `command` | Server-side peer management |
| `NETWORK_WIREGUARD_INTERFACE` | `wg0` | WireGuard interface on the server |
| `NETWORK_WIREGUARD_COMMAND` | `wg` | Command used to manage peers, for example `sudo -n wg` |
| `NETWORK_WIREGUARD_TIMEOUT` | `10` | Seconds to wait for the WireGuard command |
| `NETWORK_WIREGUARD_PUBLIC_KEY` | read from the interface | Server public key |
| `NETWORK_WIREGUARD_ENDPOINT_HOST` | none outside development | Public hostname or IP routers dial |
| `NETWORK_WIREGUARD_ENDPOINT_PORT` | `51820` | UDP port routers dial |
| `NETWORK_WIREGUARD_KEEPALIVE` | `25` | Keepalive in seconds |
| `NETWORK_WIREGUARD_MTU` | `1420` | Tunnel MTU on the router |
| `NETWORK_TUNNEL_RANGE` | `10.200.0.0/16` | Private IPv4 range for tunnel addresses. The first host is the server. |
| `NETWORK_SETUP_TOKEN_TTL` | `15` | Minutes a setup command stays valid |
| `NETWORK_SETUP_BASE_URL` | `APP_URL` | Address routers download the script from. Must be HTTPS. |
| `NETWORK_SETUP_ALLOW_HTTP` | `true` in local and testing only | Allow an HTTP setup address |
| `NETWORK_SETUP_RATE_LIMIT` | `10` | Script downloads per minute per IP |
| `NETWORK_ROUTER_CLIENT` | `fake` in local and testing, otherwise `api` | Router client driver |
| `NETWORK_ROUTER_API_PORT` | `8728` | RouterOS API port used over the tunnel |
| `NETWORK_ROUTER_CONNECT_TIMEOUT` | `5` | Seconds to open a connection |
| `NETWORK_ROUTER_TIMEOUT` | `15` | Seconds to wait for a reply |
| `NETWORK_ROUTER_MAX_ROWS` | `5000` | Most rows one command may return |
| `NETWORK_RADIUS_ADDRESS` | server tunnel address | RADIUS server address inside the tunnel range |
| `NETWORK_RADIUS_AUTH_PORT` | `1812` | RADIUS authentication port |
| `NETWORK_RADIUS_ACCOUNTING_PORT` | `1813` | RADIUS accounting port |
| `NETWORK_RADIUS_COA_PORT` | `3799` | Port the router accepts disconnect requests on |
| `NETWORK_SERVICE_SUBNET` | `10.10.0.0/22` | Default subscriber subnet |
| `NETWORK_SERVICE_DNS` | `1.1.1.1,8.8.8.8` | DNS servers handed to Hotspot clients |
| `NETWORK_STATUS_CHECKS` | `true` | Check tunnel connections every minute |

Fake drivers are refused when `APP_ENV=production`.

## Server requirements

- Create the WireGuard interface with the first address of `NETWORK_TUNNEL_RANGE`, for example `10.200.0.1/16`, and open its UDP port.
- The web and queue processes must be allowed to run `wg set` and `wg show` on that interface. Grant this with a narrow sudoers rule and set `NETWORK_WIREGUARD_COMMAND`.
- Peers are added at runtime. The status check restores missing peers after a restart.
- The web server and the queue worker must be able to reach the tunnel range.
- Run a queue worker for the `network` queue and the Laravel scheduler.
- Routers verify the HTTPS certificate of the setup address, so the router must trust its issuer.
- If the router's API service is limited to specific addresses, add the server's tunnel address to that list.

## Using RouterClient

Pass a RouterOS API path such as `/ip/hotspot/active/print`. Arguments become `=name=value`. Prefix a name with `?` to filter, for example `['?user' => 'alice']`. An active tenant is required, and the client always connects to the connection's stored `tunnel_ip`.

In tests, `app(RouterClient::class)` is a `FakeRouterClient`. Use `respond()`, `fail()`, `$offline` and `executed()` to control and inspect it.

Health readings, reboot, time sync, backups, logs, alerts and outage compensation are described in `docs/ROUTER_OPERATIONS.md`.
