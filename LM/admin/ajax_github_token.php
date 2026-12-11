<?php
/**
 * admin/ajax_github_token.php
 *
 * Manage the shared GitHub connection (Settings → GitHub Connection):
 *   ping         — lightweight CSRF/WAF self-check used by window.lmPost()
 *   save_oauth   — store OAuth App Client ID + encrypted Client Secret
 *   device_start — begin GitHub OAuth Device Flow (`scope=repo`, Client ID only)
 *   device_poll  — poll active Device Flow session and store encrypted token
 *   device_cancel— cancel active Device Flow session
 *   save         — encrypt and persist a manual PAT fallback, then verify round-trip
 *   test         — verify the saved connection (or a typed PAT) against GitHub
 *   reveal       — return the decrypted manual PAT (blocked for OAuth connections)
 *   clear        — disconnect and remove the stored shared token
 */

require_once __DIR__ . '/../includes/lm_config.php';
lm_session_start();
lm_security_headers();
lm_request_decode();

@ini_set('display_errors', '0');

lm_require_admin(true);

require_once __DIR__ . '/../includes/github.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    lm_json(array('status' => 'error', 'message' => 'Invalid request method.'), 405);
}
if (!lm_verify_csrf($_POST['csrf_token'] ?? '')) {
    lm_json(array(
        'status' => 'error',
        'message' => 'Your session expired before the request was sent. Reload the page and try again.',
    ), 419);
}

$action = (string) ($_POST['action'] ?? 'test');
$typed = trim((string) ($_POST['token'] ?? ''));

/* ------------------------------------------------------------------ ping */
if ($action === 'ping') {
    lm_json(array('status' => 'ok', 'pong' => true));
}

/* ------------------------------------------------------------ save_oauth */
if ($action === 'save_oauth') {
    $clientId = trim((string) ($_POST['client_id'] ?? ''));
    $clientSecret = isset($_POST['client_secret']) ? (string) $_POST['client_secret'] : null;
    $clearSecret = !empty($_POST['clear_secret']);

    $res = lm_github_oauth_save_credentials($clientId, $clientSecret, $clearSecret);
    if (!$res['ok']) {
        lm_json(array('status' => 'error', 'message' => $res['error']));
    }

    $cfg = $res['config'];
    $modeNote = 'Using the built-in automated GitHub connector. Click Connect with GitHub to authorize.';
    if ($cfg['mode'] === 'redirect') {
        $modeNote = 'Custom OAuth App saved (Client Secret encrypted). Click Connect with GitHub to authorize in one click.';
    } elseif (!empty($cfg['has_custom_client_id'])) {
        $modeNote = 'Custom Client ID saved. Click Connect with GitHub to authorize (or add a Client Secret for direct redirect).';
    }

    lm_json(array(
        'status' => 'success',
        'message' => $modeNote,
        'mode' => $cfg['mode'],
        'client_id' => $cfg['client_id'],
        'using_builtin_client' => $cfg['using_builtin_client'],
        'has_client_id' => $cfg['has_client_id'],
        'has_secret' => $cfg['has_secret'],
        'secret_state' => $cfg['secret_state'],
        'callback_url' => $cfg['callback_url'],
    ));
}

/* ---------------------------------------------------------- device_start */
if ($action === 'device_start') {
    $postedClientId = trim((string) ($_POST['client_id'] ?? ''));
    if ($postedClientId !== '') {
        $savedCreds = lm_github_oauth_save_credentials($postedClientId, null, false);
        if (!$savedCreds['ok']) {
            lm_json(array('status' => 'error', 'message' => $savedCreds['error']));
        }
    }

    $flow = lm_github_device_start();
    if (!$flow['ok']) {
        lm_json(array('status' => 'error', 'message' => $flow['error']));
    }

    lm_json(array(
        'status' => 'success',
        'message' => 'Enter the 8-character code on GitHub to authorize private and public repository access.',
        'user_code' => $flow['user_code'],
        'verification_uri' => $flow['verification_uri'],
        'expires_in' => $flow['expires_in'],
        'interval' => $flow['interval'],
    ));
}

