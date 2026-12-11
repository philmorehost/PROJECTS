<?php
/**
 * tests/github_oauth_test.php — hardened one-time GitHub OAuth + Device Flow +
 * encrypted shared connection tests.
 *
 * Verifies:
 *   1. Encrypted OAuth Client Secret & token storage (`lm_encrypt` / `lm_decrypt`)
 *   2. One-click OAuth Redirect (`scope=repo`, 256-bit state, RFC 7636 S256 PKCE)
 *   3. CSRF state validation, single-use state consumption, TTL expiry, admin
 *      binding, open-redirect allowlist, and TLS-only non-loopback transport
 *   4. Private + public repository access and `cron.php` auto-pull inheritance
 *      from the single shared OAuth connection
 *   5. GitHub OAuth Device Flow (`device_start`, `device_poll`, `slow_down`,
 *      session-only `device_code`, encrypted token persistence)
 *   6. Clean disconnect & `health.php` stray-HTML / raw `session_start` checks
 *
 * Usage: php tests/github_oauth_test.php   (exit 0 = all pass)
 */

$failures = 0;
$checks = 0;

function check($name, $condition, $detail = '')
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "ok    {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$name}" . ($detail !== '' ? "\n      " . $detail : '') . "\n";
}

$GLOBALS['lm_test_base'] = sys_get_temp_dir() . '/lm_gh_oauth_' . getmypid();
$GLOBALS['lm_test_storage'] = $GLOBALS['lm_test_base'] . '/storage';
@mkdir($GLOBALS['lm_test_storage'] . '/cache', 0777, true);
@mkdir($GLOBALS['lm_test_storage'] . '/logs', 0777, true);

$GLOBALS['lm_test_settings'] = array(
    'site_url' => 'https://licenses.example.com/LM',
    'github_api_base' => 'https://api.github.com',
);

if (!function_exists('lm_storage_dir')) {
    function lm_storage_dir()
    {
        return $GLOBALS['lm_test_storage'];
    }
}
if (!function_exists('lm_settings')) {
    function lm_settings($reload = false)
    {
        return $GLOBALS['lm_test_settings'];
    }
}
if (!function_exists('lm_setting')) {
    function lm_setting($key, $default = null)
    {
        return array_key_exists($key, $GLOBALS['lm_test_settings'])
            ? $GLOBALS['lm_test_settings'][$key]
            : $default;
    }
}
if (!function_exists('lm_update_setting')) {
    function lm_update_setting($key, $value = null)
    {
        $patch = is_array($key) ? $key : array($key => $value);
        foreach ($patch as $k => $v) {
            $GLOBALS['lm_test_settings'][$k] = $v;
        }
        return true;
    }
}
if (!function_exists('lm_log')) {
    function lm_log($channel, $message) {}
}

$_SESSION = array(
    'admin_logged_in' => true,
    'admin_username' => 'philmore',
);

require_once __DIR__ . '/../includes/lm_config.php';
require_once __DIR__ . '/../includes/github.php';

/* --------------------------------------------------------------------------
 * 1. Open-redirect allowlist & TLS enforcement
 * -------------------------------------------------------------------------- */
check(
    'return_to allowlists github-updates.php',
    lm_github_oauth_return_target('github-updates.php') === 'github-updates.php'
);
check(
    'return_to blocks external URLs',
    lm_github_oauth_return_target('https://attacker.example/steal') === 'settings.php#github'
);
check(
    'return_to blocks protocol-relative URLs',
    lm_github_oauth_return_target('//attacker.example/steal') === 'settings.php#github'
);

$insecurePost = lm_github_oauth_http_post('http://github.com/login/oauth/access_token', array('code' => 'abc'));
check(
    'OAuth HTTP client refuses non-HTTPS external URLs',
    $insecurePost['ok'] === false && strpos($insecurePost['error'], 'unencrypted') !== false,
    json_encode($insecurePost)
);

/* --------------------------------------------------------------------------
 * 1b. Zero-setup automated connection out of the box (no manual Client ID)
 * -------------------------------------------------------------------------- */
$zeroCfg = lm_github_oauth_config();
check(
    'fresh install uses built-in automated Device Flow connector with zero manual setup',
    $zeroCfg['mode'] === 'device'
        && $zeroCfg['using_builtin_client'] === true
        && $zeroCfg['effective_client_id'] === LM_GITHUB_DEFAULT_CLIENT_ID
        && $zeroCfg['client_id'] === ''
);

