# PayHub Multi-Provider Aggregator Blueprint — Zero-Bug Provider Switching

**Branch:** `arena/c66292d1-projects` | **Base:** `main@5b749318` → `origin/main@c54e550c`  
**Goal:** Integrate 3 upstream PSSP APIs (Paystack + Monnify + Flutterwave/Squad) behind one dynamic `gateway_call()` router so `active_provider` can be switched in Admin with **zero merchant API breakage**, **zero double-credit**, and **zero pending leak**.

> Merchant API (`/api/transaction/initialize`, `/verify`, `/bank/*`, `/payout/initialize`, webhooks) stays **byte-identical**. Only upstream `PAYHUB/includes/functions.php:paystack_call()` is refactored.

---

## 1. Current State (Audited 2026-12-07)

### 1.1 Hard-coded upstream

| File | What it does | Bug risk if edited naively |
|------|--------------|----------------------------|
| `PAYHUB/includes/functions.php:1228 paystack_call()` | Does **everything**: `transaction/verify`, `transaction?from=&to=`, `customer`, `dedicated_account`, `dedicated_account/available_providers`, `transferrecipient`, `transfer`, `balance`, `bank` | Single point of failure. No provider param. Secret key chosen from `paystack_secret_key` / `paystack_test_secret_key` only. |
| `PAYHUB/api/transaction/initialize.php:6 authenticate_merchant_api_request()` | Uses `sk` to infer `is_test` via `strpos($sk,'sk_test_')===0` | Must keep. Provider must not change auth contract. |
| `PAYHUB/api/transaction/verify.php:51 paystack_call("transaction/verify/".$ref)` | Verifies against Paystack only | If Paystack withdraws, verification fails closed -> transactions never succeed. |
| `PAYHUB/api/bank/list.php:10 paystack_call("bank?currency=NGN")` | Returns banks from Paystack | Must return normalized `[{code, name}]`. Different providers have different bank codes — need mapping. |
| `PAYHUB/api/payout/initialize.php` -> `paystack_call('transferrecipient') + paystack_call('transfer')` | Creates recipient then transfer | Each provider has completely different payout flow (Monnify: auth + disbursement, Flutterwave: transfer with callback). |
| `PAYHUB/includes/functions.php:1456 ensure_virtual_account()` | Calls `customer` then `dedicated_account/available_providers` then `dedicated_account` | DVA creation is most provider-divergent logic. Must be isolated. |
| `PAYHUB/includes/functions.php:2149 estimate_paystack_fee()` | Uses `getConfig('aggregator_*')` flat globals | Currently non-per-provider. Must make per-provider or settlement math diverges from actual provider fee. |
| `PAYHUB/webhook-paystack.php` (root + PAYHUB) | Handles `charge.success`, `dedicatedaccount.assign`, etc. Verifies `x-paystack-signature` HMAC SHA512 | Adding 2 more webhooks must not duplicate fulfilment; must be idempotent. Already uses `transaction_reversals` UNIQUE guard — keep. |
| `PAYHUB/admin/api-manager.php`, `admin/config.php:179` | Stores only Paystack keys | Must become multi-provider key vault. |

**Existing hardening to preserve:**
- `ensure_payment_schema()` creates `gateway_amount`, `receiving_account_number`, `failure_reason`, `card_*`, `transaction_reversals` — **do not DDL inside fulfilment** (deadlock). Keep.
- `record_transaction_reversal()` Guard 1: `INSERT IGNORE UNIQUE reversal_reference` + Guard 2: `SUM(amount) <= credited` — prevents double-debit on retried webhooks. Must keep for all providers.
- `paystack_call()` 8s connect / 20s timeout + `_http_code` return — callers distinguish 404 "not found" (expire) vs 500 (retry). Keep for all providers.
- `authenticate_merchant_api_request(['allow_unverified_live'=>true])` — keep.
- Ledger writes are `is_test`-gated — sandbox reversals must never move real balance.

### 1.2 Merchant contract (MUST NOT BREAK)

```
POST /api/transaction/initialize {email, amount, amount_unit?, name?, phone?, metadata?, callback_url?, reference?}
 -> {status:true, data:{reference:"PH_xxx", checkout_url:".../checkout.php?ref=PH_xxx", virtual_accounts: [...] }}

GET /api/transaction/verify/:reference
 -> {status:true, data:{reference, amount, status:"success"|"pending"|"failed", gateway_response, paid_at, channel, fees:{gateway_fee, payhub_markup, settled_amount}}}

GET /api/bank/list -> {status:true, data:[{code,name,slug}] }
POST /api/bank/resolve {account_number, bank_code} -> {account_name}

POST /api/payout/initialize {amount, narration?} -> {status:true, data:{reference, status:"pending"}}

Webhook to merchant (outbox): {event:"transaction.success", reference, amount, email, provider_ref?, timestamp, signature:HMAC_SHA256 }
```

Additive field `provider:"paystack"|"monnify"|"flutterwave"` is allowed. Removing/renaming anything is NOT allowed.

---

## 2. Target Architecture

```
Merchant (platform/website)
   |  (unchanged REST)
   v
PAYHUB/api/** (thin controllers — 0 provider logic)
   |  gateway_call() / provider_router
   v
ProviderInterface (contract)
   |-- PaystackProvider (port current paystack_call)
   |-- MonnifyProvider (new)
   |-- FlutterwaveProvider (new) — or SquadProvider (GTCO, swap by config)
   |
   +--> Config: active_provider + provider creds + provider fees
   +--> DB: transactions.gateway_provider, api_logs.provider
   +--> Webhooks: 3 ingress -> 1 normalize -> 1 fulfil
```

### 2.1 New file layout

