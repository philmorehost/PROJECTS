<?php
require_once __DIR__ . "/../func/bc-live-capture.php";
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include ("../func/bc-admin-config.php");
require_once __DIR__.'/../func/bc-admin-pin-setup.php';
bc_admin_pin_setup_handle($get_logged_admin_details);
require_once __DIR__.'/../func/bc-totp-setup.php';
bc_totp_setup_handle('sas_vendors', $get_logged_admin_details);

require_once __DIR__.'/../func/bc-action-policy-settings.php';
bc_action_policy_handle(false,$get_logged_admin_details);
require_once __DIR__.'/../func/bc-security-question-settings.php';
bc_question_policy_handle(false,$get_logged_admin_details);
bc_enrollment_policy_save(false, $get_logged_admin_details);

// Used by the Developer tab's mail-queue cron entry below.
$mail_queue_batch_size = (int)getSuperAdminOption('mail_queue_batch_size', 5);
$mail_queue_cron_secret = bc_get_or_create_cron_secret($connection_server);

// §33: catch oversized uploads exceeding post_max_size before the settings gate
// checks $_POST (which PHP leaves empty when CONTENT_LENGTH exceeds post_max_size).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $_SESSION["product_purchase_response"] = "Error: Your upload exceeded the server's maximum request size (" . ini_get('post_max_size') . "). Please upload smaller files or submit one document at a time.";
    header("Location: AccountSettings.php#tab-kyc");
    exit;
}

// §44: saving settings on this page requires a Google Authenticator unlock
// (10-minute window — see bc_gauth_settings_gate in func/bc-stepup.php).
// Vendor KYC/KYB compliance submissions (upload-vendor-kyc-doc, update-verification)
// stay reachable so KYC-locked/fresh vendors can submit evidence for Super Admin review.
if (function_exists('bc_gauth_settings_gate')) bc_gauth_settings_gate('bc_admin_settings', 'sas_vendors', $get_logged_admin_details, array('save-enrollment-policy', 'totp-begin', 'totp-confirm', 'totp-disable', 'change-password', 'demo-unlock-session', 'demo-relock-session', 'gauth-unlock', 'gauth-lock', 'upload-vendor-kyc-doc', 'update-verification'));

// Demo Mode: unlock / relock settings editing for this session with the Super Admin
// Demo security lock key (see func/bc-demo-mode.php). In Demo Mode the page stays
// fully viewable but is read-only until the key is entered, letting the site owner
// edit while prospects remain view-only.
if (isset($_POST['demo-unlock-session'])) {
    $_SESSION["product_purchase_response"] = bc_demo_grant_edit_unlock($connection_server, trim($_POST['demo_unlock_key'] ?? ''))
        ? 'Demo editing unlocked for this session — you can now save changes.'
        : 'Incorrect Demo security lock key. Website settings remain read-only.';
    header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'AccountSettings.php'));
    exit;
}
if (isset($_POST['demo-relock-session'])) {
    bc_demo_revoke_edit_unlock();
    $_SESSION["product_purchase_response"] = 'Demo editing locked again for this session.';
    header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'AccountSettings.php'));
    exit;
}

if (isset($_POST['set-mail-batch-size'])) {
    // Existence-checked UPDATE/INSERT rather than INSERT ... ON DUPLICATE KEY UPDATE:
    // sas_super_admin_options has an older schema variant in the wild without a unique
    // constraint on option_name (see the license_key/license_domain fix in func/bc-levelup.php,
    // SAAS-only — NON-SAAS uses a different func/bc-integrity.php, so this stays inlined here
    // rather than depending on a helper that only exists in one edition).
    $new_batch_size = max(1, min(100, (int)($_POST['mail_queue_batch_size'] ?? 5)));
    $existing = mysqli_query($connection_server, "SELECT option_name FROM sas_super_admin_options WHERE option_name='mail_queue_batch_size' LIMIT 1");
    if ($existing && mysqli_num_rows($existing) > 0) {
        mysqli_query($connection_server, "UPDATE sas_super_admin_options SET option_value='$new_batch_size' WHERE option_name='mail_queue_batch_size'");
    } else {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('mail_queue_batch_size', '$new_batch_size')");
    }
    $_SESSION["product_purchase_response"] = "Mail queue batch size updated to $new_batch_size per run.";
    header("Location: " . $_SERVER["REQUEST_URI"] . "#tab-developer");
    exit;
}

if (!function_exists('bc_upload_problem')) {
    /**
     * Returns null when an upload looks usable, otherwise a message saying why it is not.
     *
     * The PHP-level error code has to be checked as well as the field values. When a file exceeds
     * upload_max_filesize, PHP reports error 1 with size 0 - which the old field-only checks treated as
     * a valid 0-byte image, so the handler proceeded to move_uploaded_file() with an empty tmp_name,
     * ignored the failure, and still reported "Created Successfully". The logo then never appeared.
     */
    function bc_upload_problem($error, $name, $size, $ext, $allowed, $label) {
        switch ((int) $error) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                return "File Field Empty";
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return "File Too Larger Than " . ini_get('upload_max_filesize') . " (server upload limit) - please upload a smaller image";
            case UPLOAD_ERR_PARTIAL:
                return "The " . $label . " upload was interrupted - please try again";
            case UPLOAD_ERR_NO_TMP_DIR:
            case UPLOAD_ERR_CANT_WRITE:
                return "The server could not store the uploaded " . $label . " (temp folder missing or not writable) - contact your host";
            case UPLOAD_ERR_EXTENSION:
                return "A PHP extension blocked the " . $label . " upload";
            default:
                return "The " . $label . " upload failed (code " . (int) $error . ")";
        }
        if (empty($name) || $size <= 0) {
            return "File Field Empty";
        }
        if ($size > 2097152) {
            return "File Too Larger Than 2MB";
        }
        if (!in_array($ext, $allowed)) {
            return "Error: Image Extension must be (" . implode(", ", $allowed) . ")";
        }
        return null;
    }
}

if (isset($_POST["change-logo"])) {
    bc_demo_guard_edit($connection_server);
    // $_FILES can be missing altogether (form without enctype, or a POST larger than post_max_size,
    // in which case PHP delivers empty $_POST and $_FILES). Never index into it unguarded.
    $logo_file     = $_FILES["logo"] ?? null;
    $logo_name     = $logo_file["name"] ?? "";
    $logo_tmp_name = $logo_file["tmp_name"] ?? "";
    $logo_size     = (int) ($logo_file["size"] ?? 0);
    $logo_error    = (int) ($logo_file["error"] ?? UPLOAD_ERR_NO_FILE);
    $logo_ext      = strtolower(pathinfo($logo_name)["extension"] ?? "");
    $acceptable_ext_array = array("png", "jpg", "jpeg");
    $website_edited_name = bc_vendor_asset_key();
    // Resolve storage from this file, not the PHP process working directory. The latter can
    // differ under Apache/FPM and cause the upload to be saved outside the document root.
    $logo_dir = __DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "uploaded-image";
    $logo_dir = realpath($logo_dir) ?: (__DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "uploaded-image");
    $logo_target = $logo_dir . DIRECTORY_SEPARATOR . $website_edited_name . "_logo.png";

    $logo_problem = bc_upload_problem($logo_error, $logo_name, $logo_size, $logo_ext, $acceptable_ext_array, "logo");

    if ($logo_problem === null) {
        if (!is_dir($logo_dir) && !@mkdir($logo_dir, 0755, true)) {
            $logo_problem = "The uploaded-image folder could not be created. Check the parent folder permissions.";
        }
        if ($logo_problem === null && !is_dir($logo_dir)) {
            $logo_problem = "The uploaded-image folder does not exist.";
        } elseif ($logo_problem === null && !is_writable($logo_dir)) {
            $logo_problem = "The uploaded-image folder is not writable by PHP.";
        }

        if ($logo_problem === null) {
            // All templates expect _logo.png, so convert JPEG uploads to real PNG content.
            $logo_tmp_target = $logo_dir . DIRECTORY_SEPARATOR . $website_edited_name . "_logo.uploading_" . bin2hex(random_bytes(6));
            $stored = false;
            if (in_array($logo_ext, array("jpg", "jpeg"), true)) {
                if (!function_exists("imagecreatefromjpeg") || !function_exists("imagepng")) {
                    $logo_problem = "JPEG uploads require the PHP GD extension. Upload a PNG or enable GD on the server.";
                } else {
                    $image = @imagecreatefromjpeg($logo_tmp_name);
                    if ($image !== false) {
                        $stored = @imagepng($image, $logo_tmp_target, 6);
                        imagedestroy($image);
                    }
                }
            } else {
                $stored = @move_uploaded_file($logo_tmp_name, $logo_tmp_target);
            }

            $renamed = false;
            if ($logo_problem === null && $stored) {
                $renamed = @rename($logo_tmp_target, $logo_target);
                // Windows-backed development hosts may refuse to replace an existing file.
                if (!$renamed && is_file($logo_target)) {
                    @unlink($logo_target);
                    $renamed = @rename($logo_tmp_target, $logo_target);
                }
            }
            if ($logo_problem === null && $stored && $renamed) {
                clearstatcache(true, $logo_target);
                $json_response_array = array("desc" => "Website Logo Saved Successfully");
            } else {
                if (is_file($logo_tmp_target ?? "")) @unlink($logo_tmp_target);
                $json_response_array = array("desc" => $logo_problem ?: "Website Logo could NOT be saved: PHP could not write the image to " . $logo_dir . ". Check folder ownership and permissions.");
            }
        } else {
            $json_response_array = array("desc" => $logo_problem);
        }
    } else {
        $json_response_array = array("desc" => $logo_problem);
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["change-pwa-icon"])) {
    bc_demo_guard_edit($connection_server);
    $icon_file     = $_FILES["pwa_icon"] ?? null;
    $icon_name     = $icon_file["name"] ?? "";
    $icon_tmp_name = $icon_file["tmp_name"] ?? "";
    $icon_size     = (int) ($icon_file["size"] ?? 0);
    $icon_error    = (int) ($icon_file["error"] ?? UPLOAD_ERR_NO_FILE);
    $icon_ext      = strtolower(pathinfo($icon_name)["extension"] ?? "");
    $acceptable_ext_array = array("png", "jpg");
    $website_edited_name = bc_vendor_asset_key();

    $icon_problem = bc_upload_problem($icon_error, $icon_name, $icon_size, $icon_ext, $acceptable_ext_array, "PWA icon");

    if ($icon_problem === null) {
        if (!is_dir("../uploaded-image")) {
            @mkdir("../uploaded-image", 0755, true);
        }
        $target_file = "../uploaded-image/" . $website_edited_name . "_pwa_icon.png";
        if (file_exists($target_file)) {
            @unlink($target_file);
        }
        // Result checked: a failed move used to be reported as "Updated Successfully".
        $json_response_array = array("desc" => move_uploaded_file($icon_tmp_name, $target_file)
            ? "PWA Icon Updated Successfully"
            : "PWA Icon could NOT be saved: the file could not be moved into uploaded-image/. Check that the folder exists and is writable.");
    } else {
        $json_response_array = array("desc" => $icon_problem);
    }
    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["change-pwa-splash"])) {
    bc_demo_guard_edit($connection_server);
    $splash_file     = $_FILES["pwa_splash"] ?? null;
    $splash_name     = $splash_file["name"] ?? "";
    $splash_tmp_name = $splash_file["tmp_name"] ?? "";
    $splash_size     = (int) ($splash_file["size"] ?? 0);
    $splash_error    = (int) ($splash_file["error"] ?? UPLOAD_ERR_NO_FILE);
    $splash_ext      = strtolower(pathinfo($splash_name)["extension"] ?? "");
    $acceptable_ext_array = array("png", "jpg");
    $website_edited_name = bc_vendor_asset_key();

    $splash_problem = bc_upload_problem($splash_error, $splash_name, $splash_size, $splash_ext, $acceptable_ext_array, "PWA splashscreen");

    if ($splash_problem === null) {
        if (!is_dir("../uploaded-image")) {
            @mkdir("../uploaded-image", 0755, true);
        }
        $target_file = "../uploaded-image/" . $website_edited_name . "_pwa_splash.png";
        if (file_exists($target_file)) {
            @unlink($target_file);
        }
        // Result checked: a failed move used to be reported as "Updated Successfully".
        $json_response_array = array("desc" => move_uploaded_file($splash_tmp_name, $target_file)
            ? "PWA Splashscreen Updated Successfully"
            : "PWA Splashscreen could NOT be saved: the file could not be moved into uploaded-image/. Check that the folder exists and is writable.");
    } else {
        $json_response_array = array("desc" => $splash_problem);
    }
    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}


