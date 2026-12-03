<?php
/**
 * Automated Worldwide Festive Celebrations — Functional & Parity Test Suite
 */

$n = 0;
function fchk($cond, $label) {
    global $n;
    $n++;
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}

$root = dirname(__DIR__);
$saas = $root . '/DGV7.0-SAAS';
$nonsaas = $root . '/DGV7.0-NON-SAAS';

// Mock option & service control storage before loading helper
$GLOBALS['__festive_test_enabled'] = true;
$GLOBALS['__festive_super_opts'] = array();
$GLOBALS['__festive_vendor_opts'] = array();

function isServiceEnabled($name, $vid = null) {
    if ($name === 'festive_celebrations') {
        return !empty($GLOBALS['__festive_test_enabled']);
    }
    return true;
}

function getSuperAdminOption($key, $default = '') {
    return $GLOBALS['__festive_super_opts'][$key] ?? $default;
}

function setSuperAdminOption($key, $val) {
    $GLOBALS['__festive_super_opts'][$key] = $val;
    return true;
}

function getVendorOption($vid, $key, $default = '') {
    return $GLOBALS['__festive_vendor_opts'][(int)$vid][$key] ?? $default;
}

function setVendorOption($vid, $key, $val) {
    $GLOBALS['__festive_vendor_opts'][(int)$vid][$key] = $val;
}

require_once $saas . '/func/bc-festive-celebrations.php';

// 1. Catalog completeness: major global festivals, 3 unique designs each, lunar_new_year removed
$catalog = bc_festive_catalog();
fchk(!isset($catalog['lunar_new_year']), 'lunar_new_year is completely removed from catalog');
fchk(bc_festive_window_for_year('lunar_new_year', 2026) === null, 'lunar_new_year has no automated schedule window');
fchk(count($catalog) >= 12, 'catalog covers all major global celebrations (' . count($catalog) . ')');
foreach ($catalog as $slug => $fest) {
    fchk(isset($fest['designs']['design_1'], $fest['designs']['design_2'], $fest['designs']['design_3']), "$slug has 3 unique designs");
    fchk(!empty($fest['palette']) && count($fest['palette']) === 3, "$slug has 3-color palette");
    fchk(!empty($fest['motifs']) && count($fest['motifs']) >= 4, "$slug has 4 vector motifs");
}

// 2. Automated seasonal date activation checks
$dateCases = array(
    '2026-11-24 00:00:00' => 'christmas',          // Christmas starts Nov 24
    '2025-11-25 12:00:00' => 'christmas',          // Last week of November (2025)
    '2026-12-25 12:00:00' => 'christmas',
    '2026-12-26 23:59:59' => 'christmas',          // Christmas ends Dec 26
    '2027-01-01 00:00:01' => 'new_year',           // New Year starts immediately at 00:00:01 on Jan 1
    '2027-01-07 23:59:59' => 'new_year',           // New Year stops after Jan 7
    '2026-02-14 12:00:00' => 'valentine',
    '2026-03-05 12:00:00' => 'ramadan',
    '2026-03-20 12:00:00' => 'eid_fitr',
    '2026-04-05 12:00:00' => 'easter',
    '2027-03-28 12:00:00' => 'easter',
    '2026-05-25 12:00:00' => 'africa_day',
    '2026-05-27 12:00:00' => 'eid_adha',
    '2026-07-04 12:00:00' => 'independence_midyear',
    '2026-10-01 12:00:00' => 'nigeria_independence',
    '2026-11-08 12:00:00' => 'diwali',
    '2026-11-18 12:00:00' => 'thanksgiving',
    '2026-11-23 23:59:59' => 'thanksgiving',       // Thanksgiving hands off cleanly right before Nov 24 Christmas
);
foreach ($dateCases as $dt => $expectedSlug) {
    $res = bc_festive_resolve_active(strtotime($dt));
    fchk(is_array($res) && ($res['slug'] ?? '') === $expectedSlug, "date $dt activates $expectedSlug (got " . ($res['slug'] ?? 'null') . ")");
}