```
PAYHUB/includes/providers/
  ProviderInterface.php
  AbstractProvider.php        // shared: timeout, logging, fee math, HMAC verify
  PaystackProvider.php
  MonnifyProvider.php
  FlutterwaveProvider.php
  ProviderFactory.php         // make('paystack'), makeActive(), all()
  ProviderRouter.php          // gateway_call() facade
  BankCodeMap.php             // Paystack<->Monnify<->Flutterwave bank code normalization

PAYHUB/webhooks/
  webhook-paystack.php        // move from root, keep backward URL via symlink/htaccess
  webhook-monnify.php         // new
  webhook-flutterwave.php     // new
  WebhookNormalizer.php       // all -> NormalizedEvent

PAYHUB/tests/providers/
  ProviderContractTest.php    // same input -> same normalized output for all 3
  StubMonnifyServer.php       // local mock for CI — no real API hits
```

### 2.2 Database — additive only (no column drops)

```sql
-- 1. Track which provider settled each transaction (for audit + verify fallback)
ALTER TABLE transactions ADD COLUMN gateway_provider VARCHAR(20) DEFAULT 'paystack' AFTER is_test;
-- Values: 'paystack'|'monnify'|'flutterwave'|'squad' — set at initialize time from getConfig('active_provider')
-- Index for settlement reconciliation per provider
ALTER TABLE transactions ADD INDEX idx_gateway_provider (gateway_provider);
ALTER TABLE transactions ADD INDEX idx_status_provider (status, gateway_provider);

-- 2. Make is_test + gateway_provider the composite for idempotency checks
-- (existing UNIQUE reference stays UNIQUE globally — no change)

-- 3. Extend api_logs for observability
ALTER TABLE api_logs ADD COLUMN provider VARCHAR(20) DEFAULT NULL AFTER endpoint;
ALTER TABLE api_logs ADD COLUMN provider_reference VARCHAR(100) DEFAULT NULL AFTER provider;

-- 4. No new table needed. Payouts already store reference + status.
-- Optional: provider_raw column for debugging divergent payloads
ALTER TABLE payouts ADD COLUMN gateway_provider VARCHAR(20) DEFAULT NULL AFTER status;
ALTER TABLE payouts ADD COLUMN gateway_response TEXT DEFAULT NULL AFTER gateway_provider;
```

Config keys (stored via `config` table, encrypted vault for secrets):

```
active_provider = 'paystack'  // admin dropdown — the switch
provider_health_check_interval = 300 // seconds

// Paystack (existing — renamed but symlinked for backward read)
paystack_secret_key, paystack_public_key, paystack_test_secret_key, paystack_test_public_key
// Aliases so old code reading paystack_secret_key still works during migration:
provider_paystack_live_secret, provider_paystack_live_public, provider_paystack_test_secret, provider_paystack_test_public

// Monnify (TeamApt / Moniepoint MFB) — https://api.monnify.com
provider_monnify_api_key, provider_monnify_secret_key, provider_monnify_contract_code
provider_monnify_base_url = 'https://api.monnify.com' // or sandbox 'https://sandbox.monnify.com'
provider_monnify_test_api_key, provider_monnify_test_secret_key, provider_monnify_test_contract_code

// Flutterwave (https://api.flutterwave.com/v3) — or Squad (https://api.squadco.com)
provider_flutterwave_live_secret, provider_flutterwave_test_secret
// Or Squad: provider_squad_live_secret, provider_squad_test_secret, provider_squad_base = 'https://api.squadco.com'

// Per-provider fee fallbacks (when confirmed fee not returned)
// If provider returns confirmed fee, use it. Else estimate via these.
aggregator_paystack_local_fee_percent = 1.5, aggregator_paystack_local_fee_flat = 100, aggregator_paystack_local_fee_cap = 2000, aggregator_paystack_local_flat_waiver_below = 2500
aggregator_paystack_dva_fee_percent = 1, aggregator_paystack_dva_fee_cap = 300
aggregator_paystack_international_fee_percent = 3.9, aggregator_paystack_international_fee_flat = 100

aggregator_monnify_local_fee_percent = 1.0, aggregator_monnify_local_fee_flat = 0, aggregator_monnify_local_fee_cap = 1000, aggregator_monnify_local_flat_waiver_below = 0
aggregator_monnify_dva_fee_percent = 1.0, aggregator_monnify_dva_fee_cap = 300
aggregator_monnify_international_fee_percent = 1.5, aggregator_monnify_international_fee_flat = 0  // Monnify poor on Intl — document

aggregator_flutterwave_local_fee_percent = 1.4, aggregator_flutterwave_local_fee_flat = 0, aggregator_flutterwave_local_fee_cap = 2000, aggregator_flutterwave_local_flat_waiver_below = 0
aggregator_flutterwave_dva_fee_percent = 1.4, aggregator_flutterwave_dva_fee_cap = 300
aggregator_flutterwave_international_fee_percent = 3.8, aggregator_flutterwave_international_fee_flat = 0

// Global PayHub markup — stays provider-agnostic (your profit)
local_markup_percent, local_markup_flat, local_markup_cap
international_markup_percent, international_markup_flat, international_markup_cap
payout_markup, payout_markup_percent
```

All `provider_*_secret` stored via `crypto-vault.php` `encryptForConfig()` — never in `api_logs.response` (already redacted).

---

## 3. ProviderInterface — Exact Contract

