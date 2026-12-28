# Expenses and equipment

The operations module keeps the business expense ledger at `/expenses` and the equipment inventory at `/equipment`.

## Expenses

An expense has a category, description, amount, payment method, optional reference, date and optional site. Amounts are stored in minor units of the workspace currency. The date is a calendar day in the workspace timezone, stored as the start of that day in UTC.

The ledger filters by search, category, method, site, receipt and date range. Totals cover every matching expense and are broken down by category and by day, week, month or year. Expenses are kept apart from the payments ledger.

### Receipts

Each expense can hold one receipt: a JPEG, PNG or WebP image or a PDF of up to `OPERATIONS_RECEIPT_MAX_KB` (5 MB by default). The type is read from the file contents and must match the file extension. PHP's `upload_max_filesize` and `post_max_size` must allow files of that size.

Files live on the private `operations` disk, which `OperationsServiceProvider` registers at `storage/app/operations` unless `OPERATIONS_RECEIPT_PATH` names another folder. `expenses.receipt` serves them to users with `expenses.view`. Images open inline and PDFs download. Replacing or removing a receipt, or deleting the expense, deletes the old file.

## Equipment

An item records its type, model, serial number, MAC address, supplier, purchase date, warranty end, price and amount paid. Serial numbers and MAC addresses are unique within a workspace. MAC addresses are stored in uppercase with colons. The amount paid cannot exceed the price.

- Items that are in stock or returned can be assigned to a subscriber by account number. Deleted and blocked subscribers cannot receive equipment.
- A return clears the subscriber and marks the item returned or damaged.
- `equipment.recovery` lists assigned items whose subscriber is expired (after any grace period), blocked or deleted. The `subscriber` relation includes deleted subscribers.
- Assignment history comes from the `equipment.assigned` and `equipment.returned` audit entries.
- `equipment.index?subscriber_id=<id>` shows the equipment one subscriber holds.
- Users with `routers.view` see a link to the access point view.

## Routes

| Route | Permission |
| --- | --- |
| `expenses.index`, `expenses.show`, `expenses.receipt` | `expenses.view` |
| `expenses.create`, `expenses.store`, `expenses.edit`, `expenses.update` | `expenses.manage` |
| `expenses.destroy` | `expenses.manage` and `reconfirm` |
| `equipment.index`, `equipment.recovery`, `equipment.show` | `equipment.view` |
| `equipment.create`, `equipment.store`, `equipment.edit`, `equipment.update`, `equipment.assign`, `equipment.return` | `equipment.manage` |
| `equipment.destroy` | `equipment.manage` and `reconfirm` |

## Settings

`config/operations.php` holds the categories, methods, equipment types and limits. Environment variables: `OPERATIONS_MAX_AMOUNT_MINOR`, `OPERATIONS_RECEIPT_MAX_KB`, `OPERATIONS_RECEIPT_PATH` and `OPERATIONS_WARRANTY_WARNING_DAYS`.
