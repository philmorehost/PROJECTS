<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountSecurity;
use App\Services\KycService;
use App\Support\Database;
use App\Support\Security;
use PDO;

/**
 * Controller for Merchant Multi-Company Sub-Accounts:
 * - Allows merchants to register and manage separate company sub-accounts under their primary master account.
 * - Master account is the only account with direct password login.
 * - Each company sub-account operates as a separate entity requiring its own KYC/KYB.
 * - Supports merchant-configured percentage cut (0% to 50%) credited to the main account on each transaction.
 */
final class CompanyController
{
    /**
     * List all companies (sub-accounts) associated with the authenticated merchant.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function listCompanies(array $user): array
    {
        $pdo = Database::connection();
        $userId = (int) ($user['id'] ?? 0);
        $masterId = !empty($user['parent_user_id']) ? (int) $user['parent_user_id'] : $userId;

        // Fetch master company
        $mStmt = $pdo->prepare('SELECT id, name, email, company_name, status, created_at FROM users WHERE id = ? LIMIT 1');
        $mStmt->execute([$masterId]);
        $masterRow = $mStmt->fetch() ?: [];

        // Fetch sub-account companies
        $stmt = $pdo->prepare('SELECT id, name, email, company_name, status, parent_cut_percent, parent_cut_mode, exchange_markup_percent, api_key, created_at FROM users WHERE parent_user_id = ? ORDER BY id ASC');
        $stmt->execute([$masterId]);
        $subAccounts = $stmt->fetchAll() ?: [];

        $companies = [];
        $totalVolume = 0.0;
        $totalCuts = 0.0;

        $masterKycStatus = KycService::status($masterId);
        $masterKycSummary = KycService::summary($masterId);
        $masterKycApproved = ($masterKycStatus === 'approved');

        foreach ($subAccounts as $sub) {
            $subId = (int) $sub['id'];
            $kycStatus = KycService::status($subId);

            // Calculate total settled volume for this company
            $vStmt = $pdo->prepare("SELECT COALESCE(SUM(fiat_amount), 0) FROM invoices WHERE user_id = ? AND status = 'confirmed'");
            $vStmt->execute([$subId]);
            $vol = (float) $vStmt->fetchColumn();
            $totalVolume += $vol;

            // Calculate total cuts paid to main
            $cStmt = $pdo->prepare("SELECT COALESCE(SUM(parent_cut_amount), 0) FROM invoices WHERE user_id = ? AND status = 'confirmed'");
            $cStmt->execute([$subId]);
            $cutPaid = (float) $cStmt->fetchColumn();
            $totalCuts += $cutPaid;

            $companies[] = [
                'id'                      => $subId,
                'name'                    => (string) ($sub['name'] ?? ''),
                'company_name'            => (string) ($sub['company_name'] ?? $sub['name'] ?? ''),
                'email'                   => (string) ($sub['email'] ?? ''),
                'status'                  => (string) ($sub['status'] ?? 'active'),
                'parent_cut_percent'      => number_format((float) ($sub['parent_cut_percent'] ?? 0.0), 2, '.', ''),
                'parent_cut_mode'         => (string) ($sub['parent_cut_mode'] ?? 'balance_credit'),
                'kyc_status'              => $kycStatus,
                'kyc_approved'            => $kycStatus === 'approved',
                'has_api_key'             => !empty($sub['api_key']),
                'total_volume_usd'        => number_format($vol, 2, '.', ''),
                'total_cuts_paid_usd'     => number_format($cutPaid, 2, '.', ''),
                'is_current'              => ($userId === $subId),
                'created_at'              => (string) ($sub['created_at'] ?? ''),
                'master_kyc'              => [
                    'id'                  => $masterId,
                    'status'              => $masterKycStatus,
                    'approved'            => $masterKycApproved,
                    'summary'             => $masterKycSummary,
                ],
            ];
        }

        return [
            'ok'               => true,
            'is_master'        => empty($user['parent_user_id']),
            'master_account'   => [
                'id'           => $masterId,
                'name'         => (string) ($masterRow['name'] ?? ''),
                'email'        => (string) ($masterRow['email'] ?? ''),
                'is_current'   => ($userId === $masterId),
                'kyc_status'   => $masterKycStatus,
                'kyc_approved' => $masterKycApproved,
                'kyc_summary'  => $masterKycSummary,
            ],
            'current_company_id' => $userId,
            'companies'        => $companies,
            'kpis'             => [
                'total_companies'   => count($companies),
                'total_volume_usd'  => number_format($totalVolume, 2, '.', ''),
                'total_cuts_earned' => number_format($totalCuts, 2, '.', ''),
            ],
        ];
    }

    /**
     * Create a new company sub-account under the authenticated master merchant.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array{ok:bool,company?:array<string,mixed>,error?:string,message?:string}
     */
    public function createCompany(array $user, array $input): array
    {
        // Only primary master accounts can create sub-accounts
        if (!empty($user['parent_user_id'])) {
            return ['ok' => false, 'error' => 'Sub-accounts cannot create additional companies. Use your primary master account.'];
        }

        $companyName = trim((string) ($input['company_name'] ?? $input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $rawCut = (float) ($input['parent_cut_percent'] ?? 0.0);
        $cutPercent = max(0.0, min(50.0, $rawCut));
        $cutMode = in_array(($input['parent_cut_mode'] ?? ''), ['balance_credit', 'payout_ledger'], true)
            ? (string) $input['parent_cut_mode']
            : 'balance_credit';

        if (strlen($companyName) < 2 || strlen($companyName) > 100) {
            return ['ok' => false, 'error' => 'Company name must be between 2 and 100 characters.'];
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Please provide a valid company contact email.'];
        }

        $pdo = Database::connection();
        Database::ensureSecuritySchema($pdo);

        // Check email uniqueness across all users
        $check = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
        $check->execute([$email]);
        if ($check->fetchColumn()) {
            return ['ok' => false, 'error' => 'An account with this email address already exists.'];
        }

        // Generate unguessable password hash; sub-accounts cannot log in directly
        $dummyPassword = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (name, company_name, email, password, role, status, parent_user_id, parent_cut_percent, parent_cut_mode, exchange_markup_percent, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $companyName,
                $companyName,
                $email,
                $dummyPassword,
                'merchant',
                'active',
                (int) $user['id'],
                number_format($cutPercent, 2, '.', ''),
                $cutMode,
                '0.00',
                bp_now(),
                bp_now(),
            ]);

            $subId = (int) $pdo->lastInsertId();

            // Initialize prefund balance row
            $bStmt = $pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', '0.00000000', ?)");
            $bStmt->execute([$subId, bp_now()]);

            // Log security audit entry
            try {
                $pdo->prepare(
                    'INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([
                    Security::ipAddress(),
                    $email,
                    'admin_alert',
                    "Created sub-account company '{$companyName}' (ID: {$subId}) with {$cutPercent}% cut to main account",
                    bp_now(),
                ]);
            } catch (\Throwable) {}

            // Automatically switch active context to the new sub-account so compliance starts immediately
            Security::startSession();
            $_SESSION['bp_active_sub_id'] = $subId;

            $pdo->commit();

            return [
                'ok'       => true,
                'company'  => [
                    'id'                 => $subId,
                    'name'               => $companyName,
                    'email'              => $email,
                    'parent_cut_percent' => number_format($cutPercent, 2, '.', ''),
                    'parent_cut_mode'    => $cutMode,
                    'kyc_status'         => 'not_submitted',
                ],
                'redirect' => bp_url('onboarding'),
                'message'  => "Company '{$companyName}' created successfully! Compliance verification (KYC/KYB) is starting now.",
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Failed to create company: ' . $e->getMessage()];
        }
    }

