<?php
/**
 * License Manager — GitHub update source.
 *
 * Lets the License Manager pull a release straight from a GitHub repository
 * (public OR private) instead of uploading a ZIP by hand.
 *
 * Private repositories: fine-grained PAT with "Contents: Read", or a classic
 * PAT with the "repo" scope. Tokens are encrypted at rest with the LM app
 * secret (see lm_encrypt()).
 *
 * PHP 7.4 compatible.
 *
 * @package LicenseManager
 */

require_once __DIR__ . '/lm_config.php';
require_once __DIR__ . '/updates.php';
require_once __DIR__ . '/notifications.php';

if (!function_exists('lm_github_available')) {
    /** @return bool */
    function lm_github_available()
    {
        return function_exists('curl_init')
            || (isset($GLOBALS['lm_github_api_transport']) && is_callable($GLOBALS['lm_github_api_transport']));
    }
}

if (!function_exists('lm_github_api_base')) {
    /** @return string */
    function lm_github_api_base()
    {
        $settings = lm_settings();
        $base = rtrim(trim((string) ($settings['github_api_base'] ?? '')), '/');
        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            $base = 'https://api.github.com';
        }
        return $base;
    }
}

if (!function_exists('lm_github_web_base')) {
    /**
     * Web host for GitHub OAuth & Device Flow endpoints.
     *
     * Maps `https://api.github.com` to `https://github.com`, and strips
     * `/api/v3` or `/api` for GitHub Enterprise installations.
     *
     * @return string
     */
    function lm_github_web_base()
    {
        $explicit = rtrim(trim((string) lm_setting('github_web_base', '')), '/');
        if ($explicit !== '' && preg_match('#^https?://#i', $explicit)) {
            return $explicit;
        }

        $api = lm_github_api_base();
        $host = strtolower((string) parse_url($api, PHP_URL_HOST));
        if ($host === '' || $host === 'api.github.com') {
            return 'https://github.com';
        }

        $stripped = preg_replace('#/api(?:/v\d+)?$#i', '', $api);
        return $stripped !== '' ? $stripped : 'https://github.com';
    }
}

if (!function_exists('lm_github_parse_repo')) {
    /**
     * Accept "owner/repo", a full GitHub URL, URL with .git or /tree/branch.
     *
     * @param string $input
     * @return array|false ['owner'=>string,'repo'=>string,'branch'=>string]
     */
    function lm_github_parse_repo($input)
    {
        $input = trim((string) $input);
        if ($input === '') {
            return false;
        }

        $branch = '';
        $owner = '';
        $repo = '';

        if (preg_match('~github\.com[/:]([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?(?:/(?:tree|blob)/([^\s?#]+))?(?:[?#].*)?$~i', $input, $m)) {
            $owner = $m[1];
            $repo = $m[2];
            if (!empty($m[3])) {
                $branch = trim($m[3], '/');
            }
        } elseif (preg_match('#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$#', $input, $m)) {
            $owner = $m[1];
            $repo = $m[2];
        } else {
            return false;
        }

        $repo = preg_replace('/\.git$/i', '', $repo);
        if ($owner === '' || $repo === '') {
            return false;
        }

        return array('owner' => $owner, 'repo' => $repo, 'branch' => $branch);
    }
}

if (!function_exists('lm_github_default_token')) {
    /**
     * Shared GitHub token configured once in Settings.
     *
     * Every project without its own PAT uses this one, so a new project only
     * needs a repository name. Stored encrypted in settings.json.
     *
     * @return string
     */
    function lm_github_default_token()
    {
        $stored = trim((string) lm_setting('github_token', ''));
        if ($stored === '') {
            return '';
        }

        $plain = trim(lm_decrypt($stored));
        if ($plain !== '') {
            return $plain;
        }

        // Tolerate a token that was written to settings.json by hand.
        if (preg_match('/^(gh[pousr]_|github_pat_)/', $stored)) {
            return $stored;
        }

        return '';
    }
}

if (!function_exists('lm_github_mask_token')) {
    /**
     * Short safe representation of a token: ghp_1a2b…9f3c
     *
     * @param string $token
     * @return string
     */
    function lm_github_mask_token($token)
    {
        $token = (string) $token;
        $length = strlen($token);
        if ($length === 0) {
            return '';
        }
        if ($length <= 12) {
            return str_repeat('•', max(3, $length - 2)) . substr($token, -2);
        }
        return substr($token, 0, 7) . '…' . substr($token, -4);
    }
}

if (!function_exists('lm_github_default_token_state')) {
    /**
     * Describe what is stored in Settings → GitHub Access Token.
     *
     * Distinguishes "nothing stored" from "stored but unreadable", which is
     * what a regenerated app_secret.key looks like from the outside: the token
     * is there, pulls fail, and nothing on screen explains why.
     *
     * @return array{state:string,masked:string,saved_at:string,length:int,raw_length:int}
     */
    function lm_github_default_token_state()
    {
        $stored = trim((string) lm_setting('github_token', ''));

        $out = array(
            'state' => 'none',
            'masked' => '',
            'saved_at' => (string) lm_setting('github_token_saved_at', ''),
            'length' => 0,
            'raw_length' => strlen($stored),
            'healed' => false,
            'key_recovered' => false,
        );

        if ($stored === '') {
            return $out;
        }

        $plain = trim(lm_decrypt($stored));
        if ($plain === '' && preg_match('/^(gh[pousr]_|github_pat_)/', $stored)) {
            // Written by hand into settings.json without encryption.
            $plain = $stored;
        }

        if ($plain === '') {
            $out['state'] = 'unreadable';
            return $out;
        }

        // Decrypted with an older key (the key file was replaced by a deploy):
        // re-encrypt under the current key so this only happens once.
        $usedKey = lm_secret_used_for();
        $currentKey = lm_app_secret();
        $out['healed'] = false;

        if ($usedKey !== '' && $usedKey !== $currentKey) {
            $reencrypted = lm_encrypt($plain);
            if ($reencrypted !== '' && lm_decrypt_with_key($reencrypted, $currentKey) === $plain) {
                if (lm_update_setting(array('github_token' => $reencrypted))) {
                    $out['healed'] = true;
                }
            }
        }

        $out['state'] = 'ok';
        $out['masked'] = lm_github_mask_token($plain);
        $out['length'] = strlen($plain);
        $out['key_recovered'] = ($usedKey !== '' && $usedKey !== $currentKey);
        return $out;
    }
}

if (!function_exists('lm_github_tier_token')) {
    /**
     * Resolve the PAT for a tier: its own token, otherwise the shared one.
     *
     * @param array $tier
     * @return string
     */
    function lm_github_tier_token(array $tier)
    {
        $stored = trim((string) ($tier['github_token'] ?? ''));
        if ($stored !== '') {
            $own = trim(lm_decrypt($stored));
            if ($own !== '') {
                return $own;
            }
        }

        return lm_github_default_token();
    }
}

if (!function_exists('lm_github_token_source')) {
    /**
     * Where a tier's credentials come from.
     *
     * @param array $tier
     * @return string project|default|none
     */
    function lm_github_token_source(array $tier)
    {
        $stored = trim((string) ($tier['github_token'] ?? ''));
        if ($stored !== '' && trim(lm_decrypt($stored)) !== '') {
            return 'project';
        }

        return lm_github_default_token() !== '' ? 'default' : 'none';
    }
}

if (!function_exists('lm_github_token_probe')) {
    /**
     * Describe a token: who it belongs to, how many repositories it can see
     * and what scopes it carries.
     *
     * @param string $token
     * @return array
     */
    function lm_github_token_probe($token)
    {
        $token = trim((string) $token);
        $tokenKind = 'classic';
        if (strpos($token, 'github_pat_') === 0) {
            $tokenKind = 'fine-grained';
        } elseif (strpos($token, 'gho_') === 0 || strpos($token, 'ghu_') === 0) {
            $tokenKind = 'oauth';
        }

        $out = array(
            'ok' => false,
            'error' => '',
            'login' => '',
            'name' => '',
            'kind' => $tokenKind,
            'scopes' => array(),
            'repositories' => null,
            'private_repositories' => null,
            'remaining' => null,
            'limit' => null,
        );

        if ($token === '') {
            $out['error'] = 'No token to test yet.';
            return $out;
        }

        $user = lm_github_request('/user', $token);
        if (!$user['ok']) {
            $out['error'] = $user['error'];
            return $out;
        }

        $data = is_array($user['data']) ? $user['data'] : array();
        $out['login'] = (string) ($data['login'] ?? '');
        $out['name'] = (string) ($data['name'] ?? '');
        $out['remaining'] = $user['rate_limit']['remaining'];
        $out['limit'] = $user['rate_limit']['limit'];

        // Count every repository the token can reach, including organisations.
        // One row per page keeps the call cheap; the Link header carries the total.
        $repos = lm_github_request('/user/repos?per_page=1&affiliation=owner,collaborator,organization_member', $token);
        if ($repos['ok']) {
            $count = is_array($repos['data']) ? count($repos['data']) : 0;
            $linkHeader = (string) ($repos['headers']['link'] ?? '');
            if ($linkHeader !== '' && preg_match('/[?&]page=(\d+)>;\s*rel="last"/', $linkHeader, $matches)) {
                $count = (int) $matches[1];
            }
            $out['repositories'] = $count;
        }

        if (!empty($user['headers']['x-oauth-scopes'])) {
            $scopes = array_filter(array_map('trim', explode(',', (string) $user['headers']['x-oauth-scopes'])));
            $out['scopes'] = array_values($scopes);
        }

        // Fine-grained tokens report their permissions on a different header.
        if (empty($out['scopes']) && !empty($user['headers']['x-accepted-github-permissions'])) {
            $out['scopes'] = array_map('trim', explode(',', (string) $user['headers']['x-accepted-github-permissions']));
        }

        $out['ok'] = true;
        return $out;
    }
}

if (!function_exists('lm_github_purge_repo_cache')) {
    /**
     * Drop cached repository lists and short-lived API responses after the
     * GitHub connection changes so private repositories appear immediately.
     *
     * @return void
     */
    function lm_github_purge_repo_cache()
    {
        if (function_exists('lm_github_cache_forget')) {
            lm_github_cache_forget();
        }
        $cacheDir = lm_storage_dir() . DIRECTORY_SEPARATOR . 'cache';
        if (is_dir($cacheDir)) {
            foreach ((array) @glob($cacheDir . DIRECTORY_SEPARATOR . 'github-repos-*.json') as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }
}

if (!function_exists('lm_github_oauth_return_target')) {
    /**
     * Allowlist the post-OAuth return target inside `admin/` so open redirects
     * are impossible even if a request parameter is tampered with.
     *
     * @param string $raw
     * @return string
     */
    function lm_github_oauth_return_target($raw)
    {
        $raw = trim((string) $raw);
        if ($raw === 'github-updates.php') {
            return 'github-updates.php';
        }
        return 'settings.php#github';
    }
}

if (!defined('LM_GITHUB_DEFAULT_CLIENT_ID')) {
    // Public GitHub OAuth Device Flow Client ID used out-of-the-box when no
    // custom OAuth App is configured in Settings, enabling zero-setup automated
    // authorization on any self-hosted domain without callback registration.
    define('LM_GITHUB_DEFAULT_CLIENT_ID', '178c6fc778ccc68e1d6a');
}

if (!function_exists('lm_github_oauth_config')) {
    /**
     * Read and decrypt the GitHub OAuth App settings and active connection metadata.
     *
     * Falls back automatically to `LM_GITHUB_DEFAULT_CLIENT_ID` in Device Flow
     * mode when no custom OAuth App is configured, so admins can connect with
     * one click immediately after installation.
     *
     * @return array
     */
    function lm_github_oauth_config()
    {
        $clientId = trim((string) lm_setting('github_oauth_client_id', ''));
        $rawSecret = trim((string) lm_setting('github_oauth_client_secret', ''));
        $secret = '';
        $secretState = 'none';

        if ($rawSecret !== '') {
            $secret = trim((string) lm_decrypt($rawSecret));
            if ($secret === '') {
                $secretState = 'unreadable';
            } else {
                $secretState = 'ok';
                if (function_exists('lm_secret_used_for') && function_exists('lm_app_secret')) {
                    $usedKey = lm_secret_used_for();
                    $currentKey = lm_app_secret();
                    if ($usedKey !== '' && $usedKey !== $currentKey) {
                        $reencrypted = lm_encrypt($secret);
                        if ($reencrypted !== '' && lm_decrypt_with_key($reencrypted, $currentKey) === $secret) {
                            lm_update_setting(array('github_oauth_client_secret' => $reencrypted));
                        }
                    }
                }
            }
        }

        $effectiveClientId = $clientId !== '' ? $clientId : LM_GITHUB_DEFAULT_CLIENT_ID;
        $mode = ($clientId !== '' && $secret !== '') ? 'redirect' : 'device';

        $callbackUrl = function_exists('lm_site_url')
            ? lm_site_url('admin/github-oauth.php')
            : 'admin/github-oauth.php';

        return array(
            'client_id' => $clientId,
            'effective_client_id' => $effectiveClientId,
            'using_builtin_client' => ($clientId === ''),
            'client_secret' => $secret,
            'has_client_id' => $effectiveClientId !== '',
            'has_custom_client_id' => $clientId !== '',
            'has_secret' => $secret !== '',
            'secret_state' => $secretState,
            'mode' => $mode,
            'callback_url' => $callbackUrl,
            'auth_method' => (string) lm_setting('github_auth_method', ''),
            'connected_login' => (string) lm_setting('github_connected_login', ''),
            'connected_scopes' => (string) lm_setting('github_connected_scopes', ''),
        );
    }
}

if (!function_exists('lm_github_oauth_save_credentials')) {
    /**
     * Validate and save the GitHub OAuth App Client ID and optional Client Secret
     * (encrypted at rest via lm_encrypt()).
     *
     * @param string      $clientId
     * @param string|null $clientSecret Null or '' keeps any existing secret unless $clearSecret is true
     * @param bool        $clearSecret
     * @return array{ok:bool,error:string,config:array}
     */
    function lm_github_oauth_save_credentials($clientId, $clientSecret = null, $clearSecret = false)
    {
        $clientId = trim((string) $clientId);
        if ($clientId !== '' && !preg_match('/^[A-Za-z0-9._\-]{8,128}$/', $clientId)) {
            return array(
                'ok' => false,
                'error' => 'That Client ID does not look valid. Copy the Client ID from GitHub → Developer settings → OAuth Apps (e.g. Ov23li… or Iv1.…).',
                'config' => lm_github_oauth_config(),
            );
        }

        $updates = array('github_oauth_client_id' => $clientId);

        if ($clearSecret || $clientId === '') {
            $updates['github_oauth_client_secret'] = '';
        } elseif ($clientSecret !== null && trim((string) $clientSecret) !== '') {
            $secret = trim((string) $clientSecret);
            if (preg_match('/\s/', $secret) || strlen($secret) < 16) {
                return array(
                    'ok' => false,
                    'error' => 'That Client Secret does not look valid. Copy the full Client Secret from GitHub without spaces.',
                    'config' => lm_github_oauth_config(),
                );
            }

            if (function_exists('lm_secret_health')) {
                $health = lm_secret_health();
                if (empty($health['ok'])) {
                    return array(
                        'ok' => false,
                        'error' => (string) ($health['message'] ?? 'Encryption key is not healthy.'),
                        'config' => lm_github_oauth_config(),
                    );
                }
            }

            $cipher = lm_encrypt($secret);
            if ($cipher === '' || lm_decrypt($cipher) !== $secret) {
                return array(
                    'ok' => false,
                    'error' => 'Could not encrypt the Client Secret consistently. Ensure LM/storage and LM/storage/app_secret.key are writable by PHP.',
                    'config' => lm_github_oauth_config(),
                );
            }
            $updates['github_oauth_client_secret'] = $cipher;
        }

        if (!lm_update_setting($updates)) {
            return array(
                'ok' => false,
                'error' => 'Could not save to LM/settings.json. Verify file write permissions on the LM folder.',
                'config' => lm_github_oauth_config(),
            );
        }

        return array(
            'ok' => true,
            'error' => '',
            'config' => lm_github_oauth_config(),
        );
    }
}

if (!function_exists('lm_github_oauth_http_post')) {
    /**
     * Hardened HTTPS POST helper for GitHub's OAuth and Device Flow endpoints.
     *
     * Never follows redirects (so credentials/codes cannot leak off-host) and
     * enforces TLS certificate verification on all non-loopback hosts.
     *
     * @param string $url
     * @param array  $params
     * @return array{ok:bool,status:int,data:array|null,error:string}
     */
    function lm_github_oauth_http_post($url, array $params)
    {
        if (isset($GLOBALS['lm_github_oauth_transport']) && is_callable($GLOBALS['lm_github_oauth_transport'])) {
            return call_user_func($GLOBALS['lm_github_oauth_transport'], $url, $params);
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $isLoopback = ($host === '127.0.0.1' || $host === 'localhost' || $host === '::1');

        if ($scheme !== 'https' && !($scheme === 'http' && $isLoopback)) {
            return array(
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => 'Refused to send GitHub OAuth credentials over an unencrypted URL.',
            );
        }

        if (!lm_github_available()) {
            return array(
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => 'The PHP cURL extension is required to connect to GitHub.',
            );
        }

        $version = defined('LM_VERSION') ? LM_VERSION : '9.6.1';
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params, '', '&'),
            CURLOPT_HTTPHEADER => array(
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
                'User-Agent: Philmore-License-Manager/' . $version,
            ),
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ));

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return array(
                'ok' => false,
                'status' => $status,
                'data' => null,
                'error' => 'Could not reach GitHub OAuth endpoint: ' . ($curlError !== '' ? $curlError : 'network error'),
            );
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            return array(
                'ok' => false,
                'status' => $status,
                'data' => null,
                'error' => 'GitHub returned an unexpected OAuth response (HTTP ' . $status . ').',
            );
        }

        return array(
            'ok' => ($status >= 200 && $status < 300),
            'status' => $status,
            'data' => $decoded,
            'error' => isset($decoded['error_description'])
                ? (string) $decoded['error_description']
                : (isset($decoded['error']) ? (string) $decoded['error'] : ''),
        );
    }
}

