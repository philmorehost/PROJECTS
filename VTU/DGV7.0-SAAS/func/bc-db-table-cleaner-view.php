<?php
// Only the authenticated owner wrapper (bc-spadmin for SAAS, bc-admin for NON-SAAS) may include this view.
if (
    !defined('BC_DB_TABLE_CLEANER_OWNER') ||
    BC_DB_TABLE_CLEANER_OWNER !== true ||
    empty($cleaner_actor['id']) ||
    !in_array(($cleaner_role ?? ''), array('spadmin', 'admin'), true)
) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/bc-stepup.php';
require_once __DIR__ . '/bc-db-table-cleaner.php';
require_once __DIR__ . '/bc-plate-admin.php';

header('Cache-Control: no-store');

$area = ($cleaner_role === 'spadmin') ? 'spadmin' : 'admin';
$actor_id = (int)$cleaner_actor['id'];
$audit_vendor_id = ($cleaner_role === 'spadmin') ? 0 : $actor_id;
$session_key = 'db_table_cleaner_' . $cleaner_role . '_' . $actor_id;
$context = 'db_table_cleaner';

$notice = '';
$error = '';
$plan = null;
$last_results = array();

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        bc_validate_csrf();

        if (
            function_exists('bc_is_demo_mode') &&
            bc_is_demo_mode($connection_server) &&
            (!function_exists('bc_demo_edits_allowed') || !bc_demo_edits_allowed($connection_server))
        ) {
            throw new RuntimeException('Demo Mode is ON — database table cleanup is locked until Production Mode or the Demo security lock key is unlocked.');
        }

        if (isset($_POST['send_code'])) {
            $err = bc_stepup_send_email_otp(
                $audit_vendor_id,
                (string)$cleaner_actor['email'],
                (string)$cleaner_actor['email'],
                $context,
                'Database Table Cleaner'
            );
            if ($err !== '') {
                throw new RuntimeException($err);
            }
            $notice = 'Verification code sent to your owner email. If you use Google Authenticator, enter your current 6-digit authenticator code instead.';
        } elseif (isset($_POST['execute_cleanup'])) {
            $preview = $_SESSION[$session_key] ?? array();
            unset($_SESSION[$session_key]); // Single-use preview token per execution attempt.

            if (empty($preview['hash']) || (int)($preview['expires'] ?? 0) < time()) {
                throw new RuntimeException('Preview expired. Please review the refreshed table scan before executing.');
            }

            $posted_hash = (string)($_POST['plan_hash'] ?? '');
            if ($posted_hash === '' || !hash_equals((string)$preview['hash'], $posted_hash)) {
                throw new RuntimeException('Preview hash mismatch. Refresh the page and try again.');
            }

            $selected_tables = isset($_POST['tables']) && is_array($_POST['tables']) ? $_POST['tables'] : array();
            $action = (string)($_POST['cleanup_action'] ?? 'archive');

            if (empty($selected_tables)) {
                throw new RuntimeException('Select at least one redundant table to clean.');
            }
            if (empty($_POST['backup_confirmed']) || (string)($_POST['confirmation'] ?? '') !== 'CLEAN REDUNDANT TABLES') {
                throw new RuntimeException('Confirm that a recent database backup exists and type CLEAN REDUNDANT TABLES exactly.');
            }

            // Whitelist step-up factors; never forward client bypass flags.
            $factors = array(
                'pin' => (string)($_POST['pin'] ?? ''),
                'otp_code' => (string)($_POST['factor'] ?? ''),
                'totp_code' => (string)($_POST['factor'] ?? ''),
            );
            $verifier = ($cleaner_role === 'spadmin') ? 'bc_stepup_spadmin_verify' : 'bc_stepup_admin_verify';
            $err = $verifier($cleaner_actor, $factors, $context);
            if ($err !== '') {
                throw new RuntimeException($err);
            }

            $result = bc_db_cleaner_execute(
                $connection_server,
                dirname(__DIR__),
                $selected_tables,
                $action,
                (string)$preview['hash']
            );
            $last_results = $result['completed'];

            if (function_exists('bc_sec_audit')) {
                $audit_action = ($action === 'archive') ? 'database_tables_archived' : 'database_tables_dropped';
                bc_sec_audit(
                    $audit_vendor_id,
                    $cleaner_role,
                    (string)$cleaner_actor['email'],
                    $audit_action,
                    $result['plan_hash'],
                    json_encode($result['completed'])
                );
            }

            $count = count($result['completed']);
            $verb = ($action === 'archive') ? 'archived with a _deprecated_ prefix' : 'permanently dropped';
            $notice = "Database table cleanup completed: {$count} redundant table(s) {$verb}.";
        } else {
            throw new RuntimeException('Unknown action requested.');
        }
    }

    $plan = bc_db_cleaner_plan($connection_server, dirname(__DIR__));
    $_SESSION[$session_key] = array(
        'hash' => $plan['hash'],
        'expires' => time() + 600,
    );
} catch (Throwable $e) {
    $error = $e->getMessage();
    if ($plan === null && isset($connection_server) && $connection_server) {
        try {
            $plan = bc_db_cleaner_plan($connection_server, dirname(__DIR__));
            $_SESSION[$session_key] = array(
                'hash' => $plan['hash'],
                'expires' => time() + 600,
            );
        } catch (Throwable $ignored) {
            $plan = null;
        }
    }
}

