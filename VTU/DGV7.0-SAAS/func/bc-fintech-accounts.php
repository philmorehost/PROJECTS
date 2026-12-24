<?php
/**
 * DGV7 phase 1C step 2 — account-type backfill, per-tier service matrix, and the KYB upgrade flow.
 *
 * OPERATING RULES
 *   - account_level is NEVER written here. It keeps driving prices, parameter tables and the
 *     legacy API, so remapping it would silently re-price live customers.
 *   - The backfill only fills rows whose account_type is NULL. It never overwrites an explicit
 *     tier, so it is safe to re-run and safe to run after a manual correction.
 *   - KYB approval is the ONLY path that flips an account to business, and it revokes live app
 *     sessions in the same step: business accounts are web-only, so leaving app sessions alive
 *     would contradict the access policy.
 *   - Nothing here is wired into payment capture. The optional upgrade fee is recorded and then
 *     charged through the existing ledger helper, after approval, never before.
 */

require_once __DIR__ . '/bc-gateway-policy.php';
require_once __DIR__ . '/bc-compliance-policy.php';
require_once __DIR__ . '/bc-kyb-review-ticket.php';

/** Service slugs that may be gated per tier. Kept stable: these strings are in the database. */
if (!function_exists('bc_fintech_matrix_services')) {
    function bc_fintech_matrix_services() {
        return [
            'developer_api' => 'Developer API (merchant keys, webhooks)',
            'airtime'       => 'Airtime',
            'esim'          => 'Aggregator (Provider) eSIM',
            'tuition'       => 'Tuition payments',
            'bills'         => 'Bills & utilities (Aggregator (Provider))',
            'invoices'      => 'Invoices (Aggregator (Provider))',
            'pos'           => 'POS terminals',
            'transfers'     => 'Accounts & transfers',
            'cross_border'  => 'Cross-border payouts',
            'stablecoin'    => 'Stablecoin wallets (USDC/USDT/RLUSD)',
            'fx'            => 'FX & conversion',
            'virtual_accounts' => 'Virtual accounts',
            'referrals'     => 'Two-sided referrals',
        ];
    }
}

if (!function_exists('bc_fintech_service_locked_off')) {
    /**
     * Services that can NEVER be enabled for a tier, regardless of switches or entitlements.
     * developer_api is locked off for personal accounts: that is the blueprint rule, and it is
     * enforced in the decision primitive too, so the UI and the runtime cannot disagree.
     */
    function bc_fintech_service_locked_off($service, $account_type) {
        return strtolower(trim((string)$service)) === 'developer_api'
            && strtolower(trim((string)$account_type)) === 'personal';
    }
}

// ─────────────────────────────── backfill ───────────────────────────────