if (!function_exists('lm_github_store_connected_token')) {
    /**
     * Probe a GitHub OAuth/PAT token, verify encryption round-trip, persist it
     * as the shared connection, and clear stale repository caches.
     *
     * @param string $token
     * @param string $method oauth|device|pat
     * @return array{ok:bool,error:string,probe:array|null,state:array|null,warnings:array}
     */
    function lm_github_store_connected_token($token, $method = 'oauth')
    {
        $token = trim((string) $token);
        if ($token === '' || strlen($token) < 20 || preg_match('/\s/', $token)) {
            return array(
                'ok' => false,
                'error' => 'GitHub did not return a valid access token.',
                'probe' => null,
                'state' => null,
                'warnings' => array(),
            );
        }

        if (function_exists('lm_secret_health')) {
            $health = lm_secret_health();
            if (empty($health['ok'])) {
                return array(
                    'ok' => false,
                    'error' => (string) ($health['message'] ?? 'Encryption key is not healthy.'),
                    'probe' => null,
                    'state' => null,
                    'warnings' => array(),
                );
            }
        }

        $probe = lm_github_token_probe($token);
        if (!$probe['ok']) {
            return array(
                'ok' => false,
                'error' => $probe['error'] !== '' ? $probe['error'] : 'GitHub rejected the access token.',
                'probe' => null,
                'state' => null,
                'warnings' => array(),
            );
        }

        $warnings = array();
        if (($probe['kind'] === 'classic' || $probe['kind'] === 'oauth') && !empty($probe['scopes'])) {
            $hasRepoScope = in_array('repo', $probe['scopes'], true);
            $hasPublicScope = in_array('public_repo', $probe['scopes'], true);
            if (!$hasRepoScope && !$hasPublicScope) {
                $warnings[] = 'This connection does not carry the "repo" scope, so private repositories will not be accessible.';
            } elseif (!$hasRepoScope) {
                $warnings[] = 'This connection only carries "public_repo" — reconnect with full "repo" access to pull private repositories.';
            }
        }

        $cipher = lm_encrypt($token);
        if ($cipher === '' || lm_decrypt($cipher) !== $token) {
            return array(
                'ok' => false,
                'error' => 'The token could not be encrypted consistently. Check that LM/storage and LM/storage/app_secret.key are readable and writable by PHP.',
                'probe' => null,
                'state' => null,
                'warnings' => array(),
            );
        }

        $allowedMethods = array('oauth', 'device', 'pat');
        if (!in_array($method, $allowedMethods, true)) {
            $method = 'pat';
        }

        $saved = lm_update_setting(array(
            'github_token' => $cipher,
            'github_token_saved_at' => gmdate('c'),
            'github_auth_method' => $method,
            'github_connected_login' => (string) ($probe['login'] ?? ''),
            'github_connected_scopes' => implode(', ', (array) ($probe['scopes'] ?? array())),
        ));

        if (!$saved) {
            return array(
                'ok' => false,
                'error' => 'Could not write LM/settings.json. Verify write permissions on the LM folder.',
                'probe' => null,
                'state' => null,
                'warnings' => array(),
            );
        }

        lm_github_purge_repo_cache();
        lm_log('github', 'GitHub connected via ' . $method . ' as @' . ($probe['login'] ?? 'unknown'));

        return array(
            'ok' => true,
            'error' => '',
            'probe' => $probe,
            'state' => lm_github_default_token_state(),
            'warnings' => $warnings,
        );
    }
}

if (!function_exists('lm_github_disconnect')) {
    /**
     * Remove the stored shared GitHub connection and clear OAuth session state.
     *
     * @return bool
     */
    function lm_github_disconnect()
    {
        unset($_SESSION['lm_github_oauth'], $_SESSION['lm_github_device']);
        $ok = lm_update_setting(array(
            'github_token' => '',
            'github_token_saved_at' => '',
            'github_auth_method' => '',
            'github_connected_login' => '',
            'github_connected_scopes' => '',
        ));
        if ($ok) {
            lm_github_purge_repo_cache();
            lm_log('github', 'Shared GitHub connection removed by admin.');
        }
        return (bool) $ok;
    }
}

