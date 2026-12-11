<?php
declare(strict_types=1);

use App\Services\Providers\ProviderPayments;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\QrCode;
use App\Support\Security;
use App\Support\Settings;

/**
 * Live Buyer QR Checkout & Hosted Payment Link View.
 * Expects either:
 * - $invoice (formatted invoice array)
 * - OR $paymentLink (link row array) + $availableCoins (list<string>) + $linkError (?string)
 */
$siteTitle = Settings::get('site_title', 'BlockPayne');
// Rail decides the whole buyer experience: a processed invoice must never be shown
// a direct-wallet address, a chain button, or a "non-custodial" label.
$isProviderRail = isset($invoice) && is_array($invoice)
    && (string) ($invoice['rail'] ?? 'direct') === 'nowpayments';
$providerMemo = '';
if ($isProviderRail) {
    $attempt = ProviderPayments::attemptForInvoice((int) $invoice['id']);
    $providerMemo = trim((string) ($attempt['payin_extra_id'] ?? ''));
}
$isInline = !empty($_GET['inline']);

ob_start();
?>
<?php if ($isInline): ?>
  <header class="bp-inline-header bp-row-between" style="padding:10px 14px 8px;border-bottom:1px solid #1e293b;background:#090d16;">
    <div class="bp-brand-row" style="font-size:13.5px;gap:8px;">
      <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
      <span class="bp-nav-brand-title" style="font-size:16px;color:#fff;"><?= bp_e($siteTitle) ?></span>
      <span class="bp-badge <?= $isProviderRail ? 'bp-badge-info' : 'bp-badge-neutral' ?>" style="font-size:10px;padding:2px 6px;"><?= $isProviderRail ? 'Custody Rail &middot; Processed by NOWPayments' : 'Direct Wallet Pay' ?></span>
    </div>
    <button type="button" class="bp-inline-close-btn-standalone" onclick="if(window.parent&&window.parent!==window){window.parent.postMessage({type:'blockpayne:close'},'*');}" title="Close Checkout" aria-label="Close Checkout">&times;</button>
  </header>
<?php else: ?>
  <header class="bp-topbar">
    <div class="bp-container bp-topbar-inner" style="max-width:520px;">
      <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
        <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
        <span class="bp-nav-brand-title" style="font-size:19px;"><?= bp_e($siteTitle) ?></span>
      </a>
      <span class="bp-badge <?= $isProviderRail ? 'bp-badge-info' : 'bp-badge-neutral' ?>">
        <?= Icons::svg('shield', 13) ?>
        <span><?= $isProviderRail ? 'Custody Rail &middot; Processed by NOWPayments' : 'Direct Wallet Pay' ?></span>
      </span>
    </div>
  </header>
<?php endif; ?>