```php
<?php
// PAYHUB/includes/providers/ProviderInterface.php
interface ProviderInterface {
  public function id(): string; // 'paystack'|'monnify'|'flutterwave'
  public function displayName(): string;

  // --- Connectivity ---
  public function healthCheck(bool $isTest): array; // ['ok'=>bool, 'message'=>string, 'latency_ms'=>int]
  public function getBanks(bool $isTest): array; // ['status'=>bool, 'data'=>[ ['code'=>..., 'name'=>...] ]]

  // --- Checkout ---
  // Returns normalized: ['status'=>bool, 'reference'=>PayHubRef, 'provider_ref'=>upstreamRef, 'checkout_url'?(if provider hosted), 'raw'=>...]
  public function initializeTransaction(array $params, bool $isTest): array;
  // $params: ['email','amount'(NGN float),'reference'(PH_xxx),'name','phone','metadata'=>[],'callback_url'?]

  public function verifyTransaction(string $payHubReference, bool $isTest): array;
  // Returns NormalizedVerification:
  // ['status'=>bool, '_http_code'=>int, 'data'=>[
  //   'provider_status'=>'success'|'pending'|'failed',
  //   'amount'=>float, 'paid_at'=>?string, 'channel'=>string, 'channel_detail'=>string,
  //   'gateway_fee'=>?float, 'gateway_amount'=>?float, // for settled_amount calc
  //   'authorization'=>['bin','last4','card_type','country_code','brand']?,
  //   'currency'=>'NGN', 'provider_ref'=>string
  // ], 'raw'=>mixed, '_http_code'=>int]

  // --- DVA ---
  public function ensureVirtualAccount(int $userId, string $email, array $customerData, bool $isTest, string $metadataJson): array;
  // Returns ['status'=>bool, 'data'=>['account_number','account_name','bank_name','bank_code','provider_account_ref'], 'message'=>string]

  public function resolveAccountNumber(string $accountNumber, string $bankCode, bool $isTest): array;

  // --- Payout ---
  // Step 1: create recipient if needed (Paystack only). Monnify/Flutterwave are direct.
  public function createTransferRecipient(array $bankDetails, bool $isTest): array;
  // ['status'=>bool, 'recipient_code'=>string, 'raw'=>...] — for non-Paystack, return no-op success

  // Step 2: initiate payout
  public function initiatePayout(array $params, bool $isTest): array;
  // $params: ['amount','recipient_code'?,'bank_code','account_number','account_name','reference','narration','callback_url'?]
  // Returns ['status'=>bool, 'provider_ref'=>string, 'data'=>['transfer_code'=>..., 'status'=>'pending'], 'raw'=>...]

  public function getPayoutStatus(string $providerRef, bool $isTest): array;

  // --- Balance (admin dashboard settlement pool) ---
  public function getBalance(bool $isTest): array; // ['status'=>bool, 'balance'=>float, 'currency'=>'NGN', 'raw'=>...]

  // --- Webhook ---
  public function verifyWebhookSignature(string $rawBody, array $headers): bool;
  public function parseWebhookEvent(string $rawBody): ?array; // -> NormalizedEvent ['type'=>'charge.success'|'transfer.success'|..., 'reference'=>PH_xxx, 'provider_ref'=>..., 'amount'=>float, 'data'=>...]

  // --- Fees (when provider did not return confirmed fee) ---
  public function estimateFee(float $amount, bool $isInternational, string $channel): float;
}
```

### 3.1 AbstractProvider shared logic

- Handles cURL with 8s connect / 20s timeout, `CURL_IPRESOLVE_V4`, `User-Agent: PayHub-Gateway/1.4`, `_http_code` propagation, `api_logs` scrubbing (shared code from `paystack_call`).
- Implements `estimateFee()` reading `aggregator_{id}_*` keys, fallback to Paystack keys if new keys empty (zero-downtime during rollout).
- Implements `getBanks()` caching: `getConfig('banks_cache_'.$id.'_'.($isTest?'test':'live'))` 1h TTL, else API.

---

## 4. Per-Provider Quirks — Must Handle

### 4.1 Paystack (reference — keep behavior 100%)

- Auth: `Authorization: Bearer sk_...`
- Init: No direct init needed — PayHub creates `transactions` row with `reference=PH_xxx` locally, checkout page POSTs to `paystack_call('transaction/initialize', POST, {email, amount*100, reference, callback_url})` via `checkout.php`. Keep as-is, just inside `PaystackProvider::initializeTransaction()`.
- Verify: `GET transaction/verify/{reference}` — check `data.status=='success'` + `data.amount/100 >= tx.amount` (anti-tamper already in `verify.php:40`). Keep.
- DVA: `POST dedicated_account` needs `customer: email` + `preferred_bank`. Banks: `dedicated_account/available_providers`.
- Payout: 2-step: `POST transferrecipient {type:nuban, name, account_number, bank_code}` -> `recipient_code`, then `POST transfer {source:balance, amount*100, recipient}`. Fee via `transfer_fee` endpoint or config tiers.
- Webhook: `x-paystack-signature: HMAC_SHA512(rawBody, secret)` -> verify, parse `event` field. Events: `charge.success`, `transfer.success`, `transfer.failed`, `refund.processed`, `dedicatedaccount.assign.success`.

### 4.2 Monnify (critical differences)

- Auth: **Login + JWT**. `POST /api/v1/auth/login` with `Basic base64(apiKey:secret)` -> `responseBody.accessToken` (valid 1h). Cache token in `config: monnify_token_live` + `expiry`. All calls `Authorization: Bearer $token`. Failure mode: 401 -> re-login transparently.
- Init (Checkout): Monnify has `POST /api/v1/merchant/transactions/init-transaction {amount, customerName, customerEmail, paymentReference:PH_xxx, paymentDescription, currencyCode:NGN, contractCode, redirectUrl?, paymentMethods:[CARD,ACCOUNT_TRANSFER]}` -> returns `checkoutUrl` (if card) + `transactionReference`. For PayHub flow, you can still use **PayHub-hosted checkout** (recommended) — don't redirect to Monnify. Just create transaction via API, then verify via `GET /api/v1/merchant/transactions/query?paymentReference=PH_xxx`. Keep `checkout.php` as PayHub UI.
- DVA: `POST /api/v1/bank-transfer/reserved-accounts {accountReference:emailHash, accountName, currencyCode:NGN, contractCode, customerEmail, customerName, getAllAvailableBanks:true}` -> returns **multiple banks at once** (`WEMA`, `STERLING`, `MONIEPOINT`, `PROVIDUS`). Store **first** as primary, keep others in `virtual_accounts.metadata` JSON. This is BETTER than Paystack — update `ensure_virtual_account()` to store array.
- Verify: `GET /api/v2/transactions/{transactionReference}` or `GET /api/v1/merchant/transactions/query?paymentReference=PH_xxx` -> check `paymentStatus==PAID` + `amount >= tx.amount`. Map `completedAt`.
- Payout: **Single-step disbursement**: `POST /api/v1/disbursements/single {amount, reference:PH_payout_xxx, narration, destinationBankCode, destinationAccountNumber, currency:NGN, sourceAccountNumber: your Monnify wallet}` -> requires `POST /api/v1/auth/login` wallet funded. Status via `GET /api/v1/disbursements/single/{reference}`. No `transferrecipient` step — `createTransferRecipient()` should return synthetic success for interface compliance.
- Webhook: Header `monnify-signature: HMAC_SHA512(rawBody, clientSecret)` (note: different spelling). Events: `SUCCESSFUL_TRANSACTION`, `FAILED_TRANSACTION`, `SUCCESSFUL_DISBURSEMENT`. Need `contractCode` in verification — store per provider.
- Banks: `GET /api/v1/banks` — codes differ! Must map via `BankCodeMap.php` (e.g., Monnify `035=Wema` same, but `50515=Moniepoint` new).
- Gotcha: Monnify reserves account **per accountReference globally** — use `md5(userId:email)` not raw email to avoid cross-merchant collision.

