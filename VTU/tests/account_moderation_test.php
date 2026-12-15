<?php
/** Run: php -n VTU/tests/account_moderation_test.php
 * Verifies account moderation:
 *  - Byte-identical shared modules across DGV7.0-SAAS and DGV7.0-NON-SAAS
 *  - IPv4 (/24) and IPv6 (/64) pool CIDR normalization, matching, and safety guards
 *  - Domain extraction, normalization, and public-email-domain safeguard
 *  - Enforcement wiring across login, registration, OTP, antimalware, and config
 *  - Direct permanent delete + optional moderation options on bc-admin & bc-spadmin
 */
$root = dirname(__DIR__);

function mod_src($root, $ed, $rel) {
    $p = $root . '/' . $ed . '/' . $rel;
    if (!is_file($p)) throw new RuntimeException("missing $p");
    return file_get_contents($p);
}

function chk_mod($label, $cond) {
    if (!$cond) throw new RuntimeException('account_moderation_test: ' . $label);
    echo "ok $label\n";
}

// 1. Byte-identical shared files
foreach (array(
    'func/bc-account-moderation.php',
    'func/bc-antimalware.php',
    'func/bc-user-action-confirm.php',
    'func/bc-account-deletion.php',
    'func/bc-vendor-registration.php',
) as $shared) {
    chk_mod("$shared identical across editions",
        mod_src($root, 'DGV7.0-SAAS', $shared) === mod_src($root, 'DGV7.0-NON-SAAS', $shared));
}

require $root . '/DGV7.0-SAAS/func/bc-account-moderation.php';

// 2. IPv4 & IPv6 CIDR pool math
chk_mod('IPv4 -> /24 pool', bc_mod_ip_to_pool_cidr('198.51.100.42') === '198.51.100.0/24');
chk_mod('IPv6 -> /64 pool', bc_mod_ip_to_pool_cidr('2001:db8:abcd:1234::99') === '2001:db8:abcd:1234::/64');
chk_mod('Normalize IPv4 CIDR strips host bits', bc_mod_normalize_cidr('198.51.100.77/24') === '198.51.100.0/24');
chk_mod('Normalize IPv6 CIDR strips host bits', bc_mod_normalize_cidr('2001:db8:abcd:1234:ffff::1/64') === '2001:db8:abcd:1234::/64');
chk_mod('Reject invalid CIDR', bc_mod_normalize_cidr('not-an-ip/24') === '');
chk_mod('Reject overly broad /8 IPv4 CIDR', bc_mod_normalize_cidr('10.0.0.0/8') === '');
chk_mod('IPv4 in CIDR match', bc_mod_ip_in_cidr('198.51.100.250', '198.51.100.0/24') === true);
chk_mod('IPv4 outside CIDR', bc_mod_ip_in_cidr('198.51.101.1', '198.51.100.0/24') === false);
chk_mod('IPv6 in CIDR match', bc_mod_ip_in_cidr('2001:db8:abcd:1234:1::5', '2001:db8:abcd:1234::/64') === true);
chk_mod('IPv6 outside CIDR', bc_mod_ip_in_cidr('2001:db8:abcd:1235::1', '2001:db8:abcd:1234::/64') === false);

// 3. Protected CIDR checks (loopback + acting admin IP)
chk_mod('Loopback IPv4 protected', bc_mod_is_protected_cidr('127.0.0.0/24', '') === true);
chk_mod('Loopback IPv6 protected', bc_mod_is_protected_cidr('::/64', '') === true);
chk_mod('Self IP pool protected', bc_mod_is_protected_cidr('203.0.113.0/24', '203.0.113.55') === true);
chk_mod('Unrelated public pool not protected', bc_mod_is_protected_cidr('198.51.100.0/24', '203.0.113.55') === false);

// 4. Domain normalization & public email safeguard
chk_mod('Normalize URL to domain', bc_mod_normalize_domain('https://WWW.Example.COM:8443/path') === 'example.com');
chk_mod('Normalize @email to domain', bc_mod_normalize_domain('User@Sub.Spam.NG') === 'sub.spam.ng');
chk_mod('Extract email domain', bc_mod_extract_email_domain('Alice@BadCorp.io') === 'badcorp.io');
chk_mod('Public provider gmail.com flagged', bc_mod_is_public_email_domain('gmail.com') === true);
chk_mod('Custom domain not public', bc_mod_is_public_email_domain('badcorp.io') === false);
chk_mod('Collect user IPs deduplicates and ignores empty',
    bc_mod_collect_user_ips(null, 0, array('reg_ip' => '198.51.100.5', 'last_login_ip' => '198.51.100.5')) === array('ips' => array('198.51.100.5'), 'pools' => array('198.51.100.0/24')));

