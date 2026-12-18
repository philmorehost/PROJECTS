# DGV7 error alerts

The DGV7.0-SAAS and DGV7.0-NON-SAAS PHP exception and fatal-error handlers write full diagnostics to the protected `logs/php_errors.log` file and send a short alert through the configured platform mailer:

- **SAAS:** the first configured super-admin email.
- **NON-SAAS:** the standalone site administrator email (`sas_vendors.id = 1`).

For deployments where the database is unavailable during startup, configure the trusted server environment variable `DGV_ERROR_ALERT_EMAIL` with an administrator mailbox. A valid value overrides the database recipient. Do not put this address in a public request parameter or source-controlled file.

To limit abuse, identical incidents are suppressed for 15 minutes and no more than five distinct incident emails are sent per site per hour. Alerts include the request path without query parameters and a redacted, truncated error message; they never include request bodies or stack traces. Full diagnostics remain server-side. The generic error page says the team was notified only when the mailer reports success; otherwise it says the error was logged.

Alert delivery depends on the configured SMTP/PHP mail transport. Verify that transport and check `logs/mail-errors.log` if an alert is not received.

## New SaaS installation troubleshooting

The SaaS installer now writes `func/db-json.php` using PHP-safe serialization and does not advance past the database step unless the required tables and current `bc_schema_version` marker are present. If setup is interrupted, correct the database permissions and submit the database step again; it re-runs the schema setup rather than marking an incomplete install as complete. The installer log entry is in `logs/php_errors.log`.
