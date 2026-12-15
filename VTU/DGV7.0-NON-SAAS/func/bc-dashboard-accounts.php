<?php
/**
 * DGV7 phase 2 + Flutterwave/Klasha UI alignment — dashboard accounts block.
 *
 * Included by web/Dashboard.php above the balance hero. Presentation only: reads the user row the
 * page already loaded, plus the tenant matrix and user virtual bank rows, and renders
 * Flutterwave/Klasha-style currency balance cards, copyable virtual account details modal,
 * the rate strip, the account badge, KYB state and the upgrade trigger.
 *
 * Everything degrades quietly. If the wallet helpers are not present the block renders nothing.
 */

if (!function_exists('bc_fintech_account_type')) {
    $da_accounts_file = __DIR__ . '/bc-fintech-accounts.php';
    if (file_exists($da_accounts_file)) require_once($da_accounts_file);
}

if (!function_exists('bc_wallet_cards')
    || !function_exists('bc_fintech_tier_badge')
    || !function_exists('bc_fintech_account_type')
    || !function_exists('bc_fintech_kyb_status_label')) return;

if (!isset($get_logged_user_details) || !is_array($get_logged_user_details)) return;

$da_vendor_id = (int)($get_logged_user_details['vendor_id'] ?? 0);
$da_username  = (string)($get_logged_user_details['username'] ?? '');
$da_tier      = bc_fintech_account_type($get_logged_user_details);
$da_kyb       = (int)($get_logged_user_details['kyb_status'] ?? 0);

// The only custodied currency today is NGN; the wallet card helper decides what to open.
$da_balances = ['NGN' => $get_logged_user_details['balance'] ?? 0];
$da_cards = bc_wallet_cards($da_balances);
$da_rates = bc_fx_rate_snapshot(null);
$da_badge = bc_fintech_tier_badge($da_tier);

// Load user's copyable virtual bank accounts safely (non-fatal if DB unavailable).
$da_virtual_banks = [];
if (isset($connection_server) && ($connection_server instanceof mysqli) && $da_vendor_id > 0 && $da_username !== '') {
    $da_uname_e = mysqli_real_escape_string($connection_server, $da_username);
    $da_qb = @mysqli_query($connection_server, "SELECT bank_name, account_number, account_name, gateway_name, reference, status FROM sas_user_banks WHERE vendor_id='$da_vendor_id' AND username='$da_uname_e' AND (status = 1 OR status IS NULL) ORDER BY id DESC LIMIT 12");
    if ($da_qb) {
        $da_pg_helper = __DIR__ . '/bc-payment-gateway-settlement.php';
        if (!function_exists('bc_pg_bank_account_allowed') && file_exists($da_pg_helper)) {
            @require_once($da_pg_helper);
        }
        while ($da_brow = mysqli_fetch_assoc($da_qb)) {
            if (function_exists('bc_pg_bank_account_allowed') && !bc_pg_bank_account_allowed($connection_server, $da_vendor_id, $da_brow)) {
                continue;
            }
            $da_virtual_banks[] = $da_brow;
        }
    }
}

$da_crypto_on  = function_exists('isServiceEnabled') ? isServiceEnabled('crypto_hub', $da_vendor_id) : false;
$da_vb_on      = function_exists('isServiceEnabled') ? isServiceEnabled('virtual_bank_display', $da_vendor_id) : false;
$da_intl_on    = function_exists('isServiceEnabled') ? isServiceEnabled('intl_transfer', $da_vendor_id) : false;
$da_finpay_on  = function_exists('isServiceEnabled') ? (isServiceEnabled('finpay', $da_vendor_id) && ($da_intl_on || $da_vb_on)) : false;
$da_fund_on    = function_exists('isServiceEnabled') ? isServiceEnabled('wallet_funding_card', $da_vendor_id) : false;
$da_fx_on      = function_exists('isServiceEnabled')
    ? ($da_intl_on || $da_finpay_on || $da_crypto_on || isServiceEnabled('live_rates', $da_vendor_id) || isServiceEnabled('currency_conversion', $da_vendor_id))
    : false;