$zeroCapturedClientId = '';
$GLOBALS['lm_github_oauth_transport'] = function ($url, array $params) use (&$zeroCapturedClientId) {
    $zeroCapturedClientId = (string) ($params['client_id'] ?? '');
    return array(
        'ok' => true,
        'status' => 200,
        'data' => array(
            'device_code' => 'zero_cfg_device_code',
            'user_code' => 'AUTO-1234',
            'verification_uri' => 'https://github.com/login/device',
            'expires_in' => 900,
            'interval' => 5,
        ),
        'error' => '',
    );
};
$zeroStart = lm_github_device_start();
check(
    'lm_github_device_start works immediately out of the box without manual OAuth setup',
    $zeroStart['ok'] === true
        && $zeroStart['user_code'] === 'AUTO-1234'
        && $zeroCapturedClientId === LM_GITHUB_DEFAULT_CLIENT_ID
);
unset($_SESSION['lm_github_device'], $GLOBALS['lm_github_oauth_transport']);

/* --------------------------------------------------------------------------
 * 2. Encrypted OAuth App credentials
 * -------------------------------------------------------------------------- */
$badClient = lm_github_oauth_save_credentials('not a valid client id!', null, false);
check('rejects malformed OAuth Client ID', $badClient['ok'] === false);

$badSecret = lm_github_oauth_save_credentials('Ov23liAbCdEf123456', 'short', false);
check('rejects short OAuth Client Secret', $badSecret['ok'] === false);

$rawSecret = 'ghs_SecretForOAuthApp_9876543210abcdef';
$savedOAuth = lm_github_oauth_save_credentials('Ov23liAbCdEf123456', $rawSecret, false);
check('saves valid OAuth Client ID + Client Secret', $savedOAuth['ok'] === true, $savedOAuth['error']);
check(
    'Client Secret is encrypted at rest (never plaintext in settings)',
    !empty($GLOBALS['lm_test_settings']['github_oauth_client_secret'])
        && $GLOBALS['lm_test_settings']['github_oauth_client_secret'] !== $rawSecret
        && strpos($GLOBALS['lm_test_settings']['github_oauth_client_secret'], $rawSecret) === false
);

$cfg = lm_github_oauth_config();
check('lm_github_oauth_config decrypts Client Secret & selects redirect mode',
    $cfg['mode'] === 'redirect'
    && $cfg['client_id'] === 'Ov23liAbCdEf123456'
    && $cfg['client_secret'] === $rawSecret
    && $cfg['callback_url'] === 'https://licenses.example.com/LM/admin/github-oauth.php'
);

// Saving Client ID with empty secret keeps existing encrypted secret.
$keptSecret = lm_github_oauth_save_credentials('Ov23liAbCdEf123456', '', false);
check(
    'saving blank Client Secret preserves existing encrypted secret',
    $keptSecret['ok'] === true && $keptSecret['config']['has_secret'] === true
);

/* --------------------------------------------------------------------------
 * 3. One-Click OAuth Redirect + PKCE + CSRF / Replay / Expiry defenses
 * -------------------------------------------------------------------------- */
$begin = lm_github_oauth_begin('github-updates.php');
check('lm_github_oauth_begin succeeds in redirect mode', $begin['ok'] === true, $begin['error']);

$parsedAuth = parse_url($begin['authorize_url']);
parse_str((string) ($parsedAuth['query'] ?? ''), $authQuery);

check('authorize URL targets github.com over HTTPS',
    ($parsedAuth['scheme'] ?? '') === 'https'
    && ($parsedAuth['host'] ?? '') === 'github.com'
    && ($parsedAuth['path'] ?? '') === '/login/oauth/authorize'
);
check('authorize URL requests repo scope (private + public repos)', ($authQuery['scope'] ?? '') === 'repo');
check('authorize URL carries 256-bit hex state', isset($authQuery['state']) && strlen($authQuery['state']) === 64);
check('authorize URL carries S256 PKCE challenge',
    ($authQuery['code_challenge_method'] ?? '') === 'S256'
    && !empty($authQuery['code_challenge'])
);

