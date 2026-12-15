<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

bc_secure_session_start();
include("../func/bc-admin-config.php");
require_once __DIR__ . '/../func/bc-spend-milestone.php';

$vendor_id = (int)($get_logged_admin_details["id"] ?? 0);
$esc = static function ($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

$selected_user = trim((string)($_GET['user'] ?? ''));
$user_flow = null;
if ($selected_user !== '') {
    $user_flow = bc_loyalty_admin_get_user_flow($connection_server, $vendor_id, $selected_user, 150, 150);
}

$search_q = trim((string)($_GET['q'] ?? ''));
$sort = trim((string)($_GET['sort'] ?? 'campaign_spend'));
$allowed_sorts = ['campaign_spend', 'coins_earned', 'net_coins', 'milestones', 'username'];
if (!in_array($sort, $allowed_sorts, true)) {
    $sort = 'campaign_spend';
}
$page_num = max(1, (int)($_GET['page'] ?? 1));

$summary = bc_loyalty_admin_get_summary($connection_server, $vendor_id);
$cfg = $summary['cfg'];
$list = ($user_flow === null) ? bc_loyalty_admin_list_users($connection_server, $vendor_id, $search_q, $sort, $page_num, 25) : null;

$coin_label = static function (string $type): array {
    switch ($type) {
        case 'SPEND_MILESTONE_BONUS': return ['Spend & Earn Milestone', 'bg-danger bg-opacity-10 text-danger'];
        case 'DAILY_PURCHASE_BONUS':  return ['Daily Purchase Bonus', 'bg-primary bg-opacity-10 text-primary'];
        case 'REFERRAL_BONUS':        return ['Referral Bonus', 'bg-success bg-opacity-10 text-success'];
        case 'REFERRAL_UNLOCK':       return ['Referral Unlock', 'bg-success bg-opacity-10 text-success'];
        case 'REFERRAL_REVERSAL':     return ['Referral Reversal', 'bg-warning bg-opacity-10 text-dark'];
        case 'CONVERSION_DEBIT':      return ['Coin Conversion Debit', 'bg-secondary bg-opacity-10 text-secondary'];
        default:                      return [$type !== '' ? $type : 'Reward', 'bg-info bg-opacity-10 text-info'];
    }
};

include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("User Spending & Coins | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
bc_adm_sidebar(array("area" => "admin"));
bc_adm_topbar(array(
    "area"  => "admin",
    "title" => $user_flow ? "User Flow: " . strtoupper($user_flow['user']['username']) : "User Spending & Coins",
    "crumb" => $user_flow ? "Home / Loyalty / " . $user_flow['user']['username'] : "Home / Loyalty / User Spending & Coins"
));
?>

<section class="section dashboard">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h5 class="fw-bold mb-1">
                <?php if ($user_flow): ?>
                    <i class="bi bi-person-lines-fill text-primary me-2"></i>Spending Flow &amp; VTU Coins — @<?php echo $esc($user_flow['user']['username']); ?>
                <?php else: ?>
                    <i class="bi bi-graph-up-arrow text-primary me-2"></i>User Spending Flow &amp; VTU Coins Earned
                <?php endif; ?>
            </h5>
            <div class="small text-muted">
                Active Spend &amp; Earn rule: Spend <strong>₦<?php echo number_format((float)$cfg['target_amount']); ?></strong> &rarr;
                Earn <strong><?php echo number_format((int)$cfg['reward_coins']); ?> Coins</strong>
                (counting from <strong><?php echo $esc($cfg['started_at']); ?></strong>)
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($user_flow): ?>
                <a href="LoyaltyOverview.php" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i>All Users
                </a>
                <a href="UserEdit.php?userID=<?php echo (int)$user_flow['user']['id']; ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-person-gear me-1"></i>Manage User
                </a>
            <?php endif; ?>
            <a href="LoyaltySettings.php" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                <i class="bi bi-sliders me-1"></i>Loyalty Settings
            </a>
            <a href="CoinConversions.php" class="btn btn-outline-dark btn-sm rounded-pill px-3">
                <i class="bi bi-arrow-repeat me-1"></i>Coin Conversions
            </a>
        </div>
    </div>

    <?php if ($selected_user !== '' && $user_flow === null): ?>
        <div class="alert alert-warning rounded-4 border-0 shadow-sm mb-4">
            User <strong><?php echo $esc($selected_user); ?></strong> was not found under your platform.
            <a href="LoyaltyOverview.php" class="alert-link ms-2">Return to overview</a>
        </div>
    <?php endif; ?>

    <?php if ($user_flow): ?>
        <?php
            $u = $user_flow['user'];
            $pr = $user_flow['progress'];
            $cb = $user_flow['coin_breakdown'];
        ?>
        <div class="row g-3 mb-4">
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">Campaign Spend</div>
                        <div class="fs-4 fw-bold text-primary mt-1">₦<?php echo number_format((float)$pr['total_spend'], 2); ?></div>
                        <div class="small text-muted"><?php echo (int)$user_flow['total_qualifying_tx']; ?> qualifying purchase(s)</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">All-Time Spend</div>
                        <div class="fs-4 fw-bold text-dark mt-1">₦<?php echo number_format((float)$user_flow['all_time_spend'], 2); ?></div>
                        <div class="small text-muted">Wallet: ₦<?php echo number_format((float)$u['balance'], 2); ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">Available Coins</div>
                        <div class="fs-4 fw-bold text-success mt-1"><?php echo number_format((int)$cb['available_coins']); ?></div>
                        <div class="small text-muted">Pending conv: <?php echo number_format((int)$cb['pending_coins']); ?></div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">Total Coins Earned</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?php echo number_format((int)$cb['total_earned']); ?></div>
                        <div class="small text-muted">Converted: <?php echo number_format((int)$cb['converted_coins']); ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div>
                        <span class="badge bg-danger bg-opacity-10 text-danger rounded-pill px-3 py-1 fw-bold me-2">Spend &amp; Earn Progress</span>
                        <span class="fw-bold">
                            ₦<?php echo number_format((float)$pr['current_cycle_spend'], 2); ?> / ₦<?php echo number_format((float)$pr['target_amount']); ?>
                        </span>
                    </div>
                    <div class="small fw-bold text-muted">
                        <?php echo (int)$pr['percent']; ?>% &bull;
                        ₦<?php echo number_format((float)$pr['remaining_amount'], 2); ?> to next <?php echo number_format((int)$pr['reward_coins']); ?> Coins &bull;
                        <span class="text-success"><?php echo (int)$pr['milestones_awarded']; ?> milestone(s) unlocked</span>
                    </div>
                </div>
                <div class="progress rounded-pill mb-3" style="height: 12px;">
                    <div class="progress-bar bg-gradient bg-primary" role="progressbar" style="width: <?php echo (int)$pr['percent']; ?>%;" aria-valuenow="<?php echo (int)$pr['percent']; ?>" aria-valuemin="0" aria-valuemax="100"></div>
                </div>
                <div class="d-flex flex-wrap gap-3 small">
                    <span><i class="bi bi-trophy-fill text-danger me-1"></i>Spend Bonus: <strong><?php echo number_format((int)$cb['spend_bonus_coins']); ?> Coins</strong></span>
                    <span><i class="bi bi-calendar-check-fill text-primary me-1"></i>Daily Bonus: <strong><?php echo number_format((int)$cb['daily_bonus_coins']); ?> Coins</strong></span>
                    <span><i class="bi bi-people-fill text-success me-1"></i>Referral Bonus: <strong><?php echo number_format((int)$cb['referral_coins']); ?> Coins</strong></span>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0"><i class="bi bi-activity text-primary me-2"></i>Qualifying Spending Flow (Since <?php echo $esc($pr['started_at']); ?>)</h6>
                        <span class="badge bg-light text-dark border rounded-pill"><?php echo count($user_flow['spend_transactions']); ?> shown</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 small">
                                <thead class="bg-light">
                                    <tr>
                                        <th class="ps-3">Date</th>
                                        <th>Service / Ref</th>
                                        <th>Spent</th>
                                        <th class="pe-3">Cumulative Flow</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($user_flow['spend_transactions'])): ?>
                                        <tr><td colspan="4" class="text-center text-muted py-4">No qualifying purchases recorded since <?php echo $esc($pr['started_at']); ?>.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($user_flow['spend_transactions'] as $tx): ?>
                                            <tr>
                                                <td class="ps-3 text-muted text-nowrap"><?php echo $esc(date('M d, H:i', strtotime((string)$tx['date']))); ?></td>
                                                <td>
                                                    <div class="fw-bold text-dark"><?php echo $esc($tx['type_alternative'] ?: $tx['product_unique_id']); ?></div>
                                                    <div class="text-muted"><code><?php echo $esc($tx['reference']); ?></code> &middot; <?php echo $esc($tx['product_unique_id']); ?></div>
                                                </td>
                                                <td class="fw-bold text-primary text-nowrap">₦<?php echo number_format((float)$tx['discounted_amount'], 2); ?></td>
                                                <td class="pe-3 text-nowrap">
                                                    <span class="fw-bold">₦<?php echo number_format((float)$tx['running_spend'], 2); ?></span>
                                                    <?php if ((int)$tx['milestones_unlocked_here'] > 0): ?>
                                                        <span class="badge bg-success ms-1">Milestone &times;<?php echo (int)$tx['milestones_unlocked_here']; ?></span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0"><i class="bi bi-gem text-warning me-2"></i>Coins Earned &amp; Ledger</h6>
                        <span class="badge bg-light text-dark border rounded-pill"><?php echo count($user_flow['points_log']); ?> entries</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive" style="max-height: 400px;">
                            <table class="table table-hover align-middle mb-0 small">
                                <thead class="bg-light">
                                    <tr>
                                        <th class="ps-3">Date</th>
                                        <th>Source</th>
                                        <th class="pe-3 text-end">Coins</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($user_flow['points_log'])): ?>
                                        <tr><td colspan="3" class="text-center text-muted py-4">No coin entries found for this user.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($user_flow['points_log'] as $pl): ?>
                                            <?php
                                                $amt = (int)$pl['point_amount'];
                                                [$lbl, $cls] = $coin_label((string)$pl['log_type']);
                                            ?>
                                            <tr>
                                                <td class="ps-3 text-muted text-nowrap"><?php echo $esc(date('M d, H:i', strtotime((string)$pl['date']))); ?></td>
                                                <td><span class="badge <?php echo $cls; ?> rounded-pill"><?php echo $esc($lbl); ?></span></td>
                                                <td class="pe-3 text-end fw-bold <?php echo $amt >= 0 ? 'text-success' : 'text-danger'; ?>">
                                                    <?php echo ($amt >= 0 ? '+' : '') . number_format($amt); ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <?php if (!empty($user_flow['milestone_awards']) || !empty($user_flow['conversions'])): ?>
                    <div class="card border-0 shadow-sm rounded-4">
                        <div class="card-header bg-white py-3 border-0">
                            <h6 class="fw-bold mb-0"><i class="bi bi-award text-danger me-2"></i>Milestone Unlocks &amp; Conversions</h6>
                        </div>
                        <div class="card-body p-3 small">
                            <?php if (!empty($user_flow['milestone_awards'])): ?>
                                <div class="fw-bold text-muted text-uppercase mb-2">Milestone Awards</div>
                                <ul class="list-group list-group-flush mb-3">
                                    <?php foreach ($user_flow['milestone_awards'] as $ma): ?>
                                        <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
                                            <div>
                                                <div class="fw-bold">Tier #<?php echo (int)$ma['milestone_index']; ?> (₦<?php echo number_format((float)$ma['spend_amount']); ?>)</div>
                                                <div class="text-muted"><?php echo $esc(date('M d, Y H:i', strtotime((string)$ma['created_at']))); ?></div>
                                            </div>
                                            <span class="badge bg-success rounded-pill">+<?php echo number_format((int)$ma['coins_awarded']); ?> Coins</span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>

                            <?php if (!empty($user_flow['conversions'])): ?>
                                <div class="fw-bold text-muted text-uppercase mb-2">Coin Conversions</div>
                                <ul class="list-group list-group-flush">
                                    <?php foreach ($user_flow['conversions'] as $cv): ?>
                                        <?php $sbadge = $cv['status'] === 'approved' ? 'bg-success' : ($cv['status'] === 'pending' ? 'bg-warning text-dark' : 'bg-danger'); ?>
                                        <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
                                            <div>
                                                <div class="fw-bold"><?php echo number_format((int)$cv['points']); ?> Coins &rarr; ₦<?php echo number_format((float)$cv['amount'], 2); ?></div>
                                                <div class="text-muted"><?php echo $esc(date('M d, Y H:i', strtotime((string)$cv['request_date']))); ?></div>
                                            </div>
                                            <span class="badge <?php echo $sbadge; ?> rounded-pill"><?php echo $esc(ucfirst((string)$cv['status'])); ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    <?php else: ?>
        <div class="row g-3 mb-4">
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">Campaign Spend</div>
                        <div class="fs-4 fw-bold text-primary mt-1">₦<?php echo number_format((float)$summary['total_campaign_spend'], 2); ?></div>
                        <div class="small text-muted"><?php echo number_format((int)$summary['active_spenders']); ?> active spender(s)</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">Total Coins Earned</div>
                        <div class="fs-4 fw-bold text-warning mt-1"><?php echo number_format((int)$summary['total_coins_earned']); ?></div>
                        <div class="small text-muted">
                            Spend: <?php echo number_format((int)$summary['spend_bonus_coins']); ?> &middot;
                            Daily: <?php echo number_format((int)$summary['daily_bonus_coins']); ?> &middot;
                            Ref: <?php echo number_format((int)$summary['referral_bonus_coins']); ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">Cycle Milestones</div>
                        <div class="fs-4 fw-bold text-success mt-1"><?php echo number_format((int)$summary['milestones_unlocked_cycle']); ?></div>
                        <div class="small text-muted"><?php echo number_format((int)$summary['milestone_coins_cycle']); ?> Coins awarded</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-xl-3">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <div class="small text-muted fw-bold text-uppercase">Coins Redeemed</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?php echo number_format((int)$summary['coins_converted']); ?></div>
                        <div class="small text-muted">Pending: <?php echo number_format((int)$summary['coins_pending_conversion']); ?> &middot; All-time spend: ₦<?php echo number_format((float)$summary['total_all_time_spend']); ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
            <div class="card-header bg-white py-3 border-0">
                <form method="get" action="LoyaltyOverview.php" class="row g-2 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label small fw-bold text-muted text-uppercase mb-1">Search User</label>
                        <input type="text" name="q" value="<?php echo $esc($search_q); ?>" class="form-control form-control-sm" placeholder="Username, email, name, or phone...">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-muted text-uppercase mb-1">Sort By</label>
                        <select name="sort" class="form-select form-select-sm">
                            <option value="campaign_spend" <?php echo $sort === 'campaign_spend' ? 'selected' : ''; ?>>Campaign Spend (High &rarr; Low)</option>
                            <option value="coins_earned" <?php echo $sort === 'coins_earned' ? 'selected' : ''; ?>>Total Coins Earned (High &rarr; Low)</option>
                            <option value="net_coins" <?php echo $sort === 'net_coins' ? 'selected' : ''; ?>>Available Coins (High &rarr; Low)</option>
                            <option value="milestones" <?php echo $sort === 'milestones' ? 'selected' : ''; ?>>Milestones Unlocked (High &rarr; Low)</option>
                            <option value="username" <?php echo $sort === 'username' ? 'selected' : ''; ?>>Username (A &rarr; Z)</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm flex-grow-1 fw-bold">Apply</button>
                        <?php if ($search_q !== '' || $sort !== 'campaign_spend'): ?>
                            <a href="LoyaltyOverview.php" class="btn btn-outline-secondary btn-sm">Reset</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">User</th>
                                <th>Campaign Spend</th>
                                <th style="min-width: 190px;">Spend &amp; Earn Flow</th>
                                <th>Coins Earned</th>
                                <th>Available / Redeemed</th>
                                <th class="pe-3 text-end">Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($list['rows'])): ?>
                                <tr><td colspan="6" class="text-center text-muted py-5">No matching users found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($list['rows'] as $row): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-bold text-dark">@<?php echo $esc($row['username']); ?></div>
                                            <div class="text-muted"><?php echo $esc($row['fullname'] !== '' ? $row['fullname'] : $row['email']); ?></div>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-primary">₦<?php echo number_format((float)$row['campaign_spend'], 2); ?></div>
                                            <div class="text-muted">
                                                <?php echo (int)$row['campaign_tx_count']; ?> tx &middot; All-time: ₦<?php echo number_format((float)$row['all_time_spend']); ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="d-flex justify-content-between mb-1">
                                                <span>₦<?php echo number_format((float)$row['current_cycle_spend']); ?> / ₦<?php echo number_format((float)$cfg['target_amount']); ?></span>
                                                <span class="fw-bold"><?php echo (int)$row['percent']; ?>%</span>
                                            </div>
                                            <div class="progress rounded-pill mb-1" style="height: 7px;">
                                                <div class="progress-bar bg-primary" role="progressbar" style="width: <?php echo (int)$row['percent']; ?>%;"></div>
                                            </div>
                                            <div class="text-muted">
                                                <?php echo (int)$row['milestones_awarded']; ?> unlocked
                                                <?php if ($row['milestone_coins_cycle'] > 0): ?>
                                                    <span class="text-success fw-bold">(+<?php echo number_format((int)$row['milestone_coins_cycle']); ?>)</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-dark"><?php echo number_format((int)$row['total_coins_earned']); ?> Coins</div>
                                            <div class="text-muted">
                                                Spend: <?php echo number_format((int)$row['spend_coins_earned']); ?> &middot;
                                                Daily: <?php echo number_format((int)$row['daily_coins_earned']); ?> &middot;
                                                Ref: <?php echo number_format((int)$row['referral_coins_earned']); ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-success"><?php echo number_format((int)$row['available_coins']); ?> Avail.</div>
                                            <div class="text-muted">
                                                Converted: <?php echo number_format((int)$row['approved_coins']); ?>
                                                <?php if ($row['pending_coins'] > 0): ?>
                                                    &middot; <span class="text-warning fw-bold">Pend: <?php echo number_format((int)$row['pending_coins']); ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="pe-3 text-end">
                                            <a href="LoyaltyOverview.php?user=<?php echo urlencode($row['username']); ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                                                View Flow
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer bg-white py-3 border-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="small text-muted">
                    Showing page <?php echo (int)$list['page']; ?> of <?php echo (int)$list['pages']; ?> (<?php echo number_format((int)$list['total']); ?> user(s))
                </span>
                <?php if ($list['pages'] > 1): ?>
                    <div class="btn-group">
                        <?php if ($list['page'] > 1): ?>
                            <a href="LoyaltyOverview.php?q=<?php echo urlencode($search_q); ?>&sort=<?php echo urlencode($sort); ?>&page=<?php echo ($list['page'] - 1); ?>" class="btn btn-outline-primary btn-sm px-3">Prev</a>
                        <?php endif; ?>
                        <?php if ($list['page'] < $list['pages']): ?>
                            <a href="LoyaltyOverview.php?q=<?php echo urlencode($search_q); ?>&sort=<?php echo urlencode($sort); ?>&page=<?php echo ($list['page'] + 1); ?>" class="btn btn-outline-primary btn-sm px-3">Next</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</section>

<?php bc_adm_foot(array("area" => "admin")); ?>