$da_upgrade_on = function_exists('isServiceEnabled') ? isServiceEnabled('business_upgrade', $da_vendor_id) : true;
$da_rlusd_on   = function_exists('bc_fintech_provider_asset_enabled')
    ? bc_fintech_provider_asset_enabled($da_vendor_id, 'flutterwave', 'RLUSD')
    : false;

// Build display cards combining bc_wallet_cards() + Klasha GHS virtual account / stablecoin cards
$da_display_cards = [];
$da_flag_meta = [
    'NGN'   => ['flag' => 'NG', 'bg' => '#ecfdf5', 'fg' => '#047857', 'action' => 'account', 'cta' => 'View account details', 'href' => 'VirtualBanks.php'],
    'USD'   => ['flag' => 'US', 'bg' => '#eff6ff', 'fg' => '#1d4ed8', 'action' => 'link',    'cta' => 'View account details', 'href' => $da_intl_on ? 'IntlTransfer.php' : 'FinPay.php'],
    'GBP'   => ['flag' => 'GB', 'bg' => '#f5f3ff', 'fg' => '#6d28d9', 'action' => 'link',    'cta' => 'View account details', 'href' => $da_intl_on ? 'IntlTransfer.php' : 'FinPay.php'],
    'EUR'   => ['flag' => 'EU', 'bg' => '#eff6ff', 'fg' => '#0369a1', 'action' => 'link',    'cta' => 'View account details', 'href' => $da_intl_on ? 'IntlTransfer.php' : 'FinPay.php'],
    'GHS'   => ['flag' => 'GH', 'bg' => '#fefce8', 'fg' => '#a16207', 'action' => 'link',    'cta' => 'View account details', 'href' => $da_finpay_on ? 'FinPay.php' : 'IntlTransfer.php'],
    'USDC'  => ['flag' => '$',  'bg' => '#eff6ff', 'fg' => '#2563eb', 'action' => 'link',    'cta' => 'View wallet address',  'href' => 'CryptoHub.php'],
    'RLUSD' => ['flag' => 'R',  'bg' => '#f0fdfa', 'fg' => '#0f766e', 'action' => 'link',    'cta' => 'View wallet address',  'href' => 'CryptoHub.php'],
];

foreach ($da_cards as $card) {
    $code = $card['code'];
    if ($code !== 'NGN' && !$da_intl_on && !$da_finpay_on && empty($card['open'])) {
        continue;
    }
    $meta = $da_flag_meta[$code] ?? ['flag' => $code, 'bg' => '#f1f5f9', 'fg' => '#334155', 'action' => 'link', 'cta' => 'View account details', 'href' => 'VirtualBanks.php'];
    if ($code === 'NGN') {
        if (!empty($da_virtual_banks) || $da_vb_on) {
            $card['action'] = $meta['action'];
            $card['cta']    = $meta['cta'];
            $card['href']   = $meta['href'];
        } elseif ($da_fund_on) {
            $card['action'] = 'link';
            $card['cta']    = 'Fund wallet';
            $card['href']   = 'Fund.php';
        } else {
            $card['action'] = 'none';
            $card['cta']    = '';
            $card['href']   = '';
        }
    } else {
        $card['action'] = $meta['action'];
        $card['cta']    = $meta['cta'];
        $card['href']   = $meta['href'];
    }
    $card['flag']   = $meta['flag'];
    $card['bg']     = $meta['bg'];
    $card['fg']     = $meta['fg'];
    $da_display_cards[] = $card;
}

