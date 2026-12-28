# Monitoring data and entitlements

## Retention

`php artisan macho:prune-monitoring-data` runs daily at 01:30 UTC and deletes monitoring history older than the windows in `config/monitoring.php`. Set any window to `0` to keep that data.

| Data | Default days | Environment variable |
| --- | --- | --- |
| Scans, with their gateway health and detected devices | 90 | `RETENTION_SCAN_RESULTS_DAYS` |
| Activity and alerts | 180 | `RETENTION_EVENTS_DAYS` |
| Push snapshots | 30 | `RETENTION_PUSH_SNAPSHOTS_DAYS` |
| Pull monitoring runs | 90 | `RETENTION_PULL_RUNS_DAYS` |
| Closed faults | 365 | `RETENTION_FAULTS_DAYS` |
| Fault alert deliveries | 90 | `RETENTION_FAULT_ALERT_DELIVERIES_DAYS` |
| Scan attempts | 90 | `RETENTION_SCAN_ATTEMPTS_DAYS` |
| Device observations not seen again | 180 | `RETENTION_DEVICE_OBSERVATIONS_DAYS` |

Each gateway keeps its latest successful scan, and scans behind open faults are kept.

## Entitlements

`App\Services\PlanLimitService` decides what an account may use.

- An account needs an `active` or `trial` subscription. Without one, staff can open only Billing and their profile.
- A trial ends at `ends_at` or `renews_at`, whichever comes first. A trial with neither ends `PLATFORM_TRIAL_DAYS` (default 30) after it starts.
- Continuous, pull and push monitoring need `supports_continuous_monitoring`.
- Alerts need `supports_alerts` and reports need `supports_reports`.
- Protect other routes with `EnsurePlanFeature::class.':reports'`.

Tests give each new account a full-featured subscription. Set `protected bool $subscribeNewAccounts = false;` on a test class to opt out.

## Deployment details

Server and deployment checks on the site and scanner readiness pages are shown only to users with `is_platform_admin`.
