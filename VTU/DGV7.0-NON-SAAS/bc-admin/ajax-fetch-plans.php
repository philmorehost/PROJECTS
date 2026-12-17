<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

header('Content-Type: application/json');
bc_secure_session_start();
include("../func/bc-admin-config.php");

if (!isset($_SESSION["admin_session"])) {
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit();
}
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}

$gateway = $_GET['gateway'] ?? '';
if (bc_retired_vtu_provider($gateway)) { http_response_code(410); echo json_encode(['success'=>false,'message'=>'Provider removed']); exit; }
$network = $_GET['network'] ?? '';
$type = $_GET['type'] ?? ''; // dd, sme, shared, cg
$req_api_id = (int)($_GET['api_id'] ?? 0);

if (!$gateway || !$network) {
    echo json_encode(["success" => false, "message" => "Missing parameters"]);
    exit();
}

$plans = [];

function extractDays($name) {
    if (preg_match('/(\d+)\s*(?:Day|Day\(s\)|Days)/i', $name, $matches)) {
        return (int)$matches[1];
    }
    if (preg_match('/(\d+)\s*(?:Month|Months)/i', $name, $matches)) {
        return (int)$matches[1] * 30;
    }
    if (preg_match('/Weekly/i', $name)) {
        return 7;
    }
    if (preg_match('/Monthly/i', $name)) {
        return 30;
    }
    return 30; // Default
}

