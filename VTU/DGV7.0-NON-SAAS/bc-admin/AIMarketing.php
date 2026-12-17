<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once("../func/bc-ai-engine.php");
include_once("../func/bc-promo-ads.php");
require_once "../func/bc-demo-mode.php";

$title = "AI Marketing Studio";
$vendor_id = (int)$get_logged_admin_details['id'];

if (isset($_POST['send-campaign']) && bc_is_demo_mode($connection_server)) {
    bc_demo_block_feature('AI Marketing Email Campaign');
}

bc_promo_ads_ensure_schema($connection_server);
bc_promo_ads_seed_defaults($connection_server, $vendor_id);

$ai_engine = ai_engine();
$assigned_model_raw = (string)(($get_logged_admin_details['ai_model_assigned'] ?? '') ?: (getSuperAdminOption('ai_default_model', '') ?? ''));
$assigned_model = ($assigned_model_raw !== '' && $ai_engine->isModelCompatible($assigned_model_raw)) ? $assigned_model_raw : $ai_engine->getDefaultModel();

$site_q = @mysqli_query($connection_server, "SELECT site_title FROM sas_site_details WHERE vendor_id='$vendor_id' LIMIT 1");
$site_data = ($site_q && ($sr = mysqli_fetch_assoc($site_q))) ? $sr : null;
$biz_name = !empty($get_logged_admin_details['company_name']) ? $get_logged_admin_details['company_name'] : ($site_data['site_title'] ?? 'Our VTU Platform');
$website_url = (string)($get_logged_admin_details['website_url'] ?? ($_SERVER['HTTP_HOST'] ?? ''));

$is_saas_mode = bc_ai_is_saas();
$copilot_cost_display = $is_saas_mode ? bc_ai_get_action_cost('marketing_copilot') : 0;

$themes = bc_promo_ad_themes();
$services_catalogue = bc_promo_ad_services($connection_server, $vendor_id);
$traffic_report = bc_promo_service_traffic_report($connection_server, $vendor_id, 30);

