# FlowFi

FlowFi is a PHP 8.2+ captive-portal and WiFi-plan starter with server-verified Payhub
NGN and BlockPayne cryptocurrency inline checkout, plus a vendor-neutral router
accounting and access-policy API.

## Requirements

- PHP 8.2+ with PDO MySQL, cURL, and JSON enabled
- MySQL 8+ or MariaDB 10.5+
- An HTTPS domain for the production installer and public webhook delivery
- Payhub NGN public/secret keys and/or a BlockPayne server API key
- BlockPayne webhook secret for signed crypto callbacks
- A router/RADIUS adapter that can report sessions and apply block/unblock/throttle actions
  (contract: `docs/adapter-contract.md`)

## Installation

1. Create an empty MySQL database and a database user with permission to create and
   update tables. The installer imports the schema but does not create databases.
2. Prefer setting the web server document root to `public/`. If your shared host
   requires the project root, the root `index.php` and `.htaccess` route requests
   into `public/`, disable directory listings, and block direct access to private
   project files. Ensure the host uploads hidden files such as `.htaccess` and
   supports Apache-compatible rewrite rules. Visit the site root; if installation
   is incomplete it opens the four-stage installer.
3. Ensure the project root can write a private `.env` file during setup. It is
   outside `public/`; the installer stores database connection settings there.
4. Verify the License Manager key for the domain, connect the database, create the
   first administrator, then sign in at `/admin/login.php`.
5. Set `FLOWFI_HOTSPOT_NAME` in `.env` to the guest-facing venue name. Add SMTP and
   Payhub merchant/cryptocurrency credentials under **Admin → Settings → Server
   configuration** before enabling live payments. The same credentials can still be
   provided through the private `.env` file.
6. Preserve both the database and `.env` when updating application files. The LM
   license key is stored in the `app_settings` database table and is not requested
   again for an already-installed site.
7. For local-only UI work, use PHP's built-in server from this folder after setting
   `APP_ENV=development` and configuring a local database:

   ```sh
   php -S 127.0.0.1:8080 -t public
   ```

8. Copy the generated merchant and crypto webhook URLs from **Admin → Settings** to
   the corresponding Payhub dashboards; no Base URL form field is required.
9. To enable connected-device reporting, set the three `FLOWFI_*` integration
   secrets in `.env`, configure a trusted router/RADIUS adapter to send signed
   accounting events, and have it poll and acknowledge router actions.

The admin router/AP checklists are available at `/admin/network-guides.php` after
sign-in. Admin sign-in is rate limited in the application (5 failures per account / 15
minutes, plus a wider per-IP limit). In production still apply generic rate limiting at
the web server or reverse proxy. If TLS terminates at a trusted reverse proxy, set
`FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY=true` only when that proxy overwrites
`X-Forwarded-Proto`/`X-Forwarded-Host` and direct app access is blocked.

The admin settings page lets an administrator update SMTP delivery and the Payhub
merchant (`merchant.payhub.com.ng`) and cryptocurrency (`blockpayne.payhub.com.ng`)
credentials. Secret fields are write-only: blank preserves the saved value, and an
explicit remove checkbox clears it. Webhook URLs are generated from the current site
address and can be copied directly into each provider dashboard.

The supplied plans are examples; review and edit them in `database/schema.sql` before
launch. Never commit `.env` or use live payment keys during local testing.

## Multi-tenant core

FLOWFI v4 introduces multi-tenancy: each business can have its own branches, locations,
gateways, plans, devices, vouchers, orders and staff. Key design decisions:

- The default business slug `default` is **omitted from URLs** (`?b=` dropped for `default`),
  so existing single-venue links (`/`, `/payment.php`, `/redeem.php`, etc.) keep working
  unchanged.
- Admin sessions carry an active `business_id` and role; the runtime business drives
  branding via `flowfi_hotspot_name()`.