if (!function_exists('bc_fintech_backfill_dry_run')) {
    /**
     * Counts what an account_type backfill WOULD do, without writing anything.
     * Returns rows for: personal (levels 1,2), business (level 3), already-set, and unknown.
     */
    function bc_fintech_backfill_dry_run($vendor_id) {
        global $connection_server;
        $vendor_id = (int)$vendor_id;
        $out = ['personal' => 0, 'business' => 0, 'already_set' => 0, 'unknown_level' => 0, 'invalid_tier' => 0];
        if ($vendor_id <= 0 || !($connection_server instanceof mysqli)) return $out;

        $q = mysqli_query($connection_server, "SELECT account_type, account_level, COUNT(*) AS n
            FROM sas_users WHERE vendor_id='$vendor_id' GROUP BY account_type, account_level");
        if (!$q) return $out;
        while ($row = mysqli_fetch_assoc($q)) {
            $n = (int)$row['n'];
            $tier = $row['account_type'];
            $level = (string)$row['account_level'];
            if ($tier !== null && $tier !== '') {
                if (in_array($tier, ['personal', 'business'], true)) { $out['already_set'] += $n; }
                else { $out['invalid_tier'] += $n; }
                continue;
            }
            if ($level === '1' || $level === '2') { $out['personal'] += $n; }
            elseif ($level === '3') { $out['business'] += $n; }
            else { $out['unknown_level'] += $n; }
        }
        return $out;
    }
}

if (!function_exists('bc_fintech_backfill_account_types')) {
    /**
     * Idempotent backfill: account_level 1,2 -> personal; 3 -> business.
     *
     * Only NULL/empty account_type rows are touched, so explicit tiers and manual corrections
     * survive a re-run. Unknown levels (0, 4, malformed) are left NULL on purpose: guessing a
     * tier for them could grant or remove access that nobody approved.
     *
     * Returns ['updated' => n, 'skipped_unknown' => n] or false when the schema/query is unusable.
     */
    function bc_fintech_backfill_account_types($vendor_id, $dry_run = false) {
        global $connection_server;
        $vendor_id = (int)$vendor_id;
        if ($vendor_id <= 0 || !($connection_server instanceof mysqli)) return false;
        if (!bc_fintech_schema_ready()) return false;

        if ($dry_run) {
            $counts = bc_fintech_backfill_dry_run($vendor_id);
            return ['updated' => $counts['personal'] + $counts['business'], 'skipped_unknown' => $counts['unknown_level']];
        }

        $updated = 0;
        // Two explicit statements, each guarded on the tier being unset. account_level is only
        // READ here, never written.
        foreach ([['1', '2', 'personal'], ['3', '3', 'business']] as $rule) {
            list($lo, $hi, $tier) = $rule;
            $ok = mysqli_query($connection_server, "UPDATE sas_users
                SET account_type='$tier', account_type_source='backfill_2026_11', account_type_at=NOW()
                WHERE vendor_id='$vendor_id'
                  AND (account_type IS NULL OR account_type='')
                  AND account_level IN ('$lo', '$hi')");
            if ($ok === false) return false;
            $updated += (int)mysqli_affected_rows($connection_server);
        }

        $counts = bc_fintech_backfill_dry_run($vendor_id);
        return ['updated' => $updated, 'skipped_unknown' => $counts['unknown_level']];
    }
}

// ─────────────────────────── service matrix ───────────────────────────

if (!function_exists('bc_fintech_matrix_read')) {
    /** Reads the per-tier switches for one tenant, defaulting to enabled when no row exists. */
    function bc_fintech_matrix_read($vendor_id) {
        global $connection_server;
        $vendor_id = (int)$vendor_id;
        $matrix = [];
        if ($vendor_id <= 0 || !($connection_server instanceof mysqli)) return $matrix;
        $q = mysqli_query($connection_server, "SELECT service_name, status, personal_enabled, business_enabled, provider_ready
            FROM sas_service_control WHERE vendor_id='$vendor_id'");
        if (!$q) return $matrix;
        while ($row = mysqli_fetch_assoc($q)) {
            $matrix[$row['service_name']] = [
                'status'           => (int)$row['status'],
                'personal_enabled' => (int)$row['personal_enabled'],
                'business_enabled' => (int)$row['business_enabled'],
                'provider_ready'   => (int)$row['provider_ready'],
            ];
        }
        return $matrix;
    }
}

if (!function_exists('bc_fintech_matrix_set')) {
    /**
     * Writes one switch for one tenant/service. Refuses to enable a service that is locked off
     * for a tier (developer_api for personal) and refuses unknown service names.
     *
     * Returns true on success, or a string explaining the refusal.
     */
    function bc_fintech_matrix_set($vendor_id, $service, $field, $value) {
        global $connection_server;
        $vendor_id = (int)$vendor_id;
        $service = strtolower(trim((string)$service));
        $field = strtolower(trim((string)$field));
        $value = (int)(bool)$value;

        if ($vendor_id <= 0 || !($connection_server instanceof mysqli)) return 'No tenant context.';
        if (!array_key_exists($service, bc_fintech_matrix_services())) return 'Unknown service.';
        if (!in_array($field, ['status', 'personal_enabled', 'business_enabled', 'provider_ready'], true)) return 'Unknown switch.';
        if ($value === 1 && $field === 'personal_enabled' && bc_fintech_service_locked_off($service, 'personal')) {
            return 'Developer API can never be enabled for personal accounts.';
        }

        $svc_esc = mysqli_real_escape_string($connection_server, $service);
        $exists = mysqli_query($connection_server, "SELECT id FROM sas_service_control WHERE vendor_id='$vendor_id' AND service_name='$svc_esc' LIMIT 1");
        if ($exists && mysqli_num_rows($exists) > 0) {
            $ok = mysqli_query($connection_server, "UPDATE sas_service_control SET `$field`='$value' WHERE vendor_id='$vendor_id' AND service_name='$svc_esc'");
        } else {
            $ok = mysqli_query($connection_server, "INSERT INTO sas_service_control (vendor_id, service_name, `$field`) VALUES ('$vendor_id', '$svc_esc', '$value')");
        }
        return $ok ? true : 'Could not save the switch.';
    }
}

if (!function_exists('bc_fintech_tier_effective')) {
    /** Human summary of whether a service is usable by a tier right now, for the admin matrix. */
    function bc_fintech_tier_effective(array $row, $account_type) {
        $type = strtolower(trim((string)$account_type));
        if (!in_array($type, ['personal', 'business'], true)) return false;
        if (!bc_fintech_enabled_flag($row['status'] ?? null)) return false;
        if (!bc_fintech_enabled_flag($row['provider_ready'] ?? null)) return false;
        if ($type === 'personal' && bc_fintech_service_locked_off($row['service_name'] ?? '', 'personal')) return false;
        return bc_fintech_enabled_flag($row[$type . '_enabled'] ?? null);
    }
}

// ───────────────────────────── KYB flow ─────────────────────────────

if (!function_exists('bc_fintech_kyb_status_label')) {
    function bc_fintech_kyb_status_label($status) {
        $labels = [0 => 'Not started', 1 => 'Under review', 2 => 'Approved', 3 => 'Rejected'];
        return $labels[(int)$status] ?? 'Unknown';
    }
}

if (!function_exists('bc_fintech_kyb_categories')) {
    function bc_fintech_kyb_categories() {
        return [
            'sole_trader'   => 'Sole trader',
            'limited_co'    => 'Limited company',
            'partnership'   => 'Partnership',
            'ngo'           => 'NGO / non-profit',
            'fintech'       => 'Fintech / payments',
            'other'         => 'Other',
        ];
    }
}

if (!function_exists('bc_fintech_kyb_settings')) {
    /**
     * Per-vendor Business Upgrade policy settings stored in sas_settings.
     *
     * @return array{min_funding:float,funding_mode:string,allow_no_cac:bool}
     */
    function bc_fintech_kyb_settings($vendor_id) {
        global $connection_server;
        $out = [
            'min_funding'  => 0.0,
            'funding_mode' => 'total_funding',
            'allow_no_cac' => true,
        ];
        $vid = (int)$vendor_id;
        if ($vid <= 0 || !($connection_server instanceof mysqli)) return $out;
        $q = @mysqli_query($connection_server, "SELECT setting_name, setting_value FROM sas_settings WHERE vendor_id='$vid' AND setting_name IN ('business_upgrade_min_funding','business_upgrade_funding_mode','business_upgrade_allow_no_cac')");
        if (!$q) return $out;
        while ($r = mysqli_fetch_assoc($q)) {
            $k = (string)($r['setting_name'] ?? '');
            $v = trim((string)($r['setting_value'] ?? ''));
            if ($k === 'business_upgrade_min_funding' && is_numeric($v)) {
                $out['min_funding'] = max(0.0, round((float)$v, 2));
            } elseif ($k === 'business_upgrade_funding_mode' && in_array($v, ['total_funding', 'current_balance'], true)) {
                $out['funding_mode'] = $v;
            } elseif ($k === 'business_upgrade_allow_no_cac') {
                $out['allow_no_cac'] = !in_array(strtolower($v), ['0', 'false', 'off', 'no'], true);
            }
        }
        return $out;
    }
}

if (!function_exists('bc_fintech_kyb_save_settings')) {
    function bc_fintech_kyb_save_settings($vendor_id, $min_funding, $funding_mode, $allow_no_cac) {
        global $connection_server;
        $vid = (int)$vendor_id;
        if ($vid <= 0 || !($connection_server instanceof mysqli)) return false;
        $min_val = number_format(max(0.0, round((float)$min_funding, 2)), 2, '.', '');
        $mode_val = in_array($funding_mode, ['total_funding', 'current_balance'], true) ? $funding_mode : 'total_funding';
        $nocac_val = $allow_no_cac ? '1' : '0';
        $pairs = [
            'business_upgrade_min_funding'  => $min_val,
            'business_upgrade_funding_mode' => $mode_val,
            'business_upgrade_allow_no_cac' => $nocac_val,
        ];
        foreach ($pairs as $name => $val) {
            $n_esc = mysqli_real_escape_string($connection_server, $name);
            $v_esc = mysqli_real_escape_string($connection_server, $val);
            $q_ex = @mysqli_query($connection_server, "SELECT id FROM sas_settings WHERE vendor_id='$vid' AND setting_name='$n_esc' LIMIT 1");
            if ($q_ex && mysqli_num_rows($q_ex) > 0) {
                @mysqli_query($connection_server, "UPDATE sas_settings SET setting_value='$v_esc' WHERE vendor_id='$vid' AND setting_name='$n_esc'");
            } else {
                @mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES ('$vid', '$n_esc', '$v_esc')");
            }
        }
        return true;
    }
}

if (!function_exists('bc_fintech_kyb_funding_status')) {
    /**
     * Evaluate whether a user meets the vendor's Business Upgrade minimum wallet funding requirement.
     *
     * @return array{required:float,current:float,shortfall:float,met:bool,mode:string}
     */
    function bc_fintech_kyb_funding_status($user, $vendor_id) {
        global $connection_server;
        $settings = bc_fintech_kyb_settings($vendor_id);
        $required = (float)$settings['min_funding'];
        $mode     = (string)$settings['funding_mode'];
        $vid      = (int)$vendor_id;
        $uid      = (int)($user['id'] ?? 0);
        $uname    = trim((string)($user['username'] ?? ''));

        if ($required <= 0.0) {
            return ['required' => 0.0, 'current' => 0.0, 'shortfall' => 0.0, 'met' => true, 'mode' => $mode];
        }

        $current = 0.0;
        if ($connection_server instanceof mysqli && $vid > 0) {
            if ($mode === 'current_balance') {
                if ($uid > 0) {
                    $qb = @mysqli_query($connection_server, "SELECT balance FROM sas_users WHERE id='$uid' AND vendor_id='$vid' LIMIT 1");
                    if ($qb && ($rb = mysqli_fetch_assoc($qb))) {
                        $current = max(0.0, (float)($rb['balance'] ?? 0));
                    } else {
                        $current = max(0.0, (float)($user['balance'] ?? 0));
                    }
                } else {
                    $current = max(0.0, (float)($user['balance'] ?? 0));
                }
            } else {
                if ($uname !== '') {
                    $stmt = @mysqli_prepare($connection_server, "SELECT COALESCE(SUM(discounted_amount), 0) AS total FROM sas_transactions WHERE vendor_id = ? AND username = ? AND status = 1 AND (type_alternative LIKE '%credit%' OR type_alternative LIKE '%received%' OR type_alternative LIKE '%commission%' OR type_alternative LIKE '%funding%' OR type_alternative LIKE '%deposit%')");
                    if ($stmt) {
                        mysqli_stmt_bind_param($stmt, "is", $vid, $uname);
                        mysqli_stmt_execute($stmt);
                        $res = mysqli_stmt_get_result($stmt);
                        $row = $res ? mysqli_fetch_assoc($res) : null;
                        $current = max(0.0, (float)($row['total'] ?? 0));
                        mysqli_stmt_close($stmt);
                    }
                }
                if ($current <= 0.0 && isset($user['balance'])) {
                    $current = max(0.0, (float)$user['balance']);
                }
            }
        }

        $shortfall = max(0.0, round($required - $current, 2));
        return [
            'required'  => round($required, 2),
            'current'   => round($current, 2),
            'shortfall' => $shortfall,
            'met'       => ($shortfall <= 0.0),
            'mode'      => $mode,
        ];
    }
}

if (!function_exists('bc_fintech_kyb_save_sole_prop_profile')) {
    function bc_fintech_kyb_save_sole_prop_profile($vendor_id, $user_id, array $profile) {
        global $connection_server;
        $vid = (int)$vendor_id;
        $uid = (int)$user_id;
        if ($vid <= 0 || $uid <= 0 || !($connection_server instanceof mysqli)) return false;
        $name = 'kyb_sole_prop_' . $uid;
        $val  = json_encode([
            'registration_type'    => 'unregistered',
            'business_address'     => trim((string)($profile['business_address'] ?? '')),
            'business_description' => trim((string)($profile['business_description'] ?? '')),
            'alt_doc_type'         => trim((string)($profile['alt_doc_type'] ?? '')),
            'saved_at'             => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
        $n_esc = mysqli_real_escape_string($connection_server, $name);
        $v_esc = mysqli_real_escape_string($connection_server, (string)$val);
        $q_ex = @mysqli_query($connection_server, "SELECT id FROM sas_settings WHERE vendor_id='$vid' AND setting_name='$n_esc' LIMIT 1");
        if ($q_ex && mysqli_num_rows($q_ex) > 0) {
            @mysqli_query($connection_server, "UPDATE sas_settings SET setting_value='$v_esc' WHERE vendor_id='$vid' AND setting_name='$n_esc'");
        } else {
            @mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES ('$vid', '$n_esc', '$v_esc')");
        }
        return true;
    }
}

if (!function_exists('bc_fintech_kyb_get_sole_prop_profile')) {
    function bc_fintech_kyb_get_sole_prop_profile($vendor_id, $user_id) {
        global $connection_server;
        $vid = (int)$vendor_id;
        $uid = (int)$user_id;
        if ($vid <= 0 || $uid <= 0 || !($connection_server instanceof mysqli)) return null;
        $n_esc = mysqli_real_escape_string($connection_server, 'kyb_sole_prop_' . $uid);
        $q = @mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id='$vid' AND setting_name='$n_esc' LIMIT 1");
        $r = $q ? mysqli_fetch_assoc($q) : null;
        if (!$r || empty($r['setting_value'])) return null;
        $d = json_decode((string)$r['setting_value'], true);
        return is_array($d) ? $d : null;
    }
}

/** Null-safe snapshot predicates for trusted, fixed column names only. */
function bc_fintech_kyb_snapshot_sql($row,$fields){
    global $connection_server;
    $sql='';foreach($fields as $field){
        if(!in_array($field,['kyb_reference','kyb_document','kyb_business_name','kyb_registration_no','kyb_category','kyb_submitted_at','email','username','account_type','kyc_status','kyc_refresh_required','kyc_id_expiry','status','is_blocked'],true))throw new InvalidArgumentException('Invalid KYB snapshot field.');
        $value=$row[$field]??null;
        $sql.=" AND `$field` <=> ".($value===null?'NULL':"'".mysqli_real_escape_string($connection_server,(string)$value)."'");
    }return $sql;
}

if (!function_exists('bc_fintech_kyb_submit')) {
    /**
     * Records a business upgrade request. Does NOT change account_type: approval does that.
     *
     * Returns true on success, or a string describing the validation failure.
     */
    function bc_fintech_kyb_submit($user, $vendor_id, array $fields) {
        global $connection_server;
        if (!($connection_server instanceof mysqli)) return 'Database unavailable.';
        if (!bc_fintech_schema_ready()) return 'Account policy tables are not ready.';
        $user_id = (int)($user['id'] ?? 0);
        $vendor_id = (int)$vendor_id;
        if ($user_id <= 0 || $vendor_id <= 0) return 'Invalid account.';

        // Only a personal account can request an upgrade; business is already there.
        $type = bc_fintech_account_type($user);
        if ($type === 'business') return 'This account is already a business account.';
        if ($type !== 'personal') return 'This account is not eligible for a business upgrade.';

        // Re-read rather than trusting the caller's copy: a second submit while a reviewer is
        // looking at the first one must not overwrite the evidence they are reviewing.
        $q_state = mysqli_query($connection_server, "SELECT kyb_status FROM sas_users WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        if (!$q_state || mysqli_num_rows($q_state) !== 1) return 'Account not found.';
        if ((int)(mysqli_fetch_assoc($q_state)['kyb_status'] ?? 0) === 1) return 'Your request is already under review.';

        $kyb_settings = bc_fintech_kyb_settings($vendor_id);
        if ((float)$kyb_settings['min_funding'] > 0.0) {
            $fs = bc_fintech_kyb_funding_status($user, $vendor_id);
            if (empty($fs['met'])) {
                return 'Business upgrade requires minimum wallet funding of NGN ' . number_format((float)$fs['required'], 2)
                    . ' (remaining shortfall: NGN ' . number_format((float)$fs['shortfall'], 2)
                    . '). Please fund your wallet first to get started.';
            }
        }

        $reg_type = strtolower(trim((string)($fields['registration_type'] ?? 'registered')));
        if ($reg_type !== 'unregistered') $reg_type = 'registered';
        if ($reg_type === 'unregistered' && empty($kyb_settings['allow_no_cac'])) {
            return 'Unregistered sole-proprietor upgrades are currently disabled. Please provide your CAC registration details.';
        }

        $name  = trim((string)($fields['business_name'] ?? ''));
        $regno = trim((string)($fields['registration_no'] ?? ''));
        $cat   = trim((string)($fields['category'] ?? ''));
        $doc   = trim((string)($fields['document'] ?? ''));
        $baddr = trim((string)($fields['business_address'] ?? ''));
        $bdesc = trim((string)($fields['business_description'] ?? ''));

        // These limits match the VARCHAR widths. mbstring is not guaranteed to be compiled in
        // (this deployment runs `php -n` in CI), so measure with a fallback that still counts
        // characters rather than bytes.
        $len = function ($v) {
            if (function_exists('mb_strlen')) return mb_strlen($v);
            $count = preg_match_all('/./us', $v);
            return $count === false ? strlen($v) : $count;
        };
        if ($name === '' || $len($name) > 200) return 'Enter the registered business name (200 characters max).';
        if (!array_key_exists($cat, bc_fintech_kyb_categories())) return 'Choose a valid business category.';

        if ($reg_type === 'unregistered') {
            if ($baddr === '' || $len($baddr) > 250) return 'Enter your business operating address (250 characters max).';
            if ($bdesc === '' || $len($bdesc) > 500) return 'Describe your business activities (500 characters max).';
            if ($regno === '') $regno = 'NO-CAC';
            if ($len($regno) > 80) $regno = substr($regno, 0, 80);
            if ($doc === '') $doc = 'NO-CAC-DECLARATION';
        } else {
            if ($regno === '' || $len($regno) > 80) return 'Enter the business registration number.';
            if ($doc === '') return 'Upload your business registration document.';
        }

        $esc = function ($v) use ($connection_server) { return mysqli_real_escape_string($connection_server, $v); };
        $ok = mysqli_query($connection_server, "UPDATE sas_users SET
            kyb_status=1,
            kyb_business_name='" . $esc($name) . "',
            kyb_registration_no='" . $esc($regno) . "',
            kyb_category='" . $esc($cat) . "',
            kyb_document='" . $esc($doc) . "',
            kyb_reference='" . $esc('KYB-' . strtoupper(bin2hex(random_bytes(5)))) . "',
            kyb_submitted_at=NOW(),
            kyb_reviewed_at=NULL,
            kyb_reviewed_by=NULL
            WHERE id='$user_id' AND vendor_id='$vendor_id' AND kyb_status IN (0,3) AND status=1 AND (is_blocked=0 OR is_blocked IS NULL) AND (account_type='personal' OR ((account_type IS NULL OR account_type='') AND account_level IN (1,2)))");
        if ($ok && mysqli_affected_rows($connection_server) === 1) {
            if ($reg_type === 'unregistered') {
                bc_fintech_kyb_save_sole_prop_profile($vendor_id, $user_id, [
                    'business_address'     => $baddr,
                    'business_description' => $bdesc,
                    'alt_doc_type'         => (string)($fields['alt_doc_type'] ?? ''),
                ]);
            }
            return true;
        }
        return 'Could not save the request.';
    }
}

if (!function_exists('bc_fintech_kyb_approve')) {
    /**
     * Approves a pending KYB request: the ONLY code path that promotes an account to business.
     *
     * In one step it sets account_type=business, records the reviewer, and revokes every live app
     * session (business accounts are web-only). account_level is untouched.
     *
     * Returns true, or a string explaining the refusal.
     */
    function bc_fintech_kyb_approve($user_id, $vendor_id, $reviewer, $expected_review = null) {
        global $connection_server;
        if (!($connection_server instanceof mysqli)) return 'Database unavailable.';
        $user_id = (int)$user_id;
        $vendor_id = (int)$vendor_id;
        $reviewer = substr(trim((string)$reviewer), 0, 120);
        if ($user_id <= 0 || $vendor_id <= 0) return 'Invalid account.';
        if ($reviewer === '') return 'Reviewer is required.';

        $q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        if (!$q || mysqli_num_rows($q) !== 1) return 'Account not found.';
        $row = mysqli_fetch_assoc($q);
        if($expected_review!==null && !hash_equals($expected_review,bc_kyb_review_fingerprint($row)))return 'Request changed. Reload the review queue.';
        if ((int)$row['kyb_status'] !== 1) return 'This request is not awaiting review.';
        if ((int)($row['status']??0)!==1 || !empty($row['is_blocked']))return 'This account cannot be approved.';
        if (!bc_kyc_approval_current($row))return 'Current approved KYC is required before Business approval.';
        $snapshot=bc_fintech_kyb_snapshot_sql($row,['kyb_reference','kyb_document','kyb_business_name','kyb_registration_no','kyb_category','kyb_submitted_at','email','username','account_type','kyc_status','kyc_refresh_required','kyc_id_expiry','status','is_blocked']);

        $rev = mysqli_real_escape_string($connection_server, $reviewer);
        $ok = mysqli_query($connection_server, "UPDATE sas_users SET
            account_type='business', account_type_source='kyb_approved', account_type_at=NOW(),
            kyb_status=2, kyb_reviewed_at=NOW(), kyb_reviewed_by='$rev'
            WHERE id='$user_id' AND vendor_id='$vendor_id' AND kyb_status=1$snapshot");
        if (!$ok || mysqli_affected_rows($connection_server) < 1) return 'Could not approve the request.';

        // Upgrade from encrypted Personal APP key to a fresh 60-day Business developer key.
        if (function_exists('bc_api_key_rotate_user')) {
            $biz_days = defined('BC_API_KEY_BUSINESS_DAYS') ? (int)BC_API_KEY_BUSINESS_DAYS : 60;
            bc_api_key_rotate_user($user_id, $vendor_id, $biz_days);
        }

        // Business is web-only: kill app sessions in the same operation.
        bc_app_token_revoke_all($user_id, $vendor_id, 'account_type');
        return true;
    }
}

if (!function_exists('bc_fintech_kyb_reject')) {
    /** Rejects a pending request. The account stays personal; the reason is kept for the user. */
    function bc_fintech_kyb_reject($user_id, $vendor_id, $reviewer, $reason = '', $expected_review = null) {
        global $connection_server;
        if (!($connection_server instanceof mysqli)) return 'Database unavailable.';
        $user_id = (int)$user_id;
        $vendor_id = (int)$vendor_id;
        $reviewer = substr(trim((string)$reviewer), 0, 120);
        if ($user_id <= 0 || $vendor_id <= 0) return 'Invalid account.';
        if ($reviewer === '') return 'Reviewer is required.';

        $q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        if (!$q || mysqli_num_rows($q) !== 1) return 'Account not found.';
        $row=mysqli_fetch_assoc($q);
        if($expected_review!==null && !hash_equals($expected_review,bc_kyb_review_fingerprint($row)))return 'Request changed. Reload the review queue.';
        if ((int)$row['kyb_status'] !== 1) return 'This request is not awaiting review.';

        $snapshot=bc_fintech_kyb_snapshot_sql($row,['kyb_reference','kyb_document','kyb_business_name','kyb_registration_no','kyb_category','kyb_submitted_at','email','username','account_type']);
        $rev = mysqli_real_escape_string($connection_server, $reviewer);
        $note = mysqli_real_escape_string($connection_server, substr(trim((string)$reason), 0, 2000));
        $ok = mysqli_query($connection_server, "UPDATE sas_users SET
            kyb_status=3, kyb_note='$note', kyb_reviewed_at=NOW(), kyb_reviewed_by='$rev'
            WHERE id='$user_id' AND vendor_id='$vendor_id' AND kyb_status=1$snapshot");
        return ($ok && mysqli_affected_rows($connection_server) > 0) ? true : 'Could not reject the request.';
    }
}

if (!function_exists('bc_fintech_kyb_pending')) {
    /** Review queue for one tenant, oldest first. Never returns another vendor's users. */
    function bc_fintech_kyb_pending($vendor_id, $limit = 100) {
        global $connection_server;
        $vendor_id = (int)$vendor_id;
        $limit = max(1, min(500, (int)$limit));
        $rows = [];
        if ($vendor_id <= 0 || !($connection_server instanceof mysqli)) return $rows;
        $q = mysqli_query($connection_server, "SELECT * FROM sas_users
            WHERE vendor_id='$vendor_id' AND kyb_status=1
            ORDER BY kyb_submitted_at ASC LIMIT $limit");
        if (!$q) return $rows;
        while ($r = mysqli_fetch_assoc($q)) $rows[] = $r;
        return $rows;
    }
}

if (!function_exists('bc_fintech_kyb_save_inline_kyc')) {
    /**
     * Save personal KYC evidence submitted alongside a Business KYB application when the user has
     * not completed personal KYC yet. Moves the account into kyc_status=1 (awaiting review) or 2
     * (if provider BVN/NIN auto-verified everything) so admin KYB approval is never deadlocked.
     *
     * @return array{ok:bool,message?:string,kyc_status:int,changed:bool}
     */
    function bc_fintech_kyb_save_inline_kyc($connection_server, $user, $vendor_id, array $post, array $files) {
        if (!($connection_server instanceof mysqli) || !is_array($user)) {
            return ['ok' => false, 'message' => 'Account verification is temporarily unavailable.', 'kyc_status' => 0, 'changed' => false];
        }
        $user_id = (int)($user['id'] ?? 0);
        $vendor_id = (int)$vendor_id;
        if ($user_id <= 0 || $vendor_id <= 0) {
            return ['ok' => false, 'message' => 'Invalid account.', 'kyc_status' => 0, 'changed' => false];
        }
        if (function_exists('bc_kyc_approval_current') && bc_kyc_approval_current($user)) {
            return ['ok' => true, 'kyc_status' => 2, 'changed' => false];
        }
        $current_kyc = (int)($user['kyc_status'] ?? 0);
        if ($current_kyc === 1) {
            return ['ok' => true, 'kyc_status' => 1, 'changed' => false];
        }

        $enabled_checks = function_exists('bc_kyc_enabled_checks') ? bc_kyc_enabled_checks($connection_server, $vendor_id) : [];
        $still_needed = ($enabled_checks && function_exists('bc_kyc_checks_pending'))
            ? bc_kyc_checks_pending($user, $enabled_checks)
            : [];
        $baseline_govt_id = empty($enabled_checks) && empty($user['govt_id_card']) && empty($user['kyc_api_verified']);
        if ($baseline_govt_id) {
            $still_needed = ['govt_id'];
        }

        $kyc_label = function ($k) {
            return function_exists('bc_kyc_check_label') ? bc_kyc_check_label($k) : ucwords(str_replace('_', ' ', (string)$k));
        };

        $upload_dir = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/') . '/uploads/kyc/';
        if ($upload_dir === '/uploads/kyc/') {
            $upload_dir = dirname(__DIR__) . '/uploads/kyc/';
        }
        if (!is_dir($upload_dir)) @mkdir($upload_dir, 0755, true);
        $htaccess_file = $upload_dir . '.htaccess';
        if (is_dir($upload_dir) && !file_exists($htaccess_file)) {
            @file_put_contents($htaccess_file, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        }

        $updates = [];
        $uploaded = [];
        $upload_errors = [];
        $av_scan_reports = [];
        $selfie_filename = '';

        // 1. Optional/enabled BVN and/or NIN supplied inline
        $inline_id_inputs = [];
        $bvn_raw = preg_replace('/[^0-9]/', '', (string)($post['kyc_bvn'] ?? ''));
        $nin_raw = preg_replace('/[^0-9]/', '', (string)($post['kyc_nin'] ?? ''));
        if ($bvn_raw !== '') $inline_id_inputs['bvn'] = $bvn_raw;
        if ($nin_raw !== '') $inline_id_inputs['nin'] = $nin_raw;
        $legacy_id_raw = preg_replace('/[^0-9]/', '', (string)($post['kyc_id_number'] ?? ''));
        $legacy_id_type = (($post['kyc_id_num_type'] ?? 'bvn') === 'nin') ? 'nin' : 'bvn';
        if ($legacy_id_raw !== '' && !isset($inline_id_inputs[$legacy_id_type])) {
            $inline_id_inputs[$legacy_id_type] = $legacy_id_raw;
        }
        foreach ($inline_id_inputs as $id_num_type => $id_num_raw) {
            if (strlen($id_num_raw) < 10) {
                return ['ok' => false, 'message' => 'Enter a valid 11-digit ' . strtoupper($id_num_type) . ' for personal KYC.', 'kyc_status' => $current_kyc, 'changed' => false];
            }
            $id_esc = mysqli_real_escape_string($connection_server, $id_num_raw);
            if (function_exists('verifyBvnNin') && function_exists('bc_kyc_provider_verify')) {
                $verification = verifyBvnNin(
                    $id_num_raw,
                    $id_num_type,
                    '',
                    '',
                    (string)($user['firstname'] ?? ''),
                    (string)($user['lastname'] ?? ''),
                    $vendor_id
                );
                $outcome = bc_kyc_provider_verify($connection_server, $vendor_id, $user_id, $id_num_type, $id_num_raw, $verification, 'KYC-' . strtoupper($id_num_type) . '-' . $user_id);
                if (($outcome['status'] ?? '') !== 'verified') {
                    mysqli_query($connection_server, "UPDATE sas_users SET $id_num_type='$id_esc', kyc_api_verified='0', kyc_provider=NULL, kyc_provider_ref=NULL, kyc_api_verified_at=NULL WHERE id='$user_id' AND vendor_id='$vendor_id'");
                }
            } else {
                mysqli_query($connection_server, "UPDATE sas_users SET $id_num_type='$id_esc', kyc_api_verified='0' WHERE id='$user_id' AND vendor_id='$vendor_id'");
            }
        }

        // 2. Manual personal KYC documents (govt_id, selfie, proof_of_address, liveliness_video)
        $kinds = [
            'govt_id'          => ['govt_id_card',     ['jpg', 'jpeg', 'png', 'webp', 'pdf'], 8,   'Government ID'],
            'selfie'           => ['kyc_face_image',   ['jpg', 'jpeg'],                       0.5, 'Live photo'],
            'proof_of_address' => ['proof_of_address', ['jpg', 'jpeg', 'png', 'webp', 'pdf'], 8,   'Proof of address'],
            'liveliness_video' => ['liveliness_video', ['mp4', 'webm'],                       3,   'Liveliness video'],
        ];
        foreach ($kinds as $input_name => $spec) {
            list($db_col, $exts, $max_mb, $label) = $spec;
            if (empty($files[$input_name]['name'])) continue;
            $err = $files[$input_name]['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($err !== UPLOAD_ERR_OK) {
                if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                    $upload_errors[] = "$label exceeds the server upload limit (" . ini_get('upload_max_filesize') . ').';
                } else {
                    $upload_errors[] = "$label failed to upload (code $err).";
                }
                continue;
            }
            $tmp = (string)($files[$input_name]['tmp_name'] ?? '');
            if (!is_uploaded_file($tmp)) {
                $upload_errors[] = "$label upload could not be verified.";
                continue;
            }
            if (($input_name === 'selfie' || $input_name === 'liveliness_video') && function_exists('bc_live_media_prepare')) {
                if (!bc_live_media_prepare($tmp, $input_name)) {
                    $detail = ($input_name === 'liveliness_video' && function_exists('bc_live_media_last_error')) ? (' ' . bc_live_media_last_error()) : '';
                    $upload_errors[] = "$label could not be validated.$detail";
                    continue;
                }
            }
            if (filesize($tmp) > $max_mb * 1024 * 1024) {
                $upload_errors[] = "$label exceeds the {$max_mb} MB size limit.";
                continue;
            }
            $ext = strtolower(pathinfo((string)$files[$input_name]['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $exts, true)) {
                $upload_errors[] = "$label has an unsupported file type (.$ext).";
                continue;
            }
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && @getimagesize($tmp) === false) {
                $upload_errors[] = "$label is not a valid image file.";
                continue;
            }
            if (function_exists('bc_kyc_av_scan_upload')) {
                $av_scan = bc_kyc_av_scan_upload($tmp, (string)$files[$input_name]['name'], $ext, [
                    'connection' => $connection_server,
                    'vendor_id'  => $vendor_id,
                    'user_id'    => $user_id,
                    'doc_kind'   => $input_name,
                ]);
                if (empty($av_scan['allowed'])) {
                    $upload_errors[] = "$label blocked by security scanner: " . (string)($av_scan['reason'] ?? 'Invalid or blank file.');
                    continue;
                }
                $av_scan_reports[$input_name] = [
                    'scan_mode'      => $av_scan['scan_mode'] ?? 'standard_antivirus',
                    'security_score' => (int)($av_scan['security_score'] ?? 95),
                    'reason'         => (string)($av_scan['reason'] ?? 'Clean'),
                ];
            }
            $filename = 'kyc_' . $user_id . '_' . $input_name . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
            if (move_uploaded_file($tmp, $upload_dir . $filename)) {
                $fn_esc = mysqli_real_escape_string($connection_server, $filename);
                $updates[] = "$db_col = '$fn_esc'";
                $uploaded[] = $input_name;
                if ($input_name === 'selfie') $selfie_filename = $filename;
            } else {
                $upload_errors[] = "$label could not be saved on the server.";
            }
        }

        if (!empty($updates)) {
            $updates[] = "kyc_status=0";
            $doc_type = (string)($post['doc_type'] ?? '');
            if (in_array($doc_type, ['BVN', 'NIN', 'Passport', "Driver's Licence", "Voter's Card", 'National ID'], true)) {
                $updates[] = "kyc_id_type = '" . mysqli_real_escape_string($connection_server, $doc_type) . "'";
            }
            if (in_array('govt_id', $uploaded, true))          $updates[] = "kyc_id_ok = 1";
            if (in_array('selfie', $uploaded, true))           $updates[] = "kyc_picture_ok = 1";
            if (in_array('liveliness_video', $uploaded, true)) $updates[] = "kyc_video_ok = 1";
            if (in_array('proof_of_address', $uploaded, true)) $updates[] = "kyc_address_ok = 1";
            if ($selfie_filename !== '') {
                $updates[] = "liveliness_picture = '" . mysqli_real_escape_string($connection_server, $selfie_filename) . "'";
            }
            $updates[] = "kyc_reject_reason = NULL";
            mysqli_query($connection_server, "UPDATE sas_users SET " . implode(", ", $updates) . " WHERE id='$user_id' AND vendor_id='$vendor_id'");
        }

        if (!empty($upload_errors)) {
            return ['ok' => false, 'message' => implode(' ', $upload_errors), 'kyc_status' => $current_kyc, 'changed' => !empty($updates)];
        }

        $q_after = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        $after = $q_after ? (mysqli_fetch_assoc($q_after) ?: $user) : $user;
        $remaining = ($enabled_checks && function_exists('bc_kyc_checks_pending'))
            ? bc_kyc_checks_pending($after, $enabled_checks)
            : ((empty($after['govt_id_card']) && empty($after['kyc_api_verified'])) ? ['govt_id'] : []);

        if (!empty($remaining)) {
            $missing_names = array_map($kyc_label, $remaining);
            return [
                'ok'         => false,
                'message'    => 'Complete your personal KYC alongside your Business details so an admin can approve your upgrade. Still needed: ' . implode(', ', $missing_names) . '.',
                'kyc_status' => (int)($after['kyc_status'] ?? 0),
                'changed'    => !empty($updates) || !empty($inline_id_inputs),
            ];
        }

        $after_status = (int)($after['kyc_status'] ?? 0);
        if ($after_status !== 2) {
            mysqli_query($connection_server, "UPDATE sas_users SET kyc_status=1, kyc_submitted_at=NOW(), kyc_reject_reason=NULL WHERE id='$user_id' AND vendor_id='$vendor_id'");
            $after['kyc_status'] = 1;
            $after_status = 1;

            if (function_exists('bc_kyc_is_ai_enabled') && function_exists('bc_kyc_ai_analyze_all') && function_exists('bc_kyc_ai_store_result')) {
                $ai_gate = bc_kyc_is_ai_enabled($connection_server, $vendor_id);
                if (!empty($ai_gate['enabled'])) {
                    $analysis = bc_kyc_ai_analyze_all($after, $enabled_checks);
                    $analysis['username'] = $after['username'] ?? '';
                    if (!empty($av_scan_reports)) $analysis['decision']['av_scans'] = $av_scan_reports;
                    bc_kyc_ai_store_result($connection_server, $user_id, $vendor_id, $analysis, false);
                }
            }
            if (function_exists('bc_compliance_notify_event')) {
                bc_compliance_notify_event($connection_server, 'user_kyc_submitted', [
                    'vendor_id' => $vendor_id,
                    'user'      => $after,
                ]);
            }
        }

        return ['ok' => true, 'kyc_status' => $after_status, 'changed' => true];
    }
}

/**
 * DGV7 phase 2 — marketing presentation helpers.
 *
 * The landing page and the dashboard both list services the tenant may not be able to sell yet.
 * These helpers answer one question honestly: "can a customer actually use this today?" — and
 * they answer it from the SAME three-way rule as the service matrix (status + provider_ready +
 * the tier switch), so a card can never advertise something the account gate would refuse.
 */

if (!function_exists('bc_fintech_marketing_services')) {
    /**
     * The marketing catalogue, in display order. Each entry declares which tiers it belongs to and
     * the blurb shown on its card. Keep this list presentational only: availability comes from the
     * matrix, never from here.
     */
    function bc_fintech_marketing_services() {
        return [
            'transfers' => [
                'name'  => 'USD Wallet',
                'copy'  => 'Hold NGN and receive USD from abroad into one account.',
                'tiers' => ['personal', 'business'],
            ],
            'cross_border' => [
                'name'  => 'Cross-border transfers',
                'copy'  => 'Send money to China and other corridors at a transparent rate.',
                'tiers' => ['personal', 'business'],
            ],
            'fx' => [
                'name'  => 'FX & conversion',
                'copy'  => 'Convert between supported currencies without hidden spread.',
                'tiers' => ['personal', 'business'],
            ],
            'esim' => [
                'name'  => 'Aggregator (Provider) eSIM',
                'copy'  => 'Stay connected in 100+ countries with a data eSIM.',
                'tiers' => ['personal'],
            ],
            'tuition' => [
                'name'  => 'Global tuition',
                'copy'  => 'Pay school and university fees abroad directly.',
                'tiers' => ['business'],
            ],
            'invoices' => [
                'name'  => 'Invoices',
                'copy'  => 'Bill international clients and get paid in your currency.',
                'tiers' => ['business'],
            ],
            'pos' => [
                'name'  => 'POS terminals',
                'copy'  => 'Take card payments at the counter with settlement to your wallet.',
                'tiers' => ['business'],
            ],
            'developer_api' => [
                'name'  => 'Developer API',
                'copy'  => 'Build on the platform with merchant keys and webhooks.',
                'tiers' => ['business'],
            ],
        ];
    }
}

if (!function_exists('bc_fintech_marketing_live')) {
    /**
     * Is one service buyable right now for this tenant and tier?
     *
     * Everything fails closed: an unknown service, a missing matrix row, a zero tenant or a null
     * tier all come back false. That matters because the card copy invites a purchase.
     */
    function bc_fintech_marketing_live($vendor_id, $tier, $service, ?array $catalogue = null) {
        $vendor_id = (int)$vendor_id;
        if ($vendor_id <= 0) return false;

        $tier = strtolower(trim((string)$tier));
        if (!in_array($tier, ['personal', 'business'], true)) return false;

        $service = strtolower(trim((string)$service));
        if ($service === '') return false;

        $catalogue = $catalogue === null ? bc_fintech_marketing_services() : $catalogue;
        // A service the catalogue does not describe is never advertised, live or otherwise.
        if (!isset($catalogue[$service])) return false;
        if (!in_array($tier, $catalogue[$service]['tiers'], true)) return false;

        $matrix = bc_fintech_matrix_read($vendor_id);
        if (!isset($matrix[$service])) return false;

        $row = $matrix[$service];
        $row['service_name'] = $service;
        return bc_fintech_tier_effective($row, $tier);
    }
}

if (!function_exists('bc_fintech_marketing_partition')) {
    /**
     * Split the catalogue into what can be sold now and what cannot, for one tier.
     *
     * Returns ['live' => [...], 'soon' => [...]], each entry carrying name/copy/service. The
     * "soon" bucket is NOT hidden by the callers: unavailable cards render dashed and labelled
     * "Coming soon". Hiding them would make the product look smaller than it is and would give a
     * tenant no signal that the service exists at all.
     */
    function bc_fintech_marketing_partition($vendor_id, $tier) {
        $tier = strtolower(trim((string)$tier));
        $catalogue = bc_fintech_marketing_services();
        $live = [];
        $soon = [];

        foreach ($catalogue as $service => $meta) {
            if (!in_array($tier, $meta['tiers'], true)) continue;
            $entry = [
                'service' => $service,
                'name'    => $meta['name'],
                'copy'    => $meta['copy'],
            ];
            if (bc_fintech_marketing_live($vendor_id, $tier, $service, $catalogue)) {
                $live[] = $entry;
            } else {
                $soon[] = $entry;
            }
        }

        return ['live' => $live, 'soon' => $soon];
    }
}

// ─────────────────────── Developer API Domain Verification ───────────────────────

if (!function_exists('bc_api_domain_normalize')) {
    /**
     * Normalizes a merchant API domain input (strips scheme, www., port, path) and validates RFC hostname syntax.
     * Rejects localhost / internal / reserved TLDs in production.
     */
    function bc_api_domain_normalize($raw, $allow_test_domains = false) {
        if (!is_string($raw)) return '';
        $d = strtolower(trim($raw));
        if ($d === '') return '';
        $d = preg_replace('/^[a-z][a-z0-9+\-.]*:\/\//i', '', $d);
        $d = explode('/', $d, 2)[0];
        $d = explode('?', $d, 2)[0];
        $d = explode('#', $d, 2)[0];
        $d = explode(':', $d, 2)[0];
        $d = preg_replace('/^www\./i', '', $d);
        $d = rtrim($d, '.');
        if ($d === '' || strlen($d) > 253) return '';
        if (!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/D', $d)) {
            return '';
        }
        if (!$allow_test_domains && preg_match('/\.(?:localhost|local|internal|arpa|invalid|test|example)\z/D', $d)) {
            return '';
        }
        return $d;
    }
}

if (!function_exists('bc_api_domain_is_business')) {
    /** True when the user is a Business account (explicit business tier, KYB approved, or legacy level 3). */
    function bc_api_domain_is_business($user) {
        if (!is_array($user) || empty($user)) return false;
        if (function_exists('bc_fintech_account_type')) {
            $tier = bc_fintech_account_type($user);
            if ($tier === 'business') return true;
            if ($tier === 'personal') return false;
        }
        return ((int)($user['account_level'] ?? 1) === 3) || ((int)($user['kyb_status'] ?? 0) === 2);
    }
}

if (!function_exists('bc_api_domain_is_verified')) {
    /**
     * True when the Business user's API domain is verified.
     * Legacy merchants who already had api_status=1 + a valid api_domain before domain verification
     * columns were introduced (no token/verification timestamp yet) remain honored seamlessly.
     */
    function bc_api_domain_is_verified($user) {
        if (!bc_api_domain_is_business($user)) return false;
        $domain = bc_api_domain_normalize((string)($user['api_domain'] ?? ''), true);
        if ($domain === '') return false;
        if ((int)($user['api_domain_verified'] ?? 0) === 1) return true;
        if ((int)($user['api_status'] ?? 0) === 1
            && empty($user['api_domain_token'])
            && empty($user['api_domain_verified_at'])) {
            return true;
        }
        return false;
    }
}

if (!function_exists('bc_api_domain_begin_verification')) {
    /**
     * Saves a merchant's normalized domain and generates (or preserves) a DNS/HTTPS verification token.
     * Changing to a new unverified domain resets verification and locks API access until verified.
     */
    function bc_api_domain_begin_verification($user_id, $vendor_id, $raw_domain, $allow_test_domains = false) {
        global $connection_server;
        $user_id = (int)$user_id;
        $vendor_id = (int)$vendor_id;
        if ($user_id <= 0 || $vendor_id <= 0 || !($connection_server instanceof mysqli)) {
            return ['ok' => false, 'error' => 'Database unavailable.'];
        }
        if (function_exists('bc_fintech_schema_ready') && !bc_fintech_schema_ready()) {
            return ['ok' => false, 'error' => 'Verification schema is not ready.'];
        }

        $domain = bc_api_domain_normalize((string)$raw_domain, $allow_test_domains);
        if ($domain === '') {
            return ['ok' => false, 'error' => 'Enter a valid public domain name (for example: yourbusiness.com).'];
        }

        $q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        $user = ($q && mysqli_num_rows($q) === 1) ? mysqli_fetch_assoc($q) : null;
        if (!$user || (int)($user['status'] ?? 0) !== 1 || !empty($user['is_blocked'])) {
            return ['ok' => false, 'error' => 'Account is not active.'];
        }
        if (!bc_api_domain_is_business($user)) {
            return ['ok' => false, 'error' => 'Complete Business KYB approval before verifying an API domain.'];
        }

        $dom_esc = mysqli_real_escape_string($connection_server, $domain);
        $dup = mysqli_query($connection_server, "SELECT id FROM sas_users WHERE vendor_id='$vendor_id' AND id!='$user_id' AND api_domain='$dom_esc' AND api_domain_verified=1 LIMIT 1");
        if ($dup && mysqli_num_rows($dup) > 0) {
            return ['ok' => false, 'error' => 'This domain is already verified on another account.'];
        }

        $current_domain = bc_api_domain_normalize((string)($user['api_domain'] ?? ''), true);
        if ($current_domain === $domain && bc_api_domain_is_verified($user)) {
            return [
                'ok'               => true,
                'already_verified' => true,
                'domain'           => $domain,
                'token'            => (string)($user['api_domain_token'] ?? ''),
                'txt_host'         => '_api-verification.' . $domain,
                'txt_value'        => 'vtu-api-verify=' . (string)($user['api_domain_token'] ?? ''),
                'well_known_url'   => 'https://' . $domain . '/.well-known/vtu-api-verify.txt',
            ];
        }

        $existing_tok = trim((string)($user['api_domain_token'] ?? ''));
        $token = ($current_domain === $domain && preg_match('/\A[a-f0-9]{48}\z/', $existing_tok))
            ? $existing_tok
            : bin2hex(random_bytes(24));
        $tok_esc = mysqli_real_escape_string($connection_server, $token);

        // Changing to a new/unverified domain requires re-verification before API access/key use.
        $ok = mysqli_query($connection_server, "UPDATE sas_users SET
            api_domain='$dom_esc',
            api_domain_verified=0,
            api_domain_token='$tok_esc',
            api_domain_verified_at=NULL,
            api_status=2
            WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        if (!$ok) {
            return ['ok' => false, 'error' => 'Could not save domain verification request.'];
        }

        return [
            'ok'               => true,
            'already_verified' => false,
            'domain'           => $domain,
            'token'            => $token,
            'txt_host'         => '_api-verification.' . $domain,
            'txt_value'        => 'vtu-api-verify=' . $token,
            'well_known_url'   => 'https://' . $domain . '/.well-known/vtu-api-verify.txt',
        ];
    }
}

if (!function_exists('bc_api_domain_verify_now')) {
    /**
     * Verifies ownership of the user's pending api_domain via DNS TXT or HTTPS .well-known file.
     * Upon success, marks api_domain_verified=1, sets api_status=1, and ensures a Business api_key exists.
     */
    function bc_api_domain_verify_now($user_id, $vendor_id, $method = 'auto', $dns_lookup = null, $http_lookup = null, $allow_test_domains = false) {
        global $connection_server;
        $user_id = (int)$user_id;
        $vendor_id = (int)$vendor_id;
        if ($user_id <= 0 || $vendor_id <= 0 || !($connection_server instanceof mysqli)) {
            return ['ok' => false, 'error' => 'Database unavailable.'];
        }
        if (function_exists('bc_fintech_schema_ready') && !bc_fintech_schema_ready()) {
            return ['ok' => false, 'error' => 'Verification schema is not ready.'];
        }

        $q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        $user = ($q && mysqli_num_rows($q) === 1) ? mysqli_fetch_assoc($q) : null;
        if (!$user || (int)($user['status'] ?? 0) !== 1 || !empty($user['is_blocked'])) {
            return ['ok' => false, 'error' => 'Account is not active.'];
        }
        if (!bc_api_domain_is_business($user)) {
            return ['ok' => false, 'error' => 'Complete Business KYB approval before verifying an API domain.'];
        }
        if ((int)($user['api_domain_verified'] ?? 0) === 1 && (int)($user['api_status'] ?? 0) !== 1) {
            return ['ok' => false, 'error' => 'Your domain is already verified, but API access is currently paused by an administrator. Please contact support.'];
        }

        $domain = bc_api_domain_normalize((string)($user['api_domain'] ?? ''), $allow_test_domains);
        $token = trim((string)($user['api_domain_token'] ?? ''));
        if ($domain === '' || $token === '') {
            return ['ok' => false, 'error' => 'Enter and save your domain name first to generate a verification token.'];
        }

        $dom_esc = mysqli_real_escape_string($connection_server, $domain);
        $dup = mysqli_query($connection_server, "SELECT id FROM sas_users WHERE vendor_id='$vendor_id' AND id!='$user_id' AND api_domain='$dom_esc' AND api_domain_verified=1 LIMIT 1");
        if ($dup && mysqli_num_rows($dup) > 0) {
            return ['ok' => false, 'error' => 'This domain is already verified on another account.'];
        }

        $expected_txt = 'vtu-api-verify=' . $token;
        $matched_method = '';
        $method = in_array($method, ['auto', 'dns', 'http'], true) ? $method : 'auto';

        // 1. DNS TXT check (_api-verification.<domain> or root <domain>)
        if ($method === 'auto' || $method === 'dns') {
            $hosts = ['_api-verification.' . $domain, $domain];
            foreach ($hosts as $host) {
                $records = is_callable($dns_lookup)
                    ? $dns_lookup($host)
                    : (@dns_get_record($host, DNS_TXT) ?: []);
                if (!is_array($records)) continue;
                foreach ($records as $rec) {
                    $txt = is_array($rec) ? (string)($rec['txt'] ?? '') : (is_string($rec) ? $rec : '');
                    $txt = trim($txt);
                    if ($txt !== '' && (hash_equals($expected_txt, $txt) || hash_equals($token, $txt))) {
                        $matched_method = 'dns';
                        break 2;
                    }
                }
            }
        }

        // 2. HTTPS well-known file check (https://<domain>/.well-known/vtu-api-verify.txt)
        $http_note = '';
        if ($matched_method === '' && ($method === 'auto' || $method === 'http')) {
            $url = 'https://' . $domain . '/.well-known/vtu-api-verify.txt';
            if (is_callable($http_lookup)) {
                $body = $http_lookup($url);
                if (is_string($body)) {
                    $trimmed = trim($body);
                    if (hash_equals($expected_txt, $trimmed) || hash_equals($token, $trimmed)) {
                        $matched_method = 'http';
                    }
                }
            } else {
                // SSRF guard: ensure domain does not resolve to private/reserved IPs before fetching.
                $resolved = @gethostbynamel($domain);
                $safe_ips = is_array($resolved) && !empty($resolved);
                if ($safe_ips) {
                    foreach ($resolved as $ip) {
                        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                            $safe_ips = false;
                            break;
                        }
                    }
                }
                if (!$safe_ips) {
                    $http_note = ' Domain DNS does not resolve to a public IPv4 address yet.';
                } elseif (function_exists('curl_init')) {
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_TIMEOUT        => 8,
                        CURLOPT_CONNECTTIMEOUT => 5,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                        CURLOPT_USERAGENT      => 'DGV7-DomainVerify/1.0',
                    ]);
                    $body = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if ($code === 200 && is_string($body) && strlen($body) <= 4096) {
                        $trimmed = trim($body);
                        if (hash_equals($expected_txt, $trimmed) || hash_equals($token, $trimmed)) {
                            $matched_method = 'http';
                        }
                    }
                }
            }
        }

        if ($matched_method === '') {
            return [
                'ok'    => false,
                'error' => 'Domain verification record not found for ' . $domain . '. Add TXT record "' . $expected_txt . '" at _api-verification.' . $domain . ' or upload https://' . $domain . '/.well-known/vtu-api-verify.txt, then try again.' . $http_note,
            ];
        }

        // Ensure a fresh Business API key is present if missing, expired, or still sealed as personal.
        $cur_key = (string)($user['api_key'] ?? '');
        $needs_key = ($cur_key === '')
            || (strpos($cur_key, 'v1:') === 0)
            || (function_exists('bc_api_key_is_expired') && bc_api_key_is_expired($user));
        if ($needs_key) {
            if (function_exists('bc_api_key_rotate_user')) {
                $biz_days = defined('BC_API_KEY_BUSINESS_DAYS') ? (int)BC_API_KEY_BUSINESS_DAYS : 60;
                bc_api_key_rotate_user($user_id, $vendor_id, $biz_days);
            } else {
                $new_key = bin2hex(random_bytes(32));
                mysqli_query($connection_server, "UPDATE sas_users SET api_key='$new_key', api_key_created_at=NOW(), api_key_expires_at=DATE_ADD(NOW(), INTERVAL 60 DAY) WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
            }
        }

        $ok = mysqli_query($connection_server, "UPDATE sas_users SET
            api_domain_verified=1,
            api_domain_verified_at=NOW(),
            api_status=1
            WHERE id='$user_id' AND vendor_id='$vendor_id' AND status=1 AND (is_blocked=0 OR is_blocked IS NULL) LIMIT 1");
        if (!$ok) {
            return ['ok' => false, 'error' => 'Verification succeeded but could not unlock API access. Please retry.'];
        }

        if (function_exists('bc_sec_audit')) {
            bc_sec_audit($vendor_id, 'user', (string)($user['username'] ?? ''), 'api_domain_verified', $domain, 'method=' . $matched_method);
        }

        return ['ok' => true, 'domain' => $domain, 'method' => $matched_method];
    }
}
