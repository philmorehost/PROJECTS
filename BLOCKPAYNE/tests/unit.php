<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\AccountSecurity;
use App\Services\BitcoinHDWalletService;
use App\Services\BlockchainNodeService;
use App\Services\KycService;
use App\Services\LicenseService;
use App\Services\PayhubService;
use App\Support\DynamicBrand;
use App\Support\PrivateCrypto;
use App\Support\QrCode;
use App\Support\Settings;
use App\Support\WebhookTarget;

$passed = 0;
$failed = 0;

function assert_check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS [unit] {$name}\n";
    } else {
        $failed++;
        echo "FAIL [unit] {$name}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

$hd = new BitcoinHDWalletService();

// 1. Official BIP84 Test Vector (zpub -> bc1q...)
$bip84Zpub = 'zpub6rFR7y4Q2AijBEqTUquhVz398htDFrtymD9xYYfG1m4wAcvPhXNfE3EfH1r1ADqtfSdVCToUG868RvUUkgDKf31mGDtKsAYz2oz2AGutZYs';
$addr0 = $hd->deriveAddress($bip84Zpub, 0, 'BTC');
$addr1 = $hd->deriveAddress($bip84Zpub, 1, 'BTC');

assert_check(
    'BIP84 zpub external address m/0/0 matches official Bitcoin vector',
    $addr0 === 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu',
    "got {$addr0}"
);
assert_check(
    'BIP84 zpub external address m/0/1 matches official Bitcoin vector',
    $addr1 === 'bc1qnjg0jd8228aq7egyzacy8cys3knf9xvrerkf9g',
    "got {$addr1}"
);

// 2. Multi-coin non-custodial derivation (LTC, BCH, ETH, USDT-TRC20)
$ltcAddr = $hd->deriveAddress($bip84Zpub, 0, 'LTC');
$bchAddr = $hd->deriveAddress($bip84Zpub, 0, 'BCH');
$ethAddr = $hd->deriveAddress($bip84Zpub, 0, 'ETH');
$trcAddr = $hd->deriveAddress($bip84Zpub, 0, 'USDT-TRC20');

assert_check('LTC Bech32 derived address valid', str_starts_with($ltcAddr, 'ltc1q') && BitcoinHDWalletService::isValidAddress('LTC', $ltcAddr), $ltcAddr);
assert_check('BCH CashAddr derived address valid', str_starts_with($bchAddr, 'bitcoincash:q') && BitcoinHDWalletService::isValidAddress('BCH', $bchAddr), $bchAddr);
assert_check('ETH EIP-55 derived address valid', preg_match('/^0x[0-9a-fA-F]{40}$/', $ethAddr) === 1 && $ethAddr !== strtolower($ethAddr), $ethAddr);
assert_check('USDT-TRC20 Base58Check Tron derived address valid', str_starts_with($trcAddr, 'T') && strlen($trcAddr) === 34 && count_chars($trcAddr, 3) !== '', $trcAddr);

// 3. Keccak-256 standard test vectors
$kEmpty = bin2hex(BitcoinHDWalletService::keccak256(''));
$kAbc   = bin2hex(BitcoinHDWalletService::keccak256('abc'));
assert_check('Keccak-256("") matches canonical Ethereum hash', $kEmpty === 'c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470', $kEmpty);
assert_check('Keccak-256("abc") matches canonical Ethereum hash', $kAbc === '4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45', $kAbc);

// 4. Rejects xprv private keys
$rejectedXprv = !BitcoinHDWalletService::isExtendedPubKey('xprv9s21ZrQH143K3QTDL4LXw2F7HEK3wJUD2nW2nRk4stbPy6cq3jPPqjiChkVvvNKmPGJxWUtg6LnF5kejMRNNU3TGtRBeJgk33yuGBxrMPHi');
assert_check('Extended key validator strictly rejects private xprv keys', $rejectedXprv);

// 5. Dynamic First-Letter SVG Logo & Favicon
assert_check('DynamicBrand extracts first letter accurately', DynamicBrand::firstLetter('PayneX Gateway') === 'P');
$svg = DynamicBrand::faviconSvg('BlockPayne', '#10b981');
assert_check('DynamicBrand renders valid SVG with first letter', str_contains($svg, '<svg') && str_contains($svg, '>B</text>'));

// 6. Self-contained ISO QR Code SVG generator
$qr = QrCode::svg('bitcoin:bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu?amount=0.0025');
assert_check('QrCode::svg generates crisp path-based SVG', str_contains($qr, '<svg') && str_contains($qr, '<path d="M'));

// 7. Payhub HMAC-SHA256 Webhook verification
$payhub = new PayhubService();
$sampleBody = '{"event":"charge.success","data":{"reference":"PH_123","status":"success"}}';
$secret = 'sk_live_testsecret999';
$validSig = hash_hmac('sha256', $sampleBody, $secret);
assert_check('Payhub webhook accepts valid HMAC-SHA256 signature', $payhub->verifyWebhookSignature($sampleBody, $validSig, $secret));
assert_check('Payhub webhook rejects tampered body', !$payhub->verifyWebhookSignature($sampleBody . ' ', $validSig, $secret));

// 8. License Manager contract & domain normalization
assert_check('LicenseService normalizes https://www.pay.example.com:8443/', LicenseService::normalizeDomain('https://www.pay.example.com:8443/') === 'pay.example.com');
assert_check('License cannot save a domain containing userinfo or an injected URL',
    LicenseService::normalizeDomain('evil@example.com') === ''
    && LicenseService::normalizeDomain("https://bad.example.com\r\nHost:evil.test") === '');
assert_check('LicenseService sanitizes zero-width & surrounding whitespace on keys', LicenseService::sanitizeKey(" \u{200B}BP-KEY-123\r\n ") === 'BP-KEY-123');
assert_check('LicenseService accepts numeric status 1 (including UTF-8 BOM)', LicenseService::interpretResponse("\xEF\xBB\xBF{\"status\":1,\"message\":\"License is valid.\"}", 'example.com')['valid'] === true);
assert_check('LicenseService rejects status 0', LicenseService::interpretResponse('{"status":0,"message":"Invalid"}', 'example.com')['valid'] === false);
assert_check('LicenseService rejects suspended status', LicenseService::interpretResponse('{"status":"suspended"}', 'example.com')['valid'] === false);
assert_check('LicenseService fails closed on malformed JSON', LicenseService::interpretResponse('not-json', 'example.com')['valid'] === false);
$streamStatus = new \ReflectionMethod(LicenseService::class, 'streamHttpStatus');
assert_check('License stream transport distinguishes actual HTTP errors from a valid JSON body',
    $streamStatus->invoke(null, ['HTTP/1.1 403 Forbidden']) === 403
    && $streamStatus->invoke(null, ['HTTP/2 200 OK']) === 200
    && $streamStatus->invoke(null, []) === 0);
assert_check('Merchant webhooks require public HTTPS, not localhost, private IP or userinfo',
    WebhookTarget::isValid('https://merchant.example.com/payments/webhook')
    && !WebhookTarget::isValid('http://merchant.example.com/payments/webhook')
    && !WebhookTarget::isValid('https://127.0.0.1/admin')
    && !WebhookTarget::isValid('https://169.254.169.254/metadata')
    && !WebhookTarget::isValid('https://[::1]/admin')
    && !WebhookTarget::isValid('https://merchant.example.com@127.0.0.1/')
    && !WebhookTarget::isValid('https://internal.local/')
    && WebhookTarget::curlResolution('https://127.0.0.1/admin') === null
    && WebhookTarget::curlResolution('https://8.8.8.8/hook') === '');

// 9. PIN, authenticator and private document security
assert_check('PIN rejects short, repeated and sequential patterns', !AccountSecurity::validPin('123456') && !AccountSecurity::validPin('121212') && !AccountSecurity::validPin('1234567') && AccountSecurity::validPin('382749'));
$rfcSecret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // RFC 6238 SHA-1 seed, 20 ASCII bytes
assert_check('RFC 6238 6-digit TOTP time=59 matches 287082', AccountSecurity::totp($rfcSecret, 59) === '287082');
assert_check('Authenticator rejects non-numeric and expired codes', AccountSecurity::matchingTotpStep($rfcSecret, 'nototp', 59) === null && AccountSecurity::matchingTotpStep($rfcSecret, '287082', 180) === null);
$encrypted = PrivateCrypto::encrypt('identity-document-private', 'kyc:1:id');
assert_check('Private data encrypts and roundtrips with the PHP-WASM authenticated test shim', PrivateCrypto::decrypt($encrypted, 'kyc:1:id') === 'identity-document-private' && !str_contains($encrypted, 'identity-document-private'));
$blob = base64_decode($encrypted, true);
$blob[30] = chr(ord($blob[30]) ^ 1);
$tamperRejected = false;
try { PrivateCrypto::decrypt(base64_encode($blob), 'kyc:1:id'); } catch (\Throwable) { $tamperRejected = true; }
assert_check('Modified ciphertext fails authenticated decryption', $tamperRejected);
$wrongContextRejected = false;
try { PrivateCrypto::decrypt($encrypted, 'kyc:2:id'); } catch (\Throwable) { $wrongContextRejected = true; }
assert_check('Encrypted identity document cannot be swapped to another user', $wrongContextRejected);
$pdf = "%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\n%%EOF";
assert_check('ID accepts PDF but selfie refuses PDFs and SVG', KycService::detectDocument($pdf) === 'application/pdf' && KycService::detectDocument($pdf, true) === null && KycService::detectDocument('<svg onload="alert(1)"></svg>', true) === null);

assert_check('Invoice settlement requires the full quoted crypto amount, not a 0.5% discount',
    BlockchainNodeService::meetsInvoiceAmount('10.00000000', '10.00000000')
    && !BlockchainNodeService::meetsInvoiceAmount('9.99999999', '10.00000000')
    && !BlockchainNodeService::meetsInvoiceAmount('9.99900000', '10.00000000')
    && !BlockchainNodeService::meetsInvoiceAmount('1e309', '10.00000000')
    && !BlockchainNodeService::meetsInvoiceAmount('0.00000000', '0.00000000'));

// 10. EVM reconciliation requires a successful, recent, transaction-specific receipt.
$ethHash = '0x' . str_repeat('a', 64);
$ethBlockHash = '0x' . str_repeat('b', 64);
$ethRecipient = '0x' . str_repeat('c', 40);
$ethTime = time() - 30;
$ethTx = ['hash' => $ethHash, 'blockHash' => $ethBlockHash, 'to' => $ethRecipient,
    'value' => '0xde0b6b3a7640000']; // 1 ETH
$ethReceipt = ['transactionHash' => $ethHash, 'blockHash' => $ethBlockHash,
    'blockNumber' => '0x64', 'status' => '0x1', 'logs' => []];
$ethBlock = ['hash' => $ethBlockHash, 'timestamp' => '0x' . dechex($ethTime)];
$verifiedEth = BlockchainNodeService::verifyEvmTransaction('ETH', $ethRecipient, 0.9, $ethTime - 30,
    $ethHash, $ethTx, $ethReceipt, $ethBlock, '0x6f');
assert_check('12-block ETH receipt pays the exact destination after invoice creation',
    $verifiedEth['confirmed'] && abs((float) $verifiedEth['received_amount'] - 1.0) < 0.0000001);
assert_check('ETH receipt fails closed on old block, wrong recipient, failed status or too few blocks',
    !BlockchainNodeService::verifyEvmTransaction('ETH', $ethRecipient, 0.9, $ethTime + 3600,
        $ethHash, $ethTx, $ethReceipt, $ethBlock, '0x6f')['detected']
    && !BlockchainNodeService::verifyEvmTransaction('ETH', '0x' . str_repeat('d', 40), 0.9, $ethTime - 30,
        $ethHash, $ethTx, $ethReceipt, $ethBlock, '0x6f')['detected']
    && !BlockchainNodeService::verifyEvmTransaction('ETH', $ethRecipient, 0.9, $ethTime - 30,
        $ethHash, $ethTx, array_merge($ethReceipt, ['status' => '0x0']), $ethBlock, '0x6f')['detected']
    && !BlockchainNodeService::verifyEvmTransaction('ETH', $ethRecipient, 0.9, $ethTime - 30,
        $ethHash, $ethTx, $ethReceipt, $ethBlock, '0x65')['confirmed']);
$usdtLog = ['address' => '0xdAC17F958D2ee523a2206206994597C13D831ec7',
    'topics' => ['0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
        '0x' . str_repeat('0', 64), '0x' . str_repeat('0', 24) . substr($ethRecipient, 2)],
    'data' => '0x989680']; // 10 USDT, 6 decimals
$usdtReceipt = array_merge($ethReceipt, ['logs' => [$usdtLog]]);
$verifiedUsdt = BlockchainNodeService::verifyEvmTransaction('USDT-ERC20', $ethRecipient, 10, $ethTime - 30,
    $ethHash, $ethTx, $usdtReceipt, $ethBlock, '0x6f');
$wrongToken = array_merge($usdtLog, ['address' => '0x' . str_repeat('d', 40)]);
assert_check('ERC20 verifies USDT contract log and recipient, rejecting same-address fake tokens',
    $verifiedUsdt['confirmed']
    && !BlockchainNodeService::verifyEvmTransaction('USDT-ERC20', $ethRecipient, 10, $ethTime - 30,
        $ethHash, $ethTx, array_merge($ethReceipt, ['logs' => [$wrongToken]]), $ethBlock, '0x6f')['detected']);

echo sprintf("\nUnit Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed > 0) {
    exit(1);
}
