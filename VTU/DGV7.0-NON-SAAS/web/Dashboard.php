<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");

if(empty($get_logged_user_details["transaction_pin"])){
    header("Location: SecurityPIN.php");
    exit();
}

$select_user_vendor_status_message = mysqli_query($connection_server, "SELECT * FROM sas_vendor_status_messages WHERE vendor_id='" . $get_logged_user_details["vendor_id"] . "'");
if ($select_user_vendor_status_message && mysqli_num_rows($select_user_vendor_status_message) == 1) {
	$get_user_vendor_status_message = mysqli_fetch_array($select_user_vendor_status_message);
	if (($_SERVER['HTTP_X_PK_PREFETCH'] ?? '') !== '1' && !isset($_SESSION["product_purchase_response"]) && isset($_SESSION["user_session"])) {
		$user_vendor_status_message_template_encoded_text_array = array("{username}" => $get_logged_user_details["username"]);
		foreach ($user_vendor_status_message_template_encoded_text_array as $array_key => $array_val) {
			$user_vendor_status_message_template_text = str_replace($array_key, $array_val, $get_user_vendor_status_message["message"]);
		}
		$_SESSION["product_purchase_response"] = str_replace("\n", "<br/>", $user_vendor_status_message_template_text);
	}
}

// Master KYC Compliance Check
$is_kyc_compliant = ($get_logged_user_details['kyc_status'] == 2);
?>
<?php
// Plate app shell: one shared chrome for the signed-in console. The page keeps its own
// logic; only the <head>, the navigation and the footer come from the shell.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Dashboard | " . $get_all_site_details["site_title"]);
bc_app_sidebar();
bc_app_topbar(array("title" => "Dashboard", "crumb" => "Home / Dashboard"));
?>
<style>
	/* Dashboard (Platnova) — page primitives on the shell's tokens: --brand, --ink, --muted,
	   --line, --surface, --radius, --shadow. Grid/cards/buttons come from the shell compat layer. */
	.db-hero {
		background: linear-gradient(135deg, var(--brand) 0%, color-mix(in srgb, var(--brand) 76%, #0b1220) 100%);
		border-radius: 20px; color: #fff; padding: 1.75rem; position: relative; overflow: hidden;
		box-shadow: var(--shadow); margin-bottom: 1.5rem;
	}
	.db-hero::before, .db-hero::after {
		content: ''; position: absolute; border-radius: 50%; pointer-events: none;
		background: rgba(255,255,255,.10);
	}
	.db-hero::before { width: 340px; height: 340px; top: -160px; right: -60px; }
	.db-hero::after { width: 200px; height: 200px; bottom: -110px; right: 180px; background: rgba(255,255,255,.07); }
	.db-eyebrow { font-size: .72rem; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; opacity: .75; }
	.db-balance { font-size: 2.6rem; font-weight: 800; letter-spacing: -1.5px; line-height: 1.1; }
	.db-round {
		width: 44px; height: 44px; border-radius: 50%; display: grid; place-items: center;
		background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.28); color: #fff;
		font-size: 1.2rem; transition: all .2s; backdrop-filter: blur(8px);
	}
	.pk-app__wrap .db-round, .db-round, .db-round:hover, .db-round:focus { color: #fff !important; text-decoration: none; }
	.db-round:hover { background: rgba(255,255,255,.28); color: #fff; transform: translateY(-2px); }
	.db-round-label { font-size: .62rem; font-weight: 700; letter-spacing: .08em; margin-top: 4px; opacity: .85; }
	.db-action {
		display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px;
		min-height: 62px; padding: .5rem .25rem; border-radius: 14px; text-align: center;
		background: rgba(255,255,255,.14); border: 1px solid rgba(255,255,255,.24); color: #fff;
		font-size: .72rem; font-weight: 700; backdrop-filter: blur(8px); transition: all .2s;
	}
	.db-action i { font-size: 1.2rem; }
	.db-action, .db-action:hover, .db-action:focus { color: #fff !important; text-decoration: none; }
	.db-action span { display: block; color: #fff; font-size: .78rem; font-weight: 700; letter-spacing: .02em; line-height: 1.2; }
	.db-action:hover { background: rgba(255,255,255,.26); color: #fff; transform: translateY(-2px); }
	.db-meta {
		background: rgba(255,255,255,.10); border: 1px solid rgba(255,255,255,.16);
		border-radius: var(--radius); padding: 1rem 1.1rem; backdrop-filter: blur(8px); position: relative; z-index: 2;
	}
	.db-meta .rowline { display: flex; justify-content: space-between; gap: 1rem; padding: .3rem 0; font-size: .85rem; }
	.db-meta .k { opacity: .72; } .db-meta .v { font-weight: 700; }
	.db-fund {
		display: block; text-align: center; padding: .8rem; border-radius: 999px; font-weight: 700; letter-spacing: .04em;
		background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.26); color: #fff; backdrop-filter: blur(8px); transition: all .2s;
	}
	.pk-app__wrap .db-fund, .db-fund, .db-fund:hover, .db-fund:focus { color: #fff !important; text-decoration: none; }
	.db-fund:hover { background: rgba(255,255,255,.28); color: #fff; }

	.db-card {
		background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius);
		box-shadow: 0 10px 30px rgba(16,24,40,.05); padding: 1.4rem; margin-bottom: 1.5rem;
	}
	.db-card__title { font-size: 1.05rem; font-weight: 800; color: var(--ink); margin-bottom: .2rem; }
	.db-card__sub { font-size: .8rem; color: var(--muted); margin-bottom: 1.1rem; }

	.db-feature {
		display: flex; align-items: center; gap: .9rem; height: 100%;
		background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius);
		padding: 1.1rem 1.2rem; transition: all .2s;
	}
	.db-feature:hover { transform: translateY(-3px); box-shadow: var(--shadow); border-color: color-mix(in srgb, var(--brand) 35%, var(--line)); }
	.db-feature .chev { margin-left: auto; color: var(--muted); }

	/* All Services grid tiles: one tile per hub, icon over label over a short
	   hint. The grid itself is Bootstrap row-cols (2-up on phones, 3-up from
	   sm, 4-up from lg); tiles stretch to the tallest in their row so every
	   row stays even on any device. */
	.svc-tile {
		display: flex; flex-direction: column; align-items: center; text-align: center;
		height: 100%; min-height: 138px; padding: 1.15rem .65rem 1rem; border-radius: var(--radius);
		background: var(--surface); border: 1px solid var(--line); transition: all .2s;
	}
	a.svc-tile, a.svc-tile:hover, a.svc-tile:focus { text-decoration: none; }
	.svc-tile:hover { transform: translateY(-3px); box-shadow: var(--shadow); border-color: color-mix(in srgb, var(--brand) 35%, var(--line)); }
	.svc-tile:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
	.svc-ic { width: 46px; height: 46px; border-radius: 14px; display: grid; place-items: center; font-size: 1.3rem; margin-bottom: .55rem; flex: none; }
	.svc-name { font-size: .84rem; font-weight: 700; color: var(--ink); line-height: 1.25; }
	.svc-sub { font-size: .68rem; color: var(--muted); margin-top: 2px; }
	.svc-tile .svc-name, .svc-tile .svc-sub { display: block; }
	.svc-tile .svc-sub { line-height: 1.35; }
	@media (max-width: 575px) {
		.svc-tile { min-height: 128px; padding: .95rem .4rem .85rem; }
		.svc-tile .svc-ic { width: 42px; height: 42px; border-radius: 12px; font-size: 1.15rem; }
		.svc-tile .svc-name { font-size: .8rem; }
		.svc-tile .svc-sub { font-size: .64rem; }
	}
	.ic-blue { background: #eff6ff; color: #2563eb; } .ic-green { background: #ecfdf5; color: #059669; }
	.ic-purple { background: #f5f3ff; color: #7c3aed; } .ic-orange { background: #fff7ed; color: #ea580c; }
	.ic-pink { background: #fdf2f8; color: #db2777; } .ic-red { background: #fef2f2; color: #dc2626; }
	.ic-teal { background: #f0fdfa; color: #0d9488; } .ic-amber { background: #fffbeb; color: #d97706; }
	.ic-indigo { background: #eef2ff; color: #4f46e5; } .ic-cyan { background: #ecfeff; color: #0891b2; }
	.ic-slate { background: #f8fafc; color: #475569; } .ic-lime { background: #f7fee7; color: #65a30d; }
	.ic-violet { background: #f5f3ff; color: #8b5cf6; } .ic-sky { background: #f0f9ff; color: #0284c7; }

	.db-side-title { font-size: .95rem; font-weight: 800; color: var(--ink); margin-bottom: .9rem; }
	.db-stat { border: 1px solid var(--line); border-radius: var(--radius); padding: 1rem; height: 100%; background: var(--surface); }
	.db-stat .k { font-size: .7rem; font-weight: 700; letter-spacing: .08em; color: var(--muted); text-transform: uppercase; }
	.db-stat .v { font-size: 1.15rem; font-weight: 800; color: var(--ink); word-break: break-all; }
	.badge-new {
		background: #fff; color: #312e81; font-size: .62rem; font-weight: 800; letter-spacing: .06em;
		border-radius: 999px; padding: 2px 8px; vertical-align: middle;
	}
	@media (max-width: 767px) {
		.db-balance { font-size: 1.9rem; }
		.db-hero { padding: 1.3rem; }
	}
</style>
	<section class="section dashboard">
        <?php if(!$is_kyc_compliant && $get_logged_user_details["kyc_status"] != 1 && isKYCEnforced()): ?>
        <div class="alert alert-warning border-0 rounded-4 shadow-sm mb-4 d-flex align-items-center justify-content-between p-4" style="background: linear-gradient(45deg, #fff3cd, #fff8e1);">
            <div class="d-flex align-items-center">
                <div class="bg-warning bg-opacity-25 text-warning rounded-circle p-3 me-3 shadow-sm">
                    <i class="bi bi-exclamation-triangle-fill fs-3"></i>
                </div>
                <div>
                    <h6 class="fw-bold mb-1 text-dark">Identity Verification Required</h6>
                    <p class="small mb-0 text-muted">To comply with regulations and unlock full bank transfer features, please complete your KYC.</p>
                </div>
            </div>
            <a href="KYCVerification.php" class="btn btn-warning rounded-pill px-4 fw-bold shadow-sm border-0 text-dark">Start KYC Now</a>
        </div>
        <?php elseif(isset($needs_media_kyc) && $needs_media_kyc && isKYCEnforced()): ?>
        <div class="alert alert-primary border-0 rounded-4 shadow-sm mb-4 d-flex align-items-center justify-content-between p-4">
            <div class="d-flex align-items-center">
                <div class="bg-primary bg-opacity-10 text-dark-primary rounded-circle p-3 me-3">
                    <i class="bi bi-shield-lock-fill fs-3"></i>
                </div>
                <div>
                    <h6 class="fw-bold mb-1">Identity Verification Required</h6>
                    <p class="small mb-0 text-muted">Complete your KYC verification to unlock full transaction access.</p>
                </div>
            </div>
            <a href="KYCVerification.php" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm">Verify Now</a>
        </div>
        <?php endif; ?>

        <?php if($get_logged_user_details["kyc_status"] == 1): ?>
        <div class="alert alert-warning border-0 rounded-4 shadow-sm mb-4 d-flex align-items-center p-4">
            <div class="bg-warning bg-opacity-10 text-warning rounded-circle p-3 me-3">
                <i class="bi bi-clock-history fs-3"></i>
            </div>
            <div>
                <h6 class="fw-bold mb-1">Verification in Progress</h6>
                <p class="small mb-0 text-muted">Your identity documents are currently being reviewed. We will notify you once approved.</p>
            </div>
        </div>
        <?php endif; ?>

        <!-- DGV7 Phase 2: wallets, tier badge, live rates, upgrade trigger -->
        <?php include(__DIR__ . "/../func/bc-dashboard-accounts.php"); ?>

        <!-- Balance Hero -->
        <div class="db-hero">
            <div class="row align-items-center position-relative" style="z-index: 2;">
                <div class="col-md-7 mb-4 mb-md-0 text-center text-md-start">
                    <div class="db-eyebrow mb-1">Available Balance</div>
                    <div class="d-flex align-items-start flex-wrap justify-content-center justify-content-md-start gap-2">
                        <div class="db-balance">₦<?php echo toDecimal($get_logged_user_details["balance"], "2"); ?></div>
                        <?php
                            $hero_coins_on = isServiceEnabled('vtu_coins');
                            $hero_withdraw_on = isServiceEnabled('withdraw');
                            if ($hero_coins_on || $hero_withdraw_on):
                        ?>
                        <div class="d-flex gap-3 ms-md-3 mt-1">
                            <?php if ($hero_coins_on): ?>
                            <div class="text-center">
                                <a href="CoinConversion.php" class="db-round" title="Get Bonus"><i class="bi bi-gift-fill"></i></a>
                                <div class="db-round-label">BONUS</div>
                            </div>
                            <?php endif; ?>
                            <?php if ($hero_withdraw_on): ?>
                            <div class="text-center">
                                <a href="SendFund.php" class="db-round" title="W2B - Withdraw"><i class="bi bi-wallet2"></i></a>
                                <div class="db-round-label">W2B</div>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php
                        $hero_actions = array();
                        if (isServiceEnabled('wallet_funding_card')) $hero_actions[] = array('href' => 'Fund.php', 'icon' => 'bi-plus-lg', 'label' => 'Fund');
                        if (isServiceEnabled('manual_funding'))      $hero_actions[] = array('href' => 'SubmitPayment.php', 'icon' => 'bi-cash-coin', 'label' => 'Submit');
                        if (isServiceEnabled('share_fund'))          $hero_actions[] = array('href' => 'ShareFund.php', 'icon' => 'bi-send', 'label' => 'Share');
                        if (isServiceEnabled('crypto_hub'))          $hero_actions[] = array('href' => 'CryptoHub.php', 'icon' => 'bi-currency-bitcoin', 'label' => 'Crypto');
                        if (!empty($hero_actions)):
                    ?>
                    <div class="row row-cols-<?php echo count($hero_actions); ?> g-2 mt-4">
                        <?php foreach ($hero_actions as $ha): ?>
                        <div class="col"><a href="<?php echo $ha['href']; ?>" class="db-action"><i class="bi <?php echo $ha['icon']; ?>"></i><span><?php echo $ha['label']; ?></span></a></div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php if(isServiceEnabled('virtual_bank_display')): ?>
                    <div class="mt-3">
                        <a href="VirtualBanks.php" class="db-fund"><i class="bi bi-bank2 me-2"></i>Fund via Virtual Bank</a>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="col-md-5">
                    <div class="db-meta">
                        <div class="rowline"><span class="k">Account Type</span><span class="v"><?php echo function_exists('bc_fintech_account_type') ? ucfirst(bc_fintech_account_type($get_logged_user_details) ?: 'personal') : accountLevel($get_logged_user_details["account_level"]); ?></span></div>
                        <div class="rowline"><span class="k">Username</span><span class="v">@<?php echo $get_logged_user_details["username"]; ?></span></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Money & Cards -->
        <?php
            $dash_crypto_on = isServiceEnabled('crypto_hub');
            $dash_vcard_on  = isServiceEnabled('virtual_card');
            $dash_gcard_on  = isServiceEnabled('gift_card');
            $dash_money_count = ($dash_crypto_on ? 1 : 0) + ($dash_vcard_on ? 1 : 0) + ($dash_gcard_on ? 1 : 0);
            if ($dash_money_count > 0):
                $dash_money_col = 'col-md-' . (int)(12 / $dash_money_count);
        ?>
        <div class="row g-3 mb-4">
            <?php if($dash_crypto_on): ?>
            <div class="<?php echo $dash_money_col; ?>">
                <a href="CryptoHub.php" class="text-decoration-none">
                    <div class="db-feature">
                        <div class="svc-ic ic-amber mb-0"><i class="bi bi-currency-bitcoin"></i></div>
                        <div><div class="svc-name">Crypto Hub</div><div class="svc-sub">Buy, sell &amp; swap crypto</div></div>
                        <i class="bi bi-chevron-right chev"></i>
                    </div>
                </a>
            </div>
            <?php endif; ?>
            <?php if($dash_vcard_on): ?>
            <div class="<?php echo $dash_money_col; ?>">
                <a href="VirtualCard.php" class="text-decoration-none">
                    <div class="db-feature">
                        <div class="svc-ic ic-indigo mb-0"><i class="bi bi-credit-card-2-front"></i></div>
                        <div><div class="svc-name">Virtual Dollar Card</div><div class="svc-sub">Global payments, simplified</div></div>
                        <i class="bi bi-chevron-right chev"></i>
                    </div>
                </a>
            </div>
            <?php endif; ?>
            <?php if($dash_gcard_on): ?>
            <div class="<?php echo $dash_money_col; ?>">
                <a href="GiftCard.php" class="text-decoration-none">
                    <div class="db-feature">
                        <div class="svc-ic ic-pink mb-0"><i class="bi bi-gift"></i></div>
                        <div><div class="svc-name">Gift Cards</div><div class="svc-sub">Buy &amp; trade gift cards</div></div>
                        <i class="bi bi-chevron-right chev"></i>
                    </div>
                </a>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Global & Fintech Services -->
        <?php
            $dash_vb_on          = isServiceEnabled('virtual_bank_display');
            $dash_intl_on        = isServiceEnabled('intl_transfer');
            $dash_finpay_on      = isServiceEnabled('finpay') && ($dash_intl_on || $dash_vb_on);
            $dash_tuition_on     = isServiceEnabled('tuition');
            $dash_intl_air_on    = isServiceEnabled('intl_airtime');
            $dash_esim_on        = isServiceEnabled('esim');
            $dash_receive_on     = isServiceEnabled('receive_payment');
            $dash_pos_on         = isServiceEnabled('pos_request');
            $dash_has_fintech    = $dash_vb_on || $dash_finpay_on || $dash_intl_on || $dash_tuition_on || $dash_intl_air_on || $dash_esim_on || $dash_receive_on || $dash_pos_on;
            if ($dash_has_fintech):
                $dash_fintech_parts = array();
                if ($dash_vb_on) $dash_fintech_parts[] = 'virtual bank accounts';
                if ($dash_finpay_on) $dash_fintech_parts[] = 'multi-currency wallets';
                if ($dash_intl_on) $dash_fintech_parts[] = 'cross-border payouts';
                if ($dash_tuition_on) $dash_fintech_parts[] = 'worldwide tuition';
                if ($dash_intl_air_on) $dash_fintech_parts[] = 'global airtime';
                if ($dash_esim_on) $dash_fintech_parts[] = 'Travel eSIM';
                if ($dash_receive_on) $dash_fintech_parts[] = 'payment links';
                if ($dash_pos_on) $dash_fintech_parts[] = 'POS terminals';
        ?>
        <div class="db-card mb-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <div class="db-card__title mb-0">Global &amp; Fintech Services</div>
                    <p class="db-card__sub mb-0"><?php echo htmlspecialchars(ucfirst(implode(', ', $dash_fintech_parts)) . '.', ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($dash_vb_on): ?>
                        <a href="VirtualBanks.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold">
                            <i class="bi bi-bank me-1"></i>Virtual Accounts
                        </a>
                    <?php endif; ?>
                    <?php if ($dash_finpay_on): ?>
                        <a href="FinPay.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold">
                            <i class="bi bi-currency-exchange me-1"></i>FinPay Multi-Currency <span class="badge bg-success ms-1" style="font-size:.6rem;">NEW</span>
                        </a>
                    <?php endif; ?>
                    <?php if ($dash_intl_on): ?>
                        <a href="IntlTransfer.php" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold">
                            <i class="bi bi-send me-1"></i>Send Abroad <span class="badge bg-light text-primary ms-1" style="font-size:.6rem;">NEW</span>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="row g-3">
                <?php if($dash_vb_on): ?>
                <div class="col-md-6 col-xl-4">
                    <a href="VirtualBanks.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-blue mb-0"><i class="bi bi-bank2"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name">Virtual Accounts</span>
                                    <span class="badge bg-success bg-opacity-10 text-success" style="font-size:.66rem;">NGN Banks</span>
                                </div>
                                <div class="svc-sub">Copyable bank details &amp; live inflow table</div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
                <?php if($dash_finpay_on): ?>
                <div class="col-md-6 col-xl-4">
                    <a href="FinPay.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-green mb-0"><i class="bi bi-currency-exchange"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name">FinPay Multi-Currency</span>
                                    <span class="badge bg-success bg-opacity-10 text-success" style="font-size:.66rem;">NEW · GHS / USD / China</span>
                                </div>
                                <div class="svc-sub">GHS &amp; USD virtual accounts, Wire &amp; Pay to China</div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
                <?php if($dash_intl_on): ?>
                <div class="col-md-6 col-xl-4">
                    <a href="IntlTransfer.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-teal mb-0"><i class="bi bi-globe"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name">Send Money Abroad</span>
                                    <span class="badge bg-primary bg-opacity-10 text-primary" style="font-size:.66rem;">NEW · Global &amp; USDC/RLUSD</span>
                                </div>
                                <div class="svc-sub">Global transfers, stablecoins, invoices &amp; virtual accounts</div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
                <?php if($dash_tuition_on): ?>
                <div class="col-md-6 col-xl-4">
                    <a href="Tuition.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-sky mb-0"><i class="bi bi-mortarboard"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name">Pay Tuition Worldwide</span>
                                    <span class="badge bg-info bg-opacity-10 text-info" style="font-size:.66rem;">NEW · 160+ Univ</span>
                                </div>
                                <div class="svc-sub">Global university fees with ID pre-validation</div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
                <?php if($dash_intl_air_on):
                    if (!function_exists('bc_intl_airtime_service_branding') && is_file(__DIR__ . '/../func/bc-intl-airtime.php')) {
                        include_once __DIR__ . '/../func/bc-intl-airtime.php';
                    }
                    $dash_ga_brand = function_exists('bc_intl_airtime_service_branding')
                        ? bc_intl_airtime_service_branding($connection_server, (int)($get_logged_user_details['vendor_id'] ?? 0))
                        : ['title' => 'Global Airtime', 'has_giftcards' => false];
                ?>
                <div class="col-md-6 col-xl-4">
                    <a href="GlobalAirtime.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-sky mb-0"><i class="bi bi-globe2"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name"><?php echo htmlspecialchars($dash_ga_brand['title'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <span class="badge bg-primary bg-opacity-10 text-primary" style="font-size:.66rem;">NEW · 170+ Countries</span>
                                </div>
                                <div class="svc-sub"><?php echo !empty($dash_ga_brand['has_giftcards']) ? 'Cross-border airtime &amp; digital gift cards in NGN' : 'Instant cross-border mobile top-ups in NGN'; ?></div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
                <?php if($dash_esim_on): ?>
                <div class="col-md-6 col-xl-4">
                    <a href="ESIM.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-violet mb-0"><i class="bi bi-sim"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name">Travel eSIM</span>
                                    <span class="badge bg-purple bg-opacity-10 text-primary" style="font-size:.66rem;">NEW · 190+ Countries</span>
                                </div>
                                <div class="svc-sub">Instant global data plans &amp; QR activation</div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
                <?php if($dash_receive_on): ?>
                <div class="col-md-6 col-xl-4">
                    <a href="Receive.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-amber mb-0"><i class="bi bi-link-45deg"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name">Payment Links</span>
                                    <span class="badge bg-warning bg-opacity-10 text-warning" style="font-size:.66rem;">NEW · Instant</span>
                                </div>
                                <div class="svc-sub">Create shareable checkout &amp; invoice links</div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
                <?php if($dash_pos_on): ?>
                <div class="col-md-6 col-xl-4">
                    <a href="POSRequest.php" class="text-decoration-none">
                        <div class="db-feature h-100">
                            <div class="svc-ic ic-indigo mb-0"><i class="bi bi-credit-card"></i></div>
                            <div class="flex-grow-1">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <span class="svc-name">POS Terminals</span>
                                    <span class="badge bg-secondary bg-opacity-10 text-secondary" style="font-size:.66rem;">NEW · Merchant</span>
                                </div>
                                <div class="svc-sub">Request a business point-of-sale terminal</div>
                            </div>
                            <i class="bi bi-chevron-right chev"></i>
                        </div>
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <div class="row g-4">
            <!-- Services Grid -->
            <div class="col-lg-8">
                <?php
                    $wt_sub_parts = array('Fund & send');
                    if ($dash_vcard_on || $dash_gcard_on) $wt_sub_parts[] = 'cards';
                    if ($dash_crypto_on) $wt_sub_parts[] = 'crypto';
                    $wt_sub = implode(', ', $wt_sub_parts);

                    $dash_all_tiles = array();
                    if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('pay-bills')) {
                        $dash_all_tiles[] = array('href' => 'Hub.php?g=pay-bills', 'ic' => 'ic-amber', 'icon' => 'bi-lightning-charge', 'name' => 'Pay Bills', 'sub' => 'Data, airtime, cable, power & more');
                    }
                    if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('wallet-transfers')) {
                        $dash_all_tiles[] = array('href' => 'Hub.php?g=wallet-transfers', 'ic' => 'ic-blue', 'icon' => 'bi-wallet2', 'name' => 'Wallet & Transfers', 'sub' => $wt_sub);
                    }
                    if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('verify-print')) {
                        $dash_all_tiles[] = array('href' => 'Hub.php?g=verify-print', 'ic' => 'ic-purple', 'icon' => 'bi-briefcase', 'name' => 'Verify & Print', 'sub' => 'NIN slips & BVN checks');
                    }
                    if (isServiceEnabled('data_card')) {
                        $dash_all_tiles[] = array('href' => 'PrintHub.php', 'ic' => 'ic-teal', 'icon' => 'bi-printer', 'name' => 'PrintHub', 'sub' => 'Data cards & printing');
                    }
                    if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('tools-api')) {
                        $dash_all_tiles[] = array('href' => 'Hub.php?g=tools-api', 'ic' => 'ic-indigo', 'icon' => 'bi-building', 'name' => 'Tools & API', 'sub' => 'Account tools & pricing');
                    }
                    if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('history-tools')) {
                        $dash_all_tiles[] = array('href' => 'Hub.php?g=history-tools', 'ic' => 'ic-cyan', 'icon' => 'bi-clock-history', 'name' => 'History & Tools', 'sub' => 'Transactions, orders & tools');
                    }
                    if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('settings-help')) {
                        $dash_all_tiles[] = array('href' => 'Hub.php?g=settings-help', 'ic' => 'ic-slate', 'icon' => 'bi-gear', 'name' => 'Settings & Help', 'sub' => 'Account, guide & support');
                    }
                    $dash_tile_cnt = max(1, count($dash_all_tiles));
                ?>
                <?php if (!empty($dash_all_tiles)): ?>
                <div class="db-card">
                    <div class="db-card__title">All Services</div>
                    <p class="db-card__sub">Everything you can buy, pay and print — in one place.</p>
                    <div class="row row-cols-<?php echo min(2, $dash_tile_cnt); ?> row-cols-sm-<?php echo min(3, $dash_tile_cnt); ?> row-cols-lg-<?php echo min(4, $dash_tile_cnt); ?> g-3">
                        <?php foreach ($dash_all_tiles as $dtile): ?>
                        <div class="col">
                            <a href="<?php echo htmlspecialchars($dtile['href'], ENT_QUOTES, 'UTF-8'); ?>" class="svc-tile">
                                <span class="svc-ic <?php echo $dtile['ic']; ?>"><i class="bi <?php echo $dtile['icon']; ?>"></i></span>
                                <span class="svc-name"><?php echo htmlspecialchars($dtile['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="svc-sub"><?php echo htmlspecialchars($dtile['sub'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Identity Services Card -->
                <?php
                $v_id_dash = $get_logged_user_details["vendor_id"];
                $nin_dash_enabled = isServiceEnabled('nin_card', $v_id_dash);
                $bvn_dash_enabled = isServiceEnabled('bvn_verify', $v_id_dash);

                if($nin_dash_enabled || $bvn_dash_enabled): ?>
                <div class="db-card">
                    <div class="db-card__title">Identity Services</div>
                    <p class="db-card__sub">Verify and print official identity documents.</p>
                    <div class="row g-3">
                        <?php if($nin_dash_enabled): ?>
                        <div class="col-md-6">
                            <a href="NINCard.php" class="text-decoration-none">
                                <div class="db-feature">
                                    <div class="svc-ic ic-violet mb-0"><i class="bi bi-person-badge"></i></div>
                                    <div><div class="svc-name">NIN Slip</div><div class="svc-sub">Generate &amp; print NIN card</div></div>
                                    <i class="bi bi-chevron-right chev"></i>
                                </div>
                            </a>
                        </div>
                        <?php endif; ?>
                        <?php if($bvn_dash_enabled): ?>
                        <div class="col-md-6">
                            <a href="BVNVerification.php" class="text-decoration-none">
                                <div class="db-feature">
                                    <div class="svc-ic ic-blue mb-0"><i class="bi bi-shield-check"></i></div>
                                    <div><div class="svc-name">BVN Verification</div><div class="svc-sub">Secure identity check</div></div>
                                    <i class="bi bi-chevron-right chev"></i>
                                </div>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- Side Cards -->
            <div class="col-lg-4">


                <!-- VTU Coins Card -->
                <?php if(isServiceEnabled('vtu_coins')): ?>
                <a href="PointsHistory.php" class="text-decoration-none">
                    <div class="db-card" style="background: #fffbeb;">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="fw-bold text-warning mb-0">VTU Coins</h6>
                            <i class="bi bi-gem text-warning fs-4"></i>
                        </div>
                        <?php $vtu_details = get_user_vtu_details($get_logged_user_details["username"]); ?>
                        <div class="h3 fw-bold text-dark mb-1"><?php echo number_format($vtu_details['total_points']); ?></div>
                        <div class="small text-muted mb-3">
                            <?php echo ($vtu_details['streak_day'] > 0) ? "🔥 " . $vtu_details['streak_day'] . " Day Streak" : "No active streak"; ?>
                        </div>
                        <?php if ($vtu_details['is_eligible']): ?>
                            <div class="alert alert-warning py-2 small mb-0 border-0">Earn today's bonus!</div>
                        <?php else: ?>
                            <div class="small text-success fw-bold"><i class="bi bi-check2-circle me-1"></i>Bonus Claimed</div>
                        <?php endif; ?>
                        <?php
                            if (!function_exists('bc_loyalty_get_user_spend_progress') && is_file(__DIR__ . '/../func/bc-spend-milestone.php')) {
                                include_once __DIR__ . '/../func/bc-spend-milestone.php';
                            }
                            if (function_exists('bc_loyalty_get_user_spend_progress')):
                                $dash_ms = bc_loyalty_get_user_spend_progress($connection_server, (int)$get_logged_user_details["vendor_id"], (string)$get_logged_user_details["username"]);
                                if (!empty($dash_ms['enabled']) && (int)$dash_ms['reward_coins'] > 0):
                        ?>
                        <div class="mt-3 pt-2 border-top border-warning border-opacity-25">
                            <div class="d-flex justify-content-between align-items-center mb-1" style="font-size:11px;">
                                <span class="fw-bold text-danger">Spend ₦<?php echo number_format($dash_ms['target_amount']); ?> &rarr; <?php echo number_format($dash_ms['reward_coins']); ?> Coins</span>
                                <span class="fw-bold text-dark"><?php echo (int)$dash_ms['percent']; ?>%</span>
                            </div>
                            <div class="progress bg-warning bg-opacity-25" style="height:6px;border-radius:999px;">
                                <div class="progress-bar bg-danger" style="width:<?php echo (int)$dash_ms['percent']; ?>%;"></div>
                            </div>
                            <div class="d-flex justify-content-between text-muted mt-1" style="font-size:10px;">
                                <span>₦<?php echo number_format($dash_ms['current_cycle_spend'], 0); ?> spent</span>
                                <span>₦<?php echo number_format($dash_ms['remaining_amount'], 0); ?> left</span>
                            </div>
                        </div>
                        <?php endif; endif; ?>
                    </div>
                </a>
                <?php endif; ?>


                <!-- Stats Cards -->
                <?php
                    // Optimization DG6.7: 10-minute persistent cache using sas_dashboard_cache
                    $vid_stats = $get_logged_user_details["vendor_id"];
                    $uname_stats = $get_logged_user_details["username"];

                    $q_cache = mysqli_query($connection_server, "SELECT cache_value FROM sas_dashboard_cache WHERE vendor_id='$vid_stats' AND username='$uname_stats' AND cache_key='user_stats' AND expiry > NOW() LIMIT 1");

                    if ($q_cache && mysqli_num_rows($q_cache) > 0) {
                        $stats_cache = json_decode(mysqli_fetch_assoc($q_cache)['cache_value'], true);
                    } else {
                        $total_dep = 0.0;
                        $stmt_dep = mysqli_prepare($connection_server, "SELECT SUM(discounted_amount) as total FROM sas_transactions WHERE vendor_id=? AND username=? AND status=1 AND (type_alternative LIKE '%credit%' OR type_alternative LIKE '%received%' OR type_alternative LIKE '%commission%')");
                        if ($stmt_dep) {
                            mysqli_stmt_bind_param($stmt_dep, "is", $vid_stats, $uname_stats);
                            mysqli_stmt_execute($stmt_dep);
                            $res_dep = mysqli_stmt_get_result($stmt_dep);
                            $total_dep = (float)(($res_dep ? mysqli_fetch_assoc($res_dep)['total'] : 0) ?? 0);
                            mysqli_stmt_close($stmt_dep);
                        }

                        $total_spent = 0.0;
                        $stmt_spent = mysqli_prepare($connection_server, "SELECT SUM(discounted_amount) as total FROM sas_transactions WHERE vendor_id=? AND username=? AND status=1 AND (type_alternative NOT LIKE '%credit%' AND type_alternative NOT LIKE '%refund%' AND type_alternative NOT LIKE '%received%' AND type_alternative NOT LIKE '%commission%')");
                        if ($stmt_spent) {
                            mysqli_stmt_bind_param($stmt_spent, "is", $vid_stats, $uname_stats);
                            mysqli_stmt_execute($stmt_spent);
                            $res_spent = mysqli_stmt_get_result($stmt_spent);
                            $total_spent = (float)(($res_spent ? mysqli_fetch_assoc($res_spent)['total'] : 0) ?? 0);
                            mysqli_stmt_close($stmt_spent);
                        }

                        $stats_cache = ['deposit' => $total_dep, 'spent' => $total_spent];
                        $cache_val = mysqli_real_escape_string($connection_server, json_encode($stats_cache));
                        mysqli_query($connection_server, "INSERT INTO sas_dashboard_cache (vendor_id, username, cache_key, cache_value, expiry) VALUES ('$vid_stats', '$uname_stats', 'user_stats', '$cache_val', DATE_ADD(NOW(), INTERVAL 10 MINUTE)) ON DUPLICATE KEY UPDATE cache_value=VALUES(cache_value), expiry=VALUES(expiry)");
                    }
                ?>
                <div class="row g-3 mb-4">
                    <div class="col-6">
                        <div class="p-3 rounded-4 h-100 text-white" style="background: linear-gradient(135deg, #047857, #065f46);">
                            <div class="d-flex justify-content-between align-items-start"><span class="small fw-bold text-uppercase" style="letter-spacing:.08em; opacity:.85;">Total Deposit</span><i class="bi bi-arrow-down-circle-fill fs-5 opacity-75"></i></div>
                            <div class="h5 fw-bold mb-0 mt-2">₦<?php echo number_format($stats_cache['deposit'], 2); ?></div>
                            <span class="small" style="opacity:.8;">All money in</span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-3 rounded-4 h-100 text-white" style="background: linear-gradient(135deg, #0f172a, #334155);">
                            <div class="d-flex justify-content-between align-items-start"><span class="small fw-bold text-uppercase" style="letter-spacing:.08em; opacity:.85;">Total Spent</span><i class="bi bi-arrow-up-circle-fill fs-5 opacity-75"></i></div>
                            <div class="h5 fw-bold mb-0 mt-2">₦<?php echo number_format($stats_cache['spent'], 2); ?></div>
                            <span class="small" style="opacity:.8;">All money out</span>
                        </div>
                    </div>
                </div>

            </div>
        </div>
	</section>
	<div class="d-none d-md-block">
		<?php include("../func/short-trans.php"); ?>
	</div>
	<script>
		function copyAccount(accountNumber) {
			navigator.clipboard.writeText(accountNumber).then(() => {
				Swal.fire({ icon: 'success', title: 'Copied!', text: 'Account number copied: ' + accountNumber, timer: 2000, showConfirmButton: false });
			}).catch(err => { console.error('Failed to copy: ', err); });
		}
	</script>
	<script src="/asset/biometric-handler.js" defer></script>
	<script>
		// Async Virtual Account Sync with throttling (Added in Branch DG6.7)
		fetch('ajax-sync-accounts.php?source=dashboard')
			.then(response => response.json())
			.then(data => {
				console.log('Sync result:', data);
				// If any gateway returned 'success', it means new accounts were likely added
				const hasNew = ['payhub', 'paystack', 'monnify', 'payvessel'].some(gw => data[gw] && data[gw].status === 'success');
				if (hasNew) {
					setTimeout(() => { window.location.reload(); }, 2000);
				}
			})
			.catch(error => console.error('Sync error:', error));

		document.addEventListener('DOMContentLoaded', () => {
			if (!window.PublicKeyCredential || !window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable) return;
			const params = new URLSearchParams(window.location.search);
			const isOnboarding = params.get('onboarding') === '1';
			if (!isOnboarding && localStorage.getItem('biometric_prompt_dismissed')) return;

			window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()
				.then(available => {
					if (!available) return null;
					return fetch('biometric-ajax.php?action=status', { credentials: 'same-origin' }).then(r => r.json());
				})
				.then(statusData => {
					if (!statusData || statusData.status !== 'success') return;
					if (statusData.registered) {
						try { localStorage.setItem('biometric_registered', '1'); } catch (e) {}
						return;
					}
					setTimeout(() => {
						Swal.fire({
							title: 'Enable Biometric Login?',
							text: 'Sign in faster and securely next time using your fingerprint or face recognition.',
							icon: 'info',
							showCancelButton: true,
							confirmButtonText: 'Enable Now',
							cancelButtonText: 'Maybe Later',
							confirmButtonColor: '#0d6efd'
						}).then((result) => {
							if (result.isConfirmed) {
								registerBiometric();
							} else {
								try { localStorage.setItem('biometric_prompt_dismissed', '1'); } catch (e) {}
							}
						});
					}, isOnboarding ? 600 : 1500);
				})
				.catch(() => {});
		});
	</script>
	<?php
	if (!function_exists('bc_promo_resolve_active_ad') && is_file(__DIR__ . '/../func/bc-promo-ads.php')) {
		include_once __DIR__ . '/../func/bc-promo-ads.php';
	}
	if (function_exists('bc_promo_resolve_active_ad')) {
		$__dash_promo_ad = bc_promo_resolve_active_ad($connection_server, (int)$get_logged_user_details['vendor_id']);
		if ($__dash_promo_ad) {
			$__promo_login_seq = !empty($_SESSION['promo_ad_login_seq'])
				? (string)$_SESSION['promo_ad_login_seq']
				: substr(hash('sha256', (string)session_id() . ':' . (string)$get_logged_user_details['username']), 0, 12);
			echo bc_promo_ad_render_web_modal($__dash_promo_ad, $__promo_login_seq);
		}
	}
	?>
	<?php bc_app_foot(); ?>