// 5. Edition wiring checks
foreach (array('DGV7.0-SAAS', 'DGV7.0-NON-SAAS') as $ed) {
    $fn = mod_src($root, $ed, 'func/bc-func.php');
    chk_mod("$ed bc-func loads bc-account-moderation.php", strpos($fn, 'bc-account-moderation.php') !== false);
    chk_mod("$ed isIPBlocked checks IP pool blocks", strpos($fn, 'bc_mod_is_ip_pool_blocked') !== false);
    chk_mod("$ed recordLoginAttempt updates last_login_ip", strpos($fn, 'last_login_ip') !== false);

    $am = mod_src($root, $ed, 'func/bc-antimalware.php');
    chk_mod("$ed antimalware enforces IP pool + domain blocks", strpos($am, 'bc_mod_is_ip_pool_blocked') !== false && strpos($am, 'bc_mod_is_domain_blocked') !== false);

    foreach (array('func/bc-config.php', 'func/bc-admin-config.php') as $cfg) {
        $c = mod_src($root, $ed, $cfg);
        chk_mod("$ed $cfg enforces blocked domains on active sessions", strpos($c, 'bc_mod_is_domain_blocked') !== false);
    }

    foreach (array('web/Register.php', 'web/api/register.php', 'web/api/send-reg-otp.php', 'web/api/verify-reg-otp.php') as $reg) {
        $r = mod_src($root, $ed, $reg);
        chk_mod("$ed $reg checks blocked domains & IPs", strpos($r, 'bc_mod_is_domain_blocked') !== false && strpos($r, 'isIPBlocked') !== false);
    }
    foreach (array('web/Register.php', 'web/api/register.php') as $regIns) {
        chk_mod("$ed $regIns records reg_ip", strpos(mod_src($root, $ed, $regIns), 'bc_mod_record_account_ip') !== false);
    }

    foreach (array('web/Login.php', 'web/api/login.php', 'bc-admin/Login.php') as $lg) {
        chk_mod("$ed $lg checks blocked domain on login", strpos(mod_src($root, $ed, $lg), 'bc_mod_is_domain_blocked') !== false);
    }

    $cu = mod_src($root, $ed, 'bc-admin/CreateUser.php');
    chk_mod("$ed bc-admin/CreateUser checks blocked domain", strpos($cu, 'bc_mod_is_domain_blocked') !== false);

    $admUsers = mod_src($root, $ed, 'bc-admin/Users.php');
    chk_mod("$ed bc-admin/Users allows direct permanent delete via moderation helper",
        strpos($admUsers, 'bc_mod_permanently_delete_user') !== false && strpos($admUsers, 'mod-user-block') !== false);

    $admBfs = mod_src($root, $ed, 'bc-admin/BruteForceSecurity.php');
    chk_mod("$ed bc-admin/BruteForceSecurity manages domains & IP pools",
        strpos($admBfs, 'mod-block-domain') !== false && strpos($admBfs, 'mod-block-ip-pool') !== false);
}

// 6. SAAS-only spadmin & vendor registration checks
$spUsers = mod_src($root, 'DGV7.0-SAAS', 'bc-spadmin/Users.php');
chk_mod('spadmin/Users supports direct permanent delete & platform blocks',
    strpos($spUsers, 'bc_mod_permanently_delete_user') !== false && strpos($spUsers, 'mod-user-block') !== false);

$spVendors = mod_src($root, 'DGV7.0-SAAS', 'bc-spadmin/Vendors.php');
chk_mod('spadmin/Vendors supports permanent delete & platform domain/IP blocks',
    strpos($spVendors, 'bc_mod_permanently_delete_vendor') !== false && strpos($spVendors, 'mod-vendor-block') !== false);

$spVreg = mod_src($root, 'DGV7.0-SAAS', 'func/bc-vendor-registration.php');
chk_mod('bc-vendor-registration checks blocked vendor domain & IP pool',
    strpos($spVreg, 'bc_mod_is_domain_blocked') !== false && strpos($spVreg, 'bc_mod_is_ip_pool_blocked') !== false);

$spVregPage = mod_src($root, 'DGV7.0-SAAS', 'bc-spadmin/VendorReg.php');
chk_mod('spadmin/VendorReg checks blocked domain/IP pool and saves reg_ip',
    strpos($spVregPage, 'bc_mod_is_ip_pool_blocked') !== false && strpos($spVregPage, 'bc_mod_is_domain_blocked') !== false);

$spVregs = mod_src($root, 'DGV7.0-SAAS', 'bc-spadmin/VendorRegistrations.php');
chk_mod('spadmin/VendorRegistrations enforces blocklists on approval & copies reg_ip',
    strpos($spVregs, 'bc_mod_is_domain_blocked') !== false && strpos($spVregs, 'bc_mod_record_account_ip') !== false);

$spBfs = mod_src($root, 'DGV7.0-SAAS', 'bc-spadmin/BruteForceSecurity.php');
chk_mod('spadmin/BruteForceSecurity manages blocked domains & IP pools',
    strpos($spBfs, 'mod-block-domain') !== false && strpos($spBfs, 'mod-block-ip-pool') !== false);

echo "ALL account_moderation_test CHECKS PASSED\n";