// ─── AJAX: AI Traffic-Aware Concise Ad Suggestion & Copy Generator ───────────
if (isset($_GET['action']) && in_array($_GET['action'], ['ai_suggest_ad', 'ai_write', 'ai_refine'], true)) {
    header('Content-Type: application/json');

    if (empty($_SESSION['admin_session'])) {
        echo json_encode(['status' => 'error', 'message' => 'Session expired. Please refresh the page.']);
        exit;
    }

    $token_bal = (int)($get_logged_admin_details['ai_token_balance'] ?? 0);
    $per_tx_cost = $copilot_cost_display;
    $plat = bc_ai_platform_status($connection_server, $vendor_id, 'marketing_copilot');
    if (empty($plat['available'])) {
        echo json_encode(['status' => 'error', 'message' => (string)$plat['reason'], 'copilot_cost' => $per_tx_cost, 'tokens_remaining' => $token_bal]);
        exit;
    }

    $action = $_GET['action'];

    if ($action === 'ai_suggest_ad') {
        $strategy = trim((string)($_POST['strategy'] ?? 'more_traffic'));
        if (!in_array($strategy, ['more_traffic', 'less_traffic', 'custom'], true)) {
            $strategy = 'more_traffic';
        }
        $custom_brief = trim((string)($_POST['brief'] ?? ''));
        $preferred_theme = trim((string)($_POST['color_theme'] ?? ''));
        if ($custom_brief !== '') {
            $safe_brief = bc_firewall_prompt($custom_brief);
            if ($safe_brief === false) {
                echo json_encode(['status' => 'error', 'message' => 'Your brief contains disallowed content. Please focus on VTU/fintech promotions.']);
                exit;
            }
        } else {
            $safe_brief = '';
        }

        $ranked = $strategy === 'less_traffic' ? $traffic_report['less_traffic'] : $traffic_report['most_traffic'];
        $top_candidates = array_slice($ranked, 0, 5);
        if (empty($top_candidates)) {
            $top_candidates = [['service_key' => 'data', 'label' => 'Buy Data Bundle', 'web_views' => 0, 'app_views' => 0, 'tx_count' => 0]];
        }
        $candidates_json = json_encode($top_candidates, JSON_UNESCAPED_SLASHES);
        $theme_keys = implode(', ', array_keys($themes));
        $strategy_desc = $strategy === 'less_traffic'
            ? 'LESS TRAFFIC strategy: pick the enabled service with the LOWEST traffic/orders to boost its visibility and convert idle users.'
            : ($strategy === 'more_traffic'
                ? 'MORE TRAFFIC strategy: pick the enabled service with the HIGHEST traffic/orders to maximize conversions on what users already love.'
                : 'CUSTOM BRIEF strategy: match the best service to the admin brief.');

        $prompt = "You are a fintech & VTU growth designer for '$biz_name' ($website_url).
Strategy: $strategy_desc
Available traffic candidates (last 30 days across website & mobile apps): $candidates_json
Available color_theme values: $theme_keys" . ($preferred_theme !== '' && isset($themes[$preferred_theme]) ? " (admin currently prefers $preferred_theme unless another fits better)" : "") . "
" . ($safe_brief !== '' ? "Admin extra note: \"$safe_brief\"\n" : "") . "
Create a PUNCHY, ULTRA-CONCISE 3D popup ad card that fits cleanly inside a small mobile modal (like OPay/fintech flash promo popups).
STRICT CHARACTER LIMITS — DO NOT EXCEED:
- top_headline: 2 short lines separated by \\n, MAX 26 characters total (e.g. \"5GB Data\\nFor ₦1,400\" or \"Spend ₦50K,\\nGet 50K Coins!\")
- badge_label: 1 to 3 words, MAX 18 chars (e.g. \"Data Deal\", \"Cash Rewards\")
- hero_value: giant focal text, MAX 14 chars (e.g. \"5GB\", \"\$10\", \"50,000 COINS\", \"2% OFF\")
- sub_value: short price OR short 3-4 word highlight pill, MAX 26 chars (e.g. \"₦1,400\" or \"Instant Wallet Delivery\")
- tagline: 3 to 5 words, MAX 30 chars (e.g. \"Fast data bundle\")
- cta_text: 2 to 3 words, MAX 18 chars (e.g. \"Buy Now\", \"Claim Now\")
- email_subject: catchy short email subject, MAX 55 chars
- email_body: ULTRA-CONCISE 2 short sentences (MAX 40 words total, plain text or <b> only) designed to sit right above the visual promo card in email.
- reason: 1 short sentence explaining why this service was chosen based on the traffic stats.

Return ONLY valid JSON with these exact keys:
{\"service_key\":\"\",\"color_theme\":\"\",\"title\":\"\",\"top_headline\":\"\",\"badge_label\":\"\",\"hero_value\":\"\",\"sub_value\":\"\",\"tagline\":\"\",\"cta_text\":\"\",\"email_subject\":\"\",\"email_body\":\"\",\"reason\":\"\"}";

        $start_time = microtime(true);
        $result = $ai_engine->chat($assigned_model, $prompt, ['temperature' => 0.7]);
        $duration = round((microtime(true) - $start_time) * 1000);

        if ($result['status'] !== 'success') {
            echo json_encode(['status' => 'error', 'message' => 'AI Error: ' . ($result['message'] ?? 'Unable to connect to AI engine.')]);
            exit;
        }

        $raw_resp = trim((string)$result['response']);
        $raw_resp = preg_replace('/^```(?:json)?\s*/i', '', $raw_resp);
        $raw_resp = preg_replace('/\s*```$/', '', $raw_resp);
        $parsed = json_decode($raw_resp, true);
        if (!is_array($parsed) && preg_match('/\{.*\}/s', $raw_resp, $jm)) {
            $parsed = json_decode($jm[0], true);
        }

        $fallback_svc = $top_candidates[0]['service_key'] ?? 'data';
        $chosen_svc = (string)($parsed['service_key'] ?? $fallback_svc);
        if (!isset($services_catalogue[$chosen_svc])) $chosen_svc = $fallback_svc;
        $chosen_theme = (string)($parsed['color_theme'] ?? ($preferred_theme ?: 'purple_glow'));
        if (!isset($themes[$chosen_theme])) $chosen_theme = isset($themes[$preferred_theme]) ? $preferred_theme : 'purple_glow';

        $ad_out = [
            'service_key'   => $chosen_svc,
            'color_theme'   => $chosen_theme,
            'title'         => mb_substr(trim((string)($parsed['title'] ?? ($services_catalogue[$chosen_svc]['label'] . ' Promo'))), 0, 80),
            'top_headline'  => mb_substr(trim((string)($parsed['top_headline'] ?? "Special Offer\nTap to Explore")), 0, 48),
            'badge_label'   => mb_substr(trim((string)($parsed['badge_label'] ?? $services_catalogue[$chosen_svc]['label'])), 0, 28),
            'hero_value'    => mb_substr(trim((string)($parsed['hero_value'] ?? 'HOT DEAL')), 0, 20),
            'sub_value'     => mb_substr(trim((string)($parsed['sub_value'] ?? 'Fast & Instant')), 0, 36),
            'tagline'       => mb_substr(trim((string)($parsed['tagline'] ?? 'Available on web & app')), 0, 40),
            'cta_text'      => mb_substr(trim((string)($parsed['cta_text'] ?? 'Try Now')), 0, 24),
            'email_subject' => mb_substr(trim((string)($parsed['email_subject'] ?? ($services_catalogue[$chosen_svc]['label'] . ' Deal Inside'))), 0, 90),
            'email_body'    => trim((string)($parsed['email_body'] ?? ('Unlock our latest offer on ' . $services_catalogue[$chosen_svc]['label'] . ' today. Tap the card below to get started instantly.'))),
            'reason'        => trim((string)($parsed['reason'] ?? ('Selected based on ' . ($strategy === 'less_traffic' ? 'lowest' : 'highest') . ' 30-day web & app traffic.'))),
        ];

        $billing = bc_ai_charge_vendor_tokens(
            $connection_server,
            $vendor_id,
            'marketing_copilot',
            'admin_' . ($get_logged_admin_details['email'] ?? 'admin'),
            'AI Promo Ad (' . $strategy . '): ' . $chosen_svc,
            (string)$assigned_model,
            (int)$duration,
            $per_tx_cost
        );
        if (empty($billing['ok'])) {
            echo json_encode(['status' => 'error', 'message' => ($billing['reason'] ?? '') ?: 'Insufficient AI token balance. Please top up in AI Business Suite.']);
            exit;
        }

        echo json_encode([
            'status'           => 'success',
            'ad'               => $ad_out,
            'tokens_remaining' => (int)($billing['tokens_remaining'] ?? $token_bal),
            'tokens_charged'   => $per_tx_cost,
        ]);
        exit;
    }

    // Standard concise email write / refine
    $raw_input = trim($_POST['content'] ?? '');
    if (empty($raw_input)) {
        echo json_encode(['status' => 'error', 'message' => $action === 'ai_write' ? 'Please describe what you want to promote.' : 'There is no content to refine yet.']);
        exit;
    }
    $safe_input = bc_firewall_prompt($raw_input);
    if ($safe_input === false) {
        echo json_encode(['status' => 'error', 'message' => 'Your request contains content that cannot be processed.']);
        exit;
    }

    if ($action === 'ai_write') {
        $prompt = "You are a fintech copywriter for '$biz_name' ($website_url).
Write ULTRA-CONCISE promo email copy for: \"$safe_input\".
Respond with \"SUBJECT: <short catchy subject>\" on line 1, a blank line, then a SHORT 2-3 sentence body (max 45 words total) so it pairs cleanly with a visual promo card.";
    } else {
        $refine_instructions = [
            'shorter'    => 'Make this ultra-short (2 sentences max, punchy like a mobile promo).',
            'persuasive' => 'Make this sharper, urgent, and conversion-focused in 2-3 short sentences.',
            'tone'       => 'Rewrite with a warm, friendly fintech tone in 2-3 short sentences.',
            'improve'    => 'Polish clarity and punchiness while keeping it concise (2-3 short sentences).',
        ];
        $refine_mode = trim($_POST['refine_mode'] ?? 'improve');
        $instruction = $refine_instructions[$refine_mode] ?? $refine_instructions['improve'];
        $prompt = "You are a marketing editor. $instruction
If \"SUBJECT:\" is present, preserve it on line 1. Return only the revised content.

Content:
$safe_input";
    }

    $start_time = microtime(true);
    $result = $ai_engine->chat($assigned_model, $prompt, ['temperature' => 0.8]);
    $duration = round((microtime(true) - $start_time) * 1000);

    if ($result['status'] === 'success') {
        $generated = trim((string)$result['response']);
        $billing = bc_ai_charge_vendor_tokens(
            $connection_server,
            $vendor_id,
            'marketing_copilot',
            'admin_' . ($get_logged_admin_details['email'] ?? 'admin'),
            ($action === 'ai_write' ? 'Marketing Write' : 'Marketing Refine') . ': ' . substr($safe_input, 0, 120),
            (string)$assigned_model,
            (int)$duration,
            $per_tx_cost
        );
        if (empty($billing['ok'])) {
            echo json_encode(['status' => 'error', 'message' => ($billing['reason'] ?? '') ?: 'Insufficient AI token balance. Please top up in AI Business Suite.']);
            exit;
        }
        $subject_out = '';
        $body_out = $generated;
        if (preg_match('/^\s*SUBJECT:\s*(.+)$/mi', $generated, $m)) {
            $subject_out = trim($m[1]);
            $body_out = trim(preg_replace('/^\s*SUBJECT:\s*.+$/mi', '', $generated, 1));
        }
        echo json_encode([
            'status'           => 'success',
            'subject'          => $subject_out,
            'body'             => $body_out,
            'tokens_remaining' => (int)($billing['tokens_remaining'] ?? $token_bal),
            'tokens_charged'   => $per_tx_cost,
        ]);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'AI Error: ' . ($result['message'] ?? 'Unable to connect to AI engine.')]);
    }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'campaign_progress') {
    header('Content-Type: application/json');
    $cid = (int)($_GET['campaign_id'] ?? 0);
    $progress = bc_get_mail_campaign_progress($connection_server, $cid, $vendor_id);
    echo json_encode($progress ?: ['status' => 'error', 'message' => 'Campaign not found.']);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'cancel_campaign') {
    header('Content-Type: application/json');
    $cid = (int)($_GET['campaign_id'] ?? 0);
    $result = bc_cancel_mail_campaign($connection_server, $cid, $vendor_id, false);
    echo json_encode($result);
    exit;
}

// ─── POST: Save Promo Display Mode (None / Specific / Random) ────────────────
if (isset($_POST['save_promo_display'])) {
    $choice = trim((string)($_POST['display_choice'] ?? 'none'));
    if ($choice === 'none') {
        bc_promo_ads_set_config($connection_server, $vendor_id, 'none', 0);
        $_SESSION['product_purchase_response'] = 'Promo popups stopped (None selected).';
    } elseif ($choice === 'random') {
        bc_promo_ads_set_config($connection_server, $vendor_id, 'random', 0);
        $_SESSION['product_purchase_response'] = 'Random rotation enabled across all active promo ads!';
    } elseif (ctype_digit($choice) && (int)$choice > 0) {
        bc_promo_ads_toggle_active($connection_server, $vendor_id, (int)$choice, 1);
        bc_promo_ads_set_config($connection_server, $vendor_id, 'single', (int)$choice);
        $_SESSION['product_purchase_response'] = 'Selected promo ad is now live on website & apps!';
    }
    header("Location: AIMarketing.php");
    exit();
}

// ─── POST: Create / Update Promo Ad Design ───────────────────────────────────
if (isset($_POST['save_promo_ad']) || isset($_POST['save_and_activate_ad'])) {
    $is_dp = isset($_POST['is_data_promo']) ? 1 : 0;
    $dp_dtype = '';
    $dp_net = '';
    $dp_api_id = 0;
    $dp_prod_id = 0;
    $dp_code = '';
    $dp_label = '';
    if ($is_dp === 1) {
        $plan_key_raw = trim((string)($_POST['promo_plan_key'] ?? ''));
        if ($plan_key_raw !== '' && substr_count($plan_key_raw, '|') >= 3) {
            $parts = explode('|', $plan_key_raw, 4);
            $dp_dtype = strtolower(trim($parts[0]));
            $dp_net = strtolower(trim($parts[1]));
            $dp_code = trim($parts[2]);
            $dp_api_id = (int)$parts[3];
        } else {
            $dp_dtype = strtolower(trim((string)($_POST['promo_data_type'] ?? '')));
            $dp_net = strtolower(trim((string)($_POST['promo_network'] ?? '')));
            $dp_code = trim((string)($_POST['promo_plan_code'] ?? ''));
            $dp_api_id = (int)($_POST['promo_api_id'] ?? 0);
        }
        $dp_prod_id = (int)($_POST['promo_product_id'] ?? 0);
        $dp_label = trim((string)($_POST['promo_plan_label'] ?? ''));
        $avail_plans_lookup = bc_promo_get_available_data_plans($connection_server, $vendor_id);
        $matched_plan = null;
        foreach ($avail_plans_lookup as $apl) {
            if ($apl['data_type'] === $dp_dtype && $apl['network'] === $dp_net && strtolower($apl['plan_code']) === strtolower($dp_code)) {
                if ($dp_api_id === 0 || $apl['api_id'] === $dp_api_id) {
                    $matched_plan = $apl;
                    break;
                }
                if ($matched_plan === null) {
                    $matched_plan = $apl;
                }
            }
        }
        if ($matched_plan !== null) {
            $dp_api_id = (int)$matched_plan['api_id'];
            $dp_prod_id = (int)$matched_plan['product_id'];
            $dp_code = (string)$matched_plan['plan_code'];
            if ($dp_label === '') {
                $dp_label = strtoupper($matched_plan['network']) . ' ' . $matched_plan['data_type_label'] . ' ' . $matched_plan['plan_name'];
            }
        }
    }

    $posted_ad_id = (int)($_POST['ad_id'] ?? 0);
    $save_and_activate = isset($_POST['save_and_activate_ad']);
    $saved_id = bc_promo_ads_save($connection_server, $vendor_id, [
        'id'                  => $posted_ad_id,
        'title'               => $_POST['title'] ?? 'Promo Offer',
        'color_theme'         => $_POST['color_theme'] ?? 'purple_glow',
        'top_headline'        => $_POST['top_headline'] ?? '',
        'badge_label'         => $_POST['badge_label'] ?? '',
        'hero_value'          => $_POST['hero_value'] ?? '',
        'sub_value'           => $_POST['sub_value'] ?? '',
        'tagline'             => $_POST['tagline'] ?? '',
        'cta_text'            => $_POST['cta_text'] ?? 'Explore Now',
        'target_service'      => $_POST['target_service'] ?? 'data',
        'is_data_promo'       => $is_dp,
        'promo_data_type'     => $dp_dtype,
        'promo_network'       => $dp_net,
        'promo_api_id'        => $dp_api_id,
        'promo_product_id'    => $dp_prod_id,
        'promo_plan_code'     => $dp_code,
        'promo_plan_label'    => $dp_label,
        'promo_price'         => $_POST['promo_price'] ?? '',
        'promo_target_levels' => $_POST['promo_target_levels'] ?? 'all',
        'promo_starts_at'     => $_POST['promo_starts_at'] ?? '',
        'promo_expires_at'    => $_POST['promo_expires_at'] ?? '',
        'is_active'           => ($save_and_activate || isset($_POST['is_active'])) ? 1 : 0,
        'ai_generated'        => !empty($_POST['ai_generated']) ? 1 : 0,
    ]);
    if ($saved_id > 0 && isset($_POST['save_and_activate_ad'])) {
        bc_promo_ads_set_config($connection_server, $vendor_id, 'single', $saved_id);
        $_SESSION['product_purchase_response'] = $is_dp
            ? 'Data plan promo saved (API price override active during validity window) & set LIVE!'
            : 'Ad design saved and set LIVE on website & mobile apps!';
    } elseif ($saved_id > 0) {
        $_SESSION['product_purchase_response'] = $is_dp
            ? 'Data plan promo saved! Promo price overrides original API pricing during its validity period.'
            : 'Ad design saved successfully!';
    } else {
        $err_detail = trim((string)($GLOBALS['bc_promo_save_error'] ?? ''));
        $_SESSION['product_purchase_response'] = 'Error saving ad design' . ($err_detail !== '' ? (': ' . $err_detail) : '.');
    }
    header("Location: AIMarketing.php?edit_ad=" . ($saved_id > 0 ? $saved_id : $posted_ad_id));
    exit();
}

// ─── POST: Toggle Active/Paused Status of a Promo Ad ─────────────────────────
if (isset($_POST['toggle_promo_ad'])) {
    $tog_id = (int)($_POST['toggle_ad_id'] ?? 0);
    $tog_val = !empty($_POST['toggle_to']) ? 1 : 0;
    if ($tog_id > 0 && bc_promo_ads_toggle_active($connection_server, $vendor_id, $tog_id, $tog_val)) {
        $_SESSION['product_purchase_response'] = $tog_val ? 'Promo ad activated.' : 'Promo ad paused.';
    }
    header("Location: AIMarketing.php");
    exit();
}

// ─── POST: Delete Promo Ad ───────────────────────────────────────────────────
if (isset($_POST['delete_promo_ad'])) {
    $del_id = (int)($_POST['delete_ad_id'] ?? 0);
    if ($del_id > 0 && bc_promo_ads_delete($connection_server, $vendor_id, $del_id)) {
        $_SESSION['product_purchase_response'] = 'Ad deleted.';
    }
    header("Location: AIMarketing.php");
    exit();
}

// ─── POST: Launch Email Campaign (optionally with embedded Visual Promo Card)
if (isset($_POST['send-campaign'])) {
    $subject = trim($_POST["subject"] ?? '');
    $body    = trim($_POST["body"] ?? '');
    $embed_ad_id = (int)($_POST['email_ad_id'] ?? 0);
    $status_cohort = trim($_POST['status_cohort'] ?? '');
    $account_level = (int)($_POST['account_level'] ?? 0);
    $external_raw  = [$_POST['paste_emails'] ?? ''];

    $full_body = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
    if ($body !== '' && strpos($body, '<') !== false) {
        $full_body = $body;
    }
    if ($embed_ad_id > 0) {
        $ad_obj = bc_promo_ads_get($connection_server, $vendor_id, $embed_ad_id);
        if ($ad_obj) {
            $card_html = bc_promo_ad_render_email_card($ad_obj, $website_url);
            $full_body = ($full_body !== '' ? '<div style="font-size:15px;line-height:1.5;margin-bottom:16px;">' . $full_body . '</div>' : '') . $card_html;
        }
    }

    if (!empty($subject) && !empty($full_body)) {
        $recipients = bc_resolve_campaign_recipients($connection_server, $vendor_id, $status_cohort, $account_level, $external_raw);
        if (!empty($recipients)) {
            $campaign_id = bc_enqueue_mail_campaign($connection_server, $vendor_id, $subject, $full_body, $recipients, 'aimarketing', $biz_name, $website_url);
            $_SESSION["product_purchase_response"] = "Campaign queued! Sending to " . count($recipients) . " recipient(s) in the background.";
            header("Location: AIMarketing.php?tab=email&campaign=$campaign_id");
        } else {
            $_SESSION["product_purchase_response"] = "Error: No valid recipients found for the selected targeting.";
            header("Location: AIMarketing.php?tab=email");
        }
    } else {
        $_SESSION["product_purchase_response"] = "Error: Subject and Email Content (or Promo Card) are required.";
        header("Location: AIMarketing.php?tab=email");
    }
    exit();
}

$ads_list = bc_promo_ads_list($connection_server, $vendor_id, true);
$available_data_plans = bc_promo_get_available_data_plans($connection_server, $vendor_id);
$active_data_promos = bc_promo_get_active_data_promos($connection_server, $vendor_id);
$promo_cfg = bc_promo_ads_get_config($connection_server, $vendor_id);
$display_choice = 'none';
if ($promo_cfg['mode'] === 'random') $display_choice = 'random';
elseif ($promo_cfg['mode'] === 'single' && $promo_cfg['active_ad_id'] > 0) $display_choice = (string)$promo_cfg['active_ad_id'];

$edit_ad_id = (int)($_GET['edit_ad'] ?? 0);
$editing_ad = null;
if ($edit_ad_id > 0) {
    $editing_ad = bc_promo_ads_get($connection_server, $vendor_id, $edit_ad_id);
}
if (!$editing_ad && !empty($ads_list)) {
    $editing_ad = $ads_list[0];
}
if (!$editing_ad) {
    $editing_ad = [
        'id' => 0,
        'title' => 'New Promo Offer',
        'color_theme' => 'purple_glow',
        'top_headline' => "5GB Data\nFor ₦1,400",
        'badge_label' => 'Data Deal',
        'hero_value' => '5GB',
        'sub_value' => '₦1,400',
        'tagline' => 'Fast data bundle',
        'cta_text' => 'Buy Now',
        'target_service' => 'data',
        'is_data_promo' => 0,
        'promo_data_type' => '',
        'promo_network' => '',
        'promo_api_id' => 0,
        'promo_product_id' => 0,
        'promo_plan_code' => '',
        'promo_plan_label' => '',
        'promo_price' => '',
        'promo_target_levels' => 'all',
        'promo_starts_at' => '',
        'promo_expires_at' => '',
        'is_active' => 1,
    ];
}
$ed_plan_key = '';
if (!empty($editing_ad['is_data_promo']) && !empty($editing_ad['promo_data_type']) && !empty($editing_ad['promo_network']) && !empty($editing_ad['promo_plan_code'])) {
    $ed_plan_key = strtolower((string)$editing_ad['promo_data_type']) . '|' . strtolower((string)$editing_ad['promo_network']) . '|' . strtolower((string)$editing_ad['promo_plan_code']) . '|' . (int)($editing_ad['promo_api_id'] ?? 0);
}
$fmt_dt_local = function ($val) {
    $val = trim((string)$val);
    if ($val === '') return '';
    $ts = strtotime($val);
    return $ts !== false ? date('Y-m-d\TH:i', $ts) : '';
};

$recent_campaigns = bc_get_recent_mail_campaigns($connection_server, $vendor_id, 10);
$active_campaign_id = (int)($_GET['campaign'] ?? 0);
$active_tab = ($_GET['tab'] ?? '') === 'email' || $active_campaign_id > 0 ? 'email' : 'studio';

include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head($title, array("area" => "admin"));
?>
<style data-pkx="page-redesign">
.pk-app__wrap .card{border-radius:20px;border:1px solid rgba(15,23,42,.06)}
.pk-app__wrap .form-control,.pk-app__wrap .form-select{border-radius:12px}
.pk-app__wrap .btn{border-radius:12px;font-weight:700}
.pk-app__wrap .badge{border-radius:999px}
.studio-hero{
    background:linear-gradient(135deg,#0f172a 0%,#1e1b4b 55%,#312e81 100%);
    border-radius:24px;padding:1.8rem 2rem;color:#fff;margin-bottom:1.5rem;
    box-shadow:0 20px 45px -18px rgba(15,23,42,.55);
}
.studio-stat{background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.18);border-radius:16px;padding:.75rem 1rem;backdrop-filter:blur(8px)}
.studio-pills .nav-link{border-radius:999px;padding:.65rem 1.35rem;font-weight:700;color:#475569;background:#fff;border:1px solid #e2e8f0}
.studio-pills .nav-link.active{background:var(--brand);color:var(--brand-fg);border-color:var(--brand)}
.theme-swatch-btn{
    border:2px solid #e2e8f0;border-radius:14px;padding:.55rem .5rem;background:#fff;cursor:pointer;text-align:center;transition:.16s;
}
.theme-swatch-btn:hover{transform:translateY(-1px);border-color:#94a3b8}
.theme-swatch-btn.active{border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.18)}
.theme-swatch-dot{height:28px;border-radius:10px;margin-bottom:4px}
.ad-lib-item{border:1.5px solid #e2e8f0;border-radius:16px;padding:.85rem;background:#fff;transition:.15s}
.ad-lib-item:hover{border-color:#93c5fd;background:#f8fafc}
.ad-lib-item.is-editing{border-color:#2563eb;background:#eff6ff}
.phone-preview-shell{
    background:#0b1120;border-radius:30px;padding:24px 14px;border:6px solid #1e293b;
    box-shadow:0 24px 55px -16px rgba(15,23,42,.65);
    min-height:520px;display:flex;flex-direction:column;align-items:center;justify-content:center;
    position:relative;overflow:hidden;
}
.phone-preview-bg{
    position:absolute;inset:0;opacity:.14;
    background:radial-gradient(circle at 20% 20%,#fff 0,transparent 40%),repeating-linear-gradient(180deg,rgba(255,255,255,.15) 0 42px,transparent 42px 60px);
    pointer-events:none;
}
.pv-stage{position:relative;z-index:2;width:100%;max-width:310px;text-align:center;display:flex;flex-direction:column;align-items:center}
.pv-sunburst{
    position:absolute;top:50%;left:50%;width:330px;height:330px;transform:translate(-50%,-52%);
    border-radius:50%;pointer-events:none;z-index:0;
    -webkit-mask-image:radial-gradient(circle, rgba(0,0,0,1) 18%, transparent 68%);
    mask-image:radial-gradient(circle, rgba(0,0,0,1) 18%, transparent 68%);
}
.pv-headline{position:relative;z-index:4;font-size:1.48rem;font-weight:900;line-height:1.12;margin-bottom:14px;-webkit-background-clip:text;-webkit-text-fill-color:transparent;}
.pv-card-wrap{position:relative;width:100%;max-width:292px;height:218px;z-index:2;display:flex;align-items:center;justify-content:center}
.pv-art-layer{position:absolute;inset:-20px -14px;pointer-events:none;z-index:3;filter:drop-shadow(0 6px 14px rgba(0,0,0,.35))}
.pv-art-layer .bc-glass-art{width:100%;height:100%;display:block}
.pv-card{
    position:relative;z-index:2;width:205px;border-radius:22px;padding:18px 14px;color:#fff;
    border:2px solid rgba(255,255,255,.55);overflow:visible;
    backdrop-filter:blur(18px) saturate(160%);-webkit-backdrop-filter:blur(18px) saturate(160%);
}
.pv-card::before{content:'';position:absolute;inset:0;border-radius:20px;background:linear-gradient(132deg,rgba(255,255,255,.42) 0%,rgba(255,255,255,.08) 42%,transparent 60%);pointer-events:none}
.pv-card::after{content:'';position:absolute;inset:5px;border-radius:17px;border:1px solid rgba(255,255,255,.26);pointer-events:none}
.pv-card-wrap.is-wallet .pv-card{width:225px;transform:rotate(-5deg);padding:18px 20px}
.pv-card-wrap.is-wallet .pv-card::after{border:1.5px dashed rgba(255,255,255,.34)}
.pv-wallet-clasp{display:none}
.pv-card-wrap.is-wallet .pv-wallet-clasp{
    display:flex;align-items:center;justify-content:center;position:absolute;right:-12px;top:50%;transform:translateY(-50%);
    width:34px;height:30px;border-radius:8px 14px 14px 8px;z-index:4;
    background:linear-gradient(160deg,#22c55e,#15803d);border:2px solid rgba(255,255,255,.55);box-shadow:0 6px 14px rgba(0,0,0,.35);
}
.pv-card-wrap.is-wallet .pv-wallet-clasp::before{
    content:'';width:10px;height:10px;border-radius:50%;background:linear-gradient(145deg,#fef08a,#d97706);border:1.5px solid #fffbeb;
}
.pv-card-wrap.is-rewards .pv-card{width:225px;transform:rotate(-2.5deg)}
.pv-badge{font-size:.86rem;font-weight:800;opacity:.96;margin-bottom:2px;position:relative;z-index:2}
.pv-hero{
    font-size:2.3rem;font-weight:900;line-height:1.02;letter-spacing:-.03em;position:relative;z-index:2;
    background:linear-gradient(180deg,#ffffff 30%,rgba(224,242,254,.92) 100%);-webkit-background-clip:text;-webkit-text-fill-color:transparent;
    filter:drop-shadow(0 3px 8px rgba(0,0,0,.3));
}
.pv-card-wrap.is-wallet .pv-hero,.pv-card-wrap.is-rewards .pv-hero{
    background:linear-gradient(180deg,#fef9c3 15%,#facc15 65%,#f59e0b 100%);-webkit-background-clip:text;-webkit-text-fill-color:transparent;
}
.pv-sub-price{font-size:1.45rem;font-weight:900;margin-top:4px;position:relative;z-index:2}
.pv-sub-pill{display:inline-block;padding:5px 12px;border-radius:999px;font-size:.72rem;font-weight:900;margin-top:8px;position:relative;z-index:2}
.pv-tag{font-size:.78rem;font-weight:700;opacity:.94;margin-top:7px;position:relative;z-index:2}
.pv-cta{position:relative;z-index:4;margin-top:16px;padding:10px 30px;border-radius:999px;font-weight:900;font-size:.98rem;border:2px solid rgba(255,255,255,.65);display:inline-block;overflow:hidden}
.pv-cta::before{content:'';position:absolute;top:2px;left:8%;right:8%;height:44%;border-radius:999px;background:linear-gradient(180deg,rgba(255,255,255,.52),rgba(255,255,255,.06));pointer-events:none}
.pv-close{position:relative;z-index:4;margin-top:12px;width:36px;height:36px;border-radius:50%;border:1.5px solid rgba(255,255,255,.65);background:rgba(255,255,255,.12);backdrop-filter:blur(8px);color:#fff;display:grid;place-items:center;font-size:.9rem}
.traffic-pill{border:1px solid #e2e8f0;border-radius:12px;padding:.55rem .75rem;background:#f8fafc;font-size:.78rem}
.ai-spinner{display:inline-block;width:1rem;height:1rem;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:ai-spin .7s linear infinite}
@keyframes ai-spin{to{transform:rotate(360deg)}}
</style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "AI Marketing Studio", "crumb" => "Home / AI Marketing")); ?>

<section class="section">
    <!-- Hero Header -->
    <div class="studio-hero">
        <div class="row g-3 align-items-center">
            <div class="col-lg-7">
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <span class="badge bg-primary bg-opacity-25 text-white border border-white border-opacity-25 px-3 py-1">
                        <i class="bi bi-stars me-1"></i><?php echo $is_saas_mode ? 'SAAS AI Studio' : 'Direct AI Studio'; ?>
                    </span>
                    <span class="badge bg-<?php echo $promo_cfg['mode'] === 'none' ? 'secondary' : 'success'; ?> px-3 py-1">
                        <?php if ($promo_cfg['mode'] === 'random'): ?>
                            <i class="bi bi-shuffle me-1"></i>Popup Live: Random All Active
                        <?php elseif ($promo_cfg['mode'] === 'single' && $promo_cfg['active_ad_id'] > 0): ?>
                            <i class="bi bi-broadcast me-1"></i>Popup Live: Ad #<?php echo (int)$promo_cfg['active_ad_id']; ?>
                        <?php else: ?>
                            <i class="bi bi-pause-circle me-1"></i>Popup Stopped (None)
                        <?php endif; ?>
                    </span>
                </div>
                <h2 class="fw-bold mb-1">AI Marketing &amp; 3D Promo Popups</h2>
                <p class="small opacity-75 mb-0">
                    Design high-converting login popup ads for <strong><?php echo htmlspecialchars($biz_name); ?></strong> across Website &amp; Mobile Apps, attach them to email broadcasts, and let AI target your highest or lowest traffic services.
                </p>
            </div>
            <div class="col-lg-5">
                <div class="row g-2">
                    <div class="col-6">
                        <div class="studio-stat">
                            <div class="small opacity-75">AI Token Balance</div>
                            <div class="fs-5 fw-bold"><i class="bi bi-coin me-1 text-warning"></i><span id="tokenBalanceLabel"><?php echo $is_saas_mode ? number_format((int)($get_logged_admin_details['ai_token_balance'] ?? 0)) : 'Unlimited'; ?></span></div>
                            <div style="font-size:.7rem;" class="opacity-75"><?php echo $is_saas_mode ? ($copilot_cost_display . ' token(s) / AI action') : 'Direct API key'; ?></div>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="studio-stat">
                            <div class="small opacity-75">Saved Promo Ads</div>
                            <div class="fs-5 fw-bold"><?php echo count($ads_list); ?> <span class="fs-6 fw-normal opacity-75">Designs</span></div>
                            <a href="ServiceControl.php#sc-promo-ads-section" class="text-warning text-decoration-none" style="font-size:.72rem;font-weight:700;">Service Control <i class="bi bi-arrow-right"></i></a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Studio Navigation Pills -->
    <ul class="nav nav-pills studio-pills gap-2 mb-4" role="tablist">
        <li class="nav-item">
            <button class="nav-link <?php echo $active_tab === 'studio' ? 'active' : ''; ?>" data-bs-toggle="pill" data-bs-target="#tab-promo-studio" type="button">
                <i class="bi bi-phone-vibrate me-1"></i>3D Popup Ads &amp; AI Generator
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $active_tab === 'email' ? 'active' : ''; ?>" data-bs-toggle="pill" data-bs-target="#tab-email-studio" type="button">
                <i class="bi bi-envelope-paper-fill me-1"></i>Email Broadcast &amp; Ad Cards
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <!-- TAB 1: 3D PROMO POPUP STUDIO + AI TRAFFIC-AWARE GENERATOR -->
        <div class="tab-pane fade <?php echo $active_tab === 'studio' ? 'show active' : ''; ?>" id="tab-promo-studio">
            <!-- Global Display Controller -->
            <div class="card shadow-sm mb-4">
                <div class="card-body p-3 p-md-4">
                    <form method="post" class="row g-3 align-items-end">
                        <div class="col-md-5">
                            <label class="form-label small fw-bold text-uppercase mb-1">Active Dashboard &amp; App Popup Rule</label>
                            <select name="display_choice" class="form-select">
                                <option value="none" <?php echo $display_choice === 'none' ? 'selected' : ''; ?>>None (Stop All Login Ads)</option>
                                <option value="random" <?php echo $display_choice === 'random' ? 'selected' : ''; ?>>Random (Randomly Rotate All Active Ads)</option>
                                <?php foreach ($ads_list as $ad_opt): ?>
                                    <option value="<?php echo (int)$ad_opt['id']; ?>" <?php echo $display_choice === (string)$ad_opt['id'] ? 'selected' : ''; ?>>
                                        Show Ad #<?php echo (int)$ad_opt['id']; ?> — <?php echo htmlspecialchars((string)$ad_opt['title']); ?> (<?php echo htmlspecialchars((string)$ad_opt['hero_value']); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" name="save_promo_display" class="btn btn-primary w-100 py-2">
                                <i class="bi bi-check2-circle me-1"></i>Apply Display Rule
                            </button>
                        </div>
                        <div class="col-md-4 text-md-end">
                            <span class="small text-muted d-block">Also synced with <a href="ServiceControl.php#sc-promo-ads-section" class="fw-bold">Service Control Center</a>.</span>
                        </div>
                    </form>
                </div>
            </div>

            <div class="row g-4">
                <!-- Left/Center: AI Traffic Generator + Editable Form + Library -->
                <div class="col-lg-7">
                    <!-- AI Traffic-Aware Suggestion & Concise Copy Generator -->
                    <div class="card shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <div>
                                    <h5 class="fw-bold mb-0"><i class="bi bi-robot text-primary me-2"></i>AI Traffic-Aware Ad Generator</h5>
                                    <p class="small text-muted mb-0">Let AI pick a service based on real web &amp; app traffic and write concise card copy.</p>
                                </div>
                                <span class="badge bg-primary bg-opacity-10 text-primary px-3 py-2">
                                    <?php echo $is_saas_mode ? ($copilot_cost_display . ' token(s)/use') : 'Free (Direct AI)'; ?>
                                </span>
                            </div>

                            <!-- 30-Day Traffic Snapshot -->
                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <div class="traffic-pill h-100">
                                        <div class="fw-bold text-danger mb-1"><i class="bi bi-fire me-1"></i>Most Traffic (Top 3)</div>
                                        <?php foreach (array_slice($traffic_report['most_traffic'], 0, 3) as $tr): ?>
                                            <div class="d-flex justify-content-between">
                                                <span class="text-truncate"><?php echo htmlspecialchars($tr['label']); ?></span>
                                                <span class="fw-bold text-dark"><?php echo (int)$tr['web_views']; ?>w / <?php echo (int)$tr['app_views']; ?>a / <?php echo (int)$tr['tx_count']; ?>tx</span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="traffic-pill h-100">
                                        <div class="fw-bold text-primary mb-1"><i class="bi bi-graph-up-arrow me-1"></i>Less Traffic (Top 3 to Boost)</div>
                                        <?php foreach (array_slice($traffic_report['less_traffic'], 0, 3) as $tr): ?>
                                            <div class="d-flex justify-content-between">
                                                <span class="text-truncate"><?php echo htmlspecialchars($tr['label']); ?></span>
                                                <span class="fw-bold text-dark"><?php echo (int)$tr['web_views']; ?>w / <?php echo (int)$tr['app_views']; ?>a / <?php echo (int)$tr['tx_count']; ?>tx</span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label small fw-bold">AI Targeting Strategy</label>
                                    <select id="aiStrategySelect" class="form-select">
                                        <option value="more_traffic">🔥 Advertise Page With More Traffic</option>
                                        <option value="less_traffic">📈 Advertise Page With Less Traffic</option>
                                        <option value="custom">✍️ Custom Promotion Brief</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-bold">Optional Promo Note (e.g. price/bonus)</label>
                                    <input type="text" id="aiPromoNote" class="form-control" placeholder="e.g. 5GB at ₦1,400 or 2% cashback">
                                </div>
                            </div>

                            <button type="button" id="btnAiSuggestAd" class="btn btn-primary w-100 py-2">
                                <i class="bi bi-magic me-1"></i>Suggest Service &amp; Generate Concise Ad ✨
                            </button>
                            <div id="aiSuggestReason" class="alert alert-info small mt-3 mb-0 d-none"></div>
                        </div>
                    </div>

                    <!-- Editable Ad Card Form -->
                    <div class="card shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h5 class="fw-bold mb-0"><i class="bi bi-palette2 text-primary me-2"></i><span id="editorModeHeading"><?php echo (int)$editing_ad['id'] > 0 ? ('Edit Ad #' . (int)$editing_ad['id']) : 'Create New Ad Design'; ?></span></h5>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-sm btn-primary" id="btnNewDataPromoAd">
                                        <i class="bi bi-tag-fill me-1"></i>New Data Promo
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnNewBlankAd">
                                        <i class="bi bi-plus-lg me-1"></i>New Ad
                                    </button>
                                </div>
                            </div>

                            <form method="post" id="adEditorForm">
                                <input type="hidden" name="ad_id" id="edAdId" value="<?php echo (int)$editing_ad['id']; ?>">
                                <input type="hidden" name="color_theme" id="edColorTheme" value="<?php echo htmlspecialchars((string)$editing_ad['color_theme']); ?>">
                                <input type="hidden" name="ai_generated" id="edAiGenerated" value="0">
                                <input type="hidden" name="promo_data_type" id="edPromoDataType" value="<?php echo htmlspecialchars((string)($editing_ad['promo_data_type'] ?? '')); ?>">
                                <input type="hidden" name="promo_network" id="edPromoNetwork" value="<?php echo htmlspecialchars((string)($editing_ad['promo_network'] ?? '')); ?>">
                                <input type="hidden" name="promo_api_id" id="edPromoApiId" value="<?php echo (int)($editing_ad['promo_api_id'] ?? 0); ?>">
                                <input type="hidden" name="promo_product_id" id="edPromoProductId" value="<?php echo (int)($editing_ad['promo_product_id'] ?? 0); ?>">
                                <input type="hidden" name="promo_plan_code" id="edPromoPlanCode" value="<?php echo htmlspecialchars((string)($editing_ad['promo_plan_code'] ?? '')); ?>">
                                <input type="hidden" name="promo_plan_label" id="edPromoPlanLabel" value="<?php echo htmlspecialchars((string)($editing_ad['promo_plan_label'] ?? '')); ?>">

                                <!-- Data Plan Promo & API Price Override Box -->
                                <div class="p-3 rounded-4 border bg-light mb-4" id="dataPromoSection">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                        <div class="form-check form-switch mb-0">
                                            <input class="form-check-input" type="checkbox" name="is_data_promo" id="edIsDataPromo" <?php echo !empty($editing_ad['is_data_promo']) ? 'checked' : ''; ?>>
                                            <label class="form-check-label fw-bold text-dark" for="edIsDataPromo">
                                                <i class="bi bi-lightning-charge-fill text-warning me-1"></i>Set as Data Plan Promo (Override API Pricing)
                                            </label>
                                        </div>
                                        <span class="badge bg-primary bg-opacity-10 text-primary"><?php echo count($active_data_promos); ?> Active Data Promo(s)</span>
                                    </div>
                                    <div class="small text-muted mt-1">
                                        While active &amp; within its validity period, the promo price overrides the original API pricing across Web, App &amp; API purchases. Create multiple ads to promote different data plans.
                                    </div>

                                    <div id="dataPromoFieldsWrap" class="mt-3 pt-3 border-top <?php echo !empty($editing_ad['is_data_promo']) ? '' : 'd-none'; ?>">
                                        <div class="row g-3">
                                            <div class="col-12">
                                                <label class="form-label small fw-bold">Select Data Plan (From API Pricing)</label>
                                                <select name="promo_plan_key" id="edPromoPlanSelect" class="form-select">
                                                    <option value="">— Choose a Data Plan —</option>
                                                    <?php
                                                    $grouped_plans = [];
                                                    foreach ($available_data_plans as $pl) {
                                                        $grp = strtoupper($pl['network']) . ' — ' . $pl['data_type_label'];
                                                        $grouped_plans[$grp][] = $pl;
                                                    }
                                                    foreach ($grouped_plans as $grp_label => $grp_items):
                                                    ?>
                                                    <optgroup label="<?php echo htmlspecialchars($grp_label); ?>">
                                                        <?php foreach ($grp_items as $pl):
                                                            $sel_match = ($ed_plan_key !== '' && $ed_plan_key === $pl['key']);
                                                        ?>
                                                        <option value="<?php echo htmlspecialchars($pl['key']); ?>"
                                                            data-dtype="<?php echo htmlspecialchars($pl['data_type']); ?>"
                                                            data-dlabel="<?php echo htmlspecialchars($pl['data_type_label']); ?>"
                                                            data-network="<?php echo htmlspecialchars($pl['network']); ?>"
                                                            data-api-id="<?php echo (int)$pl['api_id']; ?>"
                                                            data-product-id="<?php echo (int)$pl['product_id']; ?>"
                                                            data-code="<?php echo htmlspecialchars($pl['plan_code']); ?>"
                                                            data-name="<?php echo htmlspecialchars($pl['plan_name']); ?>"
                                                            data-smart-price="<?php echo htmlspecialchars((string)$pl['smart_price']); ?>"
                                                            data-api-price="<?php echo htmlspecialchars((string)$pl['api_price']); ?>"
                                                            data-days="<?php echo htmlspecialchars((string)$pl['days']); ?>"
                                                            <?php echo $sel_match ? 'selected' : ''; ?>>
                                                            <?php echo htmlspecialchars(strtoupper($pl['network']) . ' ' . $pl['data_type_label'] . ' — ' . $pl['plan_name'] . ' (' . $pl['days'] . 'd) · API: ₦' . number_format($pl['smart_price'], 2) . ' / Biz: ₦' . number_format($pl['api_price'], 2)); ?>
                                                        </option>
                                                        <?php endforeach; ?>
                                                    </optgroup>
                                                    <?php endforeach; ?>
                                                </select>
                                                <div id="edOriginalApiPriceHint" class="small text-muted mt-1"></div>
                                            </div>
                                            <div class="col-md-5">
                                                <label class="form-label small fw-bold">Promo Price (₦)</label>
                                                <input type="number" step="0.01" min="0.01" name="promo_price" id="edPromoPrice" class="form-control" value="<?php echo htmlspecialchars((string)($editing_ad['promo_price'] ?? '')); ?>" placeholder="e.g. 200.00">
                                            </div>
                                            <div class="col-md-7">
                                                <label class="form-label small fw-bold">Apply Promo Override To</label>
                                                <select name="promo_target_levels" id="edPromoTargetLevels" class="form-select">
                                                    <?php $ed_lvl = (string)($editing_ad['promo_target_levels'] ?? 'all'); ?>
                                                    <option value="all" <?php echo $ed_lvl === 'all' ? 'selected' : ''; ?>>All Users (Personal &amp; Business)</option>
                                                    <option value="smart" <?php echo $ed_lvl === 'smart' ? 'selected' : ''; ?>>Personal / Smart Users Only</option>
                                                    <option value="api" <?php echo $ed_lvl === 'api' ? 'selected' : ''; ?>>Business / API Users Only</option>
                                                </select>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label small fw-bold">Validity Starts At (Optional)</label>
                                                <input type="datetime-local" name="promo_starts_at" id="edPromoStarts" class="form-control" value="<?php echo htmlspecialchars($fmt_dt_local($editing_ad['promo_starts_at'] ?? '')); ?>">
                                                <div class="form-text" style="font-size:.7rem;">Leave blank to start immediately (server time: <?php echo htmlspecialchars(date('M j, H:i')); ?>).</div>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label small fw-bold">Validity Expires At <span class="text-danger">*</span></label>
                                                <input type="datetime-local" name="promo_expires_at" id="edPromoExpires" class="form-control" value="<?php echo htmlspecialchars($fmt_dt_local($editing_ad['promo_expires_at'] ?? '')); ?>">
                                            </div>
                                            <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2">
                                                <div class="d-flex flex-wrap align-items-center gap-1">
                                                    <span class="small text-muted me-1">Quick Duration:</span>
                                                    <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 promo-dur-btn" data-hours="24">+24h</button>
                                                    <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 promo-dur-btn" data-hours="72">+3d</button>
                                                    <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 promo-dur-btn" data-hours="168">+7d</button>
                                                    <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 promo-dur-btn" data-hours="336">+14d</button>
                                                    <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-2 promo-dur-btn" data-hours="720">+30d</button>
                                                </div>
                                                <button type="button" id="btnAutofillDataPromoCopy" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-magic me-1"></i>Fill Ad Card Copy
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Color Theme Swatches -->
                                <label class="form-label small fw-bold text-uppercase">1. Select Design Color Theme</label>
                                <div class="row g-2 mb-3">
                                    <?php foreach ($themes as $tk => $tmeta): ?>
                                    <div class="col-4 col-sm-2">
                                        <button type="button" class="theme-swatch-btn w-100 <?php echo $editing_ad['color_theme'] === $tk ? 'active' : ''; ?>" data-theme="<?php echo htmlspecialchars($tk); ?>">
                                            <div class="theme-swatch-dot" style="background:<?php echo $tmeta['swatch']; ?>;"></div>
                                            <div style="font-size:.66rem;font-weight:700;line-height:1.15;"><?php echo htmlspecialchars($tmeta['name']); ?></div>
                                        </button>
                                    </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">Ad Name (Internal)</label>
                                        <input type="text" name="title" id="edTitle" class="form-control" value="<?php echo htmlspecialchars((string)$editing_ad['title']); ?>" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">Destination Page (Web &amp; App)</label>
                                        <select name="target_service" id="edTargetService" class="form-select">
                                            <?php foreach ($services_catalogue as $sk => $sm): ?>
                                                <option value="<?php echo htmlspecialchars($sk); ?>" <?php echo $editing_ad['target_service'] === $sk ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($sm['label']); ?><?php echo $sm['enabled'] ? '' : ' (Disabled)'; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">Floating Top Headline (2 lines)</label>
                                        <textarea name="top_headline" id="edTopHeadline" rows="2" class="form-control" maxlength="120" required><?php echo htmlspecialchars((string)$editing_ad['top_headline']); ?></textarea>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">Card Header Label</label>
                                        <input type="text" name="badge_label" id="edBadgeLabel" class="form-control mb-2" maxlength="60" value="<?php echo htmlspecialchars((string)$editing_ad['badge_label']); ?>" placeholder="e.g. Data Deal">
                                        <label class="form-label small fw-bold">CTA Button Text</label>
                                        <input type="text" name="cta_text" id="edCtaText" class="form-control" maxlength="50" value="<?php echo htmlspecialchars((string)$editing_ad['cta_text']); ?>" placeholder="e.g. Buy Now" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-bold">Big Hero Offer</label>
                                        <input type="text" name="hero_value" id="edHeroValue" class="form-control" maxlength="60" value="<?php echo htmlspecialchars((string)$editing_ad['hero_value']); ?>" placeholder="e.g. 5GB" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-bold">Price / Highlight Pill</label>
                                        <input type="text" name="sub_value" id="edSubValue" class="form-control" maxlength="90" value="<?php echo htmlspecialchars((string)$editing_ad['sub_value']); ?>" placeholder="e.g. ₦1,400">
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-bold">Short Tagline</label>
                                        <input type="text" name="tagline" id="edTagline" class="form-control" maxlength="120" value="<?php echo htmlspecialchars((string)$editing_ad['tagline']); ?>" placeholder="e.g. Fast data bundle">
                                    </div>
                                </div>

                                <div class="form-check form-switch mt-3 mb-3">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="edIsActive" <?php echo !empty($editing_ad['is_active']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label small fw-bold" for="edIsActive">Include in active / random rotation pool</label>
                                </div>

                                <div class="d-flex flex-wrap gap-2">
                                    <button type="submit" name="save_promo_ad" class="btn btn-outline-primary flex-grow-1 py-2">
                                        <i class="bi bi-save2 me-1"></i>Save Design
                                    </button>
                                    <button type="submit" name="save_and_activate_ad" class="btn btn-success flex-grow-1 py-2">
                                        <i class="bi bi-broadcast me-1"></i>Save &amp; Set Live Now
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Saved Ad Designs Library -->
                    <div class="card shadow-sm">
                        <div class="card-body p-4">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h5 class="fw-bold mb-0"><i class="bi bi-collection-fill text-primary me-2"></i>Saved Ad Designs</h5>
                                <span class="badge bg-primary bg-opacity-10 text-primary"><?php echo count($active_data_promos); ?> Live Data Promo(s)</span>
                            </div>
                            <div class="row g-2">
                                <?php foreach ($ads_list as $ad_item):
                                    $th = $themes[$ad_item['color_theme']] ?? $themes['purple_glow'];
                                    $is_ed = ((int)$ad_item['id'] === (int)$editing_ad['id']);
                                    $v_stat = bc_promo_ad_validity_status($ad_item);
                                    $is_dp_item = !empty($ad_item['is_data_promo']);
                                ?>
                                <div class="col-md-6">
                                    <div class="ad-lib-item <?php echo $is_ed ? 'is-editing' : ''; ?>">
                                        <div class="d-flex align-items-center gap-2 mb-2">
                                            <span style="width:26px;height:26px;border-radius:8px;background:<?php echo $th['swatch']; ?>;flex:none;"></span>
                                            <div class="flex-grow-1 text-truncate">
                                                <div class="fw-bold small text-truncate"><?php echo htmlspecialchars((string)$ad_item['title']); ?></div>
                                                <div class="text-muted" style="font-size:.72rem;"><?php echo htmlspecialchars((string)$ad_item['hero_value']); ?> &middot; <?php echo htmlspecialchars((string)($services_catalogue[$ad_item['target_service']]['label'] ?? $ad_item['target_service'])); ?></div>
                                            </div>
                                            <span class="badge bg-<?php echo $v_stat['badge_class']; ?> bg-opacity-10 text-<?php echo $v_stat['badge_class']; ?>">
                                                <?php echo htmlspecialchars($v_stat['label']); ?>
                                            </span>
                                        </div>
                                        <?php if ($is_dp_item): ?>
                                        <div class="rounded-3 px-2 py-1 mb-2 bg-primary bg-opacity-10 text-primary" style="font-size:.72rem;">
                                            <div class="fw-bold text-truncate">
                                                <i class="bi bi-tag-fill me-1"></i><?php echo htmlspecialchars((string)($ad_item['promo_plan_label'] ?: (strtoupper((string)$ad_item['promo_network']) . ' ' . strtoupper((string)$ad_item['promo_data_type']) . ' ' . (string)$ad_item['promo_plan_code']))); ?>
                                            </div>
                                            <div>
                                                Promo: <strong>₦<?php echo number_format((float)$ad_item['promo_price'], 2); ?></strong>
                                                <?php if (!empty($ad_item['promo_expires_at']) && ($exp_t = strtotime((string)$ad_item['promo_expires_at'])) !== false): ?>
                                                    &middot; Ends <?php echo htmlspecialchars(date('M j, g:ia', $exp_t)); ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php endif; ?>
                                        <div class="d-flex flex-wrap gap-1">
                                            <button type="button" class="btn btn-sm btn-light border edit-ad-btn" data-ad='<?php echo htmlspecialchars(json_encode($ad_item), ENT_QUOTES); ?>'>Edit</button>
                                            <button type="button" class="btn btn-sm btn-outline-primary use-email-ad-btn" data-id="<?php echo (int)$ad_item['id']; ?>" data-subject="<?php echo htmlspecialchars(str_replace("\n", " ", (string)$ad_item['top_headline']), ENT_QUOTES); ?>">Email</button>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="toggle_ad_id" value="<?php echo (int)$ad_item['id']; ?>">
                                                <input type="hidden" name="toggle_to" value="<?php echo !empty($ad_item['is_active']) ? '0' : '1'; ?>">
                                                <button type="submit" name="toggle_promo_ad" class="btn btn-sm btn-outline-<?php echo !empty($ad_item['is_active']) ? 'warning' : 'primary'; ?>">
                                                    <?php echo !empty($ad_item['is_active']) ? 'Pause' : 'Resume'; ?>
                                                </button>
                                            </form>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="display_choice" value="<?php echo (int)$ad_item['id']; ?>">
                                                <button type="submit" name="save_promo_display" class="btn btn-sm btn-outline-success">Set Live</button>
                                            </form>
                                            <form method="post" class="d-inline" onsubmit="return confirm('Delete this ad design?');">
                                                <input type="hidden" name="delete_ad_id" value="<?php echo (int)$ad_item['id']; ?>">
                                                <button type="submit" name="delete_promo_ad" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Live 3D Popup Preview -->
                <div class="col-lg-5">
                    <div class="card shadow-sm position-sticky" style="top:84px;">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold mb-0"><i class="bi bi-eye-fill text-primary me-2"></i>Live Dashboard &amp; App Preview</h5>
                                <span class="badge bg-light text-dark border">Real-time</span>
                            </div>
                            <div class="phone-preview-shell">
                                <div class="phone-preview-bg"></div>
                                <div class="pv-stage">
                                    <div class="pv-sunburst" id="pvSunburst"></div>
                                    <div class="pv-headline" id="pvHeadline"></div>
                                    <div class="pv-card-wrap" id="pvCardWrap">
                                        <div class="pv-art-layer" id="pvArtLayer"></div>
                                        <div class="pv-card" id="pvCard">
                                            <div class="pv-wallet-clasp"></div>
                                            <div class="pv-badge" id="pvBadge"></div>
                                            <div class="pv-hero" id="pvHero"></div>
                                            <div id="pvSubWrap"></div>
                                            <div class="pv-tag" id="pvTag"></div>
                                            <div id="pvPromoExpiry" class="d-none" style="display:inline-block;margin-top:6px;padding:2px 8px;border-radius:999px;background:rgba(0,0,0,.32);color:#fef08a;font-size:.66rem;font-weight:800;position:relative;z-index:2;"></div>
                                        </div>
                                    </div>
                                    <div class="pv-cta" id="pvCta"></div>
                                    <div class="pv-close"><i class="bi bi-x-lg"></i></div>
                                </div>
                            </div>
                            <p class="small text-muted text-center mt-3 mb-0">
                                Automatically pops up when users log in to the Web Dashboard or Android/iOS apps.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 2: EMAIL CAMPAIGN & VISUAL PROMO CARDS -->
        <div class="tab-pane fade <?php echo $active_tab === 'email' ? 'show active' : ''; ?>" id="tab-email-studio">
            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="card shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold mb-0"><i class="bi bi-envelope-heart text-primary me-2"></i>Concise Email Campaign Builder</h5>
                                <button type="button" id="btnAiEmailWrite" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-magic me-1"></i>AI Write Short Copy
                                </button>
                            </div>

                            <form method="post" id="campaignForm">
                                <div class="mb-3">
                                    <label class="form-label small fw-bold">Attach Visual 3D Promo Card Design</label>
                                    <select name="email_ad_id" id="emailAdSelect" class="form-select">
                                        <option value="0">— Text-only email (no visual card) —</option>
                                        <?php foreach ($ads_list as $ad_opt): ?>
                                            <option value="<?php echo (int)$ad_opt['id']; ?>" data-ad='<?php echo htmlspecialchars(json_encode($ad_opt), ENT_QUOTES); ?>'>
                                                <?php echo htmlspecialchars((string)$ad_opt['title']); ?> (<?php echo htmlspecialchars((string)$ad_opt['hero_value']); ?> · <?php echo htmlspecialchars((string)($themes[$ad_opt['color_theme']]['name'] ?? $ad_opt['color_theme'])); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text">The selected promo card design renders inside the email with its colors and clickable CTA button!</div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold">Email Subject</label>
                                    <input type="text" id="genSubject" name="subject" class="form-control" placeholder="e.g. 5GB Data For ₦1,400 — Grab It Now!" required>
                                </div>

                                <div class="mb-2 d-flex flex-wrap gap-2" id="refineBar">
                                    <button type="button" class="btn btn-sm btn-outline-secondary refine-btn" data-refine="shorter">✂️ Shorter</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary refine-btn" data-refine="persuasive">🔥 Persuasive</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary refine-btn" data-refine="tone">😊 Warmer</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary refine-btn" data-refine="improve">✨ Polish</button>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold">Short Intro Message (optional when card is attached)</label>
                                    <textarea class="form-control" id="adText" name="body" rows="4" placeholder="Keep it short — 1 to 2 punchy sentences above your promo card."></textarea>
                                </div>

                                <div class="p-3 bg-light rounded-4 border mb-3">
                                    <h6 class="fw-bold text-primary mb-3"><i class="bi bi-send-fill me-2"></i>Audience Targeting</h6>
                                    <div class="row g-2">
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold">Registered Users</label>
                                            <select name="status_cohort" class="form-select">
                                                <option value="">-- Do not send to internal users --</option>
                                                <option value="all">All Users</option>
                                                <option value="active">Active Users Only</option>
                                                <option value="blocked">Blocked Users Only</option>
                                                <option value="deleted">Deleted Users Only</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold">Account Level</label>
                                            <select name="account_level" class="form-select">
                                                <option value="0">Any Level</option>
                                                <option value="1">Personal Accounts Only</option>
                                                <option value="3">Business Accounts Only</option>
                                            </select>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label small fw-bold">External Emails (comma or space separated)</label>
                                            <textarea name="paste_emails" class="form-control" rows="1" placeholder="user1@email.com, user2@email.com"></textarea>
                                        </div>
                                    </div>
                                </div>

                                <button type="submit" name="send-campaign" class="btn btn-success w-100 py-3">
                                    <i class="bi bi-envelope-paper-fill me-2"></i>Launch Email Campaign
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Live Send Report & History -->
                    <div class="card shadow-sm mb-4 <?php echo $active_campaign_id ? '' : 'd-none'; ?>" id="progressCard">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold mb-0"><i class="bi bi-broadcast-pin me-2"></i>Live Send Report</h6>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge bg-primary-subtle text-primary" id="progressStatus">—</span>
                                    <button type="button" class="btn btn-sm btn-outline-danger" id="cancelActiveBtn">Cancel</button>
                                </div>
                            </div>
                            <div class="progress mb-2" style="height:10px;border-radius:1rem;">
                                <div class="progress-bar bg-success" id="progressBarSent" style="width:0%"></div>
                                <div class="progress-bar bg-danger" id="progressBarFailed" style="width:0%"></div>
                            </div>
                            <div class="small text-muted">
                                <span id="progressSent">0</span> sent &middot; <span id="progressFailed">0</span> failed &middot; <span id="progressPending">0</span> pending of <span id="progressTotal">0</span> total
                            </div>
                        </div>
                    </div>

                    <div class="card shadow-sm">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3"><i class="bi bi-clock-history me-2"></i>Recent Email Campaigns</h6>
                            <?php if (empty($recent_campaigns)): ?>
                                <p class="text-muted small mb-0">No campaigns sent yet.</p>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead class="text-muted"><tr><th>Subject</th><th>Status</th><th>Sent</th><th>Failed</th><th>Total</th><th>Action</th></tr></thead>
                                        <tbody>
                                        <?php foreach ($recent_campaigns as $c): ?>
                                            <tr>
                                                <td class="text-truncate" style="max-width:200px;"><?php echo htmlspecialchars($c['subject']); ?></td>
                                                <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($c['status']); ?></span></td>
                                                <td><?php echo (int)$c['sent_count']; ?></td>
                                                <td><?php echo (int)$c['failed_count']; ?></td>
                                                <td><?php echo (int)$c['total_count']; ?></td>
                                                <td>
                                                    <?php if (in_array($c['status'], ['queued', 'sending'], true)): ?>
                                                        <button type="button" class="btn btn-sm btn-outline-danger cancel-campaign-btn" data-id="<?php echo (int)$c['id']; ?>" data-subject="<?php echo htmlspecialchars($c['subject'], ENT_QUOTES); ?>">Cancel</button>
                                                    <?php else: ?>—<?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Live Email Visual Preview -->
                <div class="col-lg-5">
                    <div class="card shadow-sm position-sticky" style="top:84px;">
                        <div class="card-body p-4">
                            <h5 class="fw-bold mb-3"><i class="bi bi-envelope-open text-primary me-2"></i>Live Email Preview</h5>
                            <div class="p-3 bg-light rounded-4 border">
                                <div class="small text-muted mb-1"><strong>Subject:</strong> <span id="emailPrevSubj">Exciting Offer Inside!</span></div>
                                <hr class="my-2">
                                <div class="small text-dark mb-3" id="emailPrevBody">Your short promotional message will appear here...</div>
                                <div id="emailPrevCardSlot"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
(function () {
    const THEMES = <?php echo json_encode($themes); ?>;
    const MOTIF_SVGS = <?php echo json_encode([
        'wifi_coins'  => bc_promo_ad_motif_svg('wifi_coins'),
        'wallet_cash' => bc_promo_ad_motif_svg('wallet_cash'),
        'gifts_coins' => bc_promo_ad_motif_svg('gifts_coins'),
        'globe_stars' => bc_promo_ad_motif_svg('globe_stars'),
    ]); ?>;
    const tokenLabel = document.getElementById('tokenBalanceLabel');

    // Editor Elements
    const edAdId = document.getElementById('edAdId');
    const edColor = document.getElementById('edColorTheme');
    const edTitle = document.getElementById('edTitle');
    const edSvc = document.getElementById('edTargetService');
    const edHead = document.getElementById('edTopHeadline');
    const edBadge = document.getElementById('edBadgeLabel');
    const edHero = document.getElementById('edHeroValue');
    const edSub = document.getElementById('edSubValue');
    const edTag = document.getElementById('edTagline');
    const edCta = document.getElementById('edCtaText');
    const edActive = document.getElementById('edIsActive');
    const edAiGen = document.getElementById('edAiGenerated');
    const edHeading = document.getElementById('editorModeHeading');

    // Data Plan Promo Elements
    const edIsDataPromo = document.getElementById('edIsDataPromo');
    const dataPromoFieldsWrap = document.getElementById('dataPromoFieldsWrap');
    const edPromoPlanSelect = document.getElementById('edPromoPlanSelect');
    const edPromoDataType = document.getElementById('edPromoDataType');
    const edPromoNetwork = document.getElementById('edPromoNetwork');
    const edPromoApiId = document.getElementById('edPromoApiId');
    const edPromoProductId = document.getElementById('edPromoProductId');
    const edPromoPlanCode = document.getElementById('edPromoPlanCode');
    const edPromoPlanLabel = document.getElementById('edPromoPlanLabel');
    const edPromoPrice = document.getElementById('edPromoPrice');
    const edPromoTargetLevels = document.getElementById('edPromoTargetLevels');
    const edPromoStarts = document.getElementById('edPromoStarts');
    const edPromoExpires = document.getElementById('edPromoExpires');
    const edOrigHint = document.getElementById('edOriginalApiPriceHint');
    const pvPromoExpiry = document.getElementById('pvPromoExpiry');

    // Live Phone Preview Elements
    const pvSunburst = document.getElementById('pvSunburst');
    const pvCardWrap = document.getElementById('pvCardWrap');
    const pvArtLayer = document.getElementById('pvArtLayer');
    const pvHeadline = document.getElementById('pvHeadline');
    const pvCard = document.getElementById('pvCard');
    const pvBadge = document.getElementById('pvBadge');
    const pvHero = document.getElementById('pvHero');
    const pvSubWrap = document.getElementById('pvSubWrap');
    const pvTag = document.getElementById('pvTag');
    const pvCta = document.getElementById('pvCta');

    function toLocalInputStr(dtStr) {
        if (!dtStr) return '';
        const norm = String(dtStr).trim().replace(' ', 'T');
        if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(norm)) {
            return norm.slice(0, 16);
        }
        const d = new Date(dtStr);
        if (isNaN(d.getTime())) return '';
        const pad = n => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }

    function syncDataPromoUI() {
        const on = !!(edIsDataPromo && edIsDataPromo.checked);
        if (dataPromoFieldsWrap) dataPromoFieldsWrap.classList.toggle('d-none', !on);
        if (edPromoPlanSelect) edPromoPlanSelect.required = on;
        if (edPromoPrice) edPromoPrice.required = on;
        if (edPromoExpires) edPromoExpires.required = on;
        if (on && edSvc) edSvc.value = 'data';

        const opt = edPromoPlanSelect && edPromoPlanSelect.selectedOptions ? edPromoPlanSelect.selectedOptions[0] : null;
        if (opt && opt.value) {
            edPromoDataType.value = opt.dataset.dtype || '';
            edPromoNetwork.value = opt.dataset.network || '';
            edPromoApiId.value = opt.dataset.apiId || '0';
            edPromoProductId.value = opt.dataset.productId || '0';
            edPromoPlanCode.value = opt.dataset.code || '';
            edPromoPlanLabel.value = `${(opt.dataset.network || '').toUpperCase()} ${opt.dataset.dlabel || ''} ${opt.dataset.name || ''}`.trim();
            if (edOrigHint) {
                const spNum = Number(opt.dataset.smartPrice || 0);
                const apNum = Number(opt.dataset.apiPrice || 0);
                const sp = spNum.toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                const ap = apNum.toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                let html = `Original API Pricing &mdash; Personal: <strong>₦${sp}</strong> &middot; Business: <strong>₦${ap}</strong> (${opt.dataset.days || '30'} days)`;
                const promoVal = Number(edPromoPrice ? edPromoPrice.value : 0);
                if (on && promoVal > 0 && spNum > 0) {
                    const diff = spNum - promoVal;
                    if (diff > 0) {
                        const pct = Math.round((diff / spNum) * 100);
                        const diffStr = diff.toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                        const promoStr = promoVal.toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                        html += `<div class="text-success fw-semibold mt-1">Promo Override: ₦${promoStr} &middot; Users save <strong>₦${diffStr}</strong> (${pct}% off Personal)</div>`;
                    } else {
                        html += `<div class="text-warning fw-semibold mt-1">Note: Promo price (₦${promoVal.toFixed(2)}) is not lower than original Personal price (₦${sp}).</div>`;
                    }
                }
                edOrigHint.innerHTML = html;
            }
        } else if (edOrigHint) {
            edOrigHint.textContent = '';
        }
        renderLivePreview();
    }

    function autofillCopyFromDataPromo() {
        const opt = edPromoPlanSelect && edPromoPlanSelect.selectedOptions ? edPromoPlanSelect.selectedOptions[0] : null;
        if (!opt || !opt.value) return;
        const net = (opt.dataset.network || '').toUpperCase();
        const name = (opt.dataset.name || '').trim();
        const dlabel = (opt.dataset.dlabel || 'Data').trim();
        const promoNum = Number(edPromoPrice.value || 0);
        const origNum = Number(opt.dataset.smartPrice || 0);
        const priceStr = promoNum > 0
            ? ('₦' + promoNum.toLocaleString('en-NG', { maximumFractionDigits: 2 }))
            : ('₦' + origNum.toLocaleString('en-NG', { maximumFractionDigits: 2 }));

        const shortOffer = (name.match(/\b\d+(?:\.\d+)?\s*(?:MB|GB|TB)\b/i) || [name])[0].toUpperCase();
        edTitle.value = `${net} ${shortOffer} Promo (${dlabel})`;
        edSvc.value = 'data';
        edBadge.value = `${net} Promo Deal`;
        edHero.value = shortOffer.slice(0, 14);
        edSub.value = priceStr;
        edHead.value = `${net} ${shortOffer}\nFor ${priceStr}`;
        edTag.value = origNum > 0 && promoNum > 0 && promoNum < origNum
            ? `Was ₦${origNum.toLocaleString('en-NG', { maximumFractionDigits: 0 })} · Limited Promo`
            : `${dlabel} · ${opt.dataset.days || '30'} Days`;
        edCta.value = 'Buy Promo Now';
        renderLivePreview();
    }

    function renderLivePreview() {
        const t = THEMES[edColor.value] || THEMES.purple_glow;
        const motif = t.motif || 'wifi_coins';
        pvCardWrap.classList.toggle('is-wallet', motif === 'wallet_cash');
        pvCardWrap.classList.toggle('is-rewards', motif === 'gifts_coins');
        pvArtLayer.innerHTML = MOTIF_SVGS[motif] || MOTIF_SVGS.wifi_coins || '';
        pvSunburst.style.background = `radial-gradient(circle, ${t.glow_rgba} 0%, transparent 62%), repeating-conic-gradient(from 0deg, rgba(255,255,255,0.12) 0deg 10deg, transparent 10deg 26deg)`;

        pvHeadline.innerHTML = '';
        (edHead.value || '').split('\n').filter(Boolean).forEach(line => {
            const d = document.createElement('div');
            d.textContent = line;
            pvHeadline.appendChild(d);
        });
        pvHeadline.style.backgroundImage = `linear-gradient(180deg, ${t.headline_start} 15%, ${t.headline_end} 100%)`;
        pvHeadline.style.filter = `drop-shadow(0 0 14px ${t.glow_rgba}) drop-shadow(0 4px 8px rgba(0,0,0,.6))`;

        pvCard.style.background = `linear-gradient(155deg, ${t.card_start}cc 0%, ${t.card_end}e0 100%)`;
        pvCard.style.boxShadow = `0 20px 46px -8px ${t.glow_rgba}, inset 0 2px 2px rgba(255,255,255,.6), inset 0 -3px 10px rgba(0,0,0,.28)`;

        pvBadge.textContent = edBadge.value || '';
        const rawHero = (edHero.value || '').trim();
        const heroMatch = rawHero.match(/^(.+?)\s+(COINS|POINTS|CASH|BONUS)$/i);
        if (heroMatch) {
            pvHero.innerHTML = '';
            const mainSpan = document.createElement('div');
            mainSpan.textContent = heroMatch[1].trim();
            const unitSpan = document.createElement('div');
            unitSpan.textContent = heroMatch[2].toUpperCase();
            unitSpan.style.cssText = 'font-size:1.1rem;letter-spacing:.06em;color:#fff;-webkit-text-fill-color:#fff;margin-top:2px;';
            pvHero.appendChild(mainSpan);
            pvHero.appendChild(unitSpan);
        } else {
            pvHero.textContent = rawHero;
        }

        const sub = (edSub.value || '').trim();
        pvSubWrap.innerHTML = '';
        if (sub) {
            const div = document.createElement('div');
            const isPrice = sub.length <= 14 && /[₦$€£0-9]/.test(sub);
            div.className = isPrice ? 'pv-sub-price' : 'pv-sub-pill';
            if (!isPrice) {
                div.style.background = t.pill_bg;
                div.style.color = t.pill_text;
            }
            div.textContent = sub;
            pvSubWrap.appendChild(div);
        }

        pvTag.textContent = edTag.value || '';
        if (pvPromoExpiry) {
            const showExp = !!(edIsDataPromo && edIsDataPromo.checked && edPromoExpires && edPromoExpires.value);
            if (showExp) {
                const d = new Date(edPromoExpires.value);
                pvPromoExpiry.textContent = isNaN(d.getTime()) ? '' : ('Valid until ' + d.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }));
                pvPromoExpiry.classList.toggle('d-none', pvPromoExpiry.textContent === '');
            } else {
                pvPromoExpiry.textContent = '';
                pvPromoExpiry.classList.add('d-none');
            }
        }
        pvCta.textContent = edCta.value || 'Explore Now';
        pvCta.style.background = `linear-gradient(180deg, ${t.cta_start} 0%, ${t.cta_end} 100%)`;
        pvCta.style.color = t.cta_text;
        pvCta.style.boxShadow = `0 10px 26px ${t.glow_rgba}, inset 0 2px 2px rgba(255,255,255,.62)`;
    }

    document.querySelectorAll('.theme-swatch-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.theme-swatch-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            edColor.value = btn.dataset.theme;
            renderLivePreview();
        });
    });

    [edHead, edBadge, edHero, edSub, edTag, edCta].forEach(el => {
        if (el) el.addEventListener('input', renderLivePreview);
    });
    if (edIsDataPromo) edIsDataPromo.addEventListener('change', syncDataPromoUI);
    if (edPromoPlanSelect) edPromoPlanSelect.addEventListener('change', function () {
        syncDataPromoUI();
        if (Number(edAdId.value) === 0 && edPromoPlanSelect.value) {
            autofillCopyFromDataPromo();
        }
    });
    if (edPromoPrice) edPromoPrice.addEventListener('input', function () {
        if (edIsDataPromo && edIsDataPromo.checked && Number(edAdId.value) === 0 && edPromoPlanSelect.value) {
            autofillCopyFromDataPromo();
        }
        syncDataPromoUI();
    });
    if (edPromoExpires) edPromoExpires.addEventListener('input', renderLivePreview);

    document.querySelectorAll('.promo-dur-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const hrs = Number(btn.dataset.hours || 24);
            const baseDate = (edPromoStarts && edPromoStarts.value) ? new Date(edPromoStarts.value) : new Date();
            const start = isNaN(baseDate.getTime()) ? new Date() : baseDate;
            const end = new Date(start.getTime() + hrs * 3600 * 1000);
            if (edPromoExpires) edPromoExpires.value = toLocalInputStr(end);
            renderLivePreview();
        });
    });

    const btnAutofillPromo = document.getElementById('btnAutofillDataPromoCopy');
    if (btnAutofillPromo) btnAutofillPromo.addEventListener('click', autofillCopyFromDataPromo);

    function loadAdIntoEditor(ad) {
        edAdId.value = ad.id || 0;
        edColor.value = ad.color_theme || 'purple_glow';
        edTitle.value = ad.title || '';
        edSvc.value = ad.target_service || 'data';
        edHead.value = ad.top_headline || '';
        edBadge.value = ad.badge_label || '';
        edHero.value = ad.hero_value || '';
        edSub.value = ad.sub_value || '';
        edTag.value = ad.tagline || '';
        edCta.value = ad.cta_text || 'Explore Now';
        edActive.checked = (ad.is_active === undefined || Number(ad.is_active) === 1);
        edHeading.textContent = Number(ad.id) > 0 ? ('Edit Ad #' + ad.id) : 'Create New Ad Design';

        if (edIsDataPromo) {
            const isDp = Number(ad.is_data_promo || 0) === 1;
            edIsDataPromo.checked = isDp;
            edPromoDataType.value = ad.promo_data_type || '';
            edPromoNetwork.value = ad.promo_network || '';
            edPromoApiId.value = ad.promo_api_id || 0;
            edPromoProductId.value = ad.promo_product_id || 0;
            edPromoPlanCode.value = ad.promo_plan_code || '';
            edPromoPlanLabel.value = ad.promo_plan_label || '';
            edPromoPrice.value = (ad.promo_price !== null && ad.promo_price !== undefined && ad.promo_price !== '') ? ad.promo_price : '';
            edPromoTargetLevels.value = ad.promo_target_levels || 'all';
            edPromoStarts.value = toLocalInputStr(ad.promo_starts_at || '');
            edPromoExpires.value = toLocalInputStr(ad.promo_expires_at || '');
            if (isDp && edPromoPlanSelect) {
                const targetKey = `${String(ad.promo_data_type || '').toLowerCase()}|${String(ad.promo_network || '').toLowerCase()}|${String(ad.promo_plan_code || '').toLowerCase()}|${Number(ad.promo_api_id || 0)}`;
                const targetPrefix = `${String(ad.promo_data_type || '').toLowerCase()}|${String(ad.promo_network || '').toLowerCase()}|${String(ad.promo_plan_code || '').toLowerCase()}|`;
                let matched = false;
                for (let i = 0; i < edPromoPlanSelect.options.length; i++) {
                    if (edPromoPlanSelect.options[i].value === targetKey) {
                        edPromoPlanSelect.selectedIndex = i;
                        matched = true;
                        break;
                    }
                }
                if (!matched) {
                    for (let i = 0; i < edPromoPlanSelect.options.length; i++) {
                        if (edPromoPlanSelect.options[i].value.startsWith(targetPrefix)) {
                            edPromoPlanSelect.selectedIndex = i;
                            matched = true;
                            break;
                        }
                    }
                }
                if (!matched) edPromoPlanSelect.value = '';
            } else if (edPromoPlanSelect) {
                edPromoPlanSelect.value = '';
            }
        }

        document.querySelectorAll('.theme-swatch-btn').forEach(b => {
            b.classList.toggle('active', b.dataset.theme === edColor.value);
        });
        syncDataPromoUI();
    }

    document.querySelectorAll('.edit-ad-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const ad = JSON.parse(btn.dataset.ad);
            edAiGen.value = '0';
            loadAdIntoEditor(ad);
            document.getElementById('adEditorForm').scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    });

    document.getElementById('btnNewBlankAd').addEventListener('click', function () {
        edAiGen.value = '0';
        loadAdIntoEditor({
            id: 0,
            title: 'New Promo Offer',
            color_theme: 'ocean_blue',
            top_headline: 'Flash Offer\nLimited Time!',
            badge_label: 'Special Deal',
            hero_value: '2% OFF',
            sub_value: 'Instant Delivery',
            tagline: 'Available on web & app',
            cta_text: 'Grab Offer',
            target_service: 'data',
            is_data_promo: 0,
            is_active: 1
        });
    });

    const btnNewDataPromoAd = document.getElementById('btnNewDataPromoAd');
    if (btnNewDataPromoAd) {
        btnNewDataPromoAd.addEventListener('click', function () {
            edAiGen.value = '0';
            const now = new Date();
            const exp = new Date(now.getTime() + 7 * 24 * 3600 * 1000);
            loadAdIntoEditor({
                id: 0,
                title: 'Data Plan Promo',
                color_theme: 'purple_glow',
                top_headline: 'Hot Data Promo\nLimited Offer!',
                badge_label: 'Data Promo',
                hero_value: 'DATA DEAL',
                sub_value: 'Special Price',
                tagline: 'Limited time promo',
                cta_text: 'Buy Promo Now',
                target_service: 'data',
                is_data_promo: 1,
                promo_target_levels: 'all',
                promo_starts_at: '',
                promo_expires_at: toLocalInputStr(exp),
                is_active: 1
            });
            document.getElementById('dataPromoSection').scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    }

    syncDataPromoUI();

    // AI Suggest & Generate Concise Ad
    const btnAiSuggest = document.getElementById('btnAiSuggestAd');
    const aiReasonBox = document.getElementById('aiSuggestReason');
    btnAiSuggest.addEventListener('click', function () {
        const orig = btnAiSuggest.innerHTML;
        btnAiSuggest.disabled = true;
        btnAiSuggest.innerHTML = '<span class="ai-spinner me-2"></span>Analyzing Traffic &amp; Designing Ad...';
        const form = new URLSearchParams({
            strategy: document.getElementById('aiStrategySelect').value,
            brief: document.getElementById('aiPromoNote').value.trim(),
            color_theme: edColor.value
        });
        fetch('AIMarketing.php?action=ai_suggest_ad', { method: 'POST', body: form })
            .then(r => r.json())
            .then(data => {
                btnAiSuggest.disabled = false;
                btnAiSuggest.innerHTML = orig;
                if (data.status === 'success' && data.ad) {
                    const a = data.ad;
                    const keepDataPromo = !!(edIsDataPromo && edIsDataPromo.checked);
                    edAiGen.value = '1';
                    loadAdIntoEditor({
                        id: 0,
                        title: a.title,
                        color_theme: a.color_theme,
                        top_headline: a.top_headline,
                        badge_label: a.badge_label,
                        hero_value: a.hero_value,
                        sub_value: a.sub_value,
                        tagline: a.tagline,
                        cta_text: a.cta_text,
                        target_service: a.service_key,
                        is_data_promo: keepDataPromo ? 1 : 0,
                        promo_data_type: keepDataPromo ? edPromoDataType.value : '',
                        promo_network: keepDataPromo ? edPromoNetwork.value : '',
                        promo_api_id: keepDataPromo ? edPromoApiId.value : 0,
                        promo_product_id: keepDataPromo ? edPromoProductId.value : 0,
                        promo_plan_code: keepDataPromo ? edPromoPlanCode.value : '',
                        promo_plan_label: keepDataPromo ? edPromoPlanLabel.value : '',
                        promo_price: keepDataPromo ? edPromoPrice.value : '',
                        promo_target_levels: keepDataPromo ? edPromoTargetLevels.value : 'all',
                        promo_starts_at: keepDataPromo ? edPromoStarts.value : '',
                        promo_expires_at: keepDataPromo ? edPromoExpires.value : '',
                        is_active: 1
                    });
                    if (a.email_subject) document.getElementById('genSubject').value = a.email_subject;
                    if (a.email_body) document.getElementById('adText').value = a.email_body;
                    renderEmailPreview();
                    aiReasonBox.classList.remove('d-none');
                    const dataTip = (a.service_key === 'data' && !keepDataPromo)
                        ? '<div class="mt-1 text-warning-emphasis"><strong>Important:</strong> AI Design only creates visual banner text. To charge a promo price at checkout, enable <strong>Data Plan Promo (Overrides Actual Plan Price)</strong> below and select the plan &amp; promo price.</div>'
                        : '';
                    aiReasonBox.innerHTML = '<i class="bi bi-lightbulb-fill me-1 text-primary"></i><strong>AI Insight:</strong> ' + (a.reason || 'Generated concise ad.') + dataTip;
                    if (typeof data.tokens_remaining !== 'undefined' && tokenLabel) tokenLabel.textContent = Number(data.tokens_remaining).toLocaleString();
                } else {
                    alert(data.message || 'Could not generate AI ad.');
                }
            })
            .catch(() => {
                btnAiSuggest.disabled = false;
                btnAiSuggest.innerHTML = orig;
                alert('Network error while contacting AI.');
            });
    });

    // Email Studio Preview & AI Write/Refine
    const genSubject = document.getElementById('genSubject');
    const adText = document.getElementById('adText');
    const emailAdSelect = document.getElementById('emailAdSelect');
    const emailPrevSubj = document.getElementById('emailPrevSubj');
    const emailPrevBody = document.getElementById('emailPrevBody');
    const emailPrevCardSlot = document.getElementById('emailPrevCardSlot');

    function renderEmailPreview() {
        emailPrevSubj.textContent = genSubject.value.trim() || 'Exciting Offer Inside!';
        emailPrevBody.textContent = adText.value.trim() || 'Your short promotional message will appear here...';
        emailPrevCardSlot.innerHTML = '';
        const opt = emailAdSelect.options[emailAdSelect.selectedIndex];
        if (!opt || !opt.dataset.ad) return;
        const ad = JSON.parse(opt.dataset.ad);
        const t = THEMES[ad.color_theme] || THEMES.purple_glow;
        const wrap = document.createElement('div');
        wrap.style.cssText = `background:radial-gradient(circle at top,${t.card_start} 0%,#0b1120 75%);border-radius:18px;padding:18px;text-align:center;color:#fff;`;
        const hl = (ad.top_headline || '').split('\n').filter(Boolean).map(l => `<div style="font-size:17px;font-weight:900;color:${t.headline_start};line-height:1.2;">${l.replace(/</g,'&lt;')}</div>`).join('');
        const sub = (ad.sub_value || '').trim();
        const subHtml = sub ? `<div style="font-size:14px;font-weight:800;margin-top:4px;opacity:.95;">${sub.replace(/</g,'&lt;')}</div>` : '';
        wrap.innerHTML = `
            ${hl}
            <div style="margin:12px auto;max-width:220px;border-radius:16px;padding:14px;background:linear-gradient(155deg,${t.card_start},${t.card_end});border:1.5px solid rgba(255,255,255,.35);">
                <div style="font-size:11px;font-weight:700;opacity:.9;">${(ad.badge_label||'').replace(/</g,'&lt;')}</div>
                <div style="font-size:26px;font-weight:900;line-height:1.1;">${(ad.hero_value||'').replace(/</g,'&lt;')}</div>
                ${subHtml}
                <div style="font-size:11px;opacity:.9;margin-top:4px;">${(ad.tagline||'').replace(/</g,'&lt;')}</div>
            </div>
            <span style="display:inline-block;padding:8px 24px;border-radius:999px;font-weight:900;font-size:13px;background:linear-gradient(180deg,${t.cta_start},${t.cta_end});color:${t.cta_text};">${(ad.cta_text||'Explore').replace(/</g,'&lt;')}</span>
        `;
        emailPrevCardSlot.appendChild(wrap);
    }

    [genSubject, adText, emailAdSelect].forEach(el => {
        if (el) el.addEventListener('input', renderEmailPreview);
        if (el) el.addEventListener('change', renderEmailPreview);
    });

    document.querySelectorAll('.use-email-ad-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            emailAdSelect.value = btn.dataset.id;
            if (!genSubject.value.trim()) genSubject.value = btn.dataset.subject || '';
            renderEmailPreview();
            const emailTabBtn = document.querySelector('[data-bs-target="#tab-email-studio"]');
            if (emailTabBtn) emailTabBtn.click();
        });
    });

    function callEmailAI(action, body, btn, busyLabel) {
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="ai-spinner me-1"></span>' + busyLabel;
        fetch('AIMarketing.php?action=' + action, { method: 'POST', body: new URLSearchParams(body) })
            .then(r => r.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = orig;
                if (data.status === 'success') {
                    if (data.subject) genSubject.value = data.subject;
                    adText.value = data.body;
                    renderEmailPreview();
                    if (typeof data.tokens_remaining !== 'undefined' && tokenLabel) tokenLabel.textContent = Number(data.tokens_remaining).toLocaleString();
                } else {
                    alert(data.message || 'AI error.');
                }
            })
            .catch(() => { btn.disabled = false; btn.innerHTML = orig; alert('Network error.'); });
    }

    document.getElementById('btnAiEmailWrite').addEventListener('click', function () {
        const brief = (genSubject.value || edTitle.value || 'Promote our latest VTU deal').trim();
        callEmailAI('ai_write', { content: brief }, this, 'Writing...');
    });

    document.querySelectorAll('.refine-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const c = adText.value.trim();
            if (!c) { adText.focus(); return; }
            callEmailAI('ai_refine', { content: c, refine_mode: btn.dataset.refine }, btn, 'Refining...');
        });
    });

    renderEmailPreview();

    // Live Campaign Progress & Cancel
    const activeCampaignId = <?php echo (int)$active_campaign_id; ?>;
    if (activeCampaignId > 0) {
        const cancelActiveBtn = document.getElementById('cancelActiveBtn');
        cancelActiveBtn.addEventListener('click', function () {
            if (!confirm('Cancel remaining emails in this campaign?')) return;
            fetch('AIMarketing.php?action=cancel_campaign&campaign_id=' + activeCampaignId)
                .then(r => r.json())
                .then(d => { if (d.success) location.reload(); else alert(d.message || 'Error'); });
        });
        function poll() {
            fetch('AIMarketing.php?action=campaign_progress&campaign_id=' + activeCampaignId)
                .then(r => r.json())
                .then(data => {
                    if (!data || data.status === 'error') return;
                    const total = data.total || 0;
                    document.getElementById('progressBarSent').style.width = (total ? data.sent / total * 100 : 0) + '%';
                    document.getElementById('progressBarFailed').style.width = (total ? data.failed / total * 100 : 0) + '%';
                    document.getElementById('progressSent').textContent = data.sent;
                    document.getElementById('progressFailed').textContent = data.failed;
                    document.getElementById('progressPending').textContent = data.pending;
                    document.getElementById('progressTotal').textContent = total;
                    document.getElementById('progressStatus').textContent = data.status;
                    if (data.status !== 'completed' && data.status !== 'cancelled') setTimeout(poll, 3000);
                })
                .catch(() => setTimeout(poll, 5000));
        }
        poll();
    }

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.cancel-campaign-btn');
        if (!btn) return;
        if (!confirm('Cancel campaign "' + (btn.dataset.subject || '') + '"?')) return;
        fetch('AIMarketing.php?action=cancel_campaign&campaign_id=' + btn.dataset.id)
            .then(r => r.json())
            .then(d => { if (d.success) location.reload(); else alert(d.message || 'Error'); });
    });
})();
</script>

<?php bc_adm_foot(array("area" => "admin")); ?>