- Public guest portals are accessed with `/?b=<slug>` (e.g. `/?b=cafe`).
- All admin/API routes enforce authentication and authorization.
- Tenant columns (`business_id`, `gateway_id`) have been added to `packages`, `payment_orders`,
  `subscriptions`, `devices`, `voucher_batches`, `vouchers`, `admin_audit`, `router_events`,
  `router_actions`, and `email_queue`.

### Admin pages

The following new admin pages are available after sign-in. The capability matrix
(owner, manager, support) is defined in `src/Tenancy/Tenancy.php`:

- `/admin/structure.php` — create/edit branches, locations, gateways (with router ID,
  vendor, is-active toggle, FK-safe delete). Guarded by `manage_structure`.
- `/admin/staff.php` — add staff by email + role (owner/manager/support), change role,
  remove membership (guard: cannot remove the last owner). Guarded by `manage_staff`.
- `/admin/businesses.php` — super-only (`if (!is_super) flowfi_admin_forbid`). Create new
  businesses (name, optional slug), toggle active/suspended (cannot suspend the last active
  business). Guarded by `manage_settings`.

### New capabilities

Owner = dashboard, view_orders, manage_orders, manage_plans, manage_vouchers, manage_devices,
  view_audit, manage_settings, manage_structure, manage_staff
Manager = dashboard, view_orders, manage_orders, manage_plans, manage_vouchers, manage_devices,
  view_audit
Support = dashboard, view_orders, manage_devices

### Gateways and router IDs

Gateways have a `router_id VARCHAR(64)` column. The router adapter's `router_id` value
must match what the adapter sends in signed events. Gateways without a router ID can still
be used (router_id NULL). Each gateway must have a unique router_id across the tenant.
Check the admin sidebar Network guides after sign-in.

### Tenant branding

`flowfi_hotspot_name()` follows the active business. `business_settings.site_title` is per
business. Guests see `/?b=<slug>` branded links; the default business stays at `/`.

## Operations

### Scheduled jobs (required)

Add these to cron (adjust the path). The reconcile job is what closes the gap when a
webhook is missed or arrives late; without it a paid order can stay pending.

```cron
# every 5 minutes: re-verify open orders with the provider and expire stale ones
*/5 * * * * php /path/to/flowfi/cron/reconcile.php >> /var/log/flowfi-cron.log 2>&1
# every minute: deliver queued receipts and alerts
* * * * * php /path/to/flowfi/cron/mail.php >> /var/log/flowfi-cron.log 2>&1
# daily 03:10 UTC: prune old usage/webhook rows
10 3 * * * php /path/to/flowfi/cron/maintenance.php >> /var/log/flowfi-cron.log 2>&1
```

### Email

Receipts are queued in `email_queue` when an order is verified. Delivery uses SMTP when
`SMTP_HOST` is set (port, username, password, `tls` or `ssl`) and falls back to PHP
`mail()`. Set `MAIL_FROM_ADDRESS` to a sender your host allows. For staging, set
`MAIL_ALLOWED_RECIPIENTS` to a comma-separated allowlist so real guests never get test
mail.

### Schema upgrades

Fresh installs import the current `database/schema.sql`. Existing installs are upgraded
automatically on the first request after deploying new files: `flowfi_run_migrations()`
checks `app_settings.schema_version` and adds missing columns/tables (currently v3:
order expiry/refund columns, `payment_events`, `login_attempts`, `email_queue`,
`rate_limits`, `admin_audit`, plus plan speed caps, subscription quota counters,
the `throttle` router action and `voucher_batches`/`vouchers`). Take a database backup
before deploying code updates.

### Admin pages

| Path | Purpose |
|---|---|
| `/admin/` | Dashboard: revenue by gateway (30 days), open orders, devices, subscriptions, recent activity |
| `/admin/orders.php` | Order list, filters, **Verify now** (re-runs provider verification), **Mark refunded** |
| `/admin/plans.php` | Create/edit/hide WiFi plans (Naira price, duration, data limit, sort order) |
| `/admin/devices.php` | Devices reported by the router adapter, usage, subscription state, manual block/unblock |
| `/admin/settings.php` | Venue name (overrides `FLOWFI_HOTSPOT_NAME`), admin password change, `.env` status |
| `/admin/audit.php` | Admin action log and recent signed payment webhook events |
| `/admin/vouchers.php` | Create/print/revoke voucher batches for cash-at-reception sales |
| `/admin/network-guides.php` | Router/AP setup checklists |

