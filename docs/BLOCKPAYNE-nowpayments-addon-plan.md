# BLOCKPAYNE: live NOWPayments add-on and two-gateway delivery blueprint

**Status:** Local implementation and launch plan · **Not deployed or live.** This branch contains a default-off
NOWPayments pay-in rail, isolated provider schema, an encrypted account-credential store, verified IPN handling, a
merchant notification outbox, a cron reconciler and simulated fixtures. It has **not** passed real MySQL race tests,
authorized account API/settlement checks, hosting security verification or a real funded pilot. **Do not** enable the
host gates or put credentials on the unverified host.

This document lives in repository-level `docs/`, not the `BLOCKPAYNE/` cPanel upload tree. Outbound scope lives in
the companion [crypto payouts and CryptoHub/hosting plan](BLOCKPAYNE-crypto-payout-CryptoHub-plan.md).

## 1. Delivery decision and definition of "live"

Preserve BLOCKPAYNE's existing **direct-to-merchant-wallet, watch-only** checkout as a separate incoming rail. It is
**not** a provider-spendable wallet. Add a second, *opt-in* **NOWPayments processed** rail.

| Checkout rail | Buyer payment destination | Settlement / product promise | Delivery target |
| --- | --- | --- | --- |
| **Direct wallet** | Merchant-controlled address derived/selected by BLOCKPAYNE | BLOCKPAYNE holds no keys or merchant payment balance | Working, unchanged. |
| **NOWPayments processed** | Provider-generated address and any required memo/tag | Provider processes the payment; the merchant's approved account receives it under the provider's own terms | Working on-site provider checkout, default **off**, enabled per merchant only after the launch checks below. |

**"Live" is measurable:** on the secured production host, a real small authorized buyer payment creates exactly one
NOWPayments production payment, displays the correct address/network/memo and terms, reaches a verified terminal
status, is reconciled against actual merchant settlement, debits the documented BLOCKPAYNE fee once, and produces a
signed merchant webhook notification. A mock response, a stale sandbox, an API-status check or a successful redirect
alone is **not** live.

**Account model:** one account-isolated adapter supporting `merchant_owned` (implemented) and a *separately gated*
`operator_owned` configuration (schema + admin selector exist; enabling it requires a provider-approved multi-merchant
arrangement and legal review). NOWPayments' terms restrict sharing account/API-key access, and the public API's
per-payment `payout_address` option does not grant multi-merchant authorization. An existing BLOCKPAYNE account may be
used for an authorized operator-controlled production proof, **never** silently pooled across unrelated merchants.

Admin can enable/pause new provider invoices and select only approved account models. Changes affect **new invoices
only**; existing invoices keep their provider, account, destination, callbacks and reconciliation.

## 2. What exists today and what must change

- `GatewayController::createInvoice()` served **direct** invoices only; no provider connector was present. This branch
  adds `app/Services/Providers/*`, isolated provider DDL, provider routes and simulated fixtures. Existing direct
  invoice URLs, confirmations, and chain reconciliation remain under regression tests. The provider path has **not**
  been proved against production account responses.
- `AccountSecurity.php` issues merchant API credentials after security/KYC onboarding. REST v1 still checks
  `users.api_key`. The provider rail deliberately reuses that authenticated, security-gated merchant identity rather
  than inventing a parallel credential; **scoped per-domain API keys, domain proof, a weekly entitlement monitor and
  auto-hold are still missing** (see §6) and must be built before claiming the API-domain-entitlement milestone.
- `DashboardManager.php` uses a five-minute PIN + email-code/TOTP unlock for ordinary mutations. Provider connect,
  revoke and invoice creation all route through that same gate. A per-action, one-use review challenge for money
  actions is **not** implemented.
- `bin/cron.php` polls invoices and flushes mail on a one-minute cPanel schedule; it now also reconciles bounded
  provider work and flushes the merchant outbox. **Live scheduler/egress behaviour is unverified.**
- Buyer-facing copy distinguishes the rails: `/pay/{invoice_id}` shows a **Processed by NOWPayments** badge, a
  third-party processing disclosure, the memo field and a status refresh instead of chain buttons, while direct
  invoices keep the QR/address/explorer experience. "100% non-custodial" is never applied to the provider rail.
- The public integration catalog and API docs predate this rail and still need a provider section plus a truthful
  "default off / pilot only" notice.

**Provider-API corrections applied before pilot:** `POST /v1/payment` is called with `price_currency=usd` only — the
public estimate list includes NGN, but that does **not** establish create support for NGN, and the adapter refuses to
improvise a conversion from BLOCKPAYNE's static rate. Initial networks are **BTC and USDT-TRC20 only**. An ambiguous
create is frozen as `creation_unknown` and never re-POSTed.

**Launch blocker on the current host:** an earlier harmless check found the checked-in `version.json` publicly served
while clean routes failed. Keep the live service restricted until the actual document root, clean routes and
private-file denials are verified by the host. **Do not** fetch private files as a test. Before storing NOWPayments
credentials, also prove HTTPS, scheduler, outbound cURL/mail and real MySQL behaviour.

## 3. Experience and information architecture