try {
    $gateway_host = strtolower(trim((string)$gateway));
    $gateway_host = preg_replace('#^https?://#i', '', $gateway_host);
    $gateway_host = preg_replace('#^www\.#i', '', $gateway_host);
    $gateway_host = rtrim($gateway_host, '/');

    if ($gateway_host === 'smeplug.ng' && $type === 'airtime') {
        // SME Plug accepts arbitrary airtime amounts, but the documented API does not expose
        // network discount/commission rates. Avoid inventing a rate; configure Airtime manually.
        throw new Error('SME Plug does not expose Airtime discount rates through its API. Configure the Airtime commission manually; data plan prices can be fetched here.');
    } elseif ($gateway_host === 'smeplug.ng' && in_array($type, ['sme', 'cg', 'dd'], true)) {
        $vendor_id = (int)($get_logged_admin_details['id'] ?? 0);
        $api_type = ['sme' => 'sme-data', 'cg' => 'cg-data', 'dd' => 'dd-data'][$type];
        $api_type_esc = mysqli_real_escape_string($connection_server, $api_type);
        $api_query = mysqli_query(
            $connection_server,
            "SELECT api_key FROM sas_apis WHERE vendor_id='$vendor_id' AND api_type='$api_type_esc' AND api_base_url LIKE '%smeplug.ng%' AND status='1' LIMIT 1"
        );
        $api_row = $api_query ? mysqli_fetch_assoc($api_query) : null;
        $smeplug_api_key = trim((string)($api_row['api_key'] ?? ''));
        if ($smeplug_api_key === '') {
            throw new Error("SME Plug API key is not configured for " . strtoupper($api_type) . ".");
        }

        $smeplug_get_json = function($path) use ($smeplug_api_key) {
            $ch = curl_init('https://smeplug.ng/api/v1' . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $smeplug_api_key,
                    'Accept: application/json'
                ]
            ]);
            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            $json = json_decode((string)$body, true);
            if ($errno !== 0 || $http_code < 200 || $http_code >= 300 || !is_array($json)) {
                throw new Error('Unable to retrieve the SME Plug plan catalogue' . ($error !== '' ? ': ' . $error : '.'));
            }
            $provider_status = $json['status'] ?? false;
            $provider_ok = in_array($provider_status, [true, 1, '1', 'true', 'success', 'successful'], true);
            if (!$provider_ok) {
                $message = $json['message'] ?? $json['msg'] ?? 'Provider rejected the request.';
                throw new Error('SME Plug catalogue request failed: ' . (is_scalar($message) ? (string)$message : 'unknown provider error'));
            }
            return $json;
        };

        $networks_payload = $smeplug_get_json('/networks');
        $plans_payload = $smeplug_get_json('/data/plans');
        $provider_networks = $networks_payload['networks'] ?? null;
        $provider_plans = $plans_payload['data'] ?? null;
        if (!is_array($provider_networks) || !is_array($provider_plans)) {
            throw new Error('SME Plug returned an invalid networks or data-plan response.');
        }

        $network_aliases = [
            'mtn' => 'mtn', 'airtel' => 'airtel', '9mobile' => '9mobile',
            'etisalat' => '9mobile', 't2' => '9mobile', 'glo' => 'glo', 'globacom' => 'glo'
        ];
        $target_network = strtolower(trim((string)$network));
        $target_network = $network_aliases[$target_network] ?? $target_network;
        $network_id = null;
        foreach ($provider_networks as $id => $provider_name) {
            if (!is_scalar($provider_name)) continue;
            $normalized_name = strtolower(trim((string)$provider_name));
            $normalized_name = $network_aliases[$normalized_name] ?? $normalized_name;
            if ($normalized_name === $target_network) {
                $network_id = (string)$id;
                break;
            }
        }
        if ($network_id === null || !isset($provider_plans[$network_id]) || !is_array($provider_plans[$network_id])) {
            throw new Error('SME Plug has no data-plan catalogue for ' . strtoupper($target_network) . '.');
        }

        $seen_plan_codes = [];
        $valid_catalogue_plan_count = 0;
        foreach ($provider_plans[$network_id] as $provider_plan) {
            if (!is_array($provider_plan)) continue;
            $plan_id = trim((string)($provider_plan['id'] ?? $provider_plan['plan_id'] ?? $provider_plan['code'] ?? ''));
            $plan_name = trim((string)($provider_plan['name'] ?? $provider_plan['plan_name'] ?? $provider_plan['title'] ?? ''));
            $plan_price = $provider_plan['price'] ?? $provider_plan['amount'] ?? $provider_plan['selling_price'] ?? null;
            if ($plan_id === '' || $plan_name === '' || !is_numeric($plan_price) || (float)$plan_price <= 0) continue;
            $valid_catalogue_plan_count++;

            // SME Plug's documented catalogue labels SME/Gifting in plan names, while some
            // account/catalogue variants may expose the category in a separate field.
            $classification_text = $plan_name;
            foreach (['category', 'plan_type', 'plan_category', 'type', 'product_type', 'service_type'] as $category_field) {
                if (isset($provider_plan[$category_field]) && is_scalar($provider_plan[$category_field])) {
                    $classification_text .= ' ' . (string)$provider_plan[$category_field];
                }
            }
            // DGV's service taxonomy routes SME to SME Data, explicit CG/Corporate plans
            // to CG Data, and Gifting (plus other unclassified Direct plans) to Direct Data.
            // SME Plug labels its MTN SME/SME-share catalogue as "Share" rather than "SME".
            $is_sme_plan = stripos($classification_text, 'sme') !== false
                || preg_match('/(^|[^a-z])share([^a-z]|$)/i', $classification_text) === 1;
            $is_gifting_plan = stripos($classification_text, 'gifting') !== false;
            $is_cg_plan = !$is_gifting_plan
                && preg_match('/corporate|(^|[^a-z])cg([^a-z]|$)/i', $classification_text) === 1;
            if (($type === 'sme' && !$is_sme_plan)
                || ($type === 'cg' && !$is_cg_plan)
                || ($type === 'dd' && ($is_sme_plan || $is_cg_plan))) continue;

            // DGV normalizes plan codes to lowercase during purchase. Convert back to uppercase
            // in the gateway adapter so alpha-numeric SME Plug ids such as AIR1000 are preserved.
            $plan_code = strtolower($plan_id);
            if (isset($seen_plan_codes[$plan_code])) continue;
            $seen_plan_codes[$plan_code] = true;
            $plans[] = [
                'name' => $plan_name,
                'code' => $plan_code,
                'price' => (float)$plan_price,
                'days' => extractDays($plan_name)
            ];
        }

        if (empty($plans)) {
            $catalogue_count = count($provider_plans[$network_id]);
            throw new Error(
                'SME Plug returned ' . $catalogue_count . ' ' . strtoupper($target_network) . ' plan records (' . $valid_catalogue_plan_count . ' with valid IDs, names and prices), but none matched the requested ' . strtoupper($type) . ' category. The provider must expose the category in the plan name or category/type field.'
            );
        }
    } elseif ($gateway_host === 'smeplug.ng') {
        throw new Error('SME Plug plan fetching supports Airtime, SME Data, CG Data, and Direct Data (including Gifting plans). Shared Data is not offered by this catalogue.');
    } elseif (($gateway === 'vtpass' || stripos($gateway_host, 'vtpass') !== false) && $type === 'exam') {
        $req_exam = strtolower(trim((string)$network));
        $vtpass_supported_exams = ['jamb', 'waec'];
        if ($req_exam !== 'all' && !in_array($req_exam, $vtpass_supported_exams, true)) {
            throw new Error("VTPass API does not offer " . strtoupper($req_exam) . " variations (VTPass supports JAMB and WAEC). Select JAMB, WAEC, or ALL EXAM BOARDS.");
        }

        $vendor_id = (int)($get_logged_admin_details['id'] ?? 0);
        $vtpass_api_key = '';
        if ($vendor_id > 0) {
            if ($req_api_id > 0) {
                $k_q = mysqli_query($connection_server, "SELECT api_key FROM sas_apis WHERE vendor_id='$vendor_id' AND id='$req_api_id' AND api_base_url LIKE '%vtpass%' LIMIT 1");
                if ($k_q && ($k_r = mysqli_fetch_assoc($k_q))) {
                    $vtpass_api_key = trim((string)$k_r['api_key']);
                }
            }
            if ($vtpass_api_key === '') {
                $k_q = mysqli_query($connection_server, "SELECT api_key FROM sas_apis WHERE vendor_id='$vendor_id' AND api_base_url LIKE '%vtpass%' AND api_key <> '' ORDER BY (api_type='exam') DESC, id ASC LIMIT 1");
                if ($k_q && ($k_r = mysqli_fetch_assoc($k_q))) {
                    $vtpass_api_key = trim((string)$k_r['api_key']);
                }
            }
        }

        $targets = [];
        if ($req_exam === 'jamb' || $req_exam === 'all') {
            $targets[] = ['serviceID' => 'jamb', 'exam_type' => 'jamb'];
        }
        if ($req_exam === 'waec' || $req_exam === 'all') {
            $targets[] = ['serviceID' => 'waec', 'exam_type' => 'waec'];
            $targets[] = ['serviceID' => 'waec-registration', 'exam_type' => 'waec'];
        }

        $seen_exam_codes = [];
        $vtpass_errors = [];
        $has_direct_entry = false;
        $has_waec_result_checker = false;
        $has_waec_gce_pin = false;
        $jamb_live_ok = false;
        $waec_live_ok = false;
        $jamb_utme_no_mock_price = 0.0;

        foreach ($targets as $target) {
            $sid = $target['serviceID'];
            $ex_type = $target['exam_type'];
            $url = "https://vtpass.com/api/service-variations?serviceID=" . rawurlencode($sid);

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36");
            $headers = ["Accept: application/json"];
            if ($vtpass_api_key !== '') {
                curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
                $headers[] = "Authorization: Basic " . base64_encode($vtpass_api_key);
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

            $response = curl_exec($ch);
            $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curl_error = curl_error($ch);
            curl_close($ch);

            if ($response === false || $curl_error !== '') {
                $vtpass_errors[] = strtoupper($sid) . ": " . ($curl_error ?: "connection failed");
                continue;
            }

            $data = json_decode((string)$response, true);
            $variation_rows = $data['content']['variations'] ?? $data['content']['varations'] ?? null;

            if (!is_array($variation_rows) || empty($variation_rows)) {
                $err_detail = $data['content']['errors'] ?? $data['response_description'] ?? "HTTP $http_code";
                $vtpass_errors[] = strtoupper($sid) . ": " . (is_scalar($err_detail) ? (string)$err_detail : "no variations returned");
                continue;
            }

            if ($ex_type === 'jamb') $jamb_live_ok = true;
            if ($ex_type === 'waec') $waec_live_ok = true;

            foreach ($variation_rows as $v) {
                if (!is_array($v) || !isset($v['variation_code'], $v['name'], $v['variation_amount'])) {
                    continue;
                }
                $v_code = trim((string)$v['variation_code']);
                $v_name = trim((string)$v['name']);
                $v_amt  = (float)$v['variation_amount'];
                if ($v_code === '' || $v_name === '') continue;

                $combined = strtolower($v_code . ' ' . $v_name);
                $canonical_code = '';
                if ($ex_type === 'jamb') {
                    if (preg_match('/direct[\s_-]*entry|\bde\b/i', $combined)) {
                        $canonical_code = 'direct_entry';
                        $has_direct_entry = true;
                    } elseif (preg_match('/without[\s_-]*mock|no[\s_-]*mock/i', $combined)) {
                        $canonical_code = 'utme_without_mock';
                        if ($v_amt > 0) $jamb_utme_no_mock_price = $v_amt;
                    } elseif (preg_match('/with[\s_-]*mock|utme[\s_-]*mock/i', $combined)) {
                        $canonical_code = 'utme_with_mock';
                    } elseif (strpos($combined, 'utme') !== false) {
                        $canonical_code = 'utme_without_mock';
                        if ($v_amt > 0) $jamb_utme_no_mock_price = $v_amt;
                    } else {
                        $canonical_code = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '_', $v_code), '_'));
                    }
                } elseif ($ex_type === 'waec') {
                    if (preg_match('/verif/i', $combined)) {
                        $canonical_code = 'verification_pin';
                    } elseif ($sid === 'waec-registration' || preg_match('/gce|registra|private/i', $combined)) {
                        $canonical_code = 'gce_pin';
                        $has_waec_gce_pin = true;
                    } else {
                        $canonical_code = 'result_checker';
                        $has_waec_result_checker = true;
                    }
                }

                if ($canonical_code === '') {
                    $canonical_code = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '_', $v_code), '_'));
                }

                $dedupe_key = $ex_type . ':' . $canonical_code;
                if (isset($seen_exam_codes[$dedupe_key])) {
                    $fallback_code = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '_', $v_code), '_'));
                    if ($fallback_code === '' || isset($seen_exam_codes[$ex_type . ':' . $fallback_code])) {
                        continue;
                    }
                    $canonical_code = $fallback_code;
                    $dedupe_key = $ex_type . ':' . $canonical_code;
                }
                $seen_exam_codes[$dedupe_key] = true;

                $plans[] = [
                    'name'      => $v_name . ' (' . $v_code . ')',
                    'code'      => $canonical_code,
                    'price'     => $v_amt,
                    'days'      => 0,
                    'exam_type' => $ex_type,
                ];
            }
        }

        if (empty($plans)) {
            $err_summary = !empty($vtpass_errors) ? (" (" . implode("; ", $vtpass_errors) . ")") : "";
            throw new Error("Unable to fetch exam variations from VTPass" . $err_summary . ".");
        }

        $get_saved_exam_price = function(string $board, string $code) use ($connection_server, $vendor_id): float {
            if ($vendor_id <= 0) return 0.0;
            $b_esc = mysqli_real_escape_string($connection_server, $board);
            $c_esc = mysqli_real_escape_string($connection_server, $code);
            $q = mysqli_query($connection_server, "SELECT v.val_2 FROM sas_smart_parameter_values v JOIN sas_products p ON v.product_id=p.id AND v.vendor_id=p.vendor_id WHERE v.vendor_id='$vendor_id' AND p.product_name='$b_esc' AND v.val_1='$c_esc' AND v.val_2 > 0 ORDER BY v.id DESC LIMIT 1");
            if ($q && ($r = mysqli_fetch_assoc($q))) {
                return (float)$r['val_2'];
            }
            return 0.0;
        };

        $added_fallbacks = [];
        if (($req_exam === 'jamb' || $req_exam === 'all') && $jamb_live_ok && !$has_direct_entry && !isset($seen_exam_codes['jamb:direct_entry'])) {
            $de_price = $get_saved_exam_price('jamb', 'direct_entry');
            if ($de_price <= 0) {
                $de_price = $jamb_utme_no_mock_price > 0 ? $jamb_utme_no_mock_price : 6200.0;
            }
            $seen_exam_codes['jamb:direct_entry'] = true;
            $plans[] = [
                'name'      => 'JAMB Direct Entry (DE) PIN (de — off-season fallback)',
                'code'      => 'direct_entry',
                'price'     => $de_price,
                'days'      => 0,
                'exam_type' => 'jamb',
            ];
            $added_fallbacks[] = 'JAMB Direct Entry (DE)';
        }

        if (($req_exam === 'waec' || $req_exam === 'all') && $waec_live_ok) {
            if (!$has_waec_result_checker && !isset($seen_exam_codes['waec:result_checker'])) {
                $rc_price = $get_saved_exam_price('waec', 'result_checker');
                if ($rc_price <= 0) $rc_price = 3500.0;
                $seen_exam_codes['waec:result_checker'] = true;
                $plans[] = [
                    'name'      => 'WAEC Result Checker PIN (waecdirect — fallback)',
                    'code'      => 'result_checker',
                    'price'     => $rc_price,
                    'days'      => 0,
                    'exam_type' => 'waec',
                ];
                $added_fallbacks[] = 'WAEC Result Checker';
            }
            if (!$has_waec_gce_pin && !isset($seen_exam_codes['waec:gce_pin'])) {
                $gce_price = $get_saved_exam_price('waec', 'gce_pin');
                if ($gce_price <= 0) $gce_price = 14450.0;
                $seen_exam_codes['waec:gce_pin'] = true;
                $plans[] = [
                    'name'      => 'WAEC Registration / GCE PIN (waec-registraion — off-season fallback)',
                    'code'      => 'gce_pin',
                    'price'     => $gce_price,
                    'days'      => 0,
                    'exam_type' => 'waec',
                ];
                $added_fallbacks[] = 'WAEC Registration / GCE PIN';
            }
        }

        $note_parts = ["Live prices fetched from VTPass (/api/service-variations)."];
        if ($req_exam === 'all') {
            $note_parts[] = "VTPass covers JAMB and WAEC only; use another provider for NECO/NABTEB/NBAIS/EXAMINIFY.";
        }
        if (!empty($added_fallbacks)) {
            $note_parts[] = "Off-season VTPass variation(s) (" . implode(", ", $added_fallbacks) . ") were not returned live and were populated with saved/base fallback prices — confirm before enabling.";
        }
        $fetch_note = implode(" ", $note_parts);
    } elseif ($gateway === 'vtpass' && $type !== 'exam') {
        if ($type === 'airtime') {
            $plans[] = [
                'name' => strtoupper($network) . " Airtime",
                'code' => 'airtime',
                'price' => 100,
                'days' => 0
            ];
        } elseif ($type === 'cable') {
            $service_id = strtolower(trim($network));
            $url = "https://vtpass.com/api/service-variations?serviceID=" . rawurlencode($service_id);

            $vendor_id = (int)($get_logged_admin_details['id'] ?? 0);
            $vtpass_api_key = '';
            if ($vendor_id > 0) {
                $api_query = mysqli_query(
                    $connection_server,
                    "SELECT api_key FROM sas_apis WHERE vendor_id='$vendor_id' AND api_type='cable' AND api_base_url LIKE '%vtpass.com%' LIMIT 1"
                );
                if ($api_row = mysqli_fetch_assoc($api_query)) {
                    $vtpass_api_key = trim((string)$api_row['api_key']);
                }
            }

            if ($vtpass_api_key === '') {
                throw new Error("VTPASS API credentials are not configured for cable services.");
            }

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Basic " . base64_encode($vtpass_api_key),
                "Accept: application/json"
            ]);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36");
            $response = curl_exec($ch);
            $curl_error = curl_error($ch);
            curl_close($ch);

            if ($response === false || $curl_error !== '') {
                throw new Error("Unable to connect to VTPASS: " . ($curl_error ?: "empty response"));
            }

            $data = json_decode($response, true);
            $variation_rows = $data['content']['variations'] ?? $data['content']['varations'] ?? null;

            if (is_array($variation_rows)) {
                foreach ($variation_rows as $v) {
                    if (!is_array($v) || !isset($v['name'], $v['variation_code'], $v['variation_amount'])) {
                        continue;
                    }
                    $plans[] = [
                        'name' => $v['name'],
                        'code' => $v['variation_code'],
                        'price' => $v['variation_amount'],
                        'days' => 30 // Cable usually 30 days
                    ];
                }
            }

            if (empty($plans)) {
                $vtpass_error = $data['content']['errors'] ?? $data['response_description'] ?? null;
                if ($service_id === 'showmax' && is_string($vtpass_error) && stripos($vtpass_error, 'not valid') !== false) {
                    throw new Error("Showmax was permanently discontinued by MultiChoice/Canal+ on April 30, 2026 and removed from live VTPass TV services ('Service is Not Valid'). Only DSTV, GOtv, and StarTimes are active; please disable Showmax in Cable Settings.");
                }
                throw new Error($vtpass_error
                    ? "VTPASS " . strtoupper($service_id) . " response: " . $vtpass_error
                    : "Invalid response from VTPASS");
            }
        } else {
            $serviceID = ($network === '9mobile') ? 'etisalat-data' : $network . '-data';
            $url = "https://vtpass.com/api/service-variations?serviceID=" . $serviceID;

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36");
            $response = curl_exec($ch);
            curl_close($ch);

            $data = json_decode($response, true);

            if (isset($data['content']['variations'])) {
                foreach ($data['content']['variations'] as $v) {
                    $name = $v['name'];
                    $include = true;
                    if ($type === 'sme') {
                        if (stripos($name, 'SME') === false) $include = false;
                    } elseif ($type === 'dd') {
                        if (stripos($name, 'SME') !== false) $include = false;
                        if (stripos($name, 'Gifting') !== false) $include = false;
                        if (stripos($name, 'Corporate') !== false) $include = false;
                    } elseif ($type === 'cg') {
                        if (stripos($name, 'Corporate') === false && stripos($name, 'Gifting') === false) $include = false;
                    }

                    if ($include) {
                        $plans[] = [
                            'name' => $v['name'],
                            'code' => $v['variation_code'],
                            'price' => $v['variation_amount'],
                            'days' => extractDays($v['name'])
                        ];
                    }
                }
            } else {
                throw new Error("Invalid response from VTPASS");
            }
        }
    } elseif ($gateway === 'clubkonnect' && $type !== 'exam') {
        $network_map = ['mtn' => 'MTN', 'airtel' => 'Airtel', 'glo' => 'Glo', '9mobile' => 'm_9mobile'];
        $target_network = $network_map[$network] ?? '';

        if ($type === 'airtime') {
            $plans[] = [
                'name' => strtoupper($network) . " Airtime",
                'code' => 'airtime',
                'price' => 100,
                'days' => 0
            ];
        } elseif ($type === 'cable') {
            // ClubKonnect uses static plan codes for Cable TV (no pricing API endpoint)
            // Plans returned with price=0; admin sets prices manually
            $ck_cable_plans = [
                'dstv' => [
                    ['name' => 'DSTV Padi', 'code' => 'padi', 'days' => 30],
                    ['name' => 'DSTV Yanga', 'code' => 'yanga', 'days' => 30],
                    ['name' => 'DSTV Confam', 'code' => 'confam', 'days' => 30],
                    ['name' => 'DSTV Compact', 'code' => 'compact', 'days' => 30],
                    ['name' => 'DSTV Premium', 'code' => 'premium', 'days' => 30],
                    ['name' => 'DSTV Padi Extra View', 'code' => 'padi_extraview', 'days' => 30],
                    ['name' => 'DSTV Yanga Extra View', 'code' => 'yanga_extraview', 'days' => 30],
                    ['name' => 'DSTV Confam Extra View', 'code' => 'confam_extraview', 'days' => 30],
                    ['name' => 'DSTV Compact Extra View', 'code' => 'compact_extra_view', 'days' => 30],
                    ['name' => 'DSTV Compact Plus', 'code' => 'compact_plus', 'days' => 30],
                    ['name' => 'DSTV Compact Plus Extra View', 'code' => 'compact_plus_extra_view', 'days' => 30],
                    ['name' => 'DSTV Compact Plus French Plus Extra View', 'code' => 'compact_plus_frenchplus_extra_view', 'days' => 30],
                    ['name' => 'DSTV Premium Extra View', 'code' => 'premium_extra_view', 'days' => 30],
                    ['name' => 'DSTV Premium French Extra View', 'code' => 'premium_french_extra_view', 'days' => 30],
                ],
                'gotv' => [
                    ['name' => 'GOTV Smallie', 'code' => 'smallie', 'days' => 30],
                    ['name' => 'GOTV Jinja', 'code' => 'jinja', 'days' => 30],
                    ['name' => 'GOTV Jolli', 'code' => 'jolli', 'days' => 30],
                    ['name' => 'GOTV Max', 'code' => 'max', 'days' => 30],
                    ['name' => 'GOTV Super', 'code' => 'super', 'days' => 30],
                ],
                'startimes' => [
                    ['name' => 'Startimes Nova Weekly', 'code' => 'nova_weekly', 'days' => 7],
                    ['name' => 'Startimes Basic Weekly', 'code' => 'basic_weekly', 'days' => 7],
                    ['name' => 'Startimes Smart Weekly', 'code' => 'smart_weekly', 'days' => 7],
                    ['name' => 'Startimes Classic Weekly', 'code' => 'classic_weekly', 'days' => 7],
                    ['name' => 'Startimes Super Weekly', 'code' => 'super_weekly', 'days' => 7],
                    ['name' => 'Startimes Nova', 'code' => 'nova', 'days' => 30],
                    ['name' => 'Startimes Basic', 'code' => 'basic', 'days' => 30],
                    ['name' => 'Startimes Smart', 'code' => 'smart', 'days' => 30],
                    ['name' => 'Startimes Classic', 'code' => 'classic', 'days' => 30],
                    ['name' => 'Startimes Super', 'code' => 'super', 'days' => 30],
                    ['name' => 'Startimes Chinese Dish', 'code' => 'chinese_dish', 'days' => 30],
                    ['name' => 'Startimes Nova Antenna', 'code' => 'nova_antenna', 'days' => 30],
                ],
                'showmax' => [], // SHOWMAX not supported by ClubKonnect
            ];

            $provider_plans = $ck_cable_plans[$network] ?? null;
            if ($provider_plans === null) {
                throw new Exception("Provider '$network' not supported for ClubKonnect Cable TV.");
            }
            if (empty($provider_plans)) {
                throw new Exception("SHOWMAX is not available via ClubKonnect. Please use VTPASS for SHOWMAX plans.");
            }
            foreach ($provider_plans as $p) {
                $plans[] = [
                    'name' => $p['name'],
                    'code' => $p['code'],
                    'price' => 0, // ClubKonnect has no public pricing API; admin must set prices
                    'days' => $p['days']
                ];
            }
        } else {
            $ck_user_id = 'CK101252094'; // Default UserID provided by developer for fetching
            $vid = $_SESSION['admin_id'] ?? $get_logged_admin_details['id'];
            $ck_api_q = mysqli_query($connection_server, "SELECT api_key FROM sas_apis WHERE vendor_id='$vid' AND (api_base_url LIKE '%clubkonnect.com%' OR api_base_url LIKE '%nellobytesystems.com%') LIMIT 1");
            if($ck_api_row = mysqli_fetch_assoc($ck_api_q)){
                $parts = explode(":", trim($ck_api_row['api_key']));
                if(count($parts) >= 2 && !empty(trim($parts[0]))) $ck_user_id = trim($parts[0]);
            }

            $url = "https://www.nellobytesystems.com/APIDatabundlePlansV2.asp?UserID=" . $ck_user_id;

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36");
            curl_setopt($ch, CURLOPT_TIMEOUT, 45);
            $response = curl_exec($ch);
            curl_close($ch);

            $data = json_decode(trim($response), true);

            if ($data && isset($data['MOBILE_NETWORK'])) {
                $mn = $data['MOBILE_NETWORK'];
                $network_data = $mn[$target_network] ?? $mn[strtoupper($network)] ?? $mn[ucfirst($network)] ?? null;

                // Fallback for 9mobile if m_9mobile fails
                if (!$network_data && $network === '9mobile') {
                    $network_data = $mn['9mobile'] ?? $mn['ETISALAT'] ?? null;
                }

                if ($network_data && is_array($network_data)) {
                    // The structure is an array of objects, each containing a PRODUCT array
                    foreach ($network_data as $provider_group) {
                        if (isset($provider_group['PRODUCT']) && is_array($provider_group['PRODUCT'])) {
                            foreach ($provider_group['PRODUCT'] as $p) {
                                $name = $p['PRODUCT_NAME'] ?? '';
                                $code = $p['PRODUCT_ID'] ?? ''; // Using PRODUCT_ID as code for buy API
                                $price = $p['PRODUCT_AMOUNT'] ?? 0;

                                if (!$name || !$code) continue;

                                $include = true;
                                if ($type === 'sme') {
                                    if (stripos($name, 'SME') === false) $include = false;
                                } elseif ($type === 'dd') {
                                    // Direct Data should include regular plans, Awoof, Gifting (not corporate), but not SME/CG
                                    if (stripos($name, 'SME') !== false) $include = false;
                                    if (stripos($name, 'CG') !== false) $include = false;
                                    if (stripos($name, 'Corporate') !== false) $include = false;

                                    // Always include these if found
                                    if (stripos($name, 'Awoof') !== false || stripos($name, 'Direct') !== false) $include = true;
                                } elseif ($type === 'cg') {
                                    if (stripos($name, 'CG') === false && stripos($name, 'Corporate') === false) $include = false;
                                }

                                if ($include) {
                                    $plans[] = [
                                        'name' => $name,
                                        'code' => $code,
                                        'price' => $price,
                                        'days' => extractDays($name)
                                    ];
                                }
                            }
                        }
                    }
                } else {
                    throw new Error("Network " . ($target_network ?: $network) . " data not found in provider response.");
                }
            } else {
                throw new Error("Invalid response format from ClubKonnect V2 API");
            }
        }
    } elseif ((stripos($gateway_host, 'hdkdata') !== false || stripos($gateway_host, 'rpidatang') !== false || $gateway === 'hdkdata' || $gateway === 'rpidatang') && in_array($type, ['sme', 'cg', 'shared', 'dd'], true)) {
        require_once __DIR__ . '/../func/bc-hdkdata-helper.php';
        $vid = (int)($get_logged_admin_details['id'] ?? 0);
        $api_type_map = ['sme' => 'sme-data', 'cg' => 'cg-data', 'shared' => 'shared-data', 'dd' => 'dd-data'];
        $api_type_esc = mysqli_real_escape_string($connection_server, $api_type_map[$type]);
        $host_esc = mysqli_real_escape_string($connection_server, '%' . $gateway_host . '%');
        if ($req_api_id > 0) {
            $api_q = mysqli_query($connection_server, "SELECT id, api_base_url, api_key FROM sas_apis WHERE vendor_id='$vid' AND id='$req_api_id' AND api_type='$api_type_esc' LIMIT 1");
        } else {
            $api_q = mysqli_query($connection_server, "SELECT id, api_base_url, api_key FROM sas_apis WHERE vendor_id='$vid' AND api_type='$api_type_esc' AND api_base_url LIKE '$host_esc' LIMIT 1");
        }
        $api_row = $api_q ? mysqli_fetch_assoc($api_q) : null;
        if (!$api_row || empty(trim((string)$api_row['api_key']))) {
            throw new Error(bc_hdk_provider_label($gateway_host) . " API key is not configured for " . strtoupper($api_type_map[$type]) . ".");
        }
        $hdk_fetch = bc_hdk_fetch_network_plans($api_row['api_base_url'], $api_row['api_key'], $network, $type);
        $hdk_label = bc_hdk_provider_label($api_row['api_base_url']);
        $hdk_fallback_load = function() use (&$plans, $api_type_map, $type, $api_row, $network) {
            require_once __DIR__ . "/../func/bc-gateway-plan-parser.php";
            $gw_path = bc_gateway_resolve_file($api_type_map[$type], $api_row['api_base_url']);
            $embedded = $gw_path ? bc_gateway_parse_plan_codes($gw_path, $network) : false;
            if (is_array($embedded) && !empty($embedded)) {
                foreach ($embedded as $plan_code => $internal_id) {
                    if (trim((string)$internal_id) === '' && trim((string)$plan_code) === '') continue;
                    $plans[] = [
                        'name'  => strtoupper($network) . ' ' . strtoupper(str_replace(['_', '-'], ' ', $plan_code)),
                        'code'  => $plan_code,
                        'price' => 0,
                        'days'  => extractDays($plan_code)
                    ];
                }
                return !empty($plans);
            }
            return false;
        };

        if (!$hdk_fetch['success']) {
            $hdk_err = $hdk_fetch['error'] ?: ("Failed to fetch plans from " . $hdk_label);
            $hdk_http = (int)($hdk_fetch['http_code'] ?? 0);
            if (!in_array($hdk_http, [401, 403], true) && $hdk_fallback_load()) {
                $fetch_note = "$hdk_label live catalogue failed ($hdk_err); loaded bundled gateway plan codes instead (enter selling prices manually, or add custom Plan IDs in Product Installation).";
            } else {
                throw new Error($hdk_err . " — You can add plans manually in the Product Installation card using the Plan ID from your provider dashboard.");
            }
        } else {
            $plans = $hdk_fetch['plans'];
            if (empty($plans)) {
                $all_bucket_fetch = bc_hdk_fetch_network_plans($api_row['api_base_url'], $api_row['api_key'], $network, 'all');
                if (!empty($all_bucket_fetch['plans'])) {
                    $avail_buckets = array_values(array_unique(array_map(function($x) { return strtoupper((string)$x['bucket']); }, $all_bucket_fetch['plans'])));
                    if ($hdk_fallback_load()) {
                        $fetch_note = "No live " . strtoupper($type) . " plans found for " . strtoupper($network) . " on $hdk_label (available buckets: " . implode(', ', $avail_buckets) . "); loaded bundled gateway plan codes instead.";
                    } else {
                        throw new Error("No " . strtoupper($type) . " plans found for " . strtoupper($network) . " on " . $hdk_label . " (available buckets for this network: " . implode(', ', $avail_buckets) . "). You can add plans manually in Product Installation.");
                    }
                } elseif ($hdk_fallback_load()) {
                    $fetch_note = "No live " . strtoupper($type) . " plans returned for " . strtoupper($network) . " from $hdk_label; loaded bundled gateway plan codes instead.";
                } else {
                    throw new Error("No " . strtoupper($type) . " plans returned for " . strtoupper($network) . " from " . $hdk_label . ". You can add plans manually in Product Installation.");
                }
            } else {
                $used_ep = !empty($hdk_fetch['endpoint']) ? $hdk_fetch['endpoint'] : '/api/get/network/';
                $fetch_note = "Live plans and prices loaded from " . $hdk_label . " ($used_ep).";
            }
        }
    } elseif (($gateway === 'naijaresultpins' || stripos($gateway_host, 'naijaresultpins') !== false) && $type === 'exam') {
        // Live fetch of available exam card types from NaijaResultPins API
        // GET https://www.naijaresultpins.com/api/v1 returns card types list
        $vid = $get_logged_admin_details['id'];
        $api_q = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='$vid' AND api_base_url LIKE '%naijaresultpins%' AND api_type='exam' LIMIT 1");
        $api_row = mysqli_fetch_assoc($api_q);

        if (!$api_row || empty($api_row['api_key'])) {
            throw new Error("NaijaResultPins API key not configured. Please set it up in Exam API settings.");
        }

        $api_key = trim((string)$api_row['api_key']);
        // Normalize the base URL - strip protocol/www to build a consistent URL
        $base_url = $api_row['api_base_url'];
        $base_url = preg_replace('#^https?://#i', '', $base_url);
        $base_url = preg_replace('#^www\.#i', '', ltrim($base_url, '/'));
        $base_url = 'www.' . rtrim($base_url, '/');
        $ch = curl_init("https://" . $base_url . "/api/v1");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET        => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ["Authorization: Bearer $api_key", "Accept: application/json", "Content-Type: application/json"],
        ]);
        $response = curl_exec($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);

        if ($response === false || $curl_err !== '') {
            throw new Error("Unable to connect to NaijaResultPins API: " . ($curl_err ?: "empty response"));
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            throw new Error("Invalid response format from NaijaResultPins API (HTTP $http_code).");
        }
        if ($http_code < 200 || $http_code >= 300 || (isset($data['message']) && !isset($data[0]) && !isset($data['data']))) {
            $err_msg = is_scalar($data['message'] ?? null) ? (string)$data['message'] : "HTTP $http_code";
            throw new Error("NaijaResultPins API error: " . $err_msg);
        }

        $card_list = (isset($data['data']) && is_array($data['data'])) ? $data['data'] : $data;
        $req_exam = strtolower(trim((string)$network));
        $unsupported_products = [];
        $out_of_stock_products = [];
        $seen_exam_codes = [];

        foreach ($card_list as $card_type) {
            if (!is_array($card_type)) continue;
            $id           = trim((string)($card_type['card_type_id'] ?? $card_type['id'] ?? ''));
            $name         = trim((string)($card_type['card_name'] ?? $card_type['name'] ?? ''));
            $price        = $card_type['unit_amount'] ?? $card_type['price'] ?? 0;
            $availability = (string)($card_type['availability'] ?? $card_type['status'] ?? '');

            if ($id === '' || $name === '') continue;

            $name_lower = strtolower($name);
            $exam_type = '';
            $sub_type = 'result_checker';

            if (strpos($name_lower, 'waec') !== false) {
                $exam_type = 'waec';
                if (strpos($name_lower, 'verif') !== false || $id === '4') {
                    $sub_type = 'verification_pin';
                } elseif (strpos($name_lower, 'gce') !== false) {
                    $sub_type = 'gce_pin';
                }
            } elseif (strpos($name_lower, 'neco') !== false) {
                $exam_type = 'neco';
                if ($id === '17' || strpos($name_lower, 'admission') !== false) {
                    $sub_type = 'admission_verification_pin';
                } elseif (strpos($name_lower, 'verif') !== false || $id === '11') {
                    $sub_type = 'verification_pin';
                }
            } elseif (strpos($name_lower, 'nabteb') !== false) {
                $exam_type = 'nabteb';
            } elseif (strpos($name_lower, 'nbais') !== false || $id === '5') {
                $exam_type = 'nbais';
                if (strpos($name_lower, 'verif') !== false) {
                    $sub_type = 'verification_pin';
                }
            } elseif (strpos($name_lower, 'examinify') !== false || $id === '16') {
                $exam_type = 'examinify';
                $sub_type = 'biometric_token';
            } elseif (strpos($name_lower, 'jamb') !== false) {
                $exam_type = 'jamb';
                if (preg_match('/direct\s+entry|\(de\)|\bde\b/i', $name_lower)) {
                    $sub_type = 'direct_entry';
                } elseif (strpos($name_lower, 'with mock') !== false) {
                    $sub_type = 'utme_with_mock';
                } elseif (strpos($name_lower, 'without mock') !== false || strpos($name_lower, 'utme') !== false) {
                    $sub_type = 'utme_without_mock';
                } else {
                    $unsupported_products[] = "$name (card_type_id: $id)";
                    continue;
                }
            }

            if (empty($exam_type)) {
                $unsupported_products[] = "$name (card_type_id: $id)";
                continue;
            }

            if ($req_exam !== 'all' && $exam_type !== $req_exam) {
                continue;
            }

            if (stripos($availability, 'out') !== false || stripos($availability, 'unavail') !== false) {
                $out_of_stock_products[] = "$name (card_type_id: $id)";
                continue;
            }

            $dedupe_key = $exam_type . ':' . $sub_type;
            if (isset($seen_exam_codes[$dedupe_key])) {
                $unsupported_products[] = "$name (card_type_id: $id - duplicate $sub_type)";
                continue;
            }
            $seen_exam_codes[$dedupe_key] = true;

            $plans[] = [
                'name'      => $name . " (card_type_id: $id)",
                'code'      => $sub_type,
                'price'     => (float)$price,
                'days'      => 0,
                'exam_type' => $exam_type,
            ];
        }

        $notes = [];
        if (!empty($out_of_stock_products)) {
            $notes[] = 'Out of stock: ' . implode(', ', $out_of_stock_products);
        }
        if (!empty($unsupported_products)) {
            $notes[] = 'Skipped (no matching sub-type in this app): ' . implode(', ', $unsupported_products);
        }
        if (!empty($notes)) {
            $fetch_note = implode(' | ', $notes);
        }

        if (empty($plans)) {
            $scope_label = ($req_exam === 'all') ? 'any supported exam board' : strtoupper($req_exam);
            $detail = !empty($fetch_note) ? " ($fetch_note)" : '';
            throw new Error("NaijaResultPins returned no active plans for $scope_label$detail.");
        }
    } else {
        // For data/cable/exam/bulk-sms services, prefer the plan codes actually embedded in this
        // vendor's own func/api-gateway/{prefix}-{provider}.php gateway file — that's the file real
        // purchases check against, so it can never drift from what will actually work at checkout
        // time (unlike a hand-maintained catalog or a live-fetch endpoint most providers don't expose).
        // 'bulk-sms' maps to the 'sms' file prefix because that's what web/func/sms.php itself
        // resolves against (func/api-gateway/sms-*.php, not bulk-sms-*.php) — a pre-existing naming
        // quirk in the app, not something introduced here.
        $gateway_file_type_prefix = ['sme' => 'sme-data', 'cg' => 'cg-data', 'dd' => 'dd-data', 'shared' => 'shared-data', 'cable' => 'cable', 'exam' => 'exam', 'bulk-sms' => 'sms'];
        $used_gateway_file = false;
        $gateway_for_file = ($gateway === 'clubkonnect') ? 'clubkonnect.com' : $gateway;

        if (isset($gateway_file_type_prefix[$type])) {
            require_once __DIR__ . "/../func/bc-gateway-plan-parser.php";
            $gateway_file_path = bc_gateway_resolve_file($gateway_file_type_prefix[$type], $gateway_for_file);
            if ($type === 'exam' && $network === 'all' && $gateway_file_path) {
                $all_embedded = bc_gateway_parse_all_networks($gateway_file_path);
                if (!empty($all_embedded)) {
                    foreach ($all_embedded as $exam_board => $embedded_codes) {
                        if (!is_array($embedded_codes)) continue;
                        foreach ($embedded_codes as $plan_code => $internal_id) {
                            $plans[] = [
                                'name' => strtoupper($exam_board) . ' ' . ucwords(str_replace(['_', '-'], ' ', $plan_code)),
                                'code' => $plan_code,
                                'price' => 0, // No public pricing source for these — admin sets prices manually
                                'days' => 0,
                                'exam_type' => $exam_board
                            ];
                        }
                    }
                    if (!empty($plans)) {
                        $used_gateway_file = true;
                        $fetch_note = 'Plan codes loaded from gateway adapter (no live pricing endpoint; enter selling prices manually).';
                    }
                }
            } else {
                $embedded_codes = $gateway_file_path ? bc_gateway_parse_plan_codes($gateway_file_path, $network) : false;

                if ($embedded_codes !== false && !empty($embedded_codes)) {
                    foreach ($embedded_codes as $plan_code => $internal_id) {
                        $plans[] = [
                            'name' => strtoupper(str_replace(['_', '-'], ' ', $plan_code)),
                            'code' => $plan_code,
                            'price' => 0, // No public pricing source for these — admin sets prices manually
                            'days' => ($type === 'exam') ? 0 : extractDays($plan_code)
                        ];
                        if ($type === 'exam') {
                            $plans[count($plans) - 1]['exam_type'] = $network;
                        }
                    }
                    $used_gateway_file = true;
                    if ($type === 'exam') {
                        $fetch_note = 'Plan codes loaded from gateway adapter (no live pricing endpoint; enter selling prices manually).';
                    }
                }
            }
        }

        if (!$used_gateway_file) {
            // Fallback: DGV7 API Fetch Protocol (for reseller/white-label DGV7 instances acting as
            // upstream providers — irrelevant for third-party gateways with no embedded plan array,
            // which is the expected/common case for the providers above and will legitimately fail here).
            $vid = $get_logged_admin_details['id'] ?? 1;
            // The stored api_base_url is admin/marketplace-typed and may carry a scheme, a "www."
            // prefix or a trailing slash. Matching it by exact string silently found no row, left
            // $api_key empty, and the client then sent "Authorization: Bearer " - which the DGV7
            // provider correctly reported as "Missing API Key". Match on the normalised host, and
            // require a non-empty key so this can never be sent blank again.
            $gateway_host = strtolower(trim($gateway));
            $gateway_host = preg_replace('#^https?://#i', '', $gateway_host);
            $gateway_host = preg_replace('#^www\.#i', '', $gateway_host);
            $gateway_host = rtrim($gateway_host, '/');
            $gateway_esc  = mysqli_real_escape_string($connection_server, $gateway);
            $gateway_like = mysqli_real_escape_string($connection_server, '%' . $gateway_host . '%');
            $api_q = mysqli_query($connection_server, "SELECT api_key FROM sas_apis WHERE vendor_id='$vid' AND (api_base_url='$gateway_esc' OR api_base_url LIKE '$gateway_like') AND api_key IS NOT NULL AND api_key<>'' LIMIT 1");
            $api_key = '';
            if ($api_q && ($api_row = mysqli_fetch_assoc($api_q))) {
                $api_key = trim($api_row['api_key']);
            }
            if ($api_key === '') {
                // Never send an empty token - it is indistinguishable from a stripped header at the
                // far end. Name the real problem instead.
                throw new Error("No API key saved for $gateway. Add the DGV7 provider's API key under the API settings for this service, then try again.");
            }

            $fetch_base = strtolower(rtrim($gateway, '/'));
            if (!preg_match('/^https?:\/\//i', $fetch_base)) {
                $fetch_base = "https://" . $fetch_base;
            }
            $boards_to_fetch = ($type === 'exam' && $network === 'all') ? ['waec', 'neco', 'nabteb', 'jamb', 'nbais', 'examinify'] : [$network];
            $last_err = null;
            foreach ($boards_to_fetch as $board_net) {
                $fetch_url = $fetch_base . "/api/app-backend/fetch-dgv7-plans.php?network=" . urlencode($board_net) . "&type=" . urlencode($type) . "&api_key=" . urlencode($api_key);

                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $fetch_url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $api_key", "Content-Type: application/json"]);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 30);
                $response = curl_exec($ch);
                $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curl_err  = curl_error($ch);
                curl_close($ch);

                if ($http_code === 200 && $response) {
                    $data = json_decode($response, true);
                    if ($data && isset($data['success']) && $data['success'] === true && isset($data['plans']) && is_array($data['plans'])) {
                        foreach ($data['plans'] as $rp) {
                            if ($type === 'exam' && empty($rp['exam_type'])) {
                                $rp['exam_type'] = $board_net;
                            }
                            $plans[] = $rp;
                        }
                    } else {
                        $last_err = "Invalid format returned from DGV7 provider: " . ($data['message'] ?? 'Unknown error');
                    }
                } else {
                    $last_err = "Failed to connect to DGV7 API at $gateway (HTTP $http_code)" . ($curl_err ? ": ".$curl_err : ".") . " Ensure it is a valid DGV7 URL and that outbound HTTPS is allowed.";
                }
            }
            if (empty($plans) && $last_err !== null) {
                throw new Error($last_err);
            }
        }
    }

    // Sort plans by validity days (ascending)
    usort($plans, function($a, $b) {
        return $a['days'] <=> $b['days'];
    });

    $fetch_response = ["success" => true, "plans" => $plans];
    if (!empty($fetch_note)) {
        $fetch_response["note"] = $fetch_note;
    }
    echo json_encode($fetch_response);

} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
} catch (Error $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
?>
