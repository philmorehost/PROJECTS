# PayHub-Landing — Primary domain hub for payhub.com.ng

This folder is the **dedicated landing for `payhub.com.ng`** (primary domain). It links to your two live gateways:

- **Naira (Fiat) — PayHub:** `https://merchant.payhub.com.ng` → serves `PROJECTS/PAYHUB/` (`index.php`, merchant dashboard, checkout, API)
- **Crypto — BlockPayne:** `https://blockpayne.payhub.com.ng` → serves `PROJECTS/BLOCKPAYNE/` (`index.php`, dashboard, `/pay/{invoice}`)

## Why separated?

Previously `payhub.com.ng` and `merchant.payhub.com.ng` pointed to the same document root (`PAYHUB/`). Now the primary domain has its own static hub (`PayHub-Landing/index.html`) with **glass-morphism fintech design** and **100% transparency** for both rails. No PHP required for the hub — pure HTML + Tailwind CDN + lucide.

Update `merchant.payhub.com.ng` continues to run PHP as before; `blockpayne.payhub.com.ng` stays on its own cPanel account (separate repo copy).

## cPanel deployment (3 document roots)

1. **PayHub-Landing → payhub.com.ng (primary domain)**
   - In cPanel → **Domains** → set **Document Root** for `payhub.com.ng` to `/home/<user>/PayHub-Landing` (or upload the contents of this folder to `public_html` if your host uses a single primary root).
   - Upload `PayHub-Landing/index.html` (and this README optional) — no `.htaccess` PHP needed.

2. **PAYHUB → merchant.payhub.com.ng**
   - Create subdomain `merchant.payhub.com.ng` → Document Root = `/home/<user>/PROJECTS/PAYHUB` (or copy `PAYHUB/` there).
   - Ensure PHP 8.1+, `vendor/` present, `.env`/`config` for Paystack, and `storage` writable.
   - Corporate identity (CAC name, RC, hotline, physical address) lives in `PAYHUB/admin/config.php` → **Company identity** card — editing there instantly updates `merchant` landing `index.php`, `about.php`, `footer.php` and is mirrored manually here if you wish.

3. **BLOCKPAYNE → blockpayne.payhub.com.ng**
   - Its own cPanel account → Document Root = project root where `BLOCKPAYNE/index.php` lives.
   - Keep `storage/installed` lockfile, `public/assets`, `storage/cache`.

**Apache/LiteSpeed tip:** Add to each domain’s `.htaccess` if needed:
```apache
DirectoryIndex index.php index.html
```

## Hub design notes

- **Glass morphism:** `backdrop-filter: blur(18px)` pills/panels, mesh orbs (indigo/copper/mint blur), grid pattern — matches BLOCKPAYNE’s glass canvas + PAYHUB’s indigo fintech language.
- **Transparency:** Each gateway card states who holds funds, who is licensed (Paystack CBN PSSP PCI L1 vs self-custody xPub), fees, settlement, and links to compliance (`/compliance.php`, `/about.php`, `/pricing.php` vs `/pricing`, `/api-docs`). No hidden custody claims.
- **Links are absolute:** `https://merchant.payhub.com.ng/...` and `https://blockpayne.payhub.com.ng/...` — safe even when hub is on a different document root.
- **Responsive:** Mobile nav toggles, comparison table scrolls, CTAs stack.
- **Static links to edit:** Corporate RC/address/hotline appear as placeholders — source of truth remains PAYHUB admin; re-export values to this static page when you update them, or convert the hub to a tiny PHP include if you prefer live sync.

## Customising the hub

- **Branding:** Edit title, logo SVG in header, favicon, footer corporate line.
- **Pricing numbers:** Cards show `1.5% + ₦100 cap ₦2,000` (Naira) and `0.50% direct (non-custodial xPub)` / `0.60% custody via NowPayments merchant account` (crypto) — BlockPayne 100% zero custody both rails, profit = prefund token only. Keep in sync with `PAYHUB/pricing.php` config & `BLOCKPAYNE/resources/views/pricing.php` (`gateway_fee_percent=0.50 custody_fee_percent=0.60`) settings.
- **Colors:** Indigo ` #4f46e5` = PayHub fiat; Slate+Amber ` #0f172a / amber-500` = BlockPayne crypto.
- **No build step:** Tailwind via CDN; lucide via unpkg; Inter + JetBrains Mono via Google Fonts. Works on any shared host.

## Local preview

```bash
cd PayHub-Landing
php -S 0.0.0.0:8000
# open http://localhost:8000/
# or: npx serve .
```

## Future: move PAYHUB merchant files to dedicated folder (optional)

If you want `payhub.com.ng` repo root to contain only the hub, leave `PayHub-Landing/` as primary and move all `PAYHUB/*` files under `PAYHUB/` subfolder (already the case). In Git, `PayHub-Landing/` is an independent deploy artifact — you can `rsync` it to `public_html` without touching `PAYHUB/` or `BLOCKPAYNE/`.

Enjoy the hub.