// Migration: Ensure primary_color column exists
$check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_vendor_style_templates` LIKE 'primary_color'");
if (mysqli_num_rows($check_col) == 0) {
    mysqli_query($connection_server, "ALTER TABLE `sas_vendor_style_templates` ADD `primary_color` VARCHAR(20) DEFAULT '#287bff'");
}

// Only templates that have a real index-bc-style-template-N.php page are offered: index.php falls back
// to template 1 when the file is missing, so listing 4 and 5 would look like a working choice and
// silently do nothing.
$style_templates = array("bc-style-template-meridian-1.css", "bc-style-template-1.css", "bc-style-template-2.css", "bc-style-template-3.css", "bc-style-template-6.css");

if (isset($_POST["update-theme"])) {
    bc_demo_guard_edit($connection_server);
    $template = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["template-name"])));
    $primary_color = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["primary-color"])));

    if (preg_match('/^#[0-9a-fA-F]{6}$/D', $primary_color) && !empty($template) && in_array($template, $style_templates)) {
        $select_vendor_style_templates_details = mysqli_query($connection_server, "SELECT * FROM sas_vendor_style_templates WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");
        if (mysqli_num_rows($select_vendor_style_templates_details) == 0) {
            // The write is checked here: this branch sets only $json_response_array, and the handler
            // used to rely on $json_response_encode, which it never assigned - so the success message
            // came back empty with a "Trying to access array offset on null" warning.
            $theme_saved = mysqli_query($connection_server, "INSERT INTO sas_vendor_style_templates (vendor_id, template_name, primary_color) VALUES ('" . $get_logged_admin_details["id"] . "', '$template', '$primary_color')");
            $json_response_array = array("desc" => $theme_saved ? "Theme & Color Created Successfully" : "Theme & Color Could Not Be Created: " . mysqli_error($connection_server));
        } else {
            $theme_saved = mysqli_query($connection_server, "UPDATE sas_vendor_style_templates SET template_name='$template', primary_color='$primary_color' WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");
            $json_response_array = array("desc" => $theme_saved ? "Theme & Color Updated Successfully" : "Theme & Color Could Not Be Updated: " . mysqli_error($connection_server));
        }
        // §34: bump the shared style-cache version on EVERY save (first save
        // included) so signed-in customers pick up the new colour on their
        // next page load instead of keeping the session-cached old one.
        if (!empty($theme_saved)) {
            $vid_cache = (int)$get_logged_admin_details["id"];
            $check_sd_color = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_site_details` LIKE 'primary_color'");
            if ($check_sd_color && mysqli_num_rows($check_sd_color) > 0) {
                mysqli_query($connection_server, "UPDATE sas_site_details SET primary_color='$primary_color' WHERE vendor_id='$vid_cache'");
            }
            if (function_exists("setSuperAdminOption")) { setSuperAdminOption("brand_style_cache_ver", time()); }
            unset($_SESSION["vendor_style_template_cache"], $_SESSION["site_details_cache"], $_SESSION["admin_site_details_cache"]);
            if (function_exists("bc_cache_directory")) {
                $style_cache_file = bc_cache_directory() . '/vendor_site_style_' . md5((string)$vid_cache) . '.json';
                if (is_file($style_cache_file)) { @unlink($style_cache_file); }
            }
        }
    } else {
        if (empty($template)) {
            $json_response_array = array("desc" => "Template Selection Empty");
        } elseif (!in_array($template, $style_templates, true)) {
            $json_response_array = array("desc" => "Invalid Template Selected");
        } else {
            $json_response_array = array("desc" => "Invalid Primary Color (use #RRGGBB)");
        }
        $json_response_encode = json_encode($json_response_array, true);
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-profile"])) {
    bc_demo_guard_edit($connection_server);
    // §35: profile names are strip_tagged on save, which neutralises a code
    // payload — but the ATTEMPT is scored by the abuse guard.
    foreach (array("first", "last", "address", "phone") as $bc_scan_field) {
        if (function_exists('bc_content_code_scan') && bc_content_code_scan((string)($_POST[$bc_scan_field] ?? ''))) {
            if (function_exists('bc_abuse_signal')) bc_abuse_signal((int)$get_logged_admin_details["id"], 'vendor', (string)$get_logged_admin_details["id"], 'code_injection_attempt', 'profile field ' . $bc_scan_field);
            break;
        }
    }
    unset($bc_scan_field);

    $first = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["first"]))));
    $last = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["last"]))));
    $address = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["address"]))));
    $phone = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["phone"])));

    if (!empty($first) && !empty($last) && !empty($address) && !empty($phone)) {
        $check_admin_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='" . $get_logged_admin_details["id"] . "'");
        if (mysqli_num_rows($check_admin_details) == 1) {
            mysqli_query($connection_server, "UPDATE sas_vendors SET firstname='$first', lastname='$last', home_address='$address', phone_number='$phone' WHERE id='" . $get_logged_admin_details["id"] . "'");
            // Email Beginning
            $log_template_encoded_text_array = array("{firstname}" => $first, "{lastname}" => $last, "{email}" => $get_logged_admin_details["email"], "{phone}" => $phone, "{address}" => $address, "{website}" => $get_logged_admin_details["website_url"]);
            $raw_log_template_subject = getSuperAdminEmailTemplate('vendor-account-update', 'subject');
            $raw_log_template_body = getSuperAdminEmailTemplate('vendor-account-update', 'body');
            foreach ($log_template_encoded_text_array as $array_key => $array_val) {
                $raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
                $raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
            }
            sendVendorEmail($get_logged_admin_details["email"], $raw_log_template_subject, $raw_log_template_body);
            // Email End
            //Profile Information Updated Successfully
            $json_response_array = array("desc" => "Profile Information Updated Successfully");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (mysqli_num_rows($check_admin_details) == 0) {
                //Admin Not Exists
                $json_response_array = array("desc" => "Admin Not Exists");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (mysqli_num_rows($check_admin_details) > 1) {
                    //Duplicated Details, Contact Admin
                    $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    } else {
        if (empty($first)) {
            //Firstname Field Empty
            $json_response_array = array("desc" => "Firstname Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (empty($last)) {
                //Lastname Field Empty
                $json_response_array = array("desc" => "Lastname Field Empty");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (empty($address)) {
                    //Home Address Field Empty
                    $json_response_array = array("desc" => "Home Address Field Empty");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-verification"])) {
    $bank_code = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["bank-code"] ?? '')));
    $account_number = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["account-number"] ?? '')));
    $bvn_nin = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["bvnnin"])));
    $verification_type = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["verification-type"])));
    $verification_type_array = array(1 => "bvn", 2 => "nin");
    $vid = $get_logged_admin_details["id"];
    $identity_provider = getIdentityProvider($vid);
    $needs_bank_fields = ($identity_provider === 'monnify' && $verification_type == 1);

    $input_valid = !empty($bvn_nin) && is_numeric($bvn_nin) && strlen($bvn_nin) == 11 && in_array($verification_type, array_keys($verification_type_array));
    if ($needs_bank_fields) {
        $input_valid = $input_valid && !empty($bank_code) && is_numeric($bank_code) && !empty($account_number) && is_numeric($account_number) && strlen($account_number) == 10;
    }

    if ($input_valid) {
        $check_user_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vid'");
        if (mysqli_num_rows($check_user_details) == 1) {
            $amount = ($verification_type == 1) ? 30 : 100;
            $discounted_amount = $amount;
            $type_alternative = ucwords("bvn/nin verification");
            $reference = substr(str_shuffle("12345678901234567890"), 0, 15);
            $description = "BVN/NIN Verification charges";
            if (!empty(vendorBalance(1)) && is_numeric(vendorBalance(1)) && (vendorBalance(1) >= 10)) {
                $debit_user = chargeVendor("debit", "BVN/NIN Verification", $type_alternative, $reference, $amount, $discounted_amount, $description, $_SERVER["HTTP_HOST"], 3);
                if ($debit_user === "success") {
                    $type_str = $verification_type_array[$verification_type];
                    $verify_result = verifyBvnNin($bvn_nin, $type_str, $bank_code, $account_number, $get_logged_admin_details["firstname"], $get_logged_admin_details["lastname"], $vid, true);
                    if ($verify_result["status"] === "success") {
                        alterVendorTransaction($reference, "status", "1");
                        $prev_kyc_status = (int)($get_logged_admin_details["kyc_status"] ?? 0);
                        if ($type_str === 'bvn') {
                            $update_fields = "bank_code='$bank_code', account_number='$account_number', bvn='$bvn_nin'";
                            if ($needs_bank_fields) {
                                $update_fields = "bank_code='$bank_code', account_number='$account_number', bvn='$bvn_nin'";
                            } else {
                                $update_fields = "bvn='$bvn_nin'";
                            }
                            mysqli_query($connection_server, "UPDATE sas_vendors SET $update_fields WHERE id='$vid'");
                            $new_vkyc_status = function_exists('bc_vendor_kyc_refresh_status') ? bc_vendor_kyc_refresh_status($vid) : $prev_kyc_status;
                            if ($prev_kyc_status !== 1 && $new_vkyc_status === 1) {
                                include_once(__DIR__ . "/../func/bc-compliance-notifications.php");
                                if (function_exists('bc_compliance_notify_event')) {
                                    bc_compliance_notify_event($connection_server, 'vendor_kyc_submitted', ['vendor_id' => (int)$vid, 'complete' => true]);
                                }
                            }
                            $json_response_array = array("desc" => "Admin BVN Verification Information Updated Successfully");
                            $json_response_encode = json_encode($json_response_array, true);
                        } else {
                            // NIN: update phone if API returned one
                            $returned_phone = $verify_result["phone"] ?? '';
                            if (!empty($returned_phone)) {
                                $returned_phone_esc = mysqli_real_escape_string($connection_server, $returned_phone);
                                $ba_part = (!empty($bank_code) && !empty($account_number)) ? ", bank_code='$bank_code', account_number='$account_number'" : "";
                                mysqli_query($connection_server, "UPDATE sas_vendors SET phone_number='$returned_phone_esc'$ba_part, nin='$bvn_nin' WHERE id='$vid'");
                            } else {
                                $ba_part = (!empty($bank_code) && !empty($account_number)) ? ", bank_code='$bank_code', account_number='$account_number'" : "";
                                mysqli_query($connection_server, "UPDATE sas_vendors SET nin='$bvn_nin'$ba_part WHERE id='$vid'");
                            }
                            $new_vkyc_status = function_exists('bc_vendor_kyc_refresh_status') ? bc_vendor_kyc_refresh_status($vid) : $prev_kyc_status;
                            if ($prev_kyc_status !== 1 && $new_vkyc_status === 1) {
                                include_once(__DIR__ . "/../func/bc-compliance-notifications.php");
                                if (function_exists('bc_compliance_notify_event')) {
                                    bc_compliance_notify_event($connection_server, 'vendor_kyc_submitted', ['vendor_id' => (int)$vid, 'complete' => true]);
                                }
                            }
                            $json_response_array = array("desc" => "Admin NIN Verification Information Updated Successfully");
                            $json_response_encode = json_encode($json_response_array, true);
                        }
                    } else {
                        $reference_2 = substr(str_shuffle("12345678901234567890"), 0, 15);
                        chargeVendor("credit", "BVN/NIN Verification", "Refund", $reference_2, $amount, $discounted_amount, "Refund for Ref:<i>'$reference'</i>", $_SERVER["HTTP_HOST"], "1");
                        $json_response_array = array("desc" => $verify_result["message"]);
                        $json_response_encode = json_encode($json_response_array, true);
                    }
                } else {
                    $json_response_array = array("desc" => "Unable to proceed with charges");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            } else {
                $json_response_array = array("desc" => "Error: Insufficient Funds");
                $json_response_encode = json_encode($json_response_array, true);
            }
        } else {
            $json_response_array = array("desc" => mysqli_num_rows($check_user_details) == 0 ? "User Not Exists" : "Duplicated Details, Contact Admin");
            $json_response_encode = json_encode($json_response_array, true);
        }
    } else {
        if (empty($bvn_nin)) {
            $label = isset($verification_type_array[$verification_type]) ? strtoupper($verification_type_array[$verification_type]) : "BVN/NIN";
            $json_response_array = array("desc" => "$label Field Empty");
        } elseif (!is_numeric($bvn_nin)) {
            $json_response_array = array("desc" => "BVN/NIN must be numeric");
        } elseif (strlen($bvn_nin) != 11) {
            $json_response_array = array("desc" => "BVN/NIN must be exactly 11 digits");
        } elseif (!in_array($verification_type, array_keys($verification_type_array))) {
            $json_response_array = array("desc" => "Unknown Verification Type");
        } elseif ($needs_bank_fields && empty($bank_code)) {
            $json_response_array = array("desc" => "Bank Code Field Empty");
        } elseif ($needs_bank_fields && (!is_numeric($account_number) || strlen($account_number) != 10)) {
            $json_response_array = array("desc" => "Account Number must be 10 digits");
        } else {
            $json_response_array = array("desc" => "Invalid submission data");
        }
        $json_response_encode = json_encode($json_response_array, true);
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: AccountSettings.php#tab-kyc");
    exit();
}

// §29: admin Google Authenticator (TOTP) enrolment.

// §33: enhanced vendor KYC — document submission for platform review.
if (isset($_POST["upload-vendor-kyc-doc"])) {
    bc_validate_csrf();
    if (function_exists('bc_vendor_kyc_ensure_schema')) bc_vendor_kyc_ensure_schema();
    $vid = (int)$get_logged_admin_details["id"];
    // Allow incremental per-document saves and standalone KYB uploads (business_registration /
    // beneficial_ownership) without failing if another document is uploaded separately;
    // bc_vendor_kyc_refresh_status() enforces completeness before moving to Under review (1).
    $doc_root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
    if ($doc_root === '') {
        $doc_root = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    }
    $upload_dir = $doc_root . "/uploads/kyc-vendor/";
    if (!is_dir($upload_dir)) @mkdir($upload_dir, 0755, true);
    $htaccess_file = $upload_dir . '.htaccess';
    if (is_dir($upload_dir) && !file_exists($htaccess_file)) {
        @file_put_contents($htaccess_file, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    $kinds = [
        'business_registration' => [['jpg','jpeg','png','webp','pdf'], 8],
        'beneficial_ownership' => [['jpg','jpeg','png','webp','pdf'], 8],
        'govt_id'          => [['jpg', 'jpeg', 'png', 'webp', 'pdf'], 8],
        'selfie'           => [['jpg', 'jpeg'], 0.5],
        'proof_of_address' => [['jpg', 'jpeg', 'png', 'webp', 'pdf'], 8],
        'liveliness_video' => [['mp4', 'webm'], 3],
    ];
    $field_labels = [
        'business_registration' => 'Business registration / CAC',
        'beneficial_ownership'  => 'Beneficial ownership document',
        'govt_id'               => 'Government ID',
        'selfie'                => 'Live photo',
        'proof_of_address'      => 'Proof of address',
        'liveliness_video'      => 'Liveliness video',
    ];
    $saved = [];
    $upload_errors = [];
    if (!empty($_FILES['liveliness_video']['name'])) {
        $v_err = $_FILES['liveliness_video']['error'] ?? UPLOAD_ERR_NO_FILE;
        $v_tmp = $_FILES['liveliness_video']['tmp_name'] ?? '';
        if ($v_err === UPLOAD_ERR_INI_SIZE || $v_err === UPLOAD_ERR_FORM_SIZE) {
            $_SESSION['product_purchase_status'] = 'failed';
            $_SESSION['product_purchase_response'] = 'Error: Liveliness video exceeds the server upload limit (' . ini_get('upload_max_filesize') . '). Record a shorter video (max 3 MB).';
            header('Location: AccountSettings.php#tab-kyc');
            exit;
        }
        if ($v_err !== UPLOAD_ERR_OK || !is_uploaded_file($v_tmp) || !bc_live_media_prepare($v_tmp, 'liveliness_video')) {
            $v_detail = function_exists('bc_live_media_last_error') ? bc_live_media_last_error() : '';
            $_SESSION['product_purchase_status'] = 'failed';
            $_SESSION['product_purchase_response'] = 'Video could not be validated.' . ($v_detail !== '' ? ' ' . $v_detail : '') . ' Record a clear 1–6 second video with audio, maximum 3 MB (MP4/WebM). If retry fails, contact support; do not assume it was saved.';
            header('Location: AccountSettings.php#tab-kyc');
            exit;
        }
    }
    foreach ($kinds as $input_name => $spec) {
        list($exts, $max_mb) = $spec;
        $label = $field_labels[$input_name] ?? $input_name;
        if (empty($_FILES[$input_name]['name'])) continue;
        $err = $_FILES[$input_name]['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK) {
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $upload_errors[] = "$label exceeds the server upload limit (" . ini_get('upload_max_filesize') . "). Please upload a smaller file.";
            } elseif ($err === UPLOAD_ERR_PARTIAL) {
                $upload_errors[] = "$label was only partially uploaded. Please try again.";
            } else {
                $upload_errors[] = "$label failed to upload (error code $err).";
            }
            continue;
        }
        $tmp = $_FILES[$input_name]['tmp_name'];
        if (!is_uploaded_file($tmp)) {
            $upload_errors[] = "$label upload could not be verified.";
            continue;
        }
        if ($input_name === 'selfie' && !bc_live_media_prepare($tmp, $input_name)) {
            $upload_errors[] = "Live photo could not be validated (must be a live camera JPEG between 160px and 960px, max 512 KB).";
            continue;
        }
        if (filesize($tmp) > $max_mb * 1024 * 1024) {
            $upload_errors[] = "$label exceeds the {$max_mb} MB size limit.";
            continue;
        }
        $ext = strtolower(pathinfo($_FILES[$input_name]['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $exts, true)) {
            $upload_errors[] = "$label has an unsupported file type (." . ($ext !== '' ? $ext : 'unknown') . "). Allowed: " . implode(', ', $exts) . ".";
            continue;
        }
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && @getimagesize($tmp) === false) {
            $upload_errors[] = "$label is not a valid image file.";
            continue;
        }
        include_once(__DIR__ . "/../func/bc-kyc-av-scanner.php");
        $av_scan = bc_kyc_av_scan_upload($tmp, (string)$_FILES[$input_name]['name'], $ext, [
            'connection' => $connection_server,
            'vendor_id'  => (int)$vid,
            'user_id'    => 0,
            'doc_kind'   => 'vendor_' . $input_name,
        ]);
        if (empty($av_scan['allowed'])) {
            $upload_errors[] = "$label blocked by security scanner: " . ($av_scan['reason'] ?? 'Invalid or blank file.');
            continue;
        }
        $filename = 'vkyc_' . $vid . '_' . $input_name . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (move_uploaded_file($tmp, $upload_dir . $filename)) {
            $fn_esc = mysqli_real_escape_string($connection_server, $filename);
            mysqli_query($connection_server, "INSERT INTO sas_vendor_kyc_documents (vendor_id, doc_type, file_name, status) VALUES ('$vid', '$input_name', '$fn_esc', 'pending')");
            $saved[] = $input_name;
        } else {
            $upload_errors[] = "$label could not be saved on the server. Please contact support.";
        }
    }
    if ($saved) {
        // Replacement evidence must be reviewed again; never retain an old approval.
        mysqli_query($connection_server, "UPDATE sas_vendors SET kyc_status=0,kyc_reject_reason=NULL WHERE id='$vid'");
        $new_status = function_exists('bc_vendor_kyc_refresh_status') ? bc_vendor_kyc_refresh_status($vid) : 0;
        include_once(__DIR__ . "/../func/bc-kyc-ai-analyzer.php");
        include_once(__DIR__ . "/../func/bc-compliance-notifications.php");
        $v_ai_report = function_exists('bc_vendor_kyc_ai_analyze_and_store') ? bc_vendor_kyc_ai_analyze_and_store($connection_server, (int)$vid) : [];
        $v_ai_txt = (!empty($v_ai_report['overall_rating']))
            ? ('AI Screening: ' . (int)$v_ai_report['overall_rating'] . '/100 (Grade ' . ($v_ai_report['overall_grade'] ?? 'C') . ').')
            : '';

        if ($new_status === 1) {
            $_SESSION["product_purchase_response"] = "KYC documents submitted. Every required item is provided — your compliance file is now waiting for super-admin review.";
            bc_compliance_notify_event($connection_server, 'vendor_kyc_submitted', [
                'vendor_id'       => (int)$vid,
                'complete'        => true,
                'ai_summary_text' => $v_ai_txt,
            ]);
        } else {
            $fresh = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vid' LIMIT 1")) ?: [];
            $pending = function_exists('bc_vendor_kyc_pending') ? bc_vendor_kyc_pending($fresh) : [];
            $labels = ['bvn' => 'BVN', 'nin' => 'NIN', 'govt_id' => 'Government ID', 'selfie' => 'Live photo', 'liveliness_picture' => 'Live photo', 'liveliness_video' => 'Liveliness video', 'proof_of_address' => 'Proof of address', 'business_registration' => 'Business registration / CAC', 'beneficial_ownership' => 'Beneficial ownership'];
            $names = array_map(function ($c) use ($labels) { return $labels[$c] ?? $c; }, $pending);
            $pending_txt = implode(', ', $names);
            $_SESSION["product_purchase_response"] = $pending_txt !== ''
                ? ("Documents saved. Still needed before review: " . $pending_txt . ".")
                : "Documents saved for compliance review.";
            bc_compliance_notify_event($connection_server, 'vendor_kyc_submitted', [
                'vendor_id'       => (int)$vid,
                'complete'        => false,
                'pending_text'    => $pending_txt,
                'ai_summary_text' => $v_ai_txt,
            ]);
        }
        if (!empty($upload_errors)) {
            $_SESSION["product_purchase_response"] .= " Note: " . implode(' ', $upload_errors);
        }
    } else {
        if (!empty($upload_errors)) {
            $_SESSION["product_purchase_response"] = "Error: " . implode(' ', $upload_errors);
        } else {
            $_SESSION["product_purchase_response"] = "Error: no document was selected or captured. Please attach a document or capture your live photo/video before submitting.";
        }
    }
    header("Location: AccountSettings.php#tab-kyc");
    exit;
}

if (isset($_POST["totp-disable"])) {
    $mandate = bc_enrollment_policy($get_logged_admin_details['id']);
    if ($mandate['vendor']) { http_response_code(403); exit('Your administrator requires Google Authenticator. It cannot be disabled.'); }
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $pin_ok = function_exists('verifyUserPIN') && verifyUserPIN((string)($_POST["pin"] ?? ''), $get_logged_admin_details);
    $ok = $pin_ok && function_exists('bc_totp_disable') && bc_totp_disable('sas_vendors', (int)$get_logged_admin_details['id']);
    if ($ok && function_exists('bc_sec_audit')) bc_sec_audit((int)$get_logged_admin_details['id'], 'admin', (string)$get_logged_admin_details['email'], 'totp_disabled', (string)$get_logged_admin_details['email'], 'Admin authenticator app disabled');
    $_SESSION["product_purchase_response"] = $ok ? "Authenticator app disabled." : "Error: Enter your current Security PIN to disable the authenticator.";
    header("Location: AccountSettings.php");
    exit();
}

if (isset($_POST["change-password"])) {
    $old_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["old-pass"])));
    $new_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["new-pass"])));
    $con_new_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["con-new-pass"])));

    if (!empty($old_pass) && !empty($new_pass) && !empty($con_new_pass)) {
        $check_admin_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='" . $get_logged_admin_details["id"] . "'");
        if (mysqli_num_rows($check_admin_details) == 1) {
            // bc_verify_password() accepts both bcrypt and legacy raw-MD5 hashes; only bcrypt is written.
            $pass_matches_old = bc_verify_password($old_pass, $get_logged_admin_details["password"]);
            $pass_matches_new = bc_verify_password($new_pass, $get_logged_admin_details["password"]);
            $new_pass_matches_confirm = ($new_pass === $con_new_pass);

            if ($pass_matches_old) {
                if (!$pass_matches_new) {
                    if ($new_pass_matches_confirm) {
                        $new_vendor_pass_hash = mysqli_real_escape_string($connection_server, bc_hash_password($new_pass));
                        // §29: also clear any forced-change flag and audit.
                        mysqli_query($connection_server, "UPDATE sas_vendors SET password='$new_vendor_pass_hash' WHERE id='" . (int)$get_logged_admin_details["id"] . "'");
                        if (function_exists('bc_sec_audit')) bc_sec_audit((int)$get_logged_admin_details["id"], 'admin', (string)$get_logged_admin_details["email"], 'password_changed', (string)$get_logged_admin_details["email"], !empty($get_logged_admin_details['force_password_change']) ? 'Forced admin password change completed' : 'Admin password changed in settings');
                        // Email Beginning
                        $log_template_encoded_text_array = array("{firstname}" => $get_logged_admin_details["firstname"], "{lastname}" => $get_logged_admin_details["lastname"]);
                        $raw_log_template_subject = getSuperAdminEmailTemplate('vendor-pass-update', 'subject');
                        $raw_log_template_body = getSuperAdminEmailTemplate('vendor-pass-update', 'body');
                        foreach ($log_template_encoded_text_array as $array_key => $array_val) {
                            $raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
                            $raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
                        }
                        sendVendorEmail($get_logged_admin_details["email"], $raw_log_template_subject, $raw_log_template_body);
                        // Email End
                        //Account Password Updated Successfully
                        $json_response_array = array("desc" => "Account Password Updated Successfully");
                        $json_response_encode = json_encode($json_response_array, true);
                    } else {
                        //New & Confirm Password Not Match
                        $json_response_array = array("desc" => "New & Confirm Password Not Match");
                        $json_response_encode = json_encode($json_response_array, true);
                    }
                } else {
                    //New & Old Password Must Be Different
                    $json_response_array = array("desc" => "New & Old Password Must Be Different");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            } else {
                //Incorrect Old Password
                $json_response_array = array("desc" => "Incorrect Old Password");
                $json_response_encode = json_encode($json_response_array, true);
            }
        } else {
            if (mysqli_num_rows($check_admin_details) == 0) {
                //Admin Not Exists
                $json_response_array = array("desc" => "Admin Not Exists");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (mysqli_num_rows($check_admin_details) > 1) {
                    //Duplicated Details, Contact Admin
                    $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    } else {
        if (empty($old_pass)) {
            //Old Password Field Empty
            $json_response_array = array("desc" => "Old Password Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (empty($new_pass)) {
                //New Password Field Empty
                $json_response_array = array("desc" => "New Password Field Empty");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (empty($con_new_pass)) {
                    //Confirm New Password Field Empty
                    $json_response_array = array("desc" => "Confirm New Password Field Empty");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-bank-details"])) {
    bc_demo_guard_edit($connection_server);
    $fullname = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["name"] ?? '')));
    $bank_name = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["bank"] ?? '')));
    $account_number = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["number"] ?? ''))));
    $phone_number = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["phone"] ?? ''))));
    $amount_charged = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($_POST["charges"] ?? ''))));

    // A charge of 0 is valid: it means "do not add a manual-funding fee". The old condition used
    // empty($amount_charged), and empty("0") is true in PHP, so a legitimate 0 was rejected as an
    // empty field. The amount error branch was also inverted, so the handler fell through without
    // writing anything and without setting a message - a completely silent failure.
    $amount_ok = ($amount_charged !== '' && is_numeric($amount_charged) && (float)$amount_charged >= 0);

    if (!empty($fullname) && !empty($bank_name) && !empty($account_number) && is_numeric($account_number)
        && !empty($phone_number) && is_numeric($phone_number) && $amount_ok) {
        $get_admin_payment_details = mysqli_query($connection_server, "SELECT * FROM sas_admin_payments WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");

        if (mysqli_num_rows($get_admin_payment_details) == 1) {
            mysqli_query($connection_server, "UPDATE sas_admin_payments SET bank_name='$bank_name', account_name='$fullname', account_number='$account_number', phone_number='$phone_number', amount_charged='$amount_charged' WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");
            $bank_save_message = "Bank Information Updated Successfully";
        } elseif (mysqli_num_rows($get_admin_payment_details) == 0) {
            mysqli_query($connection_server, "INSERT INTO sas_admin_payments (vendor_id, bank_name, account_name, account_number, phone_number, amount_charged) VALUES ('" . $get_logged_admin_details["id"] . "', '$bank_name', '$fullname', '$account_number', '$phone_number', '$amount_charged')");
            $bank_save_message = "Bank Information Created Successfully";
        } else {
            $bank_save_message = "Duplicated Details, Contact Admin";
        }
    } else {
        // Always produce a message. A silent fall-through here is what made the old bug invisible.
        if (empty($fullname)) {
            $bank_save_message = "Fullname Field Empty";
        } elseif (empty($bank_name)) {
            $bank_save_message = "Bank Name Field Empty";
        } elseif (empty($account_number)) {
            $bank_save_message = "Account Number Field Empty";
        } elseif (!is_numeric($account_number)) {
            $bank_save_message = "Non-numeric Account Number";
        } elseif (empty($phone_number)) {
            $bank_save_message = "Phone Number Field Empty";
        } elseif (!is_numeric($phone_number)) {
            $bank_save_message = "Non-numeric Phone Number";
        } elseif ($amount_charged === '') {
            $bank_save_message = "Amount Field Empty";
        } elseif (!is_numeric($amount_charged)) {
            $bank_save_message = "Non-numeric Amount";
        } elseif ((float)$amount_charged < 0) {
            $bank_save_message = "Amount Must Be Zero Or Greater";
        } else {
            $bank_save_message = "Please check the bank details and try again.";
        }
    }

    $_SESSION["product_purchase_response"] = $bank_save_message;
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-daily-purchase-limit-details"])) {
    $limit_phone = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["limit-phone"]))));
    $limit_cable = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["limit-cable"]))));
    $limit_betting = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["limit-betting"]))));
    $limit_electric = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["limit-electric"]))));

    if (is_numeric($limit_phone) && is_numeric($limit_cable) && is_numeric($limit_betting) && is_numeric($limit_electric)) {
        $get_daily_purchase_limit_details = mysqli_query($connection_server, "SELECT * FROM sas_daily_purchase_limit WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");

        if (mysqli_num_rows($get_daily_purchase_limit_details) == 1) {
            mysqli_query($connection_server, "UPDATE sas_daily_purchase_limit SET limit_phone='$limit_phone', limit_cable='$limit_cable', limit_betting='$limit_betting', limit_electric='$limit_electric', `limit`='$limit_phone' WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");
            $json_response_array = array("desc" => "User Daily Limits Updated Successfully");
        } else {
            mysqli_query($connection_server, "INSERT INTO sas_daily_purchase_limit (vendor_id, limit_phone, limit_cable, limit_betting, limit_electric, `limit`) VALUES ('" . $get_logged_admin_details["id"] . "', '$limit_phone', '$limit_cable', '$limit_betting', '$limit_electric', '$limit_phone')");
            $json_response_array = array("desc" => "User Daily Limits Created Successfully");
        }
    } else {
        $json_response_array = array("desc" => "Invalid numeric limits provided");
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"];
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

if (isset($_POST["refresh-purchase-id"])) {
    $purchase_id = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["purchase-id"]))));

    if (!empty($purchase_id) && is_numeric($purchase_id) && (strlen($purchase_id) >= 1)) {
        $get_daily_purchase_tracker_details = mysqli_query($connection_server, "SELECT * FROM sas_daily_purchase_tracker WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_id='$purchase_id' && date='" . date("Y-m-d") . "'");

        if (mysqli_num_rows($get_daily_purchase_tracker_details) >= 1) {
            mysqli_query($connection_server, "DELETE FROM sas_daily_purchase_tracker WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_id='$purchase_id' && date='" . date("Y-m-d") . "'");
            //Purchase ID Limit History Cleared Successfully
            $json_response_array = array("desc" => "Purchase ID Limit History Cleared Successfully");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (mysqli_num_rows($get_daily_purchase_tracker_details) == 0) {
                //Purchase ID Daily Limits Unused
                $json_response_array = array("desc" => "Purchase ID Daily Limits Unused");
                $json_response_encode = json_encode($json_response_array, true);
            }
        }
    } else {
        if (empty($purchase_id)) {
            //Pruchase ID Field Empty
            $json_response_array = array("desc" => "Purchase ID Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (!is_numeric($purchase_id)) {
                //Non-numeric Purchase ID
                $json_response_array = array("desc" => "Non-numeric Purchase ID");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if ((strlen($purchase_id) < 1)) {
                    //Purchase ID Must Be Atleast 1 Numeric Value
                    $json_response_array = array("desc" => "Purchase ID Must Be Atleast 1 Numeric Value");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["whitelist-purchase-id"])) {
    $purchase_id = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags($_POST["purchase-id"]))));
    $type = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["type"])));
    $type_array = array("whitelist", "blacklist");
    if (!empty($purchase_id) && is_numeric($purchase_id) && (strlen($purchase_id) >= 1) && !empty($type) && in_array($type, $type_array)) {
        $get_validated_user_purchase_id_list_details = mysqli_query($connection_server, "SELECT * FROM sas_validated_user_purchase_id_list WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_id='$purchase_id'");
        if ($type == "whitelist") {
            if (mysqli_num_rows($get_validated_user_purchase_id_list_details) == 0) {
                mysqli_query($connection_server, "INSERT INTO sas_validated_user_purchase_id_list (vendor_id, product_id) VALUES ('" . $get_logged_admin_details["id"] . "', '$purchase_id')");
                //Purchase ID Whitelisted Successfully
                $json_response_array = array("desc" => "Purchase ID Whitelisted Successfully");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (mysqli_num_rows($get_validated_user_purchase_id_list_details) == 1) {
                    //Purchase ID Already Whitelisted Successfully
                    $json_response_array = array("desc" => "Purchase ID Already Whitelisted Successfully");
                    $json_response_encode = json_encode($json_response_array, true);
                } else {
                    if (mysqli_num_rows($get_validated_user_purchase_id_list_details) > 1) {
                        //Duplicated Details, Contact Admin
                        $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                        $json_response_encode = json_encode($json_response_array, true);
                    }
                }
            }
        }

        if ($type == "blacklist") {
            if (mysqli_num_rows($get_validated_user_purchase_id_list_details) == 0) {
                //Purchase ID Not Exists in Whitelist Database
                $json_response_array = array("desc" => "Purchase ID Not Exists in Whitelist Database");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (mysqli_num_rows($get_validated_user_purchase_id_list_details) == 1) {
                    mysqli_query($connection_server, "DELETE FROM sas_validated_user_purchase_id_list WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_id='$purchase_id'");
                    //Purchase ID Removed from Whitelist Successfully
                    $json_response_array = array("desc" => "Purchase ID Removed from Whitelist Successfully");
                    $json_response_encode = json_encode($json_response_array, true);
                } else {
                    if (mysqli_num_rows($get_validated_user_purchase_id_list_details) > 1) {
                        //Duplicated Details, Contact Admin
                        $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                        $json_response_encode = json_encode($json_response_array, true);
                    }
                }
            }
        }
    } else {
        if (empty($purchase_id)) {
            //Pruchase ID Field Empty
            $json_response_array = array("desc" => "Purchase ID Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (!is_numeric($purchase_id)) {
                //Non-numeric Purchase ID
                $json_response_array = array("desc" => "Non-numeric Purchase ID");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if ((strlen($purchase_id) < 1)) {
                    //Purchase ID Must Be Atleast 1 Numeric Value
                    $json_response_array = array("desc" => "Purchase ID Must Be Atleast 1 Numeric Value");
                    $json_response_encode = json_encode($json_response_array, true);
                } else {
                    if (empty($type)) {
                        //Type Field Empty
                        $json_response_array = array("desc" => "Type Field Empty");
                        $json_response_encode = json_encode($json_response_array, true);
                    } else {
                        if (!in_array($type, $type_array)) {
                            //Invalid Type
                            $json_response_array = array("desc" => "Invalid Type");
                            $json_response_encode = json_encode($json_response_array, true);
                        }
                    }
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-user-minimum-funding-details"])) {
    $min_amount = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($_POST["min"]))));

    if (!empty($min_amount) && is_numeric($min_amount) && ($min_amount > 0)) {
        $get_user_minimum_funding_details = mysqli_query($connection_server, "SELECT * FROM sas_user_minimum_funding WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");

        if (mysqli_num_rows($get_user_minimum_funding_details) == 1) {
            mysqli_query($connection_server, "UPDATE sas_user_minimum_funding SET min_amount='$min_amount' WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");
            //User Minimum Fund Limits Information Updated Successfully
            $json_response_array = array("desc" => "User Minimum Fund Limits Information Updated Successfully");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (mysqli_num_rows($get_user_minimum_funding_details) == 0) {
                mysqli_query($connection_server, "INSERT INTO sas_user_minimum_funding (vendor_id, min_amount) VALUES ('" . $get_logged_admin_details["id"] . "', '$min_amount')");
                //User Minimum Fund Limits Information Created Successfully
                $json_response_array = array("desc" => "User Minimum Fund Limits Information Created Successfully");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (mysqli_num_rows($get_user_minimum_funding_details) > 1) {
                    //Duplicated Details, Contact Admin
                    $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    } else {
        if (empty($min_amount)) {
            //Minimum Amount Field Empty
            $json_response_array = array("desc" => "Minimum Amount Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (!is_numeric($min_amount)) {
                //Non-numeric Minimum Amount
                $json_response_array = array("desc" => "Non-numeric Minimum Amount");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (($min_amount < 0)) {
                    //Minimum Amount Must Be Greater Than Zero (0)
                    $json_response_array = array("desc" => "Minimum Amount MUst Be Greater Than Zero (0)");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-payment-order-details"])) {
    $min_amount = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($_POST["min"]))));
    $max_amount = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($_POST["max"]))));

    if (!empty($min_amount) && is_numeric($min_amount) && ($min_amount > 0) && !empty($max_amount) && is_numeric($max_amount) && ($max_amount > 0) && ($max_amount > $min_amount)) {
        $get_admin_payment_order_details = mysqli_query($connection_server, "SELECT * FROM sas_admin_payment_orders WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");

        if (mysqli_num_rows($get_admin_payment_order_details) == 1) {
            mysqli_query($connection_server, "UPDATE sas_admin_payment_orders SET min_amount='$min_amount', max_amount='$max_amount' WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");
            //Payment Order Limits Information Updated Successfully
            $json_response_array = array("desc" => "Payment Order Limits Information Updated Successfully");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (mysqli_num_rows($get_admin_payment_order_details) == 0) {
                mysqli_query($connection_server, "INSERT INTO sas_admin_payment_orders (vendor_id, min_amount, max_amount) VALUES ('" . $get_logged_admin_details["id"] . "', '$min_amount', '$max_amount')");
                //Payment Order Limits Information Created Successfully
                $json_response_array = array("desc" => "Payment Order Limits Information Created Successfully");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (mysqli_num_rows($get_admin_payment_order_details) > 1) {
                    //Duplicated Details, Contact Admin
                    $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    } else {
        if (empty($min_amount)) {
            //Minimum Amount Field Empty
            $json_response_array = array("desc" => "Minimum Amount Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (!is_numeric($min_amount)) {
                //Non-numeric Minimum Amount
                $json_response_array = array("desc" => "Non-numeric Minimum Amount");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (($min_amount < 0)) {
                    //Minimum Amount Must Be Greater Than Zero (0)
                    $json_response_array = array("desc" => "Minimum Amount MUst Be Greater Than Zero (0)");
                    $json_response_encode = json_encode($json_response_array, true);
                } else {
                    if (empty($max_amount)) {
                        //Maximum Amount Field Empty
                        $json_response_array = array("desc" => "Maximum Amount Field Empty");
                        $json_response_encode = json_encode($json_response_array, true);
                    } else {
                        if (!is_numeric($max_amount)) {
                            //Non-numeric Maximum Amount
                            $json_response_array = array("desc" => "Non-numeric Maximum Amount");
                            $json_response_encode = json_encode($json_response_array, true);
                        } else {
                            if (($max_amount < 0)) {
                                //Maximum Amount Must Be Greater Than Zero (0)
                                $json_response_array = array("desc" => "Maximum Amount MUst Be Greater Than Zero (0)");
                                $json_response_encode = json_encode($json_response_array, true);
                            } else {
                                if (($min_amount > $max_amount)) {
                                    //Minimum Amount Must Not Be Greater Than Maximum Amount
                                    $json_response_array = array("desc" => "Minimum Amount Must Not Be Greater Than Maximum Amount");
                                    $json_response_encode = json_encode($json_response_array, true);
                                } else {
                                    if (($min_amount == $max_amount)) {
                                        //Minimum Amount Must Not Equal Maximum Amount
                                        $json_response_array = array("desc" => "Minimum Amount Must Not Equal Maximum Amount");
                                        $json_response_encode = json_encode($json_response_array, true);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-withdrawal-settings"])) {
    $min_with = (float)$_POST["min_with"];
    $max_with = (float)$_POST["max_with"];
    $global_min = (float)getSuperAdminOption('default_min_withdrawal', 1000);

    if ($min_with < $global_min) {
        $_SESSION["product_purchase_response"] = "Minimum withdrawal amount must be at least ".number_format($global_min)." NGN";
    } else if ($max_with <= $min_with) {
        $_SESSION["product_purchase_response"] = "Maximum withdrawal must be greater than minimum";
    } else {
        mysqli_query($connection_server, "UPDATE sas_vendors SET min_withdrawal_amount='$min_with', max_withdrawal_amount='$max_with' WHERE id='" . $get_logged_admin_details["id"] . "'");
        $_SESSION["product_purchase_response"] = "Withdrawal limits updated successfully";
    }
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

if (isset($_POST["update-security-settings"])) {
    $force_pin = isset($_POST["force-pin"]) ? 1 : 0;
    $force_otp = isset($_POST["force-reg-otp"]) ? 1 : 0;
    $force_email = isset($_POST["force-trans-email"]) ? 1 : 0;
    $force_sso = isset($_POST["force-sso"]) ? 1 : 0;
    // Per-vendor login OTP. Stored explicitly so this vendor's choice overrides the
    // super-admin global default from here on, without touching any other vendor.
    $login_otp = isset($_POST["force-login-otp"]) ? 1 : 0;
    // Same idea, but for END USERS signing in to the website and the mobile apps.
    $user_login_otp = isset($_POST["force-user-login-otp"]) ? 1 : 0;
    $google_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["google-client-id"])));
    $new_pin = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["admin_pin"])));
    $con_pin = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["admin_pin_con"])));

    $smtp_host = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["smtp_host"])));
    $smtp_user = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["smtp_user"])));
    $smtp_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["smtp_pass"])));
    $smtp_port = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["smtp_port"])));
    $smtp_sec = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["smtp_sec"])));
    $support_whatsapp = mysqli_real_escape_string($connection_server, preg_replace('/[^0-9]/', '', $_POST["support-whatsapp"] ?? ''));

    // (VoveID Identity Verification is configured in IdentityAPI.php, with the other KYC providers.)

    $security_settings_saved = mysqli_query($connection_server, "UPDATE sas_vendors SET force_security_pin='$force_pin', reg_otp_enabled='$force_otp', trans_email_enabled='$force_email', login_otp_enabled='$login_otp', user_login_otp_enabled='$user_login_otp', force_google_sso='$force_sso', google_client_id='$google_id', smtp_host='$smtp_host', smtp_user='$smtp_user', smtp_pass='$smtp_pass', smtp_port='$smtp_port', smtp_sec='$smtp_sec', support_whatsapp='$support_whatsapp' WHERE id='" . $get_logged_admin_details["id"] . "'");

    if (!empty($new_pin)) {
        if (is_numeric($new_pin) && strlen($new_pin) == 4) {
            if ($new_pin === $con_pin) {
                $hashed_pin = password_hash($new_pin, PASSWORD_DEFAULT);
                mysqli_query($connection_server, "UPDATE sas_vendors SET security_pin='$hashed_pin' WHERE id='" . $get_logged_admin_details["id"] . "'");
                $_SESSION["product_purchase_response"] = "Security settings and PIN updated successfully";
            } else {
                $_SESSION["product_purchase_response"] = "Admin PIN and Confirm PIN do not match";
            }
        } else {
            $_SESSION["product_purchase_response"] = "Admin PIN must be 4 digits";
        }
    } else {
        $_SESSION["product_purchase_response"] = "Security settings updated successfully";
    }

    if (!$security_settings_saved) $_SESSION["product_purchase_response"] = "Could not save security settings. Please check database migrations and permissions, then try again.";

    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

