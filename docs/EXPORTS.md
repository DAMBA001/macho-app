# Search and exports

The exchange module provides the console search at `/search` and CSV exports at `/exports`.

## Search

`search.index?q=` searches subscribers, payments and routers. The sidebar search box submits to it. Any signed-in staff member with a workspace can open the page, and each group appears only with its view permission: `subscribers.view`, `payments.view` or `routers.view`.

- Subscribers match on name, username, account number, phone, email, static IP and MAC address.
- Payments match on receipt number, provider and payer references, payer phone, the full payment reference, and the subscriber's name, account number or username.
- Routers match on name, host, identity, board, gateway MAC and site name.

Each group shows up to `EXCHANGE_SEARCH_LIMIT` results. When more match, subscribers and payments link to their list page with the same search. `LIKE` wildcards in the search text are matched literally.

## Exports

`exports.index` offers a filter form for each export the user may run. The subscriber and payment lists link to their export with the filters in use, and the exports apply those filters the same way the lists do.

| Route | Filters | Permission |
| --- | --- | --- |
| `exports.index` | | `reports.view` |
| `exports.subscribers` | `q`, `type`, `status`, `package_id`, `mikrotik_device_id` | `subscribers.export` |
| `exports.payments` | `q`, `status`, `method`, `purpose`, `provider`, `subscriber_id`, `from`, `to` | `payments.export` |
| `exports.sessions` | `from`, `to`, `q`, `type`, `mikrotik_device_id`, `subscriber_id` | `sessions.view` and `reports.view` |

Related IDs must belong to the current workspace. The sessions page links to `exports.sessions` with its current filters.

Each download needs a recent password confirmation. When one is missing, the user confirms their password and lands on `exports.<export>.ready`, which starts the download with the same filters.

`from` and `to` are `Y-m-d` dates in the workspace timezone and include both days. Payments are filtered by creation time and sessions by start time. A session export without dates covers the last `EXCHANGE_SESSIONS_DEFAULT_DAYS` days, and one export may span at most `EXCHANGE_SESSIONS_MAX_DAYS` days. Session exports include online and ended sessions.

## CSV files

Rows stream newest first, read `EXCHANGE_EXPORT_CHUNK_SIZE` at a time. An export that matches more than `EXCHANGE_EXPORT_MAX_ROWS` rows is refused so that a file is never silently cut short. Invalid filters and refused exports return to the exports page with the error.

Times are ISO 8601 values in the workspace timezone. Amounts are decimal values in the payment's currency. Data volumes are bytes. Every cell goes through `App\Support\CsvCell`, which prefixes values that a spreadsheet could run as a formula, including phone numbers that start with `+`.

Files leave out access passwords, payment metadata, checkout links and gateway payloads. The provider reference is blank for manual payments, which store an internal key there.

Each download records an `export.subscribers`, `export.payments` or `export.sessions` audit entry with its filters, row count and file name.

## Settings

| Variable | Default |
| --- | --- |
| `EXCHANGE_SEARCH_LIMIT` | 10 |
| `EXCHANGE_SEARCH_PER_MINUTE` | 60 |
| `EXCHANGE_EXPORT_MAX_ROWS` | 50000 |
| `EXCHANGE_EXPORT_CHUNK_SIZE` | 500 |
| `EXCHANGE_EXPORT_PER_MINUTE` | 20 |
| `EXCHANGE_SESSIONS_DEFAULT_DAYS` | 30 |
| `EXCHANGE_SESSIONS_MAX_DAYS` | 366 |