if (!function_exists('lm_github_oauth_begin')) {
    /**
     * Start a hardened one-time GitHub OAuth authorization code + PKCE (S256)
     * flow with `scope=repo` (covering both private and public repositories).
     *
     * @param string $returnTo
     * @return array{ok:bool,error:string,authorize_url:string}
     */
    function lm_github_oauth_begin($returnTo = 'settings.php#github')
    {
        $cfg = lm_github_oauth_config();
        if ($cfg['client_id'] === '') {
            return array(
                'ok' => false,
                'error' => 'Enter your GitHub OAuth App Client ID first.',
                'authorize_url' => '',
            );
        }
        if ($cfg['client_secret'] === '') {
            $reason = $cfg['secret_state'] === 'unreadable'
                ? 'The stored Client Secret could not be decrypted because app_secret.key changed. Paste the Client Secret again, or connect via Device Flow.'
                : 'Add your GitHub OAuth Client Secret for one-click redirect, or use Device Flow when connecting with a Client ID only.';
            return array(
                'ok' => false,
                'error' => $reason,
                'authorize_url' => '',
            );
        }

        try {
            $state = bin2hex(random_bytes(32));
            $verifierBytes = random_bytes(32);
        } catch (Exception $e) {
            $state = hash('sha256', uniqid('gh_state_', true) . mt_rand());
            $verifierBytes = hash('sha256', uniqid('gh_pkce_', true) . mt_rand(), true);
        }

        $verifier = rtrim(strtr(base64_encode($verifierBytes), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $safeReturn = lm_github_oauth_return_target($returnTo);

        $_SESSION['lm_github_oauth'] = array(
            'state' => $state,
            'verifier' => $verifier,
            'created_at' => time(),
            'return_to' => $safeReturn,
            'admin' => (string) ($_SESSION['admin_username'] ?? 'admin'),
        );

        $authorizeUrl = lm_github_web_base() . '/login/oauth/authorize?' . http_build_query(array(
            'client_id' => $cfg['client_id'],
            'redirect_uri' => $cfg['callback_url'],
            'scope' => 'repo',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'allow_signup' => 'false',
        ), '', '&', PHP_QUERY_RFC3986);

        return array(
            'ok' => true,
            'error' => '',
            'authorize_url' => $authorizeUrl,
        );
    }
}

if (!function_exists('lm_github_oauth_complete')) {
    /**
     * Validate the OAuth callback state + TTL + admin session, exchange the
     * one-time code + PKCE verifier for an access token, and store it encrypted.
     *
     * @param array $query Typically $_GET
     * @return array{ok:bool,cancelled:bool,error:string,return_to:string,login:string,warnings:array}
     */
    function lm_github_oauth_complete(array $query)
    {
        $session = isset($_SESSION['lm_github_oauth']) && is_array($_SESSION['lm_github_oauth'])
            ? $_SESSION['lm_github_oauth']
            : null;

        // Single-use state: consume immediately before any network call.
        unset($_SESSION['lm_github_oauth']);

        $returnTo = $session && isset($session['return_to'])
            ? lm_github_oauth_return_target($session['return_to'])
            : 'settings.php#github';

        if (!empty($query['error'])) {
            $errCode = (string) $query['error'];
            if ($errCode === 'access_denied') {
                return array(
                    'ok' => false,
                    'cancelled' => true,
                    'error' => 'GitHub authorization was cancelled. Existing connection settings were left untouched.',
                    'return_to' => $returnTo,
                    'login' => '',
                    'warnings' => array(),
                );
            }
            $desc = trim((string) ($query['error_description'] ?? $errCode));
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'GitHub refused the OAuth request: ' . $desc,
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        if ($session === null || empty($session['state'])) {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'OAuth security state was missing or already used. Start the GitHub connection again from License Manager.',
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        $age = time() - (int) ($session['created_at'] ?? 0);
        if ($age < 0 || $age > 600) {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'The GitHub authorization link expired (10-minute limit). Click Connect with GitHub to try again.',
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        $currentAdmin = (string) ($_SESSION['admin_username'] ?? 'admin');
        if (isset($session['admin']) && (string) $session['admin'] !== $currentAdmin) {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'The admin session changed during GitHub authorization. Sign in and try again.',
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        $givenState = (string) ($query['state'] ?? '');
        if ($givenState === '' || !hash_equals((string) $session['state'], $givenState)) {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'OAuth state verification failed (possible CSRF or stale tab). Nothing was saved.',
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        $code = trim((string) ($query['code'] ?? ''));
        if ($code === '') {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'GitHub did not include an authorization code in the callback.',
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        $cfg = lm_github_oauth_config();
        if ($cfg['client_id'] === '' || $cfg['client_secret'] === '') {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'GitHub OAuth Client ID or Client Secret is missing in Settings.',
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        $exchangeParams = array(
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'code' => $code,
            'redirect_uri' => $cfg['callback_url'],
        );
        if (!empty($session['verifier'])) {
            $exchangeParams['code_verifier'] = (string) $session['verifier'];
        }

        $exchange = lm_github_oauth_http_post(lm_github_web_base() . '/login/oauth/access_token', $exchangeParams);
        if (!$exchange['ok'] || !is_array($exchange['data'])) {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => $exchange['error'] !== '' ? $exchange['error'] : 'Could not exchange the GitHub authorization code.',
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        if (!empty($exchange['data']['error'])) {
            $desc = (string) ($exchange['data']['error_description'] ?? $exchange['data']['error']);
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => 'GitHub rejected the code exchange: ' . $desc,
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        $accessToken = trim((string) ($exchange['data']['access_token'] ?? ''));
        $stored = lm_github_store_connected_token($accessToken, 'oauth');
        if (!$stored['ok']) {
            return array(
                'ok' => false,
                'cancelled' => false,
                'error' => $stored['error'],
                'return_to' => $returnTo,
                'login' => '',
                'warnings' => array(),
            );
        }

        return array(
            'ok' => true,
            'cancelled' => false,
            'error' => '',
            'return_to' => $returnTo,
            'login' => (string) ($stored['probe']['login'] ?? ''),
            'warnings' => $stored['warnings'],
        );
    }
}

if (!function_exists('lm_github_device_start')) {
    /**
     * Start a GitHub OAuth Device Flow (`scope=repo`). Only requires a Client ID
     * (no Client Secret and no callback URL needed); keeps `device_code` inside
     * the server-side admin session.
     *
     * @return array{ok:bool,error:string,user_code:string,verification_uri:string,expires_in:int,interval:int}
     */
    function lm_github_device_start()
    {
        $cfg = lm_github_oauth_config();
        $activeClientId = (string) ($cfg['effective_client_id'] ?? '');
        if ($activeClientId === '') {
            return array(
                'ok' => false,
                'error' => 'GitHub OAuth Client ID is missing.',
                'user_code' => '',
                'verification_uri' => '',
                'expires_in' => 0,
                'interval' => 5,
            );
        }

        $res = lm_github_oauth_http_post(lm_github_web_base() . '/login/device/code', array(
            'client_id' => $activeClientId,
            'scope' => 'repo',
        ));

        if (!$res['ok'] || !is_array($res['data']) || !empty($res['data']['error'])) {
            $err = $res['error'] !== ''
                ? $res['error']
                : 'GitHub refused to start authorization. Try again in a moment.';
            if (isset($res['data']['error']) && $res['data']['error'] === 'device_flow_disabled') {
                $err = 'Device Flow is not ticked on your custom GitHub OAuth App. Tick "Enable Device Flow" on GitHub, clear the custom Client ID to use the built-in automated connector, or add your Client Secret.';
            }
            return array(
                'ok' => false,
                'error' => $err,
                'user_code' => '',
                'verification_uri' => '',
                'expires_in' => 0,
                'interval' => 5,
            );
        }

        $deviceCode = trim((string) ($res['data']['device_code'] ?? ''));
        $userCode = trim((string) ($res['data']['user_code'] ?? ''));
        $verifyUri = trim((string) ($res['data']['verification_uri'] ?? (lm_github_web_base() . '/login/device')));
        $expiresIn = max(60, (int) ($res['data']['expires_in'] ?? 900));
        $interval = max(5, (int) ($res['data']['interval'] ?? 5));

        if ($deviceCode === '' || $userCode === '') {
            return array(
                'ok' => false,
                'error' => 'GitHub did not return a device verification code.',
                'user_code' => '',
                'verification_uri' => '',
                'expires_in' => 0,
                'interval' => 5,
            );
        }

        $_SESSION['lm_github_device'] = array(
            'client_id' => $activeClientId,
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'verification_uri' => $verifyUri,
            'expires_at' => time() + $expiresIn,
            'interval' => $interval,
            'next_poll_at' => time() + $interval,
        );

        return array(
            'ok' => true,
            'error' => '',
            'user_code' => $userCode,
            'verification_uri' => $verifyUri,
            'expires_in' => $expiresIn,
            'interval' => $interval,
        );
    }
}

if (!function_exists('lm_github_device_poll')) {
    /**
     * Poll GitHub for completion of the active Device Flow session and persist
     * the resulting access token encrypted once authorized.
     *
     * @return array
     */
    function lm_github_device_poll()
    {
        $flow = isset($_SESSION['lm_github_device']) && is_array($_SESSION['lm_github_device'])
            ? $_SESSION['lm_github_device']
            : null;

        if ($flow === null || empty($flow['device_code']) || empty($flow['client_id'])) {
            return array(
                'ok' => false,
                'state' => 'none',
                'error' => 'No GitHub device authorization is in progress. Click Connect with GitHub to start.',
            );
        }

        $now = time();
        if ($now >= (int) ($flow['expires_at'] ?? 0)) {
            unset($_SESSION['lm_github_device']);
            return array(
                'ok' => false,
                'state' => 'expired',
                'error' => 'The verification code expired. Click Connect with GitHub for a fresh code.',
            );
        }

        $interval = max(5, (int) ($flow['interval'] ?? 5));
        if ($now < (int) ($flow['next_poll_at'] ?? 0)) {
            return array(
                'ok' => true,
                'state' => 'pending',
                'interval' => $interval,
                'error' => '',
            );
        }

        $_SESSION['lm_github_device']['next_poll_at'] = $now + $interval;

        $res = lm_github_oauth_http_post(lm_github_web_base() . '/login/oauth/access_token', array(
            'client_id' => (string) $flow['client_id'],
            'device_code' => (string) $flow['device_code'],
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        ));

        if (!is_array($res['data'])) {
            return array(
                'ok' => false,
                'state' => 'error',
                'error' => $res['error'] !== '' ? $res['error'] : 'Could not reach GitHub while checking authorization.',
            );
        }

        $errCode = isset($res['data']['error']) ? (string) $res['data']['error'] : '';
        if ($errCode === 'authorization_pending') {
            return array(
                'ok' => true,
                'state' => 'pending',
                'interval' => $interval,
                'error' => '',
            );
        }

        if ($errCode === 'slow_down') {
            $newInterval = isset($res['data']['interval']) ? max($interval + 5, (int) $res['data']['interval']) : ($interval + 5);
            $_SESSION['lm_github_device']['interval'] = $newInterval;
            $_SESSION['lm_github_device']['next_poll_at'] = $now + $newInterval;
            return array(
                'ok' => true,
                'state' => 'pending',
                'interval' => $newInterval,
                'error' => '',
            );
        }

        if ($errCode !== '') {
            unset($_SESSION['lm_github_device']);
            $msg = $errCode === 'access_denied'
                ? 'Authorization was cancelled on GitHub.'
                : ($errCode === 'expired_token'
                    ? 'The verification code expired. Click Connect with GitHub to try again.'
                    : ((string) ($res['data']['error_description'] ?? $errCode)));
            return array(
                'ok' => false,
                'state' => $errCode === 'access_denied' ? 'cancelled' : 'error',
                'error' => $msg,
            );
        }

        $accessToken = trim((string) ($res['data']['access_token'] ?? ''));
        unset($_SESSION['lm_github_device']);

        $stored = lm_github_store_connected_token($accessToken, 'device');
        if (!$stored['ok']) {
            return array(
                'ok' => false,
                'state' => 'error',
                'error' => $stored['error'],
            );
        }

        return array(
            'ok' => true,
            'state' => 'connected',
            'error' => '',
            'login' => (string) ($stored['probe']['login'] ?? ''),
            'repositories' => $stored['probe']['repositories'],
            'limit' => $stored['probe']['limit'],
            'remaining' => $stored['probe']['remaining'],
            'scopes' => $stored['probe']['scopes'],
            'masked' => (string) ($stored['state']['masked'] ?? ''),
            'saved_at' => (string) ($stored['state']['saved_at'] ?? ''),
            'warnings' => $stored['warnings'],
        );
    }
}

if (!function_exists('lm_github_link_rel')) {
    /**
     * Read a page number out of GitHub's Link header.
     *
     * `<https://api.github.com/user/repos?page=2>; rel="next", <...?page=7>; rel="last"`
     *
     * @param string $header
     * @param string $rel next|last|prev|first
     * @return int|null
     */
    function lm_github_link_rel($header, $rel = 'next')
    {
        if ((string) $header === '') {
            return null;
        }
        if (preg_match('/[?&]page=(\d+)[^>]*>;\s*rel="' . preg_quote($rel, '/') . '"/i', (string) $header, $m)) {
            return (int) $m[1];
        }
        return null;
    }
}

if (!function_exists('lm_github_normalize_repo')) {
    /**
     * Trim a `/user/repos` row down to what the picker needs.
     *
     * @param array $repo
     * @return array
     */
    function lm_github_normalize_repo(array $repo)
    {
        $fullName = (string) ($repo['full_name'] ?? '');
        $owner = (string) ($repo['owner']['login'] ?? '');
        if ($fullName === '' && $owner !== '') {
            $fullName = $owner . '/' . (string) ($repo['name'] ?? '');
        }

        $description = trim((string) ($repo['description'] ?? ''));
        if (function_exists('mb_substr')) {
            $description = mb_substr($description, 0, 120);
        } else {
            $description = substr($description, 0, 120);
        }

        return array(
            'full_name' => $fullName,
            'name' => (string) ($repo['name'] ?? ''),
            'owner' => $owner,
            'private' => !empty($repo['private']),
            'fork' => !empty($repo['fork']),
            'archived' => !empty($repo['archived']),
            'default_branch' => (string) ($repo['default_branch'] ?? ''),
            'description' => $description,
            'updated_at' => (string) ($repo['updated_at'] ?? ''),
            'pushed_at' => (string) ($repo['pushed_at'] ?? ''),
        );
    }
}

if (!function_exists('lm_github_list_repos')) {
    /**
     * Every repository the token can reach, with a short-lived disk cache.
     *
     * The list is what the admin picks from on the GitHub Pull screen, so it
     * must include repositories created after the token was issued — a token
     * with "All repositories" (or the classic `repo` scope) covers those.
     *
     * @param string $token
     * @param array  $options refresh (bool), ttl (int), max_pages (int)
     * @return array{ok:bool,error:string,repos:array,truncated:bool,cached:bool,fetched_at:int,count:int}
     */
    function lm_github_list_repos($token, array $options = array())
    {
        $token = trim((string) $token);
        $out = array(
            'ok' => false,
            'error' => '',
            'repos' => array(),
            'truncated' => false,
            'cached' => false,
            'fetched_at' => 0,
            'count' => 0,
        );

        if ($token === '') {
            $out['error'] = 'No GitHub token is configured. Add one in Settings.';
            return $out;
        }
        $ttl = isset($options['ttl']) ? (int) $options['ttl'] : 300;
        $refresh = !empty($options['refresh']);
        $maxPages = isset($options['max_pages']) ? max(1, (int) $options['max_pages']) : 5;

        $cacheDir = lm_storage_dir() . DIRECTORY_SEPARATOR . 'cache';
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'github-repos-' . substr(sha1($token), 0, 12) . '.json';

        if (!$refresh && $ttl > 0 && is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $ttl) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['repos']) && is_array($cached['repos'])) {
                $out['ok'] = true;
                $out['repos'] = $cached['repos'];
                $out['truncated'] = !empty($cached['truncated']);
                $out['cached'] = true;
                $out['fetched_at'] = (int) ($cached['fetched_at'] ?? filemtime($cacheFile));
                $out['count'] = count($cached['repos']);
                return $out;
            }
        }

        if (!lm_github_available()) {
            $out['error'] = 'The PHP cURL extension is required for GitHub integration.';
            return $out;
        }

        $repos = array();
        $hasMore = false;

        for ($page = 1; $page <= $maxPages; $page++) {
            $path = '/user/repos?per_page=100&sort=updated&direction=desc'
                . '&affiliation=owner,collaborator,organization_member&page=' . $page;

            $res = lm_github_request($path, $token);
            if (!$res['ok']) {
                $out['error'] = $res['error'];
                return $out;
            }

            if (is_array($res['data'])) {
                foreach ($res['data'] as $repo) {
                    if (!is_array($repo)) {
                        continue;
                    }
                    $normalized = lm_github_normalize_repo($repo);
                    if ($normalized['full_name'] === '') {
                        continue;
                    }
                    $repos[$normalized['full_name']] = $normalized;
                }
            }

            $hasMore = lm_github_link_rel((string) ($res['headers']['link'] ?? ''), 'next') !== null;
            if (!$hasMore) {
                break;
            }
        }

        $repos = array_values($repos);
        $fetchedAt = time();

        $out['ok'] = true;
        $out['repos'] = $repos;
        $out['truncated'] = $hasMore;
        $out['fetched_at'] = $fetchedAt;
        $out['count'] = count($repos);

        if (lm_ensure_dir($cacheDir, 0700)) {
            @file_put_contents($cacheFile, json_encode(array(
                'fetched_at' => $fetchedAt,
                'truncated' => $hasMore,
                'repos' => $repos,
            ), JSON_UNESCAPED_SLASHES));
            @chmod($cacheFile, 0600);
        }

        return $out;
    }
}

if (!function_exists('lm_github_list_branches')) {
    /**
     * Branch names for a repository.
     *
     * @param string $owner
     * @param string $repo
     * @param string $token
     * @param int    $limit
     * @return array{ok:bool,error:string,branches:array,truncated:bool}
     */
    function lm_github_list_branches($owner, $repo, $token, $limit = 100)
    {
        $out = array('ok' => false, 'error' => '', 'branches' => array(), 'truncated' => false);

        if ((string) $owner === '' || (string) $repo === '') {
            $out['error'] = 'Choose a repository first.';
            return $out;
        }

        $path = '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo)
            . '/branches?per_page=' . max(1, min(100, (int) $limit));

        $res = lm_github_request($path, $token);
        if (!$res['ok']) {
            $out['error'] = $res['error'];
            return $out;
        }

        if (is_array($res['data'])) {
            foreach ($res['data'] as $branch) {
                if (is_array($branch) && !empty($branch['name'])) {
                    $out['branches'][] = (string) $branch['name'];
                }
            }
        }

        $out['truncated'] = lm_github_link_rel((string) ($res['headers']['link'] ?? ''), 'next') !== null;
        $out['ok'] = true;
        return $out;
    }
}

if (!function_exists('lm_github_forbidden_error')) {
    /**
     * Turn a GitHub 403 into the one sentence that fixes it.
     *
     * A 403 from GitHub is four unrelated problems wearing the same coat:
     * the hourly rate limit (no token, or a shared IP), a token that cannot
     * see the repository, an organisation that enforces SAML SSO, or a
     * fine-grained token missing Contents: Read. The response headers say
     * which one it is, so read them instead of reporting "denied".
     *
     * Kept separate from lm_github_request() so it can be tested without
     * calling api.github.com.
     *
     * @param array  $headers   Lower-cased response headers.
     * @param string $message   The "message" field of GitHub's error body.
     * @param bool   $tokenUsed Whether a token was sent with the request.
     * @return array{error:string,hints:array,rate_limited:bool,remaining:int|null,reset:int}
     */
    function lm_github_forbidden_error(array $headers, $message = '', $tokenUsed = false)
    {
        $message = (string) $message;
        $remaining = isset($headers['x-ratelimit-remaining']) ? (int) $headers['x-ratelimit-remaining'] : null;
        $reset = isset($headers['x-ratelimit-reset']) ? (int) $headers['x-ratelimit-reset'] : 0;

        $rateLimited = ($remaining === 0)
            || stripos($message, 'rate limit') !== false
            || stripos($message, 'abuse') !== false;

        if ($rateLimited) {
            // GitHub's own sentence already ends in a full stop more often than
            // not, and "…213.194.. It resets" reads like a bug. Trim it, then
            // add exactly one terminator of our own.
            $detail = trim($message);
            $detail = rtrim($detail, '. ') ;
            $detail = $detail !== '' ? ': ' . $detail . '.' : '.';

            $when = $reset > time()
                ? ' It resets at ' . gmdate('H:i', $reset) . ' UTC (' . max(1, (int) ceil(($reset - time()) / 60)) . ' min from now).'
                : '';

            return array(
                'error' => 'GitHub rate limit reached (403)' . $detail . $when
                    . ($tokenUsed
                        ? ' A token is saved but GitHub is counting an anonymous request — clear it in Settings and save it again.'
                        : ' No token is saved. Add one in Settings → GitHub token: GitHub allows 60 anonymous requests an hour per address,'
                            . ' and that hour is shared by everyone using this install.'),
                'hints' => array(),
                'rate_limited' => true,
                'remaining' => $remaining,
                'reset' => $reset,
            );
        }

        $scopes = isset($headers['x-oauth-scopes']) ? trim((string) $headers['x-oauth-scopes']) : '';
        $sso = isset($headers['x-github-sso']) ? trim((string) $headers['x-github-sso']) : '';
        $hints = array();

        if (stripos($message, 'sso') !== false || $sso !== '') {
            $hints[] = 'the organisation enforces SAML SSO — open the token on GitHub and authorise it for that organisation';
        }
        if (stripos($message, 'not accessible') !== false) {
            $hints[] = 'a fine-grained token needs Repository access → this repository, and Permissions → Contents: Read';
        }
        if ($scopes !== '') {
            $hints[] = 'the token carries the scopes: ' . $scopes
                . (strpos($scopes, 'repo') === false ? ' (a classic token needs "repo" for a private repository)' : '');
        } else {
            $hints[] = 'check the token may read this repository (a classic token needs "repo" for a private one)';
        }

        return array(
            'error' => 'GitHub refused the request (403)'
                . ($message !== '' ? ': ' . $message : '') . '. Fix: ' . implode('; ', $hints) . '.',
            'hints' => $hints,
            'rate_limited' => false,
            'remaining' => $remaining,
            'reset' => $reset,
        );
    }
}

if (!function_exists('lm_github_cache_dir')) {
    /**
     * Where short-lived GitHub responses are kept.
     *
     * @return string
     */
    function lm_github_cache_dir()
    {
        return lm_storage_dir() . DIRECTORY_SEPARATOR . 'cache';
    }
}

if (!function_exists('lm_github_cache_get')) {
    /**
     * Read a cached GitHub response.
     *
     * The anonymous quota is 60 requests an hour *per IP*, shared by every
     * operator using this install. The picker asks for a preview on every
     * folder tick and each preview costs 2-4 requests, so without a cache a
     * single browsing session can exhaust the hour and leave the pull — the
     * thing the operator actually needs — unable to start.
     *
     * @param string $key
     * @param int    $ttl Seconds the entry stays fresh
     * @return array|null
     */
    function lm_github_cache_get($key, $ttl)
    {
        $ttl = (int) $ttl;
        if ($ttl <= 0) {
            return null;
        }

        $file = lm_github_cache_dir() . DIRECTORY_SEPARATOR . 'gh-' . sha1((string) $key) . '.json';
        if (!is_file($file)) {
            return null;
        }
        if ((time() - (int) @filemtime($file)) >= $ttl) {
            return null;
        }

        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}

if (!function_exists('lm_github_cache_put')) {
    /**
     * Store a GitHub response for a short while.
     *
     * @param string $key
     * @param array  $value
     * @return void
     */
    function lm_github_cache_put($key, array $value)
    {
        $dir = lm_github_cache_dir();
        if (!lm_ensure_dir($dir, 0700)) {
            return;
        }

        // Sweep anything well past the longest TTL in use, so the folder cannot
        // grow forever on an install that never exhausts its quota and never
        // pulls. Cheap: one glob, and only once per write.
        lm_github_cache_forget(86400);

        $file = $dir . DIRECTORY_SEPARATOR . 'gh-' . sha1((string) $key) . '.json';
        if (@file_put_contents($file, json_encode($value)) !== false) {
            @chmod($file, 0600);
        }
    }
}

if (!function_exists('lm_github_cache_forget')) {
    /**
     * Drop every cached GitHub response.
     *
     * Used after a pull publishes: everything the preview knows about the
     * branch is now stale, and a pull should never be served from cache.
     *
     * @return int Number of entries removed
     */
    function lm_github_cache_forget($olderThan = 0)
    {
        $dir = lm_github_cache_dir();
        if (!is_dir($dir)) {
            return 0;
        }

        $olderThan = (int) $olderThan;
        $cutoff = $olderThan > 0 ? time() - $olderThan : 0;

        $removed = 0;
        foreach ((array) @glob($dir . DIRECTORY_SEPARATOR . 'gh-*.json') as $file) {
            if (!is_string($file)) {
                continue;
            }
            // With an age given, only drop what has certainly expired. Without
            // one, drop everything — what a pull and a quota reset want.
            if ($cutoff > 0 && (int) @filemtime($file) > $cutoff) {
                continue;
            }
            if (@unlink($file)) {
                $removed++;
            }
        }
        return $removed;
    }
}

if (!function_exists('lm_github_quota_report')) {
    /**
     * What is left of the GitHub quota, from the last response we saw.
     *
     * GitHub sends x-ratelimit-* on every reply, so this costs nothing to
     * record and lets the console warn before the operator hits the wall
     * instead of after a pull has already failed.
     *
     * @return array{remaining:int|null,limit:int|null,reset:int,recorded_at:int,authenticated:bool}
     */
    function lm_github_quota_report()
    {
        $stored = lm_setting('github_quota', array());
        if (!is_array($stored)) {
            $stored = array();
        }

        return array(
            'remaining' => isset($stored['remaining']) ? (int) $stored['remaining'] : null,
            'limit' => isset($stored['limit']) ? (int) $stored['limit'] : null,
            'reset' => isset($stored['reset']) ? (int) $stored['reset'] : 0,
            'recorded_at' => isset($stored['recorded_at']) ? (int) $stored['recorded_at'] : 0,
            'authenticated' => !empty($stored['authenticated']),
        );
    }
}

if (!function_exists('lm_github_quota_record')) {
    /**
     * Remember the quota GitHub reported on a response.
     *
     * Only writes when something changed, so a long pull does not rewrite
     * settings.json on every API call.
     *
     * @param array $headers Lower-cased response headers
     * @param bool  $tokenUsed
     * @return void
     */
    function lm_github_quota_record(array $headers, $tokenUsed)
    {
        if (!isset($headers['x-ratelimit-remaining'])) {
            return;
        }

        $fresh = array(
            'remaining' => (int) $headers['x-ratelimit-remaining'],
            'limit' => isset($headers['x-ratelimit-limit']) ? (int) $headers['x-ratelimit-limit'] : null,
            'reset' => isset($headers['x-ratelimit-reset']) ? (int) $headers['x-ratelimit-reset'] : 0,
            'recorded_at' => time(),
            'authenticated' => (bool) $tokenUsed,
        );

        $current = lm_github_quota_report();
        if ($current['remaining'] === $fresh['remaining']
            && $current['limit'] === $fresh['limit']
            && $current['reset'] === $fresh['reset']
            && $current['authenticated'] === $fresh['authenticated']) {
            return;
        }

        lm_update_setting(array('github_quota' => $fresh));
    }
}

if (!function_exists('lm_github_request')) {
    /**
     * Perform a GitHub REST API request.
     *
     * @param string $path  e.g. "/repos/owner/repo/commits"
     * @param string $token
     * @param array  $options method, body, accept, cache (seconds), no_cache
     * @return array{ok:bool,status:int,data:mixed,error:string,headers:array,rate_limit:array}
     */
    function lm_github_request($path, $token = '', array $options = array())
    {
        $out = array(
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => '',
            // GitHub's own words, kept apart from $error so a caller can tell
            // "your branch is gone" from "you typed the token wrong".
            'message' => '',
            'ref_missing' => false,
            'headers' => array(),
            'rate_limit' => array('remaining' => null, 'limit' => null),
            'cached' => false,
        );

        if (isset($GLOBALS['lm_github_api_transport']) && is_callable($GLOBALS['lm_github_api_transport'])) {
            return call_user_func($GLOBALS['lm_github_api_transport'], $path, $token, $options, $out);
        }

        if (!lm_github_available()) {
            $out['error'] = 'The PHP cURL extension is required for GitHub integration.';
            return $out;
        }

        $url = (strpos($path, 'http') === 0) ? $path : lm_github_api_base() . $path;
        $method = strtoupper($options['method'] ?? 'GET');
        $accept = $options['accept'] ?? 'application/vnd.github+json';

        /*
         * Cache only idempotent reads, and only when the caller opted in with a
         * positive TTL. The pull never opts in: it must see the branch as it is
         * now. The picker does, because it re-reads the same two or three
         * endpoints on every tick.
         */
        $cacheTtl = isset($options['cache']) ? (int) $options['cache'] : 0;
        $cacheKey = ($method === 'GET' && $cacheTtl > 0)
            ? ($path . '|' . $accept . '|' . sha1((string) trim($token)))
            : '';
        if ($cacheKey !== '' && empty($options['no_cache'])) {
            $cached = lm_github_cache_get($cacheKey, $cacheTtl);
            if (is_array($cached) && array_key_exists('data', $cached)) {
                $out['ok'] = true;
                $out['status'] = (int) ($cached['status'] ?? 200);
                $out['data'] = $cached['data'];
                $out['headers'] = is_array($cached['headers'] ?? null) ? $cached['headers'] : array();
                $out['rate_limit'] = array(
                    'remaining' => isset($out['headers']['x-ratelimit-remaining']) ? (int) $out['headers']['x-ratelimit-remaining'] : null,
                    'limit' => isset($out['headers']['x-ratelimit-limit']) ? (int) $out['headers']['x-ratelimit-limit'] : null,
                );
                $out['cached'] = true;
                return $out;
            }
        }
        $headers = array(
            'Accept: ' . $accept,
            'User-Agent: Philmore-License-Manager/' . LM_VERSION,
            'X-GitHub-Api-Version: 2022-11-28',
        );
        $token = trim((string) $token);
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $responseHeaders = array();

        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => function ($ch, $header) use (&$responseHeaders) {
                $length = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
        ));

        if (isset($options['body'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($options['body']));
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $body = curl_exec($ch);
        $out['status'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $out['headers'] = $responseHeaders;
        $out['rate_limit'] = array(
            'remaining' => isset($responseHeaders['x-ratelimit-remaining']) ? (int) $responseHeaders['x-ratelimit-remaining'] : null,
            'limit' => isset($responseHeaders['x-ratelimit-limit']) ? (int) $responseHeaders['x-ratelimit-limit'] : null,
        );

        if ($body === false) {
            $out['error'] = 'GitHub request failed: ' . ($curlError !== '' ? $curlError : 'unknown network error');
            return $out;
        }

        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $out['data'] = $decoded;
        } else {
            $out['data'] = $body;
        }

        if ($out['status'] >= 200 && $out['status'] < 300) {
            $out['ok'] = true;

            // Track the budget on every successful call, so the console can
            // warn before the quota runs out rather than after a pull fails.
            lm_github_quota_record($responseHeaders, trim((string) $token) !== '');

            if ($cacheKey !== '' && isset($out['data'])) {
                lm_github_cache_put($cacheKey, array(
                    'status' => $out['status'],
                    'data' => $out['data'],
                    'headers' => $responseHeaders,
                ));
            }

            return $out;
        }

        $message = '';
        if (is_array($decoded) && isset($decoded['message'])) {
            $message = (string) $decoded['message'];
        }

        switch ($out['status']) {
            case 401:
                $out['error'] = 'GitHub rejected the token (401). '
                    . ($message !== '' ? $message . '. ' : '')
                    . 'The token is expired, revoked, or was pasted with a character missing. Save a new token in Settings.';
                break;

            case 403:
                $verdict = lm_github_forbidden_error($responseHeaders, $message, trim((string) $token) !== '');

                if (!empty($verdict['rate_limited'])) {
                    // Every cached entry was fetched inside the window that just
                    // ran out; serving them after the reset would hide a change.
                    lm_github_cache_forget();
                    lm_github_quota_record($responseHeaders, trim((string) $token) !== '');
                }
                $out['error'] = $verdict['error'];
                $out['hints'] = $verdict['hints'];
                $out['rate_limited'] = $verdict['rate_limited'];
                $out['rate_limit']['remaining'] = $verdict['remaining'];
                $out['rate_limit']['reset'] = $verdict['reset'];
                break;
            case 404:
                $out['error'] = 'Repository or branch not found (404). For private repositories the token must have access to that repository.';
                break;
            case 422:
                $out['message'] = $message;
                $verdict = lm_github_ref_error(array(
                    'status' => 422,
                    'error' => $message,
                    'data' => array('message' => $message),
                    'url' => $url,
                ));
                if ($verdict['kind'] === 'ref_missing') {
                    // The branch-head call for a deleted branch answers 422,
                    // not 404. "No commit found for SHA: arena/…" is true and
                    // completely unhelpful, so say what happened instead.
                    $out['error'] = $verdict['message'];
                    $out['ref_missing'] = true;
                } elseif ($verdict['kind'] === 'empty_repo') {
                    $out['error'] = $verdict['message'];
                } else {
                    $out['error'] = 'GitHub could not process the request (422)' . ($message !== '' ? ': ' . $message : '.');
                }
                break;
            default:
                $out['error'] = 'GitHub API error (' . $out['status'] . ')' . ($message !== '' ? ': ' . $message : '.');
        }

        lm_log('github', 'API ' . $out['status'] . ' ' . $url . ' — ' . $out['error']);

        return $out;
    }
}

if (!function_exists('lm_github_sha_like')) {
    /**
     * Is this a commit SHA, or something that only looks like a ref?
     *
     * Used to keep a branch name out of the one column that must hold a commit.
     * A stored value that is not hex is ignored rather than sent to GitHub,
     * which answers `422 No commit found for SHA: <branch>` and looks like a
     * panel bug.
     *
     * @param string $value
     * @return bool
     */
    function lm_github_sha_like($value)
    {
        return (bool) preg_match('/^[0-9a-f]{7,64}$/i', trim((string) $value));
    }
}

if (!function_exists('lm_github_ref_error')) {
    /**
     * Turn "GitHub refused this ref" into the one sentence that fixes it.
     *
     * The case that produced this: a project pointed at a temporary branch
     * (`arena/8a3f6d9a-projects`) that had already been deleted. GitHub
     * answered the branch-head lookup with
     *
     *     422 No commit found for SHA: arena/8a3f6d9a-projects
     *
     * which is accurate, and useless to read: nothing in it says "your branch is
     * gone, pick another one". The panel showed it verbatim, and the only other
     * project — pointing at `main` — worked, so it looked like a bug in the
     * project rather than in its configuration.
     *
     * Kept separate from lm_github_request() so the classification can be
     * tested without calling api.github.com.
     *
     * @param array $res Result from lm_github_request()
     * @return array{kind:string,ref:string,message:string}
     */
    function lm_github_ref_error(array $res)
    {
        $status = (int) ($res['status'] ?? 0);
        $data = $res['data'] ?? null;
        $raw = is_array($data) && isset($data['message']) ? (string) $data['message'] : '';
        $error = (string) ($res['error'] ?? '');
        $text = $raw !== '' ? $raw : $error;

        $ref = '';
        if (preg_match('/No commit found for SHA:\s*(.+)$/i', $text, $m)) {
            $ref = trim($m[1], " \t\n\r.\"'");
        } elseif (preg_match('#/commits/([^/?\s]+)#', (string) ($res['url'] ?? ''), $m)) {
            $ref = rawurldecode($m[1]);
        }

        if (preg_match('/No commit found for SHA/i', $text) || preg_match('/not found.*(?:ref|branch|sha)/i', $text)) {
            return array(
                'kind' => 'ref_missing',
                'ref' => $ref,
                'message' => ($ref !== ''
                    ? 'The branch ' . $ref . ' does not exist in this repository any more.'
                    : 'That branch no longer exists in this repository.')
                    . ' A temporary branch — anything under arena/, a merged pull request, a renamed branch — is deleted when the work lands,'
                    . ' and a project still pointing at it cannot pull.',
            );
        }

        if (stripos($text, 'Git Repository is empty') !== false) {
            return array(
                'kind' => 'empty_repo',
                'ref' => $ref,
                'message' => 'This repository has no commits yet, so there is nothing to pull.',
            );
        }

        if ($status === 409) {
            return array(
                'kind' => 'empty_repo',
                'ref' => $ref,
                'message' => 'GitHub says this repository is empty (409). Push a commit before pulling from it.',
            );
        }

        if ($status === 404) {
            return array('kind' => 'not_found', 'ref' => $ref, 'message' => $error !== '' ? $error : 'Not found (404).');
        }

        return array('kind' => 'other', 'ref' => $ref, 'message' => $error !== '' ? $error : 'GitHub refused the request.');
    }
}

if (!function_exists('lm_github_branch_check')) {
    /**
     * Resolve a branch to its head commit, and explain it when it is gone.
     *
     * @param string $owner
     * @param string $repo
     * @param string $branch A branch name; an empty string means "the default"
     * @param string $token
     * @return array{ok:bool,head:array|null,branch:string,error:string,missing:bool,branches:array,suggested:string}
     */
    function lm_github_branch_check($owner, $repo, $branch, $token = '', array $options = array())
    {
        $out = array(
            'ok' => false,
            'head' => null,
            'branch' => (string) $branch,
            'error' => '',
            'missing' => false,
            'branches' => array(),
            'suggested' => '',
        );

        $head = lm_github_branch_head($owner, $repo, $branch, $token, $options);
        if ($head['ok']) {
            $out['ok'] = true;
            $out['head'] = $head['commit'];
            return $out;
        }

        $verdict = lm_github_ref_error(array(
            'status' => (int) ($head['status'] ?? 422),
            'error' => (string) ($head['message'] ?? '') !== '' ? (string) $head['message'] : (string) $head['error'],
            'data' => null,
        ));

        if ($verdict['kind'] !== 'ref_missing') {
            $out['error'] = $head['error'];
            return $out;
        }

        // The branch is gone. Which ones are there now?
        $list = lm_github_list_branches($owner, $repo, $token, 100);
        if ($list['ok']) {
            $out['branches'] = $list['branches'];
        }

        $info = lm_github_repo_info($owner, $repo, $token);
        $default = $info['ok'] ? (string) ($info['data']['default_branch'] ?? '') : '';
        if ($default === '') {
            $default = 'main';
        }

        if (in_array($default, $out['branches'], true)) {
            $out['suggested'] = $default;
        } elseif (in_array('main', $out['branches'], true)) {
            $out['suggested'] = 'main';
        } elseif (!empty($out['branches'])) {
            $out['suggested'] = $out['branches'][0];
        } else {
            $out['suggested'] = $default;
        }

        $out['missing'] = true;
        $out['branch'] = (string) $branch;
        $out['error'] = $verdict['message']
            . ($out['branches'] !== array()
                ? ' Branches that do exist: ' . implode(', ', array_slice($out['branches'], 0, 8))
                    . (count($out['branches']) > 8 ? '…' : '') . '.'
                : '')
            . ' Set the Branch field to one of those (or leave it blank to follow the repository default, '
            . $default . ') and pull again.';

        return $out;
    }
}

if (!function_exists('lm_github_repo_info')) {
    /**
     * @param string $owner
     * @param string $repo
     * @param string $token
     * @return array{ok:bool,error:string,data:array|null}
     */
    function lm_github_repo_info($owner, $repo, $token = '', array $options = array())
    {
        $res = lm_github_request('/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo), $token, $options);
        return array('ok' => $res['ok'], 'error' => $res['error'], 'data' => is_array($res['data']) ? $res['data'] : null);
    }
}

if (!function_exists('lm_github_commit_summary')) {
    /**
     * Normalise a GitHub commit payload.
     *
     * @param array $commit
     * @return array{sha:string,short:string,message:string,title:string,author:string,date:string,url:string}
     */
    function lm_github_commit_summary(array $commit)
    {
        $sha = (string) ($commit['sha'] ?? '');
        $message = trim((string) ($commit['commit']['message'] ?? ''));
        $title = $message !== '' ? strtok($message, "\n") : '(no message)';

        $author = '';
        if (!empty($commit['author']['login'])) {
            $author = (string) $commit['author']['login'];
        } elseif (!empty($commit['commit']['author']['name'])) {
            $author = (string) $commit['commit']['author']['name'];
        }

        $date = (string) ($commit['commit']['author']['date'] ?? ($commit['commit']['committer']['date'] ?? ''));

        return array(
            'sha' => $sha,
            'short' => substr($sha, 0, 7),
            'message' => $message,
            'title' => $title,
            'author' => $author,
            'date' => $date,
            'url' => (string) ($commit['html_url'] ?? ''),
        );
    }
}

if (!function_exists('lm_github_branch_head')) {
    /**
     * Latest commit on a branch.
     *
     * @param string $owner
     * @param string $repo
     * @param string $branch
     * @param string $token
     * @return array{ok:bool,error:string,commit:array|null,data:array|null}
     */
    function lm_github_branch_head($owner, $repo, $branch, $token = '', array $options = array())
    {
        $path = '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/commits/' . rawurlencode($branch);
        $res = lm_github_request($path, $token, $options);

        if (!$res['ok'] || !is_array($res['data'])) {
            return array(
                'ok' => false,
                'error' => $res['error'] !== '' ? $res['error'] : 'Branch not found.',
                'status' => (int) ($res['status'] ?? 0),
                'message' => (string) ($res['message'] ?? ''),
                'ref_missing' => !empty($res['ref_missing']),
                'commit' => null,
                'data' => null,
            );
        }

        return array(
            'ok' => true,
            'error' => '',
            'commit' => lm_github_commit_summary($res['data']),
            'data' => $res['data'],
        );
    }
}

if (!function_exists('lm_github_recent_commits')) {
    /**
     * @param string $owner
     * @param string $repo
     * @param string $branch
     * @param string $token
     * @param int    $limit
     * @return array{ok:bool,error:string,commits:array}
     */
    function lm_github_recent_commits($owner, $repo, $branch, $token = '', $limit = 15, array $options = array())
    {
        $limit = max(1, min(100, (int) $limit));
        $path = '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/commits?sha=' . rawurlencode($branch) . '&per_page=' . $limit;
        if (isset($options['path'])) {
            $selectorPath = trim(str_replace('\\', '/', (string) $options['path']), '/');
            if ($selectorPath !== '') {
                $path .= '&path=' . rawurlencode($selectorPath);
            }
        }
        $reqOptions = $options;
        unset($reqOptions['path']);
        $res = lm_github_request($path, $token, $reqOptions);

        if (!$res['ok'] || !is_array($res['data'])) {
            return array('ok' => false, 'error' => $res['error'], 'commits' => array());
        }

        $commits = array();
        foreach ($res['data'] as $item) {
            if (is_array($item)) {
                $commits[] = lm_github_commit_summary($item);
            }
        }

        return array('ok' => true, 'error' => '', 'commits' => $commits);
    }
}

if (!function_exists('lm_github_compare')) {
    /**
     * Commits + files changed between two refs.
     *
     * @param string $owner
     * @param string $repo
     * @param string $base
     * @param string $head
     * @param string $token
     * @return array{ok:bool,error:string,commits:array,files:array,ahead_by:int}
     */
    function lm_github_compare($owner, $repo, $base, $head, $token = '', array $options = array())
    {
        $path = '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/compare/'
            . rawurlencode($base) . '...' . rawurlencode($head);
        $res = lm_github_request($path, $token, $options);

        if (!$res['ok'] || !is_array($res['data'])) {
            return array('ok' => false, 'error' => $res['error'], 'commits' => array(), 'files' => array(), 'ahead_by' => 0);
        }

        $commits = array();
        foreach (($res['data']['commits'] ?? array()) as $item) {
            if (is_array($item)) {
                $commits[] = lm_github_commit_summary($item);
            }
        }
        $commits = array_reverse($commits); // newest first

        $files = array();
        foreach (($res['data']['files'] ?? array()) as $file) {
            if (!is_array($file)) {
                continue;
            }
            $files[] = array(
                'filename' => (string) ($file['filename'] ?? ''),
                'status' => (string) ($file['status'] ?? 'modified'),
                'additions' => (int) ($file['additions'] ?? 0),
                'deletions' => (int) ($file['deletions'] ?? 0),
                'changes' => (int) ($file['changes'] ?? 0),
            );
        }

        return array(
            'ok' => true,
            'error' => '',
            'commits' => $commits,
            'files' => $files,
            'ahead_by' => (int) ($res['data']['ahead_by'] ?? count($commits)),
        );
    }
}

if (!function_exists('lm_github_latest_tag')) {
    /**
     * Newest tag (first page, GitHub sorts by creation date desc).
     *
     * @param string $owner
     * @param string $repo
     * @param string $token
     * @return string
     */
    function lm_github_latest_tag($owner, $repo, $token = '')
    {
        $path = '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/tags?per_page=20';
        $res = lm_github_request($path, $token);
        if (!$res['ok'] || !is_array($res['data'])) {
            return '';
        }

        foreach ($res['data'] as $tag) {
            $name = (string) ($tag['name'] ?? '');
            if ($name !== '' && preg_match('/\d/', $name)) {
                return $name;
            }
        }

        return '';
    }
}

if (!function_exists('lm_github_download_zipball')) {
    /**
     * Download a repository archive (works for private repos with a token).
     * Redirects are followed manually so the token is never sent to codeload.
     *
     * @param string $owner
     * @param string $repo
     * @param string $ref
     * @param string $token
     * @param string $destination
     * @return array{ok:bool,error:string,bytes:int}
     */
    function lm_github_download_zipball($owner, $repo, $ref, $token, $destination, $onProgress = null)
    {
        $out = array('ok' => false, 'error' => '', 'bytes' => 0);

        if (!lm_github_available()) {
            $out['error'] = 'The PHP cURL extension is required for GitHub integration.';
            return $out;
        }

        $settings = lm_settings();
        $maxBytes = max(1, (int) ($settings['max_update_size_mb'] ?? 128)) * 1024 * 1024;

        $url = lm_github_api_base() . '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo)
            . '/zipball/' . rawurlencode($ref);

        $apiHost = parse_url(lm_github_api_base(), PHP_URL_HOST);
        $downloaded = 0;

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $fh = @fopen($destination, 'wb');
            if (!$fh) {
                $out['error'] = 'Cannot write to ' . $destination . ' (check folder permissions).';
                return $out;
            }

            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $headers = array(
                'Accept: application/vnd.github+json',
                'User-Agent: Philmore-License-Manager/' . LM_VERSION,
                'X-GitHub-Api-Version: 2022-11-28',
            );
            // Only send credentials to the API host — never to codeload/signed URLs.
            if ($token !== '' && $apiHost !== null && $host === strtolower($apiHost)) {
                $headers[] = 'Authorization: Bearer ' . $token;
            }

            $redirect = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FILE => $fh,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 25,
                CURLOPT_TIMEOUT => 900,
                CURLOPT_LOW_SPEED_LIMIT => 512,
                CURLOPT_LOW_SPEED_TIME => 120,
                // GitHub serves codeload over HTTP/2 — fewer round trips and a
                // single connection for the redirect that follows.
                CURLOPT_HTTP_VERSION => defined('CURL_HTTP_VERSION_2TLS') ? CURL_HTTP_VERSION_2TLS : CURL_HTTP_VERSION_1_1,
                CURLOPT_TCP_KEEPALIVE => 1,
                CURLOPT_BUFFERSIZE => 1048576,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => function ($ch, $header) use (&$redirect) {
                    if (stripos($header, 'location:') === 0) {
                        $redirect = trim(substr($header, 9));
                    }
                    return strlen($header);
                },
            ));

            if ($onProgress !== null) {
                curl_setopt($ch, CURLOPT_NOPROGRESS, false);
                curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function ($ch, $dlTotal, $dlNow) use ($onProgress) {
                    // Called very often by cURL — the callback throttles itself.
                    call_user_func($onProgress, (int) $dlNow, (int) $dlTotal);
                    return 0;
                });
            }

            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $size = (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
            curl_close($ch);
            fclose($fh);

            if ($ok === false) {
                @unlink($destination);
                $out['error'] = 'Download failed: ' . ($curlError !== '' ? $curlError : 'network error');
                return $out;
            }

            if ($status >= 300 && $status < 400 && $redirect !== '') {
                @unlink($destination);
                $url = $redirect;
                continue;
            }

            if ($status === 200) {
                $downloaded = $size > 0 ? $size : (int) filesize($destination);

                if ($downloaded > $maxBytes) {
                    @unlink($destination);
                    $out['error'] = 'Repository archive is larger than the configured limit (' . lm_format_bytes($maxBytes) . ').';
                    return $out;
                }

                $zipEntries = lm_zip_entries($destination);
                $valid = is_array($zipEntries) && count($zipEntries) > 0;
                if (!$valid) {
                    $errorBody = substr((string) @file_get_contents($destination, false, null, 0, 400), 0, 400);
                    @unlink($destination);
                    $out['error'] = 'GitHub returned an invalid archive. ' . (trim($errorBody) !== '' ? 'Response: ' . $errorBody : '');
                    return $out;
                }

                $out['ok'] = true;
                $out['bytes'] = $downloaded;
                return $out;
            }

            @unlink($destination);

            if ($status === 404) {
                $out['error'] = 'Repository, branch or tag not found (404). Check the repo name and that the token can read it.';
            } elseif ($status === 401) {
                $out['error'] = 'GitHub rejected the token (401).';
            } elseif ($status === 403) {
                $out['error'] = 'GitHub refused the archive download (403). The API could read the repository '
                    . 'but the ZIP endpoint would not serve it: re-check the token scopes (Contents: Read), '
                    . 'or wait if the rate limit is exhausted.';
            } else {
                $out['error'] = 'GitHub download failed with HTTP ' . $status . '.';
            }
            return $out;
        }

        $out['error'] = 'Too many redirects while downloading from GitHub.';
        return $out;
    }
}

if (!function_exists('lm_github_tree')) {
    /**
     * List every file in a repository at a given commit.
     *
     * One API call (recursive git tree), so the admin can browse folders,
     * expand them and tick exactly what goes into the update package.
     *
     * The cap passed here is applied PER TOP-LEVEL FOLDER, not to the whole
     * repository. It used to be a single global cap of 8,000 entries, which a
     * monorepo silently outgrew: this repository has 8,966 files on main, so
     * every file after the 8,000th was dropped and the folders holding them
     * showed 0 files. Those folders could not be ticked, and a pull using them
     * packaged an incomplete release — 376 files missing from VTU/DGV7.0-SAAS
     * alone, including select-user.php and the users-paystack gateway.
     *
     * A per-folder cap still bounds the response, but a folder is never paired
     * against another folder's files, so a project's own folder is complete
     * however large the rest of the repository is.
     *
     * @param string $owner
     * @param string $repo
     * @param string $ref    Branch name, tag or commit SHA
     * @param string $token
     * @param int    $limit  Max entries per top-level folder
     * @return array{ok:bool,error:string,files:array,dirs:array,truncated:bool,sha:string,total:int,elided:int}
     */
    function lm_github_tree($owner, $repo, $ref, $token = '', $limit = 8000, array $options = array())
    {
        $out = array(
            'ok' => false,
            'error' => '',
            'files' => array(),
            'dirs' => array(),
            'truncated' => false,
            'sha' => '',
            'total' => 0,
            'elided' => 0,
            'elided_by_folder' => array(),
            'folders' => array(),
        );

        if ($owner === '' || $repo === '') {
            $out['error'] = 'Repository is not configured.';
            return $out;
        }

        $path = '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo)
            . '/git/trees/' . rawurlencode($ref) . '?recursive=1';
        /*
         * The tree is by far the most expensive read: one request that returns
         * a megabyte for this repository, and the browser asks for it every
         * time "Load files" is pressed. `$ref` is a commit SHA, so an answer is
         * immutable — caching it by SHA cannot go stale, unlike caching by
         * branch name. The pull passes no TTL and so always re-reads.
         */
        $res = lm_github_request($path, $token, $options);

        if (!$res['ok'] || !is_array($res['data']) || !isset($res['data']['tree'])) {
            $out['error'] = $res['error'] !== '' ? $res['error'] : 'Could not read the repository file list.';
            return $out;
        }

        $out['sha'] = (string) ($res['data']['sha'] ?? '');
        $out['truncated'] = !empty($res['data']['truncated']);

        $dirs = array();
        $files = array();
        // Files kept per top-level folder — see the note on the cap above.
        $perFolder = array();

        foreach ($res['data']['tree'] as $node) {
            if (!is_array($node) || empty($node['path'])) {
                continue;
            }
            $pathName = lm_zip_clean_name($node['path']);
            if ($pathName === '') {
                continue;
            }
            $type = isset($node['type']) ? (string) $node['type'] : 'blob';

            if ($type === 'tree') {
                $dirs[$pathName] = true;
                // A folder known only from a tree node still counts as present.
                $slash = strpos($pathName, '/');
                $out['folders'][$slash === false ? $pathName : substr($pathName, 0, $slash)] = true;
                continue;
            }
            if ($type !== 'blob') {
                continue; // submodules / symlinks we do not package
            }

            $out['total']++;
            $slash = strpos($pathName, '/');
            $folder = $slash === false ? '' : substr($pathName, 0, $slash);
            $out['folders'][$folder] = true;
            $keptForFolder = isset($perFolder[$folder]) ? $perFolder[$folder] : 0;
            if ($keptForFolder < $limit) {
                $perFolder[$folder] = $keptForFolder + 1;
                $files[] = array(
                    'path' => $pathName,
                    'size' => isset($node['size']) ? (int) $node['size'] : 0,
                );
            } else {
                $out['elided']++;
                $out['elided_by_folder'][$folder] = isset($out['elided_by_folder'][$folder])
                    ? $out['elided_by_folder'][$folder] + 1
                    : 1;
            }
        }

        // Folders that only exist implicitly (git trees list them anyway, but
        // be safe for truncated responses).
        foreach ($files as $file) {
            $slash = strpos($file['path'], '/');
            while ($slash !== false) {
                $dirs[substr($file['path'], 0, $slash)] = true;
                $slash = strpos($file['path'], '/', $slash + 1);
            }
        }

        $dirList = array_keys($dirs);
        sort($dirList);

        $out['files'] = $files;
        $out['dirs'] = $dirList;
        $out['ok'] = true;
        $out['folders'] = array_keys($out['folders']);
        sort($out['folders']);

        if ($out['elided'] > 0) {
            $out['truncated'] = true;
        }

        return $out;
    }
}

if (!function_exists('lm_github_filter_changelog_files')) {
    /**
     * Keep only the changed files that will actually ship in this project's
     * package. The GitHub compare lists every file in the monorepo; without
     * this filter a SAAS release's "files changed" names NON-SAAS paths and
     * reads as the wrong edition to the admin about to install it.
     */
    function lm_github_filter_changelog_files(array $files, array $selectors)
    {
        if (empty($selectors)) {
            return $files;
        }
        $kept = array();
        foreach ($files as $file) {
            $name = isset($file['filename']) ? (string) $file['filename'] : '';
            if ($name === '') {
                continue;
            }
            foreach ($selectors as $selector) {
                $selector = trim((string) $selector, '/');
                if ($selector !== '' && ($name === $selector || strpos($name, $selector . '/') === 0)) {
                    $kept[] = $file;
                    break;
                }
            }
        }
        return $kept;
    }
}

if (!function_exists('lm_github_selector_commit_paths')) {
    /**
     * Collapse a project's selectors into a compact, ancestor-deduplicated set
     * of repository paths for `/commits?path=…` without blowing GitHub API rate
     * limits.
     *
     * - Selectors already covered by an ancestor selector are dropped.
     * - When `compare` already resolved `$matchedFiles`, only selectors with at
     *   least one changed file need a commit lookup.
     * - When a fine-grained picker selection still exceeds `$maxQueries` (e.g.
     *   after unticking one file inside a large directory), deepest leaf paths
     *   are rolled up to their parent directories until within budget, never
     *   collapsing to the repository root `''`.
     *
     * @param array $selectors
     * @param array $matchedFiles
     * @param int   $maxQueries
     * @return array
     */
    function lm_github_selector_commit_paths(array $selectors, array $matchedFiles = array(), $maxQueries = 5)
    {
        $maxQueries = max(1, (int) $maxQueries);
        $clean = array();
        foreach ($selectors as $selector) {
            $path = trim(str_replace('\\', '/', (string) $selector), '/');
            if ($path === '' || strpos($path, '..') !== false) {
                continue;
            }
            $clean[$path] = true;
        }
        if (empty($clean)) {
            return array();
        }

        $dedupe = function (array $list) {
            usort($list, function ($a, $b) {
                $lenDiff = strlen($a) - strlen($b);
                return $lenDiff !== 0 ? $lenDiff : strcmp($a, $b);
            });
            $kept = array();
            foreach ($list as $candidate) {
                $covered = false;
                foreach ($kept as $parent) {
                    if ($candidate === $parent || strpos($candidate, $parent . '/') === 0) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered) {
                    $kept[] = $candidate;
                }
            }
            return $kept;
        };

        $paths = $dedupe(array_keys($clean));

        if (!empty($matchedFiles) && count($paths) > 1) {
            $active = array();
            foreach ($paths as $sel) {
                foreach ($matchedFiles as $file) {
                    $fname = isset($file['filename']) ? trim(str_replace('\\', '/', (string) $file['filename']), '/') : '';
                    if ($fname !== '' && ($fname === $sel || strpos($fname, $sel . '/') === 0)) {
                        $active[] = $sel;
                        break;
                    }
                }
            }
            if (!empty($active)) {
                $paths = $active;
            }
        }

        while (count($paths) > $maxQueries) {
            $maxDepth = 0;
            foreach ($paths as $p) {
                $depth = substr_count($p, '/');
                if ($depth > $maxDepth) {
                    $maxDepth = $depth;
                }
            }
            if ($maxDepth <= 0) {
                $paths = array_slice($paths, 0, $maxQueries);
                break;
            }
            $rolled = array();
            foreach ($paths as $p) {
                if (substr_count($p, '/') === $maxDepth) {
                    $slash = strrpos($p, '/');
                    $parent = $slash !== false ? substr($p, 0, $slash) : $p;
                    if ($parent !== '') {
                        $rolled[$parent] = true;
                        continue;
                    }
                }
                $rolled[$p] = true;
            }
            $paths = $dedupe(array_keys($rolled));
        }

        sort($paths);
        return $paths;
    }
}

if (!function_exists('lm_github_filter_changelog_commits')) {
    /**
     * Scope a `compare` commit list to commits that touched `$selectors`.
     *
     * Intersects `$commits` (`last_sha..headSha`) by SHA with `$selectorCommits`
     * returned for `$selectors`, keeping the order of `$commits`.
     *
     * Fallbacks:
     * - Empty `$selectors`: returns `$commits` unchanged (whole-repository tier).
     * - Empty intersection while `$matchedFiles` is non-empty (e.g. GitHub path
     *   history simplification on merge/rename or transient path-query miss):
     *   falls back to `$commits` so a release with matched files keeps commits.
     * - Empty intersection and empty `$matchedFiles`: returns `array()` so
     *   commits from sibling monorepo projects never appear in this changelog.
     *
     * @param array $commits
     * @param array $selectors
     * @param array $selectorCommits
     * @param array $matchedFiles
     * @return array
     */
    function lm_github_filter_changelog_commits(array $commits, array $selectors, array $selectorCommits, array $matchedFiles = array())
    {
        $hasSelector = false;
        foreach ($selectors as $selector) {
            if (trim(str_replace('\\', '/', (string) $selector), '/') !== '') {
                $hasSelector = true;
                break;
            }
        }
        if (!$hasSelector) {
            return $commits;
        }
        if (empty($commits)) {
            return array();
        }

        $allowed = array();
        foreach ($selectorCommits as $item) {
            $sha = is_array($item) ? (string) ($item['sha'] ?? '') : (string) $item;
            $sha = strtolower(trim($sha));
            if ($sha !== '') {
                $allowed[$sha] = true;
            }
        }

        $kept = array();
        $seen = array();
        foreach ($commits as $commit) {
            $sha = strtolower(trim((string) ($commit['sha'] ?? '')));
            if ($sha !== '' && isset($allowed[$sha]) && !isset($seen[$sha])) {
                $seen[$sha] = true;
                $kept[] = $commit;
            }
        }

        if (!empty($kept)) {
            return $kept;
        }

        if (!empty($matchedFiles)) {
            return $commits;
        }

        return array();
    }
}

if (!function_exists('lm_github_commits_for_selectors')) {
    /**
     * Query `/repos/{owner}/{repo}/commits?sha={ref}&path={selector}` across a
     * bounded set of collapsed selector paths and merge unique commits.
     *
     * @param string $owner
     * @param string $repo
     * @param string $ref
     * @param array  $selectors
     * @param string $token
     * @param int    $limit
     * @param array  $options
     * @param array  $matchedFiles
     * @return array{ok:bool,error:string,commits:array,all_commits:array,queries:int,paths:array}
     */
    function lm_github_commits_for_selectors($owner, $repo, $ref, array $selectors, $token = '', $limit = 30, array $options = array(), array $matchedFiles = array())
    {
        $maxQueries = isset($options['max_queries']) ? max(1, (int) $options['max_queries']) : 5;
        $reqBase = $options;
        unset($reqBase['max_queries'], $reqBase['path']);

        $paths = lm_github_selector_commit_paths($selectors, $matchedFiles, $maxQueries);
        if (empty($paths)) {
            return array(
                'ok' => true,
                'error' => '',
                'commits' => array(),
                'all_commits' => array(),
                'queries' => 0,
                'paths' => array(),
            );
        }

        $perPage = max(1, min(100, (int) $limit));
        $bySha = array();
        $order = 0;
        $anyOk = false;
        $lastError = '';
        $queries = 0;

        foreach ($paths as $selectorPath) {
            $queries++;
            $res = lm_github_recent_commits(
                $owner,
                $repo,
                $ref,
                $token,
                $perPage,
                array_merge($reqBase, array('path' => $selectorPath))
            );

            if (!$res['ok']) {
                $lastError = (string) $res['error'];
                if (stripos($lastError, 'rate limit') !== false || strpos($lastError, '(401)') !== false || strpos($lastError, '(403)') !== false) {
                    break;
                }
                continue;
            }

            $anyOk = true;
            foreach ($res['commits'] as $commit) {
                $sha = isset($commit['sha']) ? strtolower(trim((string) $commit['sha'])) : '';
                if ($sha === '') {
                    continue;
                }
                if (!isset($bySha[$sha])) {
                    $bySha[$sha] = array(
                        'commit' => $commit,
                        'ts' => isset($commit['date']) && $commit['date'] !== '' ? (int) @strtotime((string) $commit['date']) : 0,
                        'idx' => $order++,
                    );
                }
            }
        }

        if (!$anyOk) {
            return array(
                'ok' => false,
                'error' => $lastError,
                'commits' => array(),
                'all_commits' => array(),
                'queries' => $queries,
                'paths' => $paths,
            );
        }

        $entries = array_values($bySha);
        if (count($paths) > 1 && count($entries) > 1) {
            usort($entries, function ($a, $b) {
                if ($a['ts'] !== $b['ts']) {
                    return $b['ts'] - $a['ts'];
                }
                return $a['idx'] - $b['idx'];
            });
        }

        $allCommits = array();
        foreach ($entries as $entry) {
            $allCommits[] = $entry['commit'];
        }
        $commits = ($limit > 0 && count($allCommits) > $limit)
            ? array_slice($allCommits, 0, (int) $limit)
            : $allCommits;

        return array(
            'ok' => true,
            'error' => '',
            'commits' => $commits,
            'all_commits' => $allCommits,
            'queries' => $queries,
            'paths' => $paths,
        );
    }
}

if (!function_exists('lm_github_collect_changes')) {
    /**
     * Resolve changelog `$commits` and `$files` for preview and pull, filtering
     * both to the tier's `$selectors` in a monorepo with clean fallbacks when
     * `$selectors` is empty or when a selector commit query yields no match
     * despite `$files` matching.
     *
     * @param string $owner
     * @param string $repo
     * @param string $lastSha
     * @param string $headRef
     * @param array  $selectors
     * @param string $token
     * @param array  $options
     * @return array{commits:array,files:array,compared:bool}
     */
    function lm_github_collect_changes($owner, $repo, $lastSha, $headRef, array $selectors, $token = '', array $options = array())
    {
        $commits = array();
        $files = array();
        $compared = false;

        if ($lastSha !== '' && $lastSha !== $headRef) {
            $compare = lm_github_compare($owner, $repo, $lastSha, $headRef, $token, $options);
            if ($compare['ok']) {
                $compared = true;
                $commits = $compare['commits'];
                $files = $compare['files'];
            }
        }

        // The changelog must describe this project's package, not the whole
        // monorepo (see lm_github_filter_changelog_files).
        if (!empty($selectors) && !empty($files)) {
            $files = lm_github_filter_changelog_files($files, $selectors);
        }

        if ($compared) {
            if (!empty($selectors) && !empty($commits)) {
                $scoped = lm_github_commits_for_selectors(
                    $owner,
                    $repo,
                    $headRef,
                    $selectors,
                    $token,
                    100,
                    $options,
                    $files
                );
                $selectorCommits = isset($scoped['all_commits']) ? $scoped['all_commits'] : $scoped['commits'];
                $commits = lm_github_filter_changelog_commits($commits, $selectors, $selectorCommits, $files);
            }

            if (empty($commits) && (empty($selectors) || !empty($files))) {
                if (empty($selectors)) {
                    $recent = lm_github_recent_commits($owner, $repo, $headRef, $token, 15, $options);
                    if ($recent['ok']) {
                        $commits = $recent['commits'];
                    }
                } else {
                    $scopedRecent = lm_github_commits_for_selectors($owner, $repo, $headRef, $selectors, $token, 15, $options, $files);
                    if ($scopedRecent['ok'] && !empty($scopedRecent['commits'])) {
                        $commits = $scopedRecent['commits'];
                    } else {
                        $fallbackRecent = lm_github_recent_commits($owner, $repo, $headRef, $token, 15, $options);
                        if ($fallbackRecent['ok']) {
                            $commits = $fallbackRecent['commits'];
                        }
                    }
                }
            }
        } else {
            if (empty($selectors)) {
                $recent = lm_github_recent_commits($owner, $repo, $headRef, $token, 15, $options);
                if ($recent['ok']) {
                    $commits = $recent['commits'];
                }
            } else {
                $scoped = lm_github_commits_for_selectors($owner, $repo, $headRef, $selectors, $token, 15, $options);
                if ($scoped['ok']) {
                    $commits = $scoped['commits'];
                }
            }
        }

        return array(
            'commits' => $commits,
            'files' => $files,
            'compared' => $compared,
        );
    }
}

if (!function_exists('lm_github_edition_violation')) {
    /**
     * Cross-edition package guard: returns a human-readable violation, or ''
     * when the package matches the project's edition. Catches the monorepo
     * mis-selection (e.g. the SAAS project ticking VTU/ or the NON-SAAS folder)
     * before a zip that would overwrite the other edition is published.
     *
     * @param string $tierCode  e.g. SAAS / NON-SAAS ('' = not an edition tier)
     * @param array  $files     package-relative paths (package root stripped)
     * @param array  $repoFiles repository-relative paths in the package
     */
    function lm_github_edition_violation($tierCode, array $files, array $repoFiles = array())
    {
        $code = strtoupper(str_replace(array('_', ' '), '-', (string) $tierCode));
        $tierEdition = '';
        if (strpos($code, 'NON-SAAS') !== false || strpos($code, 'NONSAAS') !== false) {
            $tierEdition = 'NON-SAAS';
        } elseif (strpos($code, 'SAAS') !== false) {
            $tierEdition = 'SAAS';
        }
        if ($tierEdition === '') {
            return '';
        }
        $other = ($tierEdition === 'SAAS') ? 'NON-SAAS' : 'SAAS';

        foreach ($repoFiles as $path) {
            foreach (explode('/', str_replace('\\', '/', (string) $path)) as $segment) {
                $seg = strtoupper(str_replace(array('_', ' '), '-', $segment));
                $segEdition = '';
                if (strpos($seg, 'NON-SAAS') !== false || strpos($seg, 'NONSAAS') !== false) {
                    $segEdition = 'NON-SAAS';
                } elseif (strpos($seg, 'SAAS') !== false) {
                    $segEdition = 'SAAS';
                }
                if ($segEdition === $other) {
                    return "the selection includes '" . $segment . "' (" . $other . " edition) but this project is the " . $tierEdition . " edition";
                }
            }
        }

        foreach ($files as $path) {
            $p = strtolower(str_replace('\\', '/', (string) $path));
            if ($tierEdition === 'SAAS' && $p === 'func/bc-integrity.php') {
                return 'the package contains func/bc-integrity.php, which only exists in the NON-SAAS edition';
            }
            if ($tierEdition === 'NON-SAAS' && ($p === 'func/bc-levelup.php' || $p === 'func/bc-spadmin-config.php')) {
                return 'the package contains SAAS-only files (func/bc-levelup.php / func/bc-spadmin-config.php)';
            }
        }

        return '';
    }
}

if (!function_exists('lm_github_monorepo_scope_violation')) {
    /**
     * Strict monorepo folder-isolation guard when multiple projects in
     * `script_tiers` share the same GitHub repository (e.g. `PROJECTS`).
     *
     * Ensures:
     *   1. No project sharing a repository with another project can pull the
     *      whole repository unscoped (`empty($selectors)`).
     *   2. No project's folder selection can swallow an ancestor directory of
     *      another project's folder (e.g. selecting `VTU` when siblings own
     *      `VTU/DGV7.0-SAAS` and `VTU/DGV7.0-NON-SAAS`) or include paths inside
     *      a sibling project's folder (e.g. selecting `LM` inside `SAAS`).
     *
     * @param PDO   $pdo
     * @param array $tier
     * @param array $selectors
     * @return string Empty string when cleanly isolated, human-readable error otherwise.
     */
    function lm_github_monorepo_scope_violation($pdo, array $tier, array $selectors)
    {
        if (!($pdo instanceof PDO)) {
            return '';
        }

        $parsed = lm_github_parse_repo((string) ($tier['github_repo'] ?? ''));
        if (!$parsed || $parsed['owner'] === '' || $parsed['repo'] === '') {
            return '';
        }

        $targetRepoKey = strtolower($parsed['owner'] . '/' . $parsed['repo']);
        $targetDisplay = $parsed['owner'] . '/' . $parsed['repo'];
        $currentId = (int) ($tier['id'] ?? 0);

        $rows = array();
        try {
            $stmt = $pdo->prepare(
                "SELECT id, tier_name, tier_code, is_active, github_repo, github_subdir, github_includes
                 FROM script_tiers
                 WHERE id <> ?"
            );
            if ($stmt && $stmt->execute(array($currentId)) && method_exists($stmt, 'fetchAll')) {
                $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (is_array($fetched)) {
                    $rows = $fetched;
                }
            }
        } catch (Throwable $e) {
            return '';
        }

        $siblings = array();
        foreach ($rows as $row) {
            if (isset($row['is_active']) && (int) $row['is_active'] === 0) {
                continue;
            }
            $sibParsed = lm_github_parse_repo((string) ($row['github_repo'] ?? ''));
            if (!$sibParsed) {
                continue;
            }
            $sibKey = strtolower($sibParsed['owner'] . '/' . $sibParsed['repo']);
            if ($sibKey === $targetRepoKey) {
                $siblings[] = $row;
            }
        }

        if (empty($siblings)) {
            return '';
        }

        $cleanSelectors = array();
        foreach ($selectors as $sel) {
            $c = trim(str_replace('\\', '/', (string) $sel), '/');
            if ($c !== '' && strpos($c, '..') === false) {
                $cleanSelectors[] = $c;
            }
        }

        if (empty($cleanSelectors)) {
            $firstSibling = (string) ($siblings[0]['tier_name'] ?? $siblings[0]['tier_code'] ?? 'another project');
            return 'Multiple projects share ' . $targetDisplay . ' (including "' . $firstSibling . '"). '
                . 'Select this project\'s folder (for example VTU/DGV7.0-SAAS, VTU/DGV7.0-NON-SAAS, LM or PAYHUB) '
                . 'and save before pulling so other projects\' files and changelogs never appear here.';
        }

        foreach ($siblings as $sib) {
            $sibName = (string) ($sib['tier_name'] ?? $sib['tier_code'] ?? ('Project #' . (int) ($sib['id'] ?? 0)));
            $sibScopes = lm_github_tier_includes($sib);
            foreach ($cleanSelectors as $myPath) {
                foreach ($sibScopes as $sibPath) {
                    $sibPath = trim(str_replace('\\', '/', (string) $sibPath), '/');
                    if ($sibPath === '') {
                        continue;
                    }
                    if ($myPath === $sibPath || strpos($myPath, $sibPath . '/') === 0) {
                        return 'Selected path "' . $myPath . '" belongs to sibling project "' . $sibName
                            . '" (' . $sibPath . '). Keep each project scoped strictly to its own folder.';
                    }
                    if (strpos($sibPath, $myPath . '/') === 0) {
                        return 'Selected folder "' . $myPath . '" encompasses sibling project "' . $sibName
                            . '" (' . $sibPath . '). Tick only this project\'s specific subfolder instead of the parent directory.';
                    }
                }
            }
        }

        return '';
    }
}

if (!function_exists('lm_github_expand_selection')) {
    /**
     * Turn the admin's ticked folders/files into an exact list of files.
     *
     * A selector may be a file ("LM/index.php") or a folder ("LM/admin").
     * The package root is the deepest directory common to every selected
     * file, so a single folder is re-rooted (its contents land at the ZIP
     * root) while a multi-folder selection keeps its structure.
     *
     * @param array  $blobs       array of array('path'=>string,'size'=>int)
     * @param array  $selectors
     * @param string $projectRoot Preferred package root (the project's folder)
     * @return array{ok:bool,error:string,files:array,root:string,bytes:int,missing:array}
     */
    function lm_github_expand_selection(array $blobs, array $selectors, $projectRoot = '')
    {
        $result = array(
            'ok' => true,
            'error' => '',
            'files' => array(),
            'root' => '',
            'bytes' => 0,
            'missing' => array(),
            'all' => false,
        );

        $normalised = array();
        foreach ($selectors as $selector) {
            $selector = lm_zip_clean_name($selector);
            if ($selector === '') {
                continue;
            }
            $normalised[$selector] = true;
        }
        $normalised = array_keys($normalised);

        if (empty($normalised)) {
            // No selection at all — the caller decides (whole repository).
            $result['all'] = true;
            foreach ($blobs as $blob) {
                $result['files'][] = $blob['path'];
                $result['bytes'] += (int) $blob['size'];
            }
            return $result;
        }

        $byPath = array();
        foreach ($blobs as $blob) {
            $byPath[$blob['path']] = (int) $blob['size'];
        }

        $picked = array();
        $bytes = 0;

        foreach ($normalised as $selector) {
            $matched = false;

            if (isset($byPath[$selector])) {
                $picked[$selector] = true;
                $bytes += $byPath[$selector];
                $matched = true;
            }

            $prefix = $selector . '/';
            foreach ($byPath as $filePath => $size) {
                if (strpos($filePath, $prefix) === 0) {
                    if (!isset($picked[$filePath])) {
                        $bytes += $size;
                    }
                    $picked[$filePath] = true;
                    $matched = true;
                }
            }

            if (!$matched) {
                $result['missing'][] = $selector;
            }
        }

        if (count($result['missing']) === count($normalised) && empty($picked)) {
            $result['ok'] = false;
            $result['error'] = 'None of the selected folders exist in this branch. Refresh the file list and try again.';
            return $result;
        }

        $files = array_keys($picked);
        sort($files);

        $result['files'] = $files;
        $result['bytes'] = $bytes;

        // Default: the deepest folder shared by every selected file.
        $root = function_exists('lm_zip_common_root') ? lm_zip_common_root($files) : '';

        // Prefer the project's own folder when the whole selection lives inside
        // it. Ticking a single file (LM/admin/updates.php) must keep its path
        // relative to LM/, not collapse it to the archive root.
        $projectRoot = trim(str_replace('\\', '/', (string) $projectRoot), '/');
        if ($projectRoot !== '' && !empty($files)) {
            $insideProject = true;
            foreach ($files as $file) {
                if (strpos($file, $projectRoot . '/') !== 0) {
                    $insideProject = false;
                    break;
                }
            }
            if ($insideProject) {
                $root = $projectRoot;
            }
        }

        $result['root'] = $root;

        return $result;
    }
}

if (!function_exists('lm_github_commit_category')) {
    /**
     * Map a conventional-commit prefix to a friendly section.
     *
     * @param string $title
     * @return array{key:string,label:string,emoji:string}
     */
    function lm_github_commit_category($title)
    {
        $title = strtolower(trim((string) $title));

        if (preg_match('/^(feat|feature|add)(\([^)]*\))?[!:]?/', $title)) {
            return array('key' => 'new', 'label' => 'New', 'emoji' => '✨');
        }
        if (preg_match('/^(fix|bugfix|hotfix)(\([^)]*\))?[!:]?/', $title)) {
            return array('key' => 'fixed', 'label' => 'Fixed', 'emoji' => '🛠');
        }
        if (preg_match('/^(perf|refactor|improve|enhance|update|tweak)(\([^)]*\))?[!:]?/', $title)) {
            return array('key' => 'improved', 'label' => 'Improved', 'emoji' => '⚡');
        }
        if (preg_match('/^(docs?|documentation)(\([^)]*\))?[!:]?/', $title)) {
            return array('key' => 'docs', 'label' => 'Documentation', 'emoji' => '📄');
        }
        if (preg_match('/^(chore|build|ci|test|style|deps|release)(\([^)]*\))?[!:]?/', $title)) {
            return array('key' => 'maintenance', 'label' => 'Maintenance', 'emoji' => '🔧');
        }

        return array('key' => 'changes', 'label' => 'Changes', 'emoji' => '•');
    }
}

if (!function_exists('lm_github_clean_title')) {
    /**
     * Strip the conventional-commit prefix for display.
     *
     * @param string $title
     * @return string
     */
    function lm_github_clean_title($title)
    {
        $clean = preg_replace('/^(feat|feature|add|fix|bugfix|hotfix|perf|refactor|improve|enhance|update|tweak|docs?|documentation|chore|build|ci|test|style|deps|release)(\([^)]*\))?!?:\s*/i', '', (string) $title);
        $clean = trim((string) $clean);
        if ($clean === '') {
            $clean = trim((string) $title);
        }
        if ($clean !== '') {
            $clean = strtoupper(substr($clean, 0, 1)) . substr($clean, 1);
        }
        return $clean;
    }
}

if (!function_exists('lm_github_build_changelog')) {
    /**
     * Turn commits (and optional changed files) into a changelog.
     *
     * @param array  $commits
     * @param array  $files
     * @param string $format html|text
     * @param string $mode   commits|files|both
     * @return string
     */
    function lm_github_build_changelog(array $commits, array $files = array(), $format = 'html', $mode = 'commits')
    {
        $groups = array(
            'new' => array('label' => 'New', 'emoji' => '✨', 'items' => array()),
            'improved' => array('label' => 'Improved', 'emoji' => '⚡', 'items' => array()),
            'fixed' => array('label' => 'Fixed', 'emoji' => '🛠', 'items' => array()),
            'docs' => array('label' => 'Documentation', 'emoji' => '📄', 'items' => array()),
            'maintenance' => array('label' => 'Maintenance', 'emoji' => '🔧', 'items' => array()),
            'changes' => array('label' => 'Changes', 'emoji' => '•', 'items' => array()),
        );

        foreach ($commits as $commit) {
            $title = $commit['title'] ?? ($commit['message'] ?? '');
            if (trim((string) $title) === '') {
                continue;
            }
            if (preg_match('/^merge (pull request|branch)/i', $title)) {
                continue;
            }
            $category = lm_github_commit_category($title);
            $groups[$category['key']]['items'][] = lm_github_clean_title($title);
        }

        if ($format === 'text') {
            $lines = array();
            foreach ($groups as $group) {
                if (empty($group['items'])) {
                    continue;
                }
                foreach ($group['items'] as $item) {
                    $lines[] = '- [' . $group['label'] . '] ' . $item;
                }
            }
            if (!empty($files) && $mode !== 'commits') {
                $lines[] = '';
                $lines[] = 'Files changed (' . count($files) . '):';
                foreach (array_slice($files, 0, 40) as $file) {
                    $lines[] = '- ' . $file['filename'];
                }
                if (count($files) > 40) {
                    $lines[] = '- … and ' . (count($files) - 40) . ' more';
                }
            }
            return implode("\n", $lines);
        }

        $html = '';
        foreach ($groups as $group) {
            if (empty($group['items'])) {
                continue;
            }
            $html .= '<p style="margin:0 0 6px;font-weight:800;color:#0f172a;font-size:13.5px;">'
                . $group['emoji'] . ' ' . htmlspecialchars($group['label'], ENT_QUOTES, 'UTF-8') . '</p>';
            $html .= '<ul style="margin:0 0 14px;padding-left:18px;">';
            foreach (array_slice($group['items'], 0, 60) as $item) {
                $html .= '<li>' . htmlspecialchars($item, ENT_QUOTES, 'UTF-8') . '</li>';
            }
            $html .= '</ul>';
        }

        if ($html === '') {
            $html = '<p>Performance improvements and bug fixes.</p>';
        }

        if (!empty($files) && $mode !== 'commits') {
            $html .= '<p style="margin:0 0 6px;font-weight:800;color:#0f172a;font-size:13.5px;">📦 Files changed</p><ul style="margin:0;padding-left:18px;">';
            foreach (array_slice($files, 0, 30) as $file) {
                $html .= '<li><code>' . htmlspecialchars($file['filename'], ENT_QUOTES, 'UTF-8') . '</code> '
                    . '<span style="color:#94a3b8;font-size:12px;">(+' . (int) $file['additions'] . ' / -' . (int) $file['deletions'] . ')</span></li>';
            }
            if (count($files) > 30) {
                $html .= '<li style="color:#94a3b8;">… and ' . (count($files) - 30) . ' more files</li>';
            }
            $html .= '</ul>';
        }

        return $html;
    }
}

if (!function_exists('lm_github_signature')) {
    /**
     * Canonical form of a stored selector list, so two identical selections
     * compare equal regardless of order or JSON formatting.
     *
     * @param string $raw JSON array (or comma separated legacy value)
     * @return string
     */
    function lm_github_signature($raw)
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return '';
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $decoded = preg_split('/[\r\n,]+/', $raw);
        }

        $clean = array();
        foreach ((array) $decoded as $item) {
            $item = trim(str_replace('\\', '/', (string) $item), '/');
            if ($item !== '') {
                $clean[$item] = true;
            }
        }
        $clean = array_keys($clean);
        sort($clean);

        return empty($clean) ? '' : json_encode($clean, JSON_UNESCAPED_SLASHES);
    }
}

if (!function_exists('lm_github_tier_includes')) {
    /**
     * Stored file/folder selection for a project (the tree checkboxes).
     *
     * Falls back to the legacy single "sub-directory" value so projects
     * configured before the picker existed keep working.
     *
     * @param array $tier
     * @return array
     */
    function lm_github_tier_includes(array $tier)
    {
        $raw = isset($tier['github_includes']) ? (string) $tier['github_includes'] : '';
        $list = array();

        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $list = $decoded;
            } else {
                // Tolerate a comma/newline separated value.
                $list = preg_split('/[\r\n,]+/', $raw);
            }
        }

        $clean = array();
        foreach ((array) $list as $item) {
            $item = trim(str_replace('\\', '/', (string) $item));
            $item = trim($item, '/');
            if ($item !== '' && strpos($item, '..') === false) {
                $clean[$item] = true;
            }
        }

        if (empty($clean)) {
            $subdir = trim((string) ($tier['github_subdir'] ?? ''), '/');
            if ($subdir !== '') {
                $clean[$subdir] = true;
            }
        }

        $clean = array_keys($clean);
        sort($clean);

        return $clean;
    }
}

if (!function_exists('lm_github_tier_config')) {
    /**
     * Read + normalise the GitHub configuration of a tier.
     *
     * @param array $tier
     * @return array
     */
    function lm_github_tier_config(array $tier)
    {
        $parsed = lm_github_parse_repo((string) ($tier['github_repo'] ?? ''));

        $increment = (string) ($tier['github_increment'] ?? 'patch');
        if (!in_array($increment, array('major', 'minor', 'patch'), true)) {
            $increment = 'patch';
        }

        $versionSource = (string) ($tier['github_version_source'] ?? 'auto_increment');
        if (!in_array($versionSource, array('auto_increment', 'git_tag'), true)) {
            $versionSource = 'auto_increment';
        }

        $changelogFormat = ((string) ($tier['github_changelog_format'] ?? 'html') === 'text') ? 'text' : 'html';

        $changelogMode = (string) ($tier['github_changelog_mode'] ?? 'commits');
        if (!in_array($changelogMode, array('commits', 'files', 'both'), true)) {
            $changelogMode = 'commits';
        }

        return array(
            'repo_input' => (string) ($tier['github_repo'] ?? ''),
            'owner' => $parsed ? $parsed['owner'] : '',
            'repo' => $parsed ? $parsed['repo'] : '',
            'branch' => trim((string) ($tier['github_branch'] ?? '')) !== '' ? trim((string) $tier['github_branch']) : ($parsed ? $parsed['branch'] : ''),
            'subdir' => trim((string) ($tier['github_subdir'] ?? '')),
            'includes' => lm_github_tier_includes($tier),
            'token' => lm_github_tier_token($tier),
            'has_token' => trim((string) ($tier['github_token'] ?? '')) !== '',
            'token_source' => lm_github_token_source($tier),
            'has_default_token' => lm_github_default_token() !== '',
            'increment' => $increment,
            'version_source' => $versionSource,
            'changelog_format' => $changelogFormat,
            'changelog_mode' => $changelogMode,
            // Only a real commit hash. A branch name in this column (an older
            // build could store one) would be sent as a SHA and come back as
            // "No commit found for SHA: <branch>".
            'last_sha' => (is_string($tier['github_last_sha'] ?? null) && lm_github_sha_like($tier['github_last_sha']))
                ? strtolower(trim((string) $tier['github_last_sha']))
                : '',
            'last_pull_at' => $tier['github_last_pull_at'] ?? null,
            'auto_pull' => !empty($tier['github_auto_pull']),
        );
    }
}

if (!function_exists('lm_github_test_connection')) {
    /**
     * Validate repo + token and return useful diagnostics.
     *
     * @param array $tier
     * @return array{ok:bool,error:string,repo:array|null,head:array|null,rate:array}
     */
    function lm_github_test_connection(array $tier)
    {
        $config = lm_github_tier_config($tier);

        if ($config['owner'] === '' || $config['repo'] === '') {
            return array('ok' => false, 'error' => 'Add a repository such as "owner/repo" or https://github.com/owner/repo.', 'repo' => null, 'head' => null, 'rate' => array());
        }

        $info = lm_github_repo_info($config['owner'], $config['repo'], $config['token']);
        if (!$info['ok']) {
            return array('ok' => false, 'error' => $info['error'], 'repo' => null, 'head' => null, 'rate' => array());
        }

        $branch = $config['branch'] !== '' ? $config['branch'] : (string) ($info['data']['default_branch'] ?? 'main');
        $check = lm_github_branch_check($config['owner'], $config['repo'], $branch, $config['token']);
        if (!$check['ok']) {
            return array(
                'ok' => false,
                'error' => $check['error'],
                'repo' => $info['data'],
                'head' => null,
                'branch' => $branch,
                'branch_missing' => !empty($check['missing']),
                'branches' => $check['branches'],
                'suggested_branch' => $check['suggested'],
                'rate' => array(),
            );
        }
        $head = array('ok' => true, 'commit' => $check['head']);

        if (!$head['ok']) {
            return array('ok' => false, 'error' => $head['error'], 'repo' => $info['data'], 'head' => null, 'rate' => array());
        }

        return array(
            'ok' => true,
            'error' => '',
            'repo' => $info['data'],
            'head' => $head['commit'],
            'branch' => $branch,
            'rate' => array(),
        );
    }
}

if (!function_exists('lm_github_preview')) {
    /**
     * Build a preview of the next pull without downloading anything.
     *
     * @param PDO   $pdo
     * @param array $tier
     * @return array
     */
    function lm_github_preview(PDO $pdo, array $tier, array $options = array())
    {
        $config = lm_github_tier_config($tier);

        // The picker previews a repository that may not be saved yet.
        if (!empty($options['repo']) && ($parsedRepo = lm_github_parse_repo((string) $options['repo']))) {
            $config['owner'] = $parsedRepo['owner'];
            $config['repo'] = $parsedRepo['repo'];
        }
        if (!empty($options['branch'])) {
            $config['branch'] = (string) $options['branch'];
        }

        $preview = array(
            'ok' => false,
            'error' => '',
            'repo' => null,
            'branch' => '',
            'head' => null,
            'commits' => array(),
            'files' => array(),
            'up_to_date' => false,
            'previous_version' => '',
            'next_version' => '',
            'version_source' => $config['version_source'],
            'changelog_html' => '',
            'changelog_text' => '',
            'last_pull_at' => $config['last_pull_at'],
            'last_sha' => $config['last_sha'],
            'branch_missing' => false,
            'branches' => array(),
            'suggested_branch' => '',
            'default_branch' => '',
        );

        if ($config['owner'] === '' || $config['repo'] === '') {
            $preview['error'] = 'This project has no GitHub repository configured yet.';
            return $preview;
        }

        /*
         * These reads are cached, and that is the point.
         *
         * A preview costs 2-4 API requests and the console asks for one on every
         * folder tick, so without a cache a few seconds of ticking spends the
         * anonymous hour (60 requests, shared by the whole server IP) and the
         * *pull* then cannot start. The pull itself never caches anything.
         *
         * 30 s is short enough that a commit pushed a moment ago still appears
         * on the next tick after the window, and long enough that clicking
         * around a 94-folder tree costs a handful of requests, not hundreds.
         */
        $cache = !empty($options['fresh'])
            ? array('cache' => 30, 'no_cache' => true)
            : array('cache' => 30);

        $info = lm_github_repo_info($config['owner'], $config['repo'], $config['token'], $cache);
        if (!$info['ok']) {
            $preview['error'] = $info['error'];
            return $preview;
        }

        $branch = $config['branch'] !== '' ? $config['branch'] : (string) ($info['data']['default_branch'] ?? 'main');
        $preview['default_branch'] = (string) ($info['data']['default_branch'] ?? 'main');

        // A saved branch can be deleted between pulls (a temporary arena/…
        // branch goes away when the work is merged). Say that, instead of
        // passing GitHub's "No commit found for SHA" straight through.
        $check = lm_github_branch_check($config['owner'], $config['repo'], $branch, $config['token'], $cache);
        if (!$check['ok']) {
            $preview['error'] = $check['error'];
            $preview['branch_missing'] = !empty($check['missing']);
            $preview['branches'] = $check['branches'];
            $preview['suggested_branch'] = $check['suggested'];
            $preview['branch'] = $branch;
            return $preview;
        }

        $head = array('ok' => true, 'commit' => $check['head']);

        $preview['repo'] = $info['data'];
        $preview['branch'] = $branch;
        $preview['head'] = $check['head'];
        // "Up to date" only when the commit AND the ticked folders match the
        // last pull — changing the selection republishes the package.
        $previewSelectors = $config['includes'];
        if (isset($options['paths'])) {
            $previewSelectors = is_array($options['paths'])
                ? $options['paths']
                : preg_split('/[\r\n,]+/', (string) $options['paths']);
        } elseif (array_key_exists('includes', $options) && $options['includes'] !== null) {
            $previewSelectors = is_array($options['includes'])
                ? $options['includes']
                : array($options['includes']);
        }
        $previewClean = array();
        foreach ((array) $previewSelectors as $selector) {
            $selector = lm_zip_clean_name($selector);
            if ($selector !== '' && strpos($selector, '..') === false) {
                $previewClean[$selector] = true;
            }
        }
        $previewClean = array_keys($previewClean);
        sort($previewClean);

        $previewSignature = empty($previewClean) ? '' : json_encode($previewClean, JSON_UNESCAPED_SLASHES);
        $previewLast = lm_github_signature((string) ($tier['github_pulled_includes'] ?? ''));

        $headSha = (string) ($head['commit']['sha'] ?? '');
        $compareRef = $headSha !== '' ? $headSha : $branch;

        $preview['up_to_date'] = ($config['last_sha'] !== ''
            && $config['last_sha'] === $headSha
            && $previewLast === $previewSignature);
        $preview['selection'] = $previewClean;
        $preview['selection_changed'] = ($config['last_sha'] !== ''
            && $config['last_sha'] === $headSha
            && $previewLast !== $previewSignature);

        $changes = lm_github_collect_changes(
            $config['owner'],
            $config['repo'],
            $config['last_sha'],
            $compareRef,
            $previewClean,
            $config['token'],
            $cache
        );
        $commits = $changes['commits'];
        $files = $changes['files'];

        $scopeViolation = lm_github_monorepo_scope_violation($pdo, $tier, $previewClean);
        $unchangedInScope = (
            $config['last_sha'] !== ''
            && $previewLast === $previewSignature
            && !empty($previewClean)
            && !empty($changes['compared'])
            && empty($files)
            && empty($commits)
        );
        if ($unchangedInScope) {
            $preview['up_to_date'] = true;
        }
        $preview['unchanged_in_scope'] = $unchangedInScope;
        $preview['scope_warning'] = $scopeViolation;
        $preview['scoped_head'] = !empty($commits) ? $commits[0] : null;

        $latestLocal = lm_latest_update_for_tier($pdo, (int) $tier['id'], false);
        $preview['previous_version'] = $latestLocal ? $latestLocal['version_number'] : '';

        if ($config['version_source'] === 'git_tag') {
            $tag = lm_github_latest_tag($config['owner'], $config['repo'], $config['token']);
            $tagVersion = lm_version_clean($tag);
            if ($tagVersion !== '') {
                $next = $tagVersion;
                if ($latestLocal && lm_version_compare($next, $latestLocal['version_number']) <= 0) {
                    $next = lm_bump_version($latestLocal['version_number'], $config['increment']);
                }
            } else {
                $next = lm_next_version($pdo, (int) $tier['id'], $config['increment']);
            }
        } else {
            $next = lm_next_version($pdo, (int) $tier['id'], $config['increment']);
        }

        $preview['next_version'] = $next;
        $preview['commits'] = $commits;
        $preview['files'] = $files;
        $preview['changelog_html'] = lm_github_build_changelog($commits, $files, 'html', $config['changelog_mode']);
        $preview['changelog_text'] = lm_github_build_changelog($commits, $files, 'text', $config['changelog_mode']);
        $preview['ok'] = true;

        return $preview;
    }
}

if (!function_exists('lm_github_pull_stage')) {
    /**
     * Report a pull stage to whoever asked for progress.
     *
     * A background worker passes an `on_stage` callback so the console can
     * show a real stage instead of a timer. Foreground callers pass nothing
     * and pay no cost.
     *
     * @param array  $options
     * @param string $stage
     * @param int    $progress
     * @param string $message
     * @return void
     */
    function lm_github_pull_stage(array $options, $stage, $progress, $message = '')
    {
        if (empty($options['on_stage']) || !is_callable($options['on_stage'])) {
            return;
        }

        try {
            call_user_func($options['on_stage'], $stage, (int) $progress, (string) $message);
        } catch (LmPullCancelled $e) {
            // The admin stopped the job — this one must NOT be swallowed.
            throw $e;
        } catch (Exception $e) {
            // Progress reporting must never break a pull.
        } catch (Throwable $e) {
            // PHP 7+ errors.
        }
    }
}

if (!function_exists('lm_github_pull_cancelled')) {
    /**
     * Is this pull still wanted? Throws LmPullCancelled when it is not.
     *
     * Separate from lm_github_pull_stage() because a stage call also writes
     * progress: this one is for the middle of a long step (re-packing, the
     * tail of a download), where there is nothing new to report but the
     * operator may already have pressed Stop.
     *
     * @param array $options
     * @return void
     * @throws LmPullCancelled
     */
    function lm_github_pull_cancelled(array $options)
    {
        if (empty($options['cancel']) || !is_callable($options['cancel'])) {
            return;
        }

        call_user_func($options['cancel']);
    }
}

if (!function_exists('lm_github_pull')) {
    /**
     * Pull the latest commit from GitHub and publish it as a new update.
     *
     * @param PDO   $pdo
     * @param int   $tierId
     * @param array $options version, changelog, changelog_format, increment, notify, force, ref
     * @return array
     */
    function lm_github_pull(PDO $pdo, $tierId, array $options = array())
    {
        // A 100 MB archive takes longer than the default 30 s execution limit.
        @set_time_limit(0);
        @ignore_user_abort(true);

        $pullStartedAt = microtime(true);
        $timings = array('download' => 0, 'package' => 0, 'publish' => 0);

        $result = array(
            'ok' => false,
            'status' => 'error',
            'message' => '',
            'version' => '',
            'previous_version' => '',
            'update_id' => 0,
            'commits' => 0,
            'files_changed' => 0,
            'bytes' => 0,
            'zip_path' => '',
            'cpanel_dir' => '',
            'commit' => '',
            'commit_title' => '',
            'notifications' => array(),
            'pull_id' => 0,
            'package_root' => '',
            'files_selected' => 0,
            'download_cached' => false,
            'timings' => array(),
            'seconds' => 0.0,
        );

        $stmt = $pdo->prepare("SELECT * FROM script_tiers WHERE id = ?");
        $stmt->execute(array((int) $tierId));
        $tier = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$tier) {
            $result['message'] = 'Project not found.';
            return $result;
        }

        $config = lm_github_tier_config($tier);

        if ($config['owner'] === '' || $config['repo'] === '') {
            $result['message'] = 'No GitHub repository is configured for this project.';
            return $result;
        }

        if (!lm_zip_available()) {
            $result['message'] = 'ZIP support is unavailable: enable the PHP zlib extension.';
            return $result;
        }

        lm_github_pull_stage($options, 'starting', 6, 'Reading the repository…');

        $info = lm_github_repo_info($config['owner'], $config['repo'], $config['token']);
        if (!$info['ok']) {
            $result['message'] = $info['error'];
            return $result;
        }

        $branch = $config['branch'] !== '' ? $config['branch'] : (string) ($info['data']['default_branch'] ?? 'main');
        $ref = trim((string) ($options['ref'] ?? '')) !== '' ? trim((string) $options['ref']) : $branch;

        $check = lm_github_branch_check($config['owner'], $config['repo'], $ref, $config['token']);
        if (!$check['ok']) {
            // Never fall back to another branch silently: pulling the default
            // branch when the operator pointed at a feature branch would
            // publish code nobody asked for. Report it and stop.
            $result['message'] = $check['error'];
            $result['error_code'] = !empty($check['missing']) ? 'branch_missing' : 'ref_error';
            $result['branches'] = $check['branches'];
            $result['suggested_branch'] = $check['suggested'];
            return $result;
        }

        $head = array('ok' => true, 'commit' => $check['head']);

        $headSha = $head['commit']['sha'];
        $force = !empty($options['force']);

        /* Which folders/files does the admin want in the package?
         *   paths       → explicit list from the tree picker (may be empty = whole repo)
         *   includes    → explicit list passed by another caller
         *   (nothing)   → the saved selection for this project                       */
        $requestedPaths = null;
        if (isset($options['paths'])) {
            $requestedPaths = is_array($options['paths']) ? $options['paths'] : preg_split('/[\r\n,]+/', (string) $options['paths']);
        } elseif (array_key_exists('includes', $options)) {
            $requestedPaths = is_array($options['includes']) ? $options['includes'] : array($options['includes']);
        } else {
            $requestedPaths = $config['includes'];
        }

        $selectors = array();
        foreach ((array) $requestedPaths as $path) {
            $clean = lm_zip_clean_name($path);
            if ($clean !== '' && strpos($clean, '..') === false) {
                $selectors[$clean] = true;
            }
        }
        $selectors = array_keys($selectors);
        sort($selectors);

        $selectionSignature = empty($selectors) ? '' : json_encode($selectors, JSON_UNESCAPED_SLASHES);
        $lastSignature = lm_github_signature((string) ($tier['github_pulled_includes'] ?? ''));

        // Enforce strict folder isolation when multiple projects share one monorepo.
        $monorepoViolation = lm_github_monorepo_scope_violation($pdo, $tier, $selectors);
        if ($monorepoViolation !== '') {
            $result['message'] = 'Refused to pull: ' . $monorepoViolation;
            return $result;
        }

        // Same commit AND same file selection → nothing to do. A different
        // selection must still re-publish the package.
        if (!$force && $config['last_sha'] !== '' && $config['last_sha'] === $headSha && $lastSignature === $selectionSignature) {
            $result['ok'] = true;
            $result['status'] = 'up_to_date';
            $result['message'] = 'Already up to date — no new commits on ' . $branch . ' since the last pull.';
            $result['commit'] = $head['commit']['short'];
            $result['commit_title'] = $head['commit']['title'];
            lm_github_pull_stage($options, 'done', 100, 'Already up to date.');
            return $result;
        }

        $compareRef = $headSha !== '' ? $headSha : $ref;
        $changes = lm_github_collect_changes(
            $config['owner'],
            $config['repo'],
            $config['last_sha'],
            $compareRef,
            $selectors,
            $config['token']
        );
        $commits = $changes['commits'];
        $files = $changes['files'];

        // In a shared monorepo, commits to sibling folders (e.g. LM/ or PAYHUB/)
        // advance the branch HEAD without changing any file in this project's
        // selected folder(s). Do NOT publish a phantom release or bump the
        // version unless $force was explicitly requested or the selection changed.
        if (
            !$force
            && !empty($selectors)
            && $config['last_sha'] !== ''
            && $lastSignature === $selectionSignature
            && !empty($changes['compared'])
            && empty($files)
            && empty($commits)
        ) {
            try {
                $pdo->prepare(
                    "UPDATE script_tiers
                     SET github_last_sha = ?, github_last_pull_at = NOW()
                     WHERE id = ?"
                )->execute(array($headSha, (int) $tier['id']));
            } catch (Throwable $e) {
                lm_log('github', 'Could not advance monorepo SHA checkpoint — ' . $e->getMessage());
            }

            $scopeLabel = implode(', ', array_slice($selectors, 0, 3)) . (count($selectors) > 3 ? '…' : '');
            $result['ok'] = true;
            $result['status'] = 'up_to_date';
            $result['message'] = 'No changes in ' . $scopeLabel . ' — recent commits on ' . $branch . ' only touched other projects in this repository.';
            $result['commit'] = $head['commit']['short'];
            $result['commit_title'] = $head['commit']['title'];
            lm_github_pull_stage($options, 'done', 100, 'No changes in this project\'s folder.');
            return $result;
        }

        $latestLocal = lm_latest_update_for_tier($pdo, (int) $tier['id'], false);
        $result['previous_version'] = $latestLocal ? $latestLocal['version_number'] : '';

        // Version
        $requestedVersion = lm_version_clean((string) ($options['version'] ?? ''));
        if ($requestedVersion !== '') {
            $version = $requestedVersion;
        } elseif ($config['version_source'] === 'git_tag') {
            $tag = lm_github_latest_tag($config['owner'], $config['repo'], $config['token']);
            $tagVersion = lm_version_clean($tag);
            $version = $tagVersion !== '' ? $tagVersion : lm_next_version($pdo, (int) $tier['id'], $config['increment']);
            if ($latestLocal && lm_version_compare($version, $latestLocal['version_number']) <= 0) {
                $version = lm_bump_version($latestLocal['version_number'], $config['increment']);
            }
        } else {
            $increment = in_array(($options['increment'] ?? ''), array('major', 'minor', 'patch'), true)
                ? $options['increment']
                : $config['increment'];
            $version = lm_next_version($pdo, (int) $tier['id'], $increment);
        }

        // Changelog (admin can override the generated one)
        $format = (($options['changelog_format'] ?? $config['changelog_format']) === 'text') ? 'text' : 'html';
        $changelog = trim((string) ($options['changelog'] ?? ''));
        if ($changelog === '') {
            $changelog = lm_github_build_changelog($commits, $files, $format, $config['changelog_mode']);
        }
        if ($format === 'text') {
            $changelogText = $changelog;
            $changelogHtml = lm_changelog_from_text($changelog);
        } else {
            $changelogText = lm_github_build_changelog($commits, $files, 'text', $config['changelog_mode']);
            $changelogHtml = lm_safe_changelog_html($changelog);
        }

        /* -----------------------------------------------------------------
         * Folder / file selection
         * -----------------------------------------------------------------
         * The admin can tick any folders or files in the repository (a monorepo
         * can hold many projects). The selection is expanded against the live
         * tree so the package contains exactly those files, re-rooted so the
         * chosen folder's contents sit at the ZIP root.
         */
        $filesToPackage = array();
        $packageRoot = '';

        if (!empty($selectors)) {
            $tree = lm_github_tree($config['owner'], $config['repo'], $headSha, $config['token']);

            if (!$tree['ok']) {
                /*
                 * A pull is where an exhausted quota hurts most: the branch was
                 * read a moment ago and the package could not be described. Say
                 * what fixes it and what was NOT done, so nobody waits for a
                 * release that was never published.
                 */
                $result['rate_limited'] = !empty($tree['rate_limited']);
                $result['message'] = $result['rate_limited']
                    ? 'GitHub stopped the pull before it packaged anything: the API quota for this server is used up. '
                        . 'Nothing was published and no version was created. '
                        . $tree['error']
                    : 'Could not read the repository file list: ' . $tree['error'];
                return $result;
            }

            $projectRoot = isset($options['root']) && trim((string) $options['root']) !== ''
                ? trim((string) $options['root'])
                : $config['subdir'];

            $selection = lm_github_expand_selection($tree['files'], $selectors, $projectRoot);

            if (!$selection['ok']) {
                $result['message'] = $selection['error'];
                return $result;
            }

            if (!empty($selection['missing'])) {
                $result['message'] = 'These paths no longer exist in the branch: ' . implode(', ', array_slice($selection['missing'], 0, 5));
                return $result;
            }

            $filesToPackage = $selection['files'];
            $packageRoot = $selection['root'];

            // Never include per-installation runtime/license/cache/config files in an update zip.
            $filesToPackage = array_values(array_filter($filesToPackage, function ($pkgFile) use ($packageRoot) {
                $rel = ltrim(str_replace('\\', '/', (string) $pkgFile), '/');
                if ($packageRoot !== '' && strpos($rel, $packageRoot . '/') === 0) {
                    $rel = substr($rel, strlen($packageRoot) + 1);
                }
                $relLower = strtolower($rel);
                $exact = array(
                    'func/db-json.php',
                    'func/bc-activation.php',
                    'func/levelup.php',
                    'func/.license.lock',
                    'installed.lock',
                );
                if (in_array($relLower, $exact, true)) {
                    return false;
                }
                foreach (array('func/cache/', 'backups/', 'tmp_update/') as $prefix) {
                    if ($relLower === rtrim($prefix, '/') || strpos($relLower, $prefix) === 0) {
                        return false;
                    }
                }
                return true;
            }));

            if (empty($filesToPackage)) {
                $result['message'] = 'The selected folders contain no files.';
                return $result;
            }

            // Never publish the other edition's package under this project's
            // name: a SAAS install applies whatever this tier serves.
            $packageFiles = array();
            foreach ($filesToPackage as $pkgFile) {
                $rel = (string) $pkgFile;
                if ($packageRoot !== '' && strpos($rel, $packageRoot . '/') === 0) {
                    $rel = substr($rel, strlen($packageRoot) + 1);
                }
                $packageFiles[] = $rel;
            }
            $editionViolation = lm_github_edition_violation($tier['tier_code'] ?? '', $packageFiles, $filesToPackage);
            if ($editionViolation !== '') {
                $result['message'] = 'Refused to publish a cross-edition package: ' . $editionViolation
                    . '. Fix this project\'s folder selection (Projects > GitHub) so it contains only its own edition, then pull again.';
                return $result;
            }
        } elseif (!empty($tier['tier_code'])) {
            $treeCheck = lm_github_tree($config['owner'], $config['repo'], $headSha, $config['token']);
            if ($treeCheck['ok']) {
                $repoPaths = array();
                foreach ((array) $treeCheck['files'] as $blobItem) {
                    if (!empty($blobItem['path'])) {
                        $repoPaths[] = (string) $blobItem['path'];
                    }
                }
                $editionViolation = lm_github_edition_violation($tier['tier_code'], $repoPaths, $repoPaths);
                if ($editionViolation !== '') {
                    $result['message'] = 'Refused to publish an unscoped monorepo package: ' . $editionViolation
                        . '. Select this project\'s folder (for example VTU/DGV7.0-SAAS or VTU/DGV7.0-NON-SAAS) before pulling.';
                    return $result;
                }
            }
        }

        $tierDir = lm_tier_storage_dir($tier, true);
        $workDir = lm_storage_dir() . DIRECTORY_SEPARATOR . 'tmp';
        lm_ensure_dir($workDir, 0700);

        // Cache key is the repository + commit, not the project: two projects
        // that pull the same repo at the same commit share one download.
        $repoKey = substr(sha1($config['owner'] . '/' . $config['repo']), 0, 12);
        $downloadPath = $workDir . DIRECTORY_SEPARATOR . 'gh_' . $repoKey . '_' . $headSha . '.zip';
        $normalizedPath = $workDir . DIRECTORY_SEPARATOR . 'gh_' . $repoKey . '_' . $headSha . '_normalized.zip';

        // Do not let abandoned archives (a pull that died) pile up forever.
        foreach (glob($workDir . DIRECTORY_SEPARATOR . 'gh_*.zip') ?: array() as $stale) {
            if (is_file($stale) && filemtime($stale) < time() - 172800) {
                @unlink($stale);
            }
        }

        $timings = array('download' => 0, 'package' => 0, 'publish' => 0);
        $timed = microtime(true);

        // Reuse the archive from a previous attempt at this commit (a failed
        // publish, a retry, a second selection): the download is the slowest
        // part of a pull and GitHub archives are immutable per commit.
        $download = array('ok' => false, 'error' => '', 'bytes' => 0, 'cached' => false);
        if (is_file($downloadPath) && filesize($downloadPath) > 0) {
            $cachedEntries = lm_zip_entries($downloadPath);
            if (is_array($cachedEntries) && count($cachedEntries) > 0) {
                $download = array(
                    'ok' => true,
                    'error' => '',
                    'bytes' => (int) filesize($downloadPath),
                    'cached' => true,
                );
            }
        }

        lm_github_pull_cancelled($options);

        if (!$download['ok']) {
            lm_github_pull_stage($options, 'downloading', 18, 'Downloading the archive from GitHub…');

            $lastTick = 0;
            $download = lm_github_download_zipball(
                $config['owner'],
                $config['repo'],
                $headSha,
                $config['token'],
                $downloadPath,
                function ($now, $total) use ($options, &$lastTick) {
                    // One progress write every 5 s keeps the job's heartbeat
                    // fresh without hammering the database. Skip the first
                    // call: cURL fires it before a byte has arrived.
                    if ($now < 65536 || time() - $lastTick < 5) {
                        return;
                    }
                    $lastTick = time();

                    $progress = 18;
                    if ($total > 0) {
                        $progress = 18 + (int) floor(32 * min(1, $now / max(1, $total)));
                    }

                    lm_github_pull_stage($options, 'downloading', $progress, 'Downloading ' . lm_format_bytes((int) $now) . '…');
                }
            );
            if (!$download['ok']) {
                $result['message'] = $download['error'];
                return $result;
            }
        }
        $result['download_cached'] = !empty($download['cached']);
        $timings['download'] = round(microtime(true) - $timed, 2);
        lm_github_pull_stage($options, 'packaging', 55, 'Packaging ' . lm_format_bytes((int) $download['bytes']) . '…');

        $targetFile = $tierDir . DIRECTORY_SEPARATOR . 'update_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $version) . '.zip';

        $manifest = array(
            'version' => $version,
            'tier' => strtoupper((string) $tier['tier_code']),
            'edition' => strtoupper((string) $tier['tier_code']),
            'project' => (string) $tier['tier_name'],
            'source' => 'github',
            'repository' => $config['owner'] . '/' . $config['repo'],
            'branch' => $branch,
            'commit' => $headSha,
            'released_at' => gmdate('c'),
            'changelog' => $changelogText !== '' ? $changelogText : lm_changelog_strip($changelogHtml),
            'files_to_delete' => array(),
            'database_queries' => array(),
        );

        // One pass: strip the wrapper, keep the selection, re-root and write
        // manifest.json while the archive is copied. The old flow copied the
        // whole archive twice (rewrite, then inject the manifest).
        $timed = microtime(true);
        // The package ceiling follows the setting (default 128 MB) instead of a
        // hard-coded 500 MB, so raising "Maximum package size" really raises it.
        $maxPackageBytes = max(1, (int) (lm_settings()['max_update_size_mb'] ?? 128)) * 1024 * 1024;
        $rewrite = lm_zip_rewrite($downloadPath, $normalizedPath, true, '', 25000, $maxPackageBytes, array(
            'files' => $filesToPackage,
            'root' => $packageRoot,
            'manifest' => $manifest,
            // Re-packing a big archive is the second-longest step: let a Stop
            // press land in the middle of it instead of after it, and turn the
            // same ticks into real progress. "Packaging 1,400 of 2,482 files"
            // is the difference between a stuck bar and a slow one.
            'cancel' => function ($done = 0, $total = 0) use ($options) {
                lm_github_pull_cancelled($options);
                if ($total > 0) {
                    $pct = 55 + (int) floor(23 * min(1, $done / max(1, $total)));
                    lm_github_pull_stage($options, 'packaging', $pct,
                        'Packaging ' . (int) $done . ' of ' . (int) $total . ' files…');
                }
            },
        ));

        if (!$rewrite['ok']) {
            // Keep the download: a retry then skips the slow part.
            $result['message'] = $rewrite['error'];
            @unlink($normalizedPath);
            return $result;
        }
        @unlink($downloadPath);
        $timings['package'] = round(microtime(true) - $timed, 2);

        $timed = microtime(true);
        // Robust move with a real diagnosis on failure (permissions vs disk
        // space vs cross-device) instead of the old bare "(check permissions)"
        // for every cause. Staging preserves the previous release on failure.
        $moved = lm_store_package_file($normalizedPath, $tierDir, $targetFile);
        if (!$moved['ok']) {
            $result['message'] = $moved['error'];
            @unlink($normalizedPath);
            return $result;
        }

        // Last checkpoint before the point of no return: after this the release
        // exists, and undoing it would mean deleting a published version.
        lm_github_pull_cancelled($options);
        lm_github_pull_stage($options, 'publishing', 80, 'Publishing v' . $version . '…');

        $publish = lm_publish_update($pdo, $tier, $version, $targetFile, $changelogHtml, array(
            'source' => 'github',
            'commit_sha' => $headSha,
            'changelog_format' => $format,
            'changelog_text' => $changelogText,
            'notify' => array_key_exists('notify', $options) ? (bool) $options['notify'] : true,
        ));

        if (!$publish['ok']) {
            @unlink($targetFile);
            $result['message'] = $publish['error'];
            return $result;
        }

        // Remember the pulled commit, the selection (so auto-pull repeats it)
        // and the audit trail.
        try {
            $storedIncludes = null;
            if (!empty($selectors)) {
                $storedIncludes = json_encode(array_values($selectors), JSON_UNESCAPED_SLASHES);
            }

            /*
             * The branch just moved: every cached read is now describing the
             * commit before this one. Drop them, so the console's next preview
             * reflects the release that was just published instead of the state
             * it cached while the pull was running.
             */
            if (function_exists('lm_github_cache_forget')) {
                lm_github_cache_forget();
            }

            $pdo->prepare(
                "UPDATE script_tiers
                 SET github_last_sha = ?, github_last_pull_at = NOW(),
                     github_includes = ?,
                     github_pulled_includes = ?
                 WHERE id = ?"
            )->execute(array(
                $headSha,
                $selectionSignature !== '' ? $selectionSignature : null,
                $selectionSignature !== '' ? $selectionSignature : null,
                (int) $tier['id'],
            ));

            $pdo->prepare(
                "INSERT INTO github_pulls
                    (tier_id, update_id, repository, branch, commit_sha, previous_sha, previous_version, version_number,
                     commits_count, files_count, bytes, status, message, pulled_by, created_at,
                     package_root, files_packaged)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'success', ?, ?, NOW(), ?, ?)"
            )->execute(array(
                (int) $tier['id'],
                (int) $publish['id'],
                $config['owner'] . '/' . $config['repo'],
                $branch,
                $headSha,
                $config['last_sha'] !== '' ? $config['last_sha'] : null,
                $result['previous_version'] !== '' ? $result['previous_version'] : null,
                $version,
                count($commits),
                (int) $rewrite['files'] > 0 ? (int) $rewrite['files'] : count($files),
                (int) $download['bytes'],
                'Pulled via ' . (!empty($options['actor']) ? (string) $options['actor'] : 'admin'),
                !empty($options['actor']) ? (string) $options['actor'] : ($_SESSION['admin_username'] ?? 'admin'),
                $rewrite['root'] !== '' ? $rewrite['root'] : null,
                (int) $rewrite['files'],
            ));
            $result['pull_id'] = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            lm_log('github', 'Could not record pull audit: ' . $e->getMessage());
        }

        $result['ok'] = true;
        $result['status'] = 'published';
        $result['message'] = 'Pulled ' . $config['owner'] . '/' . $config['repo'] . ' → v' . $version . ' published.';
        $result['version'] = $version;
        $result['update_id'] = (int) $publish['id'];
        $result['commits'] = count($commits);
        $result['files_changed'] = count($files);
        $result['bytes'] = (int) $download['bytes'];
        $result['zip_path'] = $targetFile;
        $result['cpanel_dir'] = $tierDir;
        $result['commit'] = $head['commit']['short'];
        $result['commit_title'] = $head['commit']['title'];
        $result['notifications'] = $publish['notification_queue'] ?? array();
        // The previous release, already deleted (or not — then this says why).
        $result['retention'] = $publish['retention'] ?? array();
        if (!empty($publish['retention_warning'])) {
            $result['retention_warning'] = (string) $publish['retention_warning'];
            // Appended to the message so it reaches the toast, the pull history
            // and the admin e-mail — all three read `message`.
            $result['message'] .= ' ' . $result['retention_warning'];
        }
        $result['changelog'] = $changelogHtml;
        $result['package_root'] = $rewrite['root'];
        $result['files_selected'] = (int) $rewrite['files'];
        $result['files_to_package'] = count($filesToPackage);

        $timings['publish'] = round(microtime(true) - $timed, 2);
        $timings['total'] = round(microtime(true) - $pullStartedAt, 2);
        $result['timings'] = $timings;
        $result['seconds'] = $timings['total'];
        $result['message'] .= ' ' . $timings['total'] . ' s'
            . ' (download ' . $timings['download'] . ' s, package ' . $timings['package'] . ' s).';

        lm_log('github', 'Pulled ' . $config['owner'] . '/' . $config['repo'] . '@' . $headSha . ' → v' . $version
            . ' (' . $result['bytes'] . ' bytes, ' . $timings['total'] . ' s: download ' . $timings['download']
            . ' s, package ' . $timings['package'] . ' s)');

        return $result;
    }
}

if (!function_exists('lm_safe_changelog_html')) {
    /**
     * Sanitiser shared by the GitHub + notification paths (avoids a hard
     * dependency on notifications.php from the admin AJAX endpoint).
     *
     * @param string $html
     * @return string
     */
    function lm_safe_changelog_html($html)
    {
        $html = (string) $html;
        $html = preg_replace('#<\s*(script|style|iframe|object|embed|form|input|button|link|meta)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $html);
        $html = preg_replace('#<\s*(script|style|iframe|object|embed|form|input|button|link|meta)\b[^>]*/?\s*>#is', '', $html);
        $html = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = preg_replace('/javascript\s*:/i', '', $html);
        return trim($html);
    }
}

if (!function_exists('lm_changelog_strip')) {
    /**
     * @param string $html
     * @return string
     */
    function lm_changelog_strip($html)
    {
        $text = preg_replace('#<\s*li[^>]*>#i', "- ", (string) $html);
        $text = preg_replace('#<\s*br\s*/?\s*>#i', "\n", $text);
        $text = preg_replace('#<\s*/\s*(p|li|div|h[1-6]|ul|ol)\s*>#i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }
}
