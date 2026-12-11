<?php
/**
 * admin/github-oauth.php — hardened one-time GitHub OAuth 2.0 + PKCE endpoint.
 *
 * Initiation is strictly POST + CSRF so another page cannot trigger a login-CSRF
 * flow. Callback is GET from GitHub with single-use 256-bit state verification,
 * 10-minute expiry, admin session binding, and RFC 7636 S256 PKCE code exchange.
 *
 * Requests `scope=repo` so a single connection covers both private and public
 * repositories as well as unattended `cron.php` automated pulls.
 */

require_once __DIR__ . '/../includes/lm_config.php';
lm_session_start();
lm_security_headers();
lm_require_admin();

require_once __DIR__ . '/../includes/github.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$flashAndRedirect = function ($type, $message, $target) {
    $_SESSION['lm_github_oauth_flash'] = array(
        'type' => (string) $type,
        'message' => (string) $message,
        'at' => time(),
    );
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Location: ' . lm_github_oauth_return_target($target));
    exit;
};

if ($method === 'POST') {
    $returnTo = lm_github_oauth_return_target($_POST['return_to'] ?? 'settings.php#github');
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    if (!lm_verify_csrf($csrf)) {
        $flashAndRedirect('err', 'Security token expired. Reload the page and click Connect with GitHub again.', $returnTo);
    }

    // Allow pasting Client ID + Client Secret and clicking Connect in one step.
    $hasPostedClientId = array_key_exists('client_id', $_POST) && trim((string) $_POST['client_id']) !== '';
    $hasPostedSecret = array_key_exists('client_secret', $_POST) && trim((string) $_POST['client_secret']) !== '';
    if ($hasPostedClientId || $hasPostedSecret) {
        $existingCfg = lm_github_oauth_config();
        $clientIdToSave = $hasPostedClientId ? trim((string) $_POST['client_id']) : $existingCfg['client_id'];
        $secretToSave = $hasPostedSecret ? trim((string) $_POST['client_secret']) : null;
        $savedCreds = lm_github_oauth_save_credentials($clientIdToSave, $secretToSave, false);
        if (!$savedCreds['ok']) {
            $flashAndRedirect('err', $savedCreds['error'], $returnTo);
        }
    }

    $begin = lm_github_oauth_begin($returnTo);
    if (!$begin['ok'] || $begin['authorize_url'] === '') {
        $flashAndRedirect('err', $begin['error'] !== '' ? $begin['error'] : 'Could not start GitHub authorization.', $returnTo);
    }

    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Location: ' . $begin['authorize_url']);
    exit;
}

if (!isset($_GET['code']) && !isset($_GET['error']) && !isset($_GET['state'])) {
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Location: settings.php#github');
    exit;
}

$done = lm_github_oauth_complete($_GET);
if ($done['ok']) {
    $who = $done['login'] !== '' ? '@' . $done['login'] : 'your GitHub account';
    $msg = 'Connected to GitHub as ' . $who . '. Private and public repositories plus automated cron pulls now share this encrypted connection.';
    $flashType = 'ok';
    if (!empty($done['warnings'])) {
        $msg .= ' Note: ' . implode(' ', $done['warnings']);
        $flashType = 'warn';
    }
    $flashAndRedirect($flashType, $msg, $done['return_to']);
}

if (!empty($done['cancelled'])) {
    $flashAndRedirect('warn', $done['error'], $done['return_to']);
}

$flashAndRedirect('err', $done['error'] !== '' ? $done['error'] : 'GitHub authorization could not be completed.', $done['return_to']);
