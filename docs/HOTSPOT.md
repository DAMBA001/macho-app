# Captive portal

Each router with the Hotspot service has a public portal at `/captive/{slug}/{router}`, where `{slug}` is the workspace slug and `{router}` is the router ID. Staff with `workspace.manage` manage it at **Captive portal** (`/hotspot`).

## What customers can do

- **Buy** a live hotspot or data bundle package that is available on that router and costs more than zero. The portal creates a new hotspot customer, sends a mobile money prompt for the package price, waits for the payment, then shows the customer's username and password and logs them in on the router.
- **Log in** with an existing username and password.
- **Redeem a voucher** once. The portal creates a new hotspot customer, shows the username and password and logs them in on the router.

When the workspace has terms of service, customers must accept them before paying.

## Install on a router

1. Set `APP_URL`, or `HOTSPOT_PORTAL_URL`, to the public HTTPS address of this app.
2. On the router's page, turn on the Hotspot service. The Hotspot template adds the portal host to the router's walled garden (`/ip hotspot walled-garden` and `/ip hotspot walled-garden ip`, both commented `macho-billing-portal`). Routers configured before this release need the Hotspot service applied again.
3. Open **Captive portal** and choose **Download login.html** for that router. Each file belongs to one router.
4. Find the router's hotspot HTML folder:

   ```
   /ip hotspot profile print
   ```

   Look at `html-directory` on the `macho-hotspot` profile. It is usually `hotspot`, or `flash/hotspot` on some boards.
5. Upload the file, replacing the existing `login.html` in that folder. In WinBox, drag it into **Files** under that folder. From a terminal:

   ```
   scp login.html admin@<router>:hotspot/login.html
   ```

6. Connect a phone to the hotspot. It should open the portal for that router.

The file forwards the customer's MAC address, IP address and the router's login address to the portal. The portal sends credentials only to the hotspot gateway of that router, which is the first host of the second half of the router's service subnet. For `10.10.0.0/22` that gateway is `10.10.2.1`. Leave `dns-name` on the `macho-hotspot` profile empty so the router reports that address.

To remove the portal, restore the default page with `/ip hotspot reset-html [find name=macho-hotspot]`.

## Usernames

Purchases and voucher redemptions create usernames from the workspace prefix and eight random characters. The prefix may use letters, digits and `. _ @ + -`, up to 16 characters.

## Settings

| Variable | Default | Purpose |
| --- | --- | --- |
| `HOTSPOT_PORTAL_URL` | `APP_URL` | Public address used in portal links, `login.html` and the walled garden |
| `HOTSPOT_USERNAME_PREFIX` | `hs` | Prefix for workspaces that have not chosen one |
| `HOTSPOT_POLL_SECONDS` | 3 | How often the browser checks a pending payment |
| `HOTSPOT_GATEWAY_CHECK_SECONDS` | 10 | How often a waiting purchase asks the payment gateway directly |
| `HOTSPOT_POLL_TIMEOUT_MINUTES` | 10 | When the browser stops checking by itself |
| `HOTSPOT_AUTO_LOGIN_SECONDS` | 6 | How long credentials stay on screen before the router login |
| `HOTSPOT_PAGES_PER_IP` | 300 | Portal page requests per IP per minute |
| `HOTSPOT_STATUS_PER_IP` | 1200 | Payment status checks per IP per minute |
| `HOTSPOT_LOGIN_PER_IP` | 60 | Login attempts per IP per minute |
| `HOTSPOT_LOGIN_PER_PHONE` | 10 | Login attempts per customer phone number per minute |
| `HOTSPOT_LOGIN_PER_USERNAME` | 10 | Login attempts per username per minute |
| `HOTSPOT_VOUCHER_PER_IP` | 30 | Voucher attempts per IP per minute |
| `HOTSPOT_VOUCHER_PER_CODE` | 5 | Attempts per voucher code per minute |
| `HOTSPOT_PURCHASE_PER_IP` | 30 | Purchases per IP per minute |
| `HOTSPOT_PURCHASE_PER_PHONE` | 5 | Purchases per phone number per minute |

Customers behind one router usually share its public IP address, so keep the per-IP limits generous on busy hotspots.