1. **Landing:** "Crypto checkout, your way". The direct rail is described as non-custodial and key-holding-free; the
   provider rail is labelled "processed by NOWPayments, opt-in" and never inherits that label.
2. **How it works:** (a) register and secure the account; (b) add an xpub/receiving address *or* connect an approved
   provider account; (c) choose a rail; (d) buyer pays; (e) the merchant reconciles before fulfilment.
3. **Security:** the direct rail keeps keys with the merchant; PIN + TOTP/email OTP, HTTPS, signed callbacks, address
   verification and manual review where automatic evidence is insufficient. A connected provider may process or hold
   funds under its **own** terms — stated plainly.
4. **Pricing:** BLOCKPAYNE's 1% fee credit stays separate from provider, network, conversion and settlement fees.
5. **Docs/FAQ:** rail selection, webhook verification, reconciliation, status semantics, and an explicit warning that
   sandbox behaviour is not proof of current production behaviour.

**Visual system:** the existing light/glass dashboard is used for the new panel; provider status is never conveyed by
colour alone, the disclosure uses plain language, and payment addresses/memos stay in monospace copy fields.

**Buyer checkout:** amount, asset **and** network, provider label, required memo, countdown, address/QR only from the
chosen rail, and an awaiting → confirming → paid → manual-review progression. A return URL is never payment proof. No
PIN/OTP is required for a buyer completing a payment link.

## 4. Admin controls, account ownership and real activation

| Control | Owner | Runtime effect |
| --- | --- | --- |
| `direct_new_invoices` | admin | Permit *new* direct invoices. Existing direct invoices keep their address and reconciliation. |
| `nowpayments_new_invoices` | admin | Permit *new* provider invoices **only** when the merchant is also on `provider_pilot_allowlist` and its account is active and healthy. |
| `provider_account_model` | admin | `merchant_owned` today; `operator_owned` only after an approved arrangement. New invoices snapshot the selection. |
| `provider_pilot_allowlist` | admin | Numeric merchant IDs; validated and de-duplicated on save. |
| account `status` / `health` | connection lifecycle | A paused/held/revoked account stops that merchant's new provider invoices; direct stays available if enabled. |

**Connection lifecycle:** `unconfigured → testable → verified_for_pilot → active → paused/revoked`. A connection is
created as `testable`; only an administrator or a successful production proof promotes it to `active`. Credentials are
sealed with AES-256-GCM under the server's private key file, bound to `provider:<account id>:api|ipn`, and are never
returned in `Settings::all()`, SPA state, ZIPs or browser HTML.

## 5. Implemented NOWPayments checkout contract

1. **Rail selection:** `POST /api/v1/invoices` accepts `checkout_mode=direct|nowpayments` (omitted = `direct`, keeping
   v1 compatibility). Dashboard actions are `invoice.create` and `invoice.create_provider`. A provider invoice that is
   paused shows "temporarily unavailable" rather than silently creating a second invoice on the other rail.
2. **Quoting:** USD only. `GET /v1/status` and `GET /v1/min-amount` are checked before creation; refusal produces no
   invoice. Amounts are stored as DECIMAL, never PHP float.
3. **Create once:** the invoice and a `pending` attempt are persisted **before** the outbound call. Uniqueness:
   `(user_id, idempotency_key)` on invoices and `(provider, account_id, provider_payment_id)` on attempts. A caller's
   `order_id` is never the sole key.
4. **Unknown outcome:** a timeout or ambiguous response marks the attempt `creation_unknown`, stores no payable
   address and refuses a retry with `reconciliation_required`. No automatic direct fallback.
5. **Authentic callbacks:** `POST /api/webhooks/nowpayments` reads a bounded body, resolves the **bound** account from
   the stored payment id, verifies `x-nowpayments-sig` as HMAC-SHA512 over sorted-key canonical JSON with constant-time
   comparison, persists a deduplicated verified event, then reconciles. It never fulfils synchronously and never trusts
   an unsigned redirect or a claimed source IP.
6. **Settlement:** only a server-to-server `GET /v1/payment/{id}` returning `finished` may settle, and the idempotency
   barrier is the existing unique `chain_tx_claims` key reused as `provider:<payment id>` — so duplicate IPNs, racing
   cron workers and out-of-order callbacks cannot book twice. Fees and the signed merchant outbox event are written in
   the same transaction.
7. **Status mapping:**

| Provider status | BLOCKPAYNE behaviour |
| --- | --- |
| `waiting` | Buyer invoice pending; do not fulfil. |
| `confirming`, `confirmed`, `sending` | Show detection/processing; do not mark paid, do not debit a fee. |
| `finished` | After an authenticated status re-read, mark paid exactly once and debit the fee once. |
| `partially_paid` / mismatched amount | Manual review; never silently "paid". |
| `expired`, `failed`, `refunded` | Exception state, continued monitoring, no automatic new invoice and no fee debit. |

8. **Disclosures:** the 1% fee credit, the provider's published fee, network costs and actual net settlement are
   separate and shown separately. No "0% total cost" claim.

## 6. Domain submission, administrator approval and continuous API access — **NOT IMPLEMENTED**