/* ----------------------------------------------------------- device_poll */
if ($action === 'device_poll') {
    $poll = lm_github_device_poll();
    if (!$poll['ok']) {
        lm_json(array(
            'status' => 'error',
            'state' => $poll['state'] ?? 'error',
            'message' => $poll['error'] ?? 'GitHub authorization failed.',
        ));
    }

    if (($poll['state'] ?? '') === 'connected') {
        $who = !empty($poll['login']) ? '@' . $poll['login'] : 'your GitHub account';
        $msg = 'Connected to GitHub as ' . $who . '. Private and public repositories plus automated cron pulls are ready.';
        lm_json(array(
            'status' => 'success',
            'state' => 'connected',
            'message' => $msg,
            'auth_method' => 'device',
            'login' => $poll['login'],
            'repositories' => $poll['repositories'],
            'remaining' => $poll['remaining'],
            'limit' => $poll['limit'],
            'scopes' => $poll['scopes'],
            'masked' => $poll['masked'],
            'saved_at' => $poll['saved_at'],
            'warnings' => $poll['warnings'],
        ));
    }

    lm_json(array(
        'status' => 'success',
        'state' => 'pending',
        'interval' => (int) ($poll['interval'] ?? 5),
    ));
}

/* --------------------------------------------------------- device_cancel */
if ($action === 'device_cancel') {
    unset($_SESSION['lm_github_device']);
    lm_json(array('status' => 'success', 'message' => 'Device authorization cancelled.'));
}

/* ------------------------------------------------------------------ save */
if ($action === 'save') {
    if ($typed === '') {
        lm_json(array('status' => 'error', 'message' => 'Paste the token first.'));
    }
    if (strlen($typed) < 20) {
        lm_json(array('status' => 'error', 'message' => 'That does not look like a GitHub token. Paste the full token (ghp_… or github_pat_…).'));
    }
    if (preg_match('/\s/', $typed)) {
        lm_json(array('status' => 'error', 'message' => 'The token contains spaces or line breaks. Copy it again from GitHub.'));
    }

    $health = lm_secret_health();
    if (!$health['ok']) {
        lm_json(array('status' => 'error', 'message' => $health['message']));
    }

    $cipher = lm_encrypt($typed);

    // Never store something we cannot read back — that is how a token
    // "disappears" after a deploy that regenerated the key.
    if ($cipher === '' || lm_decrypt($cipher) !== $typed) {
        lm_json(array(
            'status' => 'error',
            'message' => 'The token could not be encrypted consistently. Check that LM/storage is writable and that '
                . 'LM/storage/app_secret.key is readable and owned by the PHP user.',
        ));
    }

    $connectedLogin = '';
    $connectedScopes = '';
    if (lm_github_available()) {
        $probeCheck = lm_github_token_probe($typed);
        if ($probeCheck['ok']) {
            $connectedLogin = (string) ($probeCheck['login'] ?? '');
            $connectedScopes = implode(', ', (array) ($probeCheck['scopes'] ?? array()));
        }
    }

    $saved = lm_update_setting(array(
        'github_token' => $cipher,
        'github_token_saved_at' => date('c'),
        'github_auth_method' => 'pat',
        'github_connected_login' => $connectedLogin,
        'github_connected_scopes' => $connectedScopes,
    ));

    if (!$saved) {
        lm_json(array(
            'status' => 'error',
            'message' => 'Could not write LM/settings.json. Verify write permissions (0640) on the LM folder.',
        ));
    }

    lm_github_purge_repo_cache();
    $state = lm_github_default_token_state();

    lm_json(array(
        'status' => 'success',
        'message' => ($connectedLogin !== ''
            ? 'Token saved & verified as @' . $connectedLogin . ' — stored encrypted for private/public repos and cron pulls.'
            : 'Token saved and verified — it is stored encrypted and will survive a page reload.'),
        'token_state' => $state['state'],
        'masked' => $state['masked'],
        'saved_at' => $state['saved_at'],
        'length' => $state['length'],
        'auth_method' => 'pat',
        'login' => $connectedLogin,
        'scopes' => $connectedScopes !== '' ? array_map('trim', explode(',', $connectedScopes)) : array(),
    ));
}