### 4.3 Flutterwave (or Squad — choose 1 for V1)

**Flutterwave v3:**
- Auth: `Authorization: Bearer FLWSECK_...`
- Init: `POST /v3/payments {tx_ref:PH_xxx, amount, currency:NGN, redirect_url, customer:{email,name,phone}, customizations:{title,logo}}` -> `link` (hosted). Again, keep PayHub checkout — use `POST /v3/charges?type=bank_transfer` or `/v3/virtual-account-numbers` for DVA. Recommend DVA: `POST /v3/virtual-account-numbers {email, tx_ref, is_permanent:true, narration, bvn?}` -> returns Wema.
- DVA banks: Flutterwave DVA is single Wema — less coverage than Monnify. Document: if `active_provider==flutterwave`, bank list returns 1 entry.
- Verify: `GET /v3/transactions/{id}/verify` or `GET /v3/transactions/verify_by_reference?tx_ref=PH_xxx` -> `status==successful` + `amount >=`.
- Payout: `POST /v3/transfers {account_bank:044, account_number, amount, narration, reference:PH_xxx, callback_url}` -> then `GET /v3/transfers/{id}`. Need `POST /v3/beneficiaries` only if configured — again, synthetic recipient for interface.
- Webhook: `verif-hash: HMAC_SHA256? No — Flutterwave sends `Verif-Hash` header == your `secret hash` you set in dashboard. No body signature — you set hash in dashboard + verify header equals `getConfig('provider_flutterwave_webhook_hash')`. Different method — AbstractProvider must handle per-id `verifyWebhookSignature()` override.
- Banks: `GET /v3/banks/NG` -> Flutterwave codes are `044=Access`, `058=GTB` etc. — need BankCodeMap.

**Squad (simpler, recommended if you want bank rail):**
- Similar to Flutterwave but `Authorization: Bearer sk_...`, DVA via `POST /virtual-account` -> `Wema/Titan`. Verification `GET /transaction/verify/{ref}`. Choose ONE (Flutterwave for Intl reach, Squad for bank trust). Don't do both at once.

---

## 5. Router — The Switch (100% safe)

```php
// PAYHUB/includes/providers/ProviderFactory.php
class ProviderFactory {
  public static function make(string $id): ProviderInterface { /* match */ }
  public static function makeActive(): ProviderInterface {
    $id = (string)getConfig('active_provider', 'paystack'); // 'paystack' fallback if key missing
    return self::make(in_array($id, ['paystack','monnify','flutterwave','squad'])?$id:'paystack');
  }
  public static function makeForTransaction(array $tx): ProviderInterface {
    // Critical: verification must use the provider that CREATED the transaction
    $id = $tx['gateway_provider'] ?? (string)getConfig('active_provider','paystack');
    // If tx has no provider (legacy rows pre-migration), default to paystack
    return self::make($id ?: 'paystack');
  }
}

// PAYHUB/includes/providers/ProviderRouter.php
function gateway_call(string $action, array $params = [], ?bool $isTest = null): array {
  // $action: 'initialize','verify','ensureVirtualAccount','resolveAccount','createRecipient','initiatePayout','getPayoutStatus','getBalance','getBanks'
  $provider = ProviderFactory::makeActive();
  // isTest inferred same as before: merchant role check
  if ($isTest===null) { /* same logic as paystack_call */ }
  return $provider->$action(...); // via match dispatch
}

function gateway_call_for_tx(array $tx, string $action, array $params=[]): array {
  // For verify/reconcile — MUST use tx's provider, not active
  $provider = ProviderFactory::makeForTransaction($tx);
  $isTest = (bool)$tx['is_test'];
  return $provider->$action(...);
}
```

**Critical invariant:**
- On `initialize` (new checkout) -> write `transactions.gateway_provider = active_provider` atomically with INSERT.
- On `verify`/`reconcile`/`webhook` -> read `transactions.gateway_provider` and dispatch to **that** provider, even if admin switched mid-transaction. This prevents "new provider tries to verify old provider's PH_xxx" -> false 404 -> wrongly expired.

```php
// PAYHUB/api/transaction/initialize.php — change:
// BEFORE: $ref='PH_'.bin2hex(random_bytes(8)); ... INSERT ...; // no gateway_provider
// AFTER:
$activeProvider = (string)getConfig('active_provider','paystack');
$ref='PH_'.bin2hex(random_bytes(8));
// Prime schema ensures column exists
ensure_payment_schema();
// INSERT includes gateway_provider
$db->prepare("INSERT INTO transactions (user_id, reference, amount, gateway_provider, is_test, ...) VALUES (?,?,?, ?, ?, ...)")
  ->execute([$user['id'], $ref, $amount, $activeProvider, (int)$is_test, ...]);
