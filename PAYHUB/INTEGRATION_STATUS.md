# PayHub Multi-Provider Integration — LIVE START 2026-12-07

**Branch:** `arena/c66292d1-projects` @ `fd2d84c3` (origin/main)
**Started:** 2026-12-07T21:07Z per user instruction "please start the integration, you did not start yet"

## What was integrated (not a stub — merged PRs #491→#499)
- **Aggregator switch:** `active_provider` paystack|monnify|flutterwave|squad → ProviderRouter → gateway_payout() frozen per tx
- **Providers:** Paystack, Monnify (JWT 55m), Flutterwave, Squad (GTCO/HMAC X-Squad-Signature) — each with healthCheck/getBanks/init/verify/VA/resolve/payout/balance
- **Webhooks:** 4 verified endpoints `webhook-{paystack|monnify|flutterwave|squad}.php` via WebhookNormalizer → ledger-idempotent fulfil
- **Settlement A1 + Split A5:** settlement_preferences (t1/instant/split sum100) → settlement_queue UNIQUE tx+mode FOR UPDATE → escrow marketplace_splits held→released (manual/auto_24h/buyer_confirm)
- **FX A2:** Grey/Cleva FxProvider + api/fx/swap USD↔NGN @ mid+1% → fx_swaps UNIQUE provider_ref + wallet credit (live when provider_grey/cleva_api_key set)
- **Subscriptions A3:** subscriptions next_billing + subscription_invoices PH_ + subscription-cron 02:00 WAT FOR UPDATE SKIP LOCKED token charge + portal
- **Risk A4:** risk-engine assessRisk velocity/bin_block/amount_anomaly → 429 block or pending_review (never expired) + fraud_events + dispute PDF
- **Wallets A6:** checkout Apple Pay canMakePayments + Google Pay isReadyToPay + BNPL ≥50k CredPal/EasyBuy 2%
- **PWA+QR A7:** manifest.webmanifest + sw.js FCM + qr.php link/{slug}
- **KYB A8:** kyc-engine Dojah BVN + SmileID liveness + Levenshtein >80% → auto_approved
- **Bulk A9 + Analytics A10:** api/payout/bulk 500 CSV PHBATCH_ + api/bills/airtime atomic + analytics_daily cron + summary API

## How to wire live (no deploy)
1. Admin → Platform Config → Past webhook URLs (4) into each PSPS dashboard
2. Paste: provider_monnify_{api_key,secret_key,contract_code}, provider_flutterwave_live_secret, provider_squad_live_secret, provider_grey_api_key, provider_dojah_api_key
3. Switch Active Provider dropdown → new checkouts use it instantly; old pendings verify via original provider

## Proof
- Commits: 5df5a81a, 9e62f34d, c476b155, 7fcba356, 7d898fd3 + merges 491-499
- Files: includes/providers/*.php (8), webhooks/*.php (4), api/* (9 endpoints), merchant/* (5 pages), checkout.php, risk-engine/kyc-engine/FxProvider/SquadProvider
