<?php
/**
 * Regression test for:
 *  1) Linking the Android App icon in email templates to the App link configured
 *     by the admin in Account Settings (apk_download_url or android_app_url).
 *  2) Clean, structured, fintech-styled wallet transaction email notifications
 *     (formatted NGN amounts/balances, no escaped HTML tags like <i>, no pipe walls).
 */

$root = dirname(__DIR__);
$editions = ['DGV7.0-SAAS', 'DGV7.0-NON-SAAS'];
$passed = 0;

function ew_check(bool $cond, string $label): void {
    global $passed;
    if (!$cond) {
        throw new RuntimeException("FAIL: $label");
    }
    $passed++;
}

// 1. Edition parity & PHP syntax check
$files = ['func/email-design.php', 'func/bc-email-assets.php', 'func/bc-incident-wallet.php'];
foreach ($files as $rel) {
    $saas = file_get_contents("$root/DGV7.0-SAAS/$rel");
    $nonsaas = file_get_contents("$root/DGV7.0-NON-SAAS/$rel");
    ew_check($saas !== false && $saas === $nonsaas, "edition parity: $rel");
    foreach ($editions as $ed) {
        $ok = true;
        try {
            token_get_all(file_get_contents("$root/$ed/$rel"), TOKEN_PARSE);
        } catch (ParseError $e) {
            $ok = false;
        }
        ew_check($ok, "$ed/$rel passes PHP syntax parse");
    }
}