// Boundary dates that must NOT activate removed or out-of-window festivals
$inactiveDates = array(
    '2025-01-29 12:00:00' => 'former lunar_new_year date stays inactive',
    '2026-12-27 09:00:00' => 'Dec 27 is after Christmas and before Jan 1 New Year',
    '2026-12-31 23:59:59' => 'Dec 31 23:59:59 is before New Year 00:00:01',
    '2027-01-01 00:00:00' => 'Jan 1 00:00:00 is one second before 00:00:01 start',
    '2027-01-08 00:00:00' => 'Jan 8 is after Jan 7 New Year end',
);
foreach ($inactiveDates as $dt => $desc) {
    $res = bc_festive_resolve_active(strtotime($dt));
    fchk($res === null, "$desc (got " . ($res['slug'] ?? 'null') . ")");
}

// Quiet date returns null and resolves next upcoming festival
$quietTs = strtotime('2026-08-15 12:00:00');
fchk(bc_festive_resolve_active($quietTs) === null, 'mid-August quiet period renders no active festival');
$next = bc_festive_next_upcoming($quietTs);
fchk(is_array($next) && $next['slug'] === 'nigeria_independence', 'next upcoming after Aug 15, 2026 is Nigeria Independence');

// 3. Design selection precedence: vendor -> super admin -> design_1
fchk(bc_festive_selected_design('christmas', 42) === 'design_1', 'default fallback is design_1');
setSuperAdminOption('festive_designs_json', json_encode(array('christmas' => 'design_2')));
fchk(bc_festive_selected_design('christmas', 42) === 'design_2', 'vendor inherits super admin choice when not overridden');
setVendorOption(42, 'festive_designs_json', json_encode(array('christmas' => 'design_3')));
fchk(bc_festive_selected_design('christmas', 42) === 'design_3', 'vendor override takes precedence over super admin choice');
setVendorOption(42, 'festive_designs_json', json_encode(array('christmas' => 'default')));
fchk(bc_festive_selected_design('christmas', 42) === 'design_2', 'vendor default reverts to super admin choice');

// 4. Rendering & Service Control Center gating
$GLOBALS['__festive_test_enabled'] = true;
$html = bc_festive_render_public_stage(42, array(
    'timestamp' => strtotime('2026-11-24 10:00:00'),
    'mode' => 'overlay',
));
fchk(strpos($html, 'bc-festive--christmas') !== false, 'Christmas stage class rendered in last week of Nov');
fchk(strpos($html, 'bc-festive--design_2') !== false, 'selected design_2 class rendered');
fchk(strpos($html, 'bc-xmas2-top-garland') !== false && strpos($html, 'bc-xmas2-left-garland') !== false && strpos($html, 'bc-xmas2-right-garland') !== false, 'Christmas design_2 renders 3-sided country flag garlands');
fchk(strpos($html, 'santa-bauble-swing-1') !== false && strpos($html, 'santa-bauble-swing-2') !== false, 'Christmas design_2 renders hanging Father Christmas baubles');
fchk(strpos($html, 'bc-xmas2-tree') !== false && strpos($html, 'tree-star-glow') !== false, 'Christmas design_2 renders illuminated Christmas tree');
fchk(strpos($html, '/asset/bc-festive-celebrations.css?v=7') !== false, 'loads root-relative festive stylesheet');
fchk(strpos($html, '/asset/bc-festive-celebrations.js?v=7') !== false, 'loads root-relative festive script');
fchk(strpos($html, 'class="flags"') === false, 'does not reuse retired flags class');

// Render Christmas design_1 & design_3 explicitly
$xmas1 = bc_festive_render_stage_markup($catalog['christmas'], 'design_1', 'overlay', false);
fchk(strpos($xmas1, 'bc-xmas1-garland') !== false && strpos($xmas1, 'bc-xmas1-santa') !== false && strpos($xmas1, 'gift-glow-pack') !== false, 'Christmas design_1 renders Nordic Solstice rope bulbs & floating Santa with glowing gift pack');
$xmas3 = bc_festive_render_stage_markup($catalog['christmas'], 'design_3', 'inline', false);
fchk(strpos($xmas3, 'bc-xmas3-garland') !== false && strpos($xmas3, 'bc-xmas3-mascot') !== false && strpos($xmas3, 'bc-xmas3-blooms') !== false, 'Christmas design_3 renders 18-flag catenary garland, Spark star mascot & royal blooms');

