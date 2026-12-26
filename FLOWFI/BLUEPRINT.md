# FlowFi project blueprint

**Product:** FlowFi  
**Tagline:** Smart captive portal and WiFi hotspot management  
**Version:** 1.2 — Payhub checkout and device-policy edition  
**Audience:** Hotels, hostels, cafes, coworking spaces, and other managed WiFi venues

## Product direction

FlowFi gives venue operators a central place to publish WiFi plans, collect payments,
manage guest access, and monitor their locations. Guests use a mobile-first captive
portal to choose a plan and pay. A payment return page, browser event, or redirect is
never treated as proof of payment.

The initial implementation is a lightweight PHP 8.2+ application using MySQL or
MariaDB, PDO, and server-rendered HTML with plain CSS and JavaScript. No frontend
framework or client-side secret keys are required. The application is designed for
shared hosting and VPS deployment. A four-stage first-run installer verifies the
server, license, database schema, and first administrator. A vendor-neutral router
accounting/action API and authenticated router/AP setup guide provide a foundation
for venue integrations; direct vendor adapters, package management, multi-venue
administration, and email delivery remain later phases.

## Initial vertical slice

1. A centered, responsive guest portal presents active NGN WiFi plans and uses the
   deployment's `FLOWFI_HOTSPOT_NAME` as its escaped, server-rendered brand label.
   An unset or blank value falls back to FlowFi.
2. A guest chooses a plan and supplies an email address.
3. The server creates a pending, uniquely referenced order using the price read from
   the database; the browser cannot set the amount.
4. The guest selects **Pay with NGN** or **Pay with crypto**. Both payment methods
   open the provider's inline checkout.
5. FlowFi verifies the payment server-to-server, stores the verified result
   idempotently, and reports the order state. Only a verified, exact-amount payment
   can progress to paid.

## Payhub NGN inline checkout

