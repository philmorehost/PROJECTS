# DGV7 error alerts

The DGV7.0-SAAS and DGV7.0-NON-SAAS PHP exception and fatal-error handlers write diagnostics to the protected `logs/php_errors.log` file and send a short alert through the configured platform mailer:

- **SAAS:** the first configured super-admin email.
- **NON-SAAS:** the standalone site administrator email (`sas_vendors.id = 1`).

For deployments where the database is unavailable during startup, configure the trusted server environment variable `DGV_ERROR_ALERT_EMAIL` with an administrator mailbox. A valid value overrides the database recipient. Do not put this address in a public request parameter or source-controlled file.

To limit abuse, identical incidents are suppressed for 15 minutes and no more than five distinct incident emails are sent per site per hour. Alerts include the request path without query parameters and a redacted, truncated error message; they never include request bodies or stack traces. Server logs include the request method/path and stack frames (without function arguments), plus database error codes/messages where a guarded KYC policy query fails. For a KYC policy error, use the timestamp to correlate the `[DGV-EXCEPTION]` stack trace with the `[DGV-KYC]` reason in `logs/php_errors.log`; the latter distinguishes a missing vendor row, unavailable connection, and SQL/schema failure. The generic error page says the team was notified only when the mailer reports success; otherwise it says the error was logged.

The SaaS vendor schema includes `force_kyc` with a disabled-by-default value. The installer creates it for new databases, and the KYC policy check repairs this specific missing column on existing databases before retrying the check. The repair requires the database user to have `ALTER TABLE` permission; if that is denied, the site fails closed and logs the database error for the administrator.

Alert delivery depends on the configured SMTP/PHP mail transport. Verify that transport and check `logs/mail-errors.log` if an alert is not received.

## New SaaS installation troubleshooting

The SaaS installer now writes `func/db-json.php` using PHP-safe serialization and does not advance past the database step unless the required tables and current `bc_schema_version` marker are present. If setup is interrupted, correct the database permissions and submit the database step again; it re-runs the schema setup rather than marking an incomplete install as complete. The installer log entry is in `logs/php_errors.log`.
