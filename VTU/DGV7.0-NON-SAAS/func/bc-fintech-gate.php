<?php
require_once __DIR__.'/bc-compliance-policy.php';
require_once __DIR__.'/bc-app-request-compat.php';
/**
 * DGV7 phase 1B enforcement gate.
 *
 * This is the only place where the pure policy primitives in bc-fintech-policy.php are turned
 * into route decisions. Keeping DB reads here (instead of in the policy file) is deliberate:
 * the policy remains side-effect free and unit-testable without a database.
 *
 * The three rules implemented here:
 *   1. Mobile apps: personal accounts only. Business accounts get HTTP 403 with
 *      "Business accounts are accessible via web only" on app login, token issue and token use.
 *   2. Personal website login: optional (default) permits website and app choice. Only an
 *      explicit app_only preference enforces the valid Android destination. Missing/invalid
 *      destinations in app_only mode block with a configuration error.
 *   3. Business website login: always the website, never a mobile redirect.
 *
 * Nothing in this file runs unless a caller includes it explicitly; it does not hijack
 * requests on its own.
 */

if (!function_exists('bc_fintech_gate_boot')) {
    /**
     * Loads the schema, token and policy helpers once. Returns false when the schema cannot be
     * confirmed, which every caller must treat as a hard failure (fail closed).
     */
    function bc_fintech_gate_boot() {
        static $booted = null;
        if ($booted !== null) return $booted;

        $dir = __DIR__;
        require_once $dir . '/bc-fintech-policy.php';
        require_once $dir . '/bc-fintech-schema.php';
        require_once $dir . '/bc-app-token.php';
        require_once $dir . '/bc-app-request-compat.php';

        $booted = bc_fintech_schema_ready();
        if (!$booted) {
            error_log('[DGV-FINTECH] Schema not ready; access gates are failing closed.');
        }
        return $booted;
    }
}

if (!function_exists('bc_fintech_tenant_android_app_url')) {
    /**
     * Reads the tenant's configured Android destination.
     *
     * Returns:
     *   ['state' => 'unset'|'valid'|'invalid', 'url' => string, 'raw' => string]
     *
     * 'invalid' means non-empty but rejected by bc_fintech_android_app_url_valid(). Callers
     * must block in explicit app_only mode. Optional mode retains website access independently
     * of download-link validity. Database/read failures are unavailable, not optional consent.
     */
    function bc_fintech_tenant_android_app_url($vendor_id) {
        global $connection_server;
        $vendor_id = (int)$vendor_id;
        $result = ['state' => 'unset', 'url' => '', 'raw' => '', 'web_access' => 'optional'];
        if ($vendor_id <= 0 || !($connection_server instanceof mysqli)) return $result;

        try {
            $q = mysqli_query($connection_server, "SELECT android_app_url,personal_web_access FROM sas_site_details WHERE vendor_id='$vendor_id' LIMIT 1");
        } catch (Throwable $e) { $result['state']='unavailable'; $result['web_access']=null; return $result; }
        if (!$q) { $result['state']='unavailable'; $result['web_access']=null; return $result; }
        if (mysqli_num_rows($q) !== 1) return $result;

        $row = mysqli_fetch_assoc($q);
        $result['web_access'] = $row['personal_web_access'] ?? 'optional';
        if (!in_array($result['web_access'], ['optional','app_only'], true)) { $result['state']='unavailable'; return $result; }
        $raw = (string)($row['android_app_url'] ?? '');
        $result['raw'] = $raw;

        if (trim($raw) === '') return $result;
        if (!bc_fintech_android_app_url_valid($raw)) {
            $result['state'] = 'invalid';
            return $result;
        }
        $result['state'] = 'valid';
        $result['url'] = trim($raw);
        return $result;
    }
}

if (!function_exists('bc_fintech_app_access')) {
    /**
     * Decides whether an authenticated account may use a first-party mobile app.
     *
     * Returns ['allowed' => bool, 'http' => int, 'code' => string, 'message' => string].
     * Callers return this to the client verbatim; the message is intentionally identical for
     * every refusal so the reason is not an account-enumeration oracle beyond the rule itself.
     */
    function bc_fintech_app_access($user) {
        if (!bc_fintech_gate_boot()) {
            return [
                'allowed' => false,
                'http'    => 503,
                'code'    => 'ACCOUNT_POLICY_UNAVAILABLE',
                'message' => 'Unable to verify account policy. Please try again later.',
            ];
        }
        if (function_exists('bc_enrollment_reason')) {
            $reason = bc_enrollment_reason($user, 'user');
            if ($reason !== '') return ['allowed'=>false,'http'=>403,'code'=>$reason,'message'=>'Complete required password/authenticator setup on the website before continuing.','setup_url'=>'/web/SecuritySetup.php'];
        }
        if (bc_fintech_mobile_app_allowed($user)) {
            return ['allowed' => true, 'http' => 200, 'code' => 'OK', 'message' => ''];
        }
        // Distinguish "this is a Business account" from "we cannot tell". Both are refused,
        // but only a real Business account gets the user-facing explanation.
        if (bc_fintech_account_type($user) === 'business') {
            return [
                'allowed' => false,
                'http'    => 403,
                'code'    => 'BUSINESS_WEB_ONLY',
                'message' => 'Business accounts are accessible via web only',
            ];
        }
        return [
            'allowed' => false,
            'http'    => 403,
            'code'    => 'ACCOUNT_NOT_ELIGIBLE_FOR_APP',
            'message' => 'This account cannot use the mobile app. Please contact support.',
        ];
    }
}

if (!function_exists('bc_fintech_web_login_destination')) {
    /**
     * Resolves what a completed website login should do.
     *
     * Returns one of:
     *   ['action' => 'dashboard']                         — proceed to the site
     *   ['action' => 'redirect',  'location' => <url>]    — send the browser to the app
     *   ['action' => 'misconfigured', 'message' => ...]   — block, do NOT open the dashboard
     *
     * Only ever called after the session has been established and OTP (if required) passed.
     */
    function bc_fintech_web_login_destination($user, $vendor_id) {
        if (!bc_fintech_gate_boot()) {
            return [
                'action'  => 'misconfigured',
                'message' => 'Unable to verify account access policy. Please try again later.',
            ];
        }

        if (function_exists('bc_enrollment_reason') && bc_enrollment_reason($user, 'user') !== '') return ['action'=>'redirect','location'=>'/web/SecuritySetup.php'];
        $type = bc_fintech_account_type($user);
        if ($type === 'business') {
            // Business is web-only: never redirected, even if an app URL is configured.
            return ['action' => 'dashboard'];
        }
        if ($type !== 'personal') {
            // Unknown tier: do not guess. The website is the safer surface, and the
            // account-level migration is what resolves this state.
            return ['action' => 'dashboard'];
        }

        $config = bc_fintech_tenant_android_app_url($vendor_id);
        if ($config['web_access'] === 'optional') return ['action'=>'dashboard'];
        if ($config['state'] !== 'valid') {
            return [
                'action'  => 'misconfigured',
                'message' => 'Mobile app access is not configured correctly for this website. Please contact support.',
            ];
        }
        if ($config['state'] === 'valid') {
            $target = bc_fintech_web_redirect_target($user, $config['url']);
            if ($target !== null) return ['action' => 'redirect', 'location' => $target];
        }
        return ['action' => 'dashboard'];
    }
}

if (!function_exists('bc_fintech_send_app_denial')) {
    /** Emits the JSON refusal for a mobile endpoint and exits. Never leaks a partial payload. */
    function bc_fintech_send_app_denial(array $decision) {
        if (!headers_sent()) {
            http_response_code((int)($decision['http'] ?? 403));
            header('Content-Type: application/json');
        }
        echo json_encode([
            'status'  => 'error',
            'code'    => $decision['code'] ?? 'ACCOUNT_NOT_ELIGIBLE_FOR_APP',
            'message' => $decision['message'] ?? 'This account cannot use the mobile app.',
        ]);
        exit;
    }
}

if (!function_exists('bc_fintech_app_compliance_guard')) {
    function bc_fintech_app_compliance_guard($user) {
        if (function_exists('bc_kyc_app_confinement_required') && bc_kyc_app_confinement_required($user)
            && !bc_kyc_app_route_allowed((string)($_SERVER['SCRIPT_NAME']??''))) {
            bc_fintech_send_app_denial(['http'=>403,'code'=>'KYC_REQUIRED','message'=>'Complete or renew identity verification (KYC). Access returns after approval.']);
        }
    }
}

if (!function_exists('bc_fintech_require_app_account')) {
    /**
     * Authenticates a first-party app request using a bearer app token.
     *
     * This is the migration target for the endpoints that currently authenticate with
     * sas_users.api_key. It intentionally does NOT accept api_key: the whole point is that a
     * merchant key must not double as an app session.
     *
     * Exits with a JSON error on failure, so it must be called before any output.
     */
    function bc_fintech_require_app_account($vendor_id, $input = null) {
        $token = bc_app_token_from_request($input);
        if ($token === '' && function_exists('bc_app_normalized_token_from_legacy_body')) {
            $token = bc_app_normalized_token_from_legacy_body($input);
        }
        if ($token === '') {
            bc_fintech_send_app_denial([
                'http' => 401, 'code' => 'APP_TOKEN_REQUIRED',
                'message' => 'An app session is required. Please sign in again.',
            ]);
        }
        $user = bc_app_session_user($token, $vendor_id);
        if (!$user) {
            bc_fintech_send_app_denial([
                'http' => 401, 'code' => 'APP_SESSION_INVALID',
                'message' => 'Your app session has expired. Please sign in again.',
            ]);
        }
        $decision = bc_fintech_app_access($user);
        if (!$decision['allowed']) bc_fintech_send_app_denial($decision);
        bc_fintech_app_compliance_guard($user);
        return $user;
    }
}

if (!function_exists('bc_fintech_service_controls')) {
    /**
     * Collects the trusted control inputs for bc_fintech_new_service_allowed().
     *
     * SAAS: the global platform ceiling and marketplace entitlement are real rows.
     * NON-SAAS: platform and entitlement resolve to true (single owner), while the owner's
     * service switches and provider readiness still apply.
     */
    function bc_fintech_service_controls($service, $vendor_id, $edition = 'saas') {
        global $connection_server;
        $service = strtolower(trim((string)$service));
        $vendor_id = (int)$vendor_id;
        $controls = [
            'platform_enabled' => true,
            'vendor_enabled'   => false,
            'module_available' => true,
            'provider_ready'   => false,
            'personal_enabled' => false,
            'business_enabled' => false,
        ];
        if ($service === '' || $vendor_id <= 0 || !($connection_server instanceof mysqli)) return $controls;

        if ($edition === 'saas') {
            $gq = mysqli_query($connection_server, "SELECT status FROM sas_global_service_control WHERE service_name='" . mysqli_real_escape_string($connection_server, $service) . "' LIMIT 1");
            // Missing global row = platform has not enabled the module. Fail closed.
            $controls['platform_enabled'] = (bool)($gq && mysqli_num_rows($gq) === 1 && (int)mysqli_fetch_assoc($gq)['status'] === 1);
        }

        $sq = mysqli_query($connection_server, "SELECT status, personal_enabled, business_enabled, provider_ready
            FROM sas_service_control WHERE vendor_id='$vendor_id' AND service_name='" . mysqli_real_escape_string($connection_server, $service) . "' LIMIT 1");
        if ($sq && mysqli_num_rows($sq) === 1) {
            $row = mysqli_fetch_assoc($sq);
            $controls['vendor_enabled']   = bc_fintech_enabled_flag($row['status'] ?? null);
            $controls['personal_enabled'] = bc_fintech_enabled_flag($row['personal_enabled'] ?? null);
            $controls['business_enabled'] = bc_fintech_enabled_flag($row['business_enabled'] ?? null);
            $controls['provider_ready']   = bc_fintech_enabled_flag($row['provider_ready'] ?? null);
        }
        return $controls;
    }
}

if (!function_exists('bc_fintech_new_service_gate')) {
    /**
     * Authoritative check for a NEW (fintech) service on a route.
     * Returns true only when the account is eligible AND every control is satisfied.
     */
    function bc_fintech_new_service_gate($user, $service, $vendor_id, $edition = 'saas') {
        if (!bc_fintech_gate_boot()) return false;
        $controls = bc_fintech_service_controls($service, $vendor_id, $edition);
        return bc_fintech_new_service_allowed($user, $service, $controls);
    }
}

if (!function_exists('bc_fintech_web_login_flow')) {
    /**
     * Applies the post-login routing decision for an ALREADY AUTHENTICATED website session.
     *
     * Must only be called after the session exists and any login OTP has passed. It either:
     *   - returns (caller continues to the dashboard), or
     *   - sends the browser to the configured Android URL / a download screen, or
     *   - refuses with a configuration error page (never opens the dashboard).
     *
     * The redirect target is rendered by bc_fintech_app_landing(), which escapes it and only
     * accepts the same validated URL forms the policy accepts.
     */
    function bc_fintech_web_login_flow($user, $vendor_id) {
        $destination = bc_fintech_web_login_destination($user, $vendor_id);

        if ($destination['action'] === 'dashboard') return;

        if ($destination['action'] === 'redirect') {
            if ($destination['location'] === '/web/SecuritySetup.php') { header('Location: /web/SecuritySetup.php'); exit; }
            bc_fintech_app_landing($destination['location'], $vendor_id, $user);
            exit;
        }

        // Misconfiguration: refuse the dashboard. An invalid saved setting must never be
        // treated as "no redirect configured".
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/html; charset=UTF-8');
        }
        $message = htmlspecialchars($destination['message'] ?? 'Account access is not configured correctly.', ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>Account Access Unavailable</title></head>'
           . '<body style="font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#0b0f19;color:#f3f4f6;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;">'
           . '<main style="max-width:520px;background:#111827;border:1px solid #374151;border-radius:14px;padding:32px;text-align:center;">'
           . '<h1 style="font-size:1.25rem;margin:0 0 12px;">Account Access Unavailable</h1>'
           . '<p style="color:#9ca3af;line-height:1.6;margin:0 0 20px;">' . $message . '</p>'
           . '<a href="/logout.php" style="color:#93c5fd;text-decoration:underline;">Sign out</a>'
           . '</main></body></html>';
        exit;
    }
}

if (!function_exists('bc_fintech_app_landing')) {
    /**
     * Renders the post-login app screen for a personal account.
     *
     * This is deliberately NOT an automatic meta-refresh off-site: the URL is shown as a
     * button plus a short explanation, so the user always understands where they are going
     * and a wrong configuration cannot silently bounce traffic to a third party.
     */
    function bc_fintech_app_landing($url, $vendor_id, $user = null) {
        $safe_url = htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8');
        // Same-origin APK paths download; external Play Store/HTTP(S) URLs open directly.
        $is_external = (bool)preg_match('#^https?://#i', (string)$url);
        $parsed_url = parse_url((string)$url);
        $is_play = $is_external
            && is_array($parsed_url)
            && strtolower((string)($parsed_url['host'] ?? '')) === 'play.google.com'
            && (string)($parsed_url['path'] ?? '') === '/store/apps/details';
        $rel = $is_external ? 'noopener noreferrer' : '';
        $btn_eyebrow = $is_play ? 'GET IT ON' : ($is_external ? 'ANDROID MOBILE APP' : 'ANDROID APK DOWNLOAD');
        $btn_title = $is_play ? 'Google Play' : ($is_external ? 'Continue to Android App' : 'Download Android App');
        $aria_label = $is_play ? 'Get the Android app on Google Play' : $btn_title;
        $first_name = htmlspecialchars(ucwords((string)($user['firstname'] ?? '')), ENT_QUOTES, 'UTF-8');

        $android_svg = '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
            . '<path d="M6.8 6.4L5.2 3.8a.6.6 0 0 1 1-.6l1.7 2.7a8.2 8.2 0 0 1 8.2 0l1.7-2.7a.6.6 0 1 1 1 .6l-1.6 2.6A7.3 7.3 0 0 1 19.8 12H4.2a7.3 7.3 0 0 1 2.6-5.6ZM9 9.7a.9.9 0 1 0 0-1.8.9.9 0 0 0 0 1.8Zm6 0a.9.9 0 1 0 0-1.8.9.9 0 0 0 0 1.8Z" fill="#3DDC84"/>'
            . '<path d="M4.2 13h15.6v5.2a1.8 1.8 0 0 1-1.8 1.8h-1v2.2a1.3 1.3 0 0 1-2.6 0V20H9.6v2.2a1.3 1.3 0 0 1-2.6 0V20H6a1.8 1.8 0 0 1-1.8-1.8V13ZM1.5 13.3A1.3 1.3 0 0 1 2.8 12c.7 0 1.3.6 1.3 1.3v4.4a1.3 1.3 0 0 1-2.6 0v-4.4Zm18.4 0a1.3 1.3 0 0 1 2.6 0v4.4a1.3 1.3 0 0 1-2.6 0v-4.4Z" fill="#3DDC84"/>'
            . '</svg>';
        $play_svg = '<svg width="30" height="34" viewBox="0 0 30 34" aria-hidden="true">'
            . '<path fill="#32bbff" d="M1 1v32l17-16z"/>'
            . '<path fill="#00d26a" d="M1 1l22 12-5 4z"/>'
            . '<path fill="#ffce00" d="M23 13l6 4-6 4-5-4z"/>'
            . '<path fill="#ff4b55" d="M1 33l22-12-5-4z"/>'
            . '</svg>';
        $btn_android_svg = '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
            . '<path d="M6.8 6.4L5.2 3.8a.6.6 0 0 1 1-.6l1.7 2.7a8.2 8.2 0 0 1 8.2 0l1.7-2.7a.6.6 0 1 1 1 .6l-1.6 2.6A7.3 7.3 0 0 1 19.8 12H4.2a7.3 7.3 0 0 1 2.6-5.6ZM9 9.7a.9.9 0 1 0 0-1.8.9.9 0 0 0 0 1.8Zm6 0a.9.9 0 1 0 0-1.8.9.9 0 0 0 0 1.8Z" fill="#ffffff"/>'
            . '<path d="M4.2 13h15.6v5.2a1.8 1.8 0 0 1-1.8 1.8h-1v2.2a1.3 1.3 0 0 1-2.6 0V20H9.6v2.2a1.3 1.3 0 0 1-2.6 0V20H6a1.8 1.8 0 0 1-1.8-1.8V13Z" fill="#ffffff"/>'
            . '</svg>';
        $arrow_svg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m13 6 6 6-6 6"/></svg>';

        $btn_icon = $is_play ? $play_svg : $btn_android_svg;
        $btn_style = $is_play
            ? 'display:inline-flex;align-items:center;justify-content:center;gap:14px;background:#080808;color:#ffffff;border:1.5px solid #4b5563;border-radius:14px;padding:12px 22px;text-decoration:none;box-shadow:0 12px 26px -10px rgba(0,0,0,0.7);min-width:236px;max-width:100%;box-sizing:border-box;'
            : 'display:inline-flex;align-items:center;justify-content:center;gap:14px;background:linear-gradient(135deg,#16a34a 0%,#15803d 100%);color:#ffffff;border:1.5px solid #4ade80;border-radius:14px;padding:12px 24px;text-decoration:none;box-shadow:0 12px 26px -10px rgba(34,197,94,0.55);min-width:236px;max-width:100%;box-sizing:border-box;';
        $eyebrow_color = $is_play ? '#d1d5db' : '#dcfce7';

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=UTF-8');
            // The login page must not be cached: this response is account-specific.
            header('Cache-Control: no-store, no-cache, must-revalidate');
        }
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>Continue in the Android app</title></head>'
           . '<body style="font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#0b0f19;color:#f3f4f6;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;">'
           . '<main style="max-width:520px;width:100%;background:#111827;border:1px solid #1f2937;border-radius:20px;padding:34px 28px;text-align:center;box-shadow:0 24px 48px -20px rgba(0,0,0,0.75);">'
           . '<div style="width:64px;height:64px;border-radius:18px;background:rgba(61,220,132,0.12);border:1.5px solid rgba(61,220,132,0.42);display:inline-flex;align-items:center;justify-content:center;margin:0 auto 14px;">'
           . $android_svg . '</div>'
           . '<div><span style="display:inline-flex;align-items:center;gap:6px;background:rgba(61,220,132,0.12);color:#4ade80;border:1px solid rgba(61,220,132,0.32);font-size:.72rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;padding:4px 12px;border-radius:999px;margin-bottom:14px;">'
           . 'Android App Access</span></div>'
           . '<h1 style="font-size:1.45rem;margin:0 0 10px;color:#ffffff;">Welcome' . ($first_name !== '' ? ', ' . $first_name : '') . '</h1>'
           . '<p style="color:#9ca3af;line-height:1.65;margin:0 0 24px;font-size:.95rem;">Your account uses the Android mobile app. '
           . 'Tap the Android button below to open or download the app, manage your wallet, buy services and receive alerts.</p>'
           . '<a href="' . $safe_url . '" ' . ($rel ? 'rel="' . $rel . '" ' : '') . 'target="_blank" aria-label="' . htmlspecialchars($aria_label, ENT_QUOTES, 'UTF-8') . '" '
           . 'style="' . $btn_style . '">'
           . $btn_icon
           . '<span style="display:flex;flex-direction:column;align-items:flex-start;text-align:left;line-height:1.15;">'
           . '<span style="font-size:10px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:' . $eyebrow_color . ';">' . $btn_eyebrow . '</span>'
           . '<span style="font-size:17px;font-weight:800;color:#ffffff;">' . $btn_title . '</span>'
           . '</span>'
           . '<span style="margin-left:auto;display:inline-flex;align-items:center;opacity:.9;">' . $arrow_svg . '</span>'
           . '</a>'
           . '<p style="color:#6b7280;font-size:.84rem;line-height:1.6;margin:26px 0 0;">'
           . 'If you did not expect this, <a href="/logout.php" style="color:#93c5fd;text-decoration:underline;">sign out</a> and contact support.</p>'
           . '</main></body></html>';
    }
}

if (!function_exists('bc_fintech_web_access_blocked')) {
    /**
     * Server-side guard for ordinary website pages while a personal account is required to
     * use the app.
     *
     * Returns the redirect destination when the current request must be diverted, or null to
     * allow it. Only explicit app_only preference enforces app use. Optional is the default;
     * missing/invalid URLs in app_only mode return a configuration error.
     *
     * Escapes:
     *   - Business accounts are never diverted.
     *   - Session-ending, recovery and machine endpoints (logout, lockout, API, AJAX) stay
     *     reachable, so a user can always sign out and a broken setting cannot trap them.
     *   - Super-admin impersonation keeps the website, so support staff are not locked out.
     */
    function bc_fintech_web_access_blocked($user, $vendor_id, $request_uri = null) {
        if (!is_array($user) || empty($user['username'])) return null;
        // Only a burned, short-lived app handoff can enable embedded service pages.
        $portal = $_SESSION['bc_mobile_portal'] ?? null;
        if (is_array($portal) && (int)($portal['vendor_id'] ?? 0) === (int)$vendor_id
            && (int)($portal['user_id'] ?? 0) === (int)($user['id'] ?? -1)
            && (int)($portal['expires'] ?? 0) > time()) return null;

        if (!empty($_SESSION['admin_session'])) return null;
        if (bc_fintech_account_type($user) !== 'personal') return null;

        $uri = $request_uri === null ? (string)($_SERVER['REQUEST_URI'] ?? '') : (string)$request_uri;
        $path = strtolower(explode('?', $uri)[0]);
        if ($path === '') return null;

        // Machine/JSON surface and session lifecycle must never be diverted.
        $exempt_prefixes = ['/web/api/', '/web/ajax-', '/web/biometric-ajax.php', '/api/', '/logout.php', '/admin-logout.php'];
        foreach ($exempt_prefixes as $prefix) {
            if (strpos($path, $prefix) === 0) return null;
        }
        $exempt_exact = ['/web/login.php', '/web/logout.php', '/web/lockoutresolution.php', '/web/inactive.php', '/web/suspended.php'];
        if (in_array($path, $exempt_exact, true)) return null;

        $config = bc_fintech_tenant_android_app_url($vendor_id);
        if ($config['web_access'] === 'optional') return null;
        if ($config['state'] !== 'valid') {
            return ['state' => 'misconfigured', 'location' => null];
        }

        $target = bc_fintech_web_redirect_target($user, $config['url']);
        if ($target === null) return null;
        return ['state' => 'redirect', 'location' => $target];
    }
}

if (!function_exists('bc_fintech_api_credential')) {
    /**
     * Dual-auth bridge for the legacy /web/api/* endpoints.
     *
     * Every one of those endpoints authenticates by looking up `api_key=...`. Rewriting 100+
     * auth blocks by hand is exactly how an app-wide outage happens, so instead this resolves
     * the CREDENTIAL and leaves each query untouched:
     *
     *   - Bearer app token present and valid  -> returns that account's api_key, so the
     *     existing `WHERE api_key='...'` lookup resolves to the same row the token belongs to.
     *   - Bearer token present but invalid/dead -> HTTP 401 + JSON, no fallback. A client that
     *     presented a session must not silently succeed through a leftover api_key.
     *   - No token -> the supplied api_key is returned unchanged (legacy + merchant traffic).
     *
     * This is a TRANSITION layer. The hard-lockdown step flips the third branch to refuse
     * api_key for personal accounts; that switch lives here, in one place.
     *
     * Returns a string safe to interpolate into the existing escaped queries.
     */
    function bc_fintech_api_credential($provided_api_key, $vendor_id = 0) {
        global $connection_server;
        $provided_api_key = (string)$provided_api_key;
        $GLOBALS['bc_api_auth_mode'] = 'api_key';
        $GLOBALS['bc_api_auth_user'] = null;

        // Trusted in-process calls from api/app-backend/*.php already authenticated the
        // mobile-app account server-side and pass the verified row in $GLOBALS['bc_in_process_app_user'].
        if (isset($GLOBALS['bc_in_process_app_user']) && is_array($GLOBALS['bc_in_process_app_user']) && !empty($GLOBALS['bc_in_process_app_user']['id'])) {
            $in_user = $GLOBALS['bc_in_process_app_user'];
            if ((int)($in_user['status'] ?? 0) !== 1 || !empty($in_user['is_blocked'])) {
                bc_fintech_send_app_denial([
                    'http' => 401, 'code' => 'APP_SESSION_INVALID',
                    'message' => 'Your app session has expired. Please sign in again.',
                ]);
            }
            $decision = bc_fintech_app_access($in_user);
            if (!$decision['allowed']) bc_fintech_send_app_denial($decision);
            bc_fintech_app_compliance_guard($in_user);
            if (function_exists('bc_api_key_ensure_personal_fresh') && !bc_fintech_developer_api_allowed($in_user)) {
                bc_api_key_ensure_personal_fresh($in_user);
            }
            $GLOBALS['bc_api_auth_mode'] = 'app_token';
            $GLOBALS['bc_api_auth_user'] = $in_user;
            $key = (string)($in_user['api_key'] ?? '');
            if ($key === '') {
                bc_fintech_send_app_denial([
                    'http' => 401, 'code' => 'APP_SESSION_INVALID',
                    'message' => 'Your app session is not usable. Please sign in again.',
                ]);
            }
            return mysqli_real_escape_string($connection_server, $key);
        }

        $input = (isset($_POST) && is_array($_POST) && !empty($_POST)) ? $_POST : null;
        if ($input === null && PHP_SAPI !== 'cli') {
            $raw_body = @file_get_contents('php://input');
            if (is_string($raw_body) && $raw_body !== '') {
                $decoded = json_decode($raw_body, true);
                if (is_array($decoded)) $input = $decoded;
            }
        }

        $token = bc_app_token_from_request($input);
        if ($token === '' && function_exists('bc_app_normalized_token_from_legacy_body')) {
            $token = bc_app_normalized_token_from_legacy_body($input, $provided_api_key);
        }
        if ($token === '') {
            // A personal account's internal bridge key is never a first-party session.
            // Developer integrations retain their own Business key; no rotation is performed here.
            $scope=(int)$vendor_id>0?(int)$vendor_id:(int)resolveVendorID();
            $owner=null;
            try {
                if($scope>0 && $provided_api_key!=='') {
                    $owner=bc_q_row('SELECT * FROM sas_users WHERE vendor_id=? AND api_key=? LIMIT 1',[$scope,$provided_api_key]);
                }
            } catch (Throwable $e) {
                bc_fintech_send_app_denial(['http'=>503,'code'=>'API_AUTH_UNAVAILABLE','message'=>'Authentication is temporarily unavailable. Please try again.']);
            }
            if(!$owner || (int)($owner['status']??0)!==1 || !empty($owner['is_blocked'])) {
                bc_fintech_send_app_denial(['http'=>401,'code'=>'API_KEY_INVALID','message'=>'An active integration credential is required.']);
            }
            if(!bc_fintech_developer_api_allowed($owner)) {
                bc_fintech_send_app_denial(['http'=>401,'code'=>'APP_SIGNIN_REQUIRED','message'=>'Update the app and sign in again. Personal API keys are not app sessions.']);
            }
            if(array_key_exists('api_status', $owner) && (int)$owner['api_status'] !== 1) {
                bc_fintech_send_app_denial(['http'=>403,'code'=>'API_NOT_APPROVED','message'=>'API access is not approved or is currently disabled for this account.']);
            }
            if(bc_api_key_is_expired($owner)) {
                bc_fintech_send_app_denial(['http'=>401,'code'=>'API_KEY_EXPIRED','message'=>'Your API key has expired. Sign in to copy your new key, then update your integration.']);
            }
            bc_enrollment_api_guard($owner);
            return $provided_api_key;
        }

        // Endpoints that call this before resolveVendorID() pass 0; the token row itself is
        // vendor-scoped and unique, so the vendor is derived from the session rather than
        // trusted from the request.
        $vendor_id = (int)$vendor_id;
        $user = $vendor_id > 0
            ? bc_app_session_user($token, $vendor_id)
            : bc_app_session_user_any_vendor($token);

        if (!$user) {
            bc_fintech_send_app_denial([
                'http' => 401, 'code' => 'APP_SESSION_INVALID',
                'message' => 'Your app session has expired. Please sign in again.',
            ]);
        }

        $decision = bc_fintech_app_access($user);
        if (!$decision['allowed']) bc_fintech_send_app_denial($decision);

        bc_fintech_app_compliance_guard($user);

        if (function_exists('bc_api_key_ensure_personal_fresh') && !bc_fintech_developer_api_allowed($user)) {
            bc_api_key_ensure_personal_fresh($user);
        }

        $GLOBALS['bc_api_auth_mode'] = 'app_token';
        $GLOBALS['bc_api_auth_user'] = $user;

        $key = (string)($user['api_key'] ?? '');
        if ($key === '') {
            // The account exists but has never been issued a legacy key. It cannot satisfy the
            // existing lookups, so fail closed rather than matching an empty string.
            bc_fintech_send_app_denial([
                'http' => 401, 'code' => 'APP_SESSION_INVALID',
                'message' => 'Your app session is not usable. Please sign in again.',
            ]);
        }
        return mysqli_real_escape_string($connection_server, $key);
    }
}

if (!function_exists('bc_api_is_app_session')) {
    /**
     * Authoritative check for whether the current API request is an authenticated
     * mobile-app session (never trusting client-supplied headers like X-App-Source).
     */
    function bc_api_is_app_session($in_process_app = false) {
        if ($in_process_app) return true;
        return (($GLOBALS['bc_api_auth_mode'] ?? '') === 'app_token');
    }
}
