<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-spadmin-config.php");
include_once("../func/bc-ai-engine.php");
include_once("../func/bc-kyc-av-scanner.php");
include_once("../func/bc-security.php");

if (function_exists('bc_kyc_av_ensure_schema')) bc_kyc_av_ensure_schema($connection_server);
if (function_exists('bc_kyc_ai_ensure_schema')) bc_kyc_ai_ensure_schema($connection_server);

// Force clear cache on load to ensure we see latest settings
if (isset($_SESSION)) {
    unset($_SESSION['super_admin_options_cache']);
}

// ── Handle: Global AI Toggle ───────────────────────────────
if (isset($_POST["toggle-global-ai"])) {
    $val = (int)($_POST["ai_global_enabled"] ?? 0) ? '1' : '0';
    mysqli_query($connection_server,
        "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('ai_global_enabled', '$val')
         ON DUPLICATE KEY UPDATE option_value='$val'"
    );
    $_SESSION["response"] = "✅ Global AI " . ($val ? "Enabled" : "Disabled") . ".";
    unset($_SESSION['super_admin_options_cache']); 
    header("Location: AIManagement.php"); exit();
}

// ── Handle: Test Connection ───────────────────────────────
if (isset($_POST["test-connection"])) {
    $ai = ai_engine();
    $provider = $ai->getProvider();
    $url = $ai->getBaseUrl();
    
    if ($provider === 'gemini') {
        // Use the list models endpoint to check connectivity & key validity
        $url = "https://generativelanguage.googleapis.com/v1beta/models?key=" . $ai->getApiKey();
    } else {
        $url = rtrim($url, '/') . '/models';
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    
    if (in_array($provider, ['deepseek', 'groq'])) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer " . $ai->getApiKey()]);
    }

    $res = curl_exec($ch);
    $err = curl_error($ch);
    $info = curl_getinfo($ch);
    curl_close($ch);

    if ($res !== false && $info['http_code'] < 400) {
        $_SESSION["response"] = "✅ Connection Successful! " . ucfirst($provider) . " is reachable.";
    } else {
        $msg = $err ?: "HTTP Error " . $info['http_code'];
        if ($info['http_code'] == 401 || $info['http_code'] == 403) $msg .= " (Invalid API Key)";
        $_SESSION["response"] = "❌ Connection Failed for " . ucfirst($provider) . ": $msg";
    }
    header("Location: AIManagement.php"); exit();
}

