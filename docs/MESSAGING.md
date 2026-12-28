# SMS messaging

The messaging module sends automatic SMS to subscribers and keeps a delivery log at `/messages`.

## Sending

`App\Contracts\Messenger` is bound to `App\Services\Messaging\SmsMessenger`.

- `send(OutboundMessage)` stores a queued message and dispatches `SendMessage` on the `messaging` queue after the current transaction commits. A repeated `dedupeKey` in the same account returns the existing message. Only the `sms` channel is supported. Invalid recipients or bodies raise `ValidationException`.
- `notify(Subscriber, MessageEvent, $variables, $dedupeKey)` renders the account's template for that event. It returns `null` when the template is off, when no template exists for the event, or when the subscriber has no usable phone number.
- Both calls act for the active account. A subscriber from another account raises `ModelNotFoundException`.

Each message is attempted once. A failure is recorded on the message with a reason.

## Providers

| Key | Adapter |
| --- | --- |
| `africastalking` | Africa's Talking sandbox |
| `simulator` | Local simulator that records messages as delivered |

Credentials saved on the account's SMS integration are used first. Otherwise the server credentials below are used. With neither, the simulator runs outside production. In production the simulator is refused, and automatic notifications are skipped until a provider is configured.

Staff with `integrations.manage` configure the provider at `/messages/provider`. That page requires password confirmation. API keys are stored encrypted and are never shown again.

## Delivery reports

Set the delivery report URL shown on the provider page in the Africa's Talking dashboard. It has the form `/api/callbacks/messaging/{callbackKey}`.

`Success` marks a sent message delivered. `Failed` and `Rejected` mark it failed. Other known statuses leave it unchanged. Once a message is delivered or failed, later reports are ignored.

## Templates

Templates exist for payment received, voucher issued, expiry reminder and expired. Defaults live in `config/messaging.php`. Edits are stored in `message_templates`.

Variables are written as `{{name}}`. Values are inserted as plain text in a single pass, and templates are never evaluated as code.

Every template can use `company`, `name`, `account_number`, `username`, `package`, `expires_at` and `support_phone`. Payment received also has `amount` and `reference`. Voucher issued also has `voucher_code`.

## Automatic messages

| Trigger | Template | Dedupe key |
| --- | --- | --- |
| `PaymentConfirmed` | `payment_received` | `payment_received:{payment id}` |
| `VoucherRedeemed` | `voucher_issued` | `voucher_redeemed:{voucher id}` |
| `SubscriberExpired` | `expired` | `expired:{subscriber id}:{expiry timestamp}` |
| Scheduled reminder | `expiry_reminder` | `expiry_reminder:{subscriber id}:{expiry timestamp}:{hours}` |

Reminders go to active subscribers whose `expires_at` falls within the account's `reminder_hours` setting. The setting is a number of hours, or a list of hours for several reminders. `0` turns reminders off. Packages that last no longer than the reminder period are skipped. Staff change the setting on the templates page.

## Environment

| Variable | Default | Purpose |
| --- | --- | --- |
| `MESSAGING_AFRICASTALKING_API_KEY` | none | Shared sandbox API key |
| `MESSAGING_AFRICASTALKING_USERNAME` | `sandbox` | Username for the shared key |
| `MESSAGING_AFRICASTALKING_SENDER_ID` | none | Sender ID for the shared key |
| `MESSAGING_AFRICASTALKING_TIMEOUT` | `15` | Request timeout in seconds |
| `MESSAGING_REMINDERS_ENABLED` | `true` | Schedule expiry reminders |
| `MESSAGING_REMINDER_HOURS` | `24` | Default reminder lead time |
| `MESSAGING_REMINDER_CRON` | `*/15 * * * *` | How often reminders are checked |
| `MESSAGING_CALLBACK_RATE_LIMIT` | `300` | Delivery reports per minute for each callback key |

Run a worker for the `messaging` queue and keep `schedule:run` active.