// Render New Year Celebration designs & automated year pair checks
$nyActive2027Jan = bc_festive_resolve_active(strtotime('2027-01-01 00:00:01'));
$nyActive2028Jan = bc_festive_resolve_active(strtotime('2028-01-03 12:00:00'));
fchk(bc_festive_new_year_pair($nyActive2027Jan) === array(2026, 2027), 'New Year Jan 1, 2027 resolves 2026 -> 2027');
fchk(bc_festive_new_year_pair($nyActive2028Jan) === array(2027, 2028), 'New Year Jan 3, 2028 resolves 2027 -> 2028');

$ny1 = bc_festive_render_stage_markup($nyActive2027Jan, 'design_1', 'overlay', false);
fchk(strpos($ny1, 'data-bc-ny-outgoing="2026"') !== false && strpos($ny1, 'data-bc-ny-incoming="2027"') !== false, 'New Year design_1 emits automated outgoing/incoming year attributes');
fchk(strpos($ny1, 'bc-ny1-arrival-banner') !== false && strpos($ny1, 'bc-ny-garland') !== false && strpos($ny1, 'bc-ny-mascot') !== false, 'New Year design_1 renders arrival banner, 18-flag garland & party-hat Spark');

$ny2 = bc_festive_render_stage_markup($nyActive2028Jan, 'design_2', 'overlay', false);
fchk(strpos($ny2, 'data-bc-ny-outgoing="2027"') !== false && strpos($ny2, 'data-bc-ny-incoming="2028"') !== false, 'New Year design_2 dynamically updates to 2027 -> 2028');
fchk(strpos($ny2, 'bc-ny2-egg-stage') !== false && strpos($ny2, 'bc-ny2-egg-cracks') !== false && strpos($ny2, 'bc-ny2-year-reveal') !== false, 'New Year design_2 renders egg hatch evolution stage, cracks & reveal badge');
fchk(strpos($ny2, 'bc-ny-garland') !== false && strpos($ny2, 'bc-ny-mascot') !== false, 'New Year design_2 renders 18-flag garland & crowned Spark');

$ny3 = bc_festive_render_stage_markup($nyActive2027Jan, 'design_3', 'inline', false);
fchk(strpos($ny3, 'bc-ny3-watermark') !== false && strpos($ny3, 'bc-ny-garland') !== false && strpos($ny3, 'bc-ny-mascot') !== false, 'New Year design_3 renders monumental watermark, 18-flag garland & Spark');

// Render Valentine 3 designs (Design 1 overlay + click sparkles; Design 2 & 3 hero takeovers)
$val1 = bc_festive_render_stage_markup($catalog['valentine'], 'design_1', 'overlay', false);
fchk(strpos($val1, 'bc-val-garland') !== false && strpos($val1, 'bc-val-balloons-layer') !== false && strpos($val1, 'bc-val-hud') !== false, 'Valentine design_1 renders heart garland, foil balloons & interactive HUD');
fchk(strpos($val1, 'data-bc-hero-takeover') === false, 'Valentine design_1 does not trigger hero takeover');

$val2 = bc_festive_render_stage_markup($catalog['valentine'], 'design_2', 'overlay', false);
fchk(strpos($val2, 'data-bc-hero-takeover="1"') !== false, 'Valentine design_2 enables hero section takeover');
fchk(strpos($val2, 'bc-val2-shell') !== false && strpos($val2, 'bc-val2-tier-tabs') !== false && strpos($val2, 'bc-val2-services-bar') !== false && strpos($val2, 'bc-val2-basket') !== false, 'Valentine design_2 renders Love Gift Pack hamper, bundle tiers & service discounts');
$val2Preview = bc_festive_render_stage_markup($catalog['valentine'], 'design_2', 'preview', false);
fchk(strpos($val2Preview, 'data-bc-hero-takeover') === false, 'Valentine design_2 preview mode stays inside admin preview mount');

