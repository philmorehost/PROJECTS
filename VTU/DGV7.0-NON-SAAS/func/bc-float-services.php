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
    echo '<style>.bc-float-services{position:fixed;right:18px;bottom:18px;z-index:2147482900;margin:0;font:14px system-ui}#bcChat-launcher~.bc-float-services{bottom:88px}.bc-float-services summary{list-style:none;cursor:pointer;width:58px;height:58px;padding:0;border:0;border-radius:18px;display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,var(--brand,' . $brand . '),var(--accent,var(--brand-dark,' . $brand . ')));color:var(--brand-fg,' . $fg . ');box-shadow:0 14px 30px -10px rgba(15,23,42,.55);transition:transform .18s ease,box-shadow .18s ease;animation:bcFloat-in .35s cubic-bezier(.2,.9,.3,1.2)}.bc-float-services summary::-webkit-details-marker,.bc-float-services summary::marker{display:none;content:""}.bc-float-services summary:hover{transform:translateY(-3px) scale(1.03);box-shadow:0 20px 38px -12px rgba(15,23,42,.6)}.bc-float-services summary:focus-visible{outline:3px solid var(--brand,' . $brand . ');outline-offset:3px}.bc-float-services summary svg{width:26px;height:26px;display:block}.bc-float-services nav{position:absolute;right:0;bottom:calc(100% + 12px);display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:8px;width:min(380px,calc(100vw - 36px));background:#fff;padding:12px;border:1px solid #e2e8f0;border-radius:18px;box-shadow:0 24px 48px -16px rgba(2,6,23,.42);max-height:min(46vh,calc(100dvh - 170px));overflow:auto}.bc-float-services a{display:flex;align-items:center;gap:10px;padding:9px 11px;border-radius:10px;color:#0f172a;font-weight:600;text-decoration:none;background:#f8fafc}.bc-float-services a:hover{background:#eff6ff;color:var(--brand-ink,' . $ink . ')}.bc-float-services a:focus-visible{outline:3px solid var(--brand-ink,' . $ink . ')}@keyframes bcFloat-in{from{opacity:0;transform:translateY(14px) scale(.9)}to{opacity:1;transform:translateY(0) scale(1)}}@media (prefers-reduced-motion:reduce){.bc-float-services summary{animation:none}.bc-float-services summary:hover{transform:none}}@media (max-width:576px){.bc-float-services{right:14px;bottom:14px}#bcChat-launcher~.bc-float-services{bottom:82px}.bc-float-services nav{width:min(360px,calc(100vw - 28px))}}@media print{.bc-float-services{display:none!important}}</style><details class="bc-float-services"><summary aria-label="Quick services" title="Quick services"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg></summary><nav aria-label="Floating service shortcuts">';
    foreach($items as $item) {
        echo '<a href="'.htmlspecialchars(bc_app_url($item['href']),ENT_QUOTES,'UTF-8').'">'.bc_app_icon($item['icon']).'<span>'.htmlspecialchars($item['label'],ENT_QUOTES,'UTF-8').'</span></a>';
    }
    echo '</nav></details><script>(function(){if(window.__bcFloatServicesInit)return;window.__bcFloatServicesInit=1;document.addEventListener("click",function(e){var d=document.querySelector(".bc-float-services[open]");if(!d)return;if(!d.contains(e.target)||e.target.closest("a[href]"))d.removeAttribute("open");});document.addEventListener("keydown",function(e){if(e.key==="Escape"){var d=document.querySelector(".bc-float-services[open]");if(d)d.removeAttribute("open");}});})();</script>';
}
