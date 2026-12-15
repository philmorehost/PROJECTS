<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

bc_secure_session_start();
include("../func/bc-admin-config.php");
require_once __DIR__ . '/../func/bc-spend-milestone.php';

// Migration: Create table if not exists
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_loyalty_bonus_settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL UNIQUE,
    day_1_bonus INT DEFAULT 20,
    day_2_bonus INT DEFAULT 20,
    day_3_bonus INT DEFAULT 20,
    day_4_bonus INT DEFAULT 20,
    day_5_bonus INT DEFAULT 20,
    day_6_bonus INT DEFAULT 20,
    day_7_bonus INT DEFAULT 20,
    first_purchase_bonus INT DEFAULT 0
)");

// Migration: Add first_purchase_bonus column if missing
$check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_loyalty_bonus_settings` LIKE 'first_purchase_bonus'");
if ($check_col && mysqli_num_rows($check_col) == 0) {
    mysqli_query($connection_server, "ALTER TABLE sas_loyalty_bonus_settings ADD COLUMN first_purchase_bonus INT DEFAULT 0");
}

// Ensure row exists first
$vendor_id = $get_logged_admin_details["id"];
$check_exists = mysqli_query($connection_server, "SELECT id FROM sas_loyalty_bonus_settings WHERE vendor_id = '$vendor_id'");
if ($check_exists && mysqli_num_rows($check_exists) == 0) {
    mysqli_query($connection_server, "INSERT INTO sas_loyalty_bonus_settings (vendor_id) VALUES ('$vendor_id')");
}

// Handle manual "Start Fresh" reset for Spend Milestone
if (isset($_POST["reset-spend-milestone"])) {
    bc_validate_csrf();
    $new_started_at = bc_loyalty_reset_spend_milestone($connection_server, (int)$vendor_id);
    $_SESSION["product_purchase_response"] = "Spend Milestone counter started fresh from {$new_started_at}. Old purchases will not count.";
    header("Location: LoyaltySettings.php");
    exit();
}

// Handle form submission to update loyalty settings
if (isset($_POST["update-loyalty-settings"])) {
    bc_validate_csrf();
    require_once __DIR__ . '/../func/bc-referral-coins.php';
    $reward_coins = bc_referral_coin_amount($_POST['referral_reward_coins'] ?? '');
    if ($reward_coins === null) {
        $_SESSION['product_purchase_response'] = 'Referral coins must be a whole number between 0 and 9,999,999.';
        header('Location: LoyaltySettings.php'); exit;
    }
    $qualifying_mode = in_array(($_POST['referral_qualifying_mode'] ?? ''), array('intl_usd', 'ngn_vtu'), true)
        ? (string)$_POST['referral_qualifying_mode']
        : 'intl_usd';
    $qualifying_usd = bc_referral_amount($_POST['referral_qualifying_usd'] ?? '100', 1.0, 1000000000.0);
    $qualifying_ngn = bc_referral_amount($_POST['referral_qualifying_ngn'] ?? '50000', 1.0, 1000000000.0);
    if ($qualifying_usd === null || $qualifying_ngn === null) {
        $_SESSION['product_purchase_response'] = 'Enter valid positive referral qualifying volumes for USD and NGN.';
        header('Location: LoyaltySettings.php'); exit;
    }
    $conversion_rate = filter_var($_POST['conversion_rate'] ?? '', FILTER_VALIDATE_FLOAT);
    $min_conversion_threshold = filter_var($_POST['min_conversion_threshold'] ?? '', FILTER_VALIDATE_INT);
    if ($conversion_rate === false || !is_finite($conversion_rate) || $conversion_rate <= 0 || $conversion_rate > 1000000000
        || $min_conversion_threshold === false || $min_conversion_threshold < 1 || $min_conversion_threshold > 1000000000) {
        $_SESSION['product_purchase_response'] = 'Enter a positive conversion rate and minimum coin threshold.';
        header('Location: LoyaltySettings.php'); exit;
    }
    // Update daily bonus amounts in the wide table format
    $day1 = (int)$_POST["bonus_day_1"];
    $day2 = (int)$_POST["bonus_day_2"];
    $day3 = (int)$_POST["bonus_day_3"];
    $day4 = (int)$_POST["bonus_day_4"];
    $day5 = (int)$_POST["bonus_day_5"];
    $day6 = (int)$_POST["bonus_day_6"];
    $day7 = (int)$_POST["bonus_day_7"];
    $first_purchase_bonus = 0; // retired: first purchases cannot unlock referral coins

    $query_bonus = "INSERT INTO sas_loyalty_bonus_settings (vendor_id, day_1_bonus, day_2_bonus, day_3_bonus, day_4_bonus, day_5_bonus, day_6_bonus, day_7_bonus, first_purchase_bonus)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                    day_1_bonus = VALUES(day_1_bonus),
                    day_2_bonus = VALUES(day_2_bonus),
                    day_3_bonus = VALUES(day_3_bonus),
                    day_4_bonus = VALUES(day_4_bonus),
                    day_5_bonus = VALUES(day_5_bonus),
                    day_6_bonus = VALUES(day_6_bonus),
                    day_7_bonus = VALUES(day_7_bonus),
                    first_purchase_bonus = VALUES(first_purchase_bonus)";

    $stmt_bonus = mysqli_prepare($connection_server, $query_bonus);
    mysqli_stmt_bind_param($stmt_bonus, "iiiiiiiii", $vendor_id, $day1, $day2, $day3, $day4, $day5, $day6, $day7, $first_purchase_bonus);
    mysqli_stmt_execute($stmt_bonus);

    // Update conversion rate and minimum threshold in the key-value settings table
    $coins_email_threshold = (int)mysqli_real_escape_string($connection_server, $_POST["coins_email_threshold"] ?? 0);

    $spend_enabled = isset($_POST["spend_milestone_enabled"]) ? '1' : '0';
    $spend_target  = filter_var($_POST["spend_milestone_target_amount"] ?? '50000', FILTER_VALIDATE_FLOAT);
    $spend_reward  = filter_var($_POST["spend_milestone_reward_coins"] ?? '50000', FILTER_VALIDATE_INT);
    $spend_repeat  = (($_POST["spend_milestone_repeatable"] ?? '1') === '1') ? '1' : '0';
    if ($spend_target === false || !is_finite($spend_target) || $spend_target < 1 || $spend_target > 1000000000
        || $spend_reward === false || $spend_reward < 0 || $spend_reward > 1000000000) {
        $_SESSION['product_purchase_response'] = 'Enter a valid Spend Target (₦) and Reward Coins amount.';
        header('Location: LoyaltySettings.php'); exit;
    }

    $settings_to_update = [
        'points_conversion_rate' => $conversion_rate,
        'min_points_conversion' => $min_conversion_threshold,
        'coins_email_threshold' => $coins_email_threshold,
        'referral_reward_coins' => $reward_coins,
        'referral_qualifying_mode' => $qualifying_mode,
        'referral_qualifying_usd' => (string)$qualifying_usd,
        'referral_qualifying_ngn' => (string)$qualifying_ngn,
        'spend_milestone_enabled' => $spend_enabled,
        'spend_milestone_target_amount' => (string)$spend_target,
        'spend_milestone_reward_coins' => (string)$spend_reward,
        'spend_milestone_repeatable' => $spend_repeat,
    ];

    foreach ($settings_to_update as $name => $value) {
        $query_settings = "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = ?";
        $stmt_settings = mysqli_prepare($connection_server, $query_settings);
        mysqli_stmt_bind_param($stmt_settings, "isss", $vendor_id, $name, $value, $value);
        mysqli_stmt_execute($stmt_settings);
    }

    if (isset($_POST["spend_milestone_start_fresh"])) {
        bc_loyalty_reset_spend_milestone($connection_server, (int)$vendor_id);
    } else {
        bc_loyalty_get_spend_milestone_settings($connection_server, (int)$vendor_id);
    }

    $_SESSION["product_purchase_response"] = "Loyalty settings updated successfully!";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

// Fetch current loyalty settings
$stmt = mysqli_prepare($connection_server, "SELECT * FROM sas_loyalty_bonus_settings WHERE vendor_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "i", $vendor_id);
mysqli_stmt_execute($stmt);
$loyalty_settings_row = mysqli_stmt_get_result($stmt);
$loyalty_settings = mysqli_fetch_assoc($loyalty_settings_row);

// Fetch conversion rate and minimum threshold from sas_settings
require_once __DIR__ . '/../func/bc-referral-coins.php';
$stmt = mysqli_prepare($connection_server, "SELECT * FROM sas_settings WHERE vendor_id = ? AND setting_name IN ('points_conversion_rate', 'min_points_conversion', 'coins_email_threshold', 'referral_reward_coins', 'referral_qualifying_mode', 'referral_qualifying_usd', 'referral_qualifying_ngn')");
mysqli_stmt_bind_param($stmt, "i", $vendor_id);
mysqli_stmt_execute($stmt);
$settings_query = mysqli_stmt_get_result($stmt);
$settings = [];
while($row = mysqli_fetch_assoc($settings_query)){
    $settings[$row['setting_name']] = $row['setting_value'];
}
$points_conversion_rate = $settings['points_conversion_rate'] ?? 100;
$min_points_conversion = $settings['min_points_conversion'] ?? 1000;
$coins_email_threshold = $settings['coins_email_threshold'] ?? 2000;
$ref_cfg = bc_referral_coin_settings((int)$vendor_id);
$referral_reward_coins = $ref_cfg['reward_coins'];
$referral_qualifying_mode = $ref_cfg['qualifying_mode'];
$referral_qualifying_usd = $ref_cfg['qualifying_usd'];
$referral_qualifying_ngn = $ref_cfg['qualifying_ngn'];

$spend_cfg = bc_loyalty_get_spend_milestone_settings($connection_server, (int)$vendor_id);
$dt_esc = mysqli_real_escape_string($connection_server, $spend_cfg['started_at']);
$q_ms_stats = @mysqli_query($connection_server, "SELECT COUNT(*) AS unlocks, COUNT(DISTINCT username) AS users, COALESCE(SUM(coins_awarded), 0) AS coins FROM sas_spend_milestone_awards WHERE vendor_id='" . (int)$vendor_id . "' AND cycle_started_at='$dt_esc'");
$ms_stats = ($q_ms_stats && ($rm = mysqli_fetch_assoc($q_ms_stats))) ? $rm : ['unlocks' => 0, 'users' => 0, 'coins' => 0];


?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Loyalty Settings | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "Loyalty Settings", "crumb" => "Home / Loyalty Settings")); ?><!-- End Page Title -->

    <section class="section dashboard">
        <div class="row g-4">
            <div class="col-lg-8">
                <div class="card shadow-sm border-0 rounded-4 mb-4">
                    <div class="card-header bg-white py-3 border-0 d-flex align-items-center">
                        <div class="bg-primary bg-opacity-10 p-2 rounded-3 me-3"><i class="bi bi-gift text-dark-primary"></i></div>
                        <h5 class="fw-bold mb-0">Daily Streak Bonuses</h5>
                    </div>
                    <div class="card-body p-4">
                        <form method="post"><?php echo bc_csrf_field(); ?>
                            <div class="row g-3">
                                <?php for ($day = 1; $day <= 7; $day++) : ?>
                                    <div class="col-md-4 col-6">
                                        <div class="p-3 border rounded-4 text-center bg-light bg-opacity-50">
                                            <label for="bonus_day_<?php echo $day; ?>" class="form-label small fw-bold text-muted mb-2 text-uppercase">Day <?php echo $day; ?></label>
                                            <div class="input-group">
                                                <input type="number" class="form-control text-center fw-bold rounded-3" id="bonus_day_<?php echo $day; ?>" name="bonus_day_<?php echo $day; ?>" value="<?php echo $loyalty_settings['day_' . $day . '_bonus'] ?? 20; ?>" required>
                                                <span class="input-group-text bg-white border-start-0 small"><i class="bi bi-gem text-warning"></i></span>
                                            </div>
                                        </div>
                                    </div>
                                <?php endfor; ?>
                            </div>
                    </div>
                </div>

                <div class="card shadow-sm border-0 rounded-4 mb-4">
                    <div class="card-header bg-white py-3 border-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex align-items-center">
                            <div class="bg-danger bg-opacity-10 p-2 rounded-3 me-3"><i class="bi bi-trophy-fill text-danger"></i></div>
                            <div>
                                <h5 class="fw-bold mb-0">Spend &amp; Earn Milestone (Spend ₦50K, Get 50K Coins!)</h5>
                                <div class="small text-muted">Automatically credits VTU Coins when cumulative new purchases hit your spend goal.</div>
                            </div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="spend_milestone_enabled" name="spend_milestone_enabled" value="1" <?php echo $spend_cfg['enabled'] ? 'checked' : ''; ?>>
                            <label class="form-check-label small fw-bold" for="spend_milestone_enabled"><?php echo $spend_cfg['enabled'] ? 'Active' : 'Paused'; ?></label>
                        </div>
                    </div>
                    <div class="card-body p-4">
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label for="spend_milestone_target_amount" class="form-label small fw-bold text-muted text-uppercase">Spend Target (₦)</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light fw-bold">₦</span>
                                    <input type="number" step="1" min="1" max="1000000000" class="form-control fw-bold" id="spend_milestone_target_amount" name="spend_milestone_target_amount" value="<?php echo htmlspecialchars((string)(int)$spend_cfg['target_amount']); ?>" required>
                                </div>
                                <div class="form-text">Default: ₦50,000</div>
                            </div>
                            <div class="col-md-4">
                                <label for="spend_milestone_reward_coins" class="form-label small fw-bold text-muted text-uppercase">Reward Coins</label>
                                <div class="input-group">
                                    <input type="number" step="1" min="0" max="1000000000" class="form-control fw-bold" id="spend_milestone_reward_coins" name="spend_milestone_reward_coins" value="<?php echo htmlspecialchars((string)(int)$spend_cfg['reward_coins']); ?>" required>
                                    <span class="input-group-text bg-light small">Coins</span>
                                </div>
                                <div class="form-text">Default: 50,000 Coins</div>
                            </div>
                            <div class="col-md-4">
                                <label for="spend_milestone_repeatable" class="form-label small fw-bold text-muted text-uppercase">Frequency</label>
                                <select class="form-select fw-bold" id="spend_milestone_repeatable" name="spend_milestone_repeatable">
                                    <option value="1" <?php echo $spend_cfg['repeatable'] ? 'selected' : ''; ?>>Repeatable (Every Target Met)</option>
                                    <option value="0" <?php echo !$spend_cfg['repeatable'] ? 'selected' : ''; ?>>One-Time Per Campaign</option>
                                </select>
                                <div class="form-text">Awards per ₦50K tier or once</div>
                            </div>
                        </div>

                        <div class="p-3 rounded-4 border bg-light d-flex flex-wrap justify-content-between align-items-center gap-3">
                            <div>
                                <div class="small fw-bold text-dark">
                                    <i class="bi bi-clock-history text-primary me-1"></i>
                                    Fresh Counting Started: <span class="text-primary"><?php echo htmlspecialchars($spend_cfg['started_at']); ?></span>
                                </div>
                                <div class="small text-muted">
                                    Only completed purchases made <strong>after</strong> this timestamp count (old purchases are never counted).
                                </div>
                            </div>
                            <div class="form-check m-0">
                                <input class="form-check-input" type="checkbox" id="spend_milestone_start_fresh" name="spend_milestone_start_fresh" value="1">
                                <label class="form-check-label small fw-bold text-danger" for="spend_milestone_start_fresh">Start Fresh Again on Save</label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card shadow-sm border-0 rounded-4">
                    <div class="card-header bg-white py-3 border-0 d-flex align-items-center">
                        <div class="bg-info bg-opacity-10 p-2 rounded-3 me-3"><i class="bi bi-arrow-repeat text-info"></i></div>
                        <h5 class="fw-bold mb-0">Referral Program, Coin Conversion & Withdrawals</h5>
                    </div>
                    <div class="card-body p-4">
                        <div class="row g-4">
                            <div class="col-md-6">
                                <label for="conversion_rate" class="form-label small fw-bold text-muted text-uppercase">Conversion Rate</label>
                                <div class="input-group input-group-lg">
                                    <input type="number" step="any" class="form-control rounded-3" id="conversion_rate" name="conversion_rate" value="<?php echo $points_conversion_rate; ?>" required>
                                    <span class="input-group-text bg-light small">Pts/₦</span>
                                </div>
                                <p class="small text-muted mt-2">Number of points required for ₦1.00</p>
                            </div>
                            <div class="col-md-6">
                                <label for="min_conversion_threshold" class="form-label small fw-bold text-muted text-uppercase">Min. Threshold</label>
                                <input type="number" class="form-control form-control-lg rounded-3" id="min_conversion_threshold" name="min_conversion_threshold" value="<?php echo $min_points_conversion; ?>" required>
                                <p class="small text-muted mt-2">Minimum points allowed for withdrawal (coin conversion threshold). Wallet withdrawal min/max limits are set under Account Settings &rarr; Withdrawal Limits.</p>
                            </div>
                            <div class="col-md-6">
                                <label for="coins_email_threshold" class="form-label small fw-bold text-muted text-uppercase">Email Alert Threshold</label>
                                <input type="number" class="form-control form-control-lg rounded-3" id="coins_email_threshold" name="coins_email_threshold" value="<?php echo $coins_email_threshold; ?>" min="0">
                                <p class="small text-muted mt-2">When a user's coins reach this amount, they automatically receive an email guide on converting to wallet funds. Set 0 to disable.</p>
                            </div>
                            <div class="col-md-6">
                                <label for="referral_reward_coins" class="form-label small fw-bold text-muted text-uppercase">Referral Bonus (Coins for Both Parties)</label>
                                <div class="input-group input-group-lg">
                                    <span class="input-group-text bg-light small">Coins</span>
                                    <input type="number" step="1" min="0" max="9999999" class="form-control rounded-3" id="referral_reward_coins" name="referral_reward_coins" value="<?php echo htmlspecialchars((string)$referral_reward_coins); ?>" required>
                                </div>
                                <p class="small text-muted mt-2">Default: 5,000 coins credited to <strong>both</strong> the referrer and the referred friend once the qualifying threshold below is reached. Set 0 to disable rewards.</p>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted text-uppercase">Referral Qualification Mode</label>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="d-block border rounded-4 p-3 h-100 <?php echo $referral_qualifying_mode === 'intl_usd' ? 'border-primary bg-primary bg-opacity-10' : 'bg-light bg-opacity-50'; ?>" style="cursor:pointer;">
                                            <div class="form-check">
                                                <input class="form-check-input" type="radio" name="referral_qualifying_mode" id="mode_intl_usd" value="intl_usd" <?php echo $referral_qualifying_mode === 'intl_usd' ? 'checked' : ''; ?>>
                                                <span class="form-check-label fw-bold text-dark">Option 1: Crypto &amp; International Transfers (USD)</span>
                                            </div>
                                            <div class="small text-muted mt-2 mb-3">Referred user completes cumulative verified Crypto or International money transfer settlements across multiple transactions.</div>
                                            <label for="referral_qualifying_usd" class="form-label small fw-bold text-muted text-uppercase mb-1">Qualifying USD Volume</label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-white fw-bold">$</span>
                                                <input type="number" step="0.01" min="1" max="1000000000" class="form-control fw-bold" id="referral_qualifying_usd" name="referral_qualifying_usd" value="<?php echo htmlspecialchars((string)$referral_qualifying_usd); ?>" required>
                                            </div>
                                            <div class="form-text">Default: $100 across multiple transactions</div>
                                        </label>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="d-block border rounded-4 p-3 h-100 <?php echo $referral_qualifying_mode === 'ngn_vtu' ? 'border-primary bg-primary bg-opacity-10' : 'bg-light bg-opacity-50'; ?>" style="cursor:pointer;">
                                            <div class="form-check">
                                                <input class="form-check-input" type="radio" name="referral_qualifying_mode" id="mode_ngn_vtu" value="ngn_vtu" <?php echo $referral_qualifying_mode === 'ngn_vtu' ? 'checked' : ''; ?>>
                                                <span class="form-check-label fw-bold text-dark">Option 2: NGN Wallet VTU Transactions (₦)</span>
                                            </div>
                                            <div class="small text-muted mt-2 mb-3">Recommended for vendors without international transfer services. Referred user completes cumulative verified NGN VTU wallet purchases across multiple transactions.</div>
                                            <label for="referral_qualifying_ngn" class="form-label small fw-bold text-muted text-uppercase mb-1">Qualifying NGN Volume</label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-white fw-bold">₦</span>
                                                <input type="number" step="1" min="1" max="1000000000" class="form-control fw-bold" id="referral_qualifying_ngn" name="referral_qualifying_ngn" value="<?php echo htmlspecialchars((string)(int)round($referral_qualifying_ngn)); ?>" required>
                                            </div>
                                            <div class="form-text">Default: ₦50,000 across multiple VTU transactions</div>
                                        </label>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12">
                                <hr class="my-2 opacity-25">
                            </div>
                            <div class="col-12"><div class="alert alert-info mb-0">Only completed, verified transactions/settlements count. Funding, quotes, pending, failed, and reversed/refunded transactions are excluded. Locked rewards cannot be converted or withdrawn. <a href="ReferralSettlements.php">Review international qualifying settlements</a>.</div></div>
                        </div>
                        <div class="mt-4">
                            <button name="update-loyalty-settings" type="submit" class="btn btn-primary btn-lg px-5 rounded-pill fw-bold shadow-sm">
                                <i class="bi bi-check2-circle me-2"></i> Save Reward Settings
                            </button>
                        </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card shadow-sm border-0 rounded-4 bg-dark text-white p-4" style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%) !important; color: #f8fafc !important;">
                    <h6 class="fw-bold mb-3" style="color: #ffffff !important;"><i class="bi bi-info-circle me-2 text-info"></i> Loyalty System Info</h6>
                    <p class="small mb-4" style="color: #cbd5e1 !important;">Loyalty points (VTU Coins) incentivize daily engagement and word-of-mouth marketing. Users earn daily streak bonuses and referral bonuses credited to both the referrer and referred friend upon qualification.</p>
                    <div class="p-3 rounded-4 mb-3" style="background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.14); color: #f8fafc !important;">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="small" style="color: #cbd5e1 !important;">Current Rate</span>
                            <span class="fw-bold small" style="color: #ffffff !important;"><?php echo htmlspecialchars((string)$points_conversion_rate); ?> Coins = ₦1.00</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="small" style="color: #cbd5e1 !important;">Min. Conversion</span>
                            <span class="fw-bold small" style="color: #ffffff !important;"><?php echo number_format((int)$min_points_conversion); ?> Coins</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="small" style="color: #cbd5e1 !important;">Email Alert Threshold</span>
                            <span class="fw-bold small" style="color: #ffffff !important;"><?php echo (int)$coins_email_threshold > 0 ? number_format((int)$coins_email_threshold) . ' Coins' : 'Disabled'; ?></span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="small" style="color: #cbd5e1 !important;">Referral Bonus (Each)</span>
                            <span class="fw-bold small" style="color: #38bdf8 !important;"><?php echo number_format((int)$referral_reward_coins); ?> Coins</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="small" style="color: #cbd5e1 !important;">Referral Target</span>
                            <span class="fw-bold small" style="color: #ffffff !important;"><?php echo $referral_qualifying_mode === 'ngn_vtu' ? ('₦' . number_format((float)$referral_qualifying_ngn) . ' VTU') : ('$' . number_format((float)$referral_qualifying_usd, 2) . ' Intl/Crypto'); ?></span>
                        </div>
                        <div class="d-flex justify-content-between mb-2">
                            <span class="small" style="color: #cbd5e1 !important;">Spend &amp; Earn Goal</span>
                            <span class="fw-bold small" style="color: #fbbf24 !important;">₦<?php echo number_format($spend_cfg['target_amount']); ?> &rarr; <?php echo number_format($spend_cfg['reward_coins']); ?> Coins</span>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="small" style="color: #cbd5e1 !important;">Cycle Unlocks</span>
                            <span class="fw-bold small" style="color: #ffffff !important;"><?php echo (int)$ms_stats['unlocks']; ?> (<?php echo number_format((int)$ms_stats['coins']); ?> Coins)</span>
                        </div>
                    </div>
                    <a href="LoyaltyOverview.php" class="btn btn-primary btn-sm w-100 rounded-pill fw-bold mb-2">
                        <i class="bi bi-graph-up-arrow me-1"></i>View User Spending &amp; Coins
                    </a>
                    <form method="post" onsubmit="return confirm('Reset all user spend milestone progress to ₦0 starting right now?');">
                        <?php echo bc_csrf_field(); ?>
                        <button type="submit" name="reset-spend-milestone" class="btn btn-outline-warning btn-sm w-100 rounded-pill fw-bold">
                            <i class="bi bi-arrow-counterclockwise me-1"></i>Start Fresh Counter Now
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </section>

    


<?php bc_adm_foot(array("area" => "admin")); ?>