$val3 = bc_festive_render_stage_markup($catalog['valentine'], 'design_3', 'overlay', false);
fchk(strpos($val3, 'data-bc-hero-takeover="1"') !== false, 'Valentine design_3 enables hero section takeover');
fchk(strpos($val3, 'bc-val3-shell') !== false && strpos($val3, 'bc-val3-giftpack') !== false && strpos($val3, 'Global Transfer 50% OFF') !== false && strpos($val3, 'bc-val3-dual-cards') !== false, 'Valentine design_3 renders Live Split Vault, Love Gift Pack & Global Transfer 50% OFF');

// Render bespoke festivals explicitly (all 10 remaining festivals x 3 designs)
$bespokeSlugs = bc_festive_bespoke_slugs();
fchk(count($bespokeSlugs) === 10, '10 remaining festivals have bespoke 3D designs');
foreach ($bespokeSlugs as $bslug) {
    $b1 = bc_festive_render_stage_markup($catalog[$bslug], 'design_1', 'overlay', false);
    $b2 = bc_festive_render_stage_markup($catalog[$bslug], 'design_2', 'overlay', false);
    $b3 = bc_festive_render_stage_markup($catalog[$bslug], 'design_3', 'overlay', false);
    $b2Prev = bc_festive_render_stage_markup($catalog[$bslug], 'design_2', 'preview', false);
    fchk(strpos($b1, 'bcfx-d1-garland') !== false && strpos($b1, 'bcfx-hud') !== false && strpos($b1, 'data-bc-hero-takeover') === false, "$bslug design_1 renders draped cultural garland & HUD without hero takeover");
    fchk(strpos($b2, 'data-bc-hero-takeover="1"') !== false && strpos($b2, 'bcfx-d2-shell') !== false && strpos($b2, 'bcfx-art-svg') !== false, "$bslug design_2 renders glossy 3D Hero Section takeover & artwork");
    fchk(strpos($b3, 'data-bc-hero-takeover="1"') !== false && strpos($b3, 'bcfx-d3-shell') !== false && strpos($b3, 'bc-val3-dual-cards') !== false, "$bslug design_3 renders glossy 3D Vault Hero Section takeover & dual cards");
    fchk(strpos($b2Prev, 'data-bc-hero-takeover') === false, "$bslug design_2 preview mode stays inside admin preview mount");
}

// Specific checks for Nigeria Independence waving flag, gifts & Oct 1 hampers
$ng2 = bc_festive_render_stage_markup($catalog['nigeria_independence'], 'design_2', 'overlay', false);
fchk(strpos($ng2, 'bcfx-flag-wave') !== false && strpos($ng2, '#008751') !== false && strpos($ng2, 'Nigeria Independence Gift Packs') !== false, 'nigeria_independence design_2 renders waving Green-White-Green flag & Independence gifts');
$ng3 = bc_festive_render_stage_markup($catalog['nigeria_independence'], 'design_3', 'inline', false);
fchk(strpos($ng3, 'Naija Unity &amp; Family Vault') !== false && strpos($ng3, 'NAIJA GREEN CARD') !== false, 'nigeria_independence design_3 renders Naija Unity Vault & Green card');

// Disabled in Service Control Center -> renders empty
$GLOBALS['__festive_test_enabled'] = false;
$disabledHtml = bc_festive_render_public_stage(42, array('timestamp' => strtotime('2026-12-25 12:00:00')));
fchk($disabledHtml === '', 'Service Control OFF suppresses landing-page celebration');

// 4b. Per-festival Admin ON/OFF toggle behavior
$GLOBALS['__festive_test_enabled'] = true;
fchk(bc_festive_is_enabled_for('christmas', 42) === true, 'festivals are enabled by default');
setSuperAdminOption('festive_enabled_json', json_encode(array('christmas' => 0)));
fchk(bc_festive_is_enabled_for('christmas', 43) === false, 'superadmin OFF disables festival for vendors without override');
fchk(bc_festive_render_public_stage(43, array('timestamp' => strtotime('2026-12-25 12:00:00'))) === '', 'superadmin OFF suppresses public stage');

