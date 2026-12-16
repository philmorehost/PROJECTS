<?php
/** Presentation only: saved tenant shortcuts intersected with the real navigation gates. */
function bc_float_services_render() {
    global $connection_server, $get_logged_user_details;
    if (!function_exists('mysqli_query') || empty($connection_server)) return;
    if (!is_array($get_logged_user_details ?? null) || empty($get_logged_user_details['vendor_id'])) return;
    $vid=(int)$get_logged_user_details['vendor_id'];
    $q=mysqli_query($connection_server,"SELECT service_name FROM sas_float_services WHERE vendor_id='$vid' AND status=1");
    if (!$q) return;
    $selected=[];
    while($r=mysqli_fetch_assoc($q))$selected[$r['service_name']]=true;
    if(!$selected)return;
    $items=[];
    foreach(bc_app_menu() as $group)foreach($group['items']??[] as $item) {
        if (!isset($selected[$item['label']]) || !bc_app_item_visible($item,$get_logged_user_details))continue;
        if (!is_file(__DIR__.'/../web/'.$item['href']))continue;
        $items[$item['href']]=$item;
    }
    // Older configuration labels differ from the navigation's current names.
    foreach(['Send SMS'=>'BulkSMS.php','Gift Card'=>'GiftCard.php','Virtual Card'=>'VirtualCard.php','Data Bundle Card'=>'DataBundleCard.php','Card Printing'=>'DataBundleCard.php'] as $label=>$href) {
        if(!isset($selected[$label]))continue;
        foreach(bc_app_menu() as $group)foreach($group['items']??[] as $item) {
            if($item['href']===$href && bc_app_item_visible($item,$get_logged_user_details) && is_file(__DIR__.'/../web/'.$href))$items[$href]=$item;
        }
    }
    if(!$items)return;
    $brand = function_exists('bc_app_colour') ? bc_app_colour() : ((!empty($GLOBALS['vendor_primary_color']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$GLOBALS['vendor_primary_color'])) ? (string)$GLOBALS['vendor_primary_color'] : '#0f766e');
    $fg = function_exists('bc_theme_on') ? bc_theme_on($brand) : '#ffffff';
    $ink = $brand;
    if (function_exists('bc_theme_palette')) {
        $pal = bc_theme_palette($brand);
        $fg = $pal['modes']['light']['on_primary'] ?? $fg;
        $ink = $pal['modes']['light']['primary_text'] ?? $ink;
    }
    echo '<style>.bc-float-services{position:relative;margin:20px auto 4px;max-width:1120px;display:flex;flex-direction:column;align-items:flex-end;z-index:10;font:14px system-ui}.bc-float-services summary{list-style:none;cursor:pointer;display:inline-flex;align-items:center;gap:8px;background:var(--brand,' . $brand . ');color:var(--brand-fg,' . $fg . ');padding:10px 18px;border-radius:999px;font-weight:700;box-shadow:0 6px 18px rgba(15,23,42,.12)}.bc-float-services nav{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:8px;width:100%;max-width:520px;margin-top:10px;background:#fff;padding:12px;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 12px 30px rgba(15,23,42,.10);max-height:46vh;overflow:auto}.bc-float-services a{display:flex;align-items:center;gap:10px;padding:9px 11px;border-radius:10px;color:#0f172a;font-weight:600;text-decoration:none;background:#f8fafc}.bc-float-services a:hover{background:#eff6ff;color:var(--brand-ink,' . $ink . ')}.bc-float-services a:focus-visible{outline:3px solid var(--brand-ink,' . $ink . ')}</style><details class="bc-float-services"><summary>Quick services</summary><nav aria-label="Floating service shortcuts">';
    foreach($items as $item) {
        echo '<a href="'.htmlspecialchars(bc_app_url($item['href']),ENT_QUOTES,'UTF-8').'">'.bc_app_icon($item['icon']).'<span>'.htmlspecialchars($item['label'],ENT_QUOTES,'UTF-8').'</span></a>';
    }
    echo '</nav></details>';
}
