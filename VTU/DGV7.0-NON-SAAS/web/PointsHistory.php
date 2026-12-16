<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");
require_once __DIR__ . '/../func/bc-spend-milestone.php';
bc_loyalty_evaluate_spend_milestone($connection_server, (int)$get_logged_user_details["vendor_id"], (string)$get_logged_user_details["username"]);
$spend_progress = bc_loyalty_get_user_spend_progress($connection_server, (int)$get_logged_user_details["vendor_id"], (string)$get_logged_user_details["username"]);

// Function to format the log_type for display
function formatLogType($log_type) {
    return ucwords(str_replace('_', ' ', strtolower($log_type)));
}
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Points History | " . ($get_all_site_details["site_title"]));
?>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "POINTS HISTORY", "crumb" => "Home / Points History")); ?><!-- End Page Title -->

    <section class="section dashboard">
        <?php if (!empty($spend_progress['enabled']) && $spend_progress['reward_coins'] > 0): ?>
        <div class="card border-0 shadow-sm rounded-4 mb-4 overflow-hidden" style="background:linear-gradient(135deg,#ef4444 0%,#b91c1c 100%);color:#fff;">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div>
                        <span class="badge bg-warning text-dark fw-bold mb-1">Spend &amp; Earn</span>
                        <h5 class="fw-bold mb-0">Spend ₦<?php echo number_format($spend_progress['target_amount']); ?>, Get <?php echo number_format($spend_progress['reward_coins']); ?> Coins!</h5>
                    </div>
                    <div class="text-end">
                        <div class="small opacity-75">Unlocked This Cycle</div>
                        <div class="fw-bold"><?php echo (int)$spend_progress['milestones_awarded']; ?>x (<?php echo number_format((int)$spend_progress['coins_awarded']); ?> Coins)</div>
                    </div>
                </div>
                <div class="progress bg-white bg-opacity-25 mb-2" style="height:10px;border-radius:999px;">
                    <div class="progress-bar bg-warning" role="progressbar" style="width:<?php echo (int)$spend_progress['percent']; ?>%;"></div>
                </div>
                <div class="d-flex flex-wrap justify-content-between small opacity-90">
                    <span>Spent: <strong>₦<?php echo number_format($spend_progress['current_cycle_spend'], 2); ?></strong> / ₦<?php echo number_format($spend_progress['target_amount']); ?></span>
                    <span><?php echo $spend_progress['remaining_amount'] > 0 ? ('₦' . number_format($spend_progress['remaining_amount'], 2) . ' left to unlock') : 'Goal reached!'; ?></span>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <div class="row">
            <div class="col-12">
                <div class="card border-0 shadow-sm overflow-hidden rounded-4">
                    <div class="card-header bg-white py-3 border-0">
                        <h6 class="m-0 fw-bold text-primary"><i class="bi bi-star-fill me-2"></i>Point Earned & Redeemed</h6>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                            <thead class="bg-light">
                                <tr>
                                    <th class="border-0 px-3 py-3 text-muted fw-bold">DATE</th>
                                    <th class="border-0 px-3 py-3 text-muted fw-bold">DESCRIPTION</th>
                                    <th class="border-0 px-3 py-3 text-muted fw-bold text-end">POINTS</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $username = $get_logged_user_details["username"];
                                $vendor_id = $get_logged_user_details["vendor_id"];

                                $query = "
                                    SELECT id, username, vendor_id, point_amount, log_type, date
                                    FROM sas_points_log
                                    WHERE username = ? AND vendor_id = ? AND log_type <> 'DAILY_PURCHASE_BONUS'
                                    UNION
                                    SELECT l1.id, l1.username, l1.vendor_id, l1.point_amount, l1.log_type, l1.date
                                    FROM sas_points_log l1
                                    INNER JOIN (
                                        SELECT MAX(id) as max_id
                                        FROM sas_points_log
                                        WHERE username = ? AND vendor_id = ? AND log_type = 'DAILY_PURCHASE_BONUS'
                                        GROUP BY DATE(date)
                                    ) l2 ON l1.id = l2.max_id
                                    ORDER BY date DESC";

                                $stmt = mysqli_prepare($connection_server, $query);
                                $result = false;
                                if ($stmt) {
                                    mysqli_stmt_bind_param($stmt, "sisi", $username, $vendor_id, $username, $vendor_id);
                                    mysqli_stmt_execute($stmt);
                                    $result = mysqli_stmt_get_result($stmt);
                                }

                                if ($result && mysqli_num_rows($result) > 0) {
                                    while ($row = mysqli_fetch_assoc($result)) {
                                        $points_display = ($row['point_amount'] > 0) ? '+' . number_format($row['point_amount']) : number_format($row['point_amount']);
                                        $points_class = ($row['point_amount'] > 0) ? 'text-success' : 'text-danger';
                                        $bg_class = ($row['point_amount'] > 0) ? 'bg-primary' : 'bg-danger';
                                        ?>
                                        <tr>
                                            <td class="px-3 py-3">
                                                <div class="fw-bold text-dark"><?php echo date("M j, Y", strtotime($row['date'])); ?></div>
                                                <div class="small text-muted"><?php echo date("g:i a", strtotime($row['date'])); ?></div>
                                            </td>
                                            <td class="px-3 py-3">
                                                <span class="badge bg-opacity-10 <?php echo $bg_class; ?> <?php echo $points_class; ?> rounded-pill px-3 py-2">
                                                    <?php echo formatLogType($row['log_type']); ?>
                                                </span>
                                            </td>
                                            <td class="px-3 py-3 text-end fw-bold <?php echo $points_class; ?>">
                                                <?php echo $points_display; ?>
                                            </td>
                                        </tr>
                                        <?php
                                    }
                                } else {
                                    echo "<tr><td colspan='3' class='text-center py-5 text-muted'>No points history found.</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </section>

    
	<?php bc_app_foot(); ?>
