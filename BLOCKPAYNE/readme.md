# BLOCKPAYNE — Self-hosted non-custodial crypto gateway

PHP 8.2+ / MySQL 8.0+ (or compatible MariaDB) application. Production does not need Node or Composer; the Node/PHP-WASM tooling below is **development-only**. This checkout is not evidence of a live cPanel deployment, live blockchain-node responses, or real Payhub settlement.

## Payment and account safeguards

- Merchants connect public extended keys or receiving addresses; private wallet keys must never be uploaded. Unique BTC/LTC addresses can be checked against transaction outputs and confirmation heights. TRC20 checks the actual USDT contract, recipient, timestamp, and value. ETH/ERC20 and BCH require a transaction-specific candidate/receipt; aggregate address balances do not prove payment.
- A direct or previously used deposit address is **manual review**, not an automatic credit. An admin with a recent PIN + one-time code must inspect the chain, attest to the network/address/amount/confirmations, and submit the transaction hash. A unique per-chain transaction claim prevents reuse. The manual path records the reviewer but **does not independently validate the admin's attestation**.
- Payhub initializes an NGN minor-unit quote and stores it before the customer pays. Signed successful webhooks compare their signed amount and currency to that quote; dashboard/return-URL verification uses a fresh server-to-server Payhub result and is bound to the signed-in merchant. Missing quotes and mismatches fail closed; successful credits are idempotent. The signed webhook path does **not** independently reverify its event with Payhub.
- Administrators and merchants enroll a non-trivial 6–12 digit PIN plus either email OTP or an RFC 6238 authenticator. Password-only login does not grant a configured account access; sensitive dashboard mutations and credential reveals require a recent PIN + factor step-up. Existing accounts without enrollment cannot use their old API keys until security and any required KYC are complete.
- Optional merchant KYC/KYB stores validated documents and selfies encrypted at rest, restricts review/download to recently unlocked admins, and gates credentials and invoice creation until approval. An image upload and a user-bound camera nonce are **not** certified camera-origin proof, biometric identification, or liveness detection.
- Merchant REST API, hosted payment links, configurable fee/prefund credit, and downloadable integration packages are described at `/api-docs`.

## Merchant pricing & integration scope

- `/pricing` shows the current `gateway_fee_percent` (default **1%**) and `welcome_credit_usd` (default **$2** for a new registration). For example, a $100 USD customer invoice confirmed at 1% debits **$1 USD** from the merchant's fee-credit ledger; it does not subtract $1 from the buyer's on-chain transfer. The rate is read at confirmation, **not locked at invoice creation**. A merchant needs an active wallet and a balance above the configured minimum when the fee is enabled. The ledger can go negative if a confirmed fee exceeds remaining credit, so monitor it and top up before issuing further invoices.
- On-chain network costs and optional fiat/forwarding provider charges are **separate**, not included in the displayed gateway percentage; no third-party rate, payment-method availability, or provider reliability has been established by this repository. Payhub top-ups require configured credentials and the original NGN quote; direct/shared treasury deposits require manual review. Crypto quotes may use stale/offline fallback rates; NGN conversion is operator-set and EUR/GBP use built-in factors rather than live FX.
- `/api-docs` explains account-key derivation (`m/0/index`), chain-specific transaction evidence, manual attribution, wallet discovery gap limits, invoice states, HMAC callbacks and reconciliation. Existing hosted form HMAC covers only API key, amount, fiat currency, order ID and timestamp; for fixed callback/return URLs or other security-sensitive checkout fields, prefer the authenticated server-side REST API.
- This application is **watch-only receiving infrastructure**: public keys cannot sign outgoing transactions. It has **no Buy/Swap, withdrawal or automatic payout endpoints**, and DOGE is not in its six implemented payment symbols. Adding any new network or exchange/provider requires independently validating the official API contract, fees, funding/settlement flow, callback authentication, sanctions/KYC requirements, custody/signing design, and live sandbox/chain tests. Never attribute a shared address by a micro-amount or recycle expired invoice addresses to work around wallet discovery.

## cPanel deployment checklist (Apache/LiteSpeed)