### Guest-facing pages

- `/` — portal and checkout dialog
- `/payment.php?ref=FF-…` — order status page (auto-refreshes while pending; works after the dialog closes)
- `/redeem.php` — voucher redemption page (also linked from the plans section)
- `/about.php`, `/terms.php`, `/privacy.php`, `/contact.php` — public pages (contact details come from
  `FLOWFI_CONTACT_EMAIL`, `FLOWFI_CONTACT_PHONE`, `FLOWFI_CONTACT_ADDRESS`)
- `/sitemap.xml` (served by `sitemap.php`), `/robots.txt`

`terms.php` and `privacy.php` are sensible starting templates — have the venue owner
review them before launch.

### Vouchers (cash / reception)

Admins create batches in `/admin/vouchers.php` (plan, quantity, optional expiry),
print the codes and hand them out at reception. A guest redeems a code at
`/redeem.php` (or the "Redeem it here" link under the plans) with their email; the
plan starts immediately, the device MAC from `?mac=` is claimed and unblocked, and a
receipt is queued. Vouchers are a fourth order gateway (`voucher`, ₦0) so they show
up in `/admin/orders.php` and the dashboard. Codes are 12 characters from an
unambiguous alphabet (no 0/O/1/I), stored unformatted and displayed as `XXXX-XXXX-XXXX`.

### Plan limits and enforcement

Plans carry an optional data cap (MB) and optional speed caps (`speed_down_kbps`,
`speed_up_kbps`). On every router accounting event the usage delta is counted
against the active subscription; when the cap is reached the subscription expires
(`data_quota_exhausted`) and the device is blocked until a new plan is bought.
Plans with speed caps queue a `throttle` router action after `unblock`. The
vendor-neutral adapter contract (snapshot fields, action payloads, walled garden,
per-platform notes, test checklist) is in [docs/adapter-contract.md](docs/adapter-contract.md).

### Refunds

Neither provider exposes an automated refund API. Refund the buyer in the provider
dashboard, then use **Mark refunded** on `/admin/orders.php`; FlowFi records the reason,
cancels the subscription immediately and blocks the order from ever being re-credited.

### Tests

```sh
php tests/run.php
```

Runs dependency-free checks for amount parsing, HMAC verification, PayHub/BlockPayne
match rules and the SQL splitter. Exit code 0 means all passed.

## Payment safety

The browser only receives the Payhub NGN public key. Secret credentials remain on
the server. The server selects plan prices, creates pending orders, and independently
verifies provider status, reference, currency, and amount. Signed callbacks are
authenticated over their raw request bodies and reconciled with provider APIs.
Duplicate callbacks cannot transition an already-paid order again.

A paid order is not yet a live WiFi session. Connect a venue's router/captive-portal
adapter before granting access. Devices are identified by router-reported MAC (not
IP); a verified RADIUS identity is needed to associate a changing/private MAC with a
subscription. See [BLUEPRINT.md](BLUEPRINT.md) and
[docs/router-integration.md](docs/router-integration.md) for the policy, API contract,
provider contracts, and roadmap.

The installer verifies LM keys server-to-server with the License Manager API. Its
validity is rechecked every six hours and a previously valid result is tolerated for
up to 24 hours during a temporary license-service outage; a definitive invalid
response blocks the site immediately. If moving the installation to a new domain,
update `APP_BASE_URL` in the preserved `.env` after the license is assigned to that
domain. A domain change is re-verified immediately and does not receive the outage
grace period. Requests must use the configured canonical hostname; alternate host
aliases should redirect to it.