<main class="bp-container <?= $isInline ? 'bp-inline-checkout-main' : '' ?>" style="<?= $isInline ? 'max-width:100%;padding:10px 12px 20px;' : 'max-width:480px;padding-top:28px;padding-bottom:60px;' ?>">
  <?php if (isset($paymentLink) && is_array($paymentLink)): ?>
    <!-- Hosted Payment Link Coin & Amount Picker -->
    <div class="bp-card">
      <h1 style="margin:0 0 6px;font-size:21px;"><?= bp_e($paymentLink['title']) ?></h1>
      <?php if (!empty($paymentLink['description'])): ?>
        <p class="bp-muted" style="margin:0 0 16px;font-size:14px;"><?= bp_e($paymentLink['description']) ?></p>
      <?php endif; ?>

      <?php if (!empty($linkError)): ?>
        <div class="bp-card-compact bp-mb-4" style="border-color:rgba(239,68,68,0.45);background:rgba(239,68,68,0.1);color:#fca5a5;">
          <?= bp_e($linkError) ?>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= bp_e(bp_url('link/' . $paymentLink['slug'])) ?>">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">

        <?php if (!empty($paymentLink['allow_custom_amount'])): ?>
          <div class="bp-field">
            <label class="bp-label">Amount (<?= bp_e($paymentLink['fiat_currency']) ?>)</label>
            <input type="number" step="0.01" min="1" name="fiat_amount" class="bp-input" value="<?= ((float) $paymentLink['fiat_amount']) > 0 ? bp_e($paymentLink['fiat_amount']) : '25.00' ?>" required>
          </div>
        <?php else: ?>
          <div class="bp-card-compact bp-mb-4 bp-row-between">
            <span class="bp-muted">Total Due</span>
            <strong style="font-size:20px;">$<?= bp_e($paymentLink['fiat_amount']) ?> <?= bp_e($paymentLink['fiat_currency']) ?></strong>
          </div>
        <?php endif; ?>

        <div class="bp-field">
          <label class="bp-label">Pay With Cryptocurrency</label>
          <select name="currency" class="bp-select" required>
            <?php foreach (($availableCoins ?? ['BTC']) as $c): ?>
              <option value="<?= bp_e($c) ?>"><?= bp_e($c) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">
          <span>Continue to Payment</span>
          <?= Icons::svg('arrow-right', 16) ?>
        </button>
      </form>
    </div>

  <?php elseif (isset($invoice) && is_array($invoice)): ?>
    <?php
      $st = $invoice['status'];
      $remMin = str_pad((string) intdiv((int) $invoice['remaining_seconds'], 60), 2, '0', STR_PAD_LEFT);
      $remSec = str_pad((string) (((int) $invoice['remaining_seconds']) % 60), 2, '0', STR_PAD_LEFT);
      $qrSvg = QrCode::svg($invoice['payment_uri'], 210);
      $returnUrl = !empty($invoice['redirect_url'])
          ? (string) $invoice['redirect_url']
          : ($invoice['is_prefund'] ? bp_url('dashboard?tab=prefund') : bp_url(''));
      $returnLabel = !empty($invoice['redirect_url'])
          ? 'Continue to Merchant Website'
          : ($invoice['is_prefund'] ? 'Return to Prefund Balance' : 'Return Home');
      $fiatAmt = (float) ($invoice['fiat_amount'] ?? 0);
      $cryptoAmt = (float) ($invoice['crypto_amount'] ?? 0);
      $fiatCur = (string) ($invoice['fiat_currency'] ?? 'USD');
      $coinSym = (string) ($invoice['currency'] ?? 'BTC');
      $unitRate = ($cryptoAmt > 0) ? round($fiatAmt / $cryptoAmt, 2) : 0;
    ?>
    <div class="<?= $isInline ? 'bp-card bp-card-inline' : 'bp-card' ?>">
      <div class="bp-row-between bp-mb-2">
        <div>
          <div class="bp-subtle bp-mono" style="font-size:12px;"><?= bp_e($invoice['invoice_id']) ?></div>
          <div style="font-weight:700;font-size:16px;"><?= bp_e($invoice['title']) ?></div>
        </div>
        <div style="text-align:right;">
          <div style="font-weight:800;font-size:20px;">$<?= bp_e($invoice['fiat_amount']) ?> <span class="bp-subtle" style="font-size:12px;"><?= bp_e($invoice['fiat_currency']) ?></span></div>
          <?php if ($st === 'pending' || $st === 'detected'): ?>
            <div class="bp-subtle bp-mono" style="font-size:12px;display:inline-flex;align-items:center;gap:4px;">
              <?= Icons::svg('clock', 13) ?>
              <span id="bp-checkout-timer"><?= bp_e($remMin . ':' . $remSec) ?></span>
            </div>
          <?php elseif ($st === 'expired'): ?>
            <div class="bp-subtle bp-mono" style="font-size:12px;display:inline-flex;align-items:center;gap:4px;color:#ef4444;">
              <?= Icons::svg('clock', 13) ?>
              <span id="bp-checkout-timer">Expired</span>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Status Pill -->
      <div class="bp-row-between bp-mt-2">
        <span id="bp-checkout-status-banner" class="bp-badge <?= $st === 'confirmed' ? 'bp-badge-success' : ($st === 'detected' ? 'bp-badge-info' : ($st === 'expired' ? 'bp-badge-danger' : 'bp-badge-warn')) ?>">
          <?= $st === 'confirmed' ? 'Payment Confirmed' : ($st === 'detected' ? 'Detected in Mempool (0-Conf)' : ($st === 'expired' ? 'Invoice Expired (30-Min Window Elapsed)' : 'Awaiting Blockchain Payment')) ?>
        </span>
        <span id="bp-checkout-coin-pill" class="bp-badge bp-badge-neutral"><?= bp_e($invoice['currency']) ?></span>
      </div>

      <div id="bp-checkout-manual-review" class="bp-card-compact bp-mt-4 <?= empty($invoice['manual_review']) || $st === 'confirmed' ? 'bp-hidden' : '' ?>" role="status" style="border-color:rgba(56,189,248,0.45);">
        <strong id="bp-checkout-review-title"><?= !empty($invoice['is_prefund']) ? 'Manual treasury verification' : 'Manual merchant payment verification' ?></strong>
        <p id="bp-checkout-review-text" class="bp-muted" style="font-size:12.5px;margin:6px 0 0;">
          <?= !empty($invoice['is_prefund'])
              ? 'After sending, share the invoice ID and your transaction hash with the administrator. This payment will not credit your balance until it is independently verified on-chain.'
              : 'This checkout needs manual review. Share the invoice ID and transaction hash with the merchant; do not assume your order is paid until the merchant confirms it.' ?>
        </p>
      </div>

      <?php if ($st === 'pending' && empty($invoice['is_prefund']) && isset($merchantCoins) && count($merchantCoins) > 1): ?>
        <!-- Live Buyer Multi-Coin Switcher (for WHMCS, WooCommerce, Shopify, Wix, Telegram, etc.) -->
        <div id="bp-checkout-coin-switcher" class="bp-mt-2" style="padding:10px 12px;background:#0b1120;border:1px solid #1e293b;border-radius:10px;">
          <div class="bp-subtle" style="font-size:11.5px;margin-bottom:6px;font-weight:600;">Switch Payment Network:</div>
          <div style="display:flex;flex-wrap:wrap;gap:6px;">
            <?php foreach ($merchantCoins as $mc): ?>
              <button type="button"
                      class="bp-code-tab bp-coin-switch-btn <?= $mc === $invoice['currency'] ? 'active' : '' ?>"
                      data-switch-coin="<?= bp_e($mc) ?>">
                <?= bp_e($mc) ?>
              </button>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>

      <!-- 3-Step Live Progress -->
      <div class="bp-steps">
        <div id="bp-step-pending" class="bp-step <?= $st === 'pending' ? 'active' : 'done' ?>">1. Send</div>
        <div id="bp-step-detected" class="bp-step <?= $st === 'detected' ? 'active' : ($st === 'confirmed' ? 'done' : '') ?>">2. Detected</div>
        <div id="bp-step-confirmed" class="bp-step <?= $st === 'confirmed' ? 'done' : '' ?>">3. Confirmed</div>
      </div>

      <!-- 30-Minute Payment Window Notice -->
      <div id="bp-checkout-window-alert" class="bp-card-compact bp-mb-3 <?= $st === 'confirmed' ? 'bp-hidden' : '' ?>" style="<?= $st === 'expired' ? 'background:rgba(239,68,68,0.1);border:1px solid rgba(239,68,68,0.3);border-radius:10px;padding:10px 12px;font-size:12px;color:#fca5a5;display:flex;align-items:flex-start;gap:8px;' : 'background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.3);border-radius:10px;padding:10px 12px;font-size:12px;color:#fde68a;display:flex;align-items:flex-start;gap:8px;' ?>">
        <span style="color:<?= $st === 'expired' ? '#ef4444' : '#f59e0b' ?>;flex-shrink:0;margin-top:1px;"><?= Icons::svg('clock', 15) ?></span>
        <div>
          <?php if ($st === 'expired'): ?>
            <strong style="color:#f87171;">Window Expired:</strong> This 30-minute transaction has expired. Please initiate a new transaction or contact the merchant if funds were already dispatched.
          <?php else: ?>
            <strong style="color:#fbbf24;">30-Minute Payment Window:</strong> Please complete your blockchain transfer within 30 minutes. Incomplete transactions expire automatically to protect the guaranteed conversion rate.
          <?php endif; ?>
        </div>
      </div>

      <!-- Real-Time Conversion Rate & Wallet Credit Settlement Card -->
      <div id="bp-checkout-rate-card" class="bp-card-compact bp-mb-3" style="background:#090d16;border:1px solid #1e293b;border-radius:12px;padding:12px 14px;">
        <div class="bp-row-between" style="font-size:12.5px;margin-bottom:6px;">
          <span class="bp-subtle" style="display:inline-flex;align-items:center;gap:5px;">
            <span class="bp-pulse-dot" style="width:6px;height:6px;"></span>
            <span>Real-Time Conversion Rate:</span>
          </span>
          <strong class="bp-mono" id="bp-checkout-rate-val" style="color:#f8fafc;">
            1 <?= bp_e($coinSym) ?> = <?= $fiatCur === 'USD' ? '$' : ($fiatCur === 'NGN' ? '&#8358;' : '') ?><?= number_format($unitRate, 2) ?> <?= bp_e($fiatCur) ?>
          </strong>
        </div>
        <div class="bp-row-between" style="font-size:12.5px;margin-bottom:6px;">
          <span class="bp-subtle"><?= !empty($invoice['is_prefund']) ? 'Wallet Balance Credit (You Get):' : 'Order Credit (Merchant Gets):' ?></span>
          <strong class="bp-mono" id="bp-checkout-credit-val" style="color:#10b981;font-size:13.5px;">
            <?= $fiatCur === 'USD' ? '$' : ($fiatCur === 'NGN' ? '&#8358;' : '') ?><?= number_format($fiatAmt, 2) ?> <?= bp_e($fiatCur) ?>
          </strong>
        </div>
        <div class="bp-row-between" style="font-size:11px;color:#94a3b8;border-top:1px dashed #1e293b;padding-top:6px;margin-top:4px;">
          <span style="display:inline-flex;align-items:center;gap:4px;">
            <?= Icons::svg('shield', 12) ?>
            <span>Rate Settlement:</span>
          </span>
          <span id="bp-checkout-lock-status" class="bp-mono" style="color:<?= $st === 'confirmed' ? '#34d399' : '#38bdf8' ?>;font-weight:600;">
            <?= $st === 'confirmed' ? 'Rate Locked &amp; Processed into Wallet' : ($st === 'detected' ? 'Payment Detected &amp; Rate Locked' : 'Rate Locked &amp; Guaranteed (No Slippage)') ?>
          </span>
        </div>
      </div>

      <!-- Confirmed State -->
      <div id="bp-checkout-done-box" class="<?= $st === 'confirmed' ? '' : 'bp-hidden' ?>" style="text-align:center;padding:20px 8px;">
        <div style="width:56px;height:56px;border-radius:50%;background:rgba(16,185,129,0.2);color:#34d399;display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px;">
          <?= Icons::svg('check', 28) ?>
        </div>
        <h2 style="margin:0 0 6px;font-size:20px;">Payment Confirmed</h2>
        <p class="bp-muted" style="margin:0 0 16px;font-size:14px;">
          <?= bp_e($invoice['crypto_amount']) ?> <?= bp_e($invoice['currency']) ?> verified on-chain.
        </p>
        <?php if ($isInline): ?>
          <button type="button" class="bp-btn bp-btn-primary bp-btn-block" onclick="if(window.parent&&window.parent!==window){window.parent.postMessage({type:'blockpayne:close'},'*');}else if('<?= bp_e($returnUrl) ?>'){window.location.href='<?= bp_e($returnUrl) ?>';}">
            <span><?= bp_e($returnLabel) ?></span>
            <?= Icons::svg('arrow-right', 16) ?>
          </button>
        <?php else: ?>
          <a href="<?= bp_e($returnUrl) ?>" class="bp-btn bp-btn-primary bp-btn-block">
            <span><?= bp_e($returnLabel) ?></span>
            <?= Icons::svg('arrow-right', 16) ?>
          </a>
        <?php endif; ?>
      </div>

      <!-- Active QR & Copy Box -->
      <?php if ($isProviderRail): ?>
        <div class="bp-card-compact bp-mt-2" role="note" style="border-color:rgba(56,189,248,0.45);">
          <strong>This payment is processed by NOWPayments (Custody Rail).</strong>
          <p class="bp-muted" style="font-size:12.5px;margin:6px 0 0;">
            Your funds go to the merchant's approved Custody provider account under NOWPayments' own
            settlement terms, not to a BLOCKPAYNE-held wallet. Send only
            <strong><?= bp_e((string) $invoice['currency']) ?></strong> on the network shown, and use the exact
            amount: anything else is treated as a partial payment and reviewed manually.
          </p>
        </div>
        <?php if (!empty($providerMemo)): ?>
          <div class="bp-field bp-mt-2">
            <label class="bp-label">Required memo / tag</label>
            <div style="display:flex;gap:8px;">
              <input id="bp-copy-memo" type="text" readonly class="bp-input bp-mono" value="<?= bp_e($providerMemo) ?>" style="font-weight:700;">
              <button type="button" class="bp-btn bp-btn-secondary" onclick="BP.copyText(document.getElementById('bp-copy-memo').value, 'Memo')">
                <?= Icons::svg('copy', 15) ?><span>Copy</span>
              </button>
            </div>
            <div class="bp-subtle" style="font-size:12px;margin-top:4px;">The payment will not be credited without this memo.</div>
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <div id="bp-checkout-pay-box" class="<?= $st === 'confirmed' ? 'bp-hidden' : '' ?>">
        <div style="display:flex;justify-content:center;margin:16px 0;">
          <div id="bp-checkout-qr-wrap" style="background:#ffffff;padding:10px;border-radius:14px;display:inline-flex;">
            <?= $qrSvg ?>
          </div>
        </div>

        <div class="bp-field">
          <label id="bp-checkout-amt-label" class="bp-label">Send Exact Amount (<?= bp_e($invoice['currency']) ?>)</label>
          <div style="display:flex;gap:8px;">
            <input id="bp-copy-amt" type="text" readonly class="bp-input bp-mono" value="<?= bp_e($invoice['crypto_amount']) ?>" style="font-weight:700;">
            <button type="button" class="bp-btn bp-btn-secondary" onclick="BP.copyText(document.getElementById('bp-copy-amt').value, 'Amount')">
              <?= Icons::svg('copy', 15) ?>
              <span>Copy</span>
            </button>
          </div>
        </div>

        <div class="bp-field">
          <label id="bp-checkout-addr-label" class="bp-label"><?= bp_e($invoice['currency']) ?> Deposit Address</label>
          <div style="display:flex;gap:8px;">
            <input id="bp-copy-addr" type="text" readonly class="bp-input bp-mono" value="<?= bp_e($invoice['deposit_address']) ?>" style="font-size:13px;">
            <button type="button" class="bp-btn bp-btn-secondary" onclick="BP.copyText(document.getElementById('bp-copy-addr').value, 'Address')">
              <?= Icons::svg('copy', 15) ?>
              <span>Copy</span>
            </button>
          </div>
        </div>

        <a id="bp-checkout-uri-btn" href="<?= bp_e($invoice['payment_uri']) ?>" class="bp-btn bp-btn-primary bp-btn-block bp-mt-2">
          <?= Icons::svg('wallet', 17) ?>
          <span>Open in Wallet App</span>
        </a>

        <?php if ($st !== 'expired' && !$isProviderRail): ?>
          <div class="bp-grid-2 bp-mt-4" style="gap:8px;">
            <button type="button" id="bp-btn-check-chain" class="bp-btn bp-btn-secondary bp-btn-sm">
              <?= Icons::svg('refresh', 14) ?>
              <span>Check Blockchain Now</span>
            </button>
            <a id="bp-checkout-explorer-link" href="<?= bp_e($invoice['explorer_url']) ?>" target="_blank" rel="noopener" class="bp-btn bp-btn-ghost bp-btn-sm">
              <?= Icons::svg('external', 14) ?>
              <span>View on Explorer</span>
            </a>
          </div>
        <?php elseif ($st !== 'expired'): ?>
          <a class="bp-btn bp-btn-secondary bp-btn-block bp-mt-4 bp-btn-sm"
             href="<?= bp_e(bp_url('pay/' . $invoice['invoice_id'])) ?>" rel="nofollow">
            <?= Icons::svg('refresh', 14) ?>
            <span>Refresh payment status</span>
          </a>
        <?php endif; ?>
      </div>

      <div id="bp-checkout-tx" class="bp-mono bp-subtle bp-mt-4 <?= empty($invoice['tx_hash']) ? 'bp-hidden' : '' ?>" style="font-size:11.5px;word-break:break-all;">
        <?= !empty($invoice['tx_hash']) ? ('TX: ' . bp_e($invoice['tx_hash'])) : '' ?>
      </div>

      <!-- Trust & Non-Custodial Direct Settlement Badge -->
      <div style="margin-top:16px;padding-top:12px;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:center;gap:8px;font-size:12px;color:#64748b;text-align:center;">
        <span style="color:#059669;"><?= Icons::svg('shield-check', 16) ?></span>
        <span>Direct-to-Wallet Settlement &bull; 0.0% Slippage Protected &bull; <?= bp_e(Settings::get('company_name', 'BlockPayne Technologies Limited')) ?></span>
      </div>
    </div>

    <script>
      window.BP_CHECKOUT = <?= json_encode([
          'invoice_id'        => $invoice['invoice_id'],
          'status'            => $invoice['status'],
          'remaining_seconds' => $invoice['remaining_seconds'],
          'explorer_url'      => $invoice['explorer_url'],
          'redirect_url'      => $invoice['redirect_url'],
          'rail'              => $invoice['rail'] ?? 'direct',
          'is_inline'         => $isInline,
      ], JSON_UNESCAPED_SLASHES) ?>;
    </script>
  <?php endif; ?>
</main>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = isset($invoice) ? ('Pay ' . $invoice['invoice_id']) : 'Checkout';
require __DIR__ . '/layout.php';
