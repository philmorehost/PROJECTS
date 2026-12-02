<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;

/**
 * Refer & Earn Referral System
 *
 * Both the referrer and referred merchant receive $5.00 worth of wallet coin/rewards,
 * which can be converted directly into USD prefund wallet fee credit.
 */
final class ReferralService
{
    public const REWARD_PER_REFERRAL = 5.00;

    /**
     * Generate or fetch the merchant's unique referral code.
     */
    public static function ensureCode(array|int $userOrId): string
    {
        $pdo = Database::connection();
        $userId = is_array($userOrId) ? (int) $userOrId['id'] : (int) $userOrId;
        $stmt = $pdo->prepare('SELECT referral_code FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $code = (string) $stmt->fetchColumn();

        if ($code !== '') {
            return $code;
        }

        $code = 'BP' . strtoupper(substr(hash('sha256', 'ref_' . $userId . '_' . bp_now()), 0, 6));
        $upd = $pdo->prepare('UPDATE users SET referral_code = ? WHERE id = ?');
        $upd->execute([$code, $userId]);
        return $code;
    }

    /**
     * Look up a merchant by referral code.
     *
     * @return array<string, mixed>|null
     */
    public static function findByCode(string $code): ?array
    {
        $clean = strtoupper(trim($code));
        if ($clean === '') {
            return null;
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT id, name, email, referral_code, status FROM users WHERE UPPER(referral_code) = ? LIMIT 1');
        $stmt->execute([$clean]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * Record a new referral when a merchant signs up with a valid code.
     * Both referrer and referred get $5.00 reward.
     *
     * @return array{ok: bool, message?: string, error?: string}
     */
    public static function recordReferral(int $referredUserId, string $referralCode): array
    {
        $code = strtoupper(trim($referralCode));
        if ($code === '') {
            return ['ok' => false, 'error' => 'No referral code provided.'];
        }

        $referrer = self::findByCode($code);
        if (!$referrer) {
            return ['ok' => false, 'error' => 'Invalid or unknown referral code.'];
        }

        $referrerId = (int) $referrer['id'];
        if ($referrerId === $referredUserId) {
            return ['ok' => false, 'error' => 'Self-referral is not permitted.'];
        }

        $pdo = Database::connection();

        // Check if referred user is already registered under a referrer
        $check = $pdo->prepare('SELECT id FROM users WHERE id = ? AND referred_by_id IS NOT NULL LIMIT 1');
        $check->execute([$referredUserId]);
        if ($check->fetch()) {
            return ['ok' => false, 'error' => 'This account has already used a referral code.'];
        }

        try {
            Database::transaction(function (\PDO $conn) use ($referrerId, $referredUserId): void {
                // Link referred_by_id on referred user
                $uStmt = $conn->prepare('UPDATE users SET referred_by_id = ?, updated_at = ? WHERE id = ?');
                $uStmt->execute([$referrerId, bp_now(), $referredUserId]);

                // Credit $5 reward to Referrer
                $ins1 = $conn->prepare(
                    'INSERT INTO referrals (user_id, source_user_id, type, reward_amount, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $ins1->execute([
                    $referrerId,
                    $referredUserId,
                    'referrer_bonus',
                    self::REWARD_PER_REFERRAL,
                    'available',
                    bp_now(),
                ]);

                // Credit $5 reward to Referred merchant
                $ins2 = $conn->prepare(
                    'INSERT INTO referrals (user_id, source_user_id, type, reward_amount, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $ins2->execute([
                    $referredUserId,
                    $referrerId,
                    'referred_bonus',
                    self::REWARD_PER_REFERRAL,
                    'available',
                    bp_now(),
                ]);
            }, $pdo);

            return ['ok' => true, 'message' => 'Referral recorded! Both accounts earned $5.00 wallet rewards.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not record referral: ' . $e->getMessage()];
        }
    }

    /**
     * Get merchant's referral performance and reward balances.
     *
     * @return array<string, mixed>
     */
    public static function summary(int $userId): array
    {
        $pdo = Database::connection();
        $code = self::ensureCode($userId);

        try {
            $stmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(reward_amount), 0) AS total_earned,
                    COALESCE(SUM(CASE WHEN status = 'available' THEN reward_amount ELSE 0 END), 0) AS available_reward,
                    COALESCE(SUM(CASE WHEN status = 'converted' THEN reward_amount ELSE 0 END), 0) AS converted_reward,
                    COUNT(CASE WHEN type = 'referrer_bonus' THEN 1 ELSE NULL END) AS friends_referred
                 FROM referrals WHERE user_id = ?"
            );
            $stmt->execute([$userId]);
            $row = $stmt->fetch() ?: [];

            // Recent referral activity
            $histStmt = $pdo->prepare(
                'SELECT r.id, r.type, r.reward_amount, r.status, r.created_at, u.name, u.email
                 FROM referrals r
                 JOIN users u ON u.id = r.source_user_id
                 WHERE r.user_id = ?
                 ORDER BY r.id DESC LIMIT 15'
            );
            $histStmt->execute([$userId]);
            $history = [];
            foreach ($histStmt->fetchAll() as $h) {
                $history[] = [
                    'id'            => (int) $h['id'],
                    'type'          => (string) $h['type'],
                    'partner_name'  => (string) ($h['name'] ?? 'Merchant Partner'),
                    'partner_email' => (string) preg_replace('/(?<=.{2}).(?=.*@)/u', '*', (string) ($h['email'] ?? '')),
                    'reward_amount' => number_format((float) $h['reward_amount'], 2, '.', ''),
                    'status'        => (string) $h['status'],
                    'created_at'    => (string) $h['created_at'],
                ];
            }

            return [
                'code'               => $code,
                'link'               => bp_url('register?ref=' . rawurlencode($code)),
                'referral_code'      => $code,
                'referral_link'      => bp_url('register?ref=' . rawurlencode($code)),
                'reward_per_friend'  => number_format(self::REWARD_PER_REFERRAL, 2, '.', ''),
                'friends_referred'   => (int) ($row['friends_referred'] ?? 0),
                'total_referred'     => (int) ($row['friends_referred'] ?? 0),
                'total_earned'       => number_format((float) ($row['total_earned'] ?? 0), 2, '.', ''),
                'total_earned_usd'   => number_format((float) ($row['total_earned'] ?? 0), 2, '.', ''),
                'available_reward'   => number_format((float) ($row['available_reward'] ?? 0), 2, '.', ''),
                'available_usd'      => number_format((float) ($row['available_reward'] ?? 0), 2, '.', ''),
                'converted_reward'   => number_format((float) ($row['converted_reward'] ?? 0), 2, '.', ''),
                'converted_usd'      => number_format((float) ($row['converted_reward'] ?? 0), 2, '.', ''),
                'recent'             => $history,
                'history'            => $history,
            ];
        } catch (\Throwable) {
            return [
                'code'              => $code,
                'link'              => bp_url('register?ref=' . rawurlencode($code)),
                'referral_code'     => $code,
                'referral_link'     => bp_url('register?ref=' . rawurlencode($code)),
                'reward_per_friend' => number_format(self::REWARD_PER_REFERRAL, 2, '.', ''),
                'friends_referred'  => 0,
                'total_referred'    => 0,
                'total_earned'      => '0.00',
                'total_earned_usd'  => '0.00',
                'available_reward'  => '0.00',
                'available_usd'     => '0.00',
                'converted_reward'  => '0.00',
                'converted_usd'     => '0.00',
                'recent'            => [],
                'history'           => [],
            ];
        }
    }

