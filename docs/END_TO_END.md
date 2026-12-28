# End-to-end tests

The tests in `tests/Feature/EndToEnd/` drive the billing application through its HTTP routes. Each one starts from a new operator who registers at `/register`, verifies their email and works on the trial subscription that registration creates. No product services are mocked.

## Covered flows

### Full loop: `FullLoopTest`

`test_a_new_operator_goes_from_signup_to_payment_access_and_expiry` follows one operator from signup to expiry:

1. Register with a name, company, country, email and password, and open the link from the verification email.
2. Create a package with `packages.store`.
3. Confirm the password, add a router with `routers.store`, create a setup command with `routers.setup`, download the setup script as the router would, check the connection and configure PPPoE with `routers.services`.
4. Create a subscriber with `subscribers.store` and see RADIUS refuse the login.
5. Start a mobile-money payment with `payments.store` and deliver the same signed simulator callback twice.
6. Confirm one ledger entry, one service extension and one delivered payment SMS.
7. Authorize the login, start a RADIUS session and find it on `sessions.index`.
8. Compare today's and this month's revenue from `analytics.dashboard` with the ledger.
9. Travel past expiry and run the `sessions:expire-subscribers` schedule. The session is disconnected and RADIUS refuses the next login.

`test_a_repeated_callback_for_a_second_payment_renews_once_more` pays twice and replays each callback. Each payment renews the subscriber exactly once.

### Customer journeys: `CustomerJourneyTest`

- **Captive portal purchase.** A customer picks a hotspot package, pays by mobile money, receives credentials and gets online.
- **One-time voucher.** Staff generate and print a voucher. A customer redeems it on the captive portal and gets online. A second device cannot reuse the code.
- **Invoice paid in part and in full.** A renewal invoice takes a cash part payment, which leaves access off, and a mobile-money payment for the balance, which settles the invoice and renews service once.
- **Customer portal.** A subscriber signs in, renews by mobile money and opens a support ticket. Staff reply and the subscriber answers.

### Tenant isolation: `TenantIsolationTest`

Two operators register and each builds a full set of billing data. Each workspace is then checked against the other:

- Every console `*.show` route, and the other console pages that open one record, load for the workspace's own record and return 403 or 404 for the other workspace's record.
- Modules without a show route are covered through their record pages: package edit and archive, the hotspot login page, and disconnecting a session.
- Lists, search, CSV exports and dashboard revenue contain only the workspace's own data.
- The customer portal and `/api/v1` record routes hide the other workspace's records.
- The captive portal refuses another workspace's router, packages, vouchers and purchases, and RADIUS refuses another workspace's subscriber.

`test_console_records_are_hidden_from_the_other_workspace` also fails when a new `*.show` route is added without a matching entry in `TenantIsolationTest`. `two-factor.show` and `staff.invitations.show` are excluded because they do not open a record by ID, and `platform.*` routes are excluded because platform admins work across workspaces.

## Shared setup

`DrivesOperator` combines the helpers in `tests/Feature/Radius/BuildsRadius.php` and `tests/Feature/Portal/BuildsPortal.php` with steps for registration, packages, routers, subscribers, payments, callbacks and RADIUS.

- It seeds the platform plans with `PlanSeeder` and turns off the test suite's unlimited plan, so the operator runs on the real trial.
- Payments use the simulator with automatic settlement off, so each payment settles only when its callback arrives. SMS uses the simulator. Outbound HTTP requests are refused.
- Routers and disconnects use the fake drivers that the `testing` environment selects.
- Callbacks, RADIUS requests and the setup download run without the operator's session. Every request starts with no leftover tenant.

## Running the tests

On SQLite:

```bash
php artisan test tests/Feature/EndToEnd
```

On PostgreSQL, point the tests at an empty database. The tests rebuild its schema.

```bash
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 \
DB_DATABASE=macho_test DB_USERNAME=macho DB_PASSWORD=macho DB_URL= \
php artisan test tests/Feature/EndToEnd
```

To run one flow:

```bash
php artisan test tests/Feature/EndToEnd/FullLoopTest.php
php artisan test --filter=CustomerJourneyTest
```

CI runs these tests with the rest of the suite on PostgreSQL.

## Limits

These tests run inside PHPUnit with simulated payments, SMS and routers. They do not replace a check on a RouterOS virtual machine or physical hardware, or with live payment and SMS providers.