    /**
     * Update an existing sub-account company's settings and percentage cut.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array{ok:bool,error?:string,message?:string}
     */
    public function updateCompany(array $user, array $input): array
    {
        $pdo = Database::connection();
        $subId = (int) ($input['company_id'] ?? 0);
        $masterId = !empty($user['parent_user_id']) ? (int) $user['parent_user_id'] : (int) $user['id'];

        // Verify company ownership
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND parent_user_id = ? LIMIT 1');
        $stmt->execute([$subId, $masterId]);
        $company = $stmt->fetch();
        if (!is_array($company)) {
            return ['ok' => false, 'error' => 'Company not found or unauthorized.'];
        }

        $companyName = trim((string) ($input['company_name'] ?? $input['name'] ?? $company['name']));
        $rawCut = (float) ($input['parent_cut_percent'] ?? $company['parent_cut_percent'] ?? 0.0);
        $cutPercent = max(0.0, min(50.0, $rawCut));
        $cutMode = in_array(($input['parent_cut_mode'] ?? ''), ['balance_credit', 'payout_ledger'], true)
            ? (string) $input['parent_cut_mode']
            : (string) ($company['parent_cut_mode'] ?? 'balance_credit');

        if (strlen($companyName) < 2 || strlen($companyName) > 100) {
            return ['ok' => false, 'error' => 'Company name must be between 2 and 100 characters.'];
        }

        $upd = $pdo->prepare('UPDATE users SET name = ?, company_name = ?, parent_cut_percent = ?, parent_cut_mode = ?, updated_at = ? WHERE id = ?');
        $upd->execute([
            $companyName,
            $companyName,
            number_format($cutPercent, 2, '.', ''),
            $cutMode,
            bp_now(),
            $subId,
        ]);

        return ['ok' => true, 'message' => "Company '{$companyName}' settings and {$cutPercent}% revenue cut updated successfully."];
    }