function bc_db_cleaner_html($val) {
    return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
}

bc_adm_head('Database Table Cleaner', array('area' => $area));
?>
<style>
    .cleaner-hero {
        background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
        color: #fff;
        border-radius: 1.25rem;
        padding: 1.75rem 2rem;
    }
    .cleaner-stat {
        border-radius: 1rem;
        border: 1px solid #e2e8f0;
        background: #fff;
        padding: 1rem 1.25rem;
    }
    .cleaner-badge-archaic { background: #fee2e2; color: #991b1b; }
    .cleaner-badge-archived { background: #fef3c7; color: #92400e; }
    .cleaner-badge-orphan { background: #ffedd5; color: #9a3412; }
    .cleaner-badge-unreferenced { background: #e0f2fe; color: #075985; }
</style>
<?php bc_adm_sidebar(array('area' => $area)); ?>
<?php bc_adm_topbar(array(
    'area' => $area,
    'title' => 'DATABASE TABLE CLEANER',
    'crumb' => 'Account Settings / Developer Tools / Database Table Cleaner',
)); ?>

<section class="section">
    <div class="cleaner-hero shadow-sm mb-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div>
            <h4 class="fw-bold mb-1"><i class="bi bi-database-x me-2"></i>Dedicated Database Table Cleaner</h4>
            <p class="small opacity-75 mb-0">
                Inspects live database tables against all <?php echo $plan ? (int)$plan['scanned_files'] : 0; ?> PHP &amp; SQL files.
                Core transactional, balance, user, vendor, and audit tables are strictly locked and excluded.
            </p>
        </div>
        <a href="AccountSettings.php#tab-developer" class="btn btn-light btn-sm rounded-pill fw-bold px-3">
            <i class="bi bi-arrow-left me-1"></i> Back to Developer Tools
        </a>
    </div>

    <div class="alert alert-warning border-0 rounded-4 shadow-sm mb-4 small">
        <i class="bi bi-shield-exclamation me-2"></i>
        <strong>Safety First:</strong> Always verify a recent database backup before removing tables.
        <strong>Archive Safely</strong> renames selected tables with a <code>_deprecated_YYYYMMDD_</code> prefix so they can be restored if needed;
        <strong>Permanent Drop</strong> removes selected tables via <code>DROP TABLE IF EXISTS</code>.
    </div>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-success border-0 rounded-4 shadow-sm mb-4" role="status">
            <i class="bi bi-check-circle-fill me-2"></i><?php echo bc_db_cleaner_html($notice); ?>
            <?php if (!empty($last_results)): ?>
                <ul class="mb-0 mt-2 small">
                    <?php foreach ($last_results as $res): ?>
                        <li>
                            <code><?php echo bc_db_cleaner_html($res['table']); ?></code>
                            <?php if (!empty($res['target'])): ?>
                                &rarr; <code><?php echo bc_db_cleaner_html($res['target']); ?></code>
                            <?php else: ?>
                                (dropped)
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger border-0 rounded-4 shadow-sm mb-4" role="alert">
            <i class="bi bi-exclamation-octagon-fill me-2"></i><?php echo bc_db_cleaner_html($error); ?>
        </div>
    <?php endif; ?>

    <?php if ($plan !== null): ?>
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="cleaner-stat shadow-sm">
                    <div class="small text-muted fw-bold text-uppercase">Live Tables</div>
                    <div class="fs-4 fw-bold"><?php echo (int)$plan['total_live_tables']; ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="cleaner-stat shadow-sm">
                    <div class="small text-muted fw-bold text-uppercase">Protected Active</div>
                    <div class="fs-4 fw-bold text-success"><?php echo (int)$plan['protected_count']; ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="cleaner-stat shadow-sm">
                    <div class="small text-muted fw-bold text-uppercase">Redundant Candidates</div>
                    <div class="fs-4 fw-bold text-danger"><?php echo count($plan['candidates']); ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="cleaner-stat shadow-sm">
                    <div class="small text-muted fw-bold text-uppercase">FK Protected</div>
                    <div class="fs-4 fw-bold text-warning"><?php echo (int)$plan['fk_blocked_count']; ?></div>
                </div>
            </div>
        </div>

        <?php if (empty($plan['candidates'])): ?>
            <div class="card border-0 shadow-sm rounded-4 p-5 text-center">
                <i class="bi bi-check2-circle text-success fs-1 mb-2"></i>
                <h5 class="fw-bold mb-1">Database is Clean</h5>
                <p class="text-muted small mb-0">No redundant, archaic, or unreferenced tables were detected in the current database.</p>
            </div>
        <?php else: ?>
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-header bg-white border-0 py-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h5 class="fw-bold mb-0">Candidate Redundant Tables</h5>
                        <div class="small text-muted">Review each table and its row count carefully before selecting.</div>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="cleanerSelectAll">Select Eligible</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="cleanerClearAll">Clear All</button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <form method="post" id="cleanerExecuteForm" autocomplete="off">
                        <?php echo bc_csrf_field(); ?>
                        <input type="hidden" name="plan_hash" value="<?php echo bc_db_cleaner_html($plan['hash']); ?>" />

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="bg-light small text-uppercase">
                                    <tr>
                                        <th style="width:42px;" class="ps-3">Pick</th>
                                        <th>Table Name</th>
                                        <th>Classification</th>
                                        <th>Rows</th>
                                        <th>Size</th>
                                        <th>Engine</th>
                                        <th>Analysis</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($plan['candidates'] as $tbl => $c): ?>
                                        <?php
                                        $badgeClass = 'cleaner-badge-' . $c['category'];
                                        $catLabels = array(
                                            'archaic' => 'Known Archaic',
                                            'archived' => 'Archived (_deprecated_)',
                                            'orphan' => 'Orphan / Unused',
                                            'unreferenced' => 'Unreferenced DDL',
                                        );
                                        $catLabel = $catLabels[$c['category']] ?? 'Candidate';
                                        ?>
                                        <tr>
                                            <td class="ps-3">
                                                <?php if (!empty($c['blocked_by_fk'])): ?>
                                                    <span class="badge bg-secondary" title="Referenced by active foreign key(s)">FK</span>
                                                <?php else: ?>
                                                    <input type="checkbox" class="form-check-input cleaner-tbl-cb" name="tables[]" value="<?php echo bc_db_cleaner_html($tbl); ?>" />
                                                <?php endif; ?>
                                            </td>
                                            <td><code><?php echo bc_db_cleaner_html($tbl); ?></code></td>
                                            <td><span class="badge rounded-pill <?php echo bc_db_cleaner_html($badgeClass); ?>"><?php echo bc_db_cleaner_html($catLabel); ?></span></td>
                                            <td><?php echo number_format((int)$c['rows']); ?></td>
                                            <td><?php echo number_format((float)$c['size_kb'], 2); ?> KB</td>
                                            <td><?php echo bc_db_cleaner_html($c['engine']); ?></td>
                                            <td class="small text-muted">
                                                <?php echo bc_db_cleaner_html($c['reason']); ?>
                                                <?php if (!empty($c['blocked_by_fk'])): ?>
                                                    <div class="text-danger mt-1">Blocked by FK from: <code><?php echo bc_db_cleaner_html(implode(', ', $c['fk_children'])); ?></code></div>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="p-4 border-top bg-light">
                            <h6 class="fw-bold mb-3"><i class="bi bi-shield-lock-fill me-1 text-danger"></i> Owner Step-Up Authorization</h6>

                            <div class="row g-3 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Cleanup Action</label>
                                    <select name="cleanup_action" class="form-select">
                                        <option value="archive">Archive Safely (Rename to _deprecated_YYYYMMDD_*)</option>
                                        <option value="drop">Permanent Drop (DROP TABLE IF EXISTS)</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Owner Security PIN</label>
                                    <input type="password" name="pin" class="form-control" required inputmode="numeric" placeholder="4-digit PIN" />
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Authenticator / Email Code</label>
                                    <input type="text" name="factor" class="form-control" required inputmode="numeric" autocomplete="one-time-code" placeholder="6-digit code" />
                                </div>
                            </div>

                            <div class="row g-3 align-items-center mb-3">
                                <div class="col-md-6">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="backup_confirmed" value="1" id="backupConfirmed" required />
                                        <label class="form-check-label small fw-semibold" for="backupConfirmed">
                                            I confirm I have a recent protected database backup outside public webroot.
                                        </label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-bold text-muted text-uppercase mb-1">Type <code>CLEAN REDUNDANT TABLES</code> to confirm</label>
                                    <input type="text" name="confirmation" class="form-control" required pattern="CLEAN REDUNDANT TABLES" placeholder="CLEAN REDUNDANT TABLES" />
                                </div>
                            </div>

                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <button type="submit" name="execute_cleanup" value="1" class="btn btn-danger rounded-pill fw-bold px-4">
                                    <i class="bi bi-trash3-fill me-1"></i> Execute Selected Table Cleanup
                                </button>
                                <a href="DatabaseTableCleaner.php" class="btn btn-outline-secondary rounded-pill px-3">Refresh Scan</a>
                            </div>
                        </div>
                    </form>

                    <form method="post" class="px-4 pb-4 bg-light">
                        <?php echo bc_csrf_field(); ?>
                        <button type="submit" name="send_code" value="1" class="btn btn-outline-primary btn-sm rounded-pill fw-bold">
                            <i class="bi bi-envelope-check me-1"></i> Send Email Verification Code
                        </button>
                        <span class="small text-muted ms-2">Use email OTP if you have not enrolled Google Authenticator.</span>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<script>
(function () {
    var selAll = document.getElementById('cleanerSelectAll');
    var clrAll = document.getElementById('cleanerClearAll');
    if (selAll) {
        selAll.addEventListener('click', function () {
            document.querySelectorAll('.cleaner-tbl-cb').forEach(function (cb) { cb.checked = true; });
        });
    }
    if (clrAll) {
        clrAll.addEventListener('click', function () {
            document.querySelectorAll('.cleaner-tbl-cb').forEach(function (cb) { cb.checked = false; });
        });
    }
})();
</script>

<?php bc_adm_foot(array('area' => $area)); ?>
