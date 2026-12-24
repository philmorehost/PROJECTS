<?php
require_once __DIR__ . "/bc-gateway-plan-parser.php";
require_once __DIR__ . "/bc-pricing-notifications.php";

function handle_product_actions($connection_server, $get_logged_admin_details) {
    if (isset($_POST["enable-product"]) || isset($_POST["disable-product"]) || isset($_POST["delete-product"])) {
        $product_name = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["product-name"]))));
        $product_type = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["product-type"]))));
        $vid = (int)($get_logged_admin_details["id"] ?? 0);

        $response_message = "";

        if (empty($product_name)) {
            $response_message = "Product Name Field Empty";
        }

        if (empty($response_message)) {
            $status_table_name = "sas_" . str_replace('-', '_', $product_type) . "_status";
            $meta = bc_pricing_notify_service_meta($product_type);
            $item_label = $meta['label'] . ' (' . strtoupper($product_name) . ')';

            if (isset($_POST["enable-product"]) || isset($_POST["disable-product"])) {
                $item_status = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["item-status"])));
                if (is_numeric($item_status) && in_array($item_status, array("0", "1"))) {
                    $prev_q = @mysqli_query($connection_server, "SELECT status FROM $status_table_name WHERE vendor_id='$vid' && product_name='$product_name' LIMIT 1");
                    $prev_row = $prev_q ? mysqli_fetch_assoc($prev_q) : null;
                    mysqli_query($connection_server, "UPDATE $status_table_name SET status='$item_status' WHERE vendor_id='$vid' && product_name='$product_name'");
                    if ($prev_row === null || (string)($prev_row['status'] ?? '') !== (string)$item_status) {
                        bc_pricing_notify_status($connection_server, $vid, $product_type, $item_label, ($item_status === "1"));
                    }
                    $response_message = "Product Updated Successfully";
                } else {
                    $response_message = "Invalid Product Status";
                }
            }

            if (isset($_POST["delete-product"])) {
                $account_level_table_name_arrays = array("sas_smart_parameter_values", "sas_agent_parameter_values", "sas_api_parameter_values");
                $select_product_details = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$product_name'");
                if (mysqli_num_rows($select_product_details) == 1) {
                    $get_product_details = mysqli_fetch_array($select_product_details);
                    $product_id = $get_product_details["id"];

                    // Isolate deletion by finding API IDs for this specific product type
                    $api_q = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' && api_type='$product_type'");
                    $api_ids = [];
                    while($arow = mysqli_fetch_assoc($api_q)) $api_ids[] = $arow['id'];

                    mysqli_query($connection_server, "DELETE FROM $status_table_name WHERE vendor_id='$vid' && product_name='$product_name'");

                    if(!empty($api_ids)){
                        $api_list = implode(',', $api_ids);
                        foreach ($account_level_table_name_arrays as $account_level_table_name) {
                            mysqli_query($connection_server, "DELETE FROM $account_level_table_name WHERE vendor_id='$vid' && product_id='$product_id' && api_id IN ($api_list)");
                        }
                    }
                    bc_pricing_notify_deleted($connection_server, $vid, $product_type, $item_label);
                    $response_message = "Product Deleted Successfully";
                } else {
                    $response_message = "Product Details Not Found";
                }
            }
        }

        $_SESSION["product_purchase_response"] = $response_message;
        header("Location: " . $_SERVER["REQUEST_URI"]);
        exit();
    }
}

function render_action_buttons($product_name, $product_type, $status) {
    if ($status == 1) {
        $action_btn = '
            <form method="post" action="">
                <input name="product-name" type="text" value="' . $product_name . '" hidden readonly required/>
                <input name="product-type" type="text" value="' . $product_type . '" hidden readonly required/>
                <input name="item-status" type="text" value="0" hidden readonly required/>
                <button name="disable-product" type="submit" class="btn btn-warning btn-sm">DISABLE</button>
            </form>
        ';
    } else {
        $action_btn = '
            <form method="post" action="">
                <input name="product-name" type="text" value="' . $product_name . '" hidden readonly required/>
                <input name="product-type" type="text" value="' . $product_type . '" hidden readonly required/>
                <input name="item-status" type="text" value="1" hidden readonly required/>
                <button name="enable-product" type="submit" class="btn btn-primary btn-sm">ENABLE</button>
            </form>
        ';
    }

    return '
        <div class="btn-group">
            ' . $action_btn . '
            <form method="post" action="">
                <input name="product-name" type="text" value="' . $product_name . '" hidden readonly required/>
                <input name="product-type" type="text" value="' . $product_type . '" hidden readonly required/>
                <button name="delete-product" type="submit" class="btn btn-danger btn-sm">DELETE</button>
            </form>
        </div>
    ';
}

