<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

// UpdateSystem.php
bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once("../func/bc-integrity.php");

// Force clear cache
if (isset($_SESSION)) {
    unset($_SESSION['super_admin_options_cache']);
}

$current_version = getSuperAdminOption('system_version', '7.00');
$license_key = bc_read_activation();
$license_domain = function_exists('bc_license_domain') ? bc_license_domain() : ($_SERVER['HTTP_HOST'] ?? 'localhost');

// Check for updates from License Manager
$api_url = "https://manager.pmhserver.name.ng/check-update.php";
$latest_version = $current_version;
$changelog = "<li>Checking for updates...</li>";
$checksum = "";
$update_available = false;
$error_msg = "";

$force_version = trim($_GET['force_version'] ?? '');

$post_fields = [
    'license_key' => $license_key,
    'edition' => 'NON-SAAS',
    'expected_tier' => 'NON-SAAS',
    'product' => 'DGV7',
    'domain' => $license_domain
];
if (!empty($force_version)) {
    $post_fields['force_version'] = $force_version;
}

$response = false;
$http_code = 0;
$transport_errors = [];

if (function_exists('curl_init')) {
    $ch = curl_init();
    if ($ch !== false) {
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post_fields));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $response = curl_exec($ch);
        $curl_errno = curl_errno($ch);
        $curl_error = curl_error($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($response === false) {
            $transport_errors[] = 'cURL ' . $curl_errno . ': ' . $curl_error;
        }
    } else {
        $transport_errors[] = 'cURL could not initialize';
    }
} else {
    $transport_errors[] = 'PHP cURL extension is not installed';
}

// Some hosts have a broken/missing libcurl CA configuration while PHP's HTTPS stream
// wrapper has its own working CA store. Retry only transport failures, with peer and
// hostname verification still enabled; never downgrade TLS to get an updater response.
if ($response === false) {
    $form_body = http_build_query($post_fields);
    $stream_context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
            'content' => $form_body,
            'timeout' => 12,
            'ignore_errors' => true,
            'follow_location' => 0
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false
        ]
    ]);
    $http_response_header = [];
    $stream_response = @file_get_contents($api_url, false, $stream_context);
    $stream_error = error_get_last();
    foreach ((array)$http_response_header as $header_line) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/i', $header_line, $status_match)) {
            $http_code = (int)$status_match[1];
        }
    }
    if ($stream_response !== false) {
        $response = $stream_response;
    } else {
        $transport_errors[] = 'PHP HTTPS stream: ' . ($stream_error['message'] ?? 'request failed');
    }
}