$sessionVerifier = $_SESSION['lm_github_oauth']['verifier'] ?? '';
$expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $sessionVerifier, true)), '+/', '-_'), '=');
check('PKCE S256 challenge matches session code_verifier', $expectedChallenge === $authQuery['code_challenge']);

// 3a. Forged state is rejected AND consumes session state (single-use).
$forged = lm_github_oauth_complete(array(
    'code' => 'valid_code_1',
    'state' => str_repeat('a', 64),
));
check('callback rejects mismatched OAuth state (CSRF defense)', $forged['ok'] === false);
check('session OAuth state is consumed immediately on failed attempt', !isset($_SESSION['lm_github_oauth']));

// 3b. Expired state is rejected (> 10 minutes).
$beginExpired = lm_github_oauth_begin('settings.php#github');
$_SESSION['lm_github_oauth']['created_at'] = time() - 601;
$expiredState = $_SESSION['lm_github_oauth']['state'];
$expiredRes = lm_github_oauth_complete(array('code' => 'valid_code_2', 'state' => $expiredState));
check('callback rejects expired OAuth state (>600s)', $expiredRes['ok'] === false && strpos($expiredRes['error'], 'expired') !== false);

// 3c. Admin session mismatch is rejected.
$beginAdminSwap = lm_github_oauth_begin('settings.php#github');
$swapState = $_SESSION['lm_github_oauth']['state'];
$_SESSION['admin_username'] = 'someone_else';
$swapRes = lm_github_oauth_complete(array('code' => 'valid_code_3', 'state' => $swapState));
check('callback rejects admin session change mid-flow', $swapRes['ok'] === false);
$_SESSION['admin_username'] = 'philmore';

// 3d. Full valid OAuth code + PKCE exchange -> encrypted token + repo cache purge.
$oauthToken = 'gho_OneTimeConnectedTokenForPrivateAndPublic99';
$capturedOAuthPosts = array();

$GLOBALS['lm_github_oauth_transport'] = function ($url, array $params) use (&$capturedOAuthPosts, $oauthToken) {
    $capturedOAuthPosts[] = array('url' => $url, 'params' => $params);
    return array(
        'ok' => true,
        'status' => 200,
        'data' => array(
            'access_token' => $oauthToken,
            'scope' => 'repo',
            'token_type' => 'bearer',
        ),
        'error' => '',
    );
};

$GLOBALS['lm_github_api_transport'] = function ($path, $token, $options, $out) use ($oauthToken) {
    if ($token !== $oauthToken) {
        $out['status'] = 401;
        $out['error'] = 'Bad credentials';
        return $out;
    }
    if ($path === '/user') {
        $out['ok'] = true;
        $out['status'] = 200;
        $out['data'] = array('login' => 'philmorehost', 'name' => 'Philmore Host');
        $out['headers'] = array(
            'x-oauth-scopes' => 'repo',
            'x-ratelimit-limit' => '5000',
            'x-ratelimit-remaining' => '4998',
        );
        $out['rate_limit'] = array('remaining' => 4998, 'limit' => 5000);
        return $out;
    }
    if (strpos($path, '/user/repos') === 0) {
        $out['ok'] = true;
        $out['status'] = 200;
        $out['data'] = array(
            array(
                'full_name' => 'philmorehost/PROJECTS',
                'name' => 'PROJECTS',
                'owner' => array('login' => 'philmorehost'),
                'private' => true,
                'default_branch' => 'main',
                'pushed_at' => '2026-12-04T10:00:00Z',
                'description' => 'Private monorepo',
            ),
            array(
                'full_name' => 'philmorehost/public-sdk',
                'name' => 'public-sdk',
                'owner' => array('login' => 'philmorehost'),
                'private' => false,
                'default_branch' => 'main',
                'pushed_at' => '2026-12-03T10:00:00Z',
                'description' => 'Public SDK',
            ),
        );
        $out['headers'] = array('link' => '<https://api.github.com/user/repos?page=2>; rel="last"');
        return $out;
    }
    return $out;
};

// Seed a stale repo cache file to verify OAuth connection purges it.
$staleCache = $GLOBALS['lm_test_storage'] . '/cache/github-repos-deadbeef1234.json';
file_put_contents($staleCache, '{}');

$beginValid = lm_github_oauth_begin('github-updates.php');
$validState = $_SESSION['lm_github_oauth']['state'];
$validVerifier = $_SESSION['lm_github_oauth']['verifier'];