function install_product($connection_server, $get_logged_admin_details, $product_type, $status_table_name, $products_array, $product_varieties = array(), ...$extra_tables) {
    $api_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-id"])));
    $item_status = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["item-status"])));
    $product_names_str = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["product-name"]))));
    $product_names_array = array_filter(explode(',', $product_names_str));

    $response_message = "";

    if (empty($api_id) || !is_numeric($api_id)) {
        $response_message = "Invalid API ID";
    } elseif (empty($product_names_array)) {
        $response_message = "Invalid Product Name(s)";
    } elseif (!is_numeric($item_status) || !in_array($item_status, array("0", "1"))) {
        $response_message = "Invalid Product Status";
    } else {
        $select_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && id='$api_id'");
        if (mysqli_num_rows($select_api_lists) == 1) {
            $new_api_detail = mysqli_fetch_array($select_api_lists);
            $new_api_base_url = $new_api_detail["api_base_url"];
            // Resolving the real gateway file is a local file read (no network I/O), so it's safe
            // to do synchronously here to auto-populate genuinely correct codes on install/switch.
            // 'bulk-sms' is the one product type whose gateway files use a different prefix
            // ("sms-*.php", matching web/func/sms.php's own resolution) than its product_type string.
            $gateway_file_prefix_overrides = array("bulk-sms" => "sms");
            $gateway_file_prefix = isset($gateway_file_prefix_overrides[$product_type]) ? $gateway_file_prefix_overrides[$product_type] : $product_type;
            $gateway_file_for_new_api = bc_gateway_resolve_file($gateway_file_prefix, $new_api_base_url);

            $changed_products = array();
            foreach ($product_names_array as $product_name) {
                $product_name = trim($product_name);
                if (!in_array($product_name, $products_array)) {
                    continue; // Skip invalid products
                }

                $select_status_lists = mysqli_query($connection_server, "SELECT * FROM $status_table_name WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
                $old_api_id = null;
                $old_status_val = null;
                if (mysqli_num_rows($select_status_lists) == 0) {
                    mysqli_query($connection_server, "INSERT INTO $status_table_name (vendor_id, api_id, product_name, status) VALUES ('" . $get_logged_admin_details["id"] . "', '$api_id', '$product_name', '$item_status')");
                    if ((string)$item_status === '1') {
                        $changed_products[] = strtoupper($product_name);
                    }
                } else {
                    $existing_status_row = mysqli_fetch_array($select_status_lists);
                    $old_api_id = $existing_status_row["api_id"];
                    $old_status_val = (string)($existing_status_row["status"] ?? '');
                    mysqli_query($connection_server, "UPDATE $status_table_name SET api_id='$api_id', status='$item_status' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
                    if ($old_status_val !== (string)$item_status) {
                        $changed_products[] = strtoupper($product_name);
                    }
                }
                $is_provider_switch = ($old_api_id !== null && (string)$old_api_id !== (string)$api_id);

                // Prefer the real plan codes embedded in the newly assigned provider's own gateway
                // file over the hand-maintained $product_varieties fallback, since the gateway file
                // is what purchases actually check against and can't drift the way a catalog can.
                $parsed_codes_for_new_provider = $gateway_file_for_new_api
                    ? bc_gateway_parse_plan_codes($gateway_file_for_new_api, $product_name)
                    : false;

                if (!empty($extra_tables)) {
                    foreach ($extra_tables as $tables) {
                        if (is_array($tables)) {
                            foreach ($tables as $account_level_table_name) {
                                $select_product_details = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
                                if (mysqli_num_rows($select_product_details) == 0) {
                                    // Self-heal: a product row may not exist yet if ProductSetUp.php was never visited
                                    // for this product before the admin tried to install/price it here.
                                    mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('" . $get_logged_admin_details["id"] . "', '$product_name', '1')");
                                    $select_product_details = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
                                }
                                if (mysqli_num_rows($select_product_details) == 1) {
                                    $get_product_details = mysqli_fetch_array($select_product_details);
                                    $product_id = $get_product_details["id"];

                                    // On a genuine provider switch, disable (don't delete) pricing rows tied to the
                                    // old provider so stale prices don't linger as if they still applied.
                                    if ($is_provider_switch) {
                                        mysqli_query($connection_server, "UPDATE $account_level_table_name SET status=0 WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='$old_api_id' && product_id='$product_id'");
                                    }

                                    if ($parsed_codes_for_new_provider !== false && !empty($parsed_codes_for_new_provider)) {
                                        $product_variety_list = array_keys($parsed_codes_for_new_provider);
                                    } else {
                                        $product_variety_list = isset($product_varieties[$product_name]) ? $product_varieties[$product_name] : array("0");
                                    }
                                    foreach ($product_variety_list as $product_val_1) {
                                        $product_val_1 = trim($product_val_1);
                                        $product_pricing_table = mysqli_query($connection_server, "SELECT * FROM $account_level_table_name WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='$api_id' && product_id='$product_id' && val_1='$product_val_1'");
                                        if (mysqli_num_rows($product_pricing_table) == 0) {
                                            mysqli_query($connection_server, "INSERT INTO $account_level_table_name (vendor_id, api_id, product_id, val_1, val_2, val_3, status) VALUES ('" . $get_logged_admin_details["id"] . "', '$api_id', '$product_id', '$product_val_1', '0', '0', '1')");
                                        } else {
                                            // Row already exists for this exact api_id (e.g. re-enabling after a prior
                                            // switch back) — make sure it's active again rather than left disabled.
                                            mysqli_query($connection_server, "UPDATE $account_level_table_name SET status=1 WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='$api_id' && product_id='$product_id' && val_1='$product_val_1'");
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
            if (!empty($changed_products)) {
                $meta = bc_pricing_notify_service_meta($product_type);
                $changed_products = array_values(array_unique($changed_products));
                $lbl = $meta['label'] . ' (' . implode(', ', $changed_products) . ')';
                bc_pricing_notify_status($connection_server, (int)$get_logged_admin_details["id"], $product_type, $lbl, ((string)$item_status === '1'));
            }
            $response_message = "Product(s) Updated Successfully";
        } else {
            $response_message = "API Doesnt Exists";
        }
    }

    $_SESSION["product_purchase_response"] = $response_message;
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

function bc_data_plan_encode_token($api_id, $product_id, $val_1) {
    return base64_encode(json_encode(array((int)$api_id, (int)$product_id, (string)$val_1)));
}

function bc_data_plan_decode_token($token) {
    $raw = base64_decode((string)$token, true);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || count($decoded) !== 3) {
        return null;
    }
    $api_id = (int)$decoded[0];
    $product_id = (int)$decoded[1];
    $val_1 = (string)$decoded[2];
    if ($api_id <= 0 || $product_id <= 0 || trim($val_1) === '') {
        return null;
    }
    return array('api_id' => $api_id, 'product_id' => $product_id, 'val_1' => $val_1);
}

function bc_data_admin_handle_requests($connection_server, $get_logged_admin_details, $product_type, $status_table_name, $product_varieties, $redirect_page, $redirect_on_done = true) {
    $finish = function ($target_url) use ($redirect_on_done) {
        if ($redirect_on_done) {
            header("Location: " . $target_url);
            exit();
        }
        return true;
    };
    $vid = (int)($get_logged_admin_details["id"] ?? 0);
    $pricing_tables = array("sas_smart_parameter_values", "sas_agent_parameter_values", "sas_api_parameter_values");
    $allowed_networks = array("mtn", "airtel", "glo", "9mobile");
    $product_type_esc = mysqli_real_escape_string($connection_server, $product_type);

    $valid_api_ids = array();
    $api_list_q = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND api_type='$product_type_esc'");
    if ($api_list_q) {
        while ($ar = mysqli_fetch_assoc($api_list_q)) {
            $valid_api_ids[] = (int)$ar['id'];
        }
    }

    if (isset($_POST["delete-single-plan"])) {
        $decoded = bc_data_plan_decode_token($_POST["delete-single-plan"]);
        if ($decoded && in_array($decoded['api_id'], $valid_api_ids, true)) {
            $aid = $decoded['api_id'];
            $pid = $decoded['product_id'];
            $v1_esc = mysqli_real_escape_string($connection_server, $decoded['val_1']);
            $plan_info_q = @mysqli_query($connection_server, "SELECT s.val_4, s.val_3, p.product_name FROM sas_smart_parameter_values s LEFT JOIN sas_products p ON p.id=s.product_id WHERE s.vendor_id='$vid' AND s.api_id='$aid' AND s.product_id='$pid' AND s.val_1='$v1_esc' LIMIT 1");
            $plan_info = $plan_info_q ? mysqli_fetch_assoc($plan_info_q) : null;
            foreach ($pricing_tables as $tbl) {
                mysqli_query($connection_server, "DELETE FROM $tbl WHERE vendor_id='$vid' AND api_id='$aid' AND product_id='$pid' AND val_1='$v1_esc'");
            }
            $pname_lbl = strtoupper(trim((string)($plan_info['product_name'] ?? '')));
            $v4_lbl = trim((string)($plan_info['val_4'] ?? ''));
            $plan_lbl = trim($pname_lbl . ' ' . ($v4_lbl !== '' ? $v4_lbl : $decoded['val_1']));
            if ($plan_lbl === '') $plan_lbl = $decoded['val_1'];
            bc_pricing_notify_deleted($connection_server, $vid, $product_type, $plan_lbl);
            $_SESSION["product_purchase_response"] = "Data plan deleted successfully.";
        } else {
            $_SESSION["product_purchase_response"] = "Unable to delete data plan: invalid plan reference.";
        }
        return $finish($redirect_page);
    }

    if (isset($_POST["delete-selected-plans"])) {
        $tokens = $_POST["selected-plans"] ?? array();
        $deleted_count = 0;
        if (is_array($tokens) && !empty($tokens)) {
            foreach ($tokens as $tok) {
                $decoded = bc_data_plan_decode_token($tok);
                if (!$decoded || !in_array($decoded['api_id'], $valid_api_ids, true)) {
                    continue;
                }
                $aid = $decoded['api_id'];
                $pid = $decoded['product_id'];
                $v1_esc = mysqli_real_escape_string($connection_server, $decoded['val_1']);
                $row_deleted = false;
                foreach ($pricing_tables as $tbl) {
                    if (mysqli_query($connection_server, "DELETE FROM $tbl WHERE vendor_id='$vid' AND api_id='$aid' AND product_id='$pid' AND val_1='$v1_esc'") && mysqli_affected_rows($connection_server) > 0) {
                        $row_deleted = true;
                    }
                }
                if ($row_deleted) {
                    $deleted_count++;
                }
            }
            if ($deleted_count > 0) {
                $meta = bc_pricing_notify_service_meta($product_type);
                bc_pricing_notify_deleted($connection_server, $vid, $product_type, $meta['label'] . ' (' . $deleted_count . ' selected plan(s))');
            }
            $_SESSION["product_purchase_response"] = $deleted_count > 0
                ? ($deleted_count . " selected data plan(s) deleted successfully.")
                : "No matching data plans were found to delete.";
        } else {
            $_SESSION["product_purchase_response"] = "Please select at least one data plan to delete.";
        }
        return $finish($redirect_page);
    }

    if (isset($_POST["install-product"])) {
        $edit_mode = (trim((string)($_POST["edit-mode"] ?? "0")) === "1");
        $manual_code_raw = trim(strip_tags((string)($_POST["manual-plan-code"] ?? "")));
        $manual_name_raw = trim(strip_tags((string)($_POST["manual-plan-name"] ?? "")));
        $manual_smart_raw = trim((string)($_POST["manual-smart-price"] ?? ""));
        $manual_api_raw = trim((string)($_POST["manual-api-price"] ?? ""));
        $manual_days_raw = trim((string)($_POST["manual-days"] ?? ""));

        $has_manual_input = ($edit_mode || $manual_code_raw !== "" || $manual_name_raw !== "" || $manual_smart_raw !== "" || $manual_api_raw !== "");

        if (!$has_manual_input) {
            install_product($connection_server, $get_logged_admin_details, $product_type, $status_table_name, $allowed_networks, $product_varieties, $pricing_tables);
            return true;
        }

        $selected_networks = array_values(array_unique(array_intersect(
            $allowed_networks,
            array_filter(array_map('trim', explode(',', strtolower(strip_tags((string)($_POST["product-name"] ?? ""))))))
        )));
        $api_id = (int)($_POST["api-id"] ?? 0);
        $item_status = trim((string)($_POST["item-status"] ?? "1"));

        $err = "";
        if (count($selected_networks) !== 1) {
            $err = "Please select a single network carrier (Airtel, MTN, Glo, or 9mobile) when adding or editing a data plan.";
        } elseif ($api_id <= 0 || !in_array($api_id, $valid_api_ids, true)) {
            $err = "Please select a valid gateway API for " . strtoupper($product_type) . ".";
        } elseif (!in_array($item_status, array("0", "1"), true)) {
            $err = "Invalid status selected.";
        } elseif ($manual_code_raw === "") {
            $err = "Data Plan ID Code is required.";
        } elseif ($manual_name_raw === "") {
            $err = "Data Size / Plan Name is required.";
        } elseif ($manual_smart_raw === "" || !is_numeric($manual_smart_raw) || (float)$manual_smart_raw < 0) {
            $err = "Please enter a valid Personal price.";
        } elseif ($manual_api_raw === "" || !is_numeric($manual_api_raw) || (float)$manual_api_raw < 0) {
            $err = "Please enter a valid Business price.";
        }

        if ($err !== "") {
            $_SESSION["product_purchase_response"] = $err;
            return $finish($_SERVER["REQUEST_URI"] ?? $redirect_page);
        }

        $network = $selected_networks[0];
        $network_esc = mysqli_real_escape_string($connection_server, $network);
        $plan_code = strtolower($manual_code_raw);
        $plan_code_esc = mysqli_real_escape_string($connection_server, $plan_code);
        $plan_name_esc = mysqli_real_escape_string($connection_server, $manual_name_raw);
        $smart_price_esc = mysqli_real_escape_string($connection_server, $manual_smart_raw);
        $api_price_esc = mysqli_real_escape_string($connection_server, $manual_api_raw);
        $days = ($manual_days_raw !== "" && is_numeric($manual_days_raw) && (int)$manual_days_raw >= 0) ? (int)$manual_days_raw : 30;
        $status_esc = mysqli_real_escape_string($connection_server, $item_status);

        $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid' AND product_name='$network_esc' LIMIT 1");
        if (!$prod_q || mysqli_num_rows($prod_q) === 0) {
            mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('$vid', '$network_esc', '1')");
            $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid' AND product_name='$network_esc' LIMIT 1");
        }
        $product_id = (int)(mysqli_fetch_assoc($prod_q)['id'] ?? 0);
        if ($product_id <= 0) {
            $_SESSION["product_purchase_response"] = "Unable to resolve product record for " . strtoupper($network) . ".";
            return $finish($_SERVER["REQUEST_URI"] ?? $redirect_page);
        }

        // Ensure carrier route exists and is active when adding/enabling an active plan,
        // without clobbering existing plans routed to another gateway under the same carrier.
        $st_q = mysqli_query($connection_server, "SELECT id, api_id, status FROM $status_table_name WHERE vendor_id='$vid' AND product_name='$network_esc' LIMIT 1");
        if (!$st_q || mysqli_num_rows($st_q) === 0) {
            mysqli_query($connection_server, "INSERT INTO $status_table_name (vendor_id, api_id, product_name, status) VALUES ('$vid', '$api_id', '$network_esc', '1')");
        } else {
            $st_row = mysqli_fetch_assoc($st_q);
            $existing_st_api = (int)($st_row['api_id'] ?? 0);
            $new_carrier_status = ($item_status === "1") ? "1" : (string)($st_row['status'] ?? "1");
            $has_plans_on_existing = false;
            if ($existing_st_api > 0 && $existing_st_api !== $api_id) {
                $chk_ex = @mysqli_query($connection_server, "SELECT 1 FROM sas_smart_parameter_values WHERE vendor_id='$vid' AND api_id='$existing_st_api' AND product_id='$product_id' LIMIT 1");
                if ($chk_ex && mysqli_num_rows($chk_ex) > 0) {
                    $has_plans_on_existing = true;
                }
            }
            $target_st_api = $has_plans_on_existing ? $existing_st_api : $api_id;
            mysqli_query($connection_server, "UPDATE $status_table_name SET api_id='$target_st_api', status='" . mysqli_real_escape_string($connection_server, $new_carrier_status) . "' WHERE vendor_id='$vid' AND product_name='$network_esc'");
        }

        $level_prices = array(
            "sas_smart_parameter_values" => $smart_price_esc,
            "sas_agent_parameter_values" => $smart_price_esc,
            "sas_api_parameter_values"   => $api_price_esc,
        );

        $before_manual_snap = bc_pricing_snapshot_params($connection_server, $vid, array($api_id), array($product_id), 'plan_price');

        if ($edit_mode) {
            $orig_api_id = (int)($_POST["orig-api-id"] ?? 0);
            $orig_product_id = (int)($_POST["orig-product-id"] ?? 0);
            $orig_plan_code = trim((string)($_POST["orig-plan-code"] ?? ""));
            if ($orig_api_id <= 0 || $orig_product_id <= 0 || $orig_plan_code === "") {
                $_SESSION["product_purchase_response"] = "Original plan reference missing; could not update plan.";
                return $finish($_SERVER["REQUEST_URI"] ?? $redirect_page);
            }
            $orig_code_esc = mysqli_real_escape_string($connection_server, $orig_plan_code);
            $key_changed = ($orig_api_id !== $api_id || $orig_product_id !== $product_id || strtolower($orig_plan_code) !== $plan_code);
            if ($key_changed) {
                $dup_q = mysqli_query($connection_server, "SELECT 1 FROM sas_smart_parameter_values WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$product_id' AND val_1='$plan_code_esc' LIMIT 1");
                if ($dup_q && mysqli_num_rows($dup_q) > 0) {
                    $_SESSION["product_purchase_response"] = "Another data plan with Plan ID code '" . $plan_code . "' already exists for " . strtoupper($network) . " on this gateway.";
                    return $finish($_SERVER["REQUEST_URI"] ?? $redirect_page);
                }
            }
            $before_manual_snap = bc_pricing_snapshot_params($connection_server, $vid, array($orig_api_id, $api_id), array($orig_product_id, $product_id), 'plan_price');
            foreach ($level_prices as $tbl => $price_esc) {
                $chk = mysqli_query($connection_server, "SELECT 1 FROM $tbl WHERE vendor_id='$vid' AND api_id='$orig_api_id' AND product_id='$orig_product_id' AND val_1='$orig_code_esc' LIMIT 1");
                if ($chk && mysqli_num_rows($chk) > 0) {
                    mysqli_query($connection_server, "UPDATE $tbl SET api_id='$api_id', product_id='$product_id', val_1='$plan_code_esc', val_2='$price_esc', val_3='$days', val_4='$plan_name_esc', status='$status_esc' WHERE vendor_id='$vid' AND api_id='$orig_api_id' AND product_id='$orig_product_id' AND val_1='$orig_code_esc'");
                } else {
                    mysqli_query($connection_server, "INSERT INTO $tbl (vendor_id, api_id, product_id, val_1, val_2, val_3, val_4, status) VALUES ('$vid', '$api_id', '$product_id', '$plan_code_esc', '$price_esc', '$days', '$plan_name_esc', '$status_esc')");
                }
            }
            bc_pricing_diff_and_notify($connection_server, $vid, $product_type, $before_manual_snap, array($api_id), array($product_id), 'plan_price');
            $_SESSION["product_purchase_response"] = "Data plan updated successfully.";
        } else {
            foreach ($level_prices as $tbl => $price_esc) {
                $chk = mysqli_query($connection_server, "SELECT 1 FROM $tbl WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$product_id' AND val_1='$plan_code_esc' LIMIT 1");
                if ($chk && mysqli_num_rows($chk) > 0) {
                    mysqli_query($connection_server, "UPDATE $tbl SET val_2='$price_esc', val_3='$days', val_4='$plan_name_esc', status='$status_esc' WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$product_id' AND val_1='$plan_code_esc'");
                } else {
                    mysqli_query($connection_server, "INSERT INTO $tbl (vendor_id, api_id, product_id, val_1, val_2, val_3, val_4, status) VALUES ('$vid', '$api_id', '$product_id', '$plan_code_esc', '$price_esc', '$days', '$plan_name_esc', '$status_esc')");
                }
            }
            bc_pricing_diff_and_notify($connection_server, $vid, $product_type, $before_manual_snap, array($api_id), array($product_id), 'plan_price');
            $_SESSION["product_purchase_response"] = "Data plan added successfully.";
        }

        return $finish($_SERVER["REQUEST_URI"] ?? $redirect_page);
    }
    return false;
}

function bc_data_admin_render_installation_card($connection_server, $vendor_id, $api_type) {
    $vid = (int)$vendor_id;
    $api_type_esc = mysqli_real_escape_string($connection_server, $api_type);
    $apis = array();
    $q = mysqli_query($connection_server, "SELECT id, api_base_url, status FROM sas_apis WHERE vendor_id='$vid' AND api_type='$api_type_esc' ORDER BY status DESC, id ASC");
    if ($q) {
        while ($row = mysqli_fetch_assoc($q)) {
            $apis[] = $row;
        }
    }
    $auto_select_id = (count($apis) === 1) ? (int)$apis[0]['id'] : 0;
    if ($auto_select_id === 0) {
        foreach ($apis as $a) {
            if ((int)($a['status'] ?? 0) === 1) {
                $auto_select_id = (int)$a['id'];
                break;
            }
        }
    }
    ?>
          <div class="card shadow-sm border-0 rounded-4" id="product-installation-card">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0"><i class="bi bi-box-seam me-2 text-primary"></i>Product Installation</h5>
                <span id="dp-edit-badge" class="badge bg-warning text-dark d-none">Editing Plan</span>
            </div>
            <div class="card-body p-4">
              <div id="dp-edit-banner" class="alert alert-warning py-2 px-3 small d-none justify-content-between align-items-center mb-3 rounded-3">
                  <span><i class="bi bi-pencil-square me-1"></i>Editing: <strong id="dp-edit-label"></strong></span>
                  <button type="button" id="dp-cancel-edit-btn" onclick="resetDataInstallationCard();" class="btn btn-sm btn-outline-dark py-0 px-2">Cancel</button>
              </div>
              <div class="mb-4 text-center">
                <button type="button" id="dp-select-all-carriers-btn" class="btn btn-info btn-sm w-100 mb-3 rounded-pill text-white fw-bold" onclick="tickProduct(this, 'all', 'api-product-name', 'install-product', 'png'); if (window.syncDataInstallCardState) window.syncDataInstallCardState();">Select All Carriers</button>
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <img alt="Airtel" id="airtel-lg" src="/asset/airtel.png" onclick="tickProduct(this, 'airtel', 'api-product-name', 'install-product', 'png'); if (window.syncDataInstallCardState) window.syncDataInstallCardState();" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="MTN" id="mtn-lg" src="/asset/mtn.png" onclick="tickProduct(this, 'mtn', 'api-product-name', 'install-product', 'png'); if (window.syncDataInstallCardState) window.syncDataInstallCardState();" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="Glo" id="glo-lg" src="/asset/glo.png" onclick="tickProduct(this, 'glo', 'api-product-name', 'install-product', 'png'); if (window.syncDataInstallCardState) window.syncDataInstallCardState();" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="9mobile" id="9mobile-lg" src="/asset/9mobile.png" onclick="tickProduct(this, '9mobile', 'api-product-name', 'install-product', 'png'); if (window.syncDataInstallCardState) window.syncDataInstallCardState();" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                </div>
              </div>
              <form id="data-install-form" method="post" action="">
                  <input id="api-product-name" name="product-name" type="text" hidden required/>
                  <input id="dp-edit-mode" name="edit-mode" type="hidden" value="0"/>
                  <input id="dp-orig-api-id" name="orig-api-id" type="hidden" value=""/>
                  <input id="dp-orig-product-id" name="orig-product-id" type="hidden" value=""/>
                  <input id="dp-orig-plan-code" name="orig-plan-code" type="hidden" value=""/>

                  <div class="mb-3">
                    <label class="form-label small fw-bold text-muted text-uppercase" for="dp-api-id">Assign to Gateway</label>
                    <select id="dp-api-id" name="api-id" class="form-select rounded-3" required>
                        <?php
                            if (!empty($apis)) {
                                echo '<option value="" disabled ' . ($auto_select_id === 0 ? 'selected hidden' : '') . '>Choose API</option>';
                                foreach ($apis as $api_details) {
                                    $sel = ((int)$api_details["id"] === $auto_select_id) ? ' selected' : '';
                                    echo '<option value="' . (int)$api_details["id"] . '"' . $sel . '>' . htmlspecialchars(strtoupper($api_details["api_base_url"]), ENT_QUOTES, 'UTF-8') . '</option>';
                                }
                            } else {
                                echo '<option value="" disabled selected>No API available</option>';
                            }
                        ?>
                    </select>
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-bold text-muted text-uppercase" for="dp-item-status">Initial Status</label>
                    <select id="dp-item-status" name="item-status" class="form-select rounded-3" required>
                        <option value="1" selected>Enabled</option>
                        <option value="0">Disabled</option>
                    </select>
                  </div>

                  <hr class="my-3 text-muted opacity-25"/>
                  <div class="small fw-bold text-primary text-uppercase mb-2"><i class="bi bi-plus-square me-1"></i>Manual Plan Details (Per-Plan Gateway Routing)</div>
                  <p class="small text-muted mb-3" style="font-size: 0.78rem;">Enter a provider Data Plan ID and prices to add or update a plan directly on the selected gateway above (each plan keeps its own gateway route), or leave blank to install/switch carrier routes for automated fetching.</p>

                  <div class="mb-3">
                    <label class="form-label small fw-bold text-muted text-uppercase" for="dp-plan-code">Data Plan ID Code</label>
                    <input id="dp-plan-code" name="manual-plan-code" type="text" placeholder="e.g. 347, 100, 1gb" class="form-control rounded-3 dp-manual-input"/>
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-bold text-muted text-uppercase" for="dp-plan-name">Data Size / Plan Name</label>
                    <input id="dp-plan-name" name="manual-plan-name" type="text" placeholder="e.g. MTN 1GB Corporate" class="form-control rounded-3 dp-manual-input"/>
                  </div>
                  <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-bold text-muted text-uppercase" for="dp-smart-price">Personal (&#8358;)</label>
                        <input id="dp-smart-price" name="manual-smart-price" type="number" step="any" min="0" placeholder="0.00" class="form-control rounded-3 dp-manual-input"/>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold text-muted text-uppercase" for="dp-api-price">Business (&#8358;)</label>
                        <input id="dp-api-price" name="manual-api-price" type="number" step="any" min="0" placeholder="0.00" class="form-control rounded-3 dp-manual-input"/>
                    </div>
                  </div>
                  <div class="mb-4">
                    <label class="form-label small fw-bold text-muted text-uppercase" for="dp-days">Validity (Days)</label>
                    <input id="dp-days" name="manual-days" type="number" min="0" value="30" class="form-control rounded-3"/>
                  </div>

                  <button id="install-product" name="install-product" type="submit" class="btn btn-outline-primary w-100 rounded-3 fw-bold border-2" style="pointer-events: none; opacity: 0.6;">
                      <i class="bi bi-cloud-download me-2"></i>Install Service
                  </button>
              </form>
            </div>
          </div>
    <?php
}

function bc_data_admin_render_script() {
    ?>
    <script>
    (function () {
        var activeEditBtn = null;

        function setSingleCarrier(network) {
            var input = document.getElementById('api-product-name');
            if (!input) return;
            var carriers = ['airtel', 'mtn', 'glo', '9mobile'];
            carriers.forEach(function (name) {
                var img = document.getElementById(name + '-lg');
                if (!img) return;
                if (name === network) {
                    img.src = '/asset/' + name + '-marked.png';
                    img.style.filter = 'grayscale(0%)';
                    img.classList.remove('br-radius-100px');
                    img.classList.add('br-radius-5px');
                } else {
                    img.src = '/asset/' + name + '.png';
                    img.style.filter = 'grayscale(100%)';
                    img.classList.remove('br-radius-5px');
                    img.classList.add('br-radius-100px');
                }
            });
            input.value = network || '';
            var selectAllBtn = document.getElementById('dp-select-all-carriers-btn');
            if (selectAllBtn) {
                selectAllBtn.innerText = 'Select All Carriers';
            }
        }

        function syncDataInstallCardState() {
            var codeEl = document.getElementById('dp-plan-code');
            var nameEl = document.getElementById('dp-plan-name');
            var smartEl = document.getElementById('dp-smart-price');
            var apiEl = document.getElementById('dp-api-price');
            var editEl = document.getElementById('dp-edit-mode');
            var btn = document.getElementById('install-product');
            var prodInput = document.getElementById('api-product-name');
            if (!codeEl || !nameEl || !smartEl || !apiEl || !editEl || !btn || !prodInput) return;

            var isEdit = (editEl.value === '1');
            var hasManual = isEdit
                || codeEl.value.trim() !== ''
                || nameEl.value.trim() !== ''
                || smartEl.value.trim() !== ''
                || apiEl.value.trim() !== '';

            [codeEl, nameEl, smartEl, apiEl].forEach(function (el) {
                el.required = hasManual;
                el.setCustomValidity('');
            });

            var selectedList = prodInput.value ? prodInput.value.split(',').filter(Boolean) : [];
            if (hasManual && selectedList.length > 1) {
                codeEl.setCustomValidity('Select a single network carrier when adding or editing a data plan.');
            }

            var hasCarrier = selectedList.length > 0;
            btn.style.pointerEvents = hasCarrier ? 'auto' : 'none';
            btn.style.opacity = hasCarrier ? '1' : '0.6';

            if (isEdit) {
                btn.innerHTML = '<i class="bi bi-check2-circle me-2"></i>Update Data Plan';
                btn.classList.remove('btn-outline-primary');
                btn.classList.add('btn-primary');
            } else if (hasManual) {
                btn.innerHTML = '<i class="bi bi-plus-circle me-2"></i>Add Data Plan';
                btn.classList.remove('btn-outline-primary');
                btn.classList.add('btn-primary');
            } else {
                btn.innerHTML = '<i class="bi bi-cloud-download me-2"></i>Install Service';
                btn.classList.remove('btn-primary');
                btn.classList.add('btn-outline-primary');
            }
        }

        function resetDataInstallationCard() {
            if (activeEditBtn) {
                var prevRow = activeEditBtn.closest('tr');
                if (prevRow) prevRow.classList.remove('table-primary');
                activeEditBtn.classList.remove('btn-primary');
                activeEditBtn.classList.add('btn-outline-primary');
                activeEditBtn.dataset.editing = '0';
                activeEditBtn = null;
            }
            var editEl = document.getElementById('dp-edit-mode');
            var origApi = document.getElementById('dp-orig-api-id');
            var origProd = document.getElementById('dp-orig-product-id');
            var origCode = document.getElementById('dp-orig-plan-code');
            var codeEl = document.getElementById('dp-plan-code');
            var nameEl = document.getElementById('dp-plan-name');
            var smartEl = document.getElementById('dp-smart-price');
            var apiEl = document.getElementById('dp-api-price');
            var daysEl = document.getElementById('dp-days');
            var statusEl = document.getElementById('dp-item-status');
            var badge = document.getElementById('dp-edit-badge');
            var banner = document.getElementById('dp-edit-banner');

            if (editEl) editEl.value = '0';
            if (origApi) origApi.value = '';
            if (origProd) origProd.value = '';
            if (origCode) origCode.value = '';
            if (codeEl) codeEl.value = '';
            if (nameEl) nameEl.value = '';
            if (smartEl) smartEl.value = '';
            if (apiEl) apiEl.value = '';
            if (daysEl) daysEl.value = '30';
            if (statusEl) statusEl.value = '1';
            if (badge) badge.classList.add('d-none');
            if (banner) {
                banner.classList.add('d-none');
                banner.classList.remove('d-flex');
            }
            setSingleCarrier('');
            syncDataInstallCardState();
        }

        function toggleEditPlan(btn) {
            if (!btn) return;
            if (btn.dataset.editing === '1') {
                resetDataInstallationCard();
                return;
            }
            resetDataInstallationCard();

            activeEditBtn = btn;
            btn.dataset.editing = '1';
            btn.classList.remove('btn-outline-primary');
            btn.classList.add('btn-primary');
            var row = btn.closest('tr');
            if (row) row.classList.add('table-primary');

            var net = btn.dataset.network || '';
            setSingleCarrier(net);

            var apiSel = document.getElementById('dp-api-id');
            var statusSel = document.getElementById('dp-item-status');
            var codeEl = document.getElementById('dp-plan-code');
            var nameEl = document.getElementById('dp-plan-name');
            var smartEl = document.getElementById('dp-smart-price');
            var apiEl = document.getElementById('dp-api-price');
            var daysEl = document.getElementById('dp-days');
            var editEl = document.getElementById('dp-edit-mode');
            var origApi = document.getElementById('dp-orig-api-id');
            var origProd = document.getElementById('dp-orig-product-id');
            var origCode = document.getElementById('dp-orig-plan-code');
            var badge = document.getElementById('dp-edit-badge');
            var banner = document.getElementById('dp-edit-banner');
            var labelEl = document.getElementById('dp-edit-label');

            if (apiSel && btn.dataset.apiId) apiSel.value = btn.dataset.apiId;
            if (statusSel && btn.dataset.status !== undefined) statusSel.value = btn.dataset.status;
            if (codeEl) codeEl.value = btn.dataset.planCode || '';
            if (nameEl) nameEl.value = btn.dataset.planName || '';
            if (smartEl) smartEl.value = btn.dataset.smartPrice || '';
            if (apiEl) apiEl.value = btn.dataset.apiPrice || '';
            if (daysEl) daysEl.value = btn.dataset.days || '30';
            if (editEl) editEl.value = '1';
            if (origApi) origApi.value = btn.dataset.apiId || '';
            if (origProd) origProd.value = btn.dataset.productId || '';
            if (origCode) origCode.value = btn.dataset.planCode || '';
            if (badge) badge.classList.remove('d-none');
            if (labelEl) labelEl.textContent = (net ? net.toUpperCase() + ' - ' : '') + (btn.dataset.planName || btn.dataset.planCode || '');
            if (banner) {
                banner.classList.remove('d-none');
                banner.classList.add('d-flex');
            }

            syncDataInstallCardState();
            var card = document.getElementById('product-installation-card');
            if (card && card.scrollIntoView) {
                card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
            if (codeEl) codeEl.focus();
        }

        function updateSelectedPlanCheckboxes() {
            var boxes = Array.prototype.slice.call(document.querySelectorAll('.plan-row-checkbox'));
            var checkedCount = boxes.filter(function (b) { return b.checked; }).length;
            var selectAll = document.getElementById('select-all-plans');
            var countEl = document.getElementById('selected-plans-count');
            var delBtn = document.getElementById('delete-selected-plans-btn');
            if (selectAll) {
                selectAll.checked = (boxes.length > 0 && checkedCount === boxes.length);
                selectAll.indeterminate = (checkedCount > 0 && checkedCount < boxes.length);
            }
            if (countEl) countEl.textContent = checkedCount + ' selected';
            if (delBtn) delBtn.disabled = (checkedCount === 0);
        }

        function confirmDeleteSelectedPlans() {
            var count = document.querySelectorAll('.plan-row-checkbox:checked').length;
            if (count <= 0) {
                alert('Please select at least one data plan to delete.');
                return false;
            }
            return confirm('Delete ' + count + ' selected data plan(s)? This cannot be undone.');
        }

        document.querySelectorAll('.dp-manual-input').forEach(function (el) {
            el.addEventListener('input', syncDataInstallCardState);
        });

        var selectAllEl = document.getElementById('select-all-plans');
        if (selectAllEl) {
            selectAllEl.addEventListener('change', function () {
                var isChecked = selectAllEl.checked;
                document.querySelectorAll('.plan-row-checkbox').forEach(function (b) {
                    b.checked = isChecked;
                });
                updateSelectedPlanCheckboxes();
            });
        }
        document.querySelectorAll('.plan-row-checkbox').forEach(function (b) {
            b.addEventListener('change', updateSelectedPlanCheckboxes);
        });

        window.syncDataInstallCardState = syncDataInstallCardState;
        window.resetDataInstallationCard = resetDataInstallationCard;
        window.toggleEditPlan = toggleEditPlan;
        window.confirmDeleteSelectedPlans = confirmDeleteSelectedPlans;

        syncDataInstallCardState();
        updateSelectedPlanCheckboxes();
    })();
    </script>
    <?php
}

if (!function_exists('bc_data_carrier_routed_gateways')) {
    function bc_data_carrier_routed_gateways($connection_server, int $vendor_id, string $api_type, string $status_table_name, string $network, int $default_api_id = 0): array {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return array();
        $api_type_esc = mysqli_real_escape_string($connection_server, $api_type);
        $net_esc = mysqli_real_escape_string($connection_server, strtolower(trim($network)));
        $gateways = array();

        $q = @mysqli_query($connection_server, "
            SELECT a.id, a.api_base_url, a.status AS api_status,
                   COUNT(v.id) AS total_plans,
                   SUM(CASE WHEN v.status = 1 THEN 1 ELSE 0 END) AS active_plans
            FROM sas_smart_parameter_values v
            JOIN sas_products p ON p.id = v.product_id AND p.vendor_id = v.vendor_id
            JOIN sas_apis a ON a.id = v.api_id AND a.vendor_id = v.vendor_id
            WHERE v.vendor_id = '$vendor_id'
              AND LOWER(p.product_name) = '$net_esc'
              AND a.api_type = '$api_type_esc'
            GROUP BY a.id, a.api_base_url, a.status
            ORDER BY active_plans DESC, total_plans DESC, a.id ASC
        ");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $gateways[(int)$r['id']] = array(
                    'id' => (int)$r['id'],
                    'api_base_url' => (string)$r['api_base_url'],
                    'api_status' => (int)$r['api_status'],
                    'total_plans' => (int)$r['total_plans'],
                    'active_plans' => (int)$r['active_plans'],
                );
            }
        }
        if (empty($gateways) && $default_api_id > 0) {
            $dq = @mysqli_query($connection_server, "SELECT id, api_base_url, status FROM sas_apis WHERE vendor_id='$vendor_id' AND id='$default_api_id' LIMIT 1");
            if ($dq && ($dr = mysqli_fetch_assoc($dq))) {
                $gateways[(int)$dr['id']] = array(
                    'id' => (int)$dr['id'],
                    'api_base_url' => (string)$dr['api_base_url'],
                    'api_status' => (int)$dr['status'],
                    'total_plans' => 0,
                    'active_plans' => 0,
                );
            }
        }
        return array_values($gateways);
    }
}

if (!function_exists('bc_data_render_carrier_gateway_badges')) {
    function bc_data_render_carrier_gateway_badges($connection_server, int $vendor_id, string $api_type, string $status_table_name, string $network, int $default_api_id = 0): string {
        $gateways = bc_data_carrier_routed_gateways($connection_server, $vendor_id, $api_type, $status_table_name, $network, $default_api_id);
        if (empty($gateways)) {
            return '<span class="text-muted">None</span>';
        }
        $parts = array();
        $is_multi = (count($gateways) > 1);
        foreach ($gateways as $gw) {
            $label = htmlspecialchars(strtoupper($gw['api_base_url']), ENT_QUOTES, 'UTF-8');
            $cnt = (int)$gw['active_plans'];
            $tot = (int)$gw['total_plans'];
            $plan_note = $tot > 0 ? ' <span class="opacity-75">(' . $cnt . '/' . $tot . ')</span>' : '';
            $badge_cls = ((int)$gw['api_status'] === 1)
                ? 'bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25'
                : 'bg-secondary bg-opacity-10 text-secondary border';
            $parts[] = '<span class="badge ' . $badge_cls . ' rounded-pill px-2 py-1 me-1 mb-1">' . $label . $plan_note . '</span>';
        }
        if ($is_multi) {
            array_unshift($parts, '<span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 rounded-pill px-2 py-1 me-1 mb-1">Multi-Gateway</span>');
        }
        return '<div class="d-flex flex-wrap align-items-center">' . implode('', $parts) . '</div>';
    }
}
