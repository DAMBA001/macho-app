# Customer portal

PPPoE subscribers use the customer portal at `/portal/{slug}`, where `{slug}` is `accounts.slug`, to check their service, renew, pay invoices and contact support.

## Staff settings

Users with `workspace.manage` open `/customer-portal` (`portal-settings.index`) to copy the portal link and turn the portal on or off. Saving the switch needs a recent password confirmation. The choice is stored in `accounts.settings.portal.enabled`.

## Access

- The portal answers 403 when the workspace's platform subscription is inactive or the portal is off.
- PPPoE subscribers sign in with their username and access password. Blocked and deleted subscribers cannot sign in. Expired and paused subscribers can.
- Every failed sign-in shows the same message.
- The sign-in lives in the `portal.auth` session key, separate from the staff login. The session ID changes on sign-in.
- The portal session ends when the subscriber is deleted or blocked, their password changes, they stop being a PPPoE subscriber, or `PORTAL_SESSION_MINUTES` passes.

## Pages

| Page | Route | Purpose |
| --- | --- | --- |
| Home | `portal.home` | Connection state, package, expiry, data used and recent payments |
| Renew | `portal.renew` | Renew the current package by mobile money or redeem a voucher |
| Payment | `portal.payments.show` | Follows a payment until it settles |
| Usage | `portal.usage` | Recent sessions and their data use |
| Billing | `portal.billing` | Invoices and receipts |
| Invoice | `portal.invoices.show` | Pay an open balance or download the PDF |
| Receipt | `portal.receipts.show` | Download a confirmed payment's receipt |
| Profile | `portal.profile` | Edit name, email and address |
| Support | `portal.tickets.index` | Open and reply to support requests |

Records that belong to another subscriber return 404.

## Payments

- Payments use `PaymentService::initiate` with channel `portal`. The server works out every amount.
- Renewal is offered when `PaymentPackages::problem($package, 'portal', $subscriber, $router)` allows it and the amount is above zero in the workspace currency. The price includes any active discount.
- When the subscriber has an open renewal invoice, renewing pays that invoice's balance.
- A repeated form submission, or a second attempt while a recent portal payment for the same thing is pending, returns the existing payment.
- While a payment is pending, the page polls `portal.payments.status`. After `PORTAL_GATEWAY_CHECK_SECONDS` the poll also asks the gateway.

## Support requests

Support appears once `TicketService` is bound. The portal sends `subject`, `description` and an optional `category` from `support.tickets.categories` with source `portal`, and shows only comments where `is_internal` is false. Closed requests cannot be replied to.

## Audit

Portal actions are recorded with source `portal`: `portal.login`, `portal.logout`, `portal.renewal.started`, `portal.invoice.payment_started`, `portal.voucher.redeemed`, `portal.profile.updated`, `portal.ticket.opened` and `portal.ticket.replied`. Staff changes are `portal.settings.updated`.

## Configuration

| Variable | Default | Meaning |
| --- | --- | --- |
| `PORTAL_URL` | `APP_URL` | Public address used for the portal link |
| `PORTAL_ENABLED_BY_DEFAULT` | `true` | Portal state before staff choose |
| `PORTAL_SESSION_MINUTES` | `480` | How long a sign-in lasts |
| `PORTAL_POLL_SECONDS` | `3` | Payment status polling interval |
| `PORTAL_GATEWAY_CHECK_SECONDS` | `10` | Wait before asking the gateway |
| `PORTAL_POLL_TIMEOUT_MINUTES` | `10` | When polling stops |
| `PORTAL_PENDING_PAYMENT_MINUTES` | `5` | How long a pending payment is reused |
| `PORTAL_USAGE_SESSIONS` | `50` | Sessions listed on the usage page |
| `PORTAL_PAGES_PER_IP` | `300` | Pages per minute |
| `PORTAL_STATUS_PER_IP` | `1200` | Status polls per minute |
| `PORTAL_LOGIN_DECAY_SECONDS` | `300` | Sign-in limit window |
| `PORTAL_LOGIN_PER_IP` | `30` | Sign-in attempts per IP |
| `PORTAL_LOGIN_PER_USERNAME` | `8` | Sign-in attempts per username |
| `PORTAL_VOUCHER_DECAY_SECONDS` | `300` | Voucher limit window |
| `PORTAL_VOUCHER_PER_IP` | `20` | Voucher attempts per IP |
| `PORTAL_VOUCHER_PER_SUBSCRIBER` | `8` | Voucher attempts per subscriber |
| `PORTAL_VOUCHER_PER_CODE` | `5` | Voucher attempts per code |
| `PORTAL_PAYMENT_PER_IP` | `20` | Payments per IP per minute |
| `PORTAL_PAYMENT_PER_SUBSCRIBER` | `5` | Payments per subscriber per minute |
| `PORTAL_PAYMENT_PER_PHONE` | `5` | Payments per phone per minute |
| `PORTAL_TICKET_PER_SUBSCRIBER` | `6` | Support messages per minute |
| `PORTAL_ACTION_PER_SUBSCRIBER` | `20` | Profile saves and PDF downloads per minute |