$done = lm_github_oauth_complete(array(
    'code' => 'gh_auth_code_xyz',
    'state' => $validState,
));

check('valid OAuth callback completes cleanly', $done['ok'] === true, $done['error']);
check('callback preserves allowlisted return_to', $done['return_to'] === 'github-updates.php');
check('callback resolves GitHub @login', $done['login'] === 'philmorehost');
check('callback emits zero scope warnings when repo scope is granted', empty($done['warnings']));
check('code exchange sent PKCE code_verifier & decrypted client_secret',
    count($capturedOAuthPosts) === 1
    && ($capturedOAuthPosts[0]['params']['code_verifier'] ?? '') === $validVerifier
    && ($capturedOAuthPosts[0]['params']['client_secret'] ?? '') === $rawSecret
);
check('stale repository cache is purged on connect', !is_file($staleCache));

// Replay of the exact same callback must fail because state is single-use.
$replay = lm_github_oauth_complete(array(
    'code' => 'gh_auth_code_xyz',
    'state' => $validState,
));
check('replaying a used OAuth callback is rejected', $replay['ok'] === false);

// Verify encrypted token storage & decryption.
$rawStoredToken = (string) lm_setting('github_token', '');
check(
    'connected OAuth token is encrypted in settings (not plaintext)',
    $rawStoredToken !== '' && $rawStoredToken !== $oauthToken && strpos($rawStoredToken, 'gho_') === false
);
check('lm_github_default_token decrypts the connected gho_ token', lm_github_default_token() === $oauthToken);
check('connection metadata records oauth method & @philmorehost',
    lm_setting('github_auth_method') === 'oauth'
    && lm_setting('github_connected_login') === 'philmorehost'
    && lm_setting('github_connected_scopes') === 'repo'
);

/* --------------------------------------------------------------------------
 * 4. Private + Public Repositories & Cron Auto-Pull Share the Connection
 * -------------------------------------------------------------------------- */
$cronProjectTier = array(
    'id' => 7,
    'tier_name' => 'DGV7 SaaS',
    'tier_code' => 'dgv7-saas',
    'github_repo' => 'philmorehost/PROJECTS',
    'github_branch' => 'main',
    'github_subdir' => 'VTU/DGV7.0-SAAS',
    'github_token' => '', // No per-project PAT — relies on one-time GitHub connection!
    'github_auto_pull' => 1,
);

$tierCfg = lm_github_tier_config($cronProjectTier);
check(
    'cron auto-pull project inherits shared OAuth connection automatically',
    $tierCfg['auto_pull'] === true
        && $tierCfg['has_default_token'] === true
        && $tierCfg['token_source'] === 'default'
        && $tierCfg['token'] === $oauthToken
        && lm_github_tier_token($cronProjectTier) === $oauthToken,
    json_encode($tierCfg)
);

$repoList = lm_github_list_repos(lm_github_default_token(), array('refresh' => true));
$privateCount = 0;
$publicCount = 0;
foreach ((array) ($repoList['repos'] ?? array()) as $r) {
    if (!empty($r['private'])) {
        $privateCount++;
    } else {
        $publicCount++;
    }
}
check(
    'shared OAuth connection lists both private and public repositories',
    $repoList['ok'] === true && $privateCount === 1 && $publicCount === 1,
    json_encode($repoList)
);

/* --------------------------------------------------------------------------
 * 5. GitHub OAuth Device Flow (Client ID only — no Client Secret needed)
 * -------------------------------------------------------------------------- */
lm_github_disconnect();
check('lm_github_disconnect clears token & metadata',
    lm_github_default_token() === ''
    && lm_setting('github_auth_method', '') === ''
    && lm_setting('github_connected_login', '') === ''
);

$deviceOnly = lm_github_oauth_save_credentials('Iv1.9876543210fedcba', null, true);
check('Client ID without secret selects device mode',
    $deviceOnly['ok'] === true && $deviceOnly['config']['mode'] === 'device' && $deviceOnly['config']['has_secret'] === false
);