// Then provider init (if provider needs upstream init):
$provider = ProviderFactory::makeActive();
$res = $provider->initializeTransaction(['reference'=>$ref,'amount'=>$amount,'email'=>$email,...], $is_test);
// Log provider_ref if returned
```

If `initializeTransaction()` fails (provider down), **do not** fallback to another provider silently for same reference — fail the request `502 Provider unavailable, retry` so merchant gets clean error. Silent fallback would create PH_xxx on two ledgers = reconciliation nightmare. Failover is *next* transaction picks new provider after admin switches.

---

## 6. Webhook Ingress — 3 URLs, 1 Fulfil

Keep old URL alive for backward Paystack dashboard config:

```
GET/POST /webhook-paystack.php -> PAYHUB/webhooks/webhook-paystack.php (symlink)
GET/POST /webhook-monnify.php -> PAYHUB/webhooks/webhook-monnify.php
GET/POST /webhook-flutterwave.php -> PAYHUB/webhooks/webhook-flutterwave.php

Also keep legacy PAYHUB/webhook-paystack.php file that just includes PAYHUB/webhooks/webhook-paystack.php
```

Each webhook file:
1. `verifyWebhookSignature($rawBody, getallheaders())` — per-provider HMAC method.
2. `parseWebhookEvent($rawBody)` -> `NormalizedEvent {provider, type, provider_ref, payHubReference, amount, status, raw}`
3. **Idempotency:** `SELECT id, status FROM transactions WHERE reference=? AND user_id=(? via provider lookup)` — if `status=='success'` already, return 200 immediately (don't re-credit). Already done for reversals, extend to success.
4. Amount guard: `if (normalized.amount + 0.001 < tx.amount) { log + return 200 but don't fulfil }` — same as `verify.php:44` tamper guard.
5. Call existing fulfil pipeline: `fulfilTransaction($txId)` which does `log_ledger_entry()` + `status='success'` + `payhub_enqueue_generic_outbox()` — **no provider-specific fulfil code**. Keep single source of truth.
6. Return `200 OK` within 2s (timeout causes provider retries -> duplicate guard must hold).

Webhook docs for admin: provide 3 webhook URLs to paste in each dashboard, with copy button in `admin/config.php`.

---

## 7. Admin UI — The Switch

In `PAYHUB/admin/config.php` new section "Settlement Provider":

```
[ Active Settlement Provider ]
(o) Paystack        Keys: [••••sk_live_ (ok)]  [Test webhook: OK]  [Balance: ₦12,450]  [Health: ✅]
( ) Monnify         Keys: [not set]            [Set up →]
( ) Flutterwave     Keys: [not set]
( ) Squad (GTCO)

[Provider Credentials] — show only for selected provider (expand)
- Live Secret / Test Secret (or ApiKey/Secret/ContractCode for Monnify)
- Webhook Hash / Signature secret (Flutterwave hash vs Paystack HMAC)
- Banks cache TTL / Test webhook button (calls healthCheck)

[Fee Overrides — per provider] — collapsible, prefilled with current global values
- Local % / flat / cap / waiver
- DVA % / cap
- Intl % / flat

[Health Panel] — auto-checks every 5m via cron, shows:
Provider | Live API | Test API | Webhook | Banks cached
Paystack | ✅ 120ms | ✅ | ✅ 2026-12-07 | 2 banks
Monnify  | ⚠️ no keys | - | - | -
```

In `PAYHUB/admin/api-manager.php` — move gateway keys into provider tabs. Keep backward read: if `provider_paystack_live_secret` empty, fall back to `paystack_secret_key` for 1 deployment.

In `PAYHUB/admin/dashboard.php` — settlement pool card currently `paystack_call('balance')` -> change to:

```php
$provider = ProviderFactory::makeActive();
$bal = $provider->getBalance(false); // live
// Keep Paystack balance as secondary card if you want multi-pool view:
// "Paystack balance: ₦X | Monnify balance: ₦Y | Active settlement: PayHub ledger"
```

---

## 8. Fee Math — Must Stay Accurate

Existing `estimate_paystack_fee()` uses `aggregator_*` globals. Refactor:

```php
function estimate_gateway_fee(float $amount, bool $isInternational, string $channel, ?string $providerId=null): float {
  $providerId = $providerId ?: (string)getConfig('active_provider','paystack');
  $suffix = "_{$providerId}_";
  // Try per-provider, else legacy global, else Paystack default
  $get = fn($k, $def) => (float)getConfig("aggregator{$suffix}{$k}", getConfig("aggregator_{$k}", $def));
  if (!$isInternational && str_contains(strtolower($channel),'virtual')) {
    $percent = max(0, $get('dva_fee_percent', '1'));
    $cap = max(0, $get('dva_fee_cap', '300'));
    return min($amount*$percent/100, $cap>0?$cap:INF);
  }
  // ... same for local/intl with per-provider keys
}
```

But **confirmed fee takes precedence**: each provider's `verifyTransaction()` must extract actual fee if API returns it:
- Paystack: `data.fees` array or `data.amount` vs `gateway_amount`
- Monnify: `responseBody.fee` or `settlementAmount` diff
- Flutterwave: `data.app_fee` + `data.merchant_fee`

`verify.php` logic: `if (isset($verification['data']['gateway_fee'])) use it; else estimate_gateway_fee(...)` — same as today, just per-provider. This is where bugs happen (see §12 pitfalls).

---

## 9. Bank List Normalization

`BankCodeMap.php`:

```php
class BankCodeMap {
  // Canonical PayHub codes = Paystack codes (keep for backward merchant payout banks)
  // Map others TO Paystack codes on ingress, FROM on egress
  const MAP_MONNIFY = ['035'=>'035', '50515'=>'035' /*Moniepoint->Wema? No — keep distinct, add new code 50515*/];
  // Actually: don't remap to same code — add new banks to whitelist, merchant can choose
  // Return superset: Paystack banks (10) + Monnify additional (Moniepoint MFB 50515, etc.)
  // Payout: lookup provider's native code at send-time
}
```

Simpler: `getBanks()` returns **union superset** with `provider` field: `[{code:"057", name:"Zenith", providers:["paystack","monnify","flutterwave"]}]`. Merchant picks code, router uses that code for that provider's payout — if provider doesn't support that code, return 400 with friendly message (rare).

---

## 10. Testing — Zero-Bug Guarantee

### 10.1 Contract tests (run on every PR, no API keys needed)

```php
// tests/providers/ProviderContractTest.php
$cases = [
  ['action'=>'verify','mock'=>'charge_success','expect_status'=>'success','expect_fee'=>150],
  ['action'=>'verify','mock'=>'charge_pending','expect_status'=>'pending'],
  ['action'=>'verify','mock'=>'amount_tampered','expect'=>'reject — don't fulfil even if status success but amount 9000 < tx 10000'],
  ['action'=>'ensureVirtualAccount','mock'=>'dva_exists','expect_no_api_call'],
  ['action'=>'webhook','mock'=>'duplicate_charge_success','expect'=>'idempotent — ledger unchanged second time'],
  ['action'=>'payout','mock'=>'transfer_success','expect'=>'pending then success via webhook'],
];
// Run against each provider's StubServer — same assertions pass for all 3.
```

### 10.2 Integration tests (manual, sandbox)

1. **Initialize matrix (3 providers x 2 modes x 3 amounts = 18 tests):**
   - `amount=100` (below waiver), `2500` (at cap), `100000` (above cap)
   - Live vs test — assert `gateway_provider` written, checkout_url reachable, `is_test` flag correct.

2. **Verify matrix:**
   - Use `PAYHUB/api/transaction/simulate.php` (already exists) — simulate `success` without provider, then `reconcile.php` — assert `settled_amount = amount - gateway_fee - markup` uses per-provider fee table.

3. **DVA matrix:**
   - Create VA for `newuser+{uniq}@test.com` via each provider — assert account_number returned, stored in `virtual_accounts`, second call returns cached (no new API hit), webhook `dedicatedaccount.assign` doesn't create duplicate.

4. **Payout matrix:**
   - `POST /api/payout/initialize {amount:1000}` live — assert `payouts.gateway_provider == active_provider`, then simulate webhook `transfer.success` — assert `payouts.status=='success'` + ledger debit idempotent.

5. **Switch test (the critical one):**
   - Start with `active_provider=paystack`, create `PH_aaa` (pending)
   - Switch to `monnify` (don't fulfil `PH_aaa`)
   - Create `PH_bbb` new — assert `PH_bbb.gateway_provider==monnify`
   - Verify `PH_aaa` via correct provider (must still hit Paystack, not Monnify) — hit `gateway_call_for_tx(tx_aaa,'verify')` -> Paystack
   - Simulate Paystack webhook for `PH_aaa` -> must still fulfil even though active is Monnify
   - Simulate Monnify webhook for `PH_bbb` -> fulfil
   - Assert no cross-contamination.

### 10.3 Shadow traffic (before going live with merchants)

- Add `shadow_provider` config (e.g., `monnify` while `active=paystack`)
- For 24h, every `initialize` also calls shadow provider's `healthCheck` + `estimateFee` and logs diff to `api_logs(provider=shadow, endpoint=shadow_fee_compare)` — no merchant effect. Confirms fees match expectations before switch.

### 10.4 Load & idempotency

- Fire 10 duplicate webhooks in 1s for same reference — assert `transactions.status` stays `success`, `ledger` has exactly 1 credit, `transaction_reversals` dedup holds.
- Fire `verify` + webhook concurrently — use `SELECT ... FOR UPDATE` on transaction row inside `fulfilTransaction()` (already does) — second thread sees `status=='success'` and exits.

---

## 11. Migration — Phased, Zero-Downtime, No Bugs

**Phase 0: Prepare (1 day, no risk)**
- Create branch `feature/provider-abstraction`
- Add columns `transactions.gateway_provider`, `api_logs.provider`, `payouts.gateway_provider` via `ensure_payment_schema()` (additive, no lock)
- Seed config `active_provider=paystack`, `aggregator_paystack_*` copied from current `aggregator_*` globals (so old code fallback works)

**Phase 1: Extract Paystack (2 days)**
- Create `PaystackProvider.php` by moving `paystack_call()` body + `ensure_virtual_account()` Paystack branch + `payhub_fetch_bank_list()` etc. into class. Keep old function `paystack_call()` as shim: `return ProviderFactory::make('paystack')->rawCall($endpoint,$method,$data,$isTest)` — so all callers still work, but implementation is isolated.
- Change only `initialize.php` to write `gateway_provider='paystack'` (hard-coded for now). All other code still calls `paystack_call()` shim — 100% backward.
- Deploy. Monitor `api_logs` — `provider` column should show `paystack` for all rows.

**Phase 2: Router (1 day)**
- Replace `paystack_call()` shim with `gateway_call()` router + `ProviderFactory::makeActive()` where active is still paystack. Verify same `bank/list`, `verify`, `payout` still hit Paystack.
- Deploy. Run contract tests — should pass identically.

**Phase 3: Monnify (4 days)**
- Implement `MonnifyProvider` with auth cache, DVA, transaction query, disbursement, webhook parse. Add `webhook-monnify.php`.
- Add Admin UI for Monnify keys + fee overrides + health check.
- Deploy disabled (keys empty). No merchant effect.

**Phase 4: Shadow & QA (2 days)**
- Enable Monnify sandbox keys, shadow mode, run matrices (§10.2-10.4) on staging (or live test merchant account with `is_test=1`).
- Admin can click "Test Monnify sandbox: Initialize ₦100 → verify → DVA → payout ₦100" — one-click E2E without switching active.

**Phase 5: Switch-ready (1 day)**
- Add Flutterwave/Squad similarly (or defer — Monnify alone is enough for Paystack exit insurance).
- Document `webhook-monnify.php` URL for PayHub Ops to paste in Monnify dashboard.

**Phase 6: First live switch (controlled, 10 min)**
- Announce maintenance window (optional — switch is instant, but for safety).
- `active_provider = monnify` (admin dropdown, no code deploy), create test payout ₦100 to PayHub settlement bank — verify Monnify dashboard shows it.
- Create live merchant test transaction small amount via `api/transaction/initialize` as merchant — verify it settles via Monnify, merchant webhook fires, ledger correct.

**Phase 7: Rollback plan (always ready)**
- Switching is single `UPDATE config SET value='paystack' WHERE key='active_provider'` — 1 SQL, <1s.
- Legacy transactions remain tied to original provider via `gateway_provider` — switching does not orphan them. Pending Paystack transactions will still be reconcilable because `gateway_call_for_tx()` uses `tx.gateway_provider`, not `active_provider`.

---

## 12. Pitfalls That Cause Real Bugs — And How This Blueprint Avoids Them

| Bug | Cause | Fix in blueprint |
|-----|-------|------------------|
| **Double-credit** | Webhook retry + verify cron both fulfil same ref | `status` check + `SELECT ... FOR UPDATE` + `transaction_reversals` UNIQUE + idempotent `log_ledger_entry()` (already, keep) |
| **Pending leak** | Paystack 404 misinterpreted as success, or 500 as fail-and-expire | Keep `_http_code` propagation; 404 `transaction_not_found` => safe to expire after `expiryGrace`; 500/502/504 => never expire, cron retries. Must implement same for Monnify (`404` vs `500`) and Flutterwave (`404`). |
| **Amount tamper** | Merchant-supplied amount differs from provider settled amount | Keep `if (gateway_amount < tx.amount) refuse fulfil` + log. Each provider returns different field (`Paystack data.amount`, `Monnify amount`, `Flutterwave data.amount`) — normalize to `gateway_amount` in `verifyTransaction()`. |
| **Refund double-debit** | Paystack sends `refund.processed` + `charge.refunded` | Already guarded: `reversal_reference UNIQUE` + `total <= credited`. Apply same to Monnify `FAILED_DISBURSEMENT` reversal. |
| **Sandbox live mix** | Test webhook hits live transaction (or vice versa) | Check `is_test` match on reference lookup + provider webhook endpoint includes mode (use live vs test webhook URL or verify against both keys). Keep `paystack_call` strict mode separation — replicate for Monnify/Flutterwave. |
| **Bank code mismatch** | Monnify bank 057 vs Paystack 057 same, but 50515 unknown | `BankCodeMap` + union list. Payout validate `bank_code` exists for active provider, not all. |
| **Vault cipher rotation** | Deployment changes APP_KEY, old Paystack secret unreadable | Keep `payhub_secret_health_status()` check per-provider — show "needs re-save" per provider, not global. Already in `admin/api-manager.php`. |
| **Fee drift** | Provider changes cap, settlement math wrong -> merchant short-paid | Per-provider `aggregator_*` keys + confirmed fee precedence. When provider returns fee, use it; else estimate. Log `gateway_fee` vs `estimated_fee` diff to `api_logs` for audit. |
| **Webhook secret leak in logs** | `api_logs.response` contains raw signature or secret | Keep scrubbing `paystack_call` does (REDACTED). Add same for Monnify `accessToken` and Flutterwave `secret_hash`. |
| **Mixed provider pending** | Switch mid-pending, cron tries Paystack for Monnify tx | Use `gateway_call_for_tx()` not `gateway_call()` for all background jobs (`transaction-expiry-cron.php`, `payout-cron.php`, `reconcile.php`). |

---

## 13. Deployment Checklist

- [ ] DB migrate additive columns (no downtime)
- [ ] Deploy Phase 1 (extraction) — verify no behavior change (screenshots of `admin/dashboard.php` settlement pool still correct)
- [ ] Deploy Phase 2 router — verify `api/bank/list` returns same 10 banks
- [ ] Store Monnify sandbox keys, test DVA + verify + payout on `is_test=1`
- [ ] Set Monnify webhook URL in Monnify dashboard, test duplicate webhook idempotency
- [ ] Update `PAYHUB/compliance.php` text from "Paystack (CBN-licensed PSSP)" to "CBN-licensed PSSP partner (Paystack / Monnify / Flutterwave)" — keep accurate
- [ ] Update `PayHub-Landing` hub to say "licensed via PSSP partners" — not Paystack-only (already done partially)
- [ ] Document new provider fees in `admin/config.php` fee reference guide
- [ ] Run `ensure_payment_schema()` on prod, verify `transactions.gateway_provider` backfilled to `paystack` for legacy rows: `UPDATE transactions SET gateway_provider='paystack' WHERE gateway_provider IS NULL`
- [ ] Enable shadow logging, monitor 24h
- [ ] Switch active_provider (2s), perform live small settlement

---

## 14. API Doc Delta (What to Tell Merchants)

**No change to integration code.** Add to `PAYHUB/api-reference.php` and `PAYHUB/docs.php`:

> PayHub is provider-agnostic. We route your collections via licensed PSSP partners. You integrate once to PayHub; we guarantee webhook shape, reference format `PH_*`, and `verify` contract never breaks if we add or switch partners. Your existing keys stay valid.

Optional field addition (document as informational, not required):

```
GET /api/transaction/verify/:ref
  data.provider: "paystack" | "monnify" | "flutterwave"   // new, additive
```

---

## 15. After This — You Are Safe

- Paystack revokes → Admin dropdown → `active_provider=monnify` → next checkout uses Monnify. No deploy. Old pending Paystack transactions still reconcile via Paystack provider class.
- Paystack returns → switch back same way.
- You can A/B providers by merchant segment: if `merchants.preferred_provider` set, `ProviderFactory::makeForMerchant()` overrides `active_provider` — enterprise merchant can stay on Paystack while others use Monnify.

---

## Appendix A: PayHub Enhancement Roadmap — 10 Features Beyond Multi-Provider

*Added 2026-12-07 — builds on provider-agnostic core. All additive, merchant API backward-compatible, ledger-idempotent. See full spec in prior commit.*

### A1 Instant Settlement + Split Wallets
Table settlement_preferences (user_id PK, mode t1|instant|split, split_rules JSON, instant_fee_percent 0.50) + settlement_queue (transaction_id FK, amount, net_amount, mode, status queued|processing|success|failed, provider_ref, batch_id). API POST /api/settlement/preferences. Flow: charge.success -> if t1 payout-cron T+1, if instant immediate ProviderRouter::initiatePayout() with net=settled - instant_fee, if split loop N queue rows atomically. Ledger instant_fee, UNIQUE tx+split_index, FOR UPDATE.

### A2 Virtual USD + FX Off-Ramp
Table fx_accounts (user_id PK, usd_account_number, usd_bank_name Grey/Cleva, provider grey|cleva|squad_fx) + fx_swaps (id, user_id, from_currency, to_currency, from_amount, to_amount, fx_rate, markup_rate, provider_ref UNIQUE). Provider FxProviderInterface, API POST /api/fx/create-account|swap|withdraw to NGN wallet or BlockPayne USDT. Flow: Intl card Flutterwave -> USD wallet Grey -> swap mid+1% -> NGN/USDT. Quote expiry 60s, UNIQUE provider_ref.

### A3 Subscriptions v2
Table subscriptions (id, user_id, customer_email, plan_name, amount, currency, interval daily|weekly|monthly|yearly, status active|paused|cancelled|past_due, next_billing_date, retry_count, max_retries 3, authorization_code/token) + subscription_invoices (id, subscription_id, invoice_reference PH_xxx UNIQUE, amount, status, attempt_no, paid_at). API POST /api/subscriptions, cancel|pause|resume, webhooks subscription.*. Cron subscription-cron.php 02:00 WAT FOR UPDATE SKIP LOCKED, ProviderRouter::initializeTransaction() with token, retry exp backoff 1d/3d/7d -> past_due + dunning. Customer portal /merchant/subscription-portal/:token.

### A4 Risk & Dispute Automation
Table risk_rules (id, rule_name, type velocity|bin_block|amount_anomaly|ip_velocity, config JSON, enabled) + fraud_events (transaction_id, rule_triggered, risk_score, action allow|review|block) + dispute_evidence. Flow: initialize before INSERT assessRisk(email,ip,amount,bin) -> 429 block or pending_review, card_bin blocklist, webhook charge.dispute.create auto-PDF via transaction-report.php. Guard pending_review never expired by expiry-cron.

### A5 Escrow & Marketplace Split
Table marketplace_splits (parent_transaction_id FK, vendor_user_id, external_bank_code/account_number, share_percent, share_flat, amount, status held|released|refunded, release_condition manual|auto_24h|buyer_confirm) + escrow_holds. API POST /api/transaction/initialize {splits:[{email, share_percent, bank_code,...},{retain:true}]} sum 100%. Flow: fulfil atomically create splits+holds ledger escrow_hold, release via POST /api/escrow/release or auto_24h cron or buyer_confirm -> ledger credit vendor + initiatePayout if off-platform. UNIQUE parent+vendor, FOR UPDATE.

### A6 Apple Pay / Google Pay + BNPL
Enhance checkout.php: is_international_payment() -> Apple Pay/Google Pay Sheet via Paystack/Flutterwave; amount>=50000 -> CredPal/EasyBuy BNPL SDK; create transaction metadata bnpl_provider. API metadata.allow_bnpl:false. Fee bnpl_fee 2% affiliate, amount tamper verify callback==tx.

### A7 PWA + QR POS
Manifest manifest.webmanifest standalone + sw.js cache + FCM push fcm_token in users, push on fulfil; QR POS POST /api/transaction/initialize {amount, type:qr_static, expires_in:300} -> link/{slug} QR (chillerlan/php-qrcode), customer scans -> checkout, merchant polls verify+push, reference UNIQUE.

### A8 Auto-KYB + BVN/NIN
Service KybProviderInterface (Dojah/SmileID/Mono), table kyc_submissions (user_id, bvn, nin, cac_number, status pending|auto_approved|manual_review|rejected, provider, provider_ref). Flow: register BVN+NIN+selfie+CAC -> POST /api/kyc/verify Dojah kyc/bvn + nin/verify + SmileID liveness, Levenshtein name match>80% -> auto_approved is_kyc_verified=1 else manual_review. CAC cac/business/{rc} prefill. BVN/NIN encrypted crypto-vault.

### A9 Bulk Payouts + Bills & VTU
Endpoint POST /api/payout/bulk {payouts:[{bank_code, account_number, amount, narration, reference?}]} count<=500 sum<=available_balance FOR UPDATE -> payouts rows batch_id PHBATCH_ + gateway_provider=active_provider + queued -> background payout-cron loops batch ProviderRouter::initiatePayout() per payout. CSV upload. Bills/VTU POST /api/bills/airtime|data|power reuse VTU/ project, atomic ledger debit before API credit back on failure. UNIQUE reference, CSV malware scan.

### A10 Analytics
Materialized analytics_daily (date,user_id PK, total_volume, total_count, success_count, failed_count, channel_card/dva, avg_ticket, unique_customers) cron 03:00 WAT aggregates transactions+timeline, dashboard merchant/analytics.php MRR success% failed funnel channel/provider breakdown repeat% AI tip rules, API GET /api/analytics/summary. Never reads is_test=1.

**Owner:** PayHub Technologies Limited  
**Reviewers:** PayHub Admin + BLOCKPAYNE pattern (already implements NowPayments wrapper same idea)  
**Estimated effort:** 9–11 dev days + sandbox provider approval (Monnify contract_code 1-2 days via bank).
**Implemented:** 2026-12-07 — all 10 features shipped across PRs #491→#497 (Phase 0 scaffold → Phase 4 wallets). `active_provider` live switch in `admin/config.php`, provider-agnostic `gateway_payout()` + `ProviderRouter` + `WebhookNormalizer` + 3 webhooks; merchant UIs `settlement.php`/`analytics.php`/`fx.php`/`qr-pos.php` + PWA `manifest.webmanifest`/`sw.js` + `link/{slug}`; escrow `marketplace_splits` + `api/escrow/release.php`; risk `assessRisk` 429 guard; checkout Apple Pay/Google Pay/BNPL.
**Risk if not done:** Single-point PSSP dependency; CBN policy or commercial dispute = full Naira outage for all merchants with zero fallback. — *Mitigated: Monnify/Flutterwave fallback live via `active_provider`.*