if ($da_finpay_on || $da_intl_on) {
    $ghs_meta = $da_flag_meta['GHS'];
    $da_display_cards[] = [
        'code'   => 'GHS',
        'label'  => 'Ghanaian Cedi · Virtual Account',
        'symbol' => '₵',
        'open'   => false,
        'amount' => null,
        'note'   => 'Not open yet',
        'flag'   => $ghs_meta['flag'],
        'bg'     => $ghs_meta['bg'],
        'fg'     => $ghs_meta['fg'],
        'action' => $ghs_meta['action'],
        'cta'    => $ghs_meta['cta'],
        'href'   => $ghs_meta['href'],
    ];
}
if ($da_crypto_on) {
    $usdc_meta = $da_flag_meta['USDC'];
    $da_display_cards[] = [
        'code'   => 'USDC',
        'label'  => 'USD Coin · Stablecoin',
        'symbol' => '$',
        'open'   => false,
        'amount' => null,
        'note'   => 'Wallet desk',
        'flag'   => $usdc_meta['flag'],
        'bg'     => $usdc_meta['bg'],
        'fg'     => $usdc_meta['fg'],
        'action' => $usdc_meta['action'],
        'cta'    => $usdc_meta['cta'],
        'href'   => $usdc_meta['href'],
    ];
    if ($da_rlusd_on) {
        $rlusd_meta = $da_flag_meta['RLUSD'];
        $da_display_cards[] = [
            'code'   => 'RLUSD',
            'label'  => 'Ripple USD · Stablecoin',
            'symbol' => '$',
            'open'   => false,
            'amount' => null,
            'note'   => 'Wallet desk',
            'flag'   => $rlusd_meta['flag'],
            'bg'     => $rlusd_meta['bg'],
            'fg'     => $rlusd_meta['fg'],
            'action' => $rlusd_meta['action'],
            'cta'    => $rlusd_meta['cta'],
            'href'   => $rlusd_meta['href'],
        ];
    }
}

$da_show_upgrade = ($da_upgrade_on && $da_tier === 'personal' && !in_array($da_kyb, [1, 2], true));
$da_kyc_approved = function_exists('bc_kyc_approval_current')
    ? bc_kyc_approval_current($get_logged_user_details)
    : ((int)($get_logged_user_details['kyc_status'] ?? 0) === 2);
