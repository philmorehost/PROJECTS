# BLOCKPAYNE: crypto payouts, CryptoHub and hosting-reseller funding plan

**Status:** Design and risk gates only · **Not implemented, not deployed, not live.** The pay-in rail described in the
[checkout blueprint](BLOCKPAYNE-nowpayments-addon-plan.md) is a *different* workstream with its own evidence. Nothing
here authorizes spending customer funds, enabling automation, or pasting credentials into chat or Git.

## 1. Scope and separation

This plan covers **outbound** crypto:

- hosting resellers withdrawing their earnings in crypto;
- DGV7.0 CryptoHub admins delivering crypto to customers who bought it;
- vendor/customer settlements that are currently manual.

It is deliberately separate from pay-in. A working NOWPayments checkout proves only that money can arrive. It says
nothing about whether a balance may be spent, by whom, or from which treasury.

**Hard rules**

1. Payout credentials are separate from pay-in credentials, stored server-side, and never placed in a browser, plugin
   ZIP, public web tree or `Settings::all()`.
2. Payouts never spend from a merchant's direct-wallet address, from `merchant_balances` fee credit, or from an
   unbacked CryptoHub trade balance. Fee credit is a billing ledger, **not** liquidity.
3. A payout may be created only against a funding source whose balance is independently reconciled to actual custody.
4. No human PIN/OTP belongs in a machine payload; no payout releases without the provider's independent batch 2FA
   verification and a fresh action-bound human approval.

## 2. Funding and entitlement model to build

| Balance | Funded by | May be spent by | Status |
| --- | --- | --- | --- |
| Hosting reseller earnings | Verified provider/fiat settlement | The reseller, after review | **Not built** |
| CryptoHub vendor inventory | Actual purchased custody | CryptoHub delivery flow | **Not built** |
| Merchants' USD fee credit | Pay-in fees | BLOCKPAYNE billing only | Exists; **never** payout liquidity |

Each balance needs a reservation ledger so a request cannot be double-spent while it waits for approval: request →
reserve → approve → provider create → provider 2FA verify → reconcile → release-or-refund.

## 3. Required components

- `payout_accounts` (ownership, custody funding reference, scoped credentials, allowlisted destination addresses).
- `payout_requests` (amount, asset, network, recipient, requester, reviewer, state machine, idempotency key).
- `payout_reservations` (unique per request; released on failure/expiry, never silently reused).
- `payout_events` (provider create/verify/status, 2FA verification evidence, reconciliation).
- A hardened server-side worker with strict timeouts, no retries of an ambiguous create, and a manual-review queue.
- A treasury reconciliation job comparing provider balances to the internal ledger, alerting on any drift.
- Audit + notification for every state change, with the provider API key masked everywhere.

## 4. Risk gates (each must pass before the next)

1. **Funding proof** — every spendable unit traces to actual received funds.
2. **Reservation proof** — concurrent requests cannot exceed the available balance (requires *real MySQL* races, not
   the PostgreSQL harness).
3. **Authorization proof** — a human approves with a fresh action-bound challenge; the provider 2FA verify is captured
   server-side; neither can be replayed.
4. **Destination proof** — new addresses require review and a delay; address changes never affect in-flight payouts.
5. **Reconciliation proof** — provider status, custody balance and internal ledger agree to the unit.
6. **Pilot proof** — one manually reviewed, small, authorized real payout reaches the correct recipient.

## 5. What is explicitly out of scope

- Pooled or unapproved multi-merchant provider accounts.
- Unbacked CryptoHub trade balances.
- New direct-wallet chains introduced just for payouts.
- Any promise of anonymity, zero downtime, or "instant" settlement.
- Branding that calls provider-processed payments BLOCKPAYNE-non-custodial.

## 6. Decisions required before any build starts

1. Who owns and funds each provider custody balance, and how is it topped up?
2. Which hosting reseller earnings ledger and which DGV vendor inventory become spendable?
3. First payout asset/network and who pays the provider and network fees?
4. Manual review only, or a capped auto-release later — and what is the cap?
5. Provider IP/address allowlist policy and the named operator on call for exceptions.
6. The independent NGN bank payout rail — build, partner, or defer?
7. Nigerian regulatory position for VASP-adjacent payout activity (IAS 2025) before launch.

## 7. Relationship to the pay-in release

The pay-in rail can go live for an approved merchant **without** any of this. Do not present pay-in success as proof of
payout readiness, and do not enable outbound movement to "complete" the story. Each rail gets its own runbook, its own
evidence and its own rollback.