// ── Handle: Approve/Reject Vendor Request (POST + CSRF + step-up) ─
if (isset($_POST['ai_request_action']) && isset($_POST['vendor_id'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();

    $v_id = (int)$_POST['vendor_id'];
    $action = (string)$_POST['ai_request_action'];
    $step = $_POST;
    $factor = (string)($_POST['sec_factor'] ?? '');
    $step['otp_code'] = $factor;
    $step['totp_code'] = $factor;

    $sec_err = function_exists('bc_stepup_spadmin_verify')
        ? bc_stepup_spadmin_verify($get_logged_spadmin_details, $step, 'ai_activation_review')
        : 'Verification is unavailable.';
    if ($sec_err !== '') {
        $_SESSION["response"] = "❌ " . $sec_err;
        header("Location: AIManagement.php"); exit();
    }

    $v_q = bc_q_row("SELECT ai_pending_tokens, ai_pending_cost, email, ai_request_status FROM sas_vendors WHERE id=? LIMIT 1", array($v_id));
    if (!$v_q || (string)($v_q['ai_request_status'] ?? '') !== 'pending') {
        $_SESSION["response"] = "❌ This AI request is no longer pending.";
        header("Location: AIManagement.php"); exit();
    }

    if ($action === 'approve') {
        $bonus = (int)getSuperAdminOption('ai_default_token_bonus', 1000);
        $requested_tokens = (int)($v_q['ai_pending_tokens'] ?? 0);
        $total_grant = max(0, $requested_tokens) + max(0, $bonus);
        mysqli_begin_transaction($connection_server);
        $ok = mysqli_query($connection_server, "UPDATE sas_vendors SET ai_status=1, ai_request_status='approved', ai_token_balance=ai_token_balance+" . (int)$total_grant . ", ai_pending_tokens=0, ai_pending_cost=0 WHERE id=" . (int)$v_id . " AND ai_request_status='pending'");
        if (!$ok || mysqli_affected_rows($connection_server) !== 1) {
            mysqli_rollback($connection_server);
            $_SESSION["response"] = "❌ This AI request could not be claimed.";
        } else {
            mysqli_commit($connection_server);
            if (function_exists('bc_sec_audit')) bc_sec_audit(0, 'spadmin', (string)$get_logged_spadmin_details['email'], 'ai_activation_approved', 'vendor#' . $v_id, 'Granted ' . $total_grant . ' AI tokens');
            $_SESSION["response"] = "✅ Vendor AI activation approved. " . $total_grant . " tokens granted.";
        }
    } elseif ($action === 'reject') {
        $refund_amount = (float)($v_q['ai_pending_cost'] ?? 0);
        $v_email = $v_q['email'] ?? '';
        mysqli_begin_transaction($connection_server);
        $ok = mysqli_query($connection_server, "UPDATE sas_vendors SET ai_request_status='rejected', ai_pending_cost=0, ai_pending_tokens=0 WHERE id=" . (int)$v_id . " AND ai_request_status='pending'");
        if (!$ok || mysqli_affected_rows($connection_server) !== 1) {
            mysqli_rollback($connection_server);
            $_SESSION["response"] = "❌ This AI request could not be claimed.";
        } else {
            mysqli_commit($connection_server);
            if ($refund_amount > 0) {
                $ref = "RFND_AI_" . bin2hex(random_bytes(8));
                chargeVendor("credit", "ai_refund", "AI Refund", $ref, $refund_amount, $refund_amount, "Refund for rejected AI activation request", $_SERVER["HTTP_HOST"], 1);
            }
            if (!empty($v_email)) sendVendorEmail($v_email, "AI Request Update", "Your AI activation request has been reviewed and rejected.");
            if (function_exists('bc_sec_audit')) bc_sec_audit(0, 'spadmin', (string)$get_logged_spadmin_details['email'], 'ai_activation_rejected', 'vendor#' . $v_id, 'Refund NGN ' . number_format($refund_amount, 2));
            $_SESSION["response"] = "❌ Vendor AI request rejected. Refund of ₦" . number_format($refund_amount, 2) . " processed.";
        }
    } else {
        $_SESSION["response"] = "❌ Unknown AI request action.";
    }
    header("Location: AIManagement.php"); exit();
}

// ── Handle: Update AI Pricing ──────────────────────────────
if (isset($_POST["update-ai-pricing"])) {
    $price_1k     = bc_sanitize_number($_POST["price_per_1k"] ?? 100);
    $av_cost      = max(0, (int)($_POST["av_scan_cost"] ?? 1));
    $kyc_rep_cost = max(0, (int)($_POST["kyc_report_cost"] ?? 3));
    $support_cost = max(0, (int)($_POST["support_reply_cost"] ?? 1));
    $copilot_cost = max(0, (int)($_POST["marketing_copilot_cost"] ?? 3));
    $token_bonus  = max(0, (int)($_POST["token_bonus"] ?? 1000));

    $opts = [
        'ai_price_per_1k_tokens'    => $price_1k,
        'ai_av_scan_cost'           => $av_cost,
        'ai_kyc_report_cost'        => $kyc_rep_cost,
        'ai_support_reply_cost'     => $support_cost,
        'ai_price_per_request'      => $support_cost,
        'ai_default_token_bonus'    => $token_bonus,
        'ai_marketing_copilot_cost' => $copilot_cost,
    ];
    foreach ($opts as $k => $v) {
        if (function_exists('setSuperAdminOption')) {
            setSuperAdminOption($k, (string)$v);
        } else {
            $esc_k = mysqli_real_escape_string($connection_server, $k);
            $esc_v = mysqli_real_escape_string($connection_server, (string)$v);
            mysqli_query($connection_server, "REPLACE INTO sas_super_admin_options (option_name, option_value) VALUES ('$esc_k','$esc_v')");
        }
    }
    mysqli_query($connection_server, "UPDATE sas_vendors SET ai_price_per_1k_tokens='$price_1k', ai_per_tx_cost='$support_cost'");
    $_SESSION["response"] = "✅ AI billing rates updated for all SAAS vendors.";
    unset($_SESSION['super_admin_options_cache']);
    header("Location: AIManagement.php"); exit();
}

// ── Handle: Update AI Connection ──────────────────────────
if (isset($_POST["update-ai-connection"])) {
    $provider = bc_sanitize($_POST["ai_provider"] ?? 'gemini');
    $key      = bc_sanitize($_POST["ai_api_key"] ?? '');
    $opts = ['ai_provider' => $provider, "ai_{$provider}_api_key" => $key, 'ai_api_key' => $key];
    if ($provider === 'ollama') {
        $opts['ai_ollama_url'] = bc_sanitize($_POST["ai_ollama_url"] ?? 'http://localhost:11434');
    }
    
    // Cleanup any duplicates
    mysqli_query($connection_server, "DELETE FROM sas_super_admin_options WHERE option_name='ai_provider' AND id NOT IN (SELECT id FROM (SELECT MAX(id) as id FROM sas_super_admin_options WHERE option_name='ai_provider') x)");

    foreach ($opts as $k => $v) {
        $esc_k = mysqli_real_escape_string($connection_server, $k);
        $esc_v = mysqli_real_escape_string($connection_server, $v);
        mysqli_query($connection_server, "REPLACE INTO sas_super_admin_options (option_name, option_value) VALUES ('$esc_k', '$esc_v')");
    }
    $_SESSION["response"] = "✅ AI connection updated to " . ucfirst($provider) . ".";
    unset($_SESSION['super_admin_options_cache']);
    header("Location: AIManagement.php"); exit();
}

// ── Handle: Update Vision Configuration ──────────────────
if (isset($_POST["update-vision-config"])) {
    $vp = bc_sanitize($_POST["ai_vision_provider"] ?? '');
    $vm = bc_sanitize($_POST["ai_vision_model"] ?? '');
    if ($vp) {
        mysqli_query($connection_server, "REPLACE INTO sas_super_admin_options (option_name, option_value) VALUES ('ai_vision_provider', '" . mysqli_real_escape_string($connection_server, $vp) . "')");
    } else {
        mysqli_query($connection_server, "DELETE FROM sas_super_admin_options WHERE option_name='ai_vision_provider'");
    }
    if ($vm) {
        mysqli_query($connection_server, "REPLACE INTO sas_super_admin_options (option_name, option_value) VALUES ('ai_vision_model', '" . mysqli_real_escape_string($connection_server, $vm) . "')");
    } else {
        mysqli_query($connection_server, "DELETE FROM sas_super_admin_options WHERE option_name='ai_vision_model'");
    }
    $_SESSION["response"] = "✅ AI Vision configuration updated.";
    unset($_SESSION['super_admin_options_cache']);
    header("Location: AIManagement.php"); exit();
}

// ── Handle: Set Active Model ──────────────────────────────
if (isset($_POST["set-active-model"])) {
    $model = bc_sanitize($_POST["active_model_name"] ?? '');
    if (!empty($model)) {
        mysqli_query($connection_server, "REPLACE INTO sas_super_admin_options (option_name, option_value) VALUES ('ai_default_model', '$model')");
        $_SESSION["response"] = "✅ Active AI Model set to '$model'.";
        unset($_SESSION['super_admin_options_cache']);
    }
    header("Location: AIManagement.php"); exit();
}

// ── Load current data ──────────────────────────────────────
$ai_global  = getSuperAdminOption('ai_global_enabled', '0');
$ai_provider= getSuperAdminOption('ai_provider', 'gemini');
$ai         = ai_engine();
$model_raw  = getSuperAdminOption('ai_default_model', '');
if (empty($model_raw) || !$ai->isModelCompatible($model_raw)) {
    $active_model = $ai->getDefaultModel();
} else {
    $active_model = $model_raw;
}
$ai_key     = getSuperAdminOption('ai_api_key', '');

$gemini_key   = getSuperAdminOption('ai_gemini_api_key', '');
$deepseek_key = getSuperAdminOption('ai_deepseek_api_key', '');
$groq_key     = getSuperAdminOption('ai_groq_api_key', '');
$openai_key   = getSuperAdminOption('ai_openai_api_key', '');
$anthropic_key = getSuperAdminOption('ai_anthropic_api_key', '');
$ollama_url   = getSuperAdminOption('ai_ollama_url', 'http://localhost:11434');
$hf_key       = getSuperAdminOption('ai_huggingface_api_key', '');
// Vision provider for KYC document analysis (separate from text provider)
$vision_provider = getSuperAdminOption('ai_vision_provider', '');
$vision_model    = getSuperAdminOption('ai_vision_model', '');

$ai = ai_engine();
$ai_up = $ai->isAiOnline();

$model_catalog = [];
if ($ai_provider === 'gemini') {
    $model_catalog = [
        ['name' => 'gemini-1.5-flash', 'size' => 'Cloud', 'desc' => 'Default fast model. Excellent for most tasks.', 'tier' => 'Free'],
        ['name' => 'gemini-1.5-pro',   'size' => 'Cloud', 'desc' => 'High intelligence for complex reasoning.',   'tier' => 'Premium'],
        ['name' => 'gemini-1.0-pro',   'size' => 'Cloud', 'desc' => 'Stable production-grade model.',         'tier' => 'Standard'],
    ];
} elseif ($ai_provider === 'deepseek') {
    $model_catalog = [
        ['name' => 'deepseek-chat',    'size' => 'Cloud', 'desc' => 'Powerful reasoning & chat model.',        'tier' => 'Premium'],
        ['name' => 'deepseek-coder',   'size' => 'Cloud', 'desc' => 'Specialized for technical & logic tasks.', 'tier' => 'Standard'],
    ];
} elseif ($ai_provider === 'openai') {
    $model_catalog = [
        ['name' => 'gpt-4o-mini',     'size' => 'Cloud', 'desc' => 'Fast & affordable, great for most tasks.',     'tier' => 'Standard'],
        ['name' => 'gpt-4o',          'size' => 'Cloud', 'desc' => 'Multimodal flagship, excellent for vision.',    'tier' => 'Premium'],
        ['name' => 'gpt-4-turbo',     'size' => 'Cloud', 'desc' => 'High intelligence for complex reasoning.',      'tier' => 'Premium'],
    ];
} elseif ($ai_provider === 'anthropic') {
    $model_catalog = [
        ['name' => 'claude-3-5-sonnet-latest', 'size' => 'Cloud', 'desc' => 'Best for complex reasoning & vision.', 'tier' => 'Premium'],
        ['name' => 'claude-3-haiku-latest',    'size' => 'Cloud', 'desc' => 'Fast & affordable, good for most tasks.', 'tier' => 'Standard'],
    ];
} elseif ($ai_provider === 'ollama') {
    $model_catalog = [
        ['name' => 'llama3.2:3b',      'size' => 'Local', 'desc' => 'Lightweight, runs on modest hardware.',    'tier' => 'Free'],
        ['name' => 'llama3.1:8b',      'size' => 'Local', 'desc' => 'Good balance of speed and capability.',    'tier' => 'Free'],
        ['name' => 'qwen2.5:7b',       'size' => 'Local', 'desc' => 'Strong multilingual performance.',          'tier' => 'Free'],
        ['name' => 'mistral:7b',       'size' => 'Local', 'desc' => 'Efficient, well-rounded model.',           'tier' => 'Free'],
    ];
} elseif ($ai_provider === 'huggingface') {
    $model_catalog = [
        ['name' => 'Salesforce/blip-image-captioning', 'size' => 'Cloud', 'desc' => 'Image captioning & description.', 'tier' => 'Standard'],
        ['name' => 'deepset/zero-shot-classification', 'size' => 'Cloud', 'desc' => 'Text classification & analysis.', 'tier' => 'Standard'],
    ];
} else {
    $model_catalog = [
        ['name' => 'llama3-70b-8192',  'size' => 'Cloud', 'desc' => 'Llama 3 70B — extremely capable.',        'tier' => 'Premium'],
        ['name' => 'llama3-8b-8192',   'size' => 'Cloud', 'desc' => 'Llama 3 8B — ultra fast performance.',     'tier' => 'Standard'],
    ];
}

// Vision provider catalog for KYC document analysis
$vision_catalog = [
    'gemini'      => ['label' => 'Google Gemini Vision',      'models' => ['gemini-1.5-flash' => 'Fast & affordable', 'gemini-1.5-pro' => 'High accuracy']],
    'openai'      => ['label' => 'OpenAI GPT-4o Vision',      'models' => ['gpt-4o-mini' => 'Fast & affordable', 'gpt-4o' => 'High accuracy']],
    'anthropic'   => ['label' => 'Anthropic Claude Vision',   'models' => ['claude-3-5-sonnet-latest' => 'Best accuracy', 'claude-3-haiku-latest' => 'Fast & affordable']],
    'ollama'      => ['label' => 'Ollama (Local/Open-source)','models' => ['llava:7b' => 'Local vision model', 'llava:13b' => 'Larger, more accurate']],
    'huggingface' => ['label' => 'HuggingFace Inference',      'models' => ['Salesforce/blip-image-captioning' => 'Image captioning']],
];

$ai_rev_q = @mysqli_query($connection_server, "SELECT SUM(cost_naira) as revenue, COUNT(*) as calls FROM sas_ai_transactions WHERE MONTH(created_at)=MONTH(NOW()) AND status='success'");
$ai_rev = $ai_rev_q ? mysqli_fetch_assoc($ai_rev_q) : ['revenue' => 0, 'calls' => 0];

// Intelligence Hub Data (Last 30 Days for visibility)
$top_consumers_q = @mysqli_query($connection_server, "SELECT COALESCE(v.company_name, t.username) as name, v.website_url, SUM(t.tokens_burned) as total FROM sas_ai_transactions t LEFT JOIN sas_vendors v ON v.id=t.vendor_id WHERE t.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY t.vendor_id, t.username ORDER BY total DESC LIMIT 5");
$recent_logs_q = @mysqli_query($connection_server, "SELECT t.*, COALESCE(v.company_name, 'System Admin') as vendor_name, v.website_url FROM sas_ai_transactions t LEFT JOIN sas_vendors v ON v.id=t.vendor_id ORDER BY t.id DESC LIMIT 10");

// Live Health Metrics
$health_q = @mysqli_query($connection_server, "SELECT AVG(duration_ms) as avg_lat, COUNT(*) as total_calls FROM sas_ai_transactions WHERE status='success' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
$health = ($health_q) ? mysqli_fetch_assoc($health_q) : ['avg_lat' => 0, 'total_calls' => 0];
$avg_latency = ($health && $health['avg_lat'] > 0) ? round($health['avg_lat']) : 450;

$blocked_q = @mysqli_query($connection_server, "SELECT COUNT(*) as blocked FROM sas_ai_audit_log WHERE event_type IN ('SENTINEL_FLAGGED','SENTINEL_AUTO_BLOCKED','AV_BLOCKED','PROMPT_BLOCKED') AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
$blocked_count = ($blocked_q && $row_b = mysqli_fetch_assoc($blocked_q)) ? (int)$row_b['blocked'] : 0;

$ai_breakdown_q = @mysqli_query($connection_server, "SELECT action_type, COUNT(*) as calls, SUM(tokens_burned) as tokens, SUM(cost_naira) as revenue FROM sas_ai_transactions WHERE MONTH(created_at)=MONTH(NOW()) AND status='success' GROUP BY action_type ORDER BY tokens DESC");
$av_filter = trim((string)($_GET['av_verdict'] ?? 'all'));
$av_where = ($av_filter === 'blocked') ? "WHERE l.verdict='blocked'" : (($av_filter === 'clean') ? "WHERE l.verdict='clean'" : "");
$av_reports_q = @mysqli_query($connection_server, "SELECT l.*, COALESCE(NULLIF(v.company_name,''), v.website_url, CONCAT('Vendor #', l.vendor_id)) as vendor_name FROM sas_kyc_av_logs l LEFT JOIN sas_vendors v ON v.id=l.vendor_id $av_where ORDER BY l.id DESC LIMIT 30");
$av_stats_q = @mysqli_query($connection_server, "SELECT COUNT(*) as total, SUM(CASE WHEN verdict='blocked' THEN 1 ELSE 0 END) as blocked, SUM(tokens_charged) as tokens FROM sas_kyc_av_logs");
$av_stats = ($av_stats_q && ($asr = mysqli_fetch_assoc($av_stats_q))) ? $asr : ['total' => 0, 'blocked' => 0, 'tokens' => 0];
$kyc_reports_q = @mysqli_query($connection_server, "SELECT r.*, COALESCE(NULLIF(v.company_name,''), v.website_url, CONCAT('Vendor #', r.vendor_id)) as vendor_name, u.username FROM sas_kyc_ai_results r LEFT JOIN sas_vendors v ON v.id=r.vendor_id LEFT JOIN sas_users u ON u.id=r.user_id ORDER BY r.id DESC LIMIT 20");
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("AI Management | Super Admin", array("area" => "spadmin"));
?>
<style>
        .ai-header{background:linear-gradient(135deg,#1e1b4b,#3730a3);color:#fff;border-radius:1.5rem;padding:2rem;}
        .status-dot{width:10px;height:10px;border-radius:50%;display:inline-block;}
        .dot-green{background:#22c55e;box-shadow:0 0 8px #22c55e;}
        .dot-red{background:#ef4444;box-shadow:0 0 8px #ef4444;}
        .model-card{border:1px solid #e5e7eb;border-radius:1rem;padding:1rem;transition:.2s;cursor:default;}
        .model-card:hover{border-color:#6366f1;background:#faf5ff;}
        .tier-badge{font-size:.65rem;font-weight:700;border-radius:2rem;padding:.15rem .6rem;}
        .hub-stat{background:#f8fafc;border-radius:.75rem;padding:1rem;border-left:4px solid #6366f1;}
        .log-item{font-size:.75rem;padding:.5rem;border-bottom:1px solid #f1f5f9;transition:.2s;}
        .log-item:hover{background:#f8fafc;}
    </style>
<?php bc_adm_sidebar(array("area" => "spadmin")); ?>
<?php bc_adm_topbar(array("area" => "spadmin", "title" => "AI MANAGEMENT CENTER", "crumb" => "")); ?>

<section class="section">
<?php if (isset($_SESSION["response"])): ?>
    <div class="alert alert-info alert-dismissible fade show rounded-4"><?php echo htmlspecialchars($_SESSION["response"], ENT_QUOTES, 'UTF-8'); unset($_SESSION["response"]); ?><button class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<div class="ai-header mb-4 shadow">
    <div class="row align-items-center g-3">
        <div class="col-md-6">
            <h4 class="fw-bold mb-1"><i class="bi bi-cpu me-2"></i>Cloud AI Ecosystem</h4>
            <p class="opacity-75 mb-0">Manage cloud-based AI providers, pricing, and revenue.</p>
        </div>
        <div class="col-md-6 text-md-end">
            <div class="d-inline-block me-4">
                <div class="fw-bold fs-4">₦<?php echo number_format((float)$ai_rev['revenue'], 0); ?></div>
                <div class="small opacity-75">Revenue MTD</div>
            </div>
            <div class="d-inline-block">
                <div class="fw-bold fs-4"><?php echo number_format((int)$ai_rev['calls']); ?></div>
                <div class="small opacity-75">Calls MTD</div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Left Column: Status & Economics -->
    <div class="col-lg-4">
        <div class="card border-0 rounded-4 shadow-sm mb-4">
            <div class="card-header bg-white border-0 py-3"><h5 class="fw-bold mb-0"><i class="bi bi-activity me-2 text-primary"></i>System Status</h5></div>
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-center py-2 border-bottom">
                    <span class="fw-bold small">Active Provider: <?php echo ucfirst($ai_provider); ?></span>
                    <span class="status-dot <?php echo $ai_up ? 'dot-green' : 'dot-red'; ?> me-2"></span>
                    <span class="small <?php echo $ai_up ? 'text-success' : 'text-danger'; ?>"><?php echo $ai_up ? 'Online' : 'Offline'; ?></span>
                </div>
                <form method="post">
                    <input type="hidden" name="ai_global_enabled" value="<?php echo $ai_global ? 0 : 1; ?>">
                    <div class="d-flex gap-2">
                        <button type="submit" name="toggle-global-ai" class="btn w-100 rounded-pill fw-bold <?php echo $ai_global ? 'btn-outline-danger' : 'btn-success'; ?>">
                            <?php echo $ai_global ? 'Disable Global AI' : 'Enable Global AI'; ?>
                        </button>
                        <button type="submit" name="test-connection" class="btn btn-light rounded-pill px-3 shadow-sm"><i class="bi bi-broadcast"></i></button>
                    </div>
                </form>
                <hr class="my-4">
                <h6 class="fw-bold small text-muted text-uppercase mb-3">Connection Settings</h6>
                <form method="post">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Provider</label>
                        <select name="ai_provider" class="form-select rounded-3 small" onchange="updateApiKeyField()">
                            <option value="gemini" <?php echo ($ai_provider=='gemini')?'selected':''; ?>>Google Gemini</option>
                            <option value="deepseek" <?php echo ($ai_provider=='deepseek')?'selected':''; ?>>DeepSeek</option>
                            <option value="groq" <?php echo ($ai_provider=='groq')?'selected':''; ?>>Groq</option>
                            <option value="openai" <?php echo ($ai_provider=='openai')?'selected':''; ?>>OpenAI (GPT-4o)</option>
                            <option value="anthropic" <?php echo ($ai_provider=='anthropic')?'selected':''; ?>>Anthropic (Claude)</option>
                            <option value="ollama" <?php echo ($ai_provider=='ollama')?'selected':''; ?>>Ollama (Local/Open-source)</option>
                            <option value="huggingface" <?php echo ($ai_provider=='huggingface')?'selected':''; ?>>HuggingFace Inference</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">API Key</label>
                        <input type="password" name="ai_api_key" id="ai_api_key_field" class="form-control rounded-3 small" value="<?php echo htmlspecialchars($ai_key); ?>">
                    </div>
                    <div class="mb-3 d-none" id="ollama_url_field">
                        <label class="form-label small fw-bold">Ollama URL</label>
                        <input type="text" name="ai_ollama_url" class="form-control rounded-3 small" value="<?php echo htmlspecialchars($ollama_url); ?>" placeholder="http://localhost:11434">
                    </div>
                    <button type="submit" name="update-ai-connection" class="btn btn-dark btn-sm w-100 rounded-pill">Update Cloud Connection</button>
                </form>

                <!-- Vision Provider for KYC Document Analysis -->
                <hr class="my-3">
                <h6 class="fw-bold small text-muted text-uppercase mb-2">AI Vision Provider (for KYC Document Analysis)</h6>
                <form method="post">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Vision Provider</label>
                        <select name="ai_vision_provider" class="form-select rounded-3 small">
                            <option value="">— Use main provider —</option>
                            <?php foreach (['gemini' => 'Google Gemini Vision', 'openai' => 'OpenAI GPT-4o Vision', 'anthropic' => 'Anthropic Claude Vision', 'ollama' => 'Ollama (Local)', 'huggingface' => 'HuggingFace Inference'] as $vp => $vlabel): ?>
                                <option value="<?php echo $vp; ?>" <?php echo ($vision_provider===$vp)?'selected':''; ?>><?php echo $vlabel; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Vision Model</label>
                        <input type="text" name="ai_vision_model" class="form-control rounded-3 small" value="<?php echo htmlspecialchars($vision_model); ?>" placeholder="Auto-detected from provider">
                    </div>
                    <button type="submit" name="update-vision-config" class="btn btn-info btn-sm w-100 rounded-pill">Update Vision Configuration</button>
                </form>
            </div>
        </div>
        
        <div class="card border-0 rounded-4 shadow-sm">
            <div class="card-header bg-white border-0 py-3"><h5 class="fw-bold mb-0"><i class="bi bi-currency-exchange me-2 text-warning"></i>SAAS Vendor Billing Rates</h5></div>
            <div class="card-body p-4">
                <form method="post">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">Price per 1k Tokens (₦)</label>
                        <input type="number" name="price_per_1k" class="form-control rounded-3" value="<?php echo htmlspecialchars((string)getSuperAdminOption('ai_price_per_1k_tokens', '100')); ?>" step="0.01" min="0">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">Antivirus AI Scan Fee (Tokens / File)</label>
                        <input type="number" name="av_scan_cost" min="0" class="form-control rounded-3" value="<?php echo htmlspecialchars((string)getSuperAdminOption('ai_av_scan_cost', '1')); ?>">
                        <div class="form-text x-small">Billed per AI-inspected KYC/KYB upload. Stage-1 local AV always runs free.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">KYC / KYB AI Compliance Report Fee (Tokens)</label>
                        <input type="number" name="kyc_report_cost" min="0" class="form-control rounded-3" value="<?php echo htmlspecialchars((string)getSuperAdminOption('ai_kyc_report_cost', '3')); ?>">
                        <div class="form-text x-small">Billed when generating a full AI verification report &amp; document ratings.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">AI Support Reply Fee (Tokens / Reply)</label>
                        <input type="number" name="support_reply_cost" min="0" class="form-control rounded-3" value="<?php echo htmlspecialchars((string)getSuperAdminOption('ai_support_reply_cost', getSuperAdminOption('ai_price_per_request', '1'))); ?>">
                        <div class="form-text x-small">Billed per automatic AI Support Chat response on vendor websites.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">Marketing AI Copilot Fee (Tokens)</label>
                        <input type="number" name="marketing_copilot_cost" min="0" class="form-control rounded-3" value="<?php echo htmlspecialchars((string)getSuperAdminOption('ai_marketing_copilot_cost', '3')); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">Approval Bonus Tokens</label>
                        <input type="number" name="token_bonus" min="0" class="form-control rounded-3" value="<?php echo htmlspecialchars((string)getSuperAdminOption('ai_default_token_bonus', '1000')); ?>">
                        <div class="form-text x-small">Bonus tokens granted when a vendor AI request is approved.</div>
                    </div>
                    <button type="submit" name="update-ai-pricing" class="btn btn-primary w-100 rounded-pill fw-bold">Save Billing Rates</button>
                </form>
            </div>
        </div>
    </div>

    <!-- Right Column: Requests, Analytics Hub & Catalog -->
    <div class="col-lg-8">
        <div class="row g-4">
            <!-- Activation Requests -->
            <div class="col-12">
                <div class="card border-0 rounded-4 shadow-sm">
                    <div class="card-header bg-white border-0 py-3"><h5 class="fw-bold mb-0"><i class="bi bi-person-check me-2 text-success"></i>Activation Requests</h5></div>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead class="table-light"><tr class="small text-muted"><th>Vendor</th><th>Date</th><th class="text-end pe-4">Action</th></tr></thead>
                            <tbody>
                                <?php 
                                $req_q = @mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE ai_request_status='pending' ORDER BY id DESC");
                                if ($req_q && mysqli_num_rows($req_q) > 0):
                                    while($req = mysqli_fetch_assoc($req_q)): ?>
                                    <tr>
                                        <td class="ps-4"><strong><?php echo htmlspecialchars($req['company_name'] ?: ($req['firstname'].' '.$req['lastname'])); ?></strong></td>
                                        <td class="small"><?php echo date('M j', strtotime($req['reg_date'])); ?></td>
                                        <td class="text-end pe-4">
                                            <form method="post" action="AIManagement.php" class="d-inline" onsubmit="return confirm('Approve or reject this AI activation request?');">
                                                <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                                                <input type="hidden" name="vendor_id" value="<?php echo (int)$req['id']; ?>">
                                                <input type="password" name="pin" class="form-control form-control-sm d-inline-block w-auto mb-1" placeholder="Security PIN" autocomplete="off" required>
                                                <input type="text" name="sec_factor" class="form-control form-control-sm d-inline-block w-auto mb-1" placeholder="OTP/TOTP" autocomplete="off" required>
                                                <button type="submit" name="ai_request_action" value="approve" class="btn btn-success btn-sm rounded-pill px-3">Approve</button>
                                                <button type="submit" name="ai_request_action" value="reject" class="btn btn-danger btn-sm rounded-pill px-3">Reject</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endwhile; else: ?>
                                    <tr><td colspan="3" class="text-center py-4 text-muted">No pending requests.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- NEW FEATURE: Real-Time Intelligence Hub -->
            <div class="col-12">
                <div class="card border-0 rounded-4 shadow-sm">
                    <div class="card-header bg-white border-0 py-3 d-flex justify-content-between align-items-center">
                        <h5 class="fw-bold mb-0"><i class="bi bi-cpu-fill me-2 text-primary"></i>Real-Time Intelligence Hub</h5>
                        <span class="badge bg-primary-subtle text-primary rounded-pill small">LIVE AUDIT</span>
                    </div>
                    <div class="card-body p-4">
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <h6 class="small fw-bold text-muted text-uppercase mb-3">Top AI Consumers (Month)</h6>
                                <?php if ($top_consumers_q && mysqli_num_rows($top_consumers_q) > 0): while($tc = mysqli_fetch_assoc($top_consumers_q)): ?>
                                <div class="mb-2 p-2 bg-light rounded-3">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="small fw-bold"><?php echo htmlspecialchars($tc['name'] ?: 'Unknown Actor'); ?></span>
                                        <span class="badge bg-dark rounded-pill"><?php echo number_format($tc['total']); ?> tkns</span>
                                    </div>
                                    <div class="x-small text-muted opacity-75 mt-1"><?php echo htmlspecialchars($tc['website_url'] ?: 'internal-request'); ?></div>
                                </div>
                                <?php endwhile; else: ?>
                                <p class="small text-muted italic">No usage data yet.</p>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-6">
                                <h6 class="small fw-bold text-muted text-uppercase mb-3">Service Health Metrics</h6>
                                <div class="hub-stat mb-2">
                                    <div class="small text-muted">Latency (Avg 24h)</div>
                                    <div class="fw-bold <?php echo $avg_latency > 1000 ? 'text-warning' : 'text-success'; ?>"><?php echo $avg_latency; ?>ms</div>
                                </div>
                                <div class="hub-stat">
                                    <div class="small text-muted">Security Sentinel</div>
                                    <div class="fw-bold <?php echo $blocked_count > 0 ? 'text-danger' : 'text-success'; ?>">
                                        <?php echo $blocked_count > 0 ? "$blocked_count Blocked Attempts" : "Active & Protected"; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <h6 class="small fw-bold text-muted text-uppercase mb-2">Monthly Usage &amp; Revenue by AI Feature</h6>
                        <div class="row g-2 mb-3">
                            <?php if ($ai_breakdown_q && mysqli_num_rows($ai_breakdown_q) > 0): while($bd = mysqli_fetch_assoc($ai_breakdown_q)): ?>
                            <div class="col-6 col-md-3">
                                <div class="p-2 rounded-3 bg-light border">
                                    <div class="x-small text-uppercase fw-bold text-muted"><?php echo htmlspecialchars(str_replace('_', ' ', (string)$bd['action_type'])); ?></div>
                                    <div class="fw-bold small"><?php echo number_format((int)$bd['calls']); ?> calls · <?php echo number_format((int)$bd['tokens']); ?> tkns</div>
                                    <div class="x-small text-success fw-bold">₦<?php echo number_format((float)$bd['revenue'], 2); ?></div>
                                </div>
                            </div>
                            <?php endwhile; else: ?>
                            <div class="col-12 small text-muted">No feature billing logs recorded yet this month.</div>
                            <?php endif; ?>
                        </div>

                        <h6 class="small fw-bold text-muted text-uppercase mb-2">Recent Intelligence Logs</h6>
                        <div class="border rounded-3 overflow-hidden">
                            <?php if ($recent_logs_q && mysqli_num_rows($recent_logs_q) > 0): while($log = mysqli_fetch_assoc($recent_logs_q)): ?>
                            <div class="log-item d-flex justify-content-between">
                                <span>
                                    <i class="bi bi-lightning-fill text-warning me-1"></i> 
                                    <strong><?php echo htmlspecialchars($log['vendor_name']); ?></strong> 
                                    <span class="small opacity-50">(<?php echo htmlspecialchars($log['website_url'] ?: $log['username']); ?>)</span>: 
                                    <?php echo ucfirst($log['action_type']); ?>
                                </span>
                                <span class="text-muted"><?php echo number_format($log['tokens_burned']); ?> tokens · <?php echo date('H:i', strtotime($log['created_at'])); ?></span>
                            </div>
                            <?php endwhile; else: ?>
                            <div class="p-3 text-center text-muted small">Awaiting first transactions...</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Scanned Antivirus & KYC/KYB Compliance Reports (In-Dashboard View) -->
            <div class="col-12">
                <div class="card border-0 rounded-4 shadow-sm">
                    <div class="card-header bg-white border-0 py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <h5 class="fw-bold mb-0"><i class="bi bi-shield-check me-2 text-success"></i>Antivirus Scan &amp; AI Compliance Reports</h5>
                            <div class="x-small text-muted">
                                Total Scans: <strong><?php echo number_format((int)($av_stats['total'] ?? 0)); ?></strong> &middot;
                                Blocked Threats/Blank: <strong class="text-danger"><?php echo number_format((int)($av_stats['blocked'] ?? 0)); ?></strong> &middot;
                                AV Tokens Billed: <strong><?php echo number_format((int)($av_stats['tokens'] ?? 0)); ?></strong>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <a href="AntiMalware.php" class="btn btn-dark btn-sm rounded-pill fw-bold px-3">
                                <i class="bi bi-shield-shaded me-1"></i> Anti-Malware &amp; Device Defense
                            </a>
                            <div class="btn-group btn-group-sm">
                                <a href="AIManagement.php?av_verdict=all" class="btn btn-<?php echo $av_filter==='all'?'dark':'outline-secondary'; ?>">All</a>
                                <a href="AIManagement.php?av_verdict=blocked" class="btn btn-<?php echo $av_filter==='blocked'?'danger':'outline-danger'; ?>">Blocked</a>
                                <a href="AIManagement.php?av_verdict=clean" class="btn btn-<?php echo $av_filter==='clean'?'success':'outline-success'; ?>">Clean</a>
                            </div>
                        </div>
                    </div>
                    <div class="card-body p-4">
                        <h6 class="small fw-bold text-muted text-uppercase mb-2">Pre-Upload Antivirus &amp; Blank-File Scan Logs</h6>
                        <div class="table-responsive mb-4" style="max-height:280px;">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light x-small text-muted text-uppercase">
                                    <tr><th>Vendor</th><th>Doc / File</th><th>Mode</th><th>Verdict</th><th>Details</th><th class="text-end">Tokens</th></tr>
                                </thead>
                                <tbody>
                                    <?php if ($av_reports_q && mysqli_num_rows($av_reports_q) > 0): while($av = mysqli_fetch_assoc($av_reports_q)): ?>
                                    <tr>
                                        <td class="small fw-bold"><?php echo htmlspecialchars((string)$av['vendor_name']); ?></td>
                                        <td class="small">
                                            <span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)$av['subject_type'] . ':' . $av['doc_key']); ?></span>
                                            <div class="x-small text-muted"><?php echo htmlspecialchars((string)$av['filename']); ?></div>
                                        </td>
                                        <td><span class="badge bg-info-subtle text-info small"><?php echo htmlspecialchars((string)$av['scan_mode']); ?></span></td>
                                        <td>
                                            <span class="badge bg-<?php echo $av['verdict']==='blocked'?'danger':'success'; ?> rounded-pill">
                                                <?php echo strtoupper((string)$av['verdict']); ?>
                                            </span>
                                        </td>
                                        <td class="x-small text-muted"><?php echo htmlspecialchars(substr((string)$av['reason'], 0, 95)); ?></td>
                                        <td class="text-end small fw-bold"><?php echo (int)$av['tokens_charged']; ?></td>
                                    </tr>
                                    <?php endwhile; else: ?>
                                    <tr><td colspan="6" class="text-center py-3 text-muted small">No pre-upload antivirus scan logs recorded yet.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <h6 class="small fw-bold text-muted text-uppercase mb-2">Recent KYC &amp; KYB AI Compliance Reports</h6>
                        <div class="table-responsive" style="max-height:260px;">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light x-small text-muted text-uppercase">
                                    <tr><th>Vendor</th><th>User / Subject</th><th>AI Decision</th><th>Confidence</th><th>Summary</th><th class="text-end">Date</th></tr>
                                </thead>
                                <tbody>
                                    <?php if ($kyc_reports_q && mysqli_num_rows($kyc_reports_q) > 0): while($kr = mysqli_fetch_assoc($kyc_reports_q)):
                                        $dec = (string)($kr['ai_status'] ?? ($kr['decision'] ?? ''));
                                        $dbadge = (strpos($dec, 'approve') !== false) ? 'success' : ((strpos($dec, 'reject') !== false) ? 'danger' : 'warning');
                                        $kr_reason = (string)($kr['decision_reason'] ?? ($kr['reason'] ?? ''));
                                        $kr_date = (string)($kr['created_at'] ?? ($kr['analyzed_at'] ?? ''));
                                    ?>
                                    <tr>
                                        <td class="small fw-bold"><?php echo htmlspecialchars((string)$kr['vendor_name']); ?></td>
                                        <td class="small">@<?php echo htmlspecialchars((string)($kr['username'] ?: ('user#' . (int)$kr['user_id']))); ?></td>
                                        <td><span class="badge bg-<?php echo $dbadge; ?> rounded-pill"><?php echo htmlspecialchars($dec ?: 'analyzed'); ?></span></td>
                                        <td class="small fw-bold"><?php echo (int)($kr['confidence'] ?? 0); ?>%</td>
                                        <td class="x-small text-muted"><?php echo htmlspecialchars(substr($kr_reason, 0, 100)); ?></td>
                                        <td class="text-end x-small text-muted"><?php echo $kr_date !== '' ? date('M j H:i', strtotime($kr_date)) : ''; ?></td>
                                    </tr>
                                    <?php endwhile; else: ?>
                                    <tr><td colspan="6" class="text-center py-3 text-muted small">No KYC/KYB AI compliance reports generated yet.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- AI Cloud Models -->
            <div class="col-12">
                <div class="card border-0 rounded-4 shadow-sm">
                    <div class="card-header bg-white border-0 py-3"><h5 class="fw-bold mb-0"><i class="bi bi-grid me-2 text-primary"></i>AI Cloud Models</h5></div>
                    <div class="card-body p-4">
                        <div class="row g-3">
                            <?php foreach ($model_catalog as $mc): $is_active = ($mc['name'] === $active_model); ?>
                            <div class="col-md-6">
                                <div class="model-card <?php echo $is_active ? 'border-primary bg-primary bg-opacity-10' : ''; ?>">
                                    <div class="d-flex justify-content-between mb-2">
                                        <code class="fw-bold small"><?php echo $mc['name']; ?></code>
                                        <?php if ($is_active): ?><span class="badge bg-primary rounded-pill small">ACTIVE</span><?php endif; ?>
                                    </div>
                                    <p class="text-muted small mb-2"><?php echo $mc['desc']; ?></p>
                                    <form method="post"><input type="hidden" name="active_model_name" value="<?php echo $mc['name']; ?>"><button type="submit" name="set-active-model" class="btn btn-<?php echo $is_active?'primary':'outline-primary'; ?> btn-sm w-100 rounded-pill"><?php echo $is_active?'Live Now':'Activate'; ?></button></form>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
</section>

<script>
function updateApiKeyField() {
    const provider = document.querySelector('select[name="ai_provider"]').value;
    const ollamaField = document.getElementById('ollama_url_field');
    if (provider === 'ollama') {
        ollamaField.classList.remove('d-none');
        document.getElementById('ai_api_key_field').parentElement.classList.add('d-none');
    } else if (provider === 'huggingface') {
        ollamaField.classList.add('d-none');
    } else {
        ollamaField.classList.add('d-none');
        document.getElementById('ai_api_key_field').parentElement.classList.remove('d-none');
    }
}
document.addEventListener('DOMContentLoaded', function() {
    updateApiKeyField();
});
</script>



<?php bc_adm_foot(array("area" => "spadmin")); ?>