    /**
     * Switch active company context in the merchant session.
     *
     * @param array<string, mixed> $user
     * @param int $targetCompanyId
     * @return array{ok:bool,switched_to?:string|int,redirect?:string,error?:string}
     */
    public function switchCompany(array $user, int $targetCompanyId): array
    {
        Security::startSession();
        $masterId = !empty($user['parent_user_id']) ? (int) $user['parent_user_id'] : (int) ($user['id'] ?? 0);

        if ($targetCompanyId <= 0 || $targetCompanyId === $masterId) {
            // Switch back to master primary account
            unset($_SESSION['bp_active_sub_id']);
            $redirectUrl = (isset($_GET['goto']) && $_GET['goto'] === 'onboarding') ? bp_url('onboarding') : bp_url('dashboard');
            return [
                'ok'          => true,
                'switched_to' => 'master',
                'message'     => 'Switched to primary master account context.',
                'redirect'    => $redirectUrl,
            ];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT id, name FROM users WHERE id = ? AND parent_user_id = ? LIMIT 1');
        $stmt->execute([$targetCompanyId, $masterId]);
        $sub = $stmt->fetch();

        if (!is_array($sub)) {
            return ['ok' => false, 'error' => 'Target company not found under your master account.'];
        }

        $_SESSION['bp_active_sub_id'] = $targetCompanyId;

        // If sub-account KYC/KYB is not yet approved, it cannot access the dashboard: redirect to complete compliance
        $kycStatus = KycService::status($targetCompanyId);
        if ($kycStatus !== 'approved') {
            return [
                'ok'          => true,
                'switched_to' => $targetCompanyId,
                'message'     => "Compliance verification (KYC/KYB) is required for {$sub['name']}. Redirecting to complete compliance.",
                'redirect'    => bp_url('onboarding'),
            ];
        }

        return [
            'ok'          => true,
            'switched_to' => $targetCompanyId,
            'message'     => "Switched context to {$sub['name']}.",
            'redirect'    => bp_url('dashboard'),
        ];
    }

    /**
     * Complete sub-account company verification using the Primary Master Account's approved KYC/KYB documents.
     *
     * @param array<string, mixed> $user
     * @param int $subId
     * @return array{ok:bool,error?:string,message?:string}
     */
    public function verifyWithPrimaryKyc(array $user, int $subId): array
    {
        $masterId = !empty($user['parent_user_id']) ? (int) $user['parent_user_id'] : (int) ($user['id'] ?? 0);
        $pdo = Database::connection();

        // Verify company belongs to this master account
        $stmt = $pdo->prepare('SELECT id, name, company_name, email FROM users WHERE id = ? AND parent_user_id = ? LIMIT 1');
        $stmt->execute([$subId, $masterId]);
        $sub = $stmt->fetch();
        if (!is_array($sub)) {
            return ['ok' => false, 'error' => 'Sub-account company not found under your master account.'];
        }

        // Verify master account has approved KYC
        if (KycService::status($masterId) !== 'approved') {
            return ['ok' => false, 'error' => 'Your Primary Master Account must have approved KYC/KYB before you can use it to verify sub-accounts.'];
        }

        // Copy and re-encrypt KYC documents from master to sub-account
        $copyRes = KycService::copyKyc($masterId, $subId, $user);
        if (!$copyRes['ok']) {
            return ['ok' => false, 'error' => $copyRes['error'] ?? 'Could not copy identity records.'];
        }

        // Activate live API credentials for the now-verified sub-account
        $subUserStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $subUserStmt->execute([$subId]);
        $subUser = $subUserStmt->fetch();
        if (is_array($subUser)) {
            AccountSecurity::activateCredentials($subUser);
        }

        // Security audit log
        try {
            $pdo->prepare(
                'INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                Security::ipAddress(),
                $sub['email'],
                'admin_alert',
                "Sub-account '{$sub['name']}' (ID: {$subId}) verified and approved using Primary Master Account KYC/KYB records",
                bp_now(),
            ]);
        } catch (\Throwable) {}

        return [
            'ok'      => true,
            'message' => "Sub-account '{$sub['name']}' has been successfully verified and approved using your Primary Master Account KYC/KYB documents! It is now ready for live checkouts.",
        ];
    }

