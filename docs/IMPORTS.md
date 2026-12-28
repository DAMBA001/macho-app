# Subscriber import

Staff with `subscribers.import` open `/imports`, or use **Import** on the subscriber list, to create subscribers from a CSV file.

## Flow

1. Download the template and fill in one row per subscriber.
2. Upload the file. The preview checks every row and lists its errors. No subscribers are created yet.
3. Confirm the preview. Valid rows are created by a queued job on the `default` queue, and rows with errors are skipped.
4. The import page shows progress, then the number of created and failed rows and the reason for each row that was not imported.

## Columns

The header must contain exactly these columns, in any order. Column names are not case-sensitive.

| Column | Rules |
| --- | --- |
| `type` | Required. `pppoe` or `hotspot`. IP/MAC bindings need a MAC or IP address, so they are added from the Subscribers page. |
| `name` | Required. Up to 255 characters. |
| `username` | Optional. Letters, numbers and `. _ - @ +`. Blank generates one. |
| `password` | Optional. 4 to 64 characters, stored as `access_password`. Blank generates one. |
| `phone` | Optional. Local or international format. |
| `email` | Optional. |
| `address` | Optional. Up to 255 characters. |
| `package` | Optional. Name of an unarchived `live` or `hidden` package in the workspace. |
| `router` | Optional. Name of a router in the workspace. |
| `expires_at` | Optional. `YYYY-MM-DD`, `YYYY-MM-DD HH:MM` or `YYYY-MM-DD HH:MM:SS`, read in `accounts.timezone`. A date alone means midnight at the start of that day. Blank leaves `expires_at` out, so the subscriber starts expired. |

Package and router names match without regard to case. When several share a name, an exact match wins; otherwise the row is rejected as ambiguous. The package must support the subscriber type and be available on the chosen router.

A username that appears more than once in the file is rejected on every row that uses it. Usernames already used in the workspace, including those of deleted subscribers, are rejected too. Setting `expires_at` also needs `subscribers.change_expiry`.

Files must be UTF-8 and comma-separated. Blank lines are ignored.

## Running an import

- `RunSubscriberImport` creates subscribers with `SubscriberService::create` inside `TenantContext::runAs`. Each job handles one chunk and queues the next.
- Each subscriber and the import's progress are saved in the same transaction. Confirming a preview twice, or running a job twice, does not create duplicates.
- Rows are checked again when they are imported. A row that is no longer valid is recorded as failed.
- The audit entries for created subscribers name the staff member who confirmed the import. If that person loses `subscribers.import`, the import stops.

## Files and secrets

- The upload is encrypted and kept on a private disk. The database and session never hold passwords.
- The preview shows only whether a password was provided.
- The file is deleted when the import finishes or stops, when the preview is discarded, and when the preview expires.
- The `imports:prune` schedule runs every ten minutes. It expires old previews, stops stalled imports and removes old summaries.

## Routes

| Route | Permission |
| --- | --- |
| `imports.create`, `imports.template`, `imports.store`, `imports.show`, `imports.progress`, `imports.destroy` | `subscribers.import` |
| `imports.confirm` | `subscribers.import` and `reconfirm` |

Audit actions: `import.previewed`, `import.started`, `import.completed`, `import.failed`, `import.discarded`.

## Settings

| Variable | Default | Meaning |
| --- | --- | --- |
| `IMPORTS_DISK` | `local` | Private disk for uploads |
| `IMPORTS_MAX_ROWS` | `5000` | Most rows per file, never below 1,000 |
| `IMPORTS_MAX_KILOBYTES` | `2048` | Largest upload |
| `IMPORTS_PREVIEW_MINUTES` | `60` | How long a preview stays available |
| `IMPORTS_STALL_MINUTES` | `30` | Time without progress before an import is stopped |
| `IMPORTS_RETENTION_DAYS` | `30` | How long summaries are kept |
| `IMPORTS_CHUNK_SIZE` | `100` | Rows per queued job |
| `IMPORTS_UPLOADS_PER_MINUTE` | `10` | Uploads per staff member each minute |

A queue worker must process the `default` queue, and the Laravel scheduler must run.