$deviceToken = 'gho_DeviceFlowConnectedTokenPrivatePublic88';
$pollStage = 0;
$GLOBALS['lm_github_oauth_transport'] = function ($url, array $params) use (&$pollStage, $deviceToken) {
    if (strpos($url, '/login/device/code') !== false) {
        return array(
            'ok' => true,
            'status' => 200,
            'data' => array(
                'device_code' => 'secret_server_side_device_code_999',
                'user_code' => 'WDJB-MJHT',
                'verification_uri' => 'https://github.com/login/device',
                'expires_in' => 900,
                'interval' => 5,
            ),
            'error' => '',
        );
    }
    $pollStage++;
    if ($pollStage === 1) {
        return array(
            'ok' => true,
            'status' => 200,
            'data' => array('error' => 'slow_down', 'interval' => 10),
            'error' => 'slow_down',
        );
    }
    return array(
        'ok' => true,
        'status' => 200,
        'data' => array('access_token' => $deviceToken, 'scope' => 'repo', 'token_type' => 'bearer'),
        'error' => '',
    );
};

$GLOBALS['lm_github_api_transport'] = function ($path, $token, $options, $out) use ($deviceToken) {
    if ($token === $deviceToken && $path === '/user') {
        $out['ok'] = true;
        $out['status'] = 200;
        $out['data'] = array('login' => 'philmorehost', 'name' => 'Philmore Host');
        $out['headers'] = array('x-oauth-scopes' => 'repo', 'x-ratelimit-limit' => '5000', 'x-ratelimit-remaining' => '4999');
        $out['rate_limit'] = array('remaining' => 4999, 'limit' => 5000);
        return $out;
    }
    if ($token === $deviceToken && strpos($path, '/user/repos') === 0) {
        $out['ok'] = true;
        $out['status'] = 200;
        $out['data'] = array(array('full_name' => 'philmorehost/PROJECTS', 'private' => true));
        return $out;
    }
    return $out;
};

$started = lm_github_device_start();
check('lm_github_device_start returns user_code without leaking device_code',
    $started['ok'] === true
    && $started['user_code'] === 'WDJB-MJHT'
    && !array_key_exists('device_code', $started)
    && ($_SESSION['lm_github_device']['device_code'] ?? '') === 'secret_server_side_device_code_999'
);

// Fast-forward next_poll_at to test slow_down handling.
$_SESSION['lm_github_device']['next_poll_at'] = time() - 1;
$firstPoll = lm_github_device_poll();
check('device_poll honors slow_down and increases interval to 10s',
    $firstPoll['ok'] === true && $firstPoll['state'] === 'pending' && $firstPoll['interval'] === 10
);

$_SESSION['lm_github_device']['next_poll_at'] = time() - 1;
$secondPoll = lm_github_device_poll();
check('device_poll completes & encrypts token once approved on GitHub',
    $secondPoll['ok'] === true
    && $secondPoll['state'] === 'connected'
    && $secondPoll['login'] === 'philmorehost'
    && !isset($_SESSION['lm_github_device'])
    && lm_github_default_token() === $deviceToken
    && lm_setting('github_auth_method') === 'device'
);

/* --------------------------------------------------------------------------
 * 6. Health invariants on touched PHP files (no raw session_start, no stray HTML)
 * -------------------------------------------------------------------------- */
ob_start();
require_once __DIR__ . '/../health.php';
ob_end_clean();

$touchedFiles = array(
    'includes/github.php',
    'admin/github-oauth.php',
    'admin/ajax_github_token.php',
    'admin/settings.php',
    'admin/github-updates.php',
);

foreach ($touchedFiles as $rel) {
    $full = dirname(__DIR__) . '/' . $rel;
    $src = (string) file_get_contents($full);
    $strays = lm_health_stray_html($src);
    check("{$rel} has zero stray PHP/HTML leaks", empty($strays), json_encode($strays));
    check("{$rel} does not call raw session_start()", !preg_match('/(?<![A-Za-z0-9_])@?session_start\s*\(/', $src));
}

/* ------------------------------------------------------------------ cleanup */
foreach (array(
    $GLOBALS['lm_test_storage'] . '/cache',
    $GLOBALS['lm_test_storage'] . '/logs',
    $GLOBALS['lm_test_storage'],
    $GLOBALS['lm_test_base'],
) as $dir) {
    if (is_dir($dir)) {
        foreach ((array) @glob($dir . '/*') as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}

echo "\n{$checks} checks, {$failures} failed.\n";
exit($failures > 0 ? 1 : 0);
