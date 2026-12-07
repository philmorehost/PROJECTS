<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\Settings;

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
                'link'               => bp_abs_url('register?ref=' . rawurlencode($code)),
                'referral_code'      => $code,
                'referral_link'      => bp_abs_url('register?ref=' . rawurlencode($code)),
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
                'ad_banners'         => self::adBanners($code),
            ];
        } catch (\Throwable) {
            return [
                'code'              => $code,
                'link'              => bp_abs_url('register?ref=' . rawurlencode($code)),
                'referral_code'     => $code,
                'referral_link'     => bp_abs_url('register?ref=' . rawurlencode($code)),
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
                'ad_banners'        => self::adBanners($code),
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

    /**
     * Build the 4 promotional website banner & widget ad designs with embed codes.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function adBanners(string $referralCode, ?string $siteUrl = null): array
    {
        $code = trim($referralCode);
        $baseUrl = rtrim($siteUrl ?? bp_abs_url(''), '/');
        $targetUrl = $baseUrl . '/register?ref=' . rawurlencode($code);
        $logoUrl = $baseUrl . '/assets/logo.png';
        $iconUrl = $baseUrl . '/assets/logo-icon.png';
        $adEndpoint = $baseUrl . '/referral/ad';
        $scriptUrl = $baseUrl . '/referral/ad.js';
        $feePct = number_format(max(0.0, Settings::float('gateway_fee_percent', 0.50)), 1);

        // 1. Leaderboard 728x90 Banner (Fully responsive mobile card & desktop leaderboard)
        $html1 = '<div class="bp-ad-banner bp-ad-leaderboard" style="max-width:728px;width:100%;min-height:90px;background:linear-gradient(135deg,#0a1120 0%,#0f172a 100%);border:1.5px solid #c27848;border-radius:12px;padding:12px 18px;display:flex;align-items:center;justify-content:space-between;box-sizing:border-box;font-family:Inter,system-ui,sans-serif;color:#f8fafc;box-shadow:0 8px 25px rgba(0,0,0,0.3);position:relative;flex-wrap:wrap;gap:12px;">'
            . '<a href="' . bp_e($targetUrl) . '" target="_blank" rel="noopener noreferrer" style="text-decoration:none;display:flex;align-items:center;gap:14px;flex:1 1 280px;min-width:0;">'
            . '<img src="' . bp_e($logoUrl) . '" alt="BlockPayne" style="height:64px;width:auto;object-fit:contain;flex-shrink:0;">'
            . '<div style="min-width:0;flex:1;">'
            . '<div style="font-size:15px;font-weight:800;color:#ffffff;line-height:1.25;word-break:break-word;">Accept Bitcoin &amp; Crypto on Your Website</div>'
            . '<div class="bp-ad-meta" style="font-size:12px;color:#94a3b8;margin-top:3px;display:flex;align-items:center;gap:6px 8px;flex-wrap:wrap;">'
            . '<span style="color:#c27848;font-weight:700;">Zero Custody Risk</span> &bull; <span>' . $feePct . '% Flat Fee</span> &bull; <span style="color:#34d399;font-weight:600;">$2 Welcome + $5 Bonus</span>'
            . '</div></div></a>'
            . '<a href="' . bp_e($targetUrl) . '" target="_blank" rel="noopener noreferrer" class="bp-ad-btn" style="background:linear-gradient(135deg,#c27848 0%,#ab6537 100%);color:#ffffff;font-size:13px;font-weight:700;padding:10px 18px;border-radius:8px;text-decoration:none;white-space:nowrap;box-shadow:0 4px 12px rgba(194,120,72,0.35);display:inline-flex;align-items:center;justify-content:center;gap:6px;flex:0 0 auto;">'
            . '<span>Start Free</span> &rarr;</a></div>';

        // 2. Medium Rectangle 300x250 Sidebar Card (Responsive)
        $html2 = '<div class="bp-ad-banner bp-ad-card" style="max-width:320px;width:100%;min-height:260px;background:linear-gradient(180deg,#0b1325 0%,#0f172a 100%);border:1.5px solid rgba(194,120,72,0.4);border-radius:14px;padding:18px;box-sizing:border-box;font-family:Inter,system-ui,sans-serif;color:#f8fafc;box-shadow:0 10px 30px rgba(0,0,0,0.35);text-align:center;display:flex;flex-direction:column;justify-content:space-between;margin:0 auto;">'
            . '<div>'
            . '<div style="display:flex;justify-content:center;margin-bottom:10px;">'
            . '<img src="' . bp_e($logoUrl) . '" alt="BlockPayne" style="height:72px;width:auto;object-fit:contain;">'
            . '</div>'
            . '<div style="display:inline-block;background:rgba(194,120,72,0.15);border:1px solid rgba(194,120,72,0.4);color:#f59e0b;font-size:10.5px;font-weight:700;padding:2px 8px;border-radius:999px;margin-bottom:8px;text-transform:uppercase;letter-spacing:0.04em;">Next-Gen Crypto Gateway</div>'
            . '<div style="font-size:15.5px;font-weight:800;color:#ffffff;line-height:1.25;margin-bottom:10px;">Accept Crypto Straight to Your Wallet</div>'
            . '<div style="font-size:12px;color:#cbd5e1;line-height:1.6;text-align:left;margin-bottom:14px;padding:8px 10px;background:rgba(255,255,255,0.04);border-radius:8px;">'
            . '<div style="display:flex;gap:6px;align-items:center;"><span style="color:#34d399;font-weight:bold;">&check;</span> <span>Zero Platform Custody</span></div>'
            . '<div style="display:flex;gap:6px;align-items:center;"><span style="color:#34d399;font-weight:bold;">&check;</span> <span>' . $feePct . '% Flat Gateway Fee</span></div>'
            . '<div style="display:flex;gap:6px;align-items:center;"><span style="color:#34d399;font-weight:bold;">&check;</span> <span>Instant Deterministic BIP84</span></div>'
            . '</div></div>'
            . '<a href="' . bp_e($targetUrl) . '" target="_blank" rel="noopener noreferrer" style="background:linear-gradient(135deg,#c27848 0%,#ab6537 100%);color:#ffffff;font-size:13px;font-weight:700;padding:10px;border-radius:8px;text-decoration:none;display:block;box-shadow:0 4px 14px rgba(194,120,72,0.35);">'
            . 'Create Merchant Account &rarr;</a></div>';

        // 3. Compact Floating Sticky Bar / Pill Badge (Responsive)
        $html3 = '<div class="bp-ad-banner bp-ad-pill" style="max-width:540px;width:100%;background:rgba(15,23,42,0.92);backdrop-filter:blur(16px);border:1.5px solid rgba(194,120,72,0.4);border-radius:999px;padding:8px 14px;box-sizing:border-box;font-family:Inter,system-ui,sans-serif;color:#f8fafc;box-shadow:0 8px 24px rgba(0,0,0,0.35);display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">'
            . '<div style="display:flex;align-items:center;gap:10px;min-width:0;flex:1 1 220px;">'
            . '<img src="' . bp_e($iconUrl) . '" alt="BlockPayne" style="height:40px;width:auto;flex-shrink:0;">'
            . '<div style="font-size:12.5px;color:#e2e8f0;word-break:break-word;">'
            . '<strong style="color:#ffffff;">Powered by BlockPayne</strong> &bull; <span style="color:#94a3b8;">0% Chargeback Crypto Checkout</span>'
            . '</div></div>'
            . '<a href="' . bp_e($targetUrl) . '" target="_blank" rel="noopener noreferrer" style="background:#c27848;color:#ffffff;font-size:11.5px;font-weight:700;padding:8px 14px;border-radius:999px;text-decoration:none;white-space:nowrap;flex-shrink:0;">'
            . 'Claim $5 Bonus &rarr;</a></div>';

        // 4. Fintech Glass Feature Showcase Card (Responsive)
        $html4 = '<div class="bp-ad-banner bp-ad-card" style="max-width:520px;width:100%;background:linear-gradient(145deg,rgba(15,23,42,0.95) 0%,rgba(30,41,59,0.95) 100%);border:1.5px solid rgba(194,120,72,0.35);border-radius:16px;padding:22px;box-sizing:border-box;font-family:Inter,system-ui,sans-serif;color:#f8fafc;box-shadow:0 16px 40px rgba(0,0,0,0.4);position:relative;overflow:hidden;margin:0 auto;">'
            . '<div style="position:absolute;top:-40px;right:-40px;width:140px;height:140px;background:radial-gradient(circle,rgba(194,120,72,0.25) 0%,transparent 70%);border-radius:50%;pointer-events:none;"></div>'
            . '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:8px;">'
            . '<div style="display:flex;align-items:center;gap:10px;">'
            . '<img src="' . bp_e($logoUrl) . '" alt="BlockPayne" style="height:62px;width:auto;object-fit:contain;">'
            . '</div>'
            . '<span style="font-size:11px;font-weight:700;background:rgba(16,185,129,0.15);border:1px solid rgba(16,185,129,0.35);color:#34d399;padding:3px 10px;border-radius:999px;">Dual Rails &bull; Zero Custody</span>'
            . '</div>'
            . '<div style="font-size:18px;font-weight:800;color:#ffffff;margin-bottom:8px;line-height:1.25;">Upgrade Your Store to Instant Crypto Payments</div>'
            . '<div style="font-size:13px;color:#94a3b8;line-height:1.55;margin-bottom:16px;">Accept Bitcoin, Ethereum, Litecoin &amp; USDT with zero third-party hold times. Enjoy 1-click modal drop-ins with 0% chargebacks.</div>'
            . '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding-top:14px;border-top:1px solid rgba(255,255,255,0.08);flex-wrap:wrap;">'
            . '<div style="font-size:12px;color:#cbd5e1;"><span style="color:#f59e0b;font-weight:700;">★ Partner Perks:</span> Get $2 Welcome + $5 Referral Credit</div>'
            . '<a href="' . bp_e($targetUrl) . '" target="_blank" rel="noopener noreferrer" style="background:linear-gradient(135deg,#c27848 0%,#ab6537 100%);color:#ffffff;font-size:13px;font-weight:700;padding:8px 16px;border-radius:8px;text-decoration:none;white-space:nowrap;box-shadow:0 4px 12px rgba(194,120,72,0.35);">'
            . 'Get Started &rarr;</a></div></div>';

        return [
            [
                'id'          => 1,
                'name'        => 'Leaderboard Banner (728×90)',
                'dimensions'  => '728 × 90 px (Responsive)',
                'type'        => 'leaderboard',
                'description' => 'Horizontal header/footer banner ideal for blogs, community boards, and store banners. Fully responsive on mobile devices.',
                'target_url'  => $targetUrl,
                'html'        => $html1,
                'iframe'      => '<iframe src="' . bp_e($adEndpoint) . '?design=1&ref=' . rawurlencode($code) . '" width="100%" height="90" style="max-width:728px;width:100%;min-height:90px;border:none;overflow:hidden;border-radius:12px;" loading="lazy"></iframe>',
                'script'      => '<div data-blockpayne-ad="1" data-ref="' . bp_e($code) . '" data-base-url="' . bp_e($baseUrl) . '"></div><script src="' . bp_e($scriptUrl) . '" async></script>',
            ],
            [
                'id'          => 2,
                'name'        => 'Sidebar Card (300×250)',
                'dimensions'  => '300 × 250 px (Responsive)',
                'type'        => 'sidebar_card',
                'description' => 'Medium rectangle widget with high conversion rates for website sidebars and article inserts.',
                'target_url'  => $targetUrl,
                'html'        => $html2,
                'iframe'      => '<iframe src="' . bp_e($adEndpoint) . '?design=2&ref=' . rawurlencode($code) . '" width="100%" height="260" style="max-width:320px;border:none;overflow:hidden;border-radius:14px;" loading="lazy"></iframe>',
                'script'      => '<div data-blockpayne-ad="2" data-ref="' . bp_e($code) . '" data-base-url="' . bp_e($baseUrl) . '"></div><script src="' . bp_e($scriptUrl) . '" async></script>',
            ],
            [
                'id'          => 3,
                'name'        => 'Floating Sticky Bar / Badge',
                'dimensions'  => 'Adaptive (Floating / Sticky)',
                'type'        => 'sticky_pill',
                'description' => 'Lightweight floating badge or sticky footer pill that seamlessly adapts across mobile and desktop.',
                'target_url'  => $targetUrl,
                'html'        => $html3,
                'iframe'      => '<iframe src="' . bp_e($adEndpoint) . '?design=3&ref=' . rawurlencode($code) . '" width="100%" height="56" style="max-width:540px;border:none;overflow:hidden;border-radius:999px;" loading="lazy"></iframe>',
                'script'      => '<div data-blockpayne-ad="3" data-ref="' . bp_e($code) . '" data-base-url="' . bp_e($baseUrl) . '"></div><script src="' . bp_e($scriptUrl) . '" async></script>',
            ],
            [
                'id'          => 4,
                'name'        => 'Fintech Glass Feature Showcase',
                'dimensions'  => 'Responsive Card (Max 520px)',
                'type'        => 'glass_card',
                'description' => 'Luxury glassmorphic feature card highlighting Zero Custody, 1% fee, and dual rails.',
                'target_url'  => $targetUrl,
                'html'        => $html4,
                'iframe'      => '<iframe src="' . bp_e($adEndpoint) . '?design=4&ref=' . rawurlencode($code) . '" width="100%" height="220" style="max-width:520px;border:none;overflow:hidden;border-radius:16px;" loading="lazy"></iframe>',
                'script'      => '<div data-blockpayne-ad="4" data-ref="' . bp_e($code) . '" data-base-url="' . bp_e($baseUrl) . '"></div><script src="' . bp_e($scriptUrl) . '" async></script>',
            ],
        ];
    }

    /**
     * Render standalone clean HTML for a specific ad design (for direct display or iframe embed).
     */
    public static function renderAd(int|string $designId, string $referralCode): string
    {
        $banners = self::adBanners($referralCode);
        $idx = max(0, min(3, ((int) $designId) - 1));
        $item = $banners[$idx] ?? $banners[0];
        $body = $item['html'];

        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>BlockPayne Partner Ad</title>'
            . '<style>'
            . 'html,body{margin:0;padding:0;background:transparent;display:flex;align-items:center;justify-content:center;min-height:100%;box-sizing:border-box;font-family:Inter,system-ui,sans-serif;}'
            . '*,*:before,*:after{box-sizing:border-box;}'
            . '.bp-ad-banner{width:100%;max-width:100%;}'
            . '@media (max-width:640px){'
            . 'body{padding:8px;}'
            . '.bp-ad-leaderboard{flex-direction:column!important;text-align:center!important;padding:16px!important;gap:12px!important;min-height:auto!important;}'
            . '.bp-ad-leaderboard>a:first-child{flex-direction:column!important;text-align:center!important;gap:10px!important;width:100%!important;}'
            . '.bp-ad-leaderboard .bp-ad-meta{justify-content:center!important;text-align:center!important;}'
            . '.bp-ad-leaderboard .bp-ad-btn{width:100%!important;text-align:center!important;justify-content:center!important;margin-left:0!important;}'
            . '}'
            . '@media (max-width:480px){'
            . '.bp-ad-pill{border-radius:16px!important;flex-direction:column!important;text-align:center!important;gap:10px!important;padding:12px 14px!important;}'
            . '.bp-ad-pill>div{flex-direction:column!important;justify-content:center!important;text-align:center!important;}'
            . '.bp-ad-pill a{width:100%!important;text-align:center!important;}'
            . '}'
            . '</style>'
            . '</head><body>' . $body . '</body></html>';
    }

    /**
     * Render embeddable JavaScript drop-in tag code (`/referral/ad.js`).
     */
    public static function renderAdJs(): string
    {
        return <<<'JS'
(function () {
  'use strict';
  function initBlockPayneAds() {
    var targets = document.querySelectorAll('[data-blockpayne-ad]');
    targets.forEach(function (el) {
      if (el.getAttribute('data-bp-loaded')) return;
      el.setAttribute('data-bp-loaded', 'true');
      var design = el.getAttribute('data-blockpayne-ad') || '1';
      var ref = el.getAttribute('data-ref') || '';
      var base = (el.getAttribute('data-base-url') || '').replace(/\/$/, '');
      var iframe = document.createElement('iframe');
      iframe.src = base + '/referral/ad?design=' + encodeURIComponent(design) + '&ref=' + encodeURIComponent(ref);
      iframe.style.border = 'none';
      iframe.style.width = '100%';
      iframe.style.overflow = 'hidden';
      iframe.style.display = 'block';
      if (design === '1') {
        iframe.style.maxWidth = '728px';
        iframe.style.minHeight = '90px';
        iframe.style.height = (window.innerWidth <= 640 ? 'auto' : '90px');
      } else if (design === '2') {
        iframe.style.maxWidth = '320px';
        iframe.style.height = '260px';
      } else if (design === '3') {
        iframe.style.maxWidth = '540px';
        iframe.style.height = '56px';
      } else if (design === '4') {
        iframe.style.maxWidth = '520px';
        iframe.style.height = '220px';
      }
      iframe.setAttribute('scrolling', 'no');
      iframe.setAttribute('loading', 'lazy');
      el.innerHTML = '';
      el.appendChild(iframe);
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initBlockPayneAds);
  } else {
    initBlockPayneAds();
  }
})();
JS;
    }
}
