<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\PrivateCrypto;
use App\Support\Security;
use App\Support\Settings;
use PDO;

/** Private, encrypted KYC/KYB submissions with manual admin review. */
final class KycService
{
    private const DIR = BP_STORAGE . '/kyc';
    private const MAX_BYTES = 5242880; // 5 MiB per file

    public static function ensureStorageDirectory(): void
    {
        $storageDir = BP_STORAGE;
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0700, true);
        }
        $storageHtaccess = $storageDir . '/.htaccess';
        if (!file_exists($storageHtaccess)) {
            @file_put_contents($storageHtaccess, "Deny from all\nOptions -Indexes\n");
        }
        $storageIndex = $storageDir . '/index.html';
        if (!file_exists($storageIndex)) {
            @file_put_contents($storageIndex, "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body><h1>Directory Access Forbidden</h1></body></html>");
        }

        $kycDir = self::DIR;
        if (!is_dir($kycDir)) {
            @mkdir($kycDir, 0700, true);
        }
        $kycHtaccess = $kycDir . '/.htaccess';
        if (!file_exists($kycHtaccess)) {
            @file_put_contents($kycHtaccess, "Deny from all\nOptions -Indexes\n");
        }
        $kycIndex = $kycDir . '/index.html';
        if (!file_exists($kycIndex)) {
            @file_put_contents($kycIndex, "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body><h1>Directory Access Forbidden</h1></body></html>");
        }
    }

    public static function ensureKycSchema(?PDO $pdo = null): void
    {
        $conn = $pdo ?? Database::connection();
        Database::ensureSecuritySchema($conn);
        try {
            if (Database::isPostgres($conn)) {
                $conn->exec('ALTER TABLE merchant_kyc ADD COLUMN IF NOT EXISTS scan_status VARCHAR(20) DEFAULT \'unscanned\'');
                $conn->exec('ALTER TABLE merchant_kyc ADD COLUMN IF NOT EXISTS scan_summary TEXT NULL');
                $conn->exec('ALTER TABLE merchant_kyc ADD COLUMN IF NOT EXISTS scanned_at TIMESTAMP NULL');
            } else {
                try {
                    if (!$conn->query("SHOW COLUMNS FROM `merchant_kyc` LIKE 'scan_status'")->fetch()) {
                        $conn->exec("ALTER TABLE `merchant_kyc` ADD COLUMN `scan_status` VARCHAR(20) DEFAULT 'unscanned'");
                        $conn->exec("ALTER TABLE `merchant_kyc` ADD COLUMN `scan_summary` TEXT NULL");
                        $conn->exec("ALTER TABLE `merchant_kyc` ADD COLUMN `scanned_at` TIMESTAMP NULL");
                    }
                } catch (\Throwable) {}
            }
        } catch (\Throwable) {}
    }

    public static function status(int $userId): string
    {
        Database::ensureSecuritySchema();
        $stmt = Database::connection()->prepare('SELECT status FROM merchant_kyc WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (string) ($stmt->fetchColumn() ?: 'not_submitted');
    }

    /** @return array<string,mixed> */
    public static function summary(int $userId): array
    {
        $stmt = Database::connection()->prepare('SELECT entity_type, legal_name, registration_number, document_type, document_file, selfie_file, business_file, status, review_note, submitted_at, reviewed_at FROM merchant_kyc WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return ['status' => 'not_submitted'];
        }
        $row['has_id'] = !empty($row['document_file']);
        $row['has_selfie'] = !empty($row['selfie_file']);
        $row['has_business'] = !empty($row['business_file']);
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public static function forAdmin(array $admin): array
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            return [];
        }
        self::ensureKycSchema();
        $stmt = Database::connection()->query(
            "SELECT k.user_id, u.name, u.email, u.parent_user_id, k.entity_type, k.legal_name, k.registration_number,
                    k.document_type, k.document_file, k.selfie_file, k.business_file,
                    k.status, k.review_note, k.submitted_at, k.reviewed_at,
                    k.scan_status, k.scan_summary, k.scanned_at
             FROM merchant_kyc k JOIN users u ON u.id = k.user_id
             ORDER BY k.submitted_at DESC LIMIT 100"
        );
        $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
        foreach ($rows as &$r) {
            $r['has_id'] = !empty($r['document_file']);
            $r['has_selfie'] = !empty($r['selfie_file']);
            $r['has_business'] = !empty($r['business_file']);
            $r['id_preview_url'] = bp_url("kyc/file/{$r['user_id']}/id?preview=1");
            $r['selfie_preview_url'] = bp_url("kyc/file/{$r['user_id']}/selfie?preview=1");
            $r['business_preview_url'] = !empty($r['business_file']) ? bp_url("kyc/file/{$r['user_id']}/business?preview=1") : null;
            $r['scan_status'] = !empty($r['scan_status']) ? $r['scan_status'] : 'unscanned';
            $r['scan_summary'] = (string) ($r['scan_summary'] ?? '');
            $r['scanned_at'] = !empty($r['scanned_at']) ? date('M j, Y H:i', strtotime((string) $r['scanned_at'])) : '';
            unset($r['document_file'], $r['selfie_file'], $r['business_file']);

            $r['is_subaccount'] = !empty($r['parent_user_id']);
            if (!empty($r['parent_user_id'])) {
                $pStmt = Database::connection()->prepare("SELECT name, email FROM users WHERE id = ? LIMIT 1");
                $pStmt->execute([(int) $r['parent_user_id']]);
                $pRow = $pStmt->fetch();
                if ($pRow) {
                    $r['parent_merchant_name'] = $pRow['name'];
                }
            }
        }
        unset($r);
        return $rows;
    }

    public static function cameraNonce(int $userId): string
    {
        Security::startSession();
        if ((int) ($_SESSION['bp_camera_uid'] ?? 0) !== $userId
            || time() - (int) ($_SESSION['bp_camera_at'] ?? 0) > 900
            || empty($_SESSION['bp_camera_nonce'])) {
            $_SESSION['bp_camera_uid'] = $userId;
            $_SESSION['bp_camera_nonce'] = bin2hex(random_bytes(24));
            $_SESSION['bp_camera_at'] = time();
        }
        return (string) $_SESSION['bp_camera_nonce'];
    }

    /**
     * Validate real file bytes, not extensions or browser-provided MIME.
     * PDF is allowed only for ID/business documents and always served as a download.
     *
     * @return string|null Detected MIME, or null when invalid
     */
    public static function detectDocument(string $bytes, bool $selfie = false): ?string
    {
        if (strlen($bytes) < 32 || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        if (!$selfie && str_starts_with($bytes, '%PDF-')) {
            return 'application/pdf';
        }
        $mime = null;
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            $mime = 'image/jpeg';
        } elseif (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            $mime = 'image/png';
        }
        if ($mime === null) {
            return null;
        }
        // Fail closed if the host cannot inspect image dimensions and actual MIME.
        if (!function_exists('getimagesizefromstring')) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || ($info['mime'] ?? '') !== $mime
            || (int) $info[0] < ($selfie ? 160 : 64) || (int) $info[1] < ($selfie ? 160 : 64)
            || (int) $info[0] > 6000 || (int) $info[1] > 6000) {
            return null;
        }
        return $mime;
    }

    /** @param array<string,mixed> $file */
    private static function uploadedBytes(array $file, bool $selfie): ?string
    {
        $tmp = (string) ($file['tmp_name'] ?? '');
        $isUploaded = is_uploaded_file($tmp) || (in_array(php_sapi_name(), ['cli', 'embed'], true) && file_exists($tmp));
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || (int) ($file['size'] ?? 0) > self::MAX_BYTES
            || $tmp === ''
            || !$isUploaded) {
            return null;
        }
        $bytes = @file_get_contents($tmp, false, null, 0, self::MAX_BYTES + 1);
        return is_string($bytes) && self::detectDocument($bytes, $selfie) !== null ? $bytes : null;
    }

    public static function store(int $userId, string $kind, string $bytes): string
    {
        self::ensureStorageDirectory();
        $name = bin2hex(random_bytes(20)) . '.bin';
        $blob = PrivateCrypto::encrypt($bytes, "kyc:{$userId}:{$kind}");
        $path = self::DIR . '/' . $name;
        if (@file_put_contents($path, $blob, LOCK_EX) !== strlen($blob)) {
            @unlink($path);
            throw new \RuntimeException('Could not securely save identity document.');
        }
        @chmod($path, 0600);
        return $name;
    }

    public static function remove(?string $name): void
    {
        if (is_string($name) && preg_match('/\A[a-f0-9]{40}\.bin\z/D', $name)) {
            @unlink(self::DIR . '/' . $name);
        }
    }

    /**
     * Copy approved KYC credentials from a source user (e.g. Master Account) to a target user (e.g. Sub-Account).
     *
     * @param int $sourceUserId
     * @param int $targetUserId
     * @param array<string, mixed> $viewer
     * @return array{ok: bool, error?: string}
     */
    public static function copyKyc(int $sourceUserId, int $targetUserId, array $viewer): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM merchant_kyc WHERE user_id = ? LIMIT 1');
        $stmt->execute([$sourceUserId]);
        $source = $stmt->fetch();
        if (!is_array($source) || ($source['status'] ?? '') !== 'approved') {
            return ['ok' => false, 'error' => 'Primary Master Account does not have approved KYC/KYB records.'];
        }

        $idDoc = self::documentForUser($viewer, $sourceUserId, 'id');
        $selfieDoc = self::documentForUser($viewer, $sourceUserId, 'selfie');
        if ($idDoc === null || empty($idDoc['bytes']) || $selfieDoc === null || empty($selfieDoc['bytes'])) {
            return ['ok' => false, 'error' => 'Could not decrypt primary master identity documents.'];
        }

        $bizDoc = !empty($source['business_file']) ? self::documentForUser($viewer, $sourceUserId, 'business') : null;

        $stored = [];
        try {
            $stored['id'] = self::store($targetUserId, 'id', $idDoc['bytes']);
            $stored['selfie'] = self::store($targetUserId, 'selfie', $selfieDoc['bytes']);
            if ($bizDoc !== null && !empty($bizDoc['bytes'])) {
                $stored['business'] = self::store($targetUserId, 'business', $bizDoc['bytes']);
            }

            Database::upsert('merchant_kyc', [
                'user_id'             => $targetUserId,
                'entity_type'         => (string) ($source['entity_type'] ?? 'business'),
                'legal_name'          => (string) ($source['legal_name'] ?? 'Verified Entity'),
                'registration_number' => $source['registration_number'] ?? null,
                'document_type'       => (string) ($source['document_type'] ?? 'passport'),
                'document_file'       => $stored['id'],
                'selfie_file'         => $stored['selfie'],
                'business_file'       => $stored['business'] ?? null,
                'status'              => 'approved',
                'review_note'         => 'Verified and approved via Primary Master Account identity records',
                'reviewed_by'         => $source['reviewed_by'] ?? $sourceUserId,
                'submitted_at'        => bp_now(),
                'reviewed_at'         => bp_now(),
            ], ['user_id'], ['entity_type', 'legal_name', 'registration_number', 'document_type', 'document_file', 'selfie_file', 'business_file', 'status', 'review_note', 'reviewed_by', 'submitted_at', 'reviewed_at'], $pdo);

            return ['ok' => true];
        } catch (\Throwable $e) {
            foreach ($stored as $f) {
                self::remove($f);
            }
            return ['ok' => false, 'error' => 'Failed to link identity documents: ' . $e->getMessage()];
        }
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $input
     * @param array<string,mixed> $files PHP's actual $_FILES array
     * @return array{ok:bool,error?:string,message?:string}
     */
    public static function submit(array $user, array $input, array $files): array
    {
        if (($user['role'] ?? '') !== 'merchant' || !AccountSecurity::configured($user)) {
            return ['ok' => false, 'error' => 'Complete merchant security setup first.'];
        }
        if (!AccountSecurity::isUnlocked($user)) {
            return ['ok' => false, 'error' => 'Verify your PIN and security code to submit identity documents.', 'security_required' => true];
        }
        Security::startSession();
        $targetUid = (!empty($input['for_master']) && !empty($user['parent_user_id']))
            ? (int) $user['parent_user_id']
            : (int) $user['id'];
        $nonce = $input['camera_nonce'] ?? null;
        $sessionCameraUid = (int) ($_SESSION['bp_camera_uid'] ?? 0);
        $validCameraUid = ($sessionCameraUid === (int) $user['id'] || $sessionCameraUid === $targetUid);
        if (!is_string($nonce) || !is_string($_SESSION['bp_camera_nonce'] ?? null)
            || !$validCameraUid
            || !hash_equals($_SESSION['bp_camera_nonce'], $nonce)
            || time() - (int) ($_SESSION['bp_camera_at'] ?? 0) > 900) {
            return ['ok' => false, 'error' => 'Camera session expired. Reload this page and capture a fresh selfie.'];
        }
        if (empty($input['identity_consent'])) {
            return ['ok' => false, 'error' => 'Consent to identity verification is required.'];
        }
        $entity = (string) ($input['entity_type'] ?? '');
        $type = (string) ($input['document_type'] ?? '');
        $legalName = trim((string) ($input['legal_name'] ?? ''));
        $regNo = trim((string) ($input['registration_number'] ?? ''));
        if (!in_array($entity, ['individual', 'business'], true)
            || !in_array($type, ['drivers_license', 'passport', 'government_id'], true)
            || mb_strlen($legalName) < 2 || mb_strlen($legalName) > 160) {
            return ['ok' => false, 'error' => 'Enter your legal name, account type and valid government ID type.'];
        }
        if ($entity === 'business' && (mb_strlen($regNo) < 3 || mb_strlen($regNo) > 100)) {
            return ['ok' => false, 'error' => 'Business verification requires a valid registration number.'];
        }

        self::ensureKycSchema();
        self::ensureStorageDirectory();

        $idBytes = self::uploadedBytes((array) ($files['identity_document'] ?? []), false);
        $selfieBytes = self::uploadedBytes((array) ($files['selfie'] ?? []), true);
        $businessBytes = $entity === 'business' ? self::uploadedBytes((array) ($files['business_document'] ?? []), false) : null;

        $pdo = Database::connection();
        $existing = null;
        try {
            $prevCheck = $pdo->prepare('SELECT document_file, selfie_file, business_file, status FROM merchant_kyc WHERE user_id = ?');
            $prevCheck->execute([$targetUid]);
            $existing = $prevCheck->fetch();
        } catch (\Throwable) {}

        $hasExistingId = is_array($existing) && !empty($existing['document_file']);
        $hasExistingSelfie = is_array($existing) && !empty($existing['selfie_file']);
        $hasExistingBiz = is_array($existing) && !empty($existing['business_file']);

        if (($idBytes === null && !$hasExistingId)
            || ($selfieBytes === null && !$hasExistingSelfie)
            || ($entity === 'business' && $businessBytes === null && !$hasExistingBiz)) {
            return ['ok' => false, 'error' => 'Upload a valid ID (JPG/PNG/PDF, max 5 MB) and capture a clear camera selfie (JPG/PNG, max 5 MB). Business accounts also need a registration certificate.'];
        }

        $uid = $targetUid;
        $pdo = Database::connection();
        $stored = [];
        $old = null;
        try {
            $pdo->beginTransaction();
            $prev = $pdo->prepare('SELECT document_file, selfie_file, business_file, status FROM merchant_kyc WHERE user_id = ? FOR UPDATE');
            $prev->execute([$uid]);
            $old = $prev->fetch();
            if (is_array($old) && $old['status'] === 'approved') {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Identity already approved. Contact support to make changes.'];
            }
            $stored['id'] = $idBytes !== null ? self::store($uid, 'id', $idBytes) : ($old['document_file'] ?? null);
            $stored['selfie'] = $selfieBytes !== null ? self::store($uid, 'selfie', $selfieBytes) : ($old['selfie_file'] ?? null);
            if ($entity === 'business') {
                $stored['business'] = $businessBytes !== null ? self::store($uid, 'business', $businessBytes) : ($old['business_file'] ?? null);
            }
            Database::upsert('merchant_kyc', [
                'user_id' => $uid,
                'entity_type' => $entity,
                'legal_name' => $legalName,
                'registration_number' => $entity === 'business' ? $regNo : null,
                'document_type' => $type,
                'document_file' => $stored['id'],
                'selfie_file' => $stored['selfie'],
                'business_file' => $stored['business'] ?? null,
                'status' => 'pending',
                'scan_status' => 'unscanned',
                'scan_summary' => null,
                'scanned_at' => null,
                'review_note' => null,
                'reviewed_by' => null,
                'submitted_at' => bp_now(),
                'reviewed_at' => null,
            ], ['user_id'], ['entity_type', 'legal_name', 'registration_number', 'document_type', 'document_file', 'selfie_file', 'business_file', 'status', 'scan_status', 'scan_summary', 'scanned_at', 'review_note', 'reviewed_by', 'submitted_at', 'reviewed_at'], $pdo);
            $pdo->commit();
        } catch (\Throwable) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($stored as $name) {
                if ($name !== ($old['document_file'] ?? null) && $name !== ($old['selfie_file'] ?? null) && $name !== ($old['business_file'] ?? null)) {
                    self::remove($name);
                }
            }
            return ['ok' => false, 'error' => 'Could not save identity documents securely. Contact the administrator.'];
        }
        if (is_array($old)) {
            if ($idBytes !== null && !empty($old['document_file'])) {
                self::remove($old['document_file']);
            }
            if ($selfieBytes !== null && !empty($old['selfie_file'])) {
                self::remove($old['selfie_file']);
            }
            if ($businessBytes !== null && !empty($old['business_file'])) {
                self::remove($old['business_file']);
            }
        }
        unset($_SESSION['bp_camera_uid'], $_SESSION['bp_camera_nonce'], $_SESSION['bp_camera_at']);
        NotificationService::notifyAdmins('Identity review requested', 'Merchant #' . $uid . ' submitted KYC/KYB documents for review. Log into the admin dashboard.', 'admin_alert');
        return ['ok' => true, 'message' => 'Identity submitted securely. Documents stored in private encrypted storage outside public access. An administrator will review your application before payment operations are enabled.'];
    }

    /** @return array{ok:bool,error?:string,message?:string} */
    public static function review(array $admin, int $merchantId, string $decision, string $reason): array
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            return ['ok' => false, 'error' => 'Admin security verification is required.'];
        }
        $isBan = in_array($decision, ['reject_and_ban', 'rejected_and_banned', 'reject_ban'], true);
        $normDecision = ($decision === 'approved') ? 'approved' : 'rejected';
        if (!in_array($decision, ['approved', 'rejected', 'reject_and_ban', 'rejected_and_banned', 'reject_ban'], true)) {
            return ['ok' => false, 'error' => 'Invalid identity decision.'];
        }
        if ($normDecision === 'rejected' && (mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 500)) {
            return ['ok' => false, 'error' => 'Provide a short rejection reason for the merchant.'];
        }
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            // Lock the exact submission while validating its encrypted files. A merchant
            // cannot replace documents between review and the admin's decision.
            $pending = $pdo->prepare("SELECT k.entity_type, k.status FROM merchant_kyc k
                JOIN users u ON u.id = k.user_id WHERE k.user_id = ? AND u.role = 'merchant' FOR UPDATE");
            $pending->execute([$merchantId]);
            $row = $pending->fetch();
            if (!is_array($row) || $row['status'] !== 'pending') {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Only pending merchant submissions can be reviewed.'];
            }
            if ($decision === 'approved') {
                $required = $row['entity_type'] === 'business' ? ['id', 'selfie', 'business'] : ['id', 'selfie'];
                foreach ($required as $kind) {
                    if (self::documentForAdmin($admin, $merchantId, $kind) === null) {
                        $pdo->rollBack();
                        return ['ok' => false, 'error' => 'Identity files are missing or corrupted. Ask the merchant to resubmit.'];
                    }
                }
            }
            $upd = $pdo->prepare("UPDATE merchant_kyc SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = ? WHERE user_id = ? AND status = 'pending'");
            $upd->execute([$normDecision, $normDecision === 'rejected' ? trim($reason) : null, (int) $admin['id'], bp_now(), $merchantId]);
            if ($upd->rowCount() !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Only pending submissions can be reviewed.'];
            }
            $pdo->commit();
        } catch (\Throwable) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Identity review could not be saved. Please retry.'];
        }
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'merchant' LIMIT 1");
        $stmt->execute([$merchantId]);
        $merchant = $stmt->fetch();
        if (is_array($merchant)) {
            if ($decision === 'approved') {
                // Activate merchant account status upon secure admin approval
                $pdo->prepare("UPDATE users SET status = 'active', updated_at = ? WHERE id = ? AND status IN ('pending', 'pending_approval')")
                    ->execute([bp_now(), $merchantId]);

                $stmt->execute([$merchantId]);
                $merchant = $stmt->fetch() ?: $merchant;

                // Credit starter welcome prefund bonus ONLY AFTER secure admin approval (idempotent)
                $welcomeCredit = max(0.0, Settings::float('welcome_credit_usd', 2.00));
                if ($welcomeCredit > 0) {
                    $chkBonus = $pdo->prepare("SELECT COUNT(*) FROM transactions WHERE user_id = ? AND gateway = 'welcome_bonus'");
                    $chkBonus->execute([$merchantId]);
                    if ((int) $chkBonus->fetchColumn() === 0) {
                        $pdo->prepare("UPDATE merchant_balances SET balance = balance + ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'")
                            ->execute([number_format($welcomeCredit, 8, '.', ''), bp_now(), $merchantId]);

                        $pdo->prepare(
                            "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                             VALUES (?, 'prefund_deposit', ?, 'USD', ?, 'welcome_bonus', 'Starter fee credit bonus (Admin Approved)', 'confirmed', ?)"
                        )->execute([
                            $merchantId,
                            number_format($welcomeCredit, 8, '.', ''),
                            'WELCOME-' . $merchantId,
                            bp_now(),
                        ]);
                    }
                }

                AccountSecurity::activateCredentials($merchant);
            } elseif ($isBan) {
                // Ban domain & IP pool, terminate merchant account
                $mEmail = (string) ($merchant['email'] ?? '');
                $domain = '';
                if (strpos($mEmail, '@') !== false) {
                    $domain = strtolower(substr(strrchr($mEmail, '@') ?: '', 1));
                }
                $publicDoms = ['gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'icloud.com', 'proton.me', 'protonmail.com', 'mail.com', 'aol.com'];
                if ($domain !== '' && !in_array($domain, $publicDoms, true)) {
                    $cur = array_filter(array_map('trim', explode(',', \App\Support\Settings::get('blocked_registration_domains', ''))));
                    $cur[] = $domain;
                    \App\Support\Settings::set('blocked_registration_domains', implode(',', array_unique($cur)));
                }

                // Detect IPs from security_logs or fallback to client IP
                $ipList = [];
                try {
                    $ipStmt = $pdo->prepare("SELECT DISTINCT ip_address FROM security_logs WHERE username_attempted = ? AND ip_address IS NOT NULL AND ip_address <> ''");
                    $ipStmt->execute([$mEmail]);
                    foreach ($ipStmt->fetchAll() as $ir) {
                        $cand = trim((string) $ir['ip_address']);
                        if ($cand !== '' && !in_array($cand, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                            $ipList[] = $cand;
                        }
                    }
                } catch (\Throwable) {}

                $clientIp = \App\Support\Security::clientIp();
                if ($clientIp !== '' && !in_array($clientIp, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                    $ipList[] = $clientIp;
                }
                $ipList = array_values(array_unique($ipList));

                foreach ($ipList as $tgtIp) {
                    \App\Http\Middleware\BruteForceProtection::blockIp($tgtIp, 'permanent', "Banned during compliance rejection of {$mEmail}");
                    $pool = \App\Http\Middleware\BruteForceProtection::computeSubnetPool($tgtIp);
                    if ($pool !== '') {
                        \App\Http\Middleware\BruteForceProtection::blockIp($pool, 'permanent', "Banned subnet pool during compliance rejection of {$mEmail}");
                    }
                }

                // Terminate account and revoke credentials
                $pdo->prepare("UPDATE users SET status = 'locked', api_key = NULL, webhook_secret = NULL, updated_at = ? WHERE id = ?")
                    ->execute([bp_now(), $merchantId]);

                \App\Http\Middleware\BruteForceProtection::logEvent(
                    $clientIp ?: '0.0.0.0',
                    (string) ($admin['email'] ?? 'admin'),
                    'account_lock',
                    "merchant_rejected_and_banned: Merchant #{$merchantId} ({$mEmail}) rejected & terminated; domain ({$domain}) and IP pool banned",
                    null,
                    false,
                    0
                );
            }
            NotificationService::queue($merchantId, (string) $merchant['email'], 'Identity verification ' . $normDecision,
                'Your identity submission was ' . $normDecision . '.' . ($normDecision === 'rejected' ? ' Reason: ' . trim($reason) : ' You can now accept payments.'), 'kyc');
        }
        return ['ok' => true, 'message' => $isBan ? 'Merchant rejected, account terminated, and domain & IP pool banned.' : ('Identity ' . $normDecision . '.')];
    }

    /**
     * Admin on-demand manual antivirus scan for a merchant's uploaded KYC documents.
     * Files reside in private encrypted storage outside public web access; this decrypts
     * and inspects them in memory without writing unencrypted files to disk.
     *
     * @param array<string, mixed> $admin
     * @param int $merchantId
     * @return array<string, mixed>
     */
    public static function scanMerchantFiles(array $admin, int $merchantId): array
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            return ['ok' => false, 'error' => 'Verify your admin security PIN to run file scans.'];
        }
        self::ensureKycSchema();
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT entity_type, legal_name, document_file, selfie_file, business_file, status FROM merchant_kyc WHERE user_id = ?');
        $stmt->execute([$merchantId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return ['ok' => false, 'error' => 'Merchant KYC submission not found.'];
        }

        $filesToScan = [
            'id' => ['label' => 'Government ID', 'file' => $row['document_file']],
            'selfie' => ['label' => 'Camera Selfie', 'file' => $row['selfie_file']],
        ];
        if ($row['entity_type'] === 'business' && !empty($row['business_file'])) {
            $filesToScan['business'] = ['label' => 'Business Registration', 'file' => $row['business_file']];
        }

        $results = [];
        $threatCount = 0;
        $cleanCount = 0;

        foreach ($filesToScan as $kind => $meta) {
            $decrypted = self::documentForUser($admin, $merchantId, $kind);
            if (!is_array($decrypted) || empty($decrypted['bytes'])) {
                $results[] = [
                    'kind' => $kind,
                    'label' => $meta['label'],
                    'clean' => false,
                    'signature' => 'FILE_MISSING',
                    'reason' => 'Encrypted document file could not be read or decrypted.',
                    'threat_level' => 'critical',
                ];
                $threatCount++;
                continue;
            }

            $bytes = (string) $decrypted['bytes'];
            $mime = (string) ($decrypted['mime'] ?? 'application/octet-stream');
            $ext = ($mime === 'application/pdf') ? 'pdf' : 'jpg';
            $scan = AntimalwareService::scanBytes($bytes, "merchant-{$merchantId}-{$kind}.{$ext}", $mime);

            if (!$scan['clean']) {
                $threatCount++;
                $results[] = [
                    'kind' => $kind,
                    'label' => $meta['label'],
                    'clean' => false,
                    'signature' => $scan['signature'],
                    'reason' => $scan['reason'],
                    'threat_level' => $scan['threat_level'],
                    'sha256' => $scan['sha256'],
                ];
                try {
                    $ins = $pdo->prepare("INSERT INTO antimalware_findings (user_id, filename, signature, threat_level, sha256, status, created_at)
                        VALUES (?, ?, ?, ?, ?, 'flagged_in_review', NOW())");
                    $ins->execute([$merchantId, "kyc_{$kind}_{$merchantId}.{$ext}", $scan['signature'], $scan['threat_level'], $scan['sha256']]);
                } catch (\Throwable) {}
            } else {
                $cleanCount++;
                $results[] = [
                    'kind' => $kind,
                    'label' => $meta['label'],
                    'clean' => true,
                    'signature' => 'CLEAN',
                    'reason' => 'Zero malicious signatures detected. Authentic document.',
                    'sha256' => $scan['sha256'],
                ];
            }
        }

        $scanStatus = ($threatCount > 0) ? 'threat' : 'clean';
        $summary = ($threatCount === 0)
            ? "All {$cleanCount} file(s) scanned clean. 0 threats detected."
            : "{$threatCount} potential threat(s) detected during scan.";

        try {
            $upd = $pdo->prepare('UPDATE merchant_kyc SET scan_status = ?, scan_summary = ?, scanned_at = NOW() WHERE user_id = ?');
            $upd->execute([$scanStatus, $summary, $merchantId]);
        } catch (\Throwable) {}

        try {
            $scanRec = $pdo->prepare("INSERT INTO antimalware_scans (scan_type, files_scanned, threats_found, quarantined_files, started_at, completed_at, status, report_summary)
                VALUES ('merchant_kyc_manual', ?, ?, 0, NOW(), NOW(), 'completed', ?)");
            $scanRec->execute([count($filesToScan), $threatCount, "Admin manual scan for merchant #{$merchantId}: {$summary}"]);
        } catch (\Throwable) {}

        return [
            'ok' => true,
            'clean' => ($threatCount === 0),
            'scan_status' => $scanStatus,
            'summary' => $summary,
            'message' => ($threatCount === 0)
                ? "Security scan clean: All {$cleanCount} files verified safe (0 threats). You may proceed to approve this merchant."
                : "Security scan warning: {$threatCount} potential threat(s) flagged. Review before approving.",
            'files_scanned' => count($filesToScan),
            'threats_found' => $threatCount,
            'details' => $results,
        ];
    }

    /** Retrieve a decrypted document for an unlocked admin or the document owner. */
    public static function documentForUser(array $viewer, int $merchantId, string $kind): ?array
    {
        $isOwner = ((int) ($viewer['id'] ?? 0)) === $merchantId;
        $isAdmin = ($viewer['role'] ?? '') === 'admin' && AccountSecurity::isUnlocked($viewer);
        if (!$isOwner && !$isAdmin) {
            return null;
        }
        if (!in_array($kind, ['id', 'selfie', 'business'], true)) {
            return null;
        }
        $column = ['id' => 'document_file', 'selfie' => 'selfie_file', 'business' => 'business_file'][$kind];
        $stmt = Database::connection()->prepare('SELECT ' . $column . ' FROM merchant_kyc WHERE user_id = ?');
        $stmt->execute([$merchantId]);
        $name = $stmt->fetchColumn();
        if (!is_string($name) || !preg_match('/\A[a-f0-9]{40}\.bin\z/D', $name)) {
            return null;
        }
        $blob = @file_get_contents(self::DIR . '/' . $name);
        if (!is_string($blob)) {
            return null;
        }
        try {
            $bytes = PrivateCrypto::decrypt($blob, "kyc:{$merchantId}:{$kind}");
        } catch (\Throwable) {
            return null;
        }
        $mime = self::detectDocument($bytes, $kind === 'selfie');
        if ($mime === null) {
            return null;
        }
        return ['bytes' => $bytes, 'mime' => $mime, 'extension' => $mime === 'application/pdf' ? 'pdf' : ($mime === 'image/png' ? 'png' : 'jpg')];
    }

    /** Only an unlocked admin may retrieve a specific document; never expose raw storage paths. */
    public static function documentForAdmin(array $admin, int $merchantId, string $kind): ?array
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            return null;
        }
        return self::documentForUser($admin, $merchantId, $kind);
    }
}