$da_kyc_status = (int)($get_logged_user_details['kyc_status'] ?? 0);
$da_show_kyb_needs_kyc = ($da_tier === 'personal' && $da_kyb === 1 && !$da_kyc_approved);
?>
<style>
    .da-dashboard-accounts { margin-bottom: 22px; }
    .da-head-row {
        display: flex; align-items: center; justify-content: space-between;
        gap: 12px; flex-wrap: wrap; margin-bottom: 14px;
    }
    .da-head-left { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .da-section-title { font-size: 1.05rem; font-weight: 800; color: #0f172a; margin: 0; letter-spacing: -.01em; }
    .da-head-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .da-eye-btn {
        display: inline-flex; align-items: center; gap: 6px;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 999px;
        padding: 6px 12px; font-size: .78rem; font-weight: 700; color: #334155;
        cursor: pointer; transition: all .15s ease;
    }
    .da-eye-btn:hover { background: #f8fafc; border-color: #cbd5e1; color: #0f172a; }
    .da-va-quick-link {
        display: inline-flex; align-items: center; gap: 6px;
        background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 999px;
        padding: 6px 12px; font-size: .78rem; font-weight: 700; color: #0f172a;
        text-decoration: none; transition: all .15s ease;
    }
    .da-va-quick-link:hover { background: #eff6ff; border-color: #bfdbfe; color: #1d4ed8; }

    .da-wallets { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; margin-bottom: 16px; }
    .da-wallet {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 18px;
        display: flex; flex-direction: column; justify-content: space-between; gap: 12px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04);
        transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease;
    }
    .da-wallet:hover { transform: translateY(-2px); box-shadow: 0 12px 24px rgba(15, 23, 42, .07); border-color: #cbd5e1; }
    .da-wallet--closed { background: #fbfcfe; }
    .da-wallet__top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    .da-wallet__id { display: flex; align-items: center; gap: 9px; min-width: 0; }
    .da-wallet__badge {
        width: 28px; height: 28px; border-radius: 50%; flex: none;
        display: inline-flex; align-items: center; justify-content: center;
        font-size: .7rem; font-weight: 800; letter-spacing: .02em;
    }
    .da-wallet__code { font-size: .82rem; font-weight: 700; color: #475569; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .da-wallet__pill {
        font-size: .68rem; font-weight: 700; padding: 2px 8px; border-radius: 999px;
        background: #ecfdf5; color: #047857; white-space: nowrap;
    }
    .da-wallet--closed .da-wallet__pill { background: #f1f5f9; color: #64748b; }
    .da-wallet__balrow { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    .da-wallet__amount { font-size: 1.42rem; font-weight: 800; letter-spacing: -.02em; color: #0f172a; line-height: 1.15; }
    .da-wallet--closed .da-wallet__amount { font-size: .98rem; font-weight: 700; color: #64748b; }
    .da-wallet__eye {
        border: 0; background: transparent; color: #64748b; padding: 4px; border-radius: 8px;
        cursor: pointer; line-height: 1; font-size: .95rem;
    }
    .da-wallet__eye:hover { background: #f1f5f9; color: #0f172a; }
    .da-wallet__note { font-size: .74rem; color: #64748b; margin-top: 2px; }
    .da-wallet__btn {
        display: flex; align-items: center; justify-content: center; gap: 6px;
        width: 100%; padding: 8px 12px; border-radius: 10px;
        background: #fff; border: 1px solid #e2e8f0; color: #0f172a;
        font-size: .79rem; font-weight: 700; text-decoration: none; cursor: pointer;
        transition: all .15s ease;
    }
    .da-wallet__btn:hover { background: #f8fafc; border-color: #cbd5e1; color: #0f172a; }

    .da-strip {
        display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 14px;
        padding: 12px 16px; margin-bottom: 16px; font-size: .84rem; color: #475569;
    }
    .da-strip__label { font-weight: 700; color: #0b1220; }

    .da-tier {
        display: inline-flex; align-items: center; gap: 7px;
        padding: 4px 12px; border-radius: 999px; font-size: .72rem; font-weight: 700;
        text-transform: uppercase; letter-spacing: .05em;
    }
    .da-tier--tier-personal { background: #eff6ff; color: #1d4ed8; }
    .da-tier--tier-business { background: #ecfdf5; color: #047857; }
    .da-tier--tier-unknown  { background: #f1f5f9; color: #475569; }

    .da-upgrade {
        display: flex; align-items: center; justify-content: space-between; gap: 16px;
        background: linear-gradient(135deg, <?php echo function_exists('bc_app_colour') ? bc_app_colour() : '#0f766e'; ?>, #0b1220); color: #fff;
        border-radius: 16px; padding: 18px 22px; margin-bottom: 16px; flex-wrap: wrap;
    }
    .da-upgrade h6 { margin: 0 0 4px; font-weight: 700; font-size: 1rem; }
    .da-upgrade p { margin: 0; font-size: .85rem; opacity: .9; }
    .da-upgrade a {
        background: #fff; color: #0b1220; text-decoration: none; font-weight: 700;
        padding: 9px 18px; border-radius: 10px; font-size: .85rem; white-space: nowrap;
    }
    .da-upgrade a:hover { background: #ecfdf5; }

    .da-va-item {
        border: 1px solid #e2e8f0; border-radius: 14px; padding: 14px 16px; background: #f8fafc;
    }
    .da-va-num {
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 1.15rem; font-weight: 800; letter-spacing: .04em; color: #0f172a;
    }
    @media (max-width: 992px) { .da-wallets { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 520px) { .da-wallets { grid-template-columns: 1fr; } }
</style>

<div class="da-dashboard-accounts">
    <div class="da-head-row">
        <div class="da-head-left">
            <h5 class="da-section-title">My Accounts</h5>
            <span class="da-tier da-tier--<?php echo htmlspecialchars($da_badge['class']); ?>">
                <?php echo htmlspecialchars($da_badge['label']); ?>
                <?php if ($da_tier === 'business'): ?>
                    &middot; KYB <?php echo htmlspecialchars(bc_fintech_kyb_status_label($da_kyb)); ?>
                <?php endif; ?>
            </span>
        </div>
        <div class="da-head-actions">
            <button type="button" class="da-eye-btn" id="daToggleAllBtn" onclick="daToggleBalances()">
                <i class="bi bi-eye-slash" id="daToggleAllIcon"></i>
                <span id="daToggleAllLabel">Hide balances</span>
            </button>
            <?php if ($da_vb_on): ?>
            <a href="VirtualBanks.php" class="da-va-quick-link">
                <i class="bi bi-bank2"></i> Virtual Accounts
                <?php if ($da_virtual_banks): ?>
                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill"><?php echo count($da_virtual_banks); ?></span>
                <?php endif; ?>
            </a>
            <?php endif; ?>
        </div>
    </div>

    <div class="da-wallets">
        <?php foreach ($da_display_cards as $card):
            $is_open = !empty($card['open']);
            $amt_text = $is_open ? (string)$card['amount'] : (string)$card['note'];
            $is_ngn_modal = ($card['code'] === 'NGN' && !empty($da_virtual_banks));
        ?>
            <div class="da-wallet <?php echo $is_open ? '' : 'da-wallet--closed'; ?>">
                <div>
                    <div class="da-wallet__top mb-2">
                        <div class="da-wallet__id">
                            <span class="da-wallet__badge" style="background:<?php echo htmlspecialchars($card['bg']); ?>;color:<?php echo htmlspecialchars($card['fg']); ?>;">
                                <?php echo htmlspecialchars($card['flag']); ?>
                            </span>
                            <span class="da-wallet__code"><?php echo htmlspecialchars($card['code']); ?> balance</span>
                        </div>
                        <span class="da-wallet__pill"><?php echo $is_open ? 'Active' : htmlspecialchars($card['note']); ?></span>
                    </div>

                    <div class="da-wallet__balrow">
                        <span class="da-wallet__amount"
                              data-da-balance="<?php echo $is_open ? '1' : '0'; ?>"
                              data-da-real="<?php echo htmlspecialchars($amt_text, ENT_QUOTES, 'UTF-8'); ?>"
                              data-da-mask="<?php echo htmlspecialchars($card['symbol'] . '••••••', ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars($amt_text); ?>
                        </span>
                        <?php if ($is_open): ?>
                        <button type="button" class="da-wallet__eye" onclick="daToggleBalances()" aria-label="Toggle balance visibility">
                            <i class="bi bi-eye"></i>
                        </button>
                        <?php endif; ?>
                    </div>
                    <div class="da-wallet__note"><?php echo htmlspecialchars($card['label']); ?></div>
                </div>

                <?php if ($is_ngn_modal): ?>
                    <button type="button" class="da-wallet__btn" data-bs-toggle="modal" data-bs-target="#daVirtualAccountModal">
                        <i class="bi bi-bank"></i> <?php echo htmlspecialchars($card['cta']); ?>
                    </button>
                <?php elseif (!empty($card['cta']) && ($card['action'] ?? '') !== 'none'): ?>
                    <a href="<?php echo htmlspecialchars($card['href']); ?>" class="da-wallet__btn">
                        <?php echo htmlspecialchars($card['cta']); ?>
                    </a>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($da_fx_on): ?>
    <div class="da-strip">
        <span class="da-strip__label">Exchange rates</span>
        <?php if (!empty($da_rates['available'])): ?>
            <?php foreach ($da_rates['rates'] as $pair => $rate): ?>
                <span><?php echo htmlspecialchars($pair); ?> <?php echo htmlspecialchars(number_format((float)$rate, 2)); ?></span>
            <?php endforeach; ?>
        <?php else: ?>
            <span><?php echo htmlspecialchars($da_rates['note']); ?></span>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($da_show_kyb_needs_kyc): ?>
        <div class="da-upgrade">
            <div>
                <h6><?php echo $da_kyc_status === 1 ? 'Business upgrade & Personal KYC under review' : 'Action required: Complete Personal KYC for your Business upgrade'; ?></h6>
                <p><?php echo $da_kyc_status === 1
                    ? 'Your personal KYC documents are awaiting admin review. Once approved, your Business upgrade can be approved.'
                    : 'Your business registration is received, but personal KYC must be completed before an admin can approve your Business account.'; ?></p>
            </div>
            <a href="<?php echo htmlspecialchars($web_http_host ?? ''); ?>/web/<?php echo $da_kyc_status === 1 ? 'BusinessUpgrade.php' : 'KYCVerification.php?next=BusinessUpgrade.php'; ?>">
                <?php echo $da_kyc_status === 1 ? 'View Upgrade Status' : 'Complete Personal KYC'; ?>
            </a>
        </div>
    <?php elseif ($da_show_upgrade): ?>
        <div class="da-upgrade">
            <div>
                <h6>Need a business account?</h6>
                <p>Invoices, supplier payments and multi-currency settlement, after a short verification.</p>
            </div>
            <a href="<?php echo htmlspecialchars($web_http_host ?? ''); ?>/web/BusinessUpgrade.php">Upgrade to Business</a>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($da_virtual_banks)): ?>
<div class="modal fade" id="daVirtualAccountModal" tabindex="-1" aria-hidden="true" style="display:none;">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 rounded-4 shadow-lg">
            <div class="modal-header border-0 pb-0 px-4 pt-4">
                <div>
                    <h5 class="modal-title fw-bold mb-1">NGN Virtual Account Details</h5>
                    <p class="small text-muted mb-0">Transfer to any dedicated account below to fund your wallet automatically.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <?php foreach ($da_virtual_banks as $vb):
                        $vb_bank = strtoupper((string)($vb['bank_name'] ?? 'BANK'));
                        $vb_num  = (string)($vb['account_number'] ?? '');
                        $vb_name = (string)($vb['account_name'] ?? '');
                        $vb_gw   = strtoupper((string)($vb['gateway_name'] ?? 'VIRTUAL'));
                        $vb_full = "Bank: $vb_bank | Account Number: $vb_num | Account Name: $vb_name";
                    ?>
                    <div class="col-md-6">
                        <div class="da-va-item h-100 d-flex flex-column justify-content-between gap-2">
                            <div>
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold small text-primary"><?php echo htmlspecialchars($vb_bank, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <span class="badge bg-white text-dark border"><?php echo htmlspecialchars($vb_gw, ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <div class="da-va-num mb-1"><?php echo htmlspecialchars($vb_num, ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="small text-muted"><?php echo htmlspecialchars($vb_name, ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                            <div class="d-flex gap-2 pt-2">
                                <button type="button" class="btn btn-sm btn-primary flex-grow-1 fw-bold" onclick="daCopyText(<?php echo htmlspecialchars(json_encode($vb_num), ENT_QUOTES, 'UTF-8'); ?>, this)">
                                    <i class="bi bi-clipboard me-1"></i> Copy Number
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" onclick="daCopyText(<?php echo htmlspecialchars(json_encode($vb_full), ENT_QUOTES, 'UTF-8'); ?>, this)">
                                    Copy All
                                </button>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0 px-4 pb-4 justify-content-between">
                <a href="VirtualBanks.php" class="btn btn-outline-primary rounded-pill px-4 fw-bold">Open Virtual Accounts &amp; History</a>
                <button type="button" class="btn btn-light rounded-pill px-4 fw-bold" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function(){
    var key = 'bc_da_hide_balances';
    function apply(hidden){
        document.querySelectorAll('[data-da-balance="1"]').forEach(function(el){
            el.textContent = hidden ? el.getAttribute('data-da-mask') : el.getAttribute('data-da-real');
        });
        var lbl = document.getElementById('daToggleAllLabel');
        var ico = document.getElementById('daToggleAllIcon');
        if (lbl) lbl.textContent = hidden ? 'Show balances' : 'Hide balances';
        if (ico) ico.className = hidden ? 'bi bi-eye' : 'bi bi-eye-slash';
    }
    window.daToggleBalances = function(){
        var hidden = false;
        try { hidden = localStorage.getItem(key) === '1'; localStorage.setItem(key, hidden ? '0' : '1'); hidden = !hidden; } catch(e){}
        apply(hidden);
    };
    window.daCopyText = function(text, btn){
        var done = function(){
            if (btn) {
                var prev = btn.innerHTML;
                btn.innerHTML = '<i class="bi bi-check2 me-1"></i> Copied!';
                setTimeout(function(){ btn.innerHTML = prev; }, 1600);
            }
            if (window.Swal) {
                Swal.fire({ icon: 'success', title: 'Copied!', text: text, timer: 1600, showConfirmButton: false, toast: true, position: 'top-end' });
            }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(function(){
                var ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
                document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch(e){} document.body.removeChild(ta); done();
            });
        } else {
            var ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch(e){} document.body.removeChild(ta); done();
        }
    };
    try { if (localStorage.getItem(key) === '1') apply(true); } catch(e){}
})();
</script>
