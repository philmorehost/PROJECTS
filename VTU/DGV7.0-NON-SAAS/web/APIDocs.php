<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");

// Strictly restrict Developer API Documentation to logged-in Business accounts.
if (!isset($get_logged_user_details) || !is_array($get_logged_user_details) || empty($get_logged_user_details['id'])) {
	$redir = $_SERVER["REQUEST_URI"] ?? "/web/APIDocs.php";
	header("Location: /web/Login.php?redirecturl=" . urlencode($redir));
	exit();
}

$is_business_acct = function_exists('bc_fintech_account_type')
	? (bc_fintech_account_type($get_logged_user_details) === 'business')
	: ((int)($get_logged_user_details['account_level'] ?? 1) === 3);
if (!$is_business_acct && ((int)($get_logged_user_details['kyb_status'] ?? 0) === 2) && (!function_exists('bc_fintech_account_type') || bc_fintech_account_type($get_logged_user_details) !== 'personal')) {
	$is_business_acct = true;
}
if (!$is_business_acct) {
	header("Location: /web/BusinessUpgrade.php?notice=api_business_only");
	exit();
}

if (function_exists('isServiceEnabled') && !isServiceEnabled('developer_api')) {
	$_SESSION["product_purchase_response"] = "Developer API documentation is currently disabled.";
	header("Location: /web/Dashboard.php");
	exit();
}

$is_dev_api_allowed = (!function_exists('bc_fintech_developer_api_allowed') || bc_fintech_developer_api_allowed($get_logged_user_details));
$is_domain_verified = function_exists('bc_api_domain_is_verified')
	? bc_api_domain_is_verified($get_logged_user_details)
	: (!empty(trim((string)($get_logged_user_details['api_domain'] ?? ''))) && (int)($get_logged_user_details['api_status'] ?? 0) === 1);
$is_api_key_unlocked = $is_business_acct && $is_dev_api_allowed && $is_domain_verified && ((int)($get_logged_user_details['api_status'] ?? 0) === 1);

if (isset($_POST["submit_api_domain"]) || isset($_POST["update-domain"])) {
	if (function_exists('bc_validate_csrf')) bc_validate_csrf();
	if ($is_business_acct && $is_dev_api_allowed) {
		$uid = (int)$get_logged_user_details["id"];
		$vid = (int)$get_logged_user_details["vendor_id"];
		$raw_domain = (string)($_POST['api_domain'] ?? '');
		if (function_exists('bc_api_domain_begin_verification')) {
			$res = bc_api_domain_begin_verification($uid, $vid, $raw_domain);
			if (!empty($res['ok'])) {
				if (!empty($res['already_verified'])) {
					$_SESSION["api_domain_notice"] = ['type' => 'success', 'text' => 'Domain ' . $res['domain'] . ' is already verified.'];
					$_SESSION["product_purchase_response"] = "Domain " . $res['domain'] . " is already verified.";
				} else {
					$_SESSION["api_domain_notice"] = ['type' => 'info', 'text' => 'Domain saved (' . $res['domain'] . '). Complete one verification step below and click "Verify Domain & Unlock API Key".'];
					$_SESSION["product_purchase_response"] = "Domain saved! Complete verification below to unlock your API Key.";
				}
			} else {
				$_SESSION["api_domain_notice"] = ['type' => 'danger', 'text' => $res['error'] ?? 'Could not save domain.'];
				$_SESSION["product_purchase_response"] = "Error: " . ($res['error'] ?? 'Could not save domain.');
			}
		}
		header("Location: " . strtok((string)($_SERVER["REQUEST_URI"] ?? '/web/APIDocs.php'), '#') . "#authentication");
		exit();
	}
}

if (isset($_POST["verify_api_domain"])) {
	if (function_exists('bc_validate_csrf')) bc_validate_csrf();
	if ($is_business_acct && $is_dev_api_allowed) {
		$uid = (int)$get_logged_user_details["id"];
		$vid = (int)$get_logged_user_details["vendor_id"];
		if (function_exists('bc_is_rate_limited') && bc_is_rate_limited('api_domain_verify', $vid . ':' . $uid, 12, 300)) {
			$_SESSION["api_domain_notice"] = ['type' => 'danger', 'text' => 'Too many verification checks. Please wait a few minutes and try again.'];
			$_SESSION["product_purchase_response"] = "Too many verification attempts. Please wait a few minutes.";
		} elseif (function_exists('bc_api_domain_verify_now')) {
			$method = trim((string)($_POST['verify_method'] ?? 'auto'));
			$res = bc_api_domain_verify_now($uid, $vid, $method);
			if (!empty($res['ok'])) {
				$_SESSION["api_domain_notice"] = ['type' => 'success', 'text' => 'Domain ' . $res['domain'] . ' verified! Your Private API Key is now unlocked.'];
				$_SESSION["product_purchase_response"] = "Domain verified! Your Private API Key is now unlocked.";
			} else {
				$_SESSION["api_domain_notice"] = ['type' => 'danger', 'text' => $res['error'] ?? 'Domain verification failed.'];
				$_SESSION["product_purchase_response"] = $res['error'] ?? 'Domain verification failed.';
			}
		}
		header("Location: " . strtok((string)($_SERVER["REQUEST_URI"] ?? '/web/APIDocs.php'), '#') . "#authentication");
		exit();
	}
}