Provider: [Payhub Merchant API](https://merchant.payhub.com.ng/api-reference.php)

- Load `https://merchant.payhub.com.ng/inline.js` only when the guest starts NGN
  checkout.
- The server creates the pending FlowFi order and returns its random reference,
  database-derived amount in kobo, and the configured **public** key.
- Open `PayhubPop.setup({ key, email, amount, ref, callback, onClose })` and call
  `handler.openIframe()`. `amount` is in kobo (NGN major amount × 100).
- In the browser callback, send the reference to FlowFi; never mark an order paid
  from the callback response itself.
- FlowFi calls `GET /api/transaction/verify/{reference}` using the server-only
  `sk_live_...` key. Require the exact reference, NGN currency, `paid: true`,
  successful transaction status, and verified requested amount matching the order
  amount in kobo. The verification API's `data.amount` is kobo.
- Optionally accept `charge.success` webhooks at the configured public HTTPS URL.
  Verify `X-Payhub-Signature` as HMAC-SHA256 of the **raw** request body with the
  secret key, then perform the same authenticated verification before crediting.
- The API's top-level `status: true` only means the lookup succeeded. It does not
  mean the transaction was paid.

## Payhub cryptocurrency inline checkout

Provider: [BlockPayne API](https://blockpayne.payhub.com.ng/api-docs), operated by
Payhub.

- Load `https://blockpayne.payhub.com.ng/inline.js` only when the guest starts crypto
  checkout.
- The FlowFi server creates a pending order, then calls
  `POST https://blockpayne.payhub.com.ng/api/v1/invoices` with a Bearer API key,
  NGN `amount`, `fiat_currency: "NGN"`, `currency: "AUTO"`, the FlowFi order
  reference, buyer email, a title, and the public HTTPS webhook URL.
- Pass the returned `invoice_id` to `BlockPayne.setup({ invoice_id, onSuccess,
  onDetected, onClose, onError }).open()`. Never expose the API key or webhook
  secret in the browser.
- `onDetected` is informational, not paid. `onSuccess` asks FlowFi to check the
  invoice again using authenticated `GET /api/v1/invoices/{invoice_id}`.
  Fulfil only when status is `confirmed` and both invoice and order identifiers
  match the stored order. A redirect is navigation, not payment evidence.
- Verify `X-BlockPayne-Signature` as HMAC-SHA256 of the exact raw body. On a
  signed `invoice.confirmed` event, look up the stored order and re-read its
  invoice from BlockPayne before updating state.
- BlockPayne callback delivery is best-effort. The guest status endpoint and a
  scheduled reconciliation job should poll pending invoices. Never fulfil
  `pending`, `detected`, `partially_paid`, `expired`, or `failed` invoices.
- The gateway's account must have an active receiving wallet and required security
  enrollment. Some assets need manual review; the guest must be told this before
  choosing crypto. Do not promise immediate access for a manual-review payment.

## Connected devices, subscriptions, and usage enforcement

The venue router/AP or a RADIUS accounting service is the source of truth for
connected devices and traffic counters. A browser cannot inspect a client's MAC
address, enumerate nearby devices, or reliably measure network traffic.

- A signed router accounting adapter reports session start/interim/stop events,
  router ID, event ID and sequence, session ID, MAC address, current IP, cumulative
  receive/transmit byte counters, and the authenticated subscriber identity when
  available. Counters must be monotonic 64-bit values within a session.
- FlowFi keys a device by router ID and router-reported MAC, not IP. It keeps
  current IP as a changeable session attribute, so DHCP/IP changes do not create a
  new device. An authenticated RADIUS/account identity can associate an active
  subscription with a newly randomized MAC after successful network authentication.
  Do not use invasive browser fingerprinting.
- Admin inventory reports connected/disconnected/blocked devices, subscription
  state and expiry, total bytes, and bytes used in the rolling previous 60 minutes.
  Keep MAC addresses and subscriber identities access-controlled and define a
  retention policy appropriate to local privacy requirements.
- A device without an active subscription may use up to 1 GiB (1,073,741,824
  bytes) in any rolling 60-minute window. At or above the limit, FlowFi queues a
  router block/disconnect action and returns a subscribe-portal URL. A subscription
  starts only after payment verification; FlowFi then queues an unblock action.
- Signed router events are idempotent. A separate router action API lets the
  configured adapter poll and acknowledge block/unblock commands. If enforcement
  cannot be acknowledged, the action remains pending and is visible for retry.
- FlowFi's accounting API and policy are vendor-neutral; actual enforcement
  requires a venue adapter for its router/RADIUS controller. MAC identity survives
  IP changes, but is not unspoofable. MAC randomization can look like a new device;
  for stronger identity use authenticated per-user RADIUS/802.1X credentials and
  enforce policy at the network controller.

## Payment and order data

- `packages`: name, description, NGN price stored as integer kobo, duration,
  optional data quota, sort order, and active state.
- `payment_orders`: unique FlowFi reference, package, buyer email, immutable amount
  in kobo, gateway, provider invoice/reference, status, timestamps, and fulfillment
  state. Provider references and FlowFi references have unique constraints.
- `subscriptions`: one durable subscription per verified payment, with plan,
  subscriber identity, start/end timestamps, and optional byte quota.
- `devices`, `device_sessions`, and `device_usage`: router/MAC identity, current IP
  and connection state, deduplicated session counters, and timestamped usage deltas.
- `router_events` and `router_actions`: event idempotency receipts and an
  acknowledged block/unblock outbox for the network adapter.
- Store monetary values as integer kobo for NGN settlement. Do not trust amounts,
  package descriptions, order IDs, or payment status supplied by the browser.
- Initial state is `pending`; a confirmed provider check transitions it once to
  `paid`. Keep provider payloads minimal and redact secrets from logs.
- Only verified `paid` orders may be handed to the future router/access adapter.
  That adapter must be idempotent and record activation failures for retry.

## Security and operations

- Keep database credentials, the Payhub secret key, the BlockPayne API key, and
  webhook secrets in environment variables; use `.env.example` only as a template.
- Use PDO prepared statements, secure random references, validated email and
  package IDs, CSRF tokens on browser POSTs, HTTPS, and constant-time HMAC checks.
- Apply authentication and authorization to all future admin and user-management
  routes. Do not put credentials in frontend code, source control, or error output.
- Use provider API timeouts, validate HTTP and JSON responses, and surface
  verification errors without granting access. Reconcile missed webhooks against
  provider verification endpoints.
- Configure real HTTPS callback URLs in each Payhub merchant dashboard. Never test
  live-money flows with production keys or real guest accounts.

## Delivery roadmap

**Phase 1 — Foundation (current):** Public responsive portal, plan schema/seed data,
NGN and crypto inline checkout, signed webhooks, authoritative payment verification,
device/usage schema, signed router event intake, protected inventory API, and the
1 GiB/hour policy with a router-action queue, staged installer, License Manager
verification, persisted license key, and initial admin sign-in.

**Phase 2 — Operations (implemented):** Admin dashboard with revenue by gateway,
order list with server-side re-verification and manual refunds, plan CRUD, device
inventory with manual block/unblock, venue settings and password change, audit log,
login rate limiting, checkout/status rate limiting, queued email receipts (SMTP or
mail()), payment reconciliation cron (`cron/reconcile.php`), mail worker
(`cron/mail.php`), housekeeping (`cron/maintenance.php`), schema migrations, public
status page (`/payment.php?ref=`), legal pages, sitemap and robots.txt, voucher
batches with a redeem page, per-plan data-quota enforcement, per-plan speed caps
with guest-facing download/upload labels and a `throttle` router action, admin
database-backed SMTP and Payhub credential settings with copyable webhook URLs, and
the vendor-neutral adapter contract
(`docs/adapter-contract.md`). Still pending: a vendor-specific router/RADIUS adapter
(the FlowFi side of the contract is complete) and guest user accounts.

The first-run installer is served from `/install/` by the `public/` document root.
For hosts that require the project root as document root, a root `index.php` front
controller and `.htaccess` route requests into `public/` and disable directory
listings. The installer validates License Manager keys server-side, writes database
settings to the private project-root `.env`, imports `database/schema.sql`, creates
the initial administrator, and stores the license key in `app_settings`. Preserve
the database and `.env` during code updates. Administrator sessions require HTTPS
in production.

**Phase 3 — WiFi access:** Guest accounts and sessions, router/captive-portal
adapter, quota and expiry enforcement, and venue/device management.

**Phase 4 — Growth:** Multi-tenant locations, analytics, SEO content tools,
localization, and optional white-label branding.

## Local setup

1. Copy `.env.example` to `.env`, set MySQL and Payhub credentials, and create the
   database.
2. Import `database/schema.sql`.
3. Configure the web document root as `public/`.
4. Set each provider's public webhook URL to `/api/webhooks/payhub-ngn.php` or
   `/api/webhooks/blockpayne.php` on the HTTPS FlowFi host.
5. Use the provider's test environment/keys for integration testing, then verify a
   small controlled live payment and a duplicate webhook before launch.

The initial implementation does not provision router access until a venue-specific
access adapter is connected. The adapter must supply trustworthy accounting events
and apply acknowledged block/unblock actions.
