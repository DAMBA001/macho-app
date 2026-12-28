# Dashboard and analytics

The reporting module adds live business figures to the dashboard, an analytics page at `/analytics` and a daily sales email.

## Revenue and dates

Revenue is the sum of `ledger_entries.amount_minor` by `occurred_at` in the workspace currency. Reversals are negative entries, so they reduce revenue on the day they happen. Days and periods are calendar days in `accounts.timezone`. Every total is aggregated in SQL.

## Dashboard figures

`resources/views/reporting/partials/dashboard.blade.php` is included by both dashboards. `ReportingServiceProvider` fills it through a view composer. Users without an account see nothing.

| Figure | Permission | Meaning |
| --- | --- | --- |
| Revenue today, Revenue this month | `revenue.view` | Revenue for the current day and month |
| Active subscribers | `subscribers.view` | Active subscribers whose access, including grace, has not ended |
| Online subscribers | `sessions.view` | Distinct subscribers with an open session |
| Expiring soon | `subscribers.view` | Active subscribers whose `expires_at` falls in the next 7 days |

The page polls `analytics.dashboard` every `REPORTING_POLL_SECONDS`. The JSON response holds only the figures the user may see.

## Analytics

`analytics.index` takes `from` and `to` as `Y-m-d` dates and defaults to the last 30 days. Ranges are limited to `REPORTING_MAX_RANGE_DAYS`. Charts group by day up to 31 days, by week up to 182 days and by month beyond that.

- The revenue chart, top packages, payment methods and payments per router need `revenue.view`.
- The new subscriber chart needs `subscribers.view`. It counts subscribers by `created_at`, including ones deleted later.
- Top packages use `payments.package_id`, or the invoice's package when the payment has none. Archived packages are included.
- Payments per router group by `payments.mikrotik_device_id`. Payments without a router appear as "No router".
- Breakdowns are built from the ledger entries of payments, so reversals reduce them too. The payment count is the number of payments received in the range.

### Profit and loss per site

This section needs `expenses.view` and `revenue.view`. Profit is revenue minus expenses incurred in the range. Revenue goes to the subscriber's site, then to the site of the payment's router. Anything left, and expenses without a site, is shown as "Unassigned".

## Daily sales email

Users with `reports.view` and `revenue.view` choose recipients and a send hour on the analytics page. Only active staff of the workspace with `revenue.view` can be chosen, and this is checked again before each email. No email is sent until someone is chosen.

The `reporting:daily-sales` schedule runs every 15 minutes and queues `SendDailySalesReport` on the `default` queue for each workspace that is due. Once the local send hour has passed, the job emails the previous day's sales through `PlatformMail`. The date is claimed under a row lock before sending, so each day is sent once. If no email could be delivered, the claim is released and a later run retries.

Settings live under `reporting` in `accounts.settings`: `daily_sales_recipients`, `daily_sales_hour` and `daily_sales_sent_for`.

## Routes

| Route | Permission |
| --- | --- |
| `analytics.index` | `reports.view` |
| `analytics.dashboard` | Any of `revenue.view`, `subscribers.view` or `sessions.view`, through the `reporting.dashboard` gate |
| `analytics.daily-sales.update` | `reports.view`, `revenue.view` and `reconfirm` |

## Settings

| Variable | Default |
| --- | --- |
| `REPORTING_POLL_SECONDS` | 30 |
| `REPORTING_MAX_RANGE_DAYS` | 366 |
| `REPORTING_DAILY_SALES_ENABLED` | true |
| `REPORTING_DAILY_SALES_HOUR` | 7 |

Audit actions: `reporting.daily_sales.updated` and `reporting.daily_sales.sent`.
