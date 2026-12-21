<?php
$n = 0;
function reg_check($ok, $msg) {
    global $n;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    $n++;
}

$root = dirname(__DIR__);

// 1. Edition parity on Register.php (and bc-registration-otp.js when mirrored)
reg_check(
    file_get_contents($root . '/DGV7.0-SAAS/web/Register.php') === file_get_contents($root . '/DGV7.0-NON-SAAS/web/Register.php'),
    'Edition parity: web/Register.php'
);
if (is_file($root . '/DGV7.0-SAAS/asset/bc-registration-otp.js')) {
    reg_check(
        file_get_contents($root . '/DGV7.0-SAAS/asset/bc-registration-otp.js') === file_get_contents($root . '/DGV7.0-NON-SAAS/asset/bc-registration-otp.js'),
        'Edition parity: asset/bc-registration-otp.js'
    );
}

// 2. Clean-URL normalization helper extraction & unit behavior across both editions
foreach (['SAAS', 'NON-SAAS'] as $edition) {
    $edRoot = $root . '/DGV7.0-' . $edition;
    $cfg = file_get_contents($edRoot . '/func/bc-config.php');
    reg_check(strpos($cfg, 'function bc_config_normalized_uri_path') !== false, "$edition bc-config defines bc_config_normalized_uri_path");
    reg_check(strpos($cfg, '$current_uri = bc_config_normalized_uri_path();') !== false, "$edition bc-config uses bc_config_normalized_uri_path for public_pages");
    reg_check(strpos($cfg, '$bc_blk_uri = bc_config_normalized_uri_path();') !== false, "$edition bc-config uses bc_config_normalized_uri_path for lockout check");

    // Extract function once under a unique name per edition to test behavior directly
    reg_check(
        preg_match('/if \(!function_exists\(\'bc_config_normalized_uri_path\'\)\) \{\s*(function bc_config_normalized_uri_path\(\):\s*string\s*\{.*?\n    \})\n\}/s', $cfg, $m) === 1,
        "$edition bc_config_normalized_uri_path body extractable"
    );
    $fnName = 'test_norm_' . strtolower(str_replace('-', '_', $edition));
    $fnCode = str_replace('bc_config_normalized_uri_path', $fnName, $m[1]);
    eval($fnCode);

    $_SERVER['REQUEST_URI'] = '/web/Register?referral=alice';
    $_SERVER['SCRIPT_NAME'] = '/web/Register.php';
    reg_check($fnName() === '/web/Register.php', "$edition normalizes clean /web/Register");

    $_SERVER['REQUEST_URI'] = '/web/SecurityPIN';
    $_SERVER['SCRIPT_NAME'] = '/web/SecurityPIN.php';
    reg_check($fnName() === '/web/SecurityPIN.php', "$edition normalizes clean /web/SecurityPIN");

    $_SERVER['REQUEST_URI'] = '/web/OtherPath';
    $_SERVER['SCRIPT_NAME'] = '/web/Register.php';
    reg_check($fnName() === '/web/OtherPath', "$edition does not rewrite mismatched clean path");

    $_SERVER['REQUEST_URI'] = '/web/Register.php?foo=bar';
    $_SERVER['SCRIPT_NAME'] = '/web/Register.php';
    reg_check($fnName() === '/web/Register.php', "$edition preserves .php path");

    // 3. Register.php & API endpoint invariants
    $regPhp = file_get_contents($edRoot . '/web/Register.php');
    reg_check(strpos($regPhp, 'session_regenerate_id(true);') !== false, "$edition Register.php regenerates session on immediate login");
    reg_check(strpos($regPhp, 'id="otp-verify-btn" type="button"') !== false, "$edition Register.php renders explicit Verify button");
    reg_check(strpos($regPhp, 'window.__bcRegOtpBound') !== false, "$edition Register.php guards early form submit");
    reg_check(
        preg_match('/<input class="otp-digit"[^>]*autocomplete="one-time-code"/', $regPhp, $firstBox) === 1
        && strpos($firstBox[0], 'maxlength="1"') === false,
        "$edition Register.php allows multi-digit one-time-code autofill on first OTP box"
    );

    foreach (['/web/api/send-reg-otp.php', '/web/api/verify-reg-otp.php'] as $apiRel) {
        $apiSrc = file_get_contents($edRoot . $apiRel);
        reg_check(
            strpos($apiSrc, "\$next_rel = '/web/' . ltrim(str_replace('/web/', '', \$next_url), '/');") !== false,
            "$edition $apiRel emits explicit /web/ redirect"
        );
    }
}

// 4. SAAS VendorReg.php UX fixes
$vreg = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/VendorReg.php');
reg_check(
    strpos($vreg, "Email verified! Complete your vendor registration below within 10 minutes.") !== false,
    'VendorReg.php flashes confirmation after verify-vendor-code'
);
reg_check(
    strpos($vreg, '<?php if(!$vreg_mailbox): ?>') !== false && strpos($vreg, 'alert alert-success') !== false,
    'VendorReg.php hides OTP cards and shows verified banner once mailbox is verified'
);

echo "$n registration clean-URL & UX regression checks passed\n";