setVendorOption(42, 'festive_enabled_json', json_encode(array('christmas' => 1, 'valentine' => 0, 'eid_fitr' => 0)));
fchk(bc_festive_is_enabled_for('christmas', 42) === true, 'vendor explicit ON overrides superadmin OFF');
fchk(strpos(bc_festive_render_public_stage(42, array('timestamp' => strtotime('2026-12-25 12:00:00'))), 'bc-festive--christmas') !== false, 'vendor ON renders Christmas');
fchk(bc_festive_is_enabled_for('valentine', 42) === false, 'vendor OFF disables Valentine for that vendor');
fchk(bc_festive_render_public_stage(42, array('timestamp' => strtotime('2025-02-14 12:00:00'))) === '', 'vendor OFF suppresses Valentine public stage when no other celebration overlaps');
$valFallback2026 = bc_festive_render_public_stage(42, array('timestamp' => strtotime('2026-02-14 12:00:00')));
fchk(strpos($valFallback2026, 'bc-festive--valentine') === false && strpos($valFallback2026, 'bc-festive--ramadan') !== false, 'vendor OFF suppresses Valentine on overlapping 2026-02-14 and falls back to enabled Ramadan');
fchk(bc_festive_is_enabled_for('valentine', 43) === true, 'vendor 42 toggling Valentine OFF does not affect vendor 43');

// Overlapping windows: disabling Eid al-Fitr on 2026-03-19 falls back cleanly to Ramadan
$overlapHtml = bc_festive_render_public_stage(42, array('timestamp' => strtotime('2026-03-19 12:00:00')));
fchk(strpos($overlapHtml, 'bc-festive--ramadan') !== false, 'disabling overlapping Eid al-Fitr falls back to active Ramadan');

// Admin control center UI includes per-festival ON/OFF switches and counter
ob_start();
bc_festive_render_control_page('admin', 42);
$adminPageHtml = ob_get_clean();
fchk(strpos($adminPageHtml, 'data-bcf-toggle-slug="christmas"') !== false, 'admin UI renders per-festival toggle switch for Christmas');
fchk(strpos($adminPageHtml, 'name="enabled[valentine]"') !== false, 'admin UI renders form enabled[] field for Valentine');
fchk(strpos($adminPageHtml, 'bcfEnabledCounter') !== false, 'admin UI renders enabled festivals counter');
fchk(strpos($adminPageHtml, 'BC_FESTIVE_BESPOKE_PREVIEWS') !== false, 'admin UI injects pre-rendered bespoke previews for all 10 newly redesigned festivals');
fchk(strpos($adminPageHtml, '@media (max-width:640px)') !== false && strpos($adminPageHtml, 'flex-wrap justify-content-between') !== false, 'admin UI includes responsive mobile styles and wrapping header layout');

// 4c. Responsive & mobile CSS/JS contract across all festive modes and categories
$css = file_get_contents($saas . '/asset/bc-festive-celebrations.css');
$js = file_get_contents($saas . '/asset/bc-festive-celebrations.js');
fchk(strpos($css, '@media (max-width: 720px)') !== false && strpos($css, '@media (max-width: 480px)') !== false, 'generic festive stages define 720px and 480px mobile breakpoints');
fchk(strpos($css, '.bc-festive-stage.bc-festive--nigeria_independence') !== false && strpos($css, '.bcfx-hero-takeover') !== false && strpos($css, '.bcfx-gloss-card') !== false, 'CSS defines glossy 3D bespoke themes, dark/white/green Nigeria Independence theme & hero takeover');
fchk(strpos($js, 'createBespokeFestivalEngine') !== false && strpos($js, 'BC_FESTIVE_BESPOKE_PREVIEWS') !== false, 'JS runtime includes bespoke festival interactive engine & preview loader');
fchk(strpos($css, '.bc-festive-stage.bc-festive--valentine.bc-festive--design_1.bc-festive-mode--overlay') !== false && strpos($css, '.bc-festive-stage.bc-festive--valentine.bc-festive-mode--inline') !== false && strpos($css, '.bc-festive-stage.bc-festive--valentine.bc-festive-mode--preview') !== false, 'Valentine defines explicit overlay, inline, and preview stage rules');
fchk(strpos($css, '.bc-val-preview-pill') !== false && strpos($css, 'white-space: normal;') !== false, 'Valentine preview pill wraps cleanly on narrow mobile viewports');
fchk(strpos($css, '.bc-val2-modal-card') !== false && strpos($css, 'max-height: calc(100vh - 32px);') !== false, 'Valentine modal constrains height and scrolls cleanly on small mobile viewports');
fchk(strpos($css, '.bc-val3-perks-grid') !== false && strpos($css, '.bc-festive--new_year.bc-festive-mode--overlay .bc-ny1-arrival-banner') !== false && strpos($css, '.bc-festive-mode--preview .bc-xmas2-tree') !== false, 'Christmas, New Year, and Valentine define mobile preview/overlay responsive rules');
fchk(strpos($js, 'bindMobileAwarePropToggle') !== false && strpos($js, 'var isCompact = width < 768;') !== false, 'festive JS runtime includes mobile-aware prop toggles and compact highway layout');

