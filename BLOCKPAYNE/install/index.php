<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\InstallController;
use App\Support\Security;

Security::startSession();
Security::sendHeaders();
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer'); // Never leak the setup token in a Referer header
}

$controller = new InstallController();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$presentedToken = $_GET['setup'] ?? $_POST['_setup_token'] ?? null;
$setupToken = $controller->setupToken(is_string($presentedToken) ? $presentedToken : null);

if (bp_installed()) {
    // Allow viewing final Stage 4 completion summary once right after Stage 3 finishes
    if ($controller->currentStage($setupToken) === 4 && $method === 'GET') {
        $stage = 4;
        $reqs = $controller->checkRequirements();
        $error = null;
        $message = $controller->pullFlashMessage($setupToken);
        $old = [];
        $controller->clearInstallState();
        require BP_ROOT . '/resources/views/install.php';
        bp_halt();
    }

    http_response_code(409);
    $bodyContent = '<main class="bp-container" style="max-width:460px;padding-top:64px;"><div class="bp-card" style="text-align:center;">'
        . '<div class="bp-badge bp-badge-success bp-mb-2">Already Installed</div>'
        . '<h1 style="margin:6px 0 8px;font-size:21px;">Installer is Locked</h1>'
        . '<p class="bp-muted" style="margin:0 0 18px;font-size:14px;">Remove <code class="bp-mono">storage/installed</code> only on a fresh copy if you intend to reinstall.</p>'
        . '<a href="' . bp_e(bp_url('')) . '" class="bp-btn bp-btn-primary bp-btn-block">Go to Homepage</a></div></main>';
    $pageTitle = 'Installer Locked';
    require BP_ROOT . '/resources/views/layout.php';
    bp_halt();
}

// Acquire non-blocking setup mutex
$mutexHandle = @fopen(BP_STORAGE . '/setup.mutex', 'c');
if ($mutexHandle !== false) {
    @flock($mutexHandle, LOCK_EX | LOCK_NB);
}

// Optional step-back navigation before installation is locked
if ($method === 'GET' && isset($_GET['back'])) {
    $backTarget = (int) $_GET['back'];
    if ($backTarget >= 1 && $backTarget < $controller->currentStage($setupToken)) {
        $controller->resetToStage($backTarget, $setupToken);
    }
    if (is_resource($mutexHandle)) {
        @flock($mutexHandle, LOCK_UN);
        @fclose($mutexHandle);
    }
    $backUrl = bp_url('install/index.php');
    if ($backTarget > 1 && $setupToken !== '') {
        $backUrl .= '?setup=' . rawurlencode($setupToken);
    }
    bp_redirect($backUrl, 303);
}

$reqs = $controller->checkRequirements();
$stage = $controller->currentStage($setupToken);
$error = null;
$message = $controller->pullFlashMessage($setupToken);
$old = [];

if ($method === 'POST') {
    $old = $_POST;

    // Validate CSRF when session cookie exists; otherwise verify same-origin POST so proxy cookie resets never trap setup
    $hasSessionCookie = !empty($_COOKIE['bp_session']);
    $csrfValid = Security::verifyCsrf();
    $sameOrigin = true;
    $reqHost = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), PHP_URL_HOST));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $hdr) {
        if (!empty($_SERVER[$hdr])) {
            $hdrHost = strtolower((string) parse_url((string) $_SERVER[$hdr], PHP_URL_HOST));
            if ($hdrHost !== '' && $reqHost !== '' && $hdrHost !== $reqHost) {
                $sameOrigin = false;
            }
        }
    }

    if (!$sameOrigin) {
        $error = 'Cross-origin installer submission blocked. Open the installer directly on your domain and try again.';
    } elseif ($hasSessionCookie && !$csrfValid && !($stage >= 2 && $setupToken !== '')) {
        $error = 'Your setup form session expired. We refreshed your security token — please click Continue again.';
    } else {
        $submittedStage = (int) ($_POST['stage'] ?? $stage);
        $sendingAdminCode = $submittedStage === 3 && ($_POST['install_action'] ?? '') === 'send_admin_code';
        $res = $sendingAdminCode
            ? $controller->sendAdminEmailCode($setupToken, (string) ($_POST['admin_email'] ?? ''), (string) ($_POST['mail_from_address'] ?? ''))
            : $controller->submitStage($submittedStage, $_POST);
        $stage = $res['stage'];

        if ($sendingAdminCode) {
            if (Security::wantsJson()) {
                bp_json($res, $res['ok'] ? 200 : 422);
            }
            $message = $res['message'] ?? null;
            $error = $res['error'] ?? null;
        } elseif ($res['ok']) {
            if (is_resource($mutexHandle)) {
                @flock($mutexHandle, LOCK_UN);
                @fclose($mutexHandle);
            }
            $redirectToken = $controller->setupToken((string) ($res['setup_token'] ?? $setupToken));
            $redirectUrl = bp_url('install/index.php');
            if ($redirectToken !== '') {
                $redirectUrl .= '?setup=' . rawurlencode($redirectToken);
            }
            bp_redirect($redirectUrl, 303);
        } else {
            $error = $res['error'] ?? 'Setup step failed.';
        }
        $reqs = $controller->checkRequirements();
    }
}

if (is_resource($mutexHandle)) {
    @flock($mutexHandle, LOCK_UN);
    @fclose($mutexHandle);
}

$adminTotpSecret = $stage === 3 ? $controller->adminTotpSecret($setupToken) : '';
require BP_ROOT . '/resources/views/install.php';