    /**
     * Permanently and irreversibly terminate a company sub-account and all associated data.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array{ok:bool,error?:string,message?:string}
     */
    public function terminateCompany(array $user, array $input): array
    {
        // Only primary master accounts can terminate sub-accounts
        if (!empty($user['parent_user_id'])) {
            return ['ok' => false, 'error' => 'Sub-accounts cannot terminate other companies. Use your primary master account.'];
        }

        $masterId = (int) $user['id'];
        $subId = (int) ($input['company_id'] ?? 0);
        $confirmation = strtoupper(trim((string) ($input['confirmation_text'] ?? '')));
        $pin = trim((string) ($input['security_pin'] ?? ''));

        if ($subId <= 0 || $subId === $masterId) {
            return ['ok' => false, 'error' => 'Invalid company selection.'];
        }

        if ($confirmation !== 'TERMINATE') {
            return ['ok' => false, 'error' => 'Please type TERMINATE in capital letters to confirm permanent deletion.'];
        }

        // Validate master account's Security PIN
        $pdo = Database::connection();
        $secStmt = $pdo->prepare('SELECT pin_hash FROM user_security WHERE user_id = ? LIMIT 1');
        $secStmt->execute([$masterId]);
        $sec = $secStmt->fetch();
        if (!is_array($sec) || empty($sec['pin_hash']) || !password_verify($pin, (string) $sec['pin_hash'])) {
            return ['ok' => false, 'error' => 'Incorrect Master Security PIN.'];
        }

        // Verify sub-account belongs to this master account
        $stmt = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? AND parent_user_id = ? LIMIT 1');
        $stmt->execute([$subId, $masterId]);
        $sub = $stmt->fetch();
        if (!is_array($sub)) {
            return ['ok' => false, 'error' => 'Sub-account not found or does not belong to your master account.'];
        }

        $pdo->beginTransaction();
        try {
            // 1. Delete encrypted KYC documents from disk
            $kStmt = $pdo->prepare('SELECT document_file, selfie_file, business_file FROM merchant_kyc WHERE user_id = ?');
            $kStmt->execute([$subId]);
            $kycRow = $kStmt->fetch();
            if (is_array($kycRow)) {
                KycService::remove($kycRow['document_file'] ?? null);
                KycService::remove($kycRow['selfie_file'] ?? null);
                KycService::remove($kycRow['business_file'] ?? null);
            }
            $pdo->prepare('DELETE FROM merchant_kyc WHERE user_id = ?')->execute([$subId]);

            // 2. Delete all financial transactions and ledger reports
            $pdo->prepare('DELETE FROM transactions WHERE user_id = ?')->execute([$subId]);

            // 3. Delete invoices and chain claims
            $pdo->prepare('DELETE FROM invoices WHERE user_id = ?')->execute([$subId]);

            // 4. Delete payment links
            $pdo->prepare('DELETE FROM payment_links WHERE user_id = ?')->execute([$subId]);

            // 5. Delete merchant wallets
            $pdo->prepare('DELETE FROM merchant_wallets WHERE user_id = ?')->execute([$subId]);

            // 6. Delete balances
            $pdo->prepare('DELETE FROM merchant_balances WHERE user_id = ?')->execute([$subId]);

            // 7. Delete provider accounts, attempts & outbox
            $pdo->prepare('DELETE FROM provider_payment_attempts WHERE user_id = ?')->execute([$subId]);
            $pdo->prepare('DELETE FROM provider_accounts WHERE user_id = ?')->execute([$subId]);
            $pdo->prepare('DELETE FROM merchant_outbox WHERE user_id = ?')->execute([$subId]);

            // 8. Delete security entries & challenges
            $pdo->prepare('DELETE FROM security_challenges WHERE user_id = ?')->execute([$subId]);
            $pdo->prepare('DELETE FROM user_security WHERE user_id = ?')->execute([$subId]);
            $pdo->prepare('DELETE FROM notification_logs WHERE user_id = ?')->execute([$subId]);

            // 9. Delete the sub-account user record
            $pdo->prepare('DELETE FROM users WHERE id = ? AND parent_user_id = ?')->execute([$subId, $masterId]);

            // 10. Audit log
            try {
                $pdo->prepare(
                    'INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([
                    Security::ipAddress(),
                    $sub['email'],
                    'admin_alert',
                    "Permanently terminated sub-account company '{$sub['name']}' (ID: {$subId}). All information and transaction reports were completely wiped.",
                    bp_now(),
                ]);
            } catch (\Throwable) {}

            // Reset active sub-account in session if currently viewing it
            Security::startSession();
            if ((int) ($_SESSION['bp_active_sub_id'] ?? 0) === $subId) {
                unset($_SESSION['bp_active_sub_id']);
            }

            $pdo->commit();

            return [
                'ok'      => true,
                'message' => "Sub-account '{$sub['name']}' has been permanently terminated. All information and transaction reports have been totally removed.",
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Failed to terminate sub-account: ' . $e->getMessage()];
        }
    }
}
