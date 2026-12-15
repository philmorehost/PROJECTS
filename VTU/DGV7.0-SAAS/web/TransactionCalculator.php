<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");
if (function_exists('isServiceEnabled') && !isServiceEnabled('transaction_calculator')) {
    header("Location: Dashboard.php");
    exit();
}
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Transactions Calculator | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* TransactionCalculator — modern fintech redesign layer (2026-11) */
.pk-app__wrap .p-3.border.rounded-4.bg-light{border-radius:20px!important;background:linear-gradient(145deg,#16213a,#0b1220 65%)!important;color:#e2e8f0;border-color:rgba(148,163,184,.2)!important;box-shadow:inset 0 1px 0 rgba(255,255,255,.1),0 16px 30px -16px rgba(2,6,23,.6)}
.pk-app__wrap .p-3.border.rounded-4.bg-light .text-muted{color:#94a3b8!important}
.pk-app__wrap .form-control{border-radius:14px;padding:.75rem 1rem;font-weight:600}
.pk-app__wrap .form-label.text-uppercase{letter-spacing:.07em;font-size:.72rem}
.pk-app__wrap .btn{border-radius:14px;font-weight:800}
</style>

<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "TRANSACTION CALCULATOR", "crumb" => "Home / Transaction Calculator")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row">
        <div class="col-lg-4">
            <div class="card shadow-sm border-0 p-4 mb-4">
                <h5 class="fw-bold mb-4">Filter by Date</h5>
                <form method="get" action="TransactionCalculator.php">
                    <div class="d-flex flex-wrap gap-2 mb-4 justify-content-center">
                        <?php
                        $presets = [
                            '7 DAYS' => '-7 days',
                            '2 WEEKS' => '-14 days',
                            '1 MONTH' => '-1 month',
                            '3 MONTHS' => '-3 months',
                            '6 MONTHS' => '-6 months',
                            '1 YEAR' => '-1 year'
                        ];
                        foreach($presets as $label => $offset): ?>
                            <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-3"
                                onclick="updateTransactionCalculatorCustomDate('<?php echo date('Y-m-d', strtotime($offset)); ?>', '<?php echo date('Y-m-d'); ?>');">
                                <?php echo $label; ?>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <?php
                    $search_starting_date = $_GET["starts"] ?? date("Y-m-d");
                    $search_ending_date = $_GET["ends"] ?? date("Y-m-d");
                    ?>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-uppercase">Starting Date</label>
                        <input id="starting-date" name="starts" type="date" value="<?php echo $search_starting_date; ?>" class="form-control" required />
                    </div>

                    <div class="mb-4">
                        <label class="form-label small fw-bold text-uppercase">Ending Date</label>
                        <input id="ending-date" name="ends" type="date" value="<?php echo $search_ending_date; ?>" class="form-control" required />
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg w-100 shadow-sm fw-bold">
                        CALCULATE
                    </button>
                </form>
            </div>
        </div>
      
        <div class="col-lg-8">
            <div class="card shadow-sm border-0 p-4">
                <h5 class="fw-bold mb-4">Analysis Results</h5>
                <div class="row g-3">
                    <?php
                    $vid = $get_logged_user_details["vendor_id"];
                    $uname = $get_logged_user_details["username"];
                    $starts = mysqli_real_escape_string($connection_server, $search_starting_date . " 00:00:00");
                    $ends = mysqli_real_escape_string($connection_server, $search_ending_date . " 23:59:59");

                    // Optimized Single Query using CASE WHEN and GROUP BY
                    $calc_sql = "SELECT
                        CASE
                            WHEN LOWER(type_alternative) LIKE '%airtime%' THEN 'Airtime'
                            WHEN LOWER(type_alternative) LIKE '%sme data%' THEN 'SME Data'
                            WHEN LOWER(type_alternative) LIKE '%cg data%' THEN 'Corporate Data'
                            WHEN LOWER(type_alternative) LIKE '%shared data%' THEN 'Shared Data'
                            WHEN LOWER(type_alternative) LIKE '%dd data%' THEN 'Direct Data'
                            WHEN LOWER(type_alternative) LIKE '%electric%' THEN 'Electricity'
                            WHEN LOWER(type_alternative) LIKE '%exam%' THEN 'Exam PIN'
                            WHEN LOWER(type_alternative) LIKE '%cable%' THEN 'Cable TV'
                            WHEN LOWER(type_alternative) LIKE '%sms%' THEN 'Bulk SMS'
                            WHEN LOWER(type_alternative) LIKE '%card%' THEN 'Data Card'
                            WHEN LOWER(type_alternative) LIKE '%betting%' THEN 'Betting'
                            ELSE 'Other'
                        END as product_group,
                        COUNT(*) as qty,
                        SUM(amount) as total_amount,
                        SUM(discounted_amount) as total_paid
                    FROM sas_transactions
                    WHERE vendor_id='$vid' AND username='$uname' AND status='1'
                    AND date BETWEEN '$starts' AND '$ends'
                    GROUP BY product_group";

                    $calc_query = mysqli_query($connection_server, $calc_sql);
                    $found = false;
                    while($res = mysqli_fetch_assoc($calc_query)):
                        $found = true;
                    ?>
                        <div class="col-md-6">
                            <div class="p-3 border rounded-4 bg-light h-100">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold text-primary"><?php echo $res['product_group']; ?></span>
                                    <span class="badge bg-white text-primary border rounded-pill">Qty: <?php echo $res['qty']; ?></span>
                                </div>
                                <div class="mb-1">
                                    <small class="text-muted text-uppercase fw-bold" style="font-size: 9px;">Total Value</small><br>
                                    <span class="h5 fw-bold mb-0">₦<?php echo number_format($res['total_amount'], 2); ?></span>
                                </div>
                                <div>
                                    <small class="text-muted text-uppercase fw-bold" style="font-size: 9px;">Amount Paid</small><br>
                                    <span class="fw-bold text-success">₦<?php echo number_format($res['total_paid'], 2); ?></span>
                                </div>
                            </div>
                        </div>
                    <?php endwhile;
                    if(!$found) echo '<div class="col-12 text-center py-5 text-muted">No successful transactions found for the selected period.</div>';
                    ?>
                </div>
            </div>
        </div>
      </div>
  </div>
</section>
    <script>
        function updateTransactionCalculatorCustomDate(start_date, end_date) {
            var starting_date = document.getElementById("starting-date");
            var ending_date = document.getElementById("ending-date");
            starting_date.value = start_date;
            ending_date.value = end_date;
        }
    </script>
    
	<?php bc_app_foot(); ?>
