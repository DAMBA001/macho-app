# Platform admin and getting started

## Getting started checklist

`/getting-started` (`getting-started.index`) is a fixed checklist that takes a new ISP from workspace branding to its first paid subscriber. It needs the `workspace.manage` permission, which owners and admins have.

The sidebar links to it under Workspace, and the dashboard shows a link for the same users. The steps are defined in `app/Http/Controllers/Onboarding/GettingStartedController.php`. The checklist does not track progress. The monitoring setup at `/setup` is separate.

## Platform admin console

`/platform` (`platform.index`) lists every workspace with its company name, slug, owner email, status, plan, and subscriber and router counts. Search matches the company name or slug.

### Access

Only active users with `users.is_platform_admin` set can open the console. Everyone else gets a 404. The flag cannot be mass-assigned, so grant and revoke it from the server:

```bash
php artisan platform:grant-admin admin@example.com
php artisan platform:revoke-admin admin@example.com
```

The user must already exist and must have verified their email. The console sits outside the workspace subscription check, so a platform admin can still open it when their own workspace has no access.

### Suspending and restoring

Suspending sets `accounts.status` to `suspended`, which locks that workspace's staff out of the console and makes `RadiusAccessAuthorizer` refuse subscriber logins with the `workspace_suspended` denial reason. Restoring puts back the status the workspace had before it was suspended.

- Both actions require password reconfirmation and a reason.
- A platform admin cannot suspend the workspace they belong to or own.
- Each action is written to the affected workspace's audit log as `workspace.suspended` or `workspace.restored`. The entry's context holds the reason and `previous_status`. Staff in that workspace can read the reason.
- Entries use the `system` source, so the workspace sees them as a system action. The acting admin's user ID is still stored on the entry.
- If a workspace was suspended outside this console, restoring uses `platform.fallback_restore_status` (`trial`).

### Configuration

`config/platform.php` sets the page size (`per_page`), the longest reason (`max_reason`) and the fallback restore status.