REST v1 still authenticates with `users.api_key`; there is no per-domain credential, no `.well-known` proof checker, no
weekly monitor and no `domain_hold`. The provider rail does **not** widen that: it reuses the same authenticated,
security-gated merchant identity, so this gap is unchanged rather than newly exposed. Building it requires
`merchant_domains`, `domain_check_events`, `merchant_api_credentials`, an SSRF-hardened verifier (fixed path, HTTPS
443, pinned public IP, no redirects), a hold/restore state machine with deduplicated notifications, and enforcement at
the shared invoice-create service. Until then, do not claim API-domain entitlement is complete.

## 7. PIN, authenticator/email OTP and sensitive-action protection

Every interactive provider mutation (`provider.connect`, `provider.disconnect`, `invoice.create_provider`) requires the
existing PIN + TOTP/email-OTP unlock, server-side. Machine traffic (buyer payment, IPN, cron) carries **no** human
factor: it is protected by the bound account credential, provider signature verification, idempotency and
reconciliation. A per-action one-use challenge bound to a canonical payload hash is the next hardening step; the
current five-minute unlock window is broader than the blueprint's target policy.

## 8. Data, code and migration

| Component | Status |
| --- | --- |
| `provider_accounts` | Implemented: ownership, lifecycle status, sealed credential + IPN secret, approved assets, health, last error. |
| `provider_payment_attempts` | Implemented: state (`pending`/`created`/`creation_unknown`/`denied`/`reconciled`), address, memo, amount, network, provider status, response digest. |
| `provider_payment_events` | Implemented: deduplicated verified IPNs with payload digest. |
| `merchant_outbox` | Implemented: signed payload, retry/backoff, visible status. |
| `invoices.rail/provider/provider_account_id/idempotency_key` | Implemented, additive; existing rows backfill as `direct`. |
| `merchant_domains`, `merchant_api_credentials`, per-domain scoped keys | **Not implemented** (§6). |
| Generic `PaymentProvider` abstraction | Implemented (`create`, `getStatus`, `normalizeEvent`, `supportedPairs`). |

**Migration and rollback:** `Database::ensureSecuritySchema()` / `Database::migrate()` add the provider tables and
columns idempotently on both MySQL and the PostgreSQL/PGlite harness; nothing is dropped and no existing direct invoice,
address or fee history is rewritten. Provider code ships with invoice creation **off**. If the provider must be
replaced, implement a new adapter for *new* invoices only and keep the old credentials/IPN verification until every
old invoice, repeat deposit and refund is closed.

## 9. Delivery milestones and launch runbook

| Milestone | Exit evidence |
| --- | --- |
| **0 · Host and credentials safe** | Document root/routing/private-file denies verified; TLS, backups, MySQL, cron and mail proven. **No production provider secret before this gate.** |
| **1 · Authorization and persistence** | Done locally: additive schema, sealed credentials, rail columns, outbox. Still missing: domain proof and scoped keys (§6). |
| **2 · Provider connector** | Done locally: adapter, quote/minimum checks, create-once, unknown-create freeze, signed IPN, status polling, settlement separation. Fixtures cover forged/tampered/duplicate IPNs, idempotency conflicts, underpayment, unknown create and fee-once. Real MySQL contention is **untested**. |
| **3 · User-facing add-on** | Done locally: merchant panel, rail-aware checkout, admin switches/allowlist/account list. Still needed: docs/plugin copy for the new rail, full accessibility pass. |
| **4 · Authorized production proof** | **Not performed.** Requires the secured host, a permitted production key/IPN secret and a small authorized real payment. |
| **5 · Live pilot → expansion** | **Not performed.** Enable one approved merchant, watch the first payments, then expand. |

**Operator go-live checklist**

1. Back up DB and encryption materials; confirm docroot denies and clean routes. Provision approved credentials
   privately (never in chat or Git) and verify the callback URL `https://<site>/api/webhooks/nowpayments`.
2. Run connectivity/currency/minimum probes (`/v1/status`, `/v1/min-amount`) against the real account.
3. Promote the connection to `active`, set `provider_account_model`, enable `nowpayments_new_invoices`, and add **one**
   merchant ID to `provider_pilot_allowlist`. Every one of those steps needs admin PIN + factor.
4. Execute one small **authorized** real payment; confirm the provider record, the IPN signature, the `finished`
   status, the single fee debit and the signed merchant outbox delivery.
5. On any provider outage, signature failure, wrong destination, duplicate charge or unexplained ledger discrepancy:
   uncheck `nowpayments_new_invoices`, alert the merchant, keep polling existing payments, and never re-route an unpaid
   provider invoice to the direct rail or reissue a timed-out create.

**Known residual risks**

- Real-MySQL contention for `uniq_invoice_idem` / `chain_tx_claims` has not been raced; the harness is PostgreSQL.
- NOWPayments' sandbox has not tracked production since 2025, so fixtures simulate only.
- No per-domain API entitlement, no action-bound one-use money challenge, no admin reconciliation UI beyond health.
- `operator_owned` is selectable but must stay unused until a provider-approved arrangement and legal review exist.
