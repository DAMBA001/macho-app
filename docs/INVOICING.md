# Invoices and receipts

The invoicing module bills subscribers, collects payments against those bills and produces receipts for confirmed payments.

## Pages

| Route | Permission | Purpose |
| --- | --- | --- |
| `invoices.index`, `invoices.show`, `invoices.pdf` | `invoices.view` | List, view and download invoices |
| `invoices.create`, `invoices.preview`, `invoices.draft`, `invoices.store`, `invoices.renewal` | `invoices.manage` | Draft, preview and issue invoices |
| `invoices.cancel` | `invoices.manage` and `reconfirm` | Cancel an unpaid invoice |
| `invoices.settings.edit`, `invoices.settings.update` | `invoices.manage` and `reconfirm` | Prefix, tax and recurring options |
| `invoices.payments.store`, `invoices.payments.refresh` | `invoices.view` and `payments.create` | Take or check a payment |
| `receipts.show`, `receipts.pdf` | `payments.view` | View and download a receipt |
| `receipts.resend` | `payments.view` and `messages.send` | Resend the receipt by SMS |

`/invoices?subscriber_id=<id>` lists one subscriber's invoices. Money totals on the list need `revenue.view`.

## Invoices

- Numbers come from the `invoice` sequence and the workspace prefix, such as `INV-000001`.
- One workspace tax rate, stored in basis points, is added on top of the subtotal. Each invoice keeps the rate it was issued with.
- Itemized invoices are previewed before they are issued. They do not renew service.
- Renewal invoices bill the subscriber's package after any active discount. A subscriber has at most one open renewal invoice. The package must be unarchived, `live` or `hidden`, priced, support the subscriber type and be available on the subscriber's router.
- Creating an invoice dispatches `InvoiceIssued`.
- Only invoices with nothing paid can be cancelled.

## Payments

`PaymentService` calls `InvoiceService::applyPayment` inside the confirmation transaction. The invoice row is locked and `payments.applied_at` prevents a payment from being added twice.

- A part payment sets `partial`. Reaching the total sets `paid`.
- When an invoice becomes paid and `payments.renews_service` is true, service is renewed with `ServiceExtensionReason::Payment` and that payment as the source. Renewal is skipped, with an audit entry, when the subscriber or package is gone or another payment on the invoice still holds a renewal.
- A payment that arrives after an invoice was paid or cancelled is added to `paid_minor`, leaves the status unchanged and is audited as `invoice.late_payment`.
- `PaymentReversed` removes the reversed amount and recomputes the status.
- Payments taken from the invoice page cannot exceed the balance. Mobile money uses `PaymentService::initiate`, and cash and bank use `PaymentService::recordManual`.

## Schedules

Both run on the `payments` queue.

- `invoicing:generate-renewals` runs hourly. It issues renewal invoices for active PPPoE subscribers whose service ends within the workspace's lead time. A renewal invoice that was cancelled is not reissued for the same expiry.
- `invoicing:mark-overdue` runs every 15 minutes and marks unpaid invoices past `due_at` as `overdue`.

## Receipts

Receipts exist only for confirmed payments. Resending uses `Messenger::notify` with `MessageEvent::PaymentReceived` and the `amount` and `reference` variables.

## PDFs

PDFs are rendered with dompdf. Remote resources, PHP and JavaScript are disabled and only `data://` resources are allowed. The workspace logo is embedded as a PNG data URI. Workspace terms are rendered as plain text.

## Settings

Workspace values live in `accounts.settings.invoicing`: `prefix`, `tax_rate_bps`, `due_days`, `recurring_enabled` and `recurring_lead_days`.

| Variable | Default | Meaning |
| --- | --- | --- |
| `INVOICING_PREFIX` | `INV-` | Default invoice prefix |
| `INVOICING_TAX_RATE_BPS` | `0` | Default tax rate in basis points |
| `INVOICING_DUE_DAYS` | `7` | Default days until an invoice is due |
| `INVOICING_RECURRING_ENABLED` | `true` | Default for automatic renewal invoices |
| `INVOICING_RECURRING_LEAD_DAYS` | `5` | Default days before expiry to issue renewal invoices |
| `INVOICING_MAX_TOTAL_MINOR` | `1000000000` | Largest invoice total in minor units |
| `INVOICING_SCHEDULE_RECURRING` | `true` | Run the renewal schedule |
| `INVOICING_SCHEDULE_OVERDUE` | `true` | Run the overdue schedule |

## Audit actions

`invoice.issued`, `invoice.payment_applied`, `invoice.late_payment`, `invoice.overpaid`, `invoice.renewal_skipped`, `invoice.payment_reversed`, `invoice.cancelled`, `invoice.overdue`, `invoicing_settings.updated`, `receipt.resent`.
