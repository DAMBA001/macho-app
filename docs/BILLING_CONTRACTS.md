# Billing schema and contracts

This is the shared base for the ISP billing modules. Build against it, and change it only in a small, separate pull request.

## Conventions

- **Tenant.** An ISP is an `Account`. Every billing table has `account_id`.
- **Money.** Store amounts as `bigint` minor units in `*_minor` columns next to a three-letter `currency`. Use `App\Support\Money`. UGX has no minor digits, so `50000` is UGX 50,000. Tax and percentage discounts use basis points (`1800` is 18%).
- **Time.** Store UTC. Display and compute calendar dates in `accounts.timezone`.
- **Units.** Speeds are kbps. Data volumes are bytes.
- **States.** Stored as strings and cast to the enums in `app/Enums`.
- **Secrets.** Encrypted with model casts and hidden from serialization. Lookup tokens are stored as SHA-256 hashes.
- **Phones and MACs.** Store phones in E.164 (`+2567…`) and MACs as uppercase colon-separated values.
- **Names.** `plans` and `subscriptions` remain the platform's own plans. Customer offerings are `packages`. A router is a `MikrotikDevice`, and its billing setup is in `router_connections`.
- **Schema changes.** Add a new migration. Do not edit the `2026_12_28_0000xx` migrations.

## Tenancy

New models use `BelongsToAccount`. Queries return only the active account's rows, and no rows when no account is active.

- Web requests use the signed-in user's account.
- Jobs, commands and callbacks wrap their work in `TenantContext::runAs($account, fn () => …)`.
- Schedulers and lookups by callback key use `TenantContext::acrossAccounts(…)`.
- Public pages such as the captive portal and customer portal call `TenantContext::set($account)` after resolving the account.
- Services accept models and act for the active account. They do not take an account argument.

The monitoring models use `BelongsToAccount` too. In tests, set a tenant with `app(TenantContext::class)->set($account)` before querying them outside a request. Older tests use `Tests\Concerns\BypassesTenancyOutsideRequests`.

## Permissions

`App\Enums\Permission` lists every permission and `App\Enums\Role` maps roles to them. Each permission is registered as a gate:

```php
Route::post('/subscribers', …)->middleware('can:subscribers.create');
$this->authorize(Permission::PaymentsReverse->value);
```

Unknown roles and inactive users have no permissions. `RolePermissionService` applies the same roles to the existing monitoring screens.

## Contracts

| Contract | Owner module |
| --- | --- |
| `AuditLogger`, `SequenceGenerator` | Foundation (implemented) |
| `SubscriberService` | Subscribers (implemented) |
| `RouterProvisioner`, `RouterClient` | Network (implemented) |
| `AccessAuthorizer`, `SessionAccounting` | Radius (implemented) |
| `SessionController` | Sessions (implemented) |
| `PaymentService`, `PaymentGateway`, `Ledger` | Payments (implemented) |
| `Messenger`, `MessageGateway` | Messaging (implemented) |
| `InvoiceService` | Invoicing (implemented) |
| `VoucherService` | Vouchers (implemented) |
| `TicketService` | Support (implemented) |

Bind implementations in `app/Providers/Modules/<Module>ServiceProvider.php`. Register gateway adapters from the owning module's service provider by merging into `billing.payment_gateways` or `billing.message_gateways`. Until an owner lands its implementation, other modules should mock the contract in tests.

Inputs and outputs are the readonly classes in `app/Data`.

## Events

Events in `app/Events` are dispatched after the database transaction commits.

| Event | Dispatched by |
| --- | --- |
| `SubscriberCreated`, `SubscriberRenewed`, `SubscriberAccessChanged` | Subscribers |
| `SubscriberExpired` | Sessions |
| `PaymentConfirmed`, `PaymentFailed`, `PaymentReversed` | Payments |
| `InvoiceIssued` | Invoicing |
| `VoucherRedeemed` | Vouchers |
| `RouterWentOffline`, `RouterCameOnline` | Network |

`PaymentService` calls `Ledger::postPayment` and `SubscriberService::renew` or `InvoiceService::applyPayment` directly, so access does not depend on a listener. Invoice payments only call `InvoiceService::applyPayment`, which is responsible for renewing service. Listeners handle side effects such as messages, disconnects and webhooks. `PaymentReversed` also takes back the time that payment added.

## Idempotency

- `payments` is unique on `(account_id, provider, provider_reference)`.
- `ledger_entries` is unique on `(account_id, idempotency_key)` and is append-only. Positive amounts are money received.
- `service_extensions` is unique on `(source_type, source_id, reason)`, so one payment renews once.
- `messages` is unique on `(account_id, dedupe_key)`.
- `network_sessions` is unique on `(mikrotik_device_id, session_key)`.

## Routes

| File | Use |
| --- | --- |
| `routes/modules/<module>.php` | Staff console routes, behind `auth`, `verified` and `EnsureActiveSubscription` |
| `routes/public/hotspot.php` | Captive portal |
| `routes/public/portal.php` | Customer portal |
| `routes/public/network.php` | Router setup script download |
| `routes/public/staff.php` | Staff invitation acceptance |
| `routes/public/api-callbacks.php` | Payment callbacks |
| `routes/public/api-messaging.php` | Messaging callbacks |
| `routes/public/api-network.php` | RADIUS bridge endpoints |
| `routes/public/api-developer.php` | Public REST API |

Put controllers in `app/Http/Controllers/<Module>/`, services in `app/Services/<Module>/`, views in `resources/views/<module>/` and tests in `tests/Feature/<Module>/`.

Protect sensitive actions with the `reconfirm` middleware. For file downloads, use `reconfirm:<landing route>` so the browser lands on a page that starts the download. See `docs/ACCOUNT_SECURITY.md`.

Record audit entries for new module actions with `AuditLogger`.

## Packages

Archived packages are soft-deleted. Relations from subscribers, service extensions, payments, invoices, vouchers and leads include archived packages, so existing records keep resolving them. New sales should offer only unarchived packages and respect `live`, `hidden` and `off`.

Speeds are kbps with 1 Mbps = 1000 kbps. Data volumes use decimal units, so 1 GB = 1,000,000,000 bytes.

## Queues

Use the names in `config('billing.queues')`: `payments`, `network`, `messaging` and `default`.

## Tables

- Foundation: `staff_invitations`, `audit_logs`, plus new columns on `accounts`, `users` and `mikrotik_devices`
- Customers: `packages`, `package_routers`, `subscribers`, `subscriber_notes`, `subscriber_imports`, `service_extensions`
- Network: `router_connections`, `router_operations`, `router_backups`, `network_sessions`, `access_attempts`, `subscriber_expirations`, `router_status_events`
- Billing: `integrations`, `invoices`, `invoice_items`, `payments`, `payment_events`, `ledger_entries`, `number_sequences`
- Sales and messaging: `voucher_batches`, `vouchers`, `message_templates`, `messages`
- Operations: `tickets`, `ticket_comments`, `leads`, `expenses`, `equipment`
- Developer: `api_tokens`, `webhooks`, `webhook_deliveries`

`subscribers.discount_value` is basis points when `discount_type` is `percent` and minor units when it is `fixed`.
`accounts.settings` holds per-ISP options such as `invoice_prefix`, `tax_rate_bps` and `reminder_hours`.
