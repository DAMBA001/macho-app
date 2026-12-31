# SMS messaging

The messaging module sends automatic and staff-written SMS to subscribers and keeps a delivery log at `/messages`.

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

Templates exist for payment received, voucher issued, expiry reminder, expired, invoice issued, credentials and payment instructions. Defaults live in `config/messaging.php`. Edits are stored in `message_templates`.

Variables are written as `{{name}}`. Values are inserted as plain text in a single pass, and templates are never evaluated as code.

Every template can use `company`, `name`, `account_number`, `username`, `package`, `expires_at` and `support_phone`. Payment received also has `amount` and `reference`. Voucher issued also has `voucher_code`. Invoice issued also has `invoice_number`, `amount` and `due_at`. Credentials also has `password`. Payment instructions also has `amount`, which defaults to the subscriber's package price.

`{{password}}` is filled only for credentials messages, always from the stored subscriber record. A `password` value passed to `notify` is ignored. Credentials messages are not sent when the subscriber has no stored password.

## Automatic messages

| Trigger | Template | Dedupe key |
| --- | --- | --- |
| `PaymentConfirmed` | `payment_received` | `payment_received:{payment id}` |
| `VoucherRedeemed` | `voucher_issued` | `voucher_redeemed:{voucher id}` |
| `SubscriberExpired` | `expired` | `expired:{subscriber id}:{expiry timestamp}` |
| `InvoiceIssued` | `invoice_issued` | `invoice_issued:{invoice id}` |
| Scheduled reminder | `expiry_reminder` | `expiry_reminder:{subscriber id}:{expiry timestamp}:{hours}` |

Reminders go to active subscribers whose `expires_at` falls within the account's `reminder_hours` setting. The setting is a number of hours, or a list of hours for several reminders. `0` turns reminders off. Packages that last no longer than the reminder period are skipped. Staff change the setting on the templates page.

## Composing messages

Staff with `messages.send` and `subscribers.view` write messages at `/messages/compose`. Add `?subscriber_id=<id>` to preselect one subscriber. The delivery log and the subscriber page link there.

1. Select subscribers and write one SMS.
2. Review the recipient count, the segments per message and the total segments.
3. Confirm to send.

Each recipient gets a `manual` message queued on the `messaging` queue. Subscribers without a usable phone number are skipped. One send goes to at most `MESSAGING_MAX_RECIPIENTS` subscribers. Each reviewed draft has its own key, and every message uses `compose:{draft id}:{subscriber id}` as its dedupe key, so confirming the same draft twice sends once.

When one subscriber is selected, staff can send that subscriber's credentials or payment instructions through the same review step. Credentials need `subscribers.view_credentials` and password confirmation.

## Hidden message bodies

In the delivery log, credentials messages are shown only to users with `subscribers.view_credentials`, and voucher messages only to users with `vouchers.manage`.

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
| `MESSAGING_MAX_RECIPIENTS` | `200` | Most subscribers in one composed message |
| `MESSAGING_SENDS_PER_MINUTE` | `10` | Composed sends per minute for each workspace |

Run a worker for the `messaging` queue and keep `schedule:run` active.
