# Payments

The payments module collects mobile money, records cash and bank receipts, and keeps an append-only ledger. Staff open it at `/payments`.

## Gateways

`PaymentsServiceProvider` registers two adapters in `billing.payment_gateways`:

| Provider | Use |
| --- | --- |
| `iotec` | iOtec Pay collections in sandbox mode |
| `simulator` | Local stand-in used when no iOtec credentials exist |

New payments use iOtec when the workspace has saved credentials or the environment provides them. Otherwise they use the simulator. The simulator is refused when `APP_ENV=production`.

The simulator confirms every payment except those whose payer number ends in `0000`. Simulated payments are labelled in the console. A queued job delivers the simulator's signed callback a few seconds after the prompt is sent.

### iOtec sandbox

Save the client ID, client secret, wallet ID and a callback secret under **Payments → Gateway settings**, or set the environment variables below. Collections are always sent in iOtec's test currency `ITX`, so this adapter cannot move real money. iOtec's test numbers work here, for example `0111777771` for success and `0111777991` for failure.

To receive callbacks, add the callback URL shown on the settings page as a Collection callback on the iOtec wallet, with a security header `X-Callback-Secret` set to the callback secret. The adapter checks that header and then reads the collection back from iOtec before applying anything.

## Lifecycle

1. `PaymentService::initiate` creates a pending payment and sends it to the gateway.
2. A callback to `POST /api/callbacks/payments/{callbackKey}` or the polling job reports the result.
3. `applyResult` locks the payment row. A result whose amount or currency differs from the payment is rejected and logged.
4. Confirmation posts one ledger entry and, for renewals, calls `SubscriberService::renew` with the payment as its source in the same transaction. Repeated results change nothing.
5. `PaymentService::reverse` adds an opposite ledger entry and marks the payment reversed.

Invoice payments call `InvoiceService::applyPayment` when that contract is bound. Until then they are confirmed and left unapplied. Installation and other payments never renew service.

`PaymentConfirmed`, `PaymentFailed` and `PaymentReversed` are dispatched after the transaction commits. Each step is also written to `payment_events`.

## Matching

- Callbacks find a payment by its `reference` or the provider's reference.
- A payment created without a subscriber is matched by `metadata['payer_reference']` against subscriber account numbers.
- A confirmed collection started at the provider with a subscriber account number as its reference creates a payment for that subscriber. This is off when the workspace relies on shared environment credentials. It renews only when the amount covers the subscriber's package price.

## Packages

New payments accept only unarchived packages. `off` packages are refused, and `hidden` packages can be sold only from the console. Existing payments keep showing archived packages.

## Calling the service

`PaymentRequest::$metadata` accepts `payer_reference` and, for manual payments, `idempotency_key`. Call `initiate` outside a database transaction because it contacts the gateway.

## Workers

Run the scheduler and a queue worker that listens on the `payments` queue:

```bash
php artisan schedule:work
php artisan queue:work --queue=payments,network,messaging,default
```

## Settings

| Variable | Default |
| --- | --- |
| `IOTEC_CLIENT_ID`, `IOTEC_CLIENT_SECRET`, `IOTEC_WALLET_ID` | unset |
| `IOTEC_CALLBACK_SECRET` | unset |
| `IOTEC_AUTH_URL` | `https://id.iotec.io/connect/token` |
| `IOTEC_BASE_URL` | `https://pay.iotec.io/api` |
| `IOTEC_TIMEOUT` | 15 |
| `PAYMENTS_POLLING_ENABLED` | true |
| `PAYMENTS_POLL_MIN_AGE_SECONDS` | 30 |
| `PAYMENTS_POLL_INTERVAL_SECONDS` | 60 |
| `PAYMENTS_POLL_MAX_AGE_HOURS` | 24 |
| `PAYMENTS_POLL_BATCH` | 200 |
| `PAYMENTS_CALLBACK_PER_IP`, `PAYMENTS_CALLBACK_PER_KEY` | 120 per minute |
| `PAYMENTS_REFRESH_SECONDS` | 15 |
| `PAYMENTS_MAX_AMOUNT_MINOR` | 1000000000 |
| `PAYMENTS_RECEIPT_PREFIX` | `RCT-` |
| `PAYMENTS_SIMULATOR_AUTO_SETTLE` | true |
| `PAYMENTS_SIMULATOR_DELAY_SECONDS` | 5 |
