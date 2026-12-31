# API and webhooks

Staff with `developer.manage` manage API tokens and webhooks at `/developer` (`developer.index`).

## API tokens

A token is read-only and holds one or more abilities: `subscribers.read`, `packages.read` and `payments.read`. It may expire at the end of a chosen day in the workspace timezone.

The token is shown once, right after it is created. Only its SHA-256 hash is stored. Revoking a token takes effect on the next request.

A token is refused when it is revoked or expired, when the staff member who created it is inactive or no longer has `developer.manage`, or when the workspace has no active platform subscription. Each endpoint also needs its ability, and the token's creator must still hold the matching `*.view` permission.

## Endpoints

Send `Authorization: Bearer <token>` with every request. Every endpoint is a `GET` under `/api/v1` and reads only the token's workspace.

| Endpoint | Ability | Filters |
| --- | --- | --- |
| `/subscribers` | `subscribers.read` | `type`, `status`, `package_id`, `router_id`, `account_number`, `username`, `phone` |
| `/subscribers/{id}` | `subscribers.read` | |
| `/packages` | `packages.read` | `type`, `status`, `include_archived` |
| `/packages/{id}` | `packages.read` | |
| `/payments` | `payments.read` | `status`, `method`, `subscriber_id`, `package_id`, `router_id`, `created_from`, `created_to` |
| `/payments/{id}` | `payments.read` | |

Lists take `page` and `per_page` (25 by default, up to `DEVELOPER_API_MAX_PER_PAGE`) and return `data`, `meta` and `links`. A single record is returned in `data`.

`created_from` (inclusive) and `created_to` (exclusive) accept an ISO 8601 date or date-time. Values without an offset are read as UTC. URL-encode a `+` in an offset.

Archived packages are left out of the package list unless `include_archived=1`. `/packages/{id}` also returns archived packages, so a subscriber's `package_id` can always be looked up.

Responses contain the fixed fields in `App\Services\Developer\ApiRecords`. Money is in minor units next to a `currency`, speeds are kbps, data volumes are bytes and times are UTC. Access passwords, voucher codes, gateway payloads and internal notes are never included.

Each token may make `DEVELOPER_API_RATE_LIMIT` requests a minute. Responses carry `X-RateLimit-Limit` and `X-RateLimit-Remaining`.

Errors are JSON with `message` and `error`:

| Status | `error` |
| --- | --- |
| 401 | `unauthenticated` |
| 403 | `token_disabled`, `workspace_inactive`, `missing_ability` |
| 404 | `not_found` |
| 405 | `method_not_allowed` |
| 422 | `validation_failed`, with `errors` |
| 429 | `rate_limited`, with `Retry-After` |
| 500 | `server_error` |

## Webhooks

A webhook sends chosen events to an HTTPS URL:

| Event | Raised by |
| --- | --- |
| `payment.confirmed` | `PaymentConfirmed` |
| `payment.reversed` | `PaymentReversed` |
| `subscriber.created` | `SubscriberCreated` |
| `subscriber.renewed` | `SubscriberRenewed` |
| `subscriber.expired` | `SubscriberExpired` |

`webhook.test` is sent when staff choose Send test event.

The body is JSON with `id`, `event`, `created_at` and `data`. `data` uses the same fields as the API. `subscriber.renewed` adds an `extension` object with the reason and the previous and new expiry.

### Verifying a delivery

| Header | Value |
| --- | --- |
| `X-Macho-Event` | Event name |
| `X-Macho-Event-Id` | Event ID, the same on every retry |
| `X-Macho-Delivery` | Delivery ID |
| `X-Macho-Timestamp` | Unix time when this attempt was signed |
| `X-Macho-Signature` | `sha256=` and the hex HMAC-SHA256 of `<timestamp>.<raw body>` |

```php
$body = file_get_contents('php://input');
$timestamp = $_SERVER['HTTP_X_MACHO_TIMESTAMP'] ?? '';
$expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);

if (abs(time() - (int) $timestamp) > 300 || ! hash_equals($expected, $_SERVER['HTTP_X_MACHO_SIGNATURE'] ?? '')) {
    http_response_code(401);
    exit;
}
```

The signing secret is shown once after creation and after replacement. It is stored encrypted.

### Delivery

Deliveries run on the `default` queue. A 2xx response marks the delivery `delivered`. Other failures are retried with growing delays up to `DEVELOPER_WEBHOOK_ATTEMPTS` attempts, then marked `failed`. Redirects are not followed and fail the delivery. Each delivery's status, attempt count and last response are kept in `webhook_deliveries` for `DEVELOPER_WEBHOOK_RETENTION_DAYS`.

Pausing a webhook cancels its waiting deliveries. No deliveries are made while the workspace has no active platform subscription.

### Allowed URLs

Webhook URLs must use HTTPS on a port in `DEVELOPER_WEBHOOK_PORTS` and must not contain credentials. Every address the host resolves to must be public. The host is resolved again before each attempt, and the connection is pinned to the checked address without using a proxy.

## Routes

All routes need `developer.manage`.

| Route | Extra middleware |
| --- | --- |
| `developer.index`, `developer.webhooks.show` | |
| `developer.tokens.create`, `developer.tokens.store`, `developer.tokens.destroy` | `reconfirm` |
| `developer.webhooks.create`, `developer.webhooks.store`, `developer.webhooks.edit`, `developer.webhooks.update` | `reconfirm` |
| `developer.webhooks.resume`, `developer.webhooks.rotate`, `developer.webhooks.destroy` | `reconfirm` |
| `developer.webhooks.pause`, `developer.webhooks.test` | |

## Settings

| Variable | Default |
| --- | --- |
| `DEVELOPER_API_RATE_LIMIT` | 120 requests a minute per token |
| `DEVELOPER_API_FAILED_AUTH_LIMIT` | 30 failed token checks a minute per IP |
| `DEVELOPER_API_MAX_PER_PAGE` | 100 |
| `DEVELOPER_MAX_TOKENS` | 20 active tokens per workspace |
| `DEVELOPER_MAX_WEBHOOKS` | 10 per workspace |
| `DEVELOPER_WEBHOOK_PORTS` | `443,8443` |
| `DEVELOPER_WEBHOOK_TIMEOUT` | 10 seconds |
| `DEVELOPER_WEBHOOK_ATTEMPTS` | 6 |
| `DEVELOPER_WEBHOOK_RETENTION_DAYS` | 30 |