// §34: never ask the License Manager with an empty key — that only produces
// a raw HTTP 400. Point the admin at the fix instead.
if (trim((string)$license_key) === '') {
    $error_msg = 'No license key is saved on this installation, so the update check cannot run. Go to Account Settings -> License Info, enter your activation code and click Save License Key, then return here.';
} elseif ($response === false) {
    $diagnostic = implode('; ', $transport_errors);
    error_log('[DGV updater] License Manager transport failure: ' . $diagnostic);
    $error_msg = 'Could not connect to the License Manager over HTTPS. ' . $diagnostic;
} elseif (trim((string)$response) === '') {
    $error_msg = 'The License Manager returned an empty response (HTTP ' . $http_code . ').';
} else {
    $res_data = json_decode($response, true);
    if (is_array($res_data) && ($res_data['status'] ?? '') === 'success' && $http_code >= 200 && $http_code < 300) {
        $latest_version = $res_data['latest_version'] ?? $current_version;
        $changelog = $res_data['changelog'] ?? '<li>Bug fixes and performance improvements.</li>';
        $checksum = $res_data['checksum'] ?? '';

        $clean_latest = ltrim(strtolower($latest_version), 'v');
        $clean_current = ltrim(strtolower($current_version), 'v');

        if (version_compare($clean_latest, $clean_current, '>') || !empty($force_version)) {
            $update_available = true;
        }
    } elseif (is_array($res_data) && !empty($res_data['message'])) {
        $error_msg = 'License Manager (HTTP ' . $http_code . '): ' . $res_data['message'];
    } else {
        $error_msg = 'The License Manager returned an unexpected response (HTTP ' . $http_code . ').';
    }
}
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("System Update Centre | Platform Admin", array("area" => "admin"));
?>
<style>
        .update-header-gradient {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            color: white;
            border-radius: 1.5rem 1.5rem 0 0;
            padding: 2.5rem 2rem;
            text-align: center;
        }
        .icon-circle {
            width: 80px;
            height: 80px;
            background: rgba(255, 255, 255, 0.2);
            backdrop-filter: blur(10px);
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 2.5rem;
            margin-bottom: 1rem;
            box-shadow: 0 8px 16px rgba(0,0,0,0.1);
        }
        .version-badge {
            padding: 0.5rem 1.2rem;
            border-radius: 50rem;
            font-weight: 700;
            font-size: 1.1rem;
        }
        .version-old { background: #f3f4f6; color: #6b7280; }
        .version-new { background: #dcfce7; color: #16a34a; box-shadow: 0 4px 10px rgba(22, 163, 74, 0.2); }
        .changelog-box {
            background: #f8fafc;
            border-radius: 1rem;
            border: 1px solid #e2e8f0;
            padding: 1.5rem;
        }
        .changelog-box ul {
            padding-left: 1.2rem;
            margin-bottom: 0;
        }
        .changelog-box li {
            margin-bottom: 0.5rem;
        }
        .stepper { list-style: none; padding: 0; margin: 0; }
        .step-item {
            display: flex;
            align-items: center;
            color: #9ca3af;
            margin-bottom: 1.2rem;
            font-weight: 500;
            transition: all 0.3s ease;
        }
        .step-item i {
            font-size: 1.5rem;
            margin-right: 12px;
            transition: transform 0.3s ease;
        }
        .step-item.active { color: #4f46e5; }
        .step-item.active i { animation: pulseIcon 1.5s infinite; }
        .step-item.completed { color: #16a34a; }
        .step-item.error { color: #ef4444; }
        .btn-update {
            background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
            border: none;
            border-radius: 1rem;
            padding: 1rem;
            font-size: 1.1rem;
            font-weight: 600;
            color: white;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .btn-update:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(124, 58, 237, 0.3);
            color: white;
        }
        .btn-update:disabled { opacity: 0.7; transform: none; box-shadow: none; }
        
        @keyframes pulseIcon {
            0% { transform: scale(1); opacity: 1; }
            50% { transform: scale(1.1); opacity: 0.7; }
            100% { transform: scale(1); opacity: 1; }
        }
        .spin-icon {
            display: inline-block;
            animation: spin 2s linear infinite;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
    </style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "System Update Centre", "crumb" => "")); ?>

<section class="section">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            
            <?php if (!empty($error_msg)): ?>
                <div class="alert alert-danger rounded-4 shadow-sm p-4 mb-4">
                    <div class="d-flex align-items-center">
                        <i class="bi bi-exclamation-triangle-fill fs-3 me-3"></i>
                        <div>
                            <h5 class="fw-bold mb-1">Update Check Failed</h5>
                            <p class="mb-0 small"><?= htmlspecialchars($error_msg) ?></p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card border-0 rounded-4 shadow-sm overflow-hidden mb-5">
                <div class="update-header-gradient">
                    <div class="icon-circle">
                        <i class="bi bi-cloud-arrow-down"></i>
                    </div>
                    <h3 class="fw-bold mb-1">Over-The-Air Update Engine</h3>
                    <p class="mb-0 text-white-50">DataGifting Standard Platform Updater</p>
                </div>
                
                <div class="card-body p-4 p-md-5">
                    
                    <?php if ($update_available): ?>
                        
                        <!-- Version comparison -->
                        <div class="d-flex justify-content-center align-items-center mb-5">
                            <div class="text-center">
                                <span class="d-block small text-muted mb-1">Current Version</span>
                                <div class="version-badge version-old">v<?= htmlspecialchars(ltrim(strtolower($current_version), 'v')) ?></div>
                            </div>
                            <i class="bi bi-arrow-right fs-4 text-muted mx-4"></i>
                            <div class="text-center">
                                <span class="d-block small text-muted mb-1">Latest Version</span>
                                <div class="version-badge version-new">v<?= htmlspecialchars(ltrim(strtolower($latest_version), 'v')) ?></div>
                            </div>
                        </div>

                        <!-- Changelog -->
                        <div id="changelog-container" class="changelog-box mb-5">
                            <h6 class="fw-bold text-uppercase text-muted mb-3" style="font-size: 0.85rem; letter-spacing: 1px;">What's New in this release</h6>
                            <ul>
                                <?= $changelog ?>
                            </ul>
                        </div>

                        <!-- Stepper Progress Tracker (Hidden by default) -->
                        <div id="progress-container" class="d-none mb-5 p-4 border rounded-3 bg-light">
                            <h6 class="fw-bold text-muted text-uppercase mb-4" style="font-size: 0.85rem; letter-spacing: 1px;">Installation Progress</h6>
                            <ul class="stepper">
                                <li id="step-1" class="step-item">
                                    <i id="icon-step-1" class="bi bi-circle"></i>
                                    <span>Downloading Update Package...</span>
                                </li>
                                <li id="step-2" class="step-item">
                                    <i id="icon-step-2" class="bi bi-circle"></i>
                                    <span>Creating System Backup & Pruning Old Archives...</span>
                                </li>
                                <li id="step-3" class="step-item">
                                    <i id="icon-step-3" class="bi bi-circle"></i>
                                    <span>Extracting, Overwriting Files & Running Migrations...</span>
                                </li>
                            </ul>
                            <small class="text-danger mt-3 d-block"><i class="bi bi-exclamation-triangle-fill"></i> Please do not close, refresh, or navigate away from this page during the update process.</small>
                        </div>

                        <!-- Alert Box for Error / Success feedback -->
                        <div id="update-alert" class="alert d-none rounded-3 shadow-sm border-0 p-4 mb-4" role="alert"></div>

                        <!-- Backup Toggle -->
                        <div class="d-flex align-items-center justify-content-between p-3 mb-4 rounded-3 bg-light border">
                            <div class="me-3">
                                <div class="fw-bold"><i class="bi bi-archive me-2 text-primary"></i>Create backup before updating</div>
                                <div class="small text-muted">Snapshots your files &amp; database so a failed update can be automatically rolled back. <span class="fw-bold text-danger">Strongly recommended.</span></div>
                            </div>
                            <div class="form-check form-switch flex-shrink-0">
                                <input class="form-check-input" type="checkbox" role="switch" id="toggleBackup" style="width: 3em; height: 1.5em;" checked>
                            </div>
                        </div>

                        <!-- Trigger Button -->
                        <button id="btn-start-update" class="btn btn-update w-100 py-3">
                            <i class="bi bi-cloud-arrow-down-fill me-2"></i> Install Update Automatically
                        </button>

                    <?php else: ?>

                        <!-- System is up to date -->
                        <div class="text-center py-5">
                            <div class="text-success mb-4" style="font-size: 5rem;">
                                <i class="bi bi-shield-check"></i>
                            </div>
                            <h4 class="fw-bold mb-2">System is Up to Date</h4>
                            <p class="text-muted mb-4">Your platform is running the latest version <strong>v<?= htmlspecialchars($current_version) ?></strong>. No updates are currently available.</p>
                            
                            <form method="GET" class="d-flex justify-content-center align-items-center gap-2 mx-auto mb-4" style="max-width: 350px;">
                                <input type="text" name="force_version" class="form-control rounded-pill px-3" placeholder="Force Version (e.g. 7.01)" required style="border-radius: 50rem; text-align: center;">
                                <button type="submit" class="btn btn-warning rounded-pill px-4 text-nowrap" style="border-radius: 50rem; color: #1e293b; font-weight: 600;">Force Check</button>
                            </form>
                            
                            <a href="Dashboard.php" class="btn btn-primary rounded-pill px-4 py-2">Go to Dashboard</a>
                        </div>

                    <?php endif; ?>

                </div>
            </div>

        </div>
    </div>
</section>



<!-- confetti library for wow factor on success -->
<script defer src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.6.0/dist/confetti.browser.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const btn = document.getElementById('btn-start-update');
    if (!btn) return;

    btn.addEventListener('click', async function() {
        const changelog = document.getElementById('changelog-container');
        const progressContainer = document.getElementById('progress-container');
        const alertBox = document.getElementById('update-alert');
        const backupToggle = document.getElementById('toggleBackup');
        const backupEnabled = !backupToggle || backupToggle.checked;

        if (!backupEnabled) {
            const proceed = confirm(
                'You have disabled backups. If this update fails, there is NO automatic rollback ' +
                'and you may need to restore your site manually. Continue without a backup?'
            );
            if (!proceed) return;
        }

        const expectedHash = "<?= htmlspecialchars($checksum) ?>";

        // Transition UI: Hide changelog, show stepper
        changelog.classList.add('d-none');
        progressContainer.classList.remove('d-none');
        alertBox.classList.add('d-none');

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Installing Update...';

        // Helper to update stepper UI
        function setStepStatus(stepNum, status) {
            const item = document.getElementById(`step-${stepNum}`);
            const icon = document.getElementById(`icon-step-${stepNum}`);

            if (status === 'active') {
                item.className = 'step-item active';
                icon.className = 'bi bi-arrow-repeat spin-icon';
            } else if (status === 'completed') {
                item.className = 'step-item completed';
                icon.className = 'bi bi-check-circle-fill';
            } else if (status === 'error') {
                item.className = 'step-item error';
                icon.className = 'bi bi-x-circle-fill';
            } else if (status === 'skipped') {
                item.className = 'step-item';
                item.style.opacity = '0.6';
                icon.className = 'bi bi-dash-circle';
                const label = item.querySelector('span');
                if (label) label.textContent = 'Backup skipped (disabled before starting)';
            }
        }

        let activeStep = 1;
        try {
            // STEP 1: DOWNLOAD PACKAGE
            activeStep = 1;
            setStepStatus(1, 'active');
            let formData = new FormData();
            formData.append('expected_hash', expectedHash);
            <?php if (!empty($force_version)): ?>
            formData.append('force_version', "<?= htmlspecialchars($force_version) ?>");
            <?php endif; ?>

            let downloadResponse = await fetch('ajax_download_update.php', { method: 'POST', body: formData });
            let downloadData = await downloadResponse.json();
            if (downloadData.status !== 'success') {
                throw new Error(downloadData.message || 'Failed to download update package.');
            }
            setStepStatus(1, 'completed');

            // STEP 2: CREATE SNAPSHOT BACKUP (skippable — see the toggle above the Install button)
            let backupData = { backup_zip: null, backup_sql: null };
            if (backupEnabled) {
                activeStep = 2;
                setStepStatus(2, 'active');
                let backupResponse = await fetch('ajax_backup.php', { method: 'POST' });
                backupData = await backupResponse.json();
                if (backupData.status !== 'success') {
                    throw new Error(backupData.message || 'Backup failed. Update aborted for safety.');
                }
                setStepStatus(2, 'completed');
            } else {
                setStepStatus(2, 'skipped');
            }

            // STEP 3: EXTRACT AND EXECUTE MIGRATIONS
            activeStep = 3;
            setStepStatus(3, 'active');
            let executeFormData = new FormData();
            if (backupData.backup_zip) executeFormData.append('backup_zip', backupData.backup_zip);
            if (backupData.backup_sql) executeFormData.append('backup_sql', backupData.backup_sql);

            let executeResponse = await fetch('execute_update.php', { method: 'POST', body: executeFormData });
            let executeData = await executeResponse.json();
            if (executeData.status !== 'success') {
                throw new Error(executeData.message || 'Failed to execute system update.');
            }
            setStepStatus(3, 'completed');

            // SUCCESS FLOW
            confetti({
                particleCount: 150,
                spread: 85,
                origin: { y: 0.6 },
                colors: ['#4f46e5', '#7c3aed', '#22c55e', '#fbbf24'],
                disableForReducedMotion: true
            });

            btn.innerHTML = '<i class="bi bi-check2-all me-2"></i> Update Successful!';
            btn.classList.replace('btn-update', 'btn-success');
            
            alertBox.className = 'alert alert-success mt-4 rounded-3 shadow-sm border-0 p-4';
            alertBox.innerHTML = '<h5 class="fw-bold mb-1"><i class="bi bi-shield-check me-2"></i>Success!</h5><p class="mb-0 small">Your platform has been successfully updated to version <b>v' + executeData.message.split('version ').pop() + '</b>. Reloading system...</p>';
            alertBox.classList.remove('d-none');
            
            setTimeout(() => {
                window.location.reload();
            }, 4000);

        } catch (error) {
            // ERROR FLOW
            setStepStatus(activeStep, 'error');
            
            alertBox.className = 'alert alert-danger mt-4 rounded-3 shadow-sm border-0 p-4';
            alertBox.innerHTML = '<h5 class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-2"></i>Installation Failed</h5><p class="mb-0 small">' + error.message + '</p>';
            alertBox.classList.remove('d-none');
            
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-cloud-arrow-down-fill me-2"></i> Try Again';
        }
    });
});
</script>



<?php bc_adm_foot(array("area" => "admin")); ?>