1. Back up an existing installation **before** upgrading: the MySQL database, `.env`, `storage/license.php`, `storage/installed`, `storage/security-key.php`, and encrypted `storage/kyc/` documents. Keep backups off the web root. Losing `security-key.php` makes existing TOTP seeds and KYC files unreadable.
2. Configure HTTPS for the intended canonical domain (`www` if used). Upload the `BLOCKPAYNE/` contents to the intended document root. Check PHP 8.2+, BCMath, PDO/MySQL driver, OpenSSL, cURL/HTTPS, and image inspection (`getimagesizefromstring`). Configure a working cPanel mail sender for email codes. PHP needs write access to `storage/` and the root `.env` path.
3. **Verify private-path denial before entering credentials or uploading identity files.** Apache/LiteSpeed must honor the root and `storage/` `.htaccess` files; requests for `/.env`, `/storage/`, `/app/`, `/database/`, and `/tests/` must return 403/404. For Nginx, `.htaccess` has no effect: configure equivalent denies for private files/directories and only expose the front controllers (`index.php`, `api/index.php`, `install/index.php`) and public assets. Do not run Nginx with a generic PHP/static-file rule that exposes the application root.
4. Create an empty MySQL database/user with privileges to create and alter tables. Visit `https://yourdomain.example/` and complete the installer: verify the license for the deployment domain, enter database credentials, then choose the administrator's email, cPanel sender, password, PIN, and email OTP or authenticator. Keep the setup proof URL private; ensure the installer writes `storage/installed` and the canonical `APP_URL`. An old installation runs security/ledger schema upgrades on the next request or with `php artisan migrate`; failed upgrades block account actions rather than bypassing gates.
5. Set a one-minute cron in cPanel (replace the absolute path):
   ```cron
   * * * * * php /home/cpaneluser/public_html/artisan schedule:run >> /dev/null 2>&1
   ```
   Configure live Payhub credentials and the correct HTTPS base URL, optional forwarding provider, verified node endpoints, and treasury addresses under Admin → Gateway Setup after a fresh step-up. Merchant webhooks require public HTTPS callbacks: old HTTP/private targets will not be dispatched. Reconcile legacy Payhub payments without saved quotes and legacy/shared-address crypto invoices manually rather than treating a callback or address balance as proof of payment.
6. On the actual host, test mail delivery, PIN/OTP/TOTP login, KYC access control, a small authorized Payhub payment, real node receipts/confirmations, and private-path denial **before accepting customer funds**. Monitor cron and failed callbacks; pause quoting when live exchange rates are unavailable, since the offline fallback rates are not authoritative. The local test suite below cannot replace this host-specific validation.

## Development verification (not a production deployment)

```bash
cd BLOCKPAYNE
npm install --no-audit --no-fund --package-lock=false
npm test
npm run preview  # ephemeral PHP-WASM/PGlite HTTP preview on port 8080
```

The tests use PHP-WASM/PGlite, mocked node and Payhub responses, and a **test-only crypto shim** because PHP-WASM lacks production OpenSSL. They exercise installation, security/KYC gates, quoted prefund settlement, and on-chain callback fixtures; they do **not** test production AES-GCM, real MySQL migrations/concurrency, real Payhub or node API behavior, or biometric liveness. The preview uses disposable credentials/keys printed in its logs: never enter real credentials, identity documents, or send funds to its addresses.

## Merchant REST API v1 (`/api-docs`)

See `/pricing` for the instance's current gateway rate and fee-credit explanation. Authenticate with `Authorization: Bearer bp_live_...` (or `X-API-Key: bp_live_...`) after enrollment and any required KYC:

- `POST /api/v1/invoices` — Create a receiving invoice (`amount`, `fiat_currency`, `currency`, `order_id`, `title`, `buyer_email`, `metadata`, `callback_url`, `redirect_url`). `AUTO` selects the first active wallet; the response includes `manual_review`. Public HTTPS callbacks only; never treat the redirect as payment proof.
- `GET /api/v1/invoices/{invoice_id}` — Poll status, confirmations, `tx_hash`, and explorer URL.
- `GET /api/v1/invoices` — List/filter merchant invoices (`status`, `order_id`, `limit`).
- `GET /api/v1/rates` — Market rates (public endpoint; offline fallback rates are possible).
- `GET /api/v1/balance` — USD prefund balance and active wallets.
- Outgoing merchant webhooks include `X-BlockPayne-Event` (`invoice.detected` or `invoice.confirmed`) and `X-BlockPayne-Signature: HMAC-SHA256(raw_json_body, webhook_secret)`. Delivery is best-effort without durable retries: consumers should verify the signature, poll invoice status if a callback is missed, and treat `invoice.detected` as **not yet paid**.