if (isset($_POST["update-upgrade-details"])) {
    require_once __DIR__ . '/../func/bc-price-input.php';
    $level_id = $_POST["level-id"] ?? [];
    $level_percent = $_POST["level-price"] ?? [];
    if (!is_array($level_id) || !is_array($level_percent) || count($level_id)!==count($level_percent) || array_filter($level_percent, function($price){ return bc_price_input($price) === null; })) {
        $level_id=[]; $level_percent=[];
        $json_response_encode=json_encode(['desc'=>'Invalid upgrade prices. Enter zero or a positive amount with at most two decimals.']);
    }
    $referral_level_array = array(1, 2, 3);

    if ((count($level_id) > 0) && (count($level_percent) > 0) && (count($level_id) == count($level_percent))) {
        foreach ($level_id as $index => $id) {
            $each_level_id = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($level_id[$index]))));
            $each_level_percent = bc_price_input($level_percent[$index] ?? null);
            if ($each_level_percent === null) {
                $json_response_encode = json_encode(['desc' => 'Invalid upgrade price. Enter zero or a positive amount with at most two decimals.']);
                break;
            }
            // Smart Earner is always free, independent of submitted configuration.
            if ((string)$each_level_id === '1') $each_level_percent = '0';
            if (in_array($each_level_id, $referral_level_array)) {
                $get_referral_percent_details = mysqli_query($connection_server, "SELECT * FROM sas_user_upgrade_price WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && account_type='$each_level_id'");
                if (mysqli_num_rows($get_referral_percent_details) == 1) {
                    mysqli_query($connection_server, "UPDATE sas_user_upgrade_price SET `price`='$each_level_percent' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && account_type='$each_level_id'");
                    //User Upgrade Price Information Updated Successfully
                    $json_response_array = array("desc" => "User Upgrade Price Information Updated Successfully");
                    $json_response_encode = json_encode($json_response_array, true);
                } else {
                    if (mysqli_num_rows($get_referral_percent_details) == 0) {
                        mysqli_query($connection_server, "INSERT INTO sas_user_upgrade_price (vendor_id, account_type, `price`) VALUES ('" . $get_logged_admin_details["id"] . "', '$each_level_id', '$each_level_percent')");
                        //User Upgrade Price Information Created Successfully
                        $json_response_array = array("desc" => "User Upgrade Price Information Created Successfully");
                        $json_response_encode = json_encode($json_response_array, true);
                    } else {
                        if (mysqli_num_rows($get_referral_percent_details) > 1) {
                            //Duplicated Details, Contact Admin
                            $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                            $json_response_encode = json_encode($json_response_array, true);
                        }
                    }
                }
            } else {
                //cannot show the error once
            }
        }
    } else {
        if ((count($level_id) < 1)) {
            //Level Field Not Available
            $json_response_array = array("desc" => "Level Field Not Available");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if ((count($level_percent) < 1)) {
                //Level Price Field Not Available
                $json_response_array = array("desc" => "Level Price Field Not Available");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (count($level_id) !== count($level_percent)) {
                    //Incomplete Field
                    $json_response_array = array("desc" => "Incomplete Field");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-referral-details"])) {
    $level_id = $_POST["level-id"];
    $level_percent = $_POST["level-percent"];
    $referral_level_array = array(2, 3);

    if ((count($level_id) > 0) && (count($level_percent) > 0) && (count($level_id) == count($level_percent))) {
        foreach ($level_id as $index => $id) {
            $each_level_id = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($level_id[$index]))));
            $each_level_percent = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($level_percent[$index]))));
            if (in_array($each_level_id, $referral_level_array)) {
                $get_referral_percent_details = mysqli_query($connection_server, "SELECT * FROM sas_referral_percents WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && account_level='$each_level_id'");
                if (mysqli_num_rows($get_referral_percent_details) == 1) {
                    mysqli_query($connection_server, "UPDATE sas_referral_percents SET `percentage`='$each_level_percent' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && account_level='$each_level_id'");
                    //Referral Percentage Information Updated Successfully
                    $json_response_array = array("desc" => "Referral Percentage Information Updated Successfully");
                    $json_response_encode = json_encode($json_response_array, true);
                } else {
                    if (mysqli_num_rows($get_referral_percent_details) == 0) {
                        mysqli_query($connection_server, "INSERT INTO sas_referral_percents (vendor_id, account_level, `percentage`) VALUES ('" . $get_logged_admin_details["id"] . "', '$each_level_id', '$each_level_percent')");
                        //Referral Percentage Information Created Successfully
                        $json_response_array = array("desc" => "Referral Percentage Information Created Successfully");
                        $json_response_encode = json_encode($json_response_array, true);
                    } else {
                        if (mysqli_num_rows($get_referral_percent_details) > 1) {
                            //Duplicated Details, Contact Admin
                            $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                            $json_response_encode = json_encode($json_response_array, true);
                        }
                    }
                }
            } else {
                //cannot show the error once
            }
        }
    } else {
        if ((count($level_id) < 1)) {
            //Level Field Not Available
            $json_response_array = array("desc" => "Level Field Not Available");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if ((count($level_percent) < 1)) {
                //Level Percentage Field Not Available
                $json_response_array = array("desc" => "Level Percentage Field Not Available");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (count($level_id) !== count($level_percent)) {
                    //Incomplete Field
                    $json_response_array = array("desc" => "Incomplete Field");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

if (isset($_POST["update-site-details"])) {
    bc_validate_csrf();
    $personal_web_access = $_POST['personal-web-access'] ?? 'optional';
    if (!is_string($personal_web_access) || !in_array($personal_web_access, ['optional','app_only'], true)) {
        $_SESSION['product_purchase_response'] = 'Choose a valid App / Website access preference.';
        header('Location: AccountSettings.php'); exit;
    }
    bc_demo_guard_edit($connection_server);
    // §35: plain-text site fields must never carry code. strip_tags would
    // silently hide the attempt; instead the save is refused and the actor
    // is scored by the abuse guard (repeated attempts auto-suspend on SAAS).
    foreach (array("site-title", "site-desc", "meta-keywords", "meta-author", "favicon-url", "og-image", "apk-download-url", "social-twitter", "social-facebook", "social-instagram", "social-whatsapp") as $bc_scan_field) {
        if (function_exists('bc_content_code_scan') && bc_content_code_scan((string)($_POST[$bc_scan_field] ?? ''))) {
            if (function_exists('bc_abuse_signal')) bc_abuse_signal((int)$get_logged_admin_details["id"], 'vendor', (string)$get_logged_admin_details["id"], 'code_injection_attempt', 'site-details field ' . $bc_scan_field);
            $_SESSION["product_purchase_response"] = "Settings were not saved: text settings cannot contain code or script content.";
            header("Location: " . $_SERVER["REQUEST_URI"]);
            exit;
        }
    }
    unset($bc_scan_field);
    // The custom head/footer code fields are a deliberate script-injection
    // feature for the vendor's OWN storefront (analytics/pixels) — but PHP
    // tags are never legitimate there, so they are refused + scored as well.
    foreach (array("custom-head-code", "custom-footer-code") as $bc_code_field) {
        if (preg_match('/<\?(php|=)/i', (string)($_POST[$bc_code_field] ?? ''))) {
            if (function_exists('bc_abuse_signal')) bc_abuse_signal((int)$get_logged_admin_details["id"], 'vendor', (string)$get_logged_admin_details["id"], 'code_injection_attempt', 'site-details field ' . $bc_code_field);
            $_SESSION["product_purchase_response"] = "Settings were not saved: custom code cannot contain PHP tags.";
            header("Location: " . $_SERVER["REQUEST_URI"]);
            exit;
        }
    }
    unset($bc_code_field);

    $site_title     = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["site-title"])));
    $site_desc      = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["site-desc"])));
    $apk_download_url = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["apk-download-url"] ?? "")));
    $app_redirect_mode = mysqli_real_escape_string($connection_server, strtolower(trim($_POST["app-redirect-mode"] ?? "off")));
    if (!in_array($app_redirect_mode, ["off", "prompt", "force"], true)) $app_redirect_mode = "off";

    // DGV7: the authenticated post-login app destination. Deliberately NOT derived from
    // apk-download-url above: that setting drives an anonymous landing-page prompt/force and
    // must stay independent so business users can always reach the web login page.
    $android_app_url_raw = trim((string)($_POST["android-app-url"] ?? ""));
    $android_app_url = mysqli_real_escape_string($connection_server, $android_app_url_raw);
    if (!bc_fintech_gate_boot()) {
        $_SESSION["product_purchase_response"] = "Account policy tables are not ready on this server. Please run the update and try again.";
        header("Location: " . $_SERVER["REQUEST_URI"]);
        exit;
    }
    if (!bc_fintech_android_app_url_valid($android_app_url_raw)) {
        $_SESSION["product_purchase_response"] = "Android app URL was not saved: use an https:// address (Play Store or APK link), http://localhost for staging, or a path beginning with '/'. Unsafe or malformed URLs are rejected.";
        header("Location: " . $_SERVER["REQUEST_URI"]);
        exit;
    }
    
    if ($personal_web_access === 'app_only' && $android_app_url_raw === '') {
        $_SESSION['product_purchase_response'] = 'App-only access requires a valid Android app URL. Use App or Website while the app is in testing.';
        header('Location: AccountSettings.php'); exit;
    }

    // New SEO Fields
    $meta_keywords = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["meta-keywords"] ?? "")));
    $meta_author = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["meta-author"] ?? "")));
    $favicon_url = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["favicon-url"] ?? "")));
    $og_image = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["og-image"] ?? "")));
    
    // Integration & Analytics Fields
    $ga_tracking_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["ga-tracking-id"] ?? "")));
    $gtm_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["gtm-id"] ?? "")));
    $fb_pixel_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["fb-pixel-id"] ?? "")));
    
    // Custom injected code (NOT strip_tags to allow raw scripts, but escaped for DB safety)
    $custom_head_code = mysqli_real_escape_string($connection_server, trim($_POST["custom-head-code"] ?? ""));
    $custom_footer_code = mysqli_real_escape_string($connection_server, trim($_POST["custom-footer-code"] ?? ""));
    $robots_txt = mysqli_real_escape_string($connection_server, trim($_POST["robots-txt"] ?? ""));
    $sitemap_enabled = isset($_POST["sitemap-enabled"]) ? 1 : 0;
    
    // Social Fields
    $social_twitter = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["social-twitter"] ?? "")));
    $social_facebook = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["social-facebook"] ?? "")));
    $social_instagram = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["social-instagram"] ?? "")));
    $social_whatsapp = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["social-whatsapp"] ?? "")));
    
    // Schema.org Fields
    $schema_org_type = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["schema-org-type"] ?? "Organization")));
    $schema_org_phone = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["schema-org-phone"] ?? "")));
    $schema_org_address = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["schema-org-address"] ?? "")));

    if (!empty($site_title) && !empty($site_desc)) {
        $get_site_details_check = mysqli_query($connection_server, "SELECT * FROM sas_site_details WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");

        // Keep duplicate legacy tenant rows consistent so the access choice can be saved.
        if (mysqli_num_rows($get_site_details_check) >= 1) {
            mysqli_query($connection_server, "UPDATE sas_site_details SET 
                site_title='$site_title', 
                site_desc='$site_desc', 
                apk_download_url='$apk_download_url',
                app_redirect_mode='$app_redirect_mode',
                android_app_url='$android_app_url',
                personal_web_access='$personal_web_access',
                meta_keywords='$meta_keywords',
                meta_author='$meta_author',
                favicon_url='$favicon_url',
                og_image='$og_image',
                ga_tracking_id='$ga_tracking_id',
                gtm_id='$gtm_id',
                fb_pixel_id='$fb_pixel_id',
                custom_head_code='$custom_head_code',
                custom_footer_code='$custom_footer_code',
                robots_txt='$robots_txt',
                sitemap_enabled='$sitemap_enabled',
                social_twitter='$social_twitter',
                social_facebook='$social_facebook',
                social_instagram='$social_instagram',
                social_whatsapp='$social_whatsapp',
                schema_org_type='$schema_org_type',
                schema_org_phone='$schema_org_phone',
                schema_org_address='$schema_org_address'
                WHERE vendor_id='" . $get_logged_admin_details["id"] . "'");
            
            // Site Information Updated Successfully
            $json_response_array = array("desc" => "Site Information & SEO Settings Updated Successfully");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (mysqli_num_rows($get_site_details_check) == 0) {
                mysqli_query($connection_server, "INSERT INTO sas_site_details (
                    vendor_id, site_title, site_desc, apk_download_url, app_redirect_mode, android_app_url, personal_web_access,
                    meta_keywords, meta_author, favicon_url, og_image,
                    ga_tracking_id, gtm_id, fb_pixel_id, custom_head_code,
                    custom_footer_code, robots_txt, sitemap_enabled,
                    social_twitter, social_facebook, social_instagram, social_whatsapp,
                    schema_org_type, schema_org_phone, schema_org_address
                ) VALUES (
                    '" . $get_logged_admin_details["id"] . "', '$site_title', '$site_desc', '$apk_download_url', '$app_redirect_mode', '$android_app_url', '$personal_web_access',
                    '$meta_keywords', '$meta_author', '$favicon_url', '$og_image',
                    '$ga_tracking_id', '$gtm_id', '$fb_pixel_id', '$custom_head_code',
                    '$custom_footer_code', '$robots_txt', '$sitemap_enabled',
                    '$social_twitter', '$social_facebook', '$social_instagram', '$social_whatsapp',
                    '$schema_org_type', '$schema_org_phone', '$schema_org_address'
                )");
                
                // Site Information Created Successfully
                $json_response_array = array("desc" => "Site Information & SEO Settings Created Successfully");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                if (mysqli_num_rows($get_site_details_check) > 1) {
                    // Duplicated Details, Contact Admin
                    $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            }
        }
        
        // Cache Busting
        if (function_exists('bc_cache_delete')) {
            $host = strtolower(trim(explode(':', $_SERVER["HTTP_HOST"])[0] ?? ''));
            bc_cache_delete('vendor_details_' . md5($host));
            bc_cache_delete('vendor_site_style_' . md5((int)$get_logged_admin_details["id"]));
        }
    } else {
        if (empty($site_title)) {
            // Site Title Field Empty
            $json_response_array = array("desc" => "Site Title Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        } else {
            if (empty($site_desc)) {
                // Site Desc Field Empty
                $json_response_array = array("desc" => "Site Description Field Empty");
                $json_response_encode = json_encode($json_response_array, true);
            }
        }
    }

    $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Settings saved";
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

$q_admin_payment = mysqli_query($connection_server, "SELECT * FROM sas_admin_payments WHERE vendor_id='" . $get_logged_admin_details["id"] . "' LIMIT 1");
$get_admin_payment_details = ($q_admin_payment && mysqli_num_rows($q_admin_payment) > 0) ? mysqli_fetch_array($q_admin_payment) : ['account_name' => '', 'bank_name' => '', 'account_number' => '', 'phone_number' => '', 'amount_charged' => 0];

$q_payment_order = mysqli_query($connection_server, "SELECT * FROM sas_admin_payment_orders WHERE vendor_id='" . $get_logged_admin_details["id"] . "' LIMIT 1");
$get_admin_payment_order_details = ($q_payment_order && mysqli_num_rows($q_payment_order) > 0) ? mysqli_fetch_array($q_payment_order) : ['min_amount' => 100, 'max_amount' => 10000];

$q_purchase_limit = mysqli_query($connection_server, "SELECT * FROM sas_daily_purchase_limit WHERE vendor_id='" . $get_logged_admin_details["id"] . "' LIMIT 1");
$get_user_daily_purchase_limit_details = ($q_purchase_limit && mysqli_num_rows($q_purchase_limit) > 0) ? mysqli_fetch_array($q_purchase_limit) : ['limit_phone' => 5, 'limit_cable' => 5, 'limit_betting' => 5, 'limit_electric' => 5];

$q_min_funding = mysqli_query($connection_server, "SELECT * FROM sas_user_minimum_funding WHERE vendor_id='" . $get_logged_admin_details["id"] . "' LIMIT 1");
$get_user_minimum_funding_details = ($q_min_funding && mysqli_num_rows($q_min_funding) > 0) ? mysqli_fetch_array($q_min_funding) : ['min_amount' => 0];

$q_site_details = mysqli_query($connection_server, "SELECT * FROM sas_site_details WHERE vendor_id='" . $get_logged_admin_details["id"] . "' LIMIT 1");
$seo_defaults = [
    'site_title' => '',
    'site_desc' => '',
    'apk_download_url' => '',
    'android_app_url' => '',
    'personal_web_access' => 'optional',
    'meta_keywords' => '',
    'meta_author' => '',
    'favicon_url' => '',
    'og_image' => '',
    'ga_tracking_id' => '',
    'gtm_id' => '',
    'fb_pixel_id' => '',
    'custom_head_code' => '',
    'custom_footer_code' => '',
    'robots_txt' => '',
    'sitemap_enabled' => 1,
    'social_twitter' => '',
    'social_facebook' => '',
    'social_instagram' => '',
    'social_whatsapp' => '',
    'schema_org_type' => 'Organization',
    'schema_org_phone' => '',
    'schema_org_address' => '',
    'app_redirect_mode' => 'off'
];
if ($q_site_details && mysqli_num_rows($q_site_details) > 0) {
    $get_site_details = array_merge($seo_defaults, mysqli_fetch_array($q_site_details, MYSQLI_ASSOC));
} else {
    $get_site_details = $seo_defaults;
}


?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Account Settings | " . ($get_all_super_admin_site_details["site_title"] ?? ''), array("area" => "admin"));
?>
<link href="../assets-2/vendor/quill/quill.snow.css" rel="stylesheet">
<link href="../assets-2/vendor/quill/quill.bubble.css" rel="stylesheet">

<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "VENDOR ACCOUNT SETTINGS", "crumb" => "Home / Account Settings")); ?>
<?php echo function_exists('bc_gauth_settings_banner') ? bc_gauth_settings_banner('bc_admin_settings', $get_logged_admin_details) : ''; ?>

    <?php if (bc_is_demo_mode($connection_server)): $demo_edit_open = bc_demo_edit_unlocked(); ?>
    <div class="px-3 pt-3">
      <div class="alert <?php echo $demo_edit_open ? 'alert-success' : 'alert-warning'; ?> border-0 rounded-4 d-flex flex-wrap align-items-center justify-content-between gap-2 mb-0">
        <div class="d-flex align-items-center gap-2">
          <i class="bi <?php echo $demo_edit_open ? 'bi-unlock-fill' : 'bi-lock-fill'; ?> fs-4"></i>
          <div>
            <strong>Demo Mode</strong> — website settings are
            <?php echo $demo_edit_open ? 'unlocked for this session.' : 'read-only: you can view everything, but saving is locked.'; ?>
            <?php if (!$demo_edit_open): ?><div class="small text-muted">Only the Super Admin Demo security lock key can unlock editing.</div><?php endif; ?>
          </div>
        </div>
        <?php if ($demo_edit_open): ?>
          <form method="post" class="m-0"><?php echo bc_csrf_field(); ?><button name="demo-relock-session" class="btn btn-sm btn-outline-secondary fw-bold"><i class="bi bi-lock me-1"></i>Lock again</button></form>
        <?php else: ?>
          <form method="post" class="d-flex align-items-center gap-2 m-0"><?php echo bc_csrf_field(); ?>
            <input type="password" name="demo_unlock_key" class="form-control form-control-sm" minlength="10" style="width:220px" placeholder="Super Admin Demo lock key" required />
            <button name="demo-unlock-session" class="btn btn-sm btn-warning text-dark fw-bold"><i class="bi bi-unlock me-1"></i>Unlock editing</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>


    <?php $bc_kyc_gate = !empty($GLOBALS['bc_vendor_kyc_locked']); $bc_vkyc_st = (int)($get_logged_admin_details['kyc_status'] ?? 0); ?>
    <?php if ($bc_kyc_gate): ?>
    <div class="px-3 pt-3">
      <div class="card border-0 rounded-4 shadow-sm mb-3" style="background:linear-gradient(135deg,#0f172a 0%,#1e3a8a 100%);color:#fff;">
        <div class="card-body p-4 d-flex flex-wrap align-items-center justify-content-between gap-3">
          <div class="d-flex align-items-center gap-3">
            <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width:52px;height:52px;background:rgba(255,255,255,.15);">
              <i class="bi <?php echo $bc_vkyc_st === 1 ? 'bi-hourglass-split' : 'bi-shield-lock-fill'; ?> fs-3"></i>
            </div>
            <div>
              <div class="text-uppercase fw-bold" style="font-size:.7rem;letter-spacing:.08em;opacity:.8;">Platform Compliance Lock</div>
              <h5 class="fw-bold mb-1 text-white"><?php echo $bc_vkyc_st === 1 ? 'Vendor Compliance Under Super Admin Review' : 'Complete Vendor KYC / KYB to Unlock Admin Console'; ?></h5>
              <p class="mb-0 small" style="opacity:.88;"><?php echo $bc_vkyc_st === 1 ? 'All admin modules remain locked until Super Admin approves your compliance file.' : 'Submit your required identity and business documents below. Full dashboard access unlocks automatically upon approval.'; ?></p>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2">
            <a href="AccountSettings.php#tab-kyc" class="btn btn-light btn-sm rounded-pill fw-bold px-3"><i class="bi bi-arrow-clockwise me-1"></i>Refresh Status</a>
            <a href="/admin-logout.php" class="btn btn-outline-light btn-sm rounded-pill fw-bold px-3"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</a>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <section class="section dashboard pk-settings">
      <div class="row g-4">
        <!-- Sidebar Navigation for Settings -->
        <div class="col-lg-3">
            <div class="card shadow-sm border-0 rounded-4 sticky-top" style="top: 100px; z-index: 10;">
                <div class="card-body p-3">
                    <div class="nav nav-pills pk-settings-nav" id="v-pills-tab" role="tablist" aria-orientation="vertical">
                        <button class="nav-link <?php echo $bc_kyc_gate ? '' : 'active'; ?>" data-bs-toggle="pill" data-bs-target="#tab-branding"><i class="bi bi-palette me-2"></i> Branding & Assets</button>
                        <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-profile"><i class="bi bi-person-badge me-2"></i> Profile Info</button>
                        <button class="nav-link <?php echo $bc_kyc_gate ? 'active' : ''; ?>" data-bs-toggle="pill" data-bs-target="#tab-kyc"><i class="bi bi-shield-check me-2"></i> Vendor KYC</button>
                        <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-finance"><i class="bi bi-bank me-2"></i> Financial Settings</button>
                        <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-security"><i class="bi bi-lock me-2"></i> Security & Keys</button>
                        <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-developer"><i class="bi bi-code-slash me-2"></i> Developer Tools</button>
                    </div>
                </div>
            </div>

            <div class="card shadow-sm border-0 rounded-4 mt-4">
                <div class="card-body p-4 text-center">
                    <div class="bg-primary bg-opacity-10 text-dark-primary rounded-circle d-flex align-items-center justify-content-center mx-auto mb-3" style="width: 60px; height: 60px;">
                        <i class="bi bi-gift-fill fs-3"></i>
                    </div>
                    <h6 class="fw-bold">Gift Card Store</h6>
                    <p class="small text-muted">Configure and install products for your gift card marketplace.</p>
                    <a href="GiftCardSetup.php" class="btn btn-primary w-100 rounded-pill btn-sm">Manage Store</a>
                </div>
            </div>
        </div>

        <!-- Settings Content -->
        <div class="col-lg-9">
            <div class="tab-content" id="v-pills-tabContent">

                <!-- Branding Tab -->
                <div class="tab-pane fade <?php echo $bc_kyc_gate ? '' : 'show active'; ?>" id="tab-branding">
                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Branding & Theme</h5></div>
                        <div class="card-body p-4">
                            <form method="post" enctype="multipart/form-data"><?php echo bc_csrf_field(); ?>
                                <div class="row g-4 align-items-center mb-4">
                                    <div class="col-md-3 text-center">
                                        <?php if(file_exists(__DIR__ . "/../uploaded-image/" . bc_vendor_asset_key() . "_logo.png")): ?>
                                            <img src="<?php echo $web_http_host; ?>/uploaded-image/<?php echo htmlspecialchars(bc_vendor_asset_key(), ENT_QUOTES, 'UTF-8'); ?>_logo.png" class="img-fluid rounded border p-2 bg-light mb-2" style="max-height: 100px;"/>
                                        <?php else: ?><div class="bg-light rounded border p-4 mb-2 small text-muted">No Logo</div><?php endif; ?>
                                    </div>
                                    <div class="col-md-9">
                                        <label class="form-label small fw-bold text-muted">WEBSITE LOGO (PNG/JPG)</label>
                                        <div class="input-group">
                                            <input name="logo" type="file" class="form-control" accept=".png,.jpg,.jpeg" required>
                                            <button name="change-logo" class="btn btn-primary fw-bold px-4" type="submit">Upload</button>
                                        </div>
                                    </div>
                                </div>
                            </form>
                            <hr class="my-4 opacity-50">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <?php
                                    $q = mysqli_query($connection_server, "SELECT * FROM sas_vendor_style_templates WHERE vendor_id='".$get_logged_admin_details["id"]."'");
                                    $current_theme = mysqli_fetch_assoc($q);
                                ?>
                                <div class="row g-4">
                                    <div class="col-md-8">
                                        <label class="form-label small fw-bold text-muted">SELECT LANDING PAGE TEMPLATE</label>
                                        <select name="template-name" class="form-select rounded-3 mb-3">
                                            <?php $active_tmpl = !empty($current_theme['template_name']) ? $current_theme['template_name'] : 'bc-style-template-meridian-1.css';
                                            foreach($style_templates as $tmpl):
                                                $selected = ($active_tmpl == $tmpl) ? 'selected' : '';
                                                $suffix = ($tmpl === "bc-style-template-meridian-1.css") ? " &#8212; MERIDIAN-1 (DEFAULT)" : (($tmpl === "bc-style-template-6.css") ? " &#8212; PLATE" : "");
                                            ?>
                                                <option value="<?php echo $tmpl; ?>" <?php echo $selected; ?>><?php echo str_replace(".css", "", strtoupper($tmpl)) . $suffix; ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-bold text-muted">PRIMARY THEME COLOR</label>
                                        <input type="color" name="primary-color" value="<?php echo $current_theme['primary_color'] ?? '#287bff'; ?>" class="form-control form-control-color w-100 rounded-3 mb-1" title="Choose your primary color">
                                        <div class="form-text small text-muted">Controls your website template, admin panel, user portal, auth pages &amp; mobile apps.</div>
                                    </div>
                                </div>
                                <button name="update-theme" class="btn btn-primary px-5 rounded-pill fw-bold">Save Custom Branding</button>
                            </form>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Max Daily Tx Per ID (Service Abuse Limits)</h5></div>
                        <div class="card-body p-4">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MAX DAILY PER PHONE (AIRTIME/DATA)</label>
                                        <input name="limit-phone" type="number" value="<?php echo $get_user_daily_purchase_limit_details['limit_phone'] ?? $get_user_daily_purchase_limit_details['limit'] ?? 5; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MAX DAILY PER CABLE IUC</label>
                                        <input name="limit-cable" type="number" value="<?php echo $get_user_daily_purchase_limit_details['limit_cable'] ?? 5; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MAX DAILY PER BETTING ID</label>
                                        <input name="limit-betting" type="number" value="<?php echo $get_user_daily_purchase_limit_details['limit_betting'] ?? 5; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MAX DAILY PER ELECTRIC METER</label>
                                        <input name="limit-electric" type="number" value="<?php echo $get_user_daily_purchase_limit_details['limit_electric'] ?? 5; ?>" class="form-control" required />
                                    </div>
                                </div>
                                <button name="update-daily-purchase-limit-details" class="btn btn-primary mt-4 px-5 rounded-pill fw-bold">Update Limits</button>
                            </form>
                        </div>
                    </div>

                    <!-- Premium Per-Vendor SEO & Custom Code Suite -->
                    <div class="card shadow-sm border-0 rounded-4">
                        <div class="card-header bg-white py-3 border-0">
                            <h5 class="fw-bold mb-0 text-primary d-flex align-items-center">
                                <i class="bi bi-search me-2"></i> SEO, Analytics & Custom Code Control Suite
                            </h5>
                        </div>
                        <div class="card-body p-4">
                            <ul class="nav nav-tabs nav-tabs-buffered mb-4" id="seoTabs" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link active fw-bold small" id="seo-basic-tab" data-bs-toggle="tab" data-bs-target="#seo-basic" type="button" role="tab"><i class="bi bi-globe me-1"></i> Basic SEO</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link fw-bold small" id="seo-social-tab" data-bs-toggle="tab" data-bs-target="#seo-social" type="button" role="tab"><i class="bi bi-share me-1"></i> Social & OG</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link fw-bold small" id="seo-analytics-tab" data-bs-toggle="tab" data-bs-target="#seo-analytics" type="button" role="tab"><i class="bi bi-graph-up me-1"></i> Analytics & Pixels</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link fw-bold small" id="seo-code-tab" data-bs-toggle="tab" data-bs-target="#seo-code" type="button" role="tab"><i class="bi bi-code me-1"></i> Injected Code</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link fw-bold small" id="seo-sitemap-tab" data-bs-toggle="tab" data-bs-target="#seo-sitemap" type="button" role="tab"><i class="bi bi-map me-1"></i> Sitemap & Robots</button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link fw-bold small" id="seo-schema-tab" data-bs-toggle="tab" data-bs-target="#seo-schema" type="button" role="tab"><i class="bi bi-diagram-3 me-1"></i> Schema.org</button>
                                </li>
                            </ul>
                            
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="tab-content" id="seoTabsContent">
                                    
                                    <!-- 1. Basic SEO -->
                                    <div class="tab-pane fade show active" id="seo-basic" role="tabpanel">
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">SITE TITLE</label>
                                            <input name="site-title" type="text" value="<?php echo htmlspecialchars($get_site_details['site_title'] ?? ''); ?>" class="form-control rounded-3" placeholder="Enter your website business name" required />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">META DESCRIPTION (SEO)</label>
                                            <textarea name="site-desc" class="form-control rounded-3" rows="3" placeholder="Write a catchy 150-160 character description of your fintech..." required><?php echo htmlspecialchars($get_site_details['site_desc'] ?? ''); ?></textarea>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">META KEYWORDS (COMMA-SEPARATED)</label>
                                            <input name="meta-keywords" type="text" value="<?php echo htmlspecialchars($get_site_details['meta_keywords'] ?? ''); ?>" class="form-control rounded-3" placeholder="vtu, bill payments, data recharge, airtime to cash" />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">META AUTHOR</label>
                                            <input name="meta-author" type="text" value="<?php echo htmlspecialchars($get_site_details['meta_author'] ?? ''); ?>" class="form-control rounded-3" placeholder="Philmore Codes" />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">CUSTOM FAVICON URL</label>
                                            <input name="favicon-url" type="url" value="<?php echo htmlspecialchars($get_site_details['favicon_url'] ?? ''); ?>" class="form-control rounded-3" placeholder="https://example.com/assets/favicon.ico" />
                                            <div class="form-text small text-muted">Favicon URL. If left empty, the uploaded site logo will be used as a favicon automatically.</div>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted" for="apk-download-url-input">ANDROID APP DOWNLOAD URL</label>
                                            <input id="apk-download-url-input" name="apk-download-url" type="url" value="<?php echo htmlspecialchars($get_site_details['apk_download_url'] ?? ''); ?>" class="form-control rounded-3" placeholder="https://example.com/app.apk or Google Play link" />
                                            <div class="form-text small text-muted">Leave blank to hide the Download App button on the landing page.</div>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted" for="app-redirect-mode-input">APP REDIRECT MODE</label>
                                            <select id="app-redirect-mode-input" name="app-redirect-mode" class="form-select rounded-3">
                                                <option value="off" <?php echo (($get_site_details['app_redirect_mode'] ?? 'off') === 'off') ? 'selected' : ''; ?>>Off — No prompt or redirect</option>
                                                <option value="prompt" <?php echo (($get_site_details['app_redirect_mode'] ?? '') === 'prompt') ? 'selected' : ''; ?>>Prompt — Let users choose (recommended)</option>
                                                <option value="force" <?php echo (($get_site_details['app_redirect_mode'] ?? '') === 'force') ? 'selected' : ''; ?>>Force — Redirect only with App-only access</option>
                                            </select>
                                            <div class="form-text small text-muted">Choose how visitors are directed to your App Download URL above. "Prompt" lets users decide to install the app or keep using the website.</div>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted" for="personal-web-access">PERSONAL ACCOUNT ACCESS</label>
                                            <select id="personal-web-access" name="personal-web-access" class="form-select rounded-3">
                                                <option value="optional" <?php echo (($get_site_details['personal_web_access'] ?? 'optional') === 'optional') ? 'selected' : ''; ?>>App or Website — user choice (recommended during testing)</option>
                                                <option value="app_only" <?php echo (($get_site_details['personal_web_access'] ?? '') === 'app_only') ? 'selected' : ''; ?>>App only — require personal accounts to use the app</option>
                                            </select>
                                            <div class="form-text small text-muted mb-3">Choose App or Website to keep website transactions available. Saving an app link alone never forces the app. This does not disable the app or bypass security, KYC or payment holds. Business accounts remain website-only. Optional mode also prevents a forced landing redirect.</div>
                                            <label class="form-label small fw-bold text-muted" for="android-app-url-input">ANDROID APP URL</label>
                                            <input id="android-app-url-input" name="android-app-url" type="text" inputmode="url" value="<?php echo htmlspecialchars($get_site_details['android_app_url'] ?? ''); ?>" class="form-control rounded-3" placeholder="https://play.google.com/store/apps/details?id=... or /downloads/app.apk" />
                                            <div class="form-text small text-muted">
                                                Independent of the download URL above. <strong>Personal</strong> accounts are sent here after signing in only when App only is selected. App or Website keeps website access available even when this link is saved.
                                                <strong>Business</strong> accounts always stay on the website and are never redirected. Use https:// (http://localhost is allowed for staging) or a path beginning with <code>/</code>.
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <!-- 2. Social & OG -->
                                    <div class="tab-pane fade" id="seo-social" role="tabpanel">
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">OPEN GRAPH SHARE IMAGE URL</label>
                                            <input name="og-image" type="url" value="<?php echo htmlspecialchars($get_site_details['og_image'] ?? ''); ?>" class="form-control rounded-3" placeholder="https://example.com/assets/banner.jpg" />
                                            <div class="form-text small text-muted">Recommended dimension: 1200x630px. If left empty, site logo will be used.</div>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">TWITTER/X HANDLE</label>
                                            <div class="input-group">
                                                <span class="input-group-text">@</span>
                                                <input name="social-twitter" type="text" value="<?php echo htmlspecialchars(ltrim($get_site_details['social_twitter'] ?? '', '@')); ?>" class="form-control rounded-3" placeholder="MyBrand" />
                                            </div>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">FACEBOOK PAGE URL</label>
                                            <input name="social-facebook" type="url" value="<?php echo htmlspecialchars($get_site_details['social_facebook'] ?? ''); ?>" class="form-control rounded-3" placeholder="https://facebook.com/MyBrand" />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">INSTAGRAM PROFILE URL</label>
                                            <input name="social-instagram" type="url" value="<?php echo htmlspecialchars($get_site_details['social_instagram'] ?? ''); ?>" class="form-control rounded-3" placeholder="https://instagram.com/MyBrand" />
                                        </div>
                                    </div>

                                    <!-- 3. Analytics & Pixels -->
                                    <div class="tab-pane fade" id="seo-analytics" role="tabpanel">
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">GOOGLE ANALYTICS (GA4) MEASUREMENT ID</label>
                                            <input name="ga-tracking-id" type="text" value="<?php echo htmlspecialchars($get_site_details['ga_tracking_id'] ?? ''); ?>" class="form-control rounded-3" placeholder="G-XXXXXXXXXX" />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">GOOGLE TAG MANAGER (GTM) CONTAINER ID</label>
                                            <input name="gtm-id" type="text" value="<?php echo htmlspecialchars($get_site_details['gtm_id'] ?? ''); ?>" class="form-control rounded-3" placeholder="GTM-XXXXXXX" />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">FACEBOOK/META PIXEL ID</label>
                                            <input name="fb-pixel-id" type="text" value="<?php echo htmlspecialchars($get_site_details['fb_pixel_id'] ?? ''); ?>" class="form-control rounded-3" placeholder="123456789012345" />
                                        </div>
                                    </div>
                                    
                                    <!-- 4. Injected Code -->
                                    <div class="tab-pane fade" id="seo-code" role="tabpanel">
                                        <div class="alert alert-warning border-0 rounded-4 d-flex align-items-center mb-3">
                                            <i class="bi bi-exclamation-triangle-fill fs-3 me-3"></i>
                                            <div class="small">
                                                <strong>Security Warning:</strong> Only paste code from trusted analytics, chat services, or pixel suppliers. Avoid scripts you do not understand.
                                            </div>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">CUSTOM HEADER INJECTION CODE (INSIDE &lt;head&gt;)</label>
                                            <textarea name="custom-head-code" class="form-control rounded-3 font-monospace" rows="5" style="font-size:0.85rem;" placeholder="<!-- Custom head scripts, verification tags, CSS styles -->"><?php echo htmlspecialchars($get_site_details['custom_head_code'] ?? ''); ?></textarea>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">CUSTOM FOOTER INJECTION CODE (BEFORE &lt;/body&gt;)</label>
                                            <textarea name="custom-footer-code" class="form-control rounded-3 font-monospace" rows="5" style="font-size:0.85rem;" placeholder="<!-- Live Chat widgets, popup widgets, custom tracking footer script -->"><?php echo htmlspecialchars($get_site_details['custom_footer_code'] ?? ''); ?></textarea>
                                        </div>
                                    </div>
                                    
                                    <!-- 5. Sitemap & Robots -->
                                    <div class="tab-pane fade" id="seo-sitemap" role="tabpanel">
                                        <?php
                                            $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https://' : 'http://';
                                            $sitemap_url = $protocol . $_SERVER['HTTP_HOST'] . '/sitemap.xml';
                                            $robots_url = $protocol . $_SERVER['HTTP_HOST'] . '/robots.txt';
                                        ?>
                                        <div class="row g-4 mb-4">
                                            <div class="col-md-6">
                                                <div class="p-3 border rounded-3 bg-light">
                                                    <h6 class="fw-bold"><i class="bi bi-file-earmark-code me-1 text-primary"></i> XML Sitemap</h6>
                                                    <p class="small text-muted mb-2">Automated SEO sitemap that updates dynamically.</p>
                                                    <div class="input-group input-group-sm">
                                                        <input type="text" class="form-control" value="<?php echo $sitemap_url; ?>" readonly id="sitemap-url-box">
                                                        <button class="btn btn-primary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('sitemap-url-box').value); alert('Copied Sitemap URL!');">Copy</button>
                                                        <a href="/sitemap.xml" target="_blank" class="btn btn-outline-secondary"><i class="bi bi-box-arrow-up-right"></i></a>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="p-3 border rounded-3 bg-light">
                                                    <h6 class="fw-bold"><i class="bi bi-robot me-1 text-success"></i> robots.txt</h6>
                                                    <p class="small text-muted mb-2">Directives for SEO search engine crawlers.</p>
                                                    <div class="input-group input-group-sm">
                                                        <input type="text" class="form-control" value="<?php echo $robots_url; ?>" readonly id="robots-url-box">
                                                        <button class="btn btn-success" type="button" onclick="navigator.clipboard.writeText(document.getElementById('robots-url-box').value); alert('Copied robots.txt URL!');">Copy</button>
                                                        <a href="/robots.txt" target="_blank" class="btn btn-outline-secondary"><i class="bi bi-box-arrow-up-right"></i></a>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <div class="form-check form-switch mb-3">
                                            <input class="form-check-input" type="checkbox" name="sitemap-enabled" id="sitemap-enabled-switch" <?php echo ($get_site_details['sitemap_enabled'] == 1) ? 'checked' : ''; ?>>
                                            <label class="form-check-label fw-bold small" for="sitemap-enabled-switch">ENABLE DYNAMIC XML SITEMAP</label>
                                        </div>
                                        
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">CUSTOM ROBOTS.TXT CONTENT</label>
                                            <textarea name="robots-txt" class="form-control rounded-3 font-monospace" rows="5" style="font-size:0.85rem;" placeholder="User-agent: *&#10;Allow: /&#10;Disallow: /bc-admin/"><?php echo htmlspecialchars($get_site_details['robots_txt'] ?? ''); ?></textarea>
                                            <div class="form-text small text-muted">Leave empty to use recommended default robots directives. Use {sitemap_url} as placeholder to link sitemap dynamically.</div>
                                        </div>
                                    </div>
                                    
                                    <!-- 6. Schema.org -->
                                    <div class="tab-pane fade" id="seo-schema" role="tabpanel">
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">BUSINESS TYPE (SCHEMA.ORG)</label>
                                            <select name="schema-org-type" class="form-select rounded-3">
                                                <option value="Organization" <?php echo ($get_site_details['schema_org_type'] === 'Organization') ? 'selected' : ''; ?>>Organization</option>
                                                <option value="LocalBusiness" <?php echo ($get_site_details['schema_org_type'] === 'LocalBusiness') ? 'selected' : ''; ?>>Local Business</option>
                                                <option value="FinancialService" <?php echo ($get_site_details['schema_org_type'] === 'FinancialService') ? 'selected' : ''; ?>>Financial Service</option>
                                                <option value="Store" <?php echo ($get_site_details['schema_org_type'] === 'Store') ? 'selected' : ''; ?>>Store / Merchant</option>
                                            </select>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">SUPPORT PHONE NUMBER</label>
                                            <input name="schema-org-phone" type="text" value="<?php echo htmlspecialchars($get_site_details['schema_org_phone'] ?? ''); ?>" class="form-control rounded-3" placeholder="+2348000000000" />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">BUSINESS PHYSICAL ADDRESS</label>
                                            <input name="schema-org-address" type="text" value="<?php echo htmlspecialchars($get_site_details['schema_org_address'] ?? ''); ?>" class="form-control rounded-3" placeholder="No 123 fintech avenue, Lagos, Nigeria" />
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="mt-4 pt-3 border-top">
                                    <button name="update-site-details" class="btn btn-primary px-5 rounded-pill fw-bold" type="submit">
                                        <i class="bi bi-check-circle me-1"></i> Save SEO & Integration Settings
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">User Account Upgrade Prices</h5></div>
                        <div class="card-body p-4">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="row g-3">
                                    <?php
                                    $account_type_array = array(1 => "Smart User", 2 => "Smart Reseller", 3 => "Smart API");
                                    foreach ($account_type_array as $type_id => $type_name) {
                                        $get_price = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT price FROM sas_user_upgrade_price WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && account_type='$type_id'"));
                                        echo '
                                        <div class="col-md-4">
                                            <label class="form-label small fw-bold text-uppercase">' . $type_name . ' Price (₦)</label>
                                            <input type="hidden" name="level-id[]" value="' . $type_id . '">
                                            <input name="level-price[]" type="number" value="' . ($get_price['price'] ?? 0) . '" class="form-control" required />
                                        </div>';
                                    }
                                    ?>
                                </div>
                                <button name="update-upgrade-details" class="btn btn-primary mt-4 px-5 rounded-pill fw-bold">Update Upgrade Prices</button>
                            </form>
                        </div>
                    </div>

                </div>

                <!-- Profile Tab -->
                <div class="tab-pane fade" id="tab-profile">
                    <div class="card shadow-sm border-0 rounded-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Personal Information</h5></div>
                        <div class="card-body p-4">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">First Name</label>
                                        <input name="first" type="text" value="<?php echo $get_logged_admin_details['firstname']; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">Last Name</label>
                                        <input name="last" type="text" value="<?php echo $get_logged_admin_details['lastname']; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label small fw-bold">Home Address</label>
                                        <input name="address" type="text" value="<?php echo $get_logged_admin_details['home_address']; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">Phone Number</label>
                                        <input name="phone" type="text" value="<?php echo $get_logged_admin_details['phone_number']; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">Website Domain</label>
                                        <input type="text" value="<?php echo $get_logged_admin_details['website_url']; ?>" class="form-control bg-light" readonly />
                                    </div>
                                </div>
                                <button name="update-profile" class="btn btn-primary mt-4 px-5 rounded-pill fw-bold">Save Changes</button>
                            </form>
                            <hr class="my-5">
                            <h5 class="fw-bold mb-3">Change Account Password</h5>
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="row g-3">
                                    <div class="col-md-4"><input name="old-pass" type="password" placeholder="Old Password" class="form-control" required /></div>
                                    <div class="col-md-4"><input name="new-pass" type="password" placeholder="New Password" class="form-control" required /></div>
                                    <div class="col-md-4"><input name="con-new-pass" type="password" placeholder="Confirm New" class="form-control" required /></div>
                                </div>
                                <button name="change-password" class="btn btn-outline-danger mt-3 px-5 rounded-pill fw-bold">Update Password</button>
                            </form>
                            <?php if (function_exists('bc_password_change_required') && bc_password_change_required($get_logged_admin_details)): ?>
                            <div class="alert alert-danger rounded-4 mt-4"><i class="bi bi-exclamation-triangle-fill me-2"></i><strong>Password change required.</strong> Set a new password above before using other admin pages.</div>
                            <?php endif; ?>
                            <hr class="my-5">
                            <h5 class="fw-bold mb-3"><i class="bi bi-phone-lock me-2 text-primary"></i>Authenticator App (2FA)</h5>
                            <?php
                            $sec29_q = mysqli_query($connection_server, "SELECT two_factor_type, totp_secret FROM sas_vendors WHERE id='" . (int)$get_logged_admin_details['id'] . "' LIMIT 1");
                            $sec29_row = $sec29_q ? mysqli_fetch_assoc($sec29_q) : array('two_factor_type' => 'none', 'totp_secret' => '');
                            $sec29_state = (string)($sec29_row['two_factor_type'] ?? 'none');
                            ?>
                            <?php if ($sec29_state === 'totp'): ?>
                                <p class="small text-success fw-bold">Enabled — approvals require this code with your Security PIN.</p>
                                <form method="post" class="row g-2 align-items-end"><?php echo bc_csrf_field(); ?>
                                    <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                                    <div class="col-md-4"><input name="pin" type="password" maxlength="4" pattern="[0-9]{4}" class="form-control" placeholder="Security PIN" inputmode="numeric" required /></div>
                                    <div class="col-md-4"><button name="totp-disable" type="submit" class="btn btn-outline-danger rounded-pill fw-bold" onclick="return confirm('Disable authenticator protection?')">Disable authenticator</button></div>
                                </form>
                            <?php else: ?>
<?php bc_totp_setup_widget(); ?>
<?php endif; ?>

                        </div>
                    </div>
                </div>

                <!-- KYC Tab -->
                <div class="tab-pane fade <?php echo !empty($bc_kyc_gate) ? 'show active' : ''; ?>" id="tab-kyc">
                    <div class="card shadow-sm border-0 rounded-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Vendor Verification</h5></div>
                        <div class="card-body p-4">
                            <?php
                            $admin_identity_provider = getIdentityProvider($get_logged_admin_details["id"]);
                            $provider_labels = ['monnify' => 'Monnify', 'prembly' => 'Prembly (IdentityPass)', 'dojah' => 'Dojah', 'qoreid' => 'QoreID (VerifyMe)', 'smileid' => 'Smile ID', 'localhost' => 'Local Marketplace'];
                            $provider_label = $provider_labels[$admin_identity_provider] ?? ucwords($admin_identity_provider);
                            ?>
                            <div class="alert alert-info border-0 rounded-4 d-flex align-items-center mb-4">
                                <i class="bi bi-info-circle-fill fs-3 me-3"></i>
                                <div class="small">Charges: BVN Verification (₦30), NIN Verification (₦100). Identity provider: <strong><?php echo htmlspecialchars($provider_label); ?></strong>. Name matching is applied on verification.</div>
                            </div>
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="row g-3 mb-4">
                                    <?php if ($admin_identity_provider === 'monnify'): ?>
                                    <div class="col-md-6" id="bank-code-wrap">
                                        <label class="form-label small fw-bold">Settlement Bank <span class="text-muted small">(required for Monnify BVN)</span></label>
                                        <select name="bank-code" class="form-select" id="bank-code-select">
                                            <option value="">Choose Bank...</option>
                                            <?php
                                            $get_monnify_access_token_2 = json_decode(getVendorMonnifyAccessToken(), true);
                                            if ($get_monnify_access_token_2["status"] == "success") {
                                                $get_monnify_bank_lists = json_decode(getMonnifyBanks($get_monnify_access_token_2["token"]), true);
                                                if ($get_monnify_bank_lists["status"] == "success") {
                                                    foreach ($get_monnify_bank_lists["banks"] as $bank) {
                                                        $selected = ($bank["code"] == $get_logged_admin_details["bank_code"]) ? "selected" : "";
                                                        echo '<option value="' . $bank["code"] . '" '.$selected.'>' . $bank["name"] . '</option>';
                                                    }
                                                }
                                            }
                                            ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6" id="account-number-wrap">
                                        <label class="form-label small fw-bold">Account Number <span class="text-muted small">(required for Monnify BVN)</span></label>
                                        <input name="account-number" type="text" value="<?php echo $get_logged_admin_details['account_number']; ?>" class="form-control" id="account-number-input" />
                                    </div>
                                    <?php else: ?>
                                    <input type="hidden" name="bank-code" value="" />
                                    <input type="hidden" name="account-number" value="" />
                                    <?php endif; ?>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">ID Type</label>
                                        <select name="verification-type" class="form-select" id="verification-type-select" required>
                                            <option value="1">BVN (Bank Verification Number)</option>
                                            <option value="2">NIN (National Identity Number)</option>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">ID Number</label>
                                        <input name="bvnnin" type="text" class="form-control" placeholder="Enter 11 digit number" required />
                                    </div>
                                </div>
                                <button name="update-verification" class="btn btn-primary px-5 rounded-pill fw-bold">Submit KYC</button>
                            </form>
                            <?php
                            // §33: enhanced vendor compliance (documents + platform review).
                            if (function_exists('bc_vendor_kyc_ensure_schema')) bc_vendor_kyc_ensure_schema();
                            $vkyc_status = (int)($get_logged_admin_details['kyc_status'] ?? 0);
                            $vkyc_labels = [0 => 'Unverified', 1 => 'Under review', 2 => 'Verified', 3 => 'Rejected'];
                            $vkyc_badges = [0 => 'secondary', 1 => 'warning', 2 => 'success', 3 => 'danger'];
                            $vkyc_required = function_exists('bc_vendor_kyc_required_checks') ? bc_vendor_kyc_required_checks() : [];
                            $vkyc_pending = function_exists('bc_vendor_kyc_pending') ? bc_vendor_kyc_pending($get_logged_admin_details, $vkyc_required) : [];
                            $vkyc_check_labels = ['bvn' => 'BVN', 'nin' => 'NIN', 'govt_id' => 'Government ID', 'selfie' => 'Live photo (selfie)', 'liveliness_picture' => 'Live photo (selfie)', 'liveliness_video' => 'Liveliness video', 'proof_of_address' => 'Proof of address', 'business_registration' => 'KYB: Business registration / CAC', 'beneficial_ownership' => 'KYB: Beneficial ownership'];
                            $vkyc_docs = [];
                            $vkyc_uploaded_types = [];
                            $vkyc_dq = mysqli_query($connection_server, "SELECT * FROM sas_vendor_kyc_documents WHERE vendor_id='" . (int)$get_logged_admin_details['id'] . "' ORDER BY submitted_at DESC");
                            while ($vkyc_dq && ($vkyc_dr = mysqli_fetch_assoc($vkyc_dq))) {
                                $vkyc_docs[] = $vkyc_dr;
                                if (in_array((string)($vkyc_dr['status'] ?? ''), ['pending', 'approved'], true)) {
                                    $vkyc_uploaded_types[(string)$vkyc_dr['doc_type']] = true;
                                }
                            }
                            ?>
                            <hr class="my-4">
                            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                                <h6 class="fw-bold mb-0">Compliance Documents (Enhanced KYC)</h6>
                                <span class="badge bg-<?php echo $vkyc_badges[$vkyc_status] ?? 'secondary'; ?> px-3 py-2"><?php echo $vkyc_labels[$vkyc_status] ?? 'Unknown'; ?></span>
                            </div>
                            <?php if ($vkyc_status === 3 && !empty($get_logged_admin_details['kyc_reject_reason'])): ?>
                            <div class="alert alert-danger rounded-4 small">Your last submission was rejected: <strong><?php echo htmlspecialchars((string)$get_logged_admin_details['kyc_reject_reason'], ENT_QUOTES, 'UTF-8'); ?></strong>. Please correct it and resubmit.</div>
                            <?php elseif ($vkyc_status === 1): ?>
                            <div class="alert alert-warning rounded-4 small mb-3">Your compliance file is complete and <strong>waiting for super-admin review</strong>. Dashboard access unlocks automatically once it is approved.</div>
                            <?php elseif ($vkyc_status === 2): ?>
                            <div class="alert alert-success rounded-4 small mb-3">Your compliance verification is approved.</div>
                            <?php endif; ?>
                            <?php if ($vkyc_required): ?>
                            <ul class="list-group rounded-4 mb-4">
                                <?php foreach ($vkyc_required as $vkyc_check): $vkyc_done = !in_array($vkyc_check, $vkyc_pending, true); ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    <span><?php echo htmlspecialchars($vkyc_check_labels[$vkyc_check] ?? ucwords(str_replace('_', ' ', $vkyc_check)), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if ($vkyc_done): ?><span class="badge bg-success">Provided</span><?php else: ?><span class="badge bg-danger">Required</span><?php endif; ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                            <form method="post" enctype="multipart/form-data" data-kyc-wizard="vendor-kyc" novalidate><?php echo bc_csrf_field(); ?>
                                <?php
                                    $v_req_govt_id = in_array('govt_id', $vkyc_pending, true);
                                    $v_req_selfie  = in_array('liveliness_picture', $vkyc_pending, true);
                                    $v_req_poa     = in_array('proof_of_address', $vkyc_pending, true);
                                    $v_req_video   = in_array('liveliness_video', $vkyc_pending, true);
                                    $v_done_govt_id = !empty($vkyc_uploaded_types['govt_id']);
                                    $v_done_selfie  = !empty($vkyc_uploaded_types['selfie']) || !empty($vkyc_uploaded_types['liveliness_picture']);
                                    $v_done_poa     = !empty($vkyc_uploaded_types['proof_of_address']);
                                    $v_done_video   = !empty($vkyc_uploaded_types['liveliness_video']);
                                    $GLOBALS['bc_live_capture_required_fields'] = [
                                        'selfie'           => $v_req_selfie,
                                        'liveliness_video' => $v_req_video,
                                    ];
                                ?>
                                <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="govt_id" data-step-label="Government ID" data-step-done="<?php echo $v_done_govt_id ? '1' : '0'; ?>">
                                    <label class="form-label small fw-bold">Government ID (photo or PDF, max 8 MB)<?php echo $v_done_govt_id ? ' <span class="badge bg-success ms-1">Uploaded</span>' : ($v_req_govt_id ? ' <span class="text-danger">*</span>' : ''); ?></label>
                                    <input type="file" name="govt_id" accept="image/*,application/pdf" class="form-control rounded-3"<?php echo $v_req_govt_id ? ' data-kyc-required="1"' : ''; ?>>
                                </div>
                                <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="selfie" data-step-label="Live Selfie (Auto)" data-step-done="<?php echo $v_done_selfie ? '1' : '0'; ?>">
                                    <label class="form-label small fw-bold">Live Photo / Selfie (auto-captures when face is clear, max 512 KB)<?php echo $v_done_selfie ? ' <span class="badge bg-success ms-1">Uploaded</span>' : ($v_req_selfie ? ' <span class="text-danger">*</span>' : ''); ?></label>
                                    <?php bc_live_capture_widget('selfie'); ?>
                                </div>
                                <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="proof_of_address" data-step-label="Proof of Address" data-step-done="<?php echo $v_done_poa ? '1' : '0'; ?>">
                                    <label class="form-label small fw-bold">Proof of Address (photo or PDF, max 8 MB)<?php echo $v_done_poa ? ' <span class="badge bg-success ms-1">Uploaded</span>' : ($v_req_poa ? ' <span class="text-danger">*</span>' : ''); ?></label>
                                    <input type="file" name="proof_of_address" accept="image/*,application/pdf" class="form-control rounded-3"<?php echo $v_req_poa ? ' data-kyc-required="1"' : ''; ?>>
                                </div>
                                <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="liveliness_video" data-step-label="Live Video (Say HI)" data-step-done="<?php echo $v_done_video ? '1' : '0'; ?>">
                                    <label class="form-label small fw-bold">Live Video — look at camera and say &ldquo;HI&rdquo; (max 3 MB)<?php echo $v_done_video ? ' <span class="badge bg-success ms-1">Uploaded</span>' : ($v_req_video ? ' <span class="text-danger">*</span>' : ''); ?></label>
                                    <?php bc_live_capture_widget('liveliness_video', true); ?>
                                </div>
                                <div class="mt-3"><label class="form-label">KYB: Business registration / CAC (image or PDF, max 8 MB)<?php echo !empty($vkyc_uploaded_types['business_registration']) ? ' <span class="badge bg-success ms-1">Uploaded</span>' : ''; ?></label><input type="file" name="business_registration" accept="image/*,application/pdf" class="form-control"></div>
                                <div class="mt-3"><label class="form-label">KYB: Beneficial ownership document (image or PDF, max 8 MB)<?php echo !empty($vkyc_uploaded_types['beneficial_ownership']) ? ' <span class="badge bg-success ms-1">Uploaded</span>' : ''; ?></label><input type="file" name="beneficial_ownership" accept="image/*,application/pdf" class="form-control"></div>
                                <p class="small text-muted">Business evidence is reviewed by platform compliance. Uploading does not prove registration or grant financial product eligibility.</p>
                                <button type="submit" name="upload-vendor-kyc-doc" value="1" class="btn btn-outline-primary px-5 rounded-pill fw-bold mt-3">Upload Documents</button>
                            </form>
                            <script src="../asset/bc-kyc-wizard.js" defer></script>
                            <?php if ($vkyc_docs): ?>
                            <div class="table-responsive mt-4">
                                <table class="table table-sm align-middle">
                                    <thead><tr><th>Document</th><th>Submitted</th><th>Status</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($vkyc_docs as $vkyc_doc): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($vkyc_check_labels[$vkyc_doc['doc_type']] ?? $vkyc_doc['doc_type'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars((string)$vkyc_doc['submitted_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><span class="badge bg-<?php echo $vkyc_doc['status'] === 'approved' ? 'success' : ($vkyc_doc['status'] === 'rejected' ? 'danger' : 'warning'); ?>"><?php echo htmlspecialchars(ucfirst((string)$vkyc_doc['status']), ENT_QUOTES, 'UTF-8'); ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>
                            <?php if ($admin_identity_provider === 'monnify'): ?>
                            <script>
                            (function(){
                                var vtsel = document.getElementById('verification-type-select');
                                var bankWrap = document.getElementById('bank-code-wrap');
                                var accWrap  = document.getElementById('account-number-wrap');
                                var bankSel  = document.getElementById('bank-code-select');
                                var accInput = document.getElementById('account-number-input');
                                function toggle(){
                                    var isBvn = (vtsel.value == '1');
                                    bankWrap.style.display = isBvn ? '' : 'none';
                                    accWrap.style.display  = isBvn ? '' : 'none';
                                    if(bankSel)  bankSel.required  = isBvn;
                                    if(accInput) accInput.required = isBvn;
                                }
                                vtsel.addEventListener('change', toggle);
                                toggle();
                            })();
                            </script>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Financial Tab -->
                <div class="tab-pane fade" id="tab-finance">
                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Payment Order Limits</h5></div>
                        <div class="card-body p-4">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MINIMUM FUNDING (₦)</label>
                                        <input name="min" type="number" value="<?php echo $get_admin_payment_order_details['min_amount']; ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MAXIMUM FUNDING (₦)</label>
                                        <input name="max" type="number" value="<?php echo $get_admin_payment_order_details['max_amount']; ?>" class="form-control" required />
                                    </div>
                                </div>
                                <button name="update-payment-order-details" class="btn btn-primary mt-4 px-5 rounded-pill fw-bold">Save Limits</button>
                            </form>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Withdrawal Settings</h5></div>
                        <div class="card-body p-4">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <?php $global_min = (float)getSuperAdminOption('default_min_withdrawal', 1000); ?>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MIN WITHDRAWAL (₦) - Min <?php echo number_format($global_min); ?></label>
                                        <input name="min_with" type="number" min="<?php echo $global_min; ?>" value="<?php echo $get_logged_admin_details['min_withdrawal_amount'] ?? $global_min; ?>" class="form-control" readonly />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">MAX WITHDRAWAL (₦)</label>
                                        <input name="max_with" type="number" value="<?php echo $get_logged_admin_details['max_withdrawal_amount'] ?? 50000; ?>" class="form-control" readonly />
                                    </div>
                                </div>
                                <div class="alert alert-warning border-0 rounded-3 mt-4 small fw-bold">
                                    <i class="bi bi-info-circle me-2"></i> Withdrawal limits are managed by the Super Administrator.
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0 rounded-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Manual Funding Bank Details</h5></div>
                        <div class="card-body p-4">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">ACCOUNT NAME</label>
                                        <input name="name" type="text" value="<?php echo htmlspecialchars($get_admin_payment_details['account_name'] ?? '', ENT_QUOTES); ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">BANK NAME</label>
                                        <input name="bank" type="text" value="<?php echo htmlspecialchars($get_admin_payment_details['bank_name'] ?? '', ENT_QUOTES); ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">ACCOUNT NUMBER</label>
                                        <input name="number" type="text" value="<?php echo htmlspecialchars($get_admin_payment_details['account_number'] ?? '', ENT_QUOTES); ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">CONTACT PHONE NUMBER</label>
                                        <input name="phone" type="text" value="<?php echo htmlspecialchars($get_admin_payment_details['phone_number'] ?? '', ENT_QUOTES); ?>" class="form-control" required />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">CHARGES (₦)</label>
                                        <input name="charges" type="number" value="<?php echo htmlspecialchars($get_admin_payment_details['amount_charged'] ?? '', ENT_QUOTES); ?>" class="form-control" required />
                                    </div>
                                </div>
                                <button name="update-bank-details" class="btn btn-primary mt-4 px-5 rounded-pill fw-bold">Update Bank Info</button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Security Tab -->
                <div class="tab-pane fade" id="tab-security">
                    <?php bc_enrollment_policy_form(false, (int)$get_logged_admin_details['id']); ?>
                    <?php bc_action_policy_form(false,$get_logged_admin_details); bc_question_policy_form($get_logged_admin_details); ?>
                    <?php $bc_wallet_js_file = __DIR__ . '/../asset/bc-admin-wallet.js'; $bc_wallet_js_ver = is_file($bc_wallet_js_file) ? substr(hash_file('sha256', $bc_wallet_js_file), 0, 12) : '3'; ?>
                    <script src="../asset/bc-admin-wallet.js?v=<?php echo $bc_wallet_js_ver; ?>" defer></script>
                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0 text-primary"><i class="bi bi-info-circle me-2"></i>Google Client ID Setup Guide</h5></div>
                        <div class="card-body p-4">
                            <div class="accordion" id="googleSetupGuide">
                                <div class="accordion-item border-0 mb-2 shadow-sm rounded-3 overflow-hidden">
                                    <h2 class="accordion-header">
                                        <button class="accordion-button collapsed fw-bold small text-uppercase" type="button" data-bs-toggle="collapse" data-bs-target="#step1">
                                            Step 1: Create Google Cloud Project
                                        </button>
                                    </h2>
                                    <div id="step1" class="accordion-collapse collapse" data-bs-parent="#googleSetupGuide">
                                        <div class="accordion-body small text-muted">
                                            Go to the <a href="https://console.cloud.google.com/" target="_blank" class="fw-bold">Google Cloud Console</a>. Click on "Select a project" at the top and then "New Project". Give it a name (e.g., your website name) and click "Create".
                                        </div>
                                    </div>
                                </div>
                                <div class="accordion-item border-0 mb-2 shadow-sm rounded-3 overflow-hidden">
                                    <h2 class="accordion-header">
                                        <button class="accordion-button collapsed fw-bold small text-uppercase" type="button" data-bs-toggle="collapse" data-bs-target="#step2">
                                            Step 2: Configure OAuth Consent Screen
                                        </button>
                                    </h2>
                                    <div id="step2" class="accordion-collapse collapse" data-bs-parent="#googleSetupGuide">
                                        <div class="accordion-body small text-muted">
                                            In the left sidebar, go to "APIs & Services" > "OAuth consent screen". Select "External" and click "Create". Fill in the App name, Support email, and Developer contact info. Click "Save and Continue" through the remaining steps.
                                        </div>
                                    </div>
                                </div>
                                <div class="accordion-item border-0 mb-2 shadow-sm rounded-3 overflow-hidden">
                                    <h2 class="accordion-header">
                                        <button class="accordion-button collapsed fw-bold small text-uppercase" type="button" data-bs-toggle="collapse" data-bs-target="#step3">
                                            Step 3: Create OAuth 2.0 Client ID
                                        </h2>
                                    </h2>
                                    <div id="step3" class="accordion-collapse collapse" data-bs-parent="#googleSetupGuide">
                                        <div class="accordion-body small text-muted">
                                            Go to "Credentials" in the sidebar. Click "+ Create Credentials" > "OAuth client ID".
                                            <ul class="mt-2">
                                                <li><b>Application type:</b> Web application</li>
                                                <li><b>Name:</b> Enter your website name</li>
                                                <li><b>Authorized JavaScript origins:</b> Add <code>https://<?php echo $_SERVER['HTTP_HOST']; ?></code></li>
                                                <li><b>Authorized redirect URIs:</b> Add <code>https://<?php echo $_SERVER['HTTP_HOST']; ?>/web/Login.php</code></li>
                                            </ul>
                                            Click "Create". A popup will show your <b>Client ID</b>. Copy it and paste it into the "Google Client ID" field below.
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Platform Security Settings</h5></div>
                        <div class="card-body p-4">
                            <form method="post"><?php echo bc_csrf_field(); ?>
                                <div class="mb-4">
                                    <div class="form-check form-switch mb-3">
                                        <input class="form-check-input" type="checkbox" name="force-pin" id="forcePin" <?php echo $get_logged_admin_details['force_security_pin'] ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-bold" for="forcePin">Enforce Transaction PIN for all Users</label>
                                        <div class="small text-muted">Users will be forced to setup and use a 4-digit PIN for all transfers. Applies to the website, mobile apps, and API alike.</div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold" for="supportWhatsapp">Support WhatsApp Number</label>
                                        <input class="form-control" type="text" name="support-whatsapp" id="supportWhatsapp" placeholder="e.g. 2348012345678 or 14155552671" value="<?php echo htmlspecialchars($get_logged_admin_details['support_whatsapp'] ?? ''); ?>">
                                        <div class="small text-muted">Digits only, with country code, no leading 0 or +. Any country is fine — use whatever country your WhatsApp Business number is registered in. Powers the WhatsApp support button shown to users, including in the mobile apps.</div>
                                    </div>
                                    <div class="form-check form-switch mb-3">
                                        <input class="form-check-input" type="checkbox" name="force-reg-otp" id="forceRegOTP" <?php echo ($get_logged_admin_details['reg_otp_enabled'] ?? 1) ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-bold" for="forceRegOTP">Registration Email OTP</label>
                                        <div class="small text-muted">Enable to send OTP verification email during user registration. Disable for instant onboarding.</div>
                                    </div>
                                    <div class="form-check form-switch mb-3">
                                        <input class="form-check-input" type="checkbox" name="force-user-login-otp" id="forceUserLoginOTP" <?php echo ((string)($get_logged_admin_details['user_login_otp_enabled'] ?? '0') === '1') ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-bold" for="forceUserLoginOTP">Require Login OTP for Users (Website &amp; Apps)</label>
                                        <div class="small text-muted">Enable for your customers independently of the platform setting. If the platform requires login OTP for everyone, it remains required even when this switch is off.</div>
                                    </div>
                                    <div class="form-check form-switch mb-3">
                                        <input class="form-check-input" type="checkbox" name="force-login-otp" id="forceLoginOTP" <?php echo bc_admin_login_otp_required($get_logged_admin_details) ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-bold" for="forceLoginOTP">Require Login OTP for My Admin Account</label>
                                        <div class="small text-muted">When on, bc-admin requires a one-time code emailed to you each time you sign in. Turning it off affects your own account only — other vendors keep their own setting.</div>
                                    </div>
                                    <div class="form-check form-switch mb-3">
                                        <input class="form-check-input" type="checkbox" name="force-trans-email" id="forceTransEmail" <?php echo ($get_logged_admin_details['trans_email_enabled'] ?? 1) ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-bold" for="forceTransEmail">Transaction Email Notification</label>
                                        <div class="small text-muted">Toggle off to stop sending email notifications for every transaction.</div>
                                    </div>
                                    <div class="form-check form-switch mb-3">
                                        <input class="form-check-input" type="checkbox" name="force-sso" id="forceSSO" <?php echo $get_logged_admin_details['force_google_sso'] ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-bold" for="forceSSO">Enable Google One-Tap SSO</label>
                                        <div class="small text-muted">Allows users to sign in instantly using their Google account.</div>
                                    </div>
                                </div>
                                <div class="mb-4">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Google Client ID (For SSO)</label>
                                    <input name="google-client-id" type="text" value="<?php echo $get_logged_admin_details['google_client_id']; ?>" class="form-control" placeholder="e.g. 12345678-abc.apps.googleusercontent.com" />
                                </div>

                                <hr class="my-4">
                                <h6 class="fw-bold mb-3"><i class="bi bi-shield-lock me-2 text-danger"></i>Admin Security PIN</h6>
                                <p class="small text-muted">Set a 4-digit PIN for sensitive admin actions like editing blog posts or crediting users.</p>
                                <div class="row g-3 mb-4">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold text-muted">NEW ADMIN PIN</label>
                                        <input name="admin_pin" type="password" maxlength="4" pattern="[0-9]{4}" class="form-control" placeholder="Leave empty to keep current" inputmode="numeric"/>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold text-muted">CONFIRM ADMIN PIN</label>
                                        <input name="admin_pin_con" type="password" maxlength="4" pattern="[0-9]{4}" class="form-control" placeholder="Repeat new PIN" inputmode="numeric"/>
                                    </div>
                                </div>

                                <hr class="my-4">
                                <h6 class="fw-bold mb-3"><i class="bi bi-envelope-at me-2 text-primary"></i>Custom SMTP Settings (Privacy & Branding)</h6>
                                <p class="small text-muted">Configure your own SMTP server to send emails from your own domain. Leave empty to use system default.</p>
                                <div class="row g-3 mb-4">
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">SMTP HOST</label>
                                        <input name="smtp_host" type="text" value="<?php echo $get_logged_admin_details['smtp_host'] ?? ''; ?>" class="form-control" placeholder="e.g. mail.yourdomain.com" />
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small fw-bold">SMTP USERNAME</label>
                                        <input name="smtp_user" type="text" value="<?php echo $get_logged_admin_details['smtp_user'] ?? ''; ?>" class="form-control" placeholder="e.g. info@yourdomain.com" />
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-bold">SMTP PASSWORD</label>
                                        <input name="smtp_pass" type="password" value="<?php echo $get_logged_admin_details['smtp_pass'] ?? ''; ?>" class="form-control" placeholder="******" />
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-bold">SMTP PORT</label>
                                        <input name="smtp_port" type="text" value="<?php echo $get_logged_admin_details['smtp_port'] ?? ''; ?>" class="form-control" placeholder="e.g. 465 or 587" />
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-bold">SECURITY</label>
                                        <select name="smtp_sec" class="form-select">
                                            <option value="">None</option>
                                            <option value="ssl" <?php echo ($get_logged_admin_details['smtp_sec'] == 'ssl') ? 'selected' : ''; ?>>SSL</option>
                                            <option value="tls" <?php echo ($get_logged_admin_details['smtp_sec'] == 'tls') ? 'selected' : ''; ?>>TLS</option>
                                        </select>
                                    </div>
                                </div>

                                <button name="update-security-settings" class="btn btn-primary px-5 rounded-pill fw-bold">Update Security Policy</button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Developer Tab -->
                <div class="tab-pane fade" id="tab-developer">
                    <div class="card shadow-sm border-0 rounded-4 mb-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">System Cronjobs For Automation</h5></div>
                        <div class="card-body p-4">
                            <div class="alert alert-info border-0 rounded-4 p-3 mb-4 small">
                                <i class="bi bi-info-circle-fill me-1"></i>
                                These cron jobs are configured centrally by the <strong>Super Admin</strong> on the platform server and run for all vendors automatically — you do not need to set them up individually. If background processing (auto-requery, bulk queue, notifications, etc.) is not working, please contact the Super Admin to confirm the platform cron jobs are active.
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Automated Requery — Working Cron Schedule</label>
                                <div class="input-group">
                                    <input type="text" value="* * * * * /bin/sh <?php echo htmlspecialchars(escapeshellarg(dirname(__DIR__) . '/cron/run_requery_queue.sh'), ENT_QUOTES, 'UTF-8'); ?>" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <p class="small text-muted mt-1">Full crontab line shown above. In cPanel use * in all five schedule fields and paste only the /bin/sh command into Command. For Terminal checks, omit the five schedule fields and run the command with <code>--check</code> in Terminal and confirm <code>"ready":true</code>. The launcher verifies PHP CLI and writes <code>logs/requery_queue.log</code>; detailed results are in <code>logs/requery_queue_report.log</code>. Replace any old URL/PHP-CGI requery entry; do not run duplicate schedules.</p>
                                <div class="small text-muted mt-1">Run every 1 minute to automatically re-check pending transactions and settle (charge/refund) them for all vendors.</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Bulk Airtime/Data Queue Processor Cron Path</label>
                                <div class="input-group">
                                    <input type="text" value="php <?php echo realpath(__DIR__ . '/../cron/process_bulk_queue.php'); ?>" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">Run this every 1 minute so bulk airtime/data batches keep processing in the background even if the customer closes their browser or their connection drops mid-submission.</div>
                                <div class="input-group mt-2">
                                    <input type="text" value="wget -qO- <?php echo $web_http_host; ?>/cron/process_bulk_queue.php" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">HTTP fallback (only if your host supports HTTP-triggered cron).</div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Crypto Automation Cron Path</label>
                                <div class="input-group">
                                    <input type="text" value="php <?php echo realpath(__DIR__ . '/../func/crypto-cron.php'); ?>" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">Run this every 2-5 minutes to automate crypto deposit verification.</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">User Notifications Cron Path (Low Balance, Inactivity & Sales)</label>
                                <div class="input-group">
                                    <input type="text" value="php <?php echo realpath(__DIR__ . '/../cron/user_notifications.php'); ?>" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">Run this every 6-12 hours to send low balance alerts (weekly), inactivity reminders (7+ days), and weekly sales reports.</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Sender ID Auto-Sync Cron Path</label>
                                <div class="input-group">
                                    <input type="text" value="php <?php echo realpath(__DIR__ . '/../cron/sync_sender_ids.php'); ?>" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">Run this every 1 hour to automatically update the status of pending Sender IDs from PhilmoreSMS.</div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Bulk Email Queue Processor Cron Path</label>
                                <div class="input-group">
                                    <input type="text" value="php <?php echo realpath(__DIR__ . '/../cron/process_mail_queue.php'); ?>" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">
                                    Run this every 1 minute so campaigns queued from AI Marketing Studio / Send Mail keep sending in the background at
                                    <?php echo (int)$mail_queue_batch_size; ?> email(s) per run, without the admin waiting on the page.
                                    Unlike CLI cron, hitting this over HTTP requires a secret key — use the URL below instead if your host only supports HTTP-triggered cron.
                                </div>
                                <div class="input-group mt-2">
                                    <input type="text" value="wget -qO- &quot;<?php echo $web_http_host; ?>/cron/process_mail_queue.php?key=<?php echo htmlspecialchars($mail_queue_cron_secret); ?>&quot;" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">This key is auto-generated and unique to your platform — keep it private; anyone with it could trigger your outbound mail queue.</div>

                                <form method="post" class="d-flex align-items-end gap-2 mt-3" style="max-width: 320px;"><?php echo bc_csrf_field(); ?>
                                    <div class="flex-grow-1">
                                        <label class="form-label small fw-bold text-muted text-uppercase mb-1">Emails Per Run</label>
                                        <input type="number" name="mail_queue_batch_size" min="1" max="100" value="<?php echo (int)$mail_queue_batch_size; ?>" class="form-control form-control-sm" />
                                    </div>
                                    <button type="submit" name="set-mail-batch-size" class="btn btn-primary btn-sm fw-bold">Save</button>
                                </form>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Gift Card Order Fulfillment Worker Cron Path</label>
                                <?php $gc_cron_vid = (int)($get_logged_admin_details['id'] ?? 1); ?>
                                <div class="input-group">
                                    <input type="text" value="php <?php echo htmlspecialchars(realpath(__DIR__ . '/../cron/process_giftcard_orders.php') ?: (__DIR__ . '/../cron/process_giftcard_orders.php'), ENT_QUOTES, 'UTF-8'); ?> --vendor=<?php echo $gc_cron_vid; ?> --limit=10" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">
                                    Run every 1 minute to fulfill queued <code>held</code> gift-card purchases. Current gate status:
                                    <strong><?php echo (getenv('BC_GIFTCARD_WORKER_ENABLED') === '1') ? 'ENABLED' : 'PAUSED (set BC_GIFTCARD_WORKER_ENABLED=1)'; ?></strong>.
                                    Requires <code>BC_GIFTCARD_WORKER_ENABLED=1</code>, <code>BC_GIFTCARD_KMS_KEY</code> (&ge; 32 chars), <code>BC_GIFTCARD_PROVIDER_ENDPOINT</code>, and <code>BC_GIFTCARD_PROVIDER_HMAC_SECRET</code> in both web PHP and CLI cron.
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">AI Weekly Health Scan &amp; Enhancement Plan Cron Path</label>
                                <div class="input-group">
                                    <input type="text" value="php <?php echo realpath(__DIR__ . '/../cron/ai_weekly_error_report.php'); ?>" class="form-control bg-light" readonly />
                                    <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
                                </div>
                                <div class="small text-muted mt-1">Run once a week (e.g. every Monday) to scan PHP error logs, app logs, DB audit log, failed transactions and password-reset brute-force attempts — the AI emails an error report plus an enhancement plan to the admin.</div>
                            </div>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0 rounded-4">
                        <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0">Service Webhooks</h5></div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="bg-light"><tr class="small text-uppercase"><th>Gateway Provider</th><th>Endpoint URL</th></tr></thead>
                                    <tbody>
                                        <?php
                                        $has_webhooks = false;
                                        foreach (scandir($_SERVER["DOCUMENT_ROOT"] . "/webhook") as $webhook) {
                                            if($webhook === '.' || $webhook === '..') continue;
                                            $api_website_address = str_replace("-", ".", str_replace(".php", "", $webhook));
                                            $select_api_if_exists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_base_url='$api_website_address' LIMIT 1");
                                            if (mysqli_num_rows($select_api_if_exists) == 1) {
                                                $has_webhooks = true;
                                                echo '<tr><td class="ps-3 fw-bold">'.strtoupper($api_website_address).'</td><td class="small text-muted">'.$web_http_host.'/webhook/'.$webhook.'</td></tr>';
                                            }
                                        }
                                        if(!$has_webhooks) echo '<tr><td colspan="2" class="text-center py-4 text-muted">No active webhooks found for your configured APIs</td></tr>';
                                        ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
      </div>
    </section>

    





<script>
document.addEventListener('DOMContentLoaded', function () {
    function activateHashTab() {
        var h = window.location.hash;
        if (!h || h.indexOf('#tab-') !== 0) return;
        var btn = document.querySelector('#v-pills-tab [data-bs-target="' + h + '"]');
        if (btn) btn.click();
    }
    activateHashTab();
    window.addEventListener('hashchange', activateHashTab);
});
</script>
<?php bc_adm_foot(array("area" => "admin")); ?>