if (isset($_POST["generate-apikey"])) {
	if (function_exists('bc_validate_csrf')) bc_validate_csrf();
	if ($is_api_key_unlocked) {
		$uid = (int)$get_logged_user_details["id"];
		$vid = (int)$get_logged_user_details["vendor_id"];
		if (function_exists('bc_api_key_rotate_user')) {
			$biz_days = defined('BC_API_KEY_BUSINESS_DAYS') ? (int)BC_API_KEY_BUSINESS_DAYS : 60;
			bc_api_key_rotate_user($uid, $vid, $biz_days);
		} else {
			$api_key = bin2hex(random_bytes(32));
			mysqli_query($connection_server, "UPDATE sas_users SET api_key='$api_key', api_key_created_at=NOW(), api_key_expires_at=DATE_ADD(NOW(), INTERVAL 60 DAY) WHERE id='$uid'");
		}
		$_SESSION["api_domain_notice"] = ['type' => 'success', 'text' => 'API Key regenerated successfully.'];
		$_SESSION["product_purchase_response"] = "API Key Regenerated Successfully!";
		header("Location: " . strtok((string)($_SERVER["REQUEST_URI"] ?? '/web/APIDocs.php'), '#') . "#authentication");
		exit();
	}
}
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Developer API Documentation | " . ($get_all_site_details["site_title"]));
?>
	<style>
		:root {
			--api-primary: #4e73df;
			--api-dark: #1e293b;
			--api-bg: #f8fafc;
			--api-accent: #2563eb;
		}

		body {
			background-color: var(--api-bg);
			color: #334155;
		}

		.api-header {
			background: linear-gradient(135deg, var(--api-primary), var(--api-accent));
			color: white;
			padding: 100px 0 60px;
			margin-bottom: 50px;
			border-radius: 0 0 50px 50px;
			position: relative;
			z-index: 1;
		}

		.api-docs-sidebar {
			position: sticky;
			top: 100px;
			background: white;
			padding: 20px;
			border-radius: 20px;
			box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
			max-height: calc(100vh - 120px);
			overflow-y: auto;
		}

		.api-docs-sidebar .nav-link.api-link {
			color: #64748b !important;
			font-weight: 500;
			padding: 12px 15px;
			border-radius: 12px;
			margin-bottom: 5px;
			transition: all 0.2s;
			background: transparent !important;
		}

		.api-docs-sidebar .nav-link.api-link:hover,
		.api-docs-sidebar .nav-link.api-link.active {
			background-color: var(--api-primary) !important;
			color: white !important;
			transform: translateX(5px);
		}

		.card-api {
			border: none;
			border-radius: 20px;
			box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
			margin-bottom: 40px;
			background: white;
			overflow: hidden;
			transition: transform 0.3s ease;
		}

		.card-api:hover {
			transform: translateY(-5px);
		}

		.card-api .card-header {
			background-color: #f1f5f9;
			border-bottom: 1px solid #e2e8f0;
			padding: 20px 25px;
		}

		.card-api .card-body {
			padding: 30px 40px;
		}

		code {
			color: #2563eb;
			background: #eff6ff;
			padding: 4px 8px;
			border-radius: 6px;
			font-weight: 600;
		}

		pre {
			background: #0f172a;
			color: #f8fafc;
			padding: 20px;
			border-radius: 15px;
			position: relative;
			overflow-x: auto;
			border: 1px solid #334155;
			margin: 20px 0;
		}

		pre code {
			background: transparent !important;
			color: #38bdf8 !important;
			padding: 0;
			font-weight: 400;
		}

		/* Custom Scrollbar */
		.api-docs-sidebar::-webkit-scrollbar,
		pre::-webkit-scrollbar {
			width: 6px;
			height: 8px;
		}
		.api-docs-sidebar::-webkit-scrollbar-track,
		pre::-webkit-scrollbar-track {
			background: transparent;
		}
		.api-docs-sidebar::-webkit-scrollbar-thumb,
		pre::-webkit-scrollbar-thumb {
			background: #cbd5e1;
			border-radius: 10px;
		}
		pre::-webkit-scrollbar-thumb {
			background: #475569;
		}

		.copy-btn {
			position: absolute;
			top: 15px;
			right: 15px;
			background: rgba(255, 255, 255, 0.1);
			border: none;
			color: #94a3b8;
			padding: 8px 12px;
			border-radius: 10px;
			font-size: 13px;
			transition: all 0.2s;
		}

		.copy-btn:hover {
			background: rgba(255, 255, 255, 0.2);
			color: white;
		}

		.endpoint-box {
			background: #f8fafc;
			border: 1px solid #e2e8f0;
			border-radius: 12px;
			padding: 15px 20px;
			display: flex;
			align-items: center;
			gap: 15px;
			margin-bottom: 25px;
			flex-wrap: wrap;
		}

		.badge-method {
			padding: 8px 15px;
			border-radius: 8px;
			font-weight: 800;
			font-size: 12px;
			text-transform: uppercase;
		}
		.badge-get { background-color: #dbeafe; color: #1e40af; }
		.badge-post { background-color: #dcfce7; color: #166534; }

		.endpoint-url {
			font-family: 'Courier New', Courier, monospace;
			font-weight: 600;
			color: #1e293b;
			word-break: break-all;
		}

		.param-table thead th {
			background-color: #f8fafc;
			border-bottom: 2px solid #e2e8f0;
			color: #64748b;
			font-size: 12px;
			text-transform: uppercase;
			letter-spacing: 0.05em;
		}

		.section-title {
			border-left: 5px solid var(--api-primary);
			padding-left: 15px;
			margin-bottom: 25px;
		}

		/* Test Section Styles */
		.test-section {
			background: #f8fafc;
			border-radius: 15px;
			padding: 25px;
			margin-top: 30px;
			border: 1px solid #e2e8f0;
		}
		.test-section h5 {
			font-weight: 700;
			margin-bottom: 20px;
			color: #1e293b;
			display: flex;
			align-items: center;
			gap: 10px;
		}
		.test-response {
			margin-top: 20px;
			display: none;
		}
		.test-response pre {
			margin: 0;
			font-size: 13px;
		}
		.btn-test {
			background-color: var(--api-primary);
			color: white;
			border: none;
			padding: 10px 25px;
			border-radius: 10px;
			font-weight: 600;
			transition: all 0.2s;
		}
		.btn-test:hover {
			background-color: var(--api-accent);
			transform: translateY(-2px);
			box-shadow: 0 4px 12px rgba(37, 99, 235, 0.2);
		}
		.loader {
			display: none;
			width: 20px;
			height: 20px;
			border: 3px solid #f3f3f3;
			border-top: 3px solid var(--api-primary);
			border-radius: 50%;
			animation: spin 1s linear infinite;
		}
		@keyframes spin {
			0% { transform: rotate(0deg); }
			100% { transform: rotate(360deg); }
		}

		.mobile-nav-toggle {
			display: none;
			position: fixed;
			bottom: 20px;
			right: 20px;
			z-index: 999;
			background: var(--api-primary);
			color: white;
			width: 50px;
			height: 50px;
			border-radius: 50%;
			border: none;
			box-shadow: 0 4px 10px rgba(0,0,0,0.3);
			align-items: center;
			justify-content: center;
			font-size: 24px;
		}

		@media (max-width: 991px) {
			.mobile-nav-toggle {
				display: flex;
			}
			.api-docs-sidebar {
				position: fixed;
				top: 0;
				left: -100%;
				width: 280px;
				height: 100vh;
				z-index: 1000;
				transition: 0.3s;
				border-radius: 0;
				max-height: none;
			}
			.api-docs-sidebar.show {
				left: 0;
			}
			.sidebar-overlay {
				display: none;
				position: fixed;
				top: 0;
				left: 0;
				width: 100%;
				height: 100%;
				background: rgba(0,0,0,0.5);
				z-index: 999;
			}
			.sidebar-overlay.show {
				display: block;
			}
		}

		@media (max-width: 768px) {
			.card-api .card-body { padding: 20px; }
			.api-header { padding: 60px 0 40px; }
			.section-title { font-size: 1.5rem; }
		}
	</style>

<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "DEVELOPER API", "crumb" => "Home / API Documentation")); ?>

	<div class="api-header text-center">
		<div class="container">
			<h1 class="display-4 fw-bold">Developer API Documentation</h1>
			<p class="lead opacity-75">Scale your business with our lightning-fast VTU & Bill Payment REST API.</p>
		</div>
	</div>

	<button class="mobile-nav-toggle" onclick="toggleApiNav()"><i class="bi bi-list"></i></button>
	<div class="sidebar-overlay" onclick="toggleApiNav()"></div>

	<div class="container">
		<div class="row">
			<!-- Sidebar -->
			<div class="col-lg-3">
				<div class="api-docs-sidebar" id="apiDocsNav">
					<h6 class="text-uppercase text-muted fw-bold mb-3 small">Getting Started</h6>
					<nav class="nav flex-column mb-4">
						<a class="nav-link api-link" href="#authentication">Authentication</a>
						<a class="nav-link api-link" href="#status-codes">Response Codes</a>
					</nav>

					<h6 class="text-uppercase text-muted fw-bold mb-3 small">Wallet & Accounts</h6>
					<nav class="nav flex-column mb-4">
						<a class="nav-link api-link" href="#profile">Profile & Wallet</a>
						<a class="nav-link api-link" href="#virtual-banks">Virtual Banks</a>
						<a class="nav-link api-link" href="#wallet-transfers-api">Bank Transfer & Checkout</a>
						<a class="nav-link api-link" href="#funding">Webhooks & Funding</a>
						<a class="nav-link api-link" href="#share-fund">Share Fund API</a>
						<a class="nav-link api-link" href="#transactions-history">History, Limits &amp; Referrals</a>
					</nav>

					<h6 class="text-uppercase text-muted fw-bold mb-3 small">Core Services</h6>
					<nav class="nav flex-column">
						<a class="nav-link api-link" href="#plan-catalogs">Plan Catalogs &amp; Rates</a>
						<a class="nav-link api-link" href="#verification-endpoints">Recipient &amp; Meter Verify</a>
						<a class="nav-link api-link" href="#data-plans">Data Plans</a>
						<a class="nav-link api-link" href="#airtime">Airtime VTU</a>
						<a class="nav-link api-link" href="#global-airtime">Global Airtime (Intl)</a>
						<a class="nav-link api-link" href="#data-bundle">Data Bundle</a>
						<a class="nav-link api-link" href="#cable-tv">Cable TV</a>
						<a class="nav-link api-link" href="#electricity">Electricity</a>
						<a class="nav-link api-link" href="#exam-pins">Exam PINs</a>
						<a class="nav-link api-link" href="#bulksms">Bulk SMS &amp; Sender IDs</a>
						<a class="nav-link api-link" href="#betting">Betting</a>
						<a class="nav-link api-link" href="#gift-card">Gift Cards</a>
						<a class="nav-link api-link" href="#virtual-card">Virtual Cards</a>
						<a class="nav-link api-link" href="#printhub">Print Hub &amp; Recharge Cards</a>
						<a class="nav-link api-link" href="#nin-card">NIN Slip Print</a>
						<a class="nav-link api-link" href="#bvn-verify">BVN Verification</a>
						<a class="nav-link api-link" href="#global-fintech-api">Global Fintech, FX &amp; eSIM</a>
						<a class="nav-link api-link" href="#crypto-api">Crypto Hub &amp; Swaps</a>
						<a class="nav-link api-link" href="#requery">Requery API</a>
						<a class="nav-link api-link" href="#ai-service">AI Assistant Service</a>
					</nav>

					<h6 class="text-uppercase text-muted fw-bold mb-3 mt-4 small">Mobile &amp; Auxiliary</h6>
					<nav class="nav flex-column">
						<a class="nav-link api-link" href="#mobile-app">APP &amp; Auth Endpoints</a>
						<a class="nav-link api-link" href="#auxiliary-endpoints">Webhooks, USSD &amp; KYC</a>
					</nav>
				</div>
			</div>

			<!-- Main Content -->
			<div class="col-lg-9">

				<?php if(isset($get_logged_user_details) && $is_business_acct && $is_dev_api_allowed && !$is_domain_verified): ?>
				<div class="alert alert-warning border-0 shadow-sm rounded-4 mb-4 p-4 d-flex align-items-center">
					<div class="bg-warning bg-opacity-25 text-dark rounded-circle p-3 me-3">
						<i class="bi bi-shield-lock-fill fs-3"></i>
					</div>
					<div>
						<h5 class="fw-bold mb-1">Step Required: Verify Your Domain to Unlock API Key</h5>
						<p class="mb-2 opacity-75">Your Business KYB is approved. Add and verify your business domain name below to unlock and activate your Private API Key.</p>
						<a href="#authentication" class="btn btn-dark btn-sm rounded-pill px-4 fw-bold">Verify Domain Now</a>
					</div>
				</div>
				<?php endif; ?>

				<!-- Authentication -->
				<div id="authentication" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Authentication</h3>
						<p>To access our endpoints, every request must include your <code>api_key</code>. This key acts as your identity and authorization token.</p>

						<?php
							$api_domain_notice = $_SESSION['api_domain_notice'] ?? null;
							unset($_SESSION['api_domain_notice']);
							if (is_array($api_domain_notice) && !empty($api_domain_notice['text'])):
								$notice_cls = in_array($api_domain_notice['type'] ?? '', ['success', 'danger', 'warning', 'info'], true) ? $api_domain_notice['type'] : 'info';
						?>
							<div class="alert alert-<?php echo $notice_cls; ?> rounded-4 border-0 shadow-sm mt-3 mb-3" role="alert">
								<?php echo htmlspecialchars((string)$api_domain_notice['text'], ENT_QUOTES, 'UTF-8'); ?>
							</div>
						<?php endif; ?>

						<?php if (isset($get_logged_user_details)) { ?>
							<?php
								$cur_domain = trim((string)($get_logged_user_details['api_domain'] ?? ''));
								$cur_token  = trim((string)($get_logged_user_details['api_domain_token'] ?? ''));
							?>
							<?php if ($is_api_key_unlocked) { ?>
								<div class="bg-primary bg-opacity-10 p-4 rounded-4 border border-primary border-opacity-25 mt-4">
									<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
										<div class="d-flex align-items-center gap-2">
											<label class="small fw-bold text-muted text-uppercase mb-0">Your Private API Key</label>
											<span class="badge bg-success rounded-pill px-3 py-1"><i class="bi bi-patch-check-fill me-1"></i>Domain Verified</span>
										</div>
										<form method="post">
											<?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
											<button name="generate-apikey" class="btn btn-link btn-sm text-danger text-decoration-none fw-bold" onclick="return confirm('Regenerate API Key? Your existing integrations will stop working.')">
												<i class="bi bi-arrow-clockwise"></i> Regenerate Key
											</button>
										</form>
									</div>
									<div class="input-group mb-3 shadow-sm">
										<input type="text" value="<?php echo htmlspecialchars((string)($get_logged_user_details["api_key"] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" class="form-control border-0 bg-white fw-bold py-3" readonly id="apiKeyInput">
										<button type="button" class="btn btn-primary px-4" onclick="copyText('API Key copied', document.getElementById('apiKeyInput').value)">
											<i class="bi bi-clipboard me-2"></i> Copy
										</button>
									</div>

									<form method="post" class="mt-4 pt-4 border-top">
										<?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
										<label class="small fw-bold text-muted text-uppercase mb-2">Verified Whitelisted Domain Name</label>
										<div class="input-group shadow-sm mb-2">
											<span class="input-group-text bg-white border-0"><i class="bi bi-globe"></i></span>
											<input type="text" name="api_domain" value="<?php echo htmlspecialchars($cur_domain, ENT_QUOTES, 'UTF-8'); ?>" class="form-control border-0 bg-white py-2" placeholder="e.g. yoursite.com" required>
											<button name="update-domain" class="btn btn-dark px-4 fw-bold" onclick="return confirm('Changing to a new domain will require domain verification before your API key works again. Continue?')">Update Domain</button>
										</div>
										<p class="small text-muted mb-0">API requests are authorized from <strong><?php echo htmlspecialchars($cur_domain, ENT_QUOTES, 'UTF-8'); ?></strong>. Updating to a different domain requires re-verification.</p>
									</form>

									<p class="text-danger small mt-4 mb-0"><i class="bi bi-exclamation-triangle-fill"></i> Security Tip: Never share this key or push it to public repositories.</p>
								</div>
							<?php } elseif ($is_business_acct && $is_dev_api_allowed && !$is_domain_verified) { ?>
								<div class="bg-light p-4 rounded-4 border mt-4">
									<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
										<div>
											<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3 py-2 me-2"><i class="bi bi-check-circle-fill me-1"></i>1. KYC &amp; KYB Approved</span>
											<span class="badge bg-warning bg-opacity-25 text-dark rounded-pill px-3 py-2"><i class="bi bi-globe me-1"></i>2. Domain Verification Required</span>
										</div>
										<span class="badge bg-secondary rounded-pill px-3 py-2"><i class="bi bi-lock-fill me-1"></i>API Key Locked</span>
									</div>

									<h5 class="fw-bold mb-1">Verify Your Business Domain to Unlock Your API Key</h5>
									<p class="text-muted small mb-4">Enter your business domain name, publish the verification record via DNS TXT or HTTPS file, and verify to activate your Private API Key.</p>

									<form method="post" class="mb-4">
										<?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
										<label class="small fw-bold text-muted text-uppercase mb-2">Step A — Enter Your Business Domain</label>
										<div class="input-group shadow-sm">
											<span class="input-group-text bg-white border-0"><i class="bi bi-globe"></i></span>
											<input type="text" name="api_domain" value="<?php echo htmlspecialchars($cur_domain, ENT_QUOTES, 'UTF-8'); ?>" class="form-control border-0 bg-white py-2" placeholder="e.g. yourbusiness.com" required>
											<button name="submit_api_domain" class="btn btn-primary px-4 fw-bold">
												<?php echo ($cur_domain !== '' && $cur_token !== '') ? 'Update Domain' : 'Generate Verification Token'; ?>
											</button>
										</div>
										<div class="form-text">Enter a domain you control (without <code>https://</code> or path).</div>
									</form>

									<?php if ($cur_domain !== '' && $cur_token !== ''): ?>
										<?php
											$txt_host = '_api-verification.' . $cur_domain;
											$txt_val  = 'vtu-api-verify=' . $cur_token;
											$wk_url   = 'https://' . $cur_domain . '/.well-known/vtu-api-verify.txt';
										?>
										<div class="bg-white p-4 rounded-4 border shadow-sm">
											<label class="small fw-bold text-muted text-uppercase mb-3 d-block">Step B — Prove Ownership of <code><?php echo htmlspecialchars($cur_domain, ENT_QUOTES, 'UTF-8'); ?></code> (Choose Either Method)</label>

											<div class="row g-3 mb-4">
												<div class="col-md-6">
													<div class="p-3 rounded-3 border h-100 bg-light">
														<div class="fw-bold small mb-2"><i class="bi bi-diagram-3 text-primary me-1"></i> Option 1: DNS TXT Record</div>
														<div class="small text-muted mb-1">Host / Name:</div>
														<div class="input-group input-group-sm mb-2">
															<input type="text" class="form-control bg-white font-monospace" readonly id="dnsTxtHost" value="<?php echo htmlspecialchars($txt_host, ENT_QUOTES, 'UTF-8'); ?>">
															<button type="button" class="btn btn-outline-secondary" onclick="copyText('TXT host copied', document.getElementById('dnsTxtHost').value)"><i class="bi bi-clipboard"></i></button>
														</div>
														<div class="small text-muted mb-1">TXT Value:</div>
														<div class="input-group input-group-sm">
															<input type="text" class="form-control bg-white font-monospace" readonly id="dnsTxtVal" value="<?php echo htmlspecialchars($txt_val, ENT_QUOTES, 'UTF-8'); ?>">
															<button type="button" class="btn btn-outline-secondary" onclick="copyText('TXT value copied', document.getElementById('dnsTxtVal').value)"><i class="bi bi-clipboard"></i></button>
														</div>
														<div class="text-muted mt-2" style="font-size:11px;">Type: <code>TXT</code> (you may also place the TXT record on root <code><?php echo htmlspecialchars($cur_domain, ENT_QUOTES, 'UTF-8'); ?></code>).</div>
													</div>
												</div>

												<div class="col-md-6">
													<div class="p-3 rounded-3 border h-100 bg-light">
														<div class="fw-bold small mb-2"><i class="bi bi-file-earmark-check text-primary me-1"></i> Option 2: HTTPS Verification File</div>
														<div class="small text-muted mb-1">Upload a plain-text file at:</div>
														<div class="small font-monospace text-break bg-white p-2 rounded border mb-2"><?php echo htmlspecialchars($wk_url, ENT_QUOTES, 'UTF-8'); ?></div>
														<div class="small text-muted mb-1">File contents:</div>
														<div class="d-flex gap-2">
															<button type="button" class="btn btn-outline-secondary btn-sm" onclick="copyText('File token copied', document.getElementById('dnsTxtVal').value)">
																<i class="bi bi-clipboard me-1"></i> Copy Content
															</button>
															<button type="button" class="btn btn-outline-primary btn-sm" onclick="downloadVerifyFile(document.getElementById('dnsTxtVal').value)">
																<i class="bi bi-download me-1"></i> Download .txt
															</button>
														</div>
													</div>
												</div>
											</div>

											<form method="post" class="d-flex flex-wrap align-items-center justify-content-between gap-2 pt-3 border-top">
												<?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
												<input type="hidden" name="verify_method" value="auto">
												<span class="small text-muted"><i class="bi bi-info-circle me-1"></i>Once published, click Verify to unlock your API Key immediately.</span>
												<button name="verify_api_domain" class="btn btn-success rounded-pill px-4 fw-bold">
													<i class="bi bi-patch-check me-1"></i> Verify Domain &amp; Unlock API Key
												</button>
											</form>
										</div>
									<?php endif; ?>
								</div>
							<?php } else { ?>
								<div class="bg-light p-5 rounded-4 text-center mt-4 border">
									<i class="bi bi-lock display-4 text-primary mb-3"></i>
									<h5 class="fw-bold">Business API Access Disabled</h5>
									<p class="text-muted small mb-4">Your domain is verified, but API key access is currently paused by an administrator.</p>
									<div class="alert alert-warning py-2 mb-0 rounded-pill px-4 d-inline-block fw-bold small"><i class="bi bi-info-circle me-1"></i> Contact Support or Administrator to enable your API access.</div>
								</div>
							<?php } ?>
						<?php } ?>
					</div>
				</div>

				<!-- Profile & Wallet -->
				<div id="profile" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Profile & Wallet</h3>
						<p>Fetch real-time user profile data including current wallet balance, KYC status, and account level.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/profile.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive mb-4">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your account authentication key.</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-profile-form" onsubmit="runTest(event, '/web/api/profile.php', 'test-profile-form', 'test-profile-res')">
								<div class="row g-3">
									<div class="col-md-10">
										<input type="text" name="api_key" class="form-control" placeholder="Paste your API Key here" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-2">
										<button type="submit" class="btn btn-test w-100">Fetch</button>
									</div>
								</div>
							</form>
							<div id="test-profile-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Virtual Banks -->
				<div id="virtual-banks" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Dedicated Virtual Banks</h3>
						<p>Fetch the list of dedicated virtual bank accounts assigned via Aggregator (Provider) to your account for automated funding.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/virtual-banks.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive mb-4">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your account authentication key.</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-vb-form" onsubmit="runTest(event, '/web/api/virtual-banks.php', 'test-vb-form', 'test-vb-res')">
								<div class="row g-3">
									<div class="col-md-10">
										<input type="text" name="api_key" class="form-control" placeholder="Paste your API Key here" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-2">
										<button type="submit" class="btn btn-test w-100">Fetch Banks</button>
									</div>
								</div>
							</form>
							<div id="test-vb-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Share Fund -->
				<div id="share-fund" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Share Fund API</h3>
						<p>Transfer funds between wallets within the same vendor platform.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/share-fund.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>user</code></td><td>Yes</td><td>Recipient's username</td></tr>
									<tr><td><code>amount</code></td><td>Yes</td><td>Amount to transfer</td></tr>
									<tr><td><code>pin</code></td><td>Yes</td><td>Your 4-digit Transaction PIN</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Webhooks & Funding -->
				<div id="funding" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Automated Funding (Webhooks)</h3>
						<p>Integrate our automated funding system via webhooks. When a payment is made through any of our supported gateways, our system sends a notification to your server or handles it automatically if you use our virtual accounts.</p>

						<div class="alert alert-warning border-0 rounded-4 mb-4">
							<h6 class="fw-bold mb-1"><i class="bi bi-shield-lock me-2"></i>Security Note</h6>
							<p class="small mb-0">Webhooks are processed using a signature verification system. Ensure you configure your <b>Secret Hash</b> or <b>Public Key</b> in the Admin Panel for each gateway.</p>
						</div>

						<h5 class="fw-bold mb-3">Webhook Endpoints</h5>
						<div class="table-responsive mb-4">
							<table class="table table-bordered align-middle">
								<thead class="bg-light">
									<tr><th>Gateway</th><th>Webhook URL</th></tr>
								</thead>
								<tbody>
									<tr>
										<td><span class="fw-bold">Aggregator (Provider) — Rail 1</span></td>
										<td><code><?php echo $web_http_host; ?>/users-monnify.php</code></td>
									</tr>
									<tr>
										<td><span class="fw-bold">Aggregator (Provider) — Rail 2</span></td>
										<td><code><?php echo $web_http_host; ?>/users-paystack.php</code></td>
									</tr>
									<tr>
										<td><span class="fw-bold">Aggregator (Provider) — Rail 3</span></td>
										<td><code><?php echo $web_http_host; ?>/users-flutterwave.php</code></td>
									</tr>
									<tr>
										<td><span class="fw-bold">Aggregator (Provider) — Rail 4</span></td>
										<td><code><?php echo $web_http_host; ?>/users-payvessel.php</code></td>
									</tr>
									<tr>
										<td><span class="fw-bold">Aggregator (Provider) — Rail 5</span></td>
										<td><code><?php echo $web_http_host; ?>/users-payhub.php</code></td>
									</tr>
								</tbody>
							</table>
						</div>

						<h3 class="fw-bold section-title mt-5">Manual Funding Notification</h3>
						<p>Use this endpoint to notify the admin after a manual bank transfer or deposit. This will create a pending transaction for review.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/fund-manual.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>amount</code></td><td>Yes</td><td>The amount deposited.</td></tr>
									<tr><td><code>gateway</code></td><td>No</td><td>Bank name or payment method used.</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Data Plans -->
				<div id="data-plans" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Fetch Data Plans</h3>
						<p>Use this endpoint to dynamically fetch all available networks and their specific plan codes (quantities) for your account level.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/data-plans.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive mb-4">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your account authentication key.</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-plans-form" onsubmit="runTest(event, '/web/api/data-plans.php', 'test-plans-form', 'test-plans-res')">
								<div class="row g-3">
									<div class="col-md-10">
										<input type="text" name="api_key" class="form-control" placeholder="Paste your API Key here" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-2">
										<button type="submit" class="btn btn-test w-100">Fetch</button>
									</div>
								</div>
							</form>
							<div id="test-plans-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Airtime -->
				<div id="airtime" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Airtime VTU</h3>
						<p>Seamlessly vend airtime for MTN, Airtel, Glo, and 9mobile.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/airtime.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>network</code></td><td>Yes</td><td><code>mtn</code>, <code>airtel</code>, <code>glo</code>, <code>9mobile</code></td></tr>
									<tr><td><code>amount</code></td><td>Yes</td><td>Numeric value (Minimum 100)</td></tr>
									<tr><td><code>phone_no</code></td><td>Yes</td><td>Recipient's 11-digit phone number</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-airtime-form" onsubmit="runTest(event, '/web/api/airtime.php', 'test-airtime-form', 'test-airtime-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Network</label>
										<select name="network" class="form-select">
											<option value="mtn">MTN</option>
											<option value="airtel">Airtel</option>
											<option value="glo">Glo</option>
											<option value="9mobile">9mobile</option>
										</select>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Phone Number</label>
										<input type="text" name="phone_no" class="form-control" placeholder="08012345678" required>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Amount (₦)</label>
										<input type="number" name="amount" class="form-control" placeholder="100" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Execute Purchase</button>
									</div>
								</div>
							</form>
							<div id="test-airtime-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Global Airtime (International Top-Up) -->
				<div id="global-airtime" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Global Airtime (International Top-Up)</h3>
						<p>Send instant mobile airtime across 170+ countries and 800+ international operators, settled directly from your NGN wallet with your Business tier discount.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/global-airtime.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Supported Actions (POST JSON)</h6>
						<div class="table-responsive mb-3">
							<table class="table param-table">
								<thead><tr><th>Action</th><th>Required Parameters</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>countries</code></td><td><code>api_key</code>, <code>action="countries"</code></td><td>Returns supported countries, ISO2 codes, dial prefixes, and currencies for the active route.</td></tr>
									<tr><td><code>operators</code></td><td><code>api_key</code>, <code>action="operators"</code>, <code>country</code></td><td>Lists mobile network operators for the given 2-letter ISO country code (e.g. <code>GH</code>, <code>GB</code>, <code>US</code>).</td></tr>
									<tr><td><code>products</code></td><td><code>api_key</code>, <code>action="products"</code>, <code>country</code>, <code>operator</code></td><td>Returns fixed packages or min/max send ranges along with your discounted NGN quotes.</td></tr>
									<tr><td><code>quote</code></td><td><code>api_key</code>, <code>action="quote"</code>, <code>face_ngn</code></td><td>Calculates exact Personal/Business discounted NGN price for a given face value.</td></tr>
									<tr><td><code>purchase</code></td><td><code>api_key</code>, <code>action="purchase"</code>, <code>country</code>, <code>operator</code>, <code>variation_code</code>, <code>phone</code>, optional <code>send_amount</code>, <code>request_key</code></td><td>Executes the international top-up, debits your NGN wallet at your discounted rate, and auto-refunds on upstream failure.</td></tr>
								</tbody>
							</table>
						</div>

						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out (Fetch Countries / Operators)</h5>
							<form id="test-global-airtime-form" onsubmit="runTest(event, '/web/api/global-airtime.php', 'test-global-airtime-form', 'test-global-airtime-res', true)">
								<div class="row g-3">
									<div class="col-md-4">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Action</label>
										<select name="action" class="form-select">
											<option value="countries">countries</option>
											<option value="operators">operators</option>
											<option value="products">products</option>
										</select>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Country ISO (for operators/products)</label>
										<input type="text" name="country" class="form-control" placeholder="e.g. GH, GB, US">
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Test Global Airtime API</button>
									</div>
								</div>
							</form>
							<div id="test-global-airtime-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Data Bundle -->
				<div id="data-bundle" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Data Bundle (Gifting)</h3>
						<p>Vend all types of data bundles including SME, Gifting, and Corporate Data.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/data.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>type</code></td><td>Yes</td><td><code>sme-data</code>, <code>shared-data</code>, <code>cg-data</code>, <code>dd-data</code></td></tr>
									<tr><td><code>network</code></td><td>Yes</td><td><code>mtn</code>, <code>airtel</code>, <code>glo</code>, <code>9mobile</code></td></tr>
									<tr><td><code>quantity</code></td><td>Yes</td><td>Plan Code (obtain from Fetch Data Plans API)</td></tr>
									<tr><td><code>phone_no</code></td><td>Yes</td><td>Recipient's 11-digit phone number</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-data-form" onsubmit="runTest(event, '/web/api/data.php', 'test-data-form', 'test-data-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Network</label>
										<select name="network" class="form-select">
											<option value="mtn">MTN</option>
											<option value="airtel">Airtel</option>
											<option value="glo">Glo</option>
											<option value="9mobile">9mobile</option>
										</select>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Data Type</label>
										<select name="type" class="form-select">
											<option value="sme-data">SME Data</option>
											<option value="shared-data">Shared Data</option>
											<option value="cg-data">CG Data</option>
											<option value="dd-data">Direct Data</option>
										</select>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Plan Code</label>
										<input type="text" name="quantity" class="form-control" placeholder="e.g. 1000" required>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Phone Number</label>
										<input type="text" name="phone_no" class="form-control" placeholder="08012345678" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Purchase Data</button>
									</div>
								</div>
							</form>
							<div id="test-data-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Cable TV -->
				<div id="cable-tv" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Cable TV API</h3>
						<p>Renew subscriptions for DSTV, GOTV, and Startimes.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/cable.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>type</code></td><td>Yes</td><td><code>dstv</code>, <code>gotv</code>, <code>startimes</code></td></tr>
									<tr><td><code>package</code></td><td>Yes</td><td>Package Plan Code</td></tr>
									<tr><td><code>iuc_number</code></td><td>Yes</td><td>Smartcard or IUC number</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-cable-form" onsubmit="runTest(event, '/web/api/cable.php', 'test-cable-form', 'test-cable-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Provider Type</label>
										<select name="type" class="form-select">
											<option value="dstv">DSTV</option>
											<option value="gotv">GOTV</option>
											<option value="startimes">StarTimes</option>
										</select>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">IUC/SmartCard Number</label>
										<input type="text" name="iuc_number" class="form-control" placeholder="1023456789" required>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Package Code</label>
										<input type="text" name="package" class="form-control" placeholder="e.g. gotv-max" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Execute Payment</button>
									</div>
								</div>
							</form>
							<div id="test-cable-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Electricity -->
				<div id="electricity" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Electricity API</h3>
						<p>Pay electricity bills and receive meter tokens instantly.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/electric.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>provider</code></td><td>Yes</td><td>Disco name (e.g. <code>ikedc</code>, <code>ekedc</code>, <code>aedc</code>)</td></tr>
									<tr><td><code>type</code></td><td>Yes</td><td><code>prepaid</code> or <code>postpaid</code></td></tr>
									<tr><td><code>amount</code></td><td>Yes</td><td>Minimum 1000</td></tr>
									<tr><td><code>meter_number</code></td><td>Yes</td><td>Customer's meter number</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-electric-form" onsubmit="runTest(event, '/web/api/electric.php', 'test-electric-form', 'test-electric-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Disco Provider</label>
										<select name="provider" class="form-select">
											<option value="ikedc">IKEDC</option>
											<option value="ekedc">EKEDC</option>
											<option value="aedc">AEDC</option>
											<option value="ibedc">IBEDC</option>
											<option value="jedc">JEDC</option>
										</select>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Meter Type</label>
										<select name="type" class="form-select">
											<option value="prepaid">Prepaid</option>
											<option value="postpaid">Postpaid</option>
										</select>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Meter Number</label>
										<input type="text" name="meter_number" class="form-control" placeholder="14123456789" required>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Amount (₦)</label>
										<input type="number" name="amount" class="form-control" placeholder="1000" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Pay Bill</button>
									</div>
								</div>
							</form>
							<div id="test-electric-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Exam PINs -->
				<div id="exam-pins" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Exam PIN API</h3>
						<p>Generate result checker pins for WAEC, NECO, and NABTEB.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/exam.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>type</code></td><td>Yes</td><td><code>waec</code>, <code>neco</code>, <code>nabteb</code>, <code>jamb</code>, <code>nbais</code>, <code>examinify</code></td></tr>
									<tr><td><code>quantity</code></td><td>Yes</td><td>Number of pins required</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-exam-form" onsubmit="runTest(event, '/web/api/exam.php', 'test-exam-form', 'test-exam-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-3">
										<label class="small fw-bold">Exam Type</label>
										<select name="type" class="form-select">
											<option value="waec">WAEC</option>
											<option value="neco">NECO</option>
											<option value="nabteb">NABTEB</option>
											<option value="jamb">JAMB</option>
											<option value="nbais">NBAIS</option>
											<option value="examinify">EXAMINIFY</option>
										</select>
									</div>
									<div class="col-md-3">
										<label class="small fw-bold">Quantity</label>
										<input type="number" name="quantity" class="form-control" value="1" min="1" max="5" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Generate PINs</button>
									</div>
								</div>
							</form>
							<div id="test-exam-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Bulk SMS -->
				<div id="bulksms" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Bulk SMS API</h3>
						<p>Send customized text messages to any Nigerian network with high delivery rates.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/sms.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>network</code></td><td>Yes</td><td>Recipient network (mtn, airtel, etc.)</td></tr>
									<tr><td><code>phone_number</code></td><td>Yes</td><td>11-digit phone number</td></tr>
									<tr><td><code>sender_id</code></td><td>Yes</td><td>Max 11 characters alphanumeric</td></tr>
									<tr><td><code>message</code></td><td>Yes</td><td>UTF-8 encoded message text</td></tr>
									<tr><td><code>type</code></td><td>Yes</td><td><code>plain</code> or <code>flash</code></td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-sms-form" onsubmit="runTest(event, '/web/api/sms.php', 'test-sms-form', 'test-sms-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Network</label>
										<select name="network" class="form-select">
											<option value="mtn">MTN</option>
											<option value="airtel">Airtel</option>
											<option value="glo">Glo</option>
											<option value="9mobile">9mobile</option>
										</select>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Sender ID</label>
										<input type="text" name="sender_id" class="form-control" placeholder="PHILMORE" maxlength="11" required>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Recipient</label>
										<input type="text" name="phone_number" class="form-control" placeholder="08012345678" required>
									</div>
									<div class="col-12">
										<label class="small fw-bold">Message</label>
										<textarea name="message" class="form-control" rows="3" placeholder="Hello from API!" required></textarea>
									</div>
									<input type="hidden" name="type" value="plain">
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Send SMS</button>
									</div>
								</div>
							</form>
							<div id="test-sms-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Betting -->
				<div id="betting" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Betting Wallet Funding</h3>
						<p>Instantly fund customer wallets for all major sports betting platforms.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/betting.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>provider</code></td><td>Yes</td><td>e.g. <code>bet9ja</code>, <code>betking</code>, <code>1xbet</code></td></tr>
									<tr><td><code>customer_id</code></td><td>Yes</td><td>Customer's User ID on the platform</td></tr>
									<tr><td><code>amount</code></td><td>Yes</td><td>Amount to fund</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-betting-form" onsubmit="runTest(event, '/web/api/betting.php', 'test-betting-form', 'test-betting-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Provider</label>
										<select name="provider" class="form-select">
											<option value="bet9ja">Bet9ja</option>
											<option value="betking">BetKing</option>
											<option value="1xbet">1xBet</option>
											<option value="sportybet">SportyBet</option>
										</select>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Customer ID</label>
										<input type="text" name="customer_id" class="form-control" placeholder="1234567" required>
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Amount (₦)</label>
										<input type="number" name="amount" class="form-control" placeholder="500" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Fund Wallet</button>
									</div>
								</div>
							</form>
							<div id="test-betting-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Gift Cards -->
				<div id="gift-card" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Gift Card API</h3>
						<p>Purchase and manage gift cards from over 2,000 brands globally.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/gift-card.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>action</code></td><td>Yes</td><td><code>list_products</code>, <code>purchase</code>, <code>my_cards</code></td></tr>
									<tr><td><code>product_id</code></td><td>No</td><td>Required for <code>purchase</code></td></tr>
									<tr><td><code>amount</code></td><td>No</td><td>Amount in USD (Required for <code>purchase</code>)</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Virtual Cards -->
				<div id="virtual-card" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Virtual Card API</h3>
						<p>Issue and fund premium USD Virtual Cards for global payments.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/virtual-card.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>action</code></td><td>Yes</td><td><code>list_cards</code>, <code>issue</code>, <code>fund</code>, <code>reveal</code></td></tr>
									<tr><td><code>product_id</code></td><td>No</td><td>Required for <code>issue</code></td></tr>
									<tr><td><code>amount_usd</code></td><td>No</td><td>Required for <code>issue</code> (Min $5) or <code>fund</code></td></tr>
									<tr><td><code>pin</code></td><td>No</td><td>Required for <code>reveal</code></td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Print Hub API -->
				<div id="printhub" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Print Hub &amp; Recharge Card EPINs</h3>
						<p>Generate printable EPINs for Data bundles and Airtime recharge cards in bulk.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/databundle-card.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Data Bundle Card Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key (sent via GET)</td></tr>
									<tr><td><code>network</code></td><td>Yes</td><td>Network Name (mtn, airtel, etc.)</td></tr>
									<tr><td><code>data_type</code></td><td>Yes</td><td><code>sme-data</code>, <code>cg-data</code>, <code>airtime</code>, etc.</td></tr>
									<tr><td><code>plan_code</code></td><td>Yes</td><td>The plan identifier code</td></tr>
									<tr><td><code>quantity</code></td><td>Yes</td><td>Number of pins (1-40)</td></tr>
								</tbody>
							</table>
						</div>

						<h5 class="fw-bold mt-4 mb-2">Recharge Card EPIN Printing</h5>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/card.php</span>
						</div>
						<p class="small text-muted">JSON body: <code>api_key</code>, <code>network</code> (<code>mtn</code>, <code>airtel</code>, <code>glo</code>, <code>9mobile</code>), <code>type</code> (<code>100</code>, <code>200</code>, <code>500</code>, <code>1000</code>), <code>quantity</code> (1–40), and optional <code>card_name</code> (business name printed on slip).</p>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-print-form" onsubmit="runTest(event, '/web/api/databundle-card.php', 'test-print-form', 'test-print-res', true)">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Network</label>
										<select name="network" class="form-select">
											<option value="mtn">MTN</option>
											<option value="airtel">Airtel</option>
										</select>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Type</label>
										<select name="data_type" class="form-select">
											<option value="sme-data">SME Data</option>
											<option value="cg-data">CG Data</option>
										</select>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Plan Code</label>
										<input type="text" name="plan_code" class="form-control" placeholder="e.g. 1gb" required>
									</div>
									<div class="col-md-4">
										<label class="small fw-bold">Qty (1-40)</label>
										<input type="number" name="quantity" class="form-control" value="1" min="1" max="40" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Generate EPINs</button>
									</div>
								</div>
							</form>
							<div id="test-print-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Plan Catalogs & Rates -->
				<div id="plan-catalogs" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Plan Catalogs, Networks &amp; Charges</h3>
						<p>Retrieve active plan prices for your Business tier, detect mobile network operators, and fetch platform deposit fees or FX rates.</p>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Endpoint</th><th>Method</th><th>Parameters</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>/web/api/airtime-plans.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Active airtime discounts and network status.</td></tr>
									<tr><td><code>/web/api/cable-plans.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Cable TV providers and bouquet pricing.</td></tr>
									<tr><td><code>/web/api/electric-plans.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Electricity DISCOs and commissions.</td></tr>
									<tr><td><code>/web/api/betting-plans.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Supported betting providers and discounts.</td></tr>
									<tr><td><code>/web/api/exam-plans.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Exam PIN providers (WAEC, NECO, NABTEB) and pricing.</td></tr>
									<tr><td><code>/web/api/sms-plans.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Bulk SMS unit rates.</td></tr>
									<tr><td><code>/web/api/card-plans.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Recharge card printing denominations and pricing.</td></tr>
									<tr><td><code>/web/api/databundle-card-plans.php</code></td><td><span class="badge-method badge-get">GET</span></td><td><code>api_key</code></td><td>PrintHub data bundle card plans.</td></tr>
									<tr><td><code>/web/api/sms-sender-ids.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>List approved Bulk SMS sender IDs for your account.</td></tr>
									<tr><td><code>/web/api/submit-sender-id.php</code></td><td><span class="badge-method badge-post">POST</span></td><td><code>api_key</code>, <code>sender_id</code>, <code>sample_message</code></td><td>Submit a new Bulk SMS sender ID for approval.</td></tr>
									<tr><td><code>/web/api/identify-network.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>phone</code> (comma-separated)</td><td>Detect Nigerian carrier (MTN, Airtel, Glo, 9mobile) from MSISDN(s).</td></tr>
									<tr><td><code>/web/api/get-charges.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Funding gateway percentage charges.</td></tr>
									<tr><td><code>/web/api/platform-banks.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Vendor bank accounts for manual wallet funding.</td></tr>
									<tr><td><code>/web/api/funding-config.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Enabled funding methods and gateway public config.</td></tr>
									<tr><td><code>/web/api/exchange-rate.php</code></td><td><span class="badge-method badge-get">GET</span></td><td><code>from</code>, <code>to</code>, <code>type</code></td><td>Current FX / gift-card conversion rates.</td></tr>
									<tr><td><code>/web/api/site-info.php</code></td><td><span class="badge-method badge-get">GET</span></td><td>—</td><td>Public vendor branding, support contact, and site metadata.</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Recipient & Meter Verification -->
				<div id="verification-endpoints" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Recipient, Meter &amp; Limit Verification</h3>
						<p>Validate smartcard/IUC numbers, electricity meters, betting customer IDs, bank accounts, and daily abuse limits before submitting purchases.</p>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Endpoint</th><th>Method</th><th>Parameters (JSON POST)</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>/web/api/verify-bank.php</code></td><td><span class="badge-method badge-post">POST</span></td><td><code>api_key</code>, <code>bank_code</code>, <code>account_number</code></td><td>Resolve Nigerian bank account holder name and <code>enquiry_id</code>.</td></tr>
									<tr><td><code>/web/api/verify-cable.php</code></td><td><span class="badge-method badge-post">POST</span></td><td><code>api_key</code>, <code>type</code> (<code>dstv</code>/<code>gotv</code>/<code>startimes</code>), <code>iuc_number</code></td><td>Verify decoder smartcard/IUC owner name and bouquet status.</td></tr>
									<tr><td><code>/web/api/verify-electric.php</code></td><td><span class="badge-method badge-post">POST</span></td><td><code>api_key</code>, <code>provider</code>, <code>type</code> (<code>prepaid</code>/<code>postpaid</code>), <code>meter_number</code></td><td>Verify electricity meter number and customer name/address.</td></tr>
									<tr><td><code>/web/api/verify-betting.php</code></td><td><span class="badge-method badge-post">POST</span></td><td><code>api_key</code>, <code>provider</code>, <code>customer_id</code></td><td>Verify sportsbook wallet customer ID before funding.</td></tr>
									<tr><td><code>/web/api/check-limit.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code>, <code>type</code>, <code>id</code></td><td>Check whether a recipient ID has hit the platform daily purchase limit.</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Wallet Transfers & Checkout -->
				<div id="wallet-transfers-api" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Bank Transfer (Withdrawal), Checkout &amp; Coins</h3>
						<p>Disburse funds from your wallet to external Nigerian bank accounts, create online payment checkouts, verify deposits, and convert VTU reward coins.</p>

						<h5 class="fw-bold mt-3 mb-2">1. Wallet-to-Bank Transfer</h5>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/withdrawal.php</span>
						</div>
						<p class="small text-muted">JSON body: <code>api_key</code>, <code>bank_code</code>, <code>account_number</code>, <code>account_name</code>, <code>amount</code>, <code>pin</code>, plus optional <code>narration</code>, <code>enquiry_id</code>, <code>request_key</code>, and step-up <code>totp_code</code> or <code>otp_code</code> (when prompted with <code>code: "totp_required"</code> or <code>"otp_required"</code>).</p>

						<h5 class="fw-bold mt-4 mb-2">2. Payment Gateway Checkout &amp; Verification</h5>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Endpoint</th><th>Method</th><th>Parameters</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>/web/api/create-checkout.php</code></td><td><span class="badge-method badge-get">GET</span></td><td><code>api_key</code>, <code>amount</code>, <code>gateway</code>/<code>provider</code>, <code>reference</code>, <code>fee_mode</code></td><td>Initialize Monnify/Paystack/Flutterwave/Beewave/PayHub checkout session.</td></tr>
									<tr><td><code>/web/api/payhub-checkout.php</code></td><td><span class="badge-method badge-get">GET</span></td><td><code>api_key</code>, <code>amount</code>, <code>reference</code></td><td>Generate a dedicated PayHub card/transfer checkout URL.</td></tr>
									<tr><td><code>/web/api/verify-funding.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code>, <code>reference</code> (or <code>tx_ref</code>), <code>gateway</code></td><td>Verify and credit a completed gateway funding reference.</td></tr>
									<tr><td><code>/web/api/coin-conversion.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code>; POST adds <code>action=submit</code>, <code>points</code></td><td>Check VTU coin balance/rate or convert coins into wallet balance.</td></tr>
									<tr><td><code>/web/api/contacts.php</code></td><td><span class="badge-method badge-post">POST</span></td><td><code>api_key</code>, <code>action</code> (<code>list</code>, <code>add</code>, <code>delete</code>), <code>name</code>, <code>phone</code>, <code>id</code></td><td>Manage saved beneficiary phone numbers.</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- History, Limits & Referrals -->
				<div id="transactions-history" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Transactions, Batches, Points &amp; Referrals</h3>
						<p>Query paginated transaction history, batch execution status, VTU points ledger, and referral earnings.</p>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Endpoint</th><th>Method</th><th>Parameters</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>/web/api/transactions.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code>, <code>limit</code> (1–100), <code>offset</code></td><td>Paginated transaction history with structured receipt fields.</td></tr>
									<tr><td><code>/web/api/batch-status.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code>, <code>batch_number</code></td><td>Retrieve all line items and statuses for a bulk batch reference.</td></tr>
									<tr><td><code>/web/api/points-history.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code>, <code>limit</code>, <code>offset</code></td><td>Paginated VTU loyalty coin/point ledger.</td></tr>
									<tr><td><code>/web/api/referral.php</code></td><td><span class="badge-method badge-get">GET/POST</span></td><td><code>api_key</code></td><td>Referral code, referred users count, and earned bonus summary.</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- NIN Card Print -->
				<div id="nin-card" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">NIN Slip Lookup &amp; Print</h3>
						<p>Verify an 11-digit National Identification Number (NIN) and generate printable slip data.</p>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/nin-card.php</span>
						</div>
						<p class="small text-muted">JSON body: <code>api_key</code>, <code>nin</code> (11 digits). Returns demographic identity payload, transaction reference, and fee charged.</p>
					</div>
				</div>

				<!-- Global Fintech, FX & eSIM -->
				<div id="global-fintech-api" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Global Fintech, Multi-Currency, Tuition, eSIM &amp; POS</h3>
						<p>Access cross-border payouts, multi-currency payment links, live FX quotes, global tuition settlement, travel eSIM provisioning, and POS hardware requests. All endpoints accept POST JSON with <code>api_key</code>, <code>action</code>, and transaction <code>pin</code> (for state-changing actions).</p>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Endpoint</th><th>Actions</th><th>Key Parameters</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>/web/api/finpay.php</code></td><td><code>info</code>, <code>fx_quote</code>, <code>create_va</code>, <code>create_payment_link</code>, <code>verify_collection</code>, <code>submit_wire</code>, <code>submit_china</code>, <code>submit_stablecoin</code></td><td><code>amount</code>/<code>amount_usd</code>, <code>source_currency</code>, <code>destination_currency</code>, <code>recipient_name</code>, <code>recipient_account</code>, <code>recipient_bank</code>, <code>recipient_country</code>, <code>wallet_address</code>, <code>network</code>, <code>bvn</code>, <code>request_key</code>, <code>pin</code></td><td>FinPay multi-currency accounts, collection links, wire/China/stablecoin payouts.</td></tr>
									<tr><td><code>/web/api/receive.php</code></td><td><code>create</code></td><td><code>api_key</code>, <code>action=create</code>, <code>amount</code>, <code>payer_email</code></td><td>Generate a shareable USD/multi-currency payment collection link.</td></tr>
									<tr><td><code>/web/api/live-rates.php</code></td><td><code>quote</code></td><td><code>api_key</code>, <code>action=quote</code>, <code>from</code>, <code>to</code>, <code>amount</code></td><td>Fetch real-time cross-currency conversion quotes.</td></tr>
									<tr><td><code>/web/api/intl-transfer.php</code></td><td><code>info</code>, <code>quote</code>, <code>create_va</code>, <code>submit</code></td><td><code>amount_usd</code>, <code>currency</code>, <code>recipient_country</code>, <code>recipient_name</code>, <code>recipient_account</code>, <code>service</code>, <code>network</code>, <code>bvn</code>, <code>request_key</code>, <code>pin</code></td><td>Send Money Abroad &amp; cross-border remittance rails.</td></tr>
									<tr><td><code>/web/api/tuition.php</code></td><td><code>info</code>, <code>submit</code></td><td><code>university</code>, <code>student_name</code>, <code>student_id</code>, <code>fee_type</code>, <code>settlement_currency</code>, <code>amount_usd</code>, <code>request_key</code>, <code>pin</code></td><td>Pay international school and university tuition fees.</td></tr>
									<tr><td><code>/web/api/esim.php</code></td><td><code>info</code>, <code>submit</code></td><td><code>plan_id</code>, <code>plan</code>, <code>email</code>, <code>request_key</code>, <code>pin</code></td><td>Purchase international travel eSIM QR profiles.</td></tr>
									<tr><td><code>/web/api/global-airtime.php</code></td><td><code>info</code>, <code>countries</code>, <code>operators</code>, <code>products</code>, <code>quote</code>, <code>purchase</code></td><td><code>country</code>, <code>operator</code>, <code>variation_code</code>, <code>phone</code>, <code>send_amount</code>, <code>request_key</code>, <code>pin</code></td><td>International mobile airtime top-ups across 170+ countries settled in NGN.</td></tr>
									<tr><td><code>/web/api/pos-request.php</code></td><td><code>info</code>, <code>submit</code></td><td><code>business_name</code>, <code>contact_phone</code>, <code>device_type</code>, <code>quantity</code> (1–20), <code>delivery_address</code>, <code>request_key</code>, <code>pin</code></td><td>Request Android or mPOS merchant terminals.</td></tr>
									<tr><td><code>/web/api/virtual-card-info.php</code></td><td>GET/POST</td><td><code>api_key</code></td><td>List issued v2 virtual cards (masked PAN, expiry, balance, status).</td></tr>
									<tr><td><code>/web/api/virtual-card-v2.php</code></td><td>POST</td><td><code>api_key</code>, card action payload</td><td>Next-generation virtual card operations (active when worker flag enabled).</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Crypto Hub & Swaps -->
				<div id="crypto-api" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Crypto Hub, Invoices &amp; Swaps</h3>
						<p>Manage crypto wallets, live quotes, instant buy/sell/swap desks, and BlockPayne crypto payment invoices.</p>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/crypto.php</span>
						</div>
						<p class="small text-muted">Supported <code>action</code> values: <code>get_currencies</code>, <code>sync_currencies</code>, <code>get_rate</code>, <code>get_a2p_rate</code>, <code>get_wallets</code>, <code>coins</code>, <code>accepted_currencies</code>, <code>history</code>, <code>create_invoice</code>, <code>bp_deposit</code>, <code>bp_verify</code>, <code>a2p_buy</code>, <code>a2p_desk</code>, <code>a2p_swap</code>, <code>p2a_sell</code>, <code>swap</code>. Pass <code>api_key</code>, <code>asset</code>/<code>from</code>/<code>to</code>, <code>amount</code>, <code>reference</code>, and <code>pin</code> where required. Web checkout companion: <code>/web/api/crypto-buysell.php</code>.</p>
					</div>
				</div>

				<!-- AI Assistant Service -->
				<div id="ai-service" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">AI Assistant Service</h3>
						<p>Integrate our powerful, intelligent AI directly into your own websites and applications. The AI can answer VTU queries, help with technical troubleshooting, or serve as a general assistant for your users.</p>

						<div class="alert alert-info border-0 rounded-4 mb-4">
							<h6 class="fw-bold mb-1"><i class="bi bi-wallet2 me-2"></i>Billing & Cost</h6>
							<p class="small mb-0">Unlike the Mobile App which uses a separate AI Tokens balance, this API endpoint deducts the cost directly from your <b>Main Wallet Balance</b>. The standard cost is <b>₦<?php echo (float)(isset($get_vendor_details['ai_per_tx_cost']) ? $get_vendor_details['ai_per_tx_cost'] : getSuperAdminOption('ai_price_per_request', '5')); ?></b> per successful request.</p>
						</div>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/ai-chat.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters (JSON)</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>prompt</code></td><td>Yes</td><td>The message or question you want to send to the AI.</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-ai-form" onsubmit="runTest(event, '/web/api/ai-chat.php', 'test-ai-form', 'test-ai-res')">
								<div class="row g-3">
									<div class="col-md-12">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-12">
										<label class="small fw-bold">Your Prompt</label>
										<textarea name="prompt" class="form-control" rows="3" placeholder="e.g. What is the current price for 1GB MTN SME?" required></textarea>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test w-100"><i class="bi bi-robot me-2"></i> Send to AI Engine</button>
									</div>
								</div>
							</form>
							<div id="test-ai-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Mobile APP API -->
				<div id="mobile-app" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Mobile APK Integration</h3>
						<p>Use these endpoints to build a native mobile application (Android/iOS) for your platform. These endpoints support registration, login, and profile management.</p>

						<div class="alert alert-info py-3 border-0 rounded-4 shadow-sm mb-4">
							<h6 class="fw-bold"><i class="bi bi-rocket-takeoff me-2"></i>Futuristic Mobile Architecture</h6>
							<p class="small mb-3">Our mobile API is designed for **Futuristic UI/UX** layouts. It supports glassmorphism designs, real-time shimmer animations, and biometric security.</p>
							<ul class="small mb-0">
								<li><a href="/web/api/MOBILE_APP_SPEC.md" target="_blank" class="fw-bold">Full Mobile API Spec (v2.0)</a></li>
								<li><a href="/web/api/MOBILE_APP_ANDROID_STUDIO.md" target="_blank" class="fw-bold">Android Studio Local Setup Guide</a></li>
								<li class="mt-2 text-primary"><b>New:</b> Professional Kotlin Source Code (DGV6.7-Futuristic) is now available in <code>/DG6-Android</code> for GitHub compilation.</li>
							</ul>
						</div>

						<h5 class="fw-bold mt-4 mb-3">1. Registration</h5>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/register.php</span>
						</div>
						<p class="small text-muted">Parameters: <code>user</code>, <code>pass</code>, <code>first</code>, <code>last</code>, <code>email</code>, <code>phone</code>, <code>address</code>.</p>

						<h5 class="fw-bold mt-4 mb-3">2. Login (Bearer App Token)</h5>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/login.php</span>
						</div>
						<p class="small text-muted">Parameters: <code>user</code>, <code>pass</code>. Restricted to Personal accounts. Returns a revocable <code>app_token</code> (or prompts for <code>/web/api/login-otp.php</code> when login OTP is enabled). Send <code>Authorization: Bearer &lt;app_token&gt;</code> (or <code>X-App-Token</code>) on subsequent mobile API requests; raw <code>api_key</code> values are not issued to mobile clients.</p>

						<h5 class="fw-bold mt-4 mb-3">3. Biometric Verification</h5>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/biometric.php?action=verify_mobile_login</span>
						</div>
						<p class="small text-muted">Used for native mobile app login. Requires <code>Authorization: Bearer &lt;app_token&gt;</code> header and <code>username</code>.</p>

						<h5 class="fw-bold mt-4 mb-3">4. Unified Services Fetcher</h5>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/services.php</span>
						</div>
						<p class="small text-muted">Requires <code>Authorization: Bearer &lt;app_token&gt;</code> (for mobile Personal accounts) or an approved Business <code>api_key</code>. Returns all enabled services and their corresponding plan lists for the dashboard.</p>

						<h5 class="fw-bold mt-4 mb-3">5. KYC Identity Verification</h5>
						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/kyc.php</span>
						</div>
						<p class="small text-muted">Used for KYC status and identity document submission. Requires <code>Authorization: Bearer &lt;app_token&gt;</code> (or an approved Business <code>api_key</code>) and supports <code>multipart/form-data</code> file uploads.</p>

						<h5 class="fw-bold mt-4 mb-3">6. Payment Gateway Webhooks</h5>
						<p class="small text-muted">Use these URLs in your gateway provider dashboards. They automatically credit user wallets upon successful payment notifications.</p>

						<div class="table-responsive">
							<table class="table table-sm small table-bordered">
								<thead class="bg-light">
									<tr><th>Provider</th><th>Webhook URL</th><th>Security Method</th></tr>
								</thead>
								<tbody>
									<tr>
										<td>Aggregator (Provider) — Rail 3</td>
										<td><code><?php echo $web_http_host; ?>/users-flutterwave.php</code></td>
										<td>HTTP_VERIF_HASH</td>
									</tr>
									<tr>
										<td>Aggregator (Provider) — Rail 2</td>
										<td><code><?php echo $web_http_host; ?>/users-paystack.php</code></td>
										<td>X-Paystack-Signature</td>
									</tr>
									<tr>
										<td>Aggregator (Provider) — Rail 1</td>
										<td><code><?php echo $web_http_host; ?>/users-monnify.php</code></td>
										<td>monnify-signature</td>
									</tr>
									<tr>
										<td>Aggregator (Provider) — Rail 5</td>
										<td><code><?php echo $web_http_host; ?>/users-payhub.php</code></td>
										<td>Secret Hash Verification</td>
									</tr>
								</tbody>
							</table>
						</div>

						<h5 class="fw-bold mt-4 mb-3">7. Mobile Account, Security &amp; Onboarding Endpoints</h5>
						<div class="table-responsive">
							<table class="table table-sm small table-bordered">
								<thead class="bg-light">
									<tr><th>Endpoint</th><th>Purpose</th><th>Key Parameters</th></tr>
								</thead>
								<tbody>
									<tr><td><code>/web/api/app-update.php</code></td><td>Latest mobile APK/iOS build metadata</td><td>—</td></tr>
									<tr><td><code>/web/api/mobile-home.php</code></td><td>Home dashboard summary &amp; quick services</td><td><code>api_key</code> / Bearer token</td></tr>
									<tr><td><code>/web/api/account-settings.php</code></td><td>Update profile details &amp; account preferences</td><td><code>firstname</code>, <code>lastname</code>, <code>home_address</code>, <code>pin</code></td></tr>
									<tr><td><code>/web/api/set-pin.php</code></td><td>Create or rotate 4-digit transaction PIN</td><td><code>api_key</code>, <code>pin</code>, <code>current_pin</code>/<code>old_pin</code></td></tr>
									<tr><td><code>/web/api/totp-setup.php</code></td><td>Authenticator TOTP enrollment &amp; verification</td><td><code>api_key</code>, <code>action</code>, <code>totp_code</code>, <code>email_code</code>, <code>pin</code></td></tr>
									<tr><td><code>/web/api/security-quest.php</code></td><td>Manage security recovery question</td><td><code>action</code>, <code>quest_id</code>, <code>answer</code>, <code>password</code></td></tr>
									<tr><td><code>/web/api/register-device.php</code></td><td>Register FCM push notification token</td><td><code>api_key</code>, <code>fcm_token</code></td></tr>
									<tr><td><code>/web/api/refresh-token.php</code></td><td>Rotate active mobile Bearer token</td><td><code>app_token</code></td></tr>
									<tr><td><code>/web/api/logout.php</code></td><td>Revoke active mobile session token</td><td>Bearer token</td></tr>
									<tr><td><code>/web/api/forgot-password.php</code></td><td>Password reset OTP &amp; confirmation</td><td><code>user</code>/<code>username</code>, <code>otp</code>, <code>new_password</code></td></tr>
									<tr><td><code>/web/api/send-reg-otp.php</code>, <code>/web/api/register-otp.php</code>, <code>/web/api/verify-reg-otp.php</code></td><td>Registration email/SMS OTP verification flow</td><td><code>email</code>/<code>user</code>, <code>registration_token</code>, <code>otp</code></td></tr>
									<tr><td><code>/web/api/share-fund-otp.php</code></td><td>Step-up OTP challenge for Share Fund transfers</td><td><code>api_key</code>, <code>user</code>, <code>amount</code>, <code>pin</code></td></tr>
									<tr><td><code>/web/api/theme.php</code></td><td>Vendor mobile UI theme configuration</td><td>—</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Auxiliary Webhooks, USSD & KYC -->
				<div id="auxiliary-endpoints" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Webhooks, USSD &amp; Identity Callbacks</h3>
						<p>Dedicated gateway webhook receivers, VoveID KYC session initialization, and SIM-server / USSD fulfillment bridges.</p>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Endpoint</th><th>Method</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>/web/api/voveid-session.php</code> &amp; <code>/web/api/voveid-webhook.php</code></td><td><span class="badge-method badge-post">POST</span></td><td>Create VoveID liveness/ID session (<code>api_key</code>) and receive verification webhooks.</td></tr>
									<tr><td><code>/web/api/monnify-webhook.php</code>, <code>/web/api/paystack-webhook.php</code>, <code>/web/api/flutterwave_webhook.php</code>, <code>/web/api/beewave-webhook.php</code></td><td><span class="badge-method badge-post">POST</span></td><td>Signed API-namespace payment gateway webhook callbacks.</td></tr>
									<tr><td><code>/web/api/endpoint.php</code></td><td><span class="badge-method badge-post">POST</span></td><td>EPIN/SMS modem fulfillment bridge (<code>action</code>, <code>secret</code>, <code>sender</code>, <code>message</code>).</td></tr>
									<tr><td><code>/web/api/ussd-endpoint.php</code></td><td><span class="badge-method badge-post">POST</span></td><td>USSD gateway session handler (<code>session_id</code>, <code>session_msisdn</code>, <code>session_msg</code>, <code>session_operation</code>).</td></tr>
									<tr><td><code>/web/api/ai-budgeting.php</code></td><td><span class="badge-method badge-get">GET</span> / <span class="badge-method badge-post">POST</span></td><td>30-day spend summary, savings forecast, and burn-rate analytics (<code>api_key</code>; Standalone edition).</td></tr>
									<tr><td><code>/web/api/batch-list.php</code></td><td><span class="badge-method badge-get">GET</span> / <span class="badge-method badge-post">POST</span></td><td>List bulk transaction batch numbers for the account (<code>api_key</code>; Standalone edition).</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- BVN Verification API -->
				<div id="bvn-verify" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">BVN Verification</h3>
						<p>Verify any Bank Verification Number (BVN) and retrieve associated identity information instantly.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-post">POST</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/bvn-verify.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>bvn</code></td><td>Yes</td><td>11-digit Bank Verification Number</td></tr>
								</tbody>
							</table>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Response</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Field</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>status</code></td><td><span class="text-success fw-bold">success</span> / <span class="text-danger fw-bold">failed</span></td></tr>
									<tr><td><code>firstname</code></td><td>First name on BVN</td></tr>
									<tr><td><code>middlename</code></td><td>Middle name on BVN</td></tr>
									<tr><td><code>lastname</code></td><td>Last name on BVN</td></tr>
									<tr><td><code>date_of_birth</code></td><td>Date of birth</td></tr>
									<tr><td><code>gender</code></td><td>Male / Female</td></tr>
									<tr><td><code>phone</code></td><td>Registered phone number</td></tr>
									<tr><td><code>bank_of_enrolment</code></td><td>Bank where BVN was registered</td></tr>
									<tr><td><code>level_of_account</code></td><td>Account level</td></tr>
									<tr><td><code>fee_charged</code></td><td>Amount deducted from wallet</td></tr>
									<tr><td><code>reference</code></td><td>Unique transaction reference</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<!-- Requery API -->
				<div id="requery" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Requery Transaction</h3>
						<p>Verify the final status of a transaction using the reference identifier.</p>

						<div class="endpoint-box">
							<span class="badge-method badge-get">GET</span>
							<span class="endpoint-url"><?php echo $web_http_host; ?>/web/api/requery.php</span>
						</div>

						<h6 class="fw-bold small text-muted text-uppercase mb-3">Parameters</h6>
						<div class="table-responsive">
							<table class="table param-table">
								<thead><tr><th>Parameter</th><th>Required</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><code>api_key</code></td><td>Yes</td><td>Your API Key</td></tr>
									<tr><td><code>reference</code></td><td>Yes</td><td>The <code>ref</code> returned in the initial purchase response.</td></tr>
								</tbody>
							</table>
						</div>

						<!-- Test Section -->
						<div class="test-section">
							<h5><i class="bi bi-play-circle-fill text-primary"></i> Try it out</h5>
							<form id="test-requery-form" onsubmit="runTest(event, '/web/api/requery.php', 'test-requery-form', 'test-requery-res')">
								<div class="row g-3">
									<div class="col-md-6">
										<label class="small fw-bold">API Key</label>
										<input type="text" name="api_key" class="form-control" required value="<?php echo $is_api_key_unlocked ? htmlspecialchars((string)($get_logged_user_details['api_key'] ?? ''), ENT_QUOTES, 'UTF-8') : ''; ?>">
									</div>
									<div class="col-md-6">
										<label class="small fw-bold">Transaction Reference</label>
										<input type="text" name="reference" class="form-control" placeholder="TRX_123456789" required>
									</div>
									<div class="col-12 mt-4">
										<button type="submit" class="btn btn-test">Verify Status</button>
									</div>
								</div>
							</form>
							<div id="test-requery-res" class="test-response">
								<pre><code class="language-json"></code></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Response Codes -->
				<div id="status-codes" class="card card-api">
					<div class="card-body">
						<h3 class="fw-bold section-title">Standard Response Codes</h3>
						<p>All API responses follow this consistent structure to make integration easier.</p>

						<pre class="position-relative"><button class="copy-btn" onclick="copyText('JSON copied', this.nextElementSibling.innerText)"><i class="bi bi-clipboard"></i></button><code>{
  "status": "success",
  "ref": "TRX_87654321",
  "desc": "Transaction Successful",
  "amount": "500.00",
  "balance_after": "4500.00"
}</code></pre>

						<h6 class="fw-bold small text-muted text-uppercase mb-3 mt-4">Status Definitions</h6>
						<div class="table-responsive">
							<table class="table table-sm small">
								<thead><tr><th>Status</th><th>Description</th></tr></thead>
								<tbody>
									<tr><td><span class="text-success fw-bold">success</span></td><td>The operation completed successfully.</td></tr>
									<tr><td><span class="text-warning fw-bold">pending</span></td><td>Processing. Requery after 30 seconds.</td></tr>
									<tr><td><span class="text-danger fw-bold">failed</span></td><td>Operation failed. Check the <code>desc</code> for details.</td></tr>
								</tbody>
							</table>
						</div>
					</div>
				</div>

			</div>
		</div>
	</div>

	<?php bc_app_foot(); ?>

	<script>
		function toggleApiNav() {
			document.getElementById('apiDocsNav').classList.toggle('show');
			document.querySelector('.sidebar-overlay').classList.toggle('show');
		}

		// Close nav when clicking a link on mobile
		document.querySelectorAll('.api-link').forEach(link => {
			link.addEventListener('click', () => {
				if(window.innerWidth < 992) toggleApiNav();
			});
		});

		async function runTest(event, endpoint, formId, responseId, isPrintHub = false) {
			event.preventDefault();
			const form = document.getElementById(formId);
			const responseDiv = document.getElementById(responseId);
			const codeBlock = responseDiv.querySelector('code');
			const btn = event.submitter;
			const originalText = btn.innerText;

			btn.disabled = true;
			btn.innerHTML = '<span class="loader d-inline-block"></span> Executing...';
			responseDiv.style.display = 'block';
			codeBlock.innerText = '// Processing request...';

			try {
				const formData = new FormData(form);
				let url = endpoint;
				let options = {};

				if (isPrintHub) {
					// Print Hub uses GET for api_key and POST for others
					const apiKey = formData.get('api_key');
					formData.delete('api_key');
					url += `?api_key=${apiKey}`;
					options = {
						method: 'POST',
						body: formData // Use FormData for multipart/form-data as expected by $_POST
					};
				} else {
					// Others use JSON POST
					const data = {};
					formData.forEach((value, key) => { data[key] = value; });
					options = {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify(data)
					};
				}

				const response = await fetch(url, options);
				const result = await response.json();
				codeBlock.innerText = JSON.stringify(result, null, 2);
			} catch (error) {
				codeBlock.innerText = JSON.stringify({
					status: "error",
					desc: "Local test failed: " + error.message,
					tip: "Ensure you are using a valid API Key and have sufficient balance."
				}, null, 2);
			} finally {
				btn.disabled = false;
				btn.innerText = originalText;
			}
		}

		function copyText(msg, text) {
			navigator.clipboard.writeText(text).then(() => {
				alert(msg);
			});
		}

		function downloadVerifyFile(content) {
			const blob = new Blob([content + "\n"], { type: "text/plain;charset=utf-8" });
			const url = URL.createObjectURL(blob);
			const a = document.createElement("a");
			a.href = url;
			a.download = "vtu-api-verify.txt";
			document.body.appendChild(a);
			a.click();
			document.body.removeChild(a);
			URL.revokeObjectURL(url);
		}
	</script>
</body>

</html>