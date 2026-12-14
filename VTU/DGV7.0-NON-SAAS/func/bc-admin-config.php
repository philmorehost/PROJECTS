<?php
require_once __DIR__ . '/bc-secure-session.php';
require_once __DIR__ . '/bc-php-compat.php';

if (isset($_SERVER["HTTPS"]) && ($_SERVER["HTTPS"] == "on")) {
    $web_http_host = "https://" . $_SERVER["HTTP_HOST"];
} else {
    $web_http_host = "http://" . $_SERVER["HTTP_HOST"];
}

// Standardize session_start across the platform
if (session_status() === PHP_SESSION_NONE) {
    bc_secure_session_start();
}

include_once(__DIR__ . "/bc-connect.php");

if (!$connection_server) {
    if (!in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/Error.php", "/index.php"))) {
        header("Location: /bc-admin/Error.php?reason=db");
        exit();
    }
}
include_once(__DIR__ . "/email-design.php");
include_once(__DIR__ . "/bc-security.php"); // DGV6.90 AI Edition — Security utilities

$bc_req_method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$bc_is_prefetch = (($_SERVER['HTTP_X_PK_PREFETCH'] ?? '') === '1') && ($bc_req_method === 'GET' || $bc_req_method === 'HEAD');
if ($bc_req_method === 'POST') {
    unset($_SESSION['admin_site_details_cache'], $_SESSION['bc_vendor_style_cache'], $_SESSION['bc_kyc_policy_cache']);
}

if ($connection_server) {
    // Branch DG6.7 Optimization: Only run migrations if not already done in current session
    // This significantly improves site-wide page load speeds by skipping redundant DB structural checks.
    // §45: one migration marker shared with the web + super-admin bootstraps
    // (bc_migrations_current in func/bc-security.php) — per-area session values
    // made every area switch re-run the 500+-statement migration file.
    if (!bc_migrations_current()) {
        include_once(__DIR__ . "/bc-tables.php");
        include_once(__DIR__ . "/bc-email-templates.php");
        bc_migrations_mark_done();
    }

    // STANDALONE: Fallback to vendor site details for legacy variables
    $vendor_id_cfg = 1;
    $select_vendor_query = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id_cfg' AND status=1 LIMIT 1");
    $select_vendor_table = $select_vendor_query ? mysqli_fetch_array($select_vendor_query) : null;
    
    // Kept as an array even when the vendor row cannot be resolved: every back-office
    // page prints its <title> from this value, and a null here made each of them emit
    // "Trying to access array offset on null".
    $get_all_super_admin_site_details = array('site_title' => 'Admin Panel', 'site_desc' => 'Admin Panel');
    if ($select_vendor_table) {
        $bc_admin_site_vid = (int)$select_vendor_table["id"];
        if (!isset($_SESSION['admin_site_details_cache']) || (int)($_SESSION['admin_site_details_vid'] ?? 0) !== $bc_admin_site_vid || (time() - (int)($_SESSION['admin_site_details_time'] ?? 0) > 60)) {
            $q_site_details = mysqli_query($connection_server, "SELECT * FROM sas_site_details WHERE vendor_id='$bc_admin_site_vid' LIMIT 1");
            $get_all_super_admin_site_details = ($q_site_details && mysqli_num_rows($q_site_details) > 0) ? mysqli_fetch_array($q_site_details) : ['site_title' => 'Admin Panel', 'site_desc' => 'Admin Panel'];
            $_SESSION['admin_site_details_cache'] = $get_all_super_admin_site_details;
            $_SESSION['admin_site_details_vid'] = $bc_admin_site_vid;
            $_SESSION['admin_site_details_time'] = time();
        } else {
            $get_all_super_admin_site_details = $_SESSION['admin_site_details_cache'];
        }
        if ($bc_admin_site_vid > 0 && !$bc_is_prefetch && empty($_SESSION['bc_blog_seeded_' . $bc_admin_site_vid])) {
            seedVendorBlog($bc_admin_site_vid);
            $_SESSION['bc_blog_seeded_' . $bc_admin_site_vid] = true;
        }
        if (PHP_SAPI !== 'cli' && is_file(__DIR__ . '/bc-antimalware.php')) {
            include_once __DIR__ . '/bc-antimalware.php';
            if (function_exists('bc_am_enforce_device_gate')) {
                bc_am_enforce_device_gate($connection_server, (int)$select_vendor_table["id"]);
            }
        }
        if (isset($_SESSION["admin_session"])) {
            $vid = $select_vendor_table["id"];
            $email = $_SESSION["admin_session"];

            // Global Session Enforcement for Blocks
            if (isIPBlocked($_SERVER['REMOTE_ADDR'], $vid) || isAccountLocked($email, $vid)) {
                if (!in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/ajax-unblock-request.php", "/web/LockoutResolution.php"))) {
                    session_destroy();
                    header("Location: /bc-admin/Login.php");
                    exit();
                }
            }

            // Auto-release expired brute-force auto-blocks so blocked admins aren't stuck after the block window.
            bc_release_expired_blocks($email, $_SERVER['REMOTE_ADDR'] ?? '', $vid);

            $bc_fresh_actor = ($GLOBALS['bc_enrollment_role'] ?? '') === 'vendor' ? ($GLOBALS['bc_enrollment_actor'] ?? null) : null;
                // Auto-release may have changed a blocked row since the shared guard read it.
                if (!empty($bc_fresh_actor['is_blocked']) || ($bc_fresh_actor && (string)$bc_fresh_actor['email'] !== (string)$_SESSION['admin_session'])) $bc_fresh_actor = null;
                $get_logged_admin_details = $bc_fresh_actor ?: bc_q_row("SELECT * FROM sas_vendors WHERE id='$vid' && email='$email' LIMIT 1");
                if ($get_logged_admin_details) {
                    if (!isset($_SESSION["spadmin_vendor_auth"]) && function_exists('bc_mod_is_domain_blocked')) {
                        $vDomBlk = bc_mod_is_domain_blocked($connection_server, (string)($get_logged_admin_details['email'] ?? ''), 0, 'vendor')
                            ?: bc_mod_is_domain_blocked($connection_server, (string)($get_logged_admin_details['website_url'] ?? ''), 0, 'vendor');
                        if ($vDomBlk) {
                            session_destroy();
                            bc_mod_render_blocked_403('Account Restricted', 'Vendor Domain Restricted', 'Access for this vendor domain has been restricted by the platform administrator.', (string)($vDomBlk['domain'] ?? ''));
                        }
                    }
                    bc_browser_binding_enforce('vendor',$get_logged_admin_details);

                    // §29: a forced password change confines the admin session to
                    // Account Settings until a new password is set.
                    $sec29_admin_confined = function_exists('bc_password_change_required') && bc_password_change_required($get_logged_admin_details);
                    if ($sec29_admin_confined) {
                        $sec29_script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
                        // §44: the confinement target + logout must stay reachable while confined.
                        if (!in_array($sec29_script, array('AccountSettings.php', 'admin-logout.php', 'logout.php'), true)) {
                            header('Location: /bc-admin/AccountSettings.php?force_password=1');
                            exit();
                        }
                    }
                    // §33: SAAS platform may force Google Authenticator on every
                    // vendor. Until the vendor enrols, confine the session to
                    // Account Settings (same pattern as a forced password change).
                    if (!isset($_SESSION["spadmin_vendor_auth"])) {
                        if (!function_exists('bc_is_saas_edition') && file_exists(__DIR__ . '/bc-edition.php')) {
                            include_once(__DIR__ . '/bc-edition.php');
                        }
                        if (function_exists('bc_is_saas_edition') && bc_is_saas_edition()) {
                            // Shared request memo contains force_vendor_totp; no duplicate options read.
                            $sec33_force_totp = bc_enrollment_policy((int)$get_logged_admin_details['id'])['vendor'] ? '1' : '0';
                            $sec33_admin_confined = ($sec33_force_totp === '1' && (string)($get_logged_admin_details['two_factor_type'] ?? 'none') !== 'totp');
                                if (!empty($sec33_admin_confined)) {
                                $sec33_script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
                                if ($sec33_script !== 'AccountSettings.php') {
                                    header('Location: /bc-admin/AccountSettings.php?force_totp=1');
                                    exit();
                                }
                            }
                        }
                    }
                    $bc_admin_confined = !empty($sec29_admin_confined) || !empty($sec33_admin_confined);
                    // §33: platform "logout all sessions" epoch check.
                    if (function_exists('bc_auth_epoch_session_ok') && !bc_auth_epoch_session_ok()) {
                        session_destroy();
                        header("Location: /bc-admin/Login.php");
                        exit();
                    }
                    if (!isset($_SESSION["spadmin_vendor_auth"]) && function_exists('bc_web_session_touch_and_check') && !bc_web_session_touch_and_check('vendor', $get_logged_admin_details)) {
                        $_SESSION = array();
                        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
                        header("Location: /bc-admin/Login.php");
                        exit();
                    }

                    // §35: URL probe inspection — a signed-in vendor scanning for
                    // traversal/SQLi/code paths is scored by the abuse guard; the
                    // moment it auto-suspends the vendor, this session dies too.
                    if (function_exists('bc_abuse_inspect_request')
                        && bc_abuse_inspect_request((int)$get_logged_admin_details['id'], 'vendor', (string)$get_logged_admin_details['id']) === 'suspended') {
                        session_destroy();
                        header("Location: /bc-admin/Login.php");
                        exit();
                    }


                // Ensure access_hash is never empty for the portal link
                if (empty($get_logged_admin_details['access_hash'])) {
                    // A random 64-hex token, NOT md5(id.email.time()): the portal link is a bearer
                    // credential that can start a vendor session, and the MD5 form is guessable
                    // from a known id/email plus an approximate timestamp.
                    $new_hash = bin2hex(random_bytes(32));
                    mysqli_query($connection_server, "UPDATE sas_vendors SET access_hash='$new_hash' WHERE id='".$get_logged_admin_details['id']."'");
                    $get_logged_admin_details['access_hash'] = $new_hash;
                }

                // Self-heal direct API listings for NON-SAAS standalone installs (Marketplace removed):
                // All supported third-party APIs and DGV7 Parent Vendor (v6.datagifting.com.ng)
                // are directly seeded into sas_apis so the admin can pick and activate any provider
                // directly from each service setup page. Existing rows/keys are never overwritten.
                if (!isset($_SESSION['non_saas_direct_apis_seeded_v2'])) {
                    $direct_api_seeds = array(
                        'airtime'               => array('v6.datagifting.com.ng','vtpass.com','clubkonnect.com','husmodataapi.com','kvdata.net','mobileone.ng','paygold.ng','smartrecharge.ng','smartrechargeapi.com','smeplug.ng'),
                        'sme-data'              => array('v6.datagifting.com.ng','clubkonnect.com','abumpay.com','benzoni.ng','datastationapi.com','gladtidingsapihub.com','grecians.ng','hdkdata.com','husmodataapi.com','kvdata.net','mobileone.ng','rpidatang.com','smartrecharge.ng','smartrechargeapi.com','smeplug.ng'),
                        'cg-data'               => array('v6.datagifting.com.ng','abumpay.com','benzoni.ng','datastationapi.com','gladtidingsapihub.com','grecians.ng','hdkdata.com','husmodataapi.com','kvdata.net','mobileone.ng','rpidatang.com','smartrecharge.ng','smartrechargeapi.com','smeplug.ng'),
                        'dd-data'               => array('v6.datagifting.com.ng','benzoni.ng','clubkonnect.com','grecians.ng','hdkdata.com','mobileone.ng','rpidatang.com','smartrecharge.ng','smartrechargeapi.com','smeplug.ng','vtpass.com'),
                        'shared-data'           => array('v6.datagifting.com.ng','datastationapi.com','gladtidingsapihub.com','hdkdata.com','husmodataapi.com','kvdata.net','rpidatang.com'),
                        'cable'                 => array('v6.datagifting.com.ng','vtpass.com','clubkonnect.com','mobileone.ng','smartrecharge.ng','smartrechargeapi.com'),
                        'electric'              => array('v6.datagifting.com.ng','vtpass.com','clubkonnect.com','smartrecharge.ng','smartrechargeapi.com'),
                        'exam'                  => array('v6.datagifting.com.ng','clubkonnect.com','abumpay.com','naijaresultpins.com','vtpass.com'),
                        'rechargecard'          => array('alrahuzdata.com','clubkonnect.com'),
                        'betting'               => array('v6.datagifting.com.ng','clubkonnect.com'),
                        'bulk-sms'              => array('v6.datagifting.com.ng','app.philmoresms.com','philmoresms.com','kudisms.net','termii.com'),
                        'gift-card'             => array('reloadly.com'),
                        'identity-verification' => array('v6.datagifting.com.ng'),
                    );
                    $vid_seed = (int)$get_logged_admin_details['id'];
                    foreach ($direct_api_seeds as $seed_type => $seed_urls) {
                        $seed_type_esc = mysqli_real_escape_string($connection_server, $seed_type);
                        foreach ($seed_urls as $seed_url) {
                            $seed_url_esc = mysqli_real_escape_string($connection_server, $seed_url);
                            $check_seed_api = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid_seed' AND api_type='$seed_type_esc' AND api_base_url='$seed_url_esc' LIMIT 1");
                            if ($check_seed_api && mysqli_num_rows($check_seed_api) == 0) {
                                mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_type, api_base_url, api_key, status) VALUES ('$vid_seed', '$seed_type_esc', '$seed_url_esc', '', '0')");
                            }
                        }
                    }
                    $_SESSION['non_saas_direct_apis_seeded_v2'] = true;
                }
                if ($get_logged_admin_details["status"] == 1 && $get_logged_admin_details["is_blocked"] == 0) {
                    if (in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/Login.php", "/bc-admin/PasswordRecovery.php", "/bc-admin/ajax-unblock-request.php", "/web/LockoutResolution.php"))) {
                        header("Location: /bc-admin/Dashboard.php");
                        exit();
                    } else {
                        // STANDALONE: Expiry check removed

                        // Security PIN is required to self-unblock via the anti-brute-force lockout
                        // flow (web/LockoutResolution.php) — mandatory for every admin regardless of
                        // the force_vendor_pin toggle, since an admin with no PIN set has no way to
                        // prove identity and unblock themselves if the brute-force system locks them
                        // out. Flag-only (no redirect): a blocking modal (func/bc-plate-admin.php)
                        // prompts for it on whatever page the admin is already on, instead of bouncing
                        // them to a separate page (the previous redirect-based approach could loop
                        // under some server configurations).
                        $GLOBALS['bc_admin_needs_pin'] = empty($get_logged_admin_details["security_pin"]);

                        // STANDALONE: Billing check removed — always proceed
                        $proceed_vendor_kyc_check = true;

                        if ($proceed_vendor_kyc_check) {
                            $admin_kyc_status = (int)($get_logged_admin_details["kyc_status"] ?? 0);
                            if ($admin_kyc_status != 2) {
                                $bc_kyc_cache = $_SESSION['bc_kyc_policy_cache'] ?? null;
                                if (!is_array($bc_kyc_cache) || (time() - (int)($bc_kyc_cache['ts'] ?? 0) > 60)) {
                                    $global_force_kyc = getSuperAdminOption('force_kyc', '0');

                                    $config_kyc_verification_status_array_value = array();
                                    if ($global_force_kyc == 1) {
                                        $q_kyc_en = @mysqli_query($connection_server, "SELECT verification_name FROM sas_kyc_verifications WHERE vendor_id='$vid' AND status=1 AND verification_name IN ('bvn','nin','liveliness_video','liveliness_picture','govt_id','proof_of_address')");
                                        while ($q_kyc_en && ($r_kyc_en = mysqli_fetch_assoc($q_kyc_en))) {
                                            $config_kyc_verification_status_array_value[] = ucwords(str_replace("_", " ", (string)$r_kyc_en['verification_name']));
                                        }
                                    }
                                    $bc_kyc_cache = array(
                                        'ts' => time(),
                                        'force_kyc' => (string)$global_force_kyc,
                                        'items' => $config_kyc_verification_status_array_value,
                                    );
                                    $_SESSION['bc_kyc_policy_cache'] = $bc_kyc_cache;
                                } else {
                                    $global_force_kyc = $bc_kyc_cache['force_kyc'];
                                    $config_kyc_verification_status_array_value = $bc_kyc_cache['items'];
                                }

                                if ($global_force_kyc == 1 && count($config_kyc_verification_status_array_value) > 0) {
                                    $GLOBALS['bc_vendor_kyc_locked'] = true;
                                    $on_account_settings = in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/AccountSettings.php"));
                                    if (!$on_account_settings || (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && empty($_SESSION["product_purchase_response"]))) {
                                        $_SESSION["product_purchase_response"] = $admin_kyc_status === 1
                                            ? "Dear " . ucwords($get_logged_admin_details["firstname"]) . ", your Vendor KYC/KYB file is currently under Super Admin review. Full admin console access unlocks automatically once approved."
                                            : "Dear " . ucwords($get_logged_admin_details["firstname"]) . ", To comply with CBN regulations and unlock all platform features.<br>Please complete your identity verification (" . implode(", ", $config_kyc_verification_status_array_value) . ") securely.<br>Your information is treated confidentially.";
                                    }
                                    if (!$on_account_settings) {
                                        header("Location: /bc-admin/AccountSettings.php#tab-kyc");
                                        exit();
                                    }
                                }
                            }
                        }
                    }
                    $bc_adm_vid_int = (int)$get_logged_admin_details["id"];
                    if (!$bc_is_prefetch) {
                        if (time() - (int)($_SESSION['bc_admin_last_login_ts'] ?? 0) >= 300) {
                            alterVendor($bc_adm_vid_int, "last_login", date('Y-m-d H:i:s'));
                            $_SESSION['bc_admin_last_login_ts'] = time();
                        }
                        if (empty($_SESSION['bc_daily_limit_checked_' . $bc_adm_vid_int])) {
                            $create_select_sas_daily_purchase_tracker = @mysqli_query($connection_server, "SELECT * FROM sas_daily_purchase_limit WHERE vendor_id='$bc_adm_vid_int' LIMIT 1");
                            if ($create_select_sas_daily_purchase_tracker && mysqli_num_rows($create_select_sas_daily_purchase_tracker) == 0) {
                                @mysqli_query($connection_server, "INSERT INTO sas_daily_purchase_limit (vendor_id, `limit`) VALUES ('$bc_adm_vid_int', '5')");
                            }
                            $_SESSION['bc_daily_limit_checked_' . $bc_adm_vid_int] = true;
                        }
                    }
                    if (function_exists('bc_generate_csrf_token')) {
                        bc_generate_csrf_token();
                    }
                    if (empty($_SESSION["bc_admin_transactions_csrf"])) {
                        $_SESSION["bc_admin_transactions_csrf"] = bin2hex(random_bytes(24));
                    }
                } else {
                    header("Location: /admin-logout.php");
                    exit();
                }
            } else {
                if (!in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/Login.php", "/bc-admin/PasswordRecovery.php", "/bc-admin/ajax-unblock-request.php", "/web/LockoutResolution.php"))) {
                    $redirecturl = trim($_SERVER["REQUEST_URI"]);
                    header("Location: /bc-admin/Login.php" . (!empty($redirecturl) ? "?redirecturl=" . urlencode($redirecturl) : ""));
                    exit();
                }
            }
        } else {
            if (!in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/Login.php", "/bc-admin/PasswordRecovery.php", "/bc-admin/ajax-unblock-request.php", "/web/LockoutResolution.php"))) {
                $redirecturl = trim($_SERVER["REQUEST_URI"]);
                header("Location: /bc-admin/Login.php" . (!empty($redirecturl) ? "?redirecturl=" . urlencode($redirecturl) : ""));
                exit();
            }
        }
    } else {
        if (!in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/Login.php", "/bc-admin/PasswordRecovery.php", "/bc-admin/ajax-unblock-request.php", "/web/LockoutResolution.php"))) {
            $redirecturl = trim($_SERVER["REQUEST_URI"]);
            header("Location: /bc-admin/Login.php" . (!empty($redirecturl) ? "?redirecturl=" . urlencode($redirecturl) : ""));
            exit();
        }
    }
} else {
    if (!in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/index.php"))) {
        header("Location: /index.php");
        exit();
    }
}

//CSS Template Update
$css_style_template_location = "/cssfile/template/bc-style-template-1.css";
$vendor_primary_color = "#287bff";
if (isset($select_vendor_table["id"])) {
    $bc_style_vid = (int)$select_vendor_table["id"];
    $bc_style_cache = $_SESSION['bc_vendor_style_cache'] ?? null;
    if (!is_array($bc_style_cache) || (int)($bc_style_cache['vid'] ?? 0) !== $bc_style_vid || (time() - (int)($bc_style_cache['ts'] ?? 0) > 60)) {
        $bc_style_row = null;
        $select_vendor_style_template = mysqli_query($connection_server, "SELECT template_name, primary_color FROM sas_vendor_style_templates WHERE vendor_id='$bc_style_vid' LIMIT 1");
        if ($select_vendor_style_template && mysqli_num_rows($select_vendor_style_template) >= 1) {
            $bc_style_row = mysqli_fetch_array($select_vendor_style_template);
        }
        $bc_style_cache = array('vid' => $bc_style_vid, 'ts' => time(), 'row' => $bc_style_row);
        $_SESSION['bc_vendor_style_cache'] = $bc_style_cache;
    }
    $get_vendor_style_template = $bc_style_cache['row'] ?? null;
    if (is_array($get_vendor_style_template)) {
        $style_template_name = $get_vendor_style_template["template_name"];
        if (!empty($style_template_name)) {
            $style_template_location = "/cssfile/template/" . $style_template_name;
            if (file_exists($_SERVER['DOCUMENT_ROOT'] . $style_template_location)) {
                $css_style_template_location = $style_template_location;
            }
        }
        $cand_color = (string)($get_vendor_style_template["primary_color"] ?? "");
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $cand_color)) {
            $vendor_primary_color = $cand_color;
        }
    }
}

// Release the exclusive PHP session lock early on background SPA prefetch requests
// so parallel warmup/hover prefetches never serialize or stall real user clicks.
if (!empty($bc_is_prefetch) && session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}

if (isset($GLOBALS['bc_integrity_fail']) && $GLOBALS['bc_integrity_fail'] === true) {
    if (isset($_SESSION["admin_session"])) {
        $_SESSION["product_purchase_response"] = "System integrity check failed. Please verify your system activation status.";
        if (!in_array(explode("?", trim($_SERVER["REQUEST_URI"]))[0], array("/bc-admin/AccountSettings.php", "/admin-logout.php", "/bc-admin/ajax-unblock-request.php"))) {
            header("Location: /bc-admin/AccountSettings.php");
            exit();
        }
    }
}