// php-wasm test mirror only copies PHP/MD/JS files into /host, so seed a tiny PNG
// in the virtual FS if missing and clean it up afterward (real CI has the real PNG).
$iconPath = "$root/DGV7.0-SAAS/asset/google-play-download.png";
$createdVirtualIcon = false;
if (!is_file($iconPath)) {
    @mkdir(dirname($iconPath), 0777, true);
    file_put_contents($iconPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    $createdVirtualIcon = true;
}

// 2. Mock DB for testing bc_email_brand(), mailDesignTemplate(), bc_wallet_notice_email(), bc_email_embed_logo()
if (!class_exists('mysqli', false)) {
    class mysqli {}
}
$GLOBALS['connection_server'] = new mysqli();
$GLOBALS['vendor_id'] = 7;
$GLOBALS['mock_site'] = [
    'site_title' => 'DataGifting',
    'primary_color' => '#a855f7',
    'apk_download_url' => 'https://play.google.com/store/apps/details?id=com.datagifting.app',
    'android_app_url' => '',
];

function mysqli_query($db, $sql) {
    if (strpos($sql, 'SELECT site_title, primary_color, apk_download_url') !== false) {
        return [
            'site_title' => $GLOBALS['mock_site']['site_title'],
            'primary_color' => $GLOBALS['mock_site']['primary_color'],
            'apk_download_url' => $GLOBALS['mock_site']['apk_download_url'],
        ];
    }
    if (strpos($sql, 'SELECT android_app_url FROM sas_site_details') !== false) {
        return ['android_app_url' => $GLOBALS['mock_site']['android_app_url']];
    }
    if (strpos($sql, 'SELECT email, website_url') !== false) {
        return ['email' => 'support@datagifting.example', 'website_url' => 'https://datagifting.example/'];
    }
    return false;
}
function mysqli_fetch_assoc($row) { return $row; }

$_SERVER['HTTP_HOST'] = 'datagifting.example';
require_once "$root/DGV7.0-SAAS/func/email-design.php";

// Case A: Admin configured Play Store link in apk_download_url
$brandA = bc_email_brand();
ew_check($brandA['apk_url'] === 'https://play.google.com/store/apps/details?id=com.datagifting.app',
    'bc_email_brand resolves apk_download_url');
ew_check(strpos($brandA['app_icon_url'], 'https://datagifting.example/asset/google-play-download.png') === 0,
    'bc_email_brand resolves Android App icon PNG URL');
$htmlA = mailDesignTemplate('Notice', 'Hello user', [], true);
ew_check(preg_match('/<a[^>]+href="https:\/\/play\.google\.com\/store\/apps\/details\?id=com\.datagifting\.app"[^>]*>\s*<img[^>]+google-play-download\.png/i', $htmlA) === 1,
    'Android App icon links directly to admin-configured Play Store URL');
ew_check(strpos($htmlA, 'Download the app') !== false,
    'Accessible Download the app link also present');
ew_check(strpos($htmlA, 'display:flex') === false && strpos($htmlA, 'display: flex') === false,
    'Email shell uses no flex layout');
ew_check(strpos($htmlA, 'linear-gradient') === false && strpos($htmlA, 'background-image') === false,
    'Email shell uses no background-image/gradients');

// Case B: Admin left apk_download_url blank and configured android_app_url in settings
$GLOBALS['mock_site']['apk_download_url'] = '';
$GLOBALS['mock_site']['android_app_url'] = '/downloads/datagifting.apk';
$brandB = bc_email_brand();
ew_check($brandB['apk_url'] === 'https://datagifting.example/downloads/datagifting.apk',
    'bc_email_brand falls back to android_app_url when apk_download_url is empty');
$htmlB = mailDesignTemplate('Notice', 'Hello user', [], true);
ew_check(preg_match('/<a[^>]+href="https:\/\/datagifting\.example\/downloads\/datagifting\.apk"[^>]*>\s*<img[^>]+google-play-download\.png/i', $htmlB) === 1,
    'Android App icon links to normalized admin android_app_url');

// Case C: Unsafe app URL rejected and falls back cleanly to /DownloadApp.php
$GLOBALS['mock_site']['apk_download_url'] = 'javascript:alert(1)';
$GLOBALS['mock_site']['android_app_url'] = '';
$brandC = bc_email_brand();
ew_check($brandC['apk_url'] === '', 'unsafe javascript: app URL rejected');
$htmlC = mailDesignTemplate('Notice', 'Hello user', [], true);
ew_check(preg_match('/<a[^>]+href="https:\/\/datagifting\.example\/DownloadApp\.php"[^>]*>\s*<img[^>]+google-play-download\.png/i', $htmlC) === 1,
    'Unset/invalid admin app URL falls back cleanly to /DownloadApp.php');

// Case D: CID embedding of Android App icon via bc_email_embed_logo()
class EwMailer {
    public $items = [];
    function addEmbeddedImage($path, $cid, $name, $enc, $mime) {
        $this->items[] = [$path, $cid, $name, $enc, $mime];
        return true;
    }
}
$mailer = new EwMailer();
$embeddedHtml = bc_email_embed_logo($mailer, $htmlA);
ew_check(strpos($embeddedHtml, 'src="cid:bc-android-app-icon"') !== false,
    'bc_email_embed_logo embeds Android App icon with CID');
ew_check(count($mailer->items) >= 1 && $mailer->items[0][1] === 'bc-android-app-icon' && $mailer->items[0][4] === 'image/png',
    'Embedded Android App icon uses image/png');

// Case E: Wallet transaction email formatting (matching screenshot bug report)
$GLOBALS['mock_site']['apk_download_url'] = 'https://play.google.com/store/apps/details?id=com.datagifting.app';
$notice = bc_wallet_notice_email([
    'direction' => 'credit',
    'label' => 'Refund',
    'reference' => '920683543412198',
    'amount' => '450',
    'charged' => '450',
    'before' => '2009.521711400220199638000000000000',
    'after' => '2459.521711400220199638000000000000',
    'description' => "Refund for Ref:<i>'075012791389644'</i>",
    'status' => 1,
    'firstname' => 'Ade',
]);
ew_check(stripos($notice['subject'], 'Transaction') !== false && strpos($notice['subject'], 'NGN 450.00') !== false,
    'Wallet subject preserves Transaction keyword (for trans_email_enabled) and formatted NGN amount');
ew_check(strpos($notice['body'], "\n") === false,
    'Wallet notice fragment has no raw newlines that become extra <br/> tags');

$rendered = mailDesignTemplate($notice['subject'], $notice['body'], [], true);
ew_check(strpos($rendered, 'REFUND CREDITED') !== false, 'Refund highlight badge rendered');
ew_check(strpos($rendered, '+ NGN 450.00') !== false, 'Formatted signed credit amount rendered');
ew_check(strpos($rendered, 'NGN 2,009.52') !== false && strpos($rendered, 'NGN 2,459.52') !== false,
    'Balances formatted to 2 decimal places with thousands separator');
ew_check(strpos($rendered, '2459.521711') === false, 'Raw 20-decimal float no longer exposed');
ew_check(strpos($rendered, '&lt;i&gt;') === false && strpos($rendered, '<i>') === false,
    'Raw/escaped <i> tags stripped cleanly from description');
ew_check(strpos($rendered, "Refund for Ref:&#039;075012791389644&#039;") !== false || strpos($rendered, "Refund for Ref:&#39;075012791389644&#39;") !== false || strpos($rendered, "Refund for Ref: '075012791389644'") !== false,
    'Clean refund reference description preserved safely');
ew_check(strpos($rendered, '920683543412198') !== false && strpos($rendered, 'Transaction Type') !== false && strpos($rendered, 'Previous Balance') !== false && strpos($rendered, 'New Balance') !== false,
    'Structured receipt rows included');
ew_check(strpos($rendered, '| credit NGN') === false,
    'Old pipe-delimited text wall eliminated');

// Case F: Debit & Pending variants
$debitNotice = bc_wallet_notice_email([
    'direction' => 'debit',
    'label' => 'Data Purchase',
    'reference' => 'TX-9988',
    'charged' => '1500',
    'before' => '3000',
    'after' => '1500',
    'description' => 'MTN 2GB Data',
    'status' => 1,
]);
ew_check(strpos($debitNotice['body'], 'DEBIT RECORDED') !== false && strpos($debitNotice['body'], '- NGN 1,500.00') !== false,
    'Debit variant confirms the wallet debit and formats the negative amount');

$provisionalDebitNotice = bc_wallet_notice_email([
    'direction' => 'debit',
    'label' => 'Data Purchase',
    'reference' => 'TX-PROVISIONAL',
    'charged' => '1270',
    'before' => '4758.52',
    'after' => '3488.52',
    'description' => 'Glo CG Data',
    'status' => 3,
]);
ew_check(strpos($provisionalDebitNotice['body'], 'FAILED') === false && strpos($provisionalDebitNotice['body'], 'Debit recorded') !== false,
    'Provisional purchase failure state cannot mislabel a committed wallet debit as failed');
ew_check(strpos($provisionalDebitNotice['body'], 'final delivery status') !== false,
    'Wallet debit notice distinguishes balance update from service delivery');

$pendingNotice = bc_wallet_notice_email([
    'direction' => 'debit',
    'label' => 'Withdrawal',
    'reference' => 'WD-123',
    'charged' => '5000',
    'before' => '6000',
    'after' => '1000',
    'description' => 'Bank payout',
    'status' => 2,
]);
ew_check(strpos($pendingNotice['body'], 'PENDING') === false && strpos($pendingNotice['body'], 'Debit recorded') !== false,
    'Provisional pending fulfillment state does not override the committed wallet debit status');

// Case G: bc-incident-wallet.php integrates bc_wallet_notice_email in both editions
foreach ($editions as $ed) {
    $walletSrc = file_get_contents("$root/$ed/func/bc-incident-wallet.php");
    ew_check(strpos($walletSrc, 'bc_wallet_notice_email') !== false, "$ed bc-incident-wallet calls bc_wallet_notice_email");
    ew_check(strpos($walletSrc, 'email-design.php') !== false, "$ed bc-incident-wallet requires email-design.php if needed");
}

if ($createdVirtualIcon) {
    @unlink($iconPath);
}

echo "PASS $passed email app link & wallet design checks\n";
