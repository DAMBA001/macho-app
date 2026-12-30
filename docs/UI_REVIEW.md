# UI Review

Day 7 area 3 review of the staging console, captive portal and customer portal. The review covers desktop (1440px) and mobile (390px) widths, with empty-data and populated-data workspaces, and the owner, finance, support and technician roles.

## How it was checked

- Local Laravel server with `APP_ENV=local`, `QUEUE_CONNECTION=sync`, SQLite, `PlanSeeder`, `macho:seed-demo`, and additional demo packages, subscribers, invoices, a payment/receipt, a ticket, a voucher, an SMS record, a live session and enabled hotspot router connections.
- Chromium via Playwright at 1440x900 and 390x900. Each page was measured for document horizontal overflow, table internal overflow, elements clipped past the right viewport edge, HTTP status and uncaught JavaScript errors.
- Dashboard links were followed for each role to verify they do not lead to a 403 page.
- Form submission was exercised in the browser to confirm validation errors are shown and entered values are retained.
- Automated guards live in `tests/Feature/Ui/UiLayoutTest.php`.

## What was fixed

### From the partial Day 7 UI fixes branch (#36)

- Wide tables now use `macho-table-stacked` with `data-label` on cells, so rows stack below 1280px instead of clipping horizontally. Updated across sites, routers, packages, subscribers, payments, billing, messaging, reports, operations, platform, onboarding, scanner readiness and activity views.
- `resources/css/app.css` improves stacked-cell wrapping, action alignment, truncation and flex wrapping, fixes dark `textarea` backgrounds and keeps the chain map scroll container positioned.
- `resources/views/onboarding/index.blade.php` and `resources/views/onboarding/partials/dashboard.blade.php` add the getting-started and dashboard onboarding panels.
- `resources/views/platform/index.blade.php` and `resources/views/platform/status.blade.php` provide the platform admin workspace list and status page.
- `resources/views/scan-results/show.blade.php`, `resources/views/sites/show.blade.php`, `resources/views/subscribers/show.blade.php` and other detail pages replace overflowing table wrappers with stacked layouts.

### Integration fixes

- `resources/views/sites/show.blade.php`: converted an inline `@php(...)` setup-step tag assignment to a block `@php ... @endphp`. The single-line directive left the PHP block unclosed in the compiled Blade output and caused a `ParseError: syntax error, unexpected token "endif"` on `/sites/{site}` and on any test rendering that page.
- `resources/views/dashboard.blade.php`: hide setup-step links to create pages that the signed-in role cannot open, fall back to `/sites` for the command-center next action when it is gated, and pass `label` to the two `x-ui.empty-state` instances.
- `resources/views/sessions/index.blade.php`: added `data-label` attributes to the two cells that lacked them in the stacked subscriber and action columns.
- `app/Services/Radius/RadiusAccessAuthorizer.php`, `app/Enums/AccessDenialReason.php`, `app/Services/Sessions/SessionFormat.php` and `app/Http/Controllers/Hotspot/CaptivePortalController.php`: refuse RADIUS authorization for suspended or cancelled workspaces with the new `WorkspaceSuspended` denial reason, matching the console, customer portal, captive portal, API and webhook suspension checks.
- `config/queue.php`: raised `DB_QUEUE_RETRY_AFTER` from 90 to 180 seconds so queued jobs survive `CloseStaleSessions`' 120-second timeout.
- `docs/HANDOVER.md` and `docs/STAGING.md`: linked the Day 7 review docs, added the `platform:grant-admin` command and `SESSION_SECURE_COOKIE=true`, and added `/getting-started` and `/platform` suspend/restore smoke checks.

## Findings

- 76 reviewed console, portals, receipt, export-ready, message review, compensation, bulk compensation, hotspot preview, getting-started and platform page loads rendered at both 1440px and 390px, with both empty and populated data: 0 HTTP errors, 0 horizontal document overflow, 0 internal table overflow, 0 elements clipped past the right viewport edge.
- No uncaught JavaScript errors were observed.
- Form validation errors render inline and entered values are preserved (verified on `/sites/create` with a missing name and a filled location at both 1440px and 390px, and on `/payments/create` with an unknown subscriber account number).
- Role navigation from the dashboard stayed within each role's permissions; no dashboard link returned 403 for owner, finance, support or technician.
- Signup → email verification → `/getting-started` → package → subscriber → payment → receipt, router and session pages passed in the browser with no overflow or JavaScript errors.
- `/exports/payments/ready` correctly requires password confirmation and then renders the CSV download page.
- `/getting-started` and `/platform` render at both widths; platform admin suspend and restore both completed and recorded their audit reasons with no overflow.
- Local setup needed the `intl` PHP extension enabled for `/imports` (Laravel `Number::fileSize`), plus `gd` and `bcmath` as documented in the README. PostgreSQL is verified by GitHub CI rather than this local SQLite workstation.

## Controller or route changes needed

None outstanding from the UI review. The RADIUS suspended-workspace gap reported in the checkpoint was fixed in code rather than documented as a known limitation. Browser smoke checks of `/getting-started` and `/platform` (including suspend and restore) and the full signup-to-payment-to-expiry walkthrough are covered by the integration checks and `tests/Feature/EndToEnd`.