/* ---------------------------------------------------------------- reveal */
if ($action === 'reveal') {
    $state = lm_github_default_token_state();

    if ($state['state'] === 'none') {
        lm_json(array('status' => 'error', 'message' => 'No token is stored yet.'));
    }
    if ($state['state'] === 'unreadable') {
        lm_json(array(
            'status' => 'error',
            'message' => 'A token is stored but cannot be decrypted — LM/storage/app_secret.key has changed since it was saved. '
                . 'Reconnect GitHub or paste a new token.',
        ));
    }

    $authMethod = (string) lm_setting('github_auth_method', '');
    if ($authMethod === 'oauth' || $authMethod === 'device') {
        lm_json(array(
            'status' => 'error',
            'message' => 'OAuth connections stay encrypted on the server and are never exported to the browser. '
                . 'Use Verify connection to test access, or Disconnect to revoke it.',
        ));
    }

    lm_json(array(
        'status' => 'success',
        'token' => lm_github_default_token(),
        'masked' => $state['masked'],
        'saved_at' => $state['saved_at'],
    ));
}

/* ----------------------------------------------------------------- clear */
if ($action === 'clear' || $action === 'disconnect') {
    if (!lm_github_disconnect()) {
        lm_json(array('status' => 'error', 'message' => 'Could not write LM/settings.json.'));
    }

    lm_json(array(
        'status' => 'success',
        'message' => 'GitHub disconnected. Projects with their own token keep working.',
        'token_state' => 'none',
    ));
}

/* ------------------------------------------------------------------ test */
$source = $typed !== '' ? 'typed' : 'saved';
$token = $typed !== '' ? $typed : lm_github_default_token();

if ($token === '') {
    $state = lm_github_default_token_state();
    $message = $state['state'] === 'unreadable'
        ? 'A GitHub credential is stored but cannot be decrypted. Reconnect with GitHub or paste a fresh token.'
        : 'GitHub is not connected yet. Click Connect with GitHub or paste a token to test.';
    lm_json(array('status' => 'error', 'message' => $message));
}

if (!lm_github_available() && !isset($GLOBALS['lm_github_api_transport'])) {
    lm_json(array('status' => 'error', 'message' => 'The PHP cURL extension is required to reach GitHub.'));
}

$probe = lm_github_token_probe($token);

if (!$probe['ok']) {
    lm_json(array('status' => 'error', 'message' => $probe['error'] !== '' ? $probe['error'] : 'GitHub rejected this connection.'));
}

$warnings = array();
if (($probe['kind'] === 'classic' || $probe['kind'] === 'oauth') && !empty($probe['scopes'])) {
    $hasRepoScope = in_array('repo', $probe['scopes'], true);
    $hasPublicScope = in_array('public_repo', $probe['scopes'], true);
    if (!$hasRepoScope && !$hasPublicScope) {
        $warnings[] = 'This connection has neither the "repo" nor "public_repo" scope, so private repositories will return 404.';
    } elseif (!$hasRepoScope) {
        $warnings[] = 'This connection only has "public_repo" — private repositories will not be visible.';
    }
}

if ($source === 'saved') {
    lm_update_setting(array(
        'github_connected_login' => (string) ($probe['login'] ?? ''),
        'github_connected_scopes' => implode(', ', (array) ($probe['scopes'] ?? array())),
    ));
}

$message = 'Connection verified — signed in as @' . $probe['login'] . '.';
if ($source === 'saved') {
    $message .= ' Shared across private & public repositories and automated cron pulls.';
} else {
    $message .= ' Press Save token to keep it.';
}

lm_json(array(
    'status' => 'success',
    'message' => $message,
    'source' => $source,
    'login' => $probe['login'],
    'name' => $probe['name'],
    'kind' => $probe['kind'],
    'scopes' => $probe['scopes'],
    'repositories' => $probe['repositories'],
    'private_repositories' => $probe['private_repositories'],
    'remaining' => $probe['remaining'],
    'limit' => $probe['limit'],
    'warnings' => $warnings,
));