    /**
     * Convert all available referral rewards into USD prefund wallet fee credit.
     *
     * @return array{ok: bool, message?: string, error?: string, converted_amount?: string}
     */
    public static function convertRewardToCredit(int $userId): array
    {
        $pdo = Database::connection();

        try {
            $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(reward_amount), 0) FROM referrals WHERE user_id = ? AND status = 'available'");
            $sumStmt->execute([$userId]);
            $available = (float) $sumStmt->fetchColumn();

            if ($available <= 0.0) {
                return ['ok' => false, 'error' => 'You have no available referral rewards to convert. Share your link to earn!'];
            }

            Database::transaction(function (\PDO $conn) use ($userId, $available): void {
                // 1. Mark referral records as converted
                $upd = $conn->prepare("UPDATE referrals SET status = 'converted', converted_at = ? WHERE user_id = ? AND status = 'available'");
                $upd->execute([bp_now(), $userId]);

                // 2. Increment merchant's USD prefund balance safely
                $balCheck = $conn->prepare('SELECT id FROM merchant_balances WHERE user_id = ? AND currency = ?');
                $balCheck->execute([$userId, 'USD']);
                if ($balCheck->fetch()) {
                    $conn->prepare('UPDATE merchant_balances SET balance = balance + ?, updated_at = ? WHERE user_id = ? AND currency = ?')
                        ->execute([$available, bp_now(), $userId, 'USD']);
                } else {
                    $conn->prepare('INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, ?, ?, ?)')
                        ->execute([$userId, 'USD', $available, bp_now()]);
                }

                // 3. Log prefund_deposit transaction record
                $txStmt = $conn->prepare(
                    'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $txStmt->execute([
                    $userId,
                    'prefund_deposit',
                    number_format($available, 8, '.', ''),
                    'USD',
                    'REF-CONVERT-' . $userId . '-' . time(),
                    'referral_reward',
                    'Converted $' . number_format($available, 2) . ' referral reward into wallet fee credit',
                    'confirmed',
                    bp_now(),
                ]);
            }, $pdo);

            $formatted = number_format($available, 2, '.', '');
            return [
                'ok'               => true,
                'converted_amount' => $formatted,
                'message'          => "Successfully converted \${$formatted} in referral rewards to your prefund fee credit balance!",
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Failed to convert referral rewards: ' . $e->getMessage()];
        }
    }
}