// Reset test toggles before parity checks
setSuperAdminOption('festive_enabled_json', '');
setVendorOption(42, 'festive_enabled_json', '');

// 5. Edition parity & wiring checks across SAAS and NON-SAAS
$identicalFiles = array(
    'func/bc-festive-bespoke.php',
    'func/bc-festive-celebrations.php',
    'asset/bc-festive-celebrations.css',
    'asset/bc-festive-celebrations.js',
    'bc-admin/FestiveCelebrations.php',
    'bc-admin/ServiceControl.php',
    'func/bc-plate-admin.php',
    'func/bc-public-meridian.php',
    'index-bc-style-template-home.php',
);
foreach ($identicalFiles as $rel) {
    fchk(is_file($saas . '/' . $rel) && is_file($nonsaas . '/' . $rel), "file exists in both editions: $rel");
    fchk(file_get_contents($saas . '/' . $rel) === file_get_contents($nonsaas . '/' . $rel), "byte-identical across SAAS & NON-SAAS: $rel");
}

fchk(is_file($saas . '/bc-spadmin/FestiveCelebrations.php'), 'spadmin FestiveCelebrations.php exists');
fchk(strpos(file_get_contents($saas . '/bc-spadmin/ServiceControl.php'), "'festive_celebrations'") !== false, 'spadmin ServiceControl.php includes festive_celebrations');
fchk(strpos(file_get_contents($saas . '/bc-admin/ServiceControl.php'), "'festive_celebrations'") !== false, 'admin ServiceControl.php includes festive_celebrations');
fchk(strpos(file_get_contents($saas . '/func/bc-func.php'), "'festive_designs_json'") !== false, 'SAAS getSuperAdminOption marks festive_designs_json as always fresh');
fchk(strpos(file_get_contents($saas . '/func/bc-func.php'), "'festive_enabled_json'") !== false, 'SAAS getSuperAdminOption marks festive_enabled_json as always fresh');
fchk(strpos(file_get_contents($saas . '/bc-admin/SiteMap.php'), 'FestiveCelebrations.php') !== false, 'SAAS admin SiteMap links FestiveCelebrations.php');
fchk(strpos(file_get_contents($nonsaas . '/bc-admin/SiteMap.php'), 'FestiveCelebrations.php') !== false, 'NON-SAAS admin SiteMap links FestiveCelebrations.php');
fchk(strpos(file_get_contents($saas . '/bc-spadmin/SiteMap.php'), 'FestiveCelebrations.php') !== false, 'spadmin SiteMap links FestiveCelebrations.php');
fchk(strpos(file_get_contents($saas . '/index-freelancers-template.php'), 'bc_festive_render_public_stage') !== false, 'SAAS freelancers template hooks festive stage');
fchk(strpos(file_get_contents($nonsaas . '/index-freelancers-template.php'), 'bc_festive_render_public_stage') !== false, 'NON-SAAS freelancers template hooks festive stage');

echo "festive_celebrations_test: $n checks passed\n";
