<?php
/**
 * Plate admin shell — the shared chrome for bc-admin/ and bc-spadmin/.
 *
 * Same design system as func/bc-plate-app.php, but with the two back-office
 * navigation models and the back-office asset bundles (jQuery, SweetAlert2,
 * DataTables, Quill, charts, the bc-custom-*.js helpers).
 *
 * A page migrates the same way as a console page: replace its <head>, the
 * bc-admin-header.php / bc-spadmin-header.php include and the
 * bc-admin-footer.php / bc-spadmin-footer.php include with
 *
 *     bc_adm_head("Page title");
 *     bc_adm_sidebar();
 *     bc_adm_topbar(array("title" => "PAGE", "crumb" => "Home / Page"));
 *     ... page body ...
 *     bc_adm_foot();
 *
 * The area is derived from PHP_SELF, so an existing page keeps working whichever
 * back office it lives in; pass array('area' => 'spadmin') to override.
 */

if (!function_exists('bc_adm_area_from_path')) {
    /** Which back office a path belongs to. */
    function bc_adm_area_from_path($path = null) {
        $path = $path === null ? (string)(isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : '') : (string)$path;
        if (strpos($path, '/bc-spadmin/') !== false) return 'spadmin';
        if (strpos($path, '/bc-admin/') !== false) return 'admin';
        return 'admin';
    }
}

if (!function_exists('bc_adm_area')) {
    function bc_adm_area($opts = array()) {
        if (isset($opts['area']) && in_array($opts['area'], array('admin', 'spadmin'), true)) {
            return $opts['area'];
        }
        return bc_adm_area_from_path();
    }
}

if (!function_exists('bc_adm_colour')) {
    /**
     * The tenant's brand colour, validated. Same rule as the app and auth shells:
     * a stored value must be a #rrggbb hex or it cannot inject CSS.
     */
    function bc_adm_colour($details = null) {
        $area = bc_adm_area();
        if ($area === 'spadmin') {
            if (!empty($GLOBALS['spadmin_primary_color']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$GLOBALS['spadmin_primary_color'])) {
                return (string)$GLOBALS['spadmin_primary_color'];
            }
        } else {
            if (!empty($GLOBALS['vendor_primary_color']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$GLOBALS['vendor_primary_color'])) {
                return (string)$GLOBALS['vendor_primary_color'];
            }
        }
        $details = is_array($details) ? $details : array();
        $raw = isset($details['primary_color']) ? (string)$details['primary_color'] : '';
        return preg_match('/^#[0-9a-fA-F]{6}$/', $raw) ? $raw : '#0f766e';
    }
}

if (!function_exists('bc_adm_site')) {
    /**
     * Site details for the back office in question. The admin area reads the
     * super-admin site row, matching what bc-admin-header.php did.
     */
    function bc_adm_site($area = null) {
        $area = $area ?: bc_adm_area();
        // §46: the brand must show the Site Name the owner actually set for
        // THIS website. bc-spadmin sets the platform name in
        // sas_super_admin_site_details (bc-spadmin-config loads it as
        // get_all_super_admin_site_details — the old key here,
        // 'get_all_spadmin_site_details', never exists, so the brand fell
        // back to a hard-coded product name). A vendor sets their own name
        // in sas_site_details, loaded by bc-admin-config as
        // get_all_site_details; that wins in the vendor back office, with
        // the platform row as fallback.
        $keys = $area === 'spadmin'
            ? array('get_all_super_admin_site_details', 'get_all_spadmin_site_details', 'get_all_site_details')
            : array('get_all_site_details', 'get_all_super_admin_site_details');
        $details = array();
        foreach ($keys as $key) {
            if (isset($GLOBALS[$key]) && is_array($GLOBALS[$key]) && !empty($GLOBALS[$key]['site_title'])) {
                $details = $GLOBALS[$key];
                break;
            }
        }
        if (!$details && isset($GLOBALS[$keys[0]]) && is_array($GLOBALS[$keys[0]])) {
            $details = $GLOBALS[$keys[0]];
        }
        // §46: never invent a brand name — fall back to this site's own host.
        $title = (string)($_SERVER['HTTP_HOST'] ?? 'Admin Panel');
        if (!empty($details['site_title'])) {
            $title = (string)$details['site_title'];
        } elseif (!empty($GLOBALS['site_title'])) {
            $title = (string)$GLOBALS['site_title'];
        }
        return array(
            'area'    => $area,
            'title'   => $title,
            'details' => $details,
            'user'    => bc_adm_user($area),
            'host'    => isset($GLOBALS['web_http_host']) ? (string)$GLOBALS['web_http_host'] : '',
        );
    }
}

if (!function_exists('bc_adm_user')) {
    /** The signed-in back-office user, from the session the old headers read. */
    function bc_adm_user($area = null) {
        $area = $area ?: bc_adm_area();
        if ($area === 'spadmin') {
            $name = isset($_SESSION['spadmin_session']) ? (string)$_SESSION['spadmin_session'] : '';
            $row  = isset($GLOBALS['get_logged_spadmin_details']) && is_array($GLOBALS['get_logged_spadmin_details'])
                ? $GLOBALS['get_logged_spadmin_details'] : array();
        } else {
            $name = isset($_SESSION['admin_session']) ? (string)$_SESSION['admin_session'] : '';
            $row  = isset($GLOBALS['get_logged_admin_details']) && is_array($GLOBALS['get_logged_admin_details'])
                ? $GLOBALS['get_logged_admin_details'] : array();
        }
        if ($name === '' && !empty($row['username'])) $name = (string)$row['username'];
        if ($name === '' && !empty($row['email']))    $name = (string)$row['email'];
        return array('name' => $name, 'row' => $row);
    }
}

if (!function_exists('bc_adm_base')) {
    /** Absolute base URL, matching bc_app_base(): $web_http_host when it is set. */
    function bc_adm_base() {
        $site = bc_adm_site();
        if ($site['host'] !== '') return $site['host'];
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host  = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : 'localhost';
        return $proto . '://' . $host;
    }
}

if (!function_exists('bc_adm_current_page')) {
    function bc_adm_current_page() {
        $self = isset($_SERVER['PHP_SELF']) ? (string)$_SERVER['PHP_SELF'] : '';
        return $self === '' ? '' : basename($self);
    }
}

if (!function_exists('bc_adm_url')) {
    /** Link to a page inside the current back office. */
    function bc_adm_url($file, $area = null) {
        $area = $area ?: bc_adm_area();
        $base = bc_adm_base();
        $dir  = $area === 'spadmin' ? 'bc-spadmin' : 'bc-admin';
        return $base . '/' . $dir . '/' . ltrim((string)$file, '/');
    }
}

if (!function_exists('bc_adm_icon')) {
    /** Back-office pages use bootstrap-icons glyphs; emit the same <i> markup. */
    function bc_adm_icon($name, $class = '') {
        $name = preg_replace('/^bi-/', '', (string)$name);
        $cls  = $class !== '' ? ' ' . $class : '';
        return '<i class="bi bi-' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . $cls . '" aria-hidden="true"></i>';
    }
}

if (!function_exists('bc_adm_item_visible')) {
    /**
     * An item's gates. Same rule as the app shell: every gate defaults to visible,
     * so a page included before the fintech layer loads degrades to shown.
     */
    function bc_adm_item_visible($item, $area = null) {
        if (!empty($item['service'])) {
            if (!function_exists('isServiceEnabled')) return true;
            if (!isServiceEnabled($item['service'])) return false;
        }
        // An entry whose page does not exist in this edition is dead weight in the
        // menu (e.g. the standalone edition has no Fund/Self*/Renew pages, and had
        // no USSDChannel page). Hide it instead of linking to a 404.
        if (!empty($item['href'])) {
            $area = $area ?: bc_adm_area();
            $dir  = $area === 'spadmin' ? 'bc-spadmin' : 'bc-admin';
            $file = basename(explode('?', (string)$item['href'])[0]);
            if ($file !== '' && !is_file(__DIR__ . '/../' . $dir . '/' . $file)) return false;
        }
        return true;
    }
}

if (!function_exists('bc_adm_hub_slug')) {
    /** URL slug for a menu item with children (the Hub page's ?g= value). */
    function bc_adm_hub_slug($label) {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string)$label));
        return trim($slug, '-');
    }
}

if (!function_exists('bc_adm_hub_find')) {
    /** Find a children-bearing menu item (either area) by its hub slug. */
    function bc_adm_hub_find($area, $slug) {
        foreach (bc_adm_menu($area) as $group) {
            foreach ((array)$group['items'] as $item) {
                if (!empty($item['children']) && bc_adm_hub_slug($item['label']) === (string)$slug) {
                    return $item;
                }
            }
        }
        return null;
    }
}

if (!function_exists('bc_adm_item_icon')) {
    /**
     * An icon that fits the child page itself. Menu children carry no icon key,
     * so the Hub matrix used to repeat the parent item's glyph on every card.
     * Resolution: an explicit 'icon' key wins, then a per-page map, then a
     * label-keyword fallback.
     */
    function bc_adm_item_icon($item) {
        if (!empty($item['icon'])) return (string)$item['icon'];
        // Print variants share one page; give each type its own glyph.
        $href = (string)($item['href'] ?? '');
        if (strpos($href, 'DataBundleCard.php') !== false) {
            foreach (array('airtime' => 'phone', 'cable' => 'tv', 'electric' => 'plug', 'exam' => 'pencil-square', 'betting' => 'trophy', 'data' => 'wifi') as $type => $icon) {
                if (strpos($href, 'type=' . $type) !== false) return $icon;
            }
        }
        $file = basename(explode('?', $href)[0]);
        $map = array(
            'Dashboard.php' => 'grid', 'SiteMap.php' => 'grid-3x3-gap', 'AccountSettings.php' => 'gear',
            'Users.php' => 'people', 'CreateUser.php' => 'person-plus', 'UserEdit.php' => 'person-gear',
            'Transactions.php' => 'list-ul', 'BatchTransactions.php' => 'layers', 'SelfTransactions.php' => 'person-lines-fill',
            'PaymentOrders.php' => 'receipt', 'SelfPaymentOrders.php' => 'receipt-cutoff', 'Withdrawals.php' => 'cash-coin',
            'FundTransferRequests.php' => 'arrow-left-right', 'ShareFund.php' => 'share', 'Fund.php' => 'wallet2',
            'StatusMessage.php' => 'megaphone', 'EmailTemplates.php' => 'envelope-paper', 'SendMail.php' => 'envelope',
            'AppUpdateBroadcast.php' => 'broadcast', 'IDBlockingSystem.php' => 'shield-lock', 'TransactionLimits.php' => 'sliders',
            'SalesCalculator.php' => 'calculator', 'SenderIDRequests.php' => 'send-check', 'SelfSubmitPayment.php' => 'cash-stack',
            'PaymentGateway.php' => 'credit-card', 'LoyaltySettings.php' => 'award', 'LoyaltyOverview.php' => 'graph-up-arrow', 'CoinConversions.php' => 'arrow-repeat',
            'CryptoHub.php' => 'currency-bitcoin', 'CryptoInvoices.php' => 'file-earmark-text', 'FloatServiceIcons.php' => 'grid-1x2',
            'KYCManagement.php' => 'person-check', 'BusinessKYB.php' => 'building-check', 'SupportChat.php' => 'chat-dots', 'AccountDeletionRequests.php' => 'person-x',
            'ChatSettings.php' => 'chat-square-text', 'BruteForceSecurity.php' => 'shield-exclamation', 'ServiceControl.php' => 'toggles', 'FestiveCelebrations.php' => 'stars',
            'MarketPlace.php' => 'shop', 'ProductSetUp.php' => 'box-seam', 'IdentityAPI.php' => 'fingerprint',
            'Airtime.php' => 'phone', 'GlobalAirtime.php' => 'globe2', 'SharedData.php' => 'diagram-3', 'SmeData.php' => 'database', 'CorporateData.php' => 'building',
            'DirectData.php' => 'hdd-network', 'Cable.php' => 'tv', 'Electric.php' => 'plug', 'Exam.php' => 'pencil-square',
            'Betting.php' => 'trophy', 'BulkSMS.php' => 'chat-square-text', 'DataBundleCard.php' => 'printer',
            'NINCard.php' => 'person-vcard', 'BVNVerification.php' => 'shield-check', 'GiftCard.php' => 'gift',
            'VirtualCard.php' => 'credit-card-2-front', 'ESIM.php' => 'sim', 'RenewSubscription.php' => 'arrow-clockwise', 'SubscriptionHistory.php' => 'clock-history',
            'BlogPosts.php' => 'journal-text', 'BlogCategories.php' => 'tags', 'BlogPostEdit.php' => 'pencil-square',
            'VendorReg.php' => 'person-plus', 'Vendors.php' => 'people', 'VendorRegistrations.php' => 'hourglass-split',
            'UnblockRequests.php' => 'unlock', 'DomainSettings.php' => 'globe', 'DomainChangeRequests.php' => 'arrow-repeat',
            'BillingPackages.php' => 'box-seam', 'AllSubscriptions.php' => 'collection', 'CreateAPI.php' => 'braces',
            'APIRequests.php' => 'key', 'KnowledgeBase.php' => 'book', 'NumberChecker.php' => 'phone-flip',
            'USSDChannel.php' => 'phone', 'AIMarketing.php' => 'robot', 'AISettings.php' => 'cpu',
        );
        if (isset($map[$file])) return $map[$file];
        $label = strtolower((string)($item['label'] ?? ''));
        foreach (array(
            'mail' => 'envelope', 'user' => 'people', 'transaction' => 'list-ul', 'payment' => 'credit-card',
            'fund' => 'wallet2', 'setting' => 'gear', 'security' => 'shield-lock', 'block' => 'shield-lock',
            'domain' => 'globe', 'blog' => 'journal-text', 'post' => 'journal-text', 'api' => 'braces',
            'crypto' => 'currency-bitcoin', 'coin' => 'arrow-repeat', 'kyc' => 'person-check', 'card' => 'credit-card',
            'data' => 'database', 'airtime' => 'phone', 'sms' => 'chat-square-text', 'chat' => 'chat-dots',
            'subscription' => 'collection', 'billing' => 'receipt', 'vendor' => 'people', 'print' => 'printer',
        ) as $needle => $icon) {
            if (strpos($label, $needle) !== false) return $icon;
        }
        return 'circle';
    }
}

if (!function_exists('bc_adm_hub_render')) {
    /**
     * Render a menu item's children as an embossed dark matrix (see bc_app_css).
     * Used by bc-admin/Hub.php and bc-spadmin/Hub.php so the sidebar lists only
     * main items and each section gets a landing page.
     */
    function bc_adm_hub_render($item, $area) {
        $children = array();
        foreach ((array)$item['children'] as $child) {
            if (bc_adm_item_visible($child, $area)) $children[] = $child;
        }
        if (!$children) {
            echo '<div class="pk-matrix__empty">Nothing here is available yet.</div>';
            return;
        }
        echo '<div class="pk-matrix">';
        foreach ($children as $child) {
            echo '<a class="pk-matrix__card" href="' . htmlspecialchars(bc_adm_url((string)$child['href'], $area)) . '">';
            echo '<span class="pk-matrix__icon">' . bc_adm_icon(bc_adm_item_icon($child)) . '</span>';
            echo '<span class="pk-matrix__label">' . htmlspecialchars((string)$child['label']) . '</span>';
            echo '<span class="pk-matrix__go">' . bc_adm_icon('arrow-right-circle') . '</span>';
            echo '</a>';
        }
        echo '</div>';
    }
}

if (!function_exists('bc_adm_menu')) {
    /**
     * The back-office navigation models.
     *
     * Carried across from bc-admin-header.php and bc-spadmin-header.php so there is one
     * definition per area. Item keys:
     *   label    — visible name
     *   href     — page filename inside the area
     *   icon     — bootstrap-icons glyph
     *   match    — filenames that mark this item (or its group) active
     *   service — vendor-wide switch, checked with isServiceEnabled()
     *   children — collapse group contents
     */
    function bc_adm_menu($area = null) {
        $area = $area ?: bc_adm_area();
        // Edition marker (per-tree file): the standalone tree has no
        // RenewSubscription/SubscriptionHistory pages, so its Subscription
        // Manager points at the portal snapshot instead of two 404s.
        if (!function_exists("bc_is_saas_edition") && is_file(__DIR__ . "/bc-edition.php")) include_once(__DIR__ . "/bc-edition.php");
        $bc_menu_is_saas = function_exists("bc_is_saas_edition") ? bc_is_saas_edition() : true;

        if ($area === 'spadmin') {
            return array(
                array('items' => array(
                    array('label' => 'Dashboard',             'href' => 'Dashboard.php',        'icon' => 'grid',            'match' => array('Dashboard.php')),
                    array('label' => 'Platform Guide',        'href' => 'SiteMap.php',          'icon' => 'grid-3x3-gap',    'match' => array('SiteMap.php')),
                    array('label' => 'Global Service Control','href' => 'ServiceControl.php',   'icon' => 'shield-lock',     'match' => array('ServiceControl.php')),
                    array('label' => 'Festive Celebrations',  'href' => 'FestiveCelebrations.php','icon' => 'stars',           'match' => array('FestiveCelebrations.php')),
                    array('label' => 'AI Manager',            'href' => 'AIManagement.php',     'icon' => 'cpu-fill',        'match' => array('AIManagement.php')),
                    array('label' => 'Automation & AI Guide', 'href' => 'AutomationGuide.php',  'icon' => 'journal-text',    'match' => array('AutomationGuide.php')),
                    array('label' => 'USSD Channel Access',   'href' => 'USSDAccessFee.php',    'icon' => 'phone',           'match' => array('USSDAccessFee.php')),
                    array('label' => 'System Update',         'href' => 'UpdateSystem.php',     'icon' => 'cloud-arrow-up',  'match' => array('UpdateSystem.php')),
                )),
                array('label' => 'Management', 'items' => array(
                    array('label' => 'Manage Vendors', 'icon' => 'menu-button-wide', 'match' => array('VendorReg.php','Vendors.php','VendorRegistrations.php','UnblockRequests.php','DomainSettings.php','DomainChangeRequests.php'), 'children' => array(
                        array('label' => 'Add Vendor',            'href' => 'VendorReg.php',            'match' => array('VendorReg.php')),
                        array('label' => 'View Vendors',          'href' => 'Vendors.php',              'match' => array('Vendors.php')),
                        array('label' => 'Pending Registrations', 'href' => 'VendorRegistrations.php',  'match' => array('VendorRegistrations.php')),
                        array('label' => 'Vendor Signup Security', 'href' => 'VendorRegistrationSettings.php', 'match' => array('VendorRegistrationSettings.php')),
                        array('label' => 'Unblock Requests',      'href' => 'UnblockRequests.php',      'match' => array('UnblockRequests.php')),
                        array('label' => 'Domain Settings',       'href' => 'DomainSettings.php',       'match' => array('DomainSettings.php')),
                        array('label' => 'Domain Requests',       'href' => 'DomainChangeRequests.php', 'match' => array('DomainChangeRequests.php')),
                    )),
                    array('label' => 'Manage Billings', 'icon' => 'menu-button-wide', 'match' => array('BillingPackages.php','AllSubscriptions.php'), 'children' => array(
                        array('label' => 'Billing Packages',  'href' => 'BillingPackages.php',  'match' => array('BillingPackages.php')),
                        array('label' => 'All Subscriptions', 'href' => 'AllSubscriptions.php', 'match' => array('AllSubscriptions.php')),
                    )),
                    array('label' => 'Manage API', 'icon' => 'menu-button-wide', 'match' => array('CreateAPI.php','MarketPlace.php'), 'children' => array(
                        array('label' => 'Add API',          'href' => 'CreateAPI.php',   'match' => array('CreateAPI.php')),
                        array('label' => 'View MarketPlace', 'href' => 'MarketPlace.php', 'match' => array('MarketPlace.php')),
                    )),
                    array('label' => 'Compliance', 'icon' => 'shield-check', 'match' => array('KYCManagement.php','VendorKYC.php'), 'children' => array(
                        array('label' => 'User KYC Review',   'href' => 'KYCManagement.php', 'match' => array('KYCManagement.php')),
                        array('label' => 'Vendor KYC Review', 'href' => 'VendorKYC.php',     'match' => array('VendorKYC.php')),
                    )),
                    array('label' => 'Manage Users', 'icon' => 'people', 'match' => array('Users.php'), 'children' => array(
                        array('label' => 'All Users', 'href' => 'Users.php', 'match' => array('Users.php')),
                    )),
                    array('label' => 'Manage Notification', 'icon' => 'menu-button-wide', 'match' => array('StatusMessage.php','SendMail.php'), 'children' => array(
                        array('label' => 'Update Status Message', 'href' => 'StatusMessage.php', 'match' => array('StatusMessage.php')),
                        array('label' => 'Send Mail',             'href' => 'SendMail.php',      'match' => array('SendMail.php')),
                    )),
                )),
                array('items' => array(
                    array('label' => 'Crypto operations', 'href' => 'CryptoOverview.php', 'icon' => 'currency-bitcoin', 'match' => array('CryptoOverview.php')),
                    array('label' => 'Payment Gateway', 'href' => 'PaymentGateway.php',     'icon' => 'credit-card',  'match' => array('PaymentGateway.php')),
                    array('label' => 'Fund Vendor',     'href' => 'ShareFund.php',          'icon' => 'cash-stack',   'match' => array('ShareFund.php')),
                    array('label' => 'Transactions',    'href' => 'Transactions.php',       'icon' => 'list-check',   'match' => array('Transactions.php')),
                    array('label' => 'Payment Orders',  'href' => 'PaymentOrders.php',      'icon' => 'receipt',      'match' => array('PaymentOrders.php')),
                    array('label' => 'Email Templates', 'href' => 'EmailTemplates.php',     'icon' => 'envelope',     'match' => array('EmailTemplates.php')),
                    array('label' => 'Reports',         'href' => 'SubscriptionReports.php','icon' => 'bar-chart',   'match' => array('SubscriptionReports.php')),
                    array('label' => 'Account Settings', 'href' => 'AccountSettings.php',   'icon' => 'gear',         'match' => array('AccountSettings.php')),
                    array('label' => 'Session Security', 'href' => 'BruteForceSecurity.php','icon' => 'shield-exclamation','match' => array('BruteForceSecurity.php')),
                    array('label' => 'Anti-Malware',     'href' => 'AntiMalware.php',       'icon' => 'shield-shaded', 'match' => array('AntiMalware.php')),
                    array('label' => 'Cron Jobs',       'href' => 'CronJobs.php',           'icon' => 'clock-history','match' => array('CronJobs.php')),
                    array('label' => 'Update System',   'href' => 'UpdateSystem.php',       'icon' => 'cloud-arrow-up','match' => array('UpdateSystem.php')),
                )),
            );
        }

        return array(
            array('items' => array(
                array('label' => 'Dashboard',      'href' => 'Dashboard.php',    'icon' => 'grid',          'match' => array('Dashboard.php')),
                array('label' => 'Platform Guide', 'href' => 'SiteMap.php',      'icon' => 'grid-3x3-gap',  'match' => array('SiteMap.php')),
                array('label' => 'AI Business Suite', 'icon' => 'cpu-fill', 'service' => 'ai_suite',
                      'match' => array('AISettings.php','AIMarketing.php','ChatSettings.php'), 'children' => array(
                    array('label' => 'AI Business Suite',       'href' => 'AISettings.php',              'match' => array('AISettings.php')),
                    array('label' => 'AI Support Settings',     'href' => 'AISettings.php?tab=support',  'match' => array('AISettings.php','ChatSettings.php')),
                    array('label' => 'Security Sentinel',       'href' => 'AISettings.php?tab=sentinel', 'match' => array('AISettings.php')),
                    array('label' => 'Antivirus & AI Reports',  'href' => 'AISettings.php?tab=reports',  'match' => array('AISettings.php')),
                    array('label' => 'AI Marketing Studio',     'href' => 'AIMarketing.php',             'match' => array('AIMarketing.php')),
                )),
                array('label' => 'USSD Channel', 'href' => 'USSDChannel.php',   'icon' => 'phone',         'match' => array('USSDChannel.php')),
                array('label' => 'Anti-Malware', 'href' => 'AntiMalware.php',   'icon' => 'shield-shaded', 'match' => array('AntiMalware.php')),
                array('label' => 'Festive Celebrations', 'href' => 'FestiveCelebrations.php', 'icon' => 'stars', 'match' => array('FestiveCelebrations.php')),
            )),
            array('label' => 'Business Management', 'items' => array(
                array('label' => 'Manage User', 'icon' => 'menu-button-wide',
                      'match' => array('CreateUser.php','KnowledgeBase.php','Users.php','AccountDeletionRequests.php','Transactions.php','BatchTransactions.php','PaymentOrders.php','FundTransferRequests.php','ShareFund.php','APIRequests.php','NumberChecker.php','CryptoInvoices.php','Withdrawals.php'),
                      'children' => array(
                    array('label' => 'Create User',           'href' => 'CreateUser.php',           'match' => array('CreateUser.php')),
                    array('label' => 'API Access Requests',   'href' => 'APIRequests.php',          'match' => array('APIRequests.php')),
                    array('label' => 'Knowledge Base',        'href' => 'KnowledgeBase.php',        'match' => array('KnowledgeBase.php')),
                    array('label' => 'Users',                 'href' => 'Users.php',                'match' => array('Users.php')),
                    array('label' => 'Account Deletion Requests', 'href' => 'AccountDeletionRequests.php', 'match' => array('AccountDeletionRequests.php')),
                    array('label' => 'Crypto Invoices',       'href' => 'CryptoInvoices.php',       'match' => array('CryptoInvoices.php')),
                    array('label' => 'Transactions',          'href' => 'Transactions.php',         'match' => array('Transactions.php')),
                    array('label' => 'Number Credit Checker', 'href' => 'NumberChecker.php',        'match' => array('NumberChecker.php')),
                    array('label' => 'Batch Transactions',    'href' => 'BatchTransactions.php',   'match' => array('BatchTransactions.php')),
                    array('label' => 'Payment Orders',        'href' => 'PaymentOrders.php',        'match' => array('PaymentOrders.php')),
                    array('label' => 'Withdrawal Requests',   'href' => 'Withdrawals.php',          'match' => array('Withdrawals.php')),
                    array('label' => 'Fund Transfer Requests','href' => 'FundTransferRequests.php', 'match' => array('FundTransferRequests.php')),
                    array('label' => 'Fund User',             'href' => 'ShareFund.php',            'match' => array('ShareFund.php')),
                )),
                array('label' => 'System Function', 'icon' => 'menu-button-wide',
                      'match' => array('AccountSettings.php','Fund.php','StatusMessage.php','EmailTemplates.php','SendMail.php','AppUpdateBroadcast.php','IDBlockingSystem.php','TransactionLimits.php','SalesCalculator.php','SenderIDRequests.php','SelfTransactions.php','SelfSubmitPayment.php','SelfPaymentOrders.php','PaymentGateway.php','LoyaltySettings.php','LoyaltyOverview.php','CoinConversions.php','CryptoHub.php','FloatServiceIcons.php','KYCManagement.php','BusinessKYB.php','ServiceReconciliation.php','SupportChat.php','ChatSettings.php','BruteForceSecurity.php','ServiceControl.php'),
                      'children' => array(
                    array('label' => 'Account Settings',     'href' => 'AccountSettings.php',     'match' => array('AccountSettings.php')),
                    array('label' => 'Fund Wallet',          'href' => 'Fund.php',                'match' => array('Fund.php')),
                    array('label' => 'Status Message',       'href' => 'StatusMessage.php',       'match' => array('StatusMessage.php')),
                    array('label' => 'Email Templates',      'href' => 'EmailTemplates.php',      'match' => array('EmailTemplates.php')),
                    array('label' => 'Mail Sender',          'href' => 'SendMail.php',            'match' => array('SendMail.php')),
                    array('label' => 'App Update Broadcast', 'href' => 'AppUpdateBroadcast.php',  'match' => array('AppUpdateBroadcast.php')),
                    array('label' => 'ID Blocking System',   'href' => 'IDBlockingSystem.php',    'match' => array('IDBlockingSystem.php')),
                    array('label' => 'Transaction Limits',   'href' => 'TransactionLimits.php',   'match' => array('TransactionLimits.php')),
                    array('label' => 'Sales Calculator',     'href' => 'SalesCalculator.php',     'match' => array('SalesCalculator.php')),
                    array('label' => 'Sender ID Requests',   'href' => 'SenderIDRequests.php',    'match' => array('SenderIDRequests.php')),
                    array('label' => 'My Transactions',      'href' => 'SelfTransactions.php',    'match' => array('SelfTransactions.php')),
                    array('label' => 'My Submit Payment',    'href' => 'SelfSubmitPayment.php',   'match' => array('SelfSubmitPayment.php')),
                    array('label' => 'My Payment Orders',    'href' => 'SelfPaymentOrders.php',   'match' => array('SelfPaymentOrders.php')),
                    array('label' => 'Payment Gateway',      'href' => 'PaymentGateway.php',      'match' => array('PaymentGateway.php')),
                    array('label' => 'Loyalty Settings',     'href' => 'LoyaltySettings.php',     'match' => array('LoyaltySettings.php')),
                    array('label' => 'User Spending & Coins','href' => 'LoyaltyOverview.php',     'match' => array('LoyaltyOverview.php')),
                    array('label' => 'Coin Conversions',     'href' => 'CoinConversions.php',     'match' => array('CoinConversions.php')),
                    array('label' => 'Crypto operations', 'href' => 'CryptoOverview.php', 'icon' => 'currency-bitcoin', 'match' => array('CryptoOverview.php')),
                    array('label' => 'Crypto',               'href' => 'CryptoHub.php',           'match' => array('CryptoHub.php')),
                    array('label' => 'Float Service Icons',  'href' => 'FloatServiceIcons.php',   'match' => array('FloatServiceIcons.php')),
                    array('label' => 'KYC Management',       'href' => 'KYCManagement.php',       'match' => array('KYCManagement.php')),
                    array('label' => 'Service Reconciliation (read only)', 'href' => 'ServiceReconciliation.php', 'match' => array('ServiceReconciliation.php')),
                    array('label' => 'Business KYB',         'href' => 'BusinessKYB.php',         'match' => array('BusinessKYB.php')),
                    array('label' => 'Support Chat',         'href' => 'SupportChat.php',         'match' => array('SupportChat.php')),
                    array('label' => 'Brute Force Security',  'href' => 'BruteForceSecurity.php',  'match' => array('BruteForceSecurity.php')),
                    array('label' => 'Service Control Center','href' => 'ServiceControl.php',      'match' => array('ServiceControl.php')),
                    ...($bc_menu_is_saas ? array() : array(array('label' => 'System Update', 'href' => 'UpdateSystem.php', 'match' => array('UpdateSystem.php')))),
                )),
            )),
            array('label' => 'Service Operations', 'items' => array(
                array('label' => 'API Manager', 'icon' => 'menu-button-wide',
                      'match' => array('MarketPlace.php','ProductSetUp.php','IdentityAPI.php','Airtime.php','GlobalAirtime.php','SharedData.php','SmeData.php','CorporateData.php','DirectData.php','Cable.php','Electric.php','Exam.php','Betting.php','BulkSMS.php','DataBundleCard.php','NINCard.php','BVNVerification.php','GiftCard.php','VirtualCard.php','ESIM.php'),
                      'children' => array(
                    array('label' => 'MarketPlace',              'href' => 'MarketPlace.php',      'match' => array('MarketPlace.php')),
                    array('label' => 'Product SetUp',            'href' => 'ProductSetUp.php',     'match' => array('ProductSetUp.php')),
                    array('label' => 'Identity Services Manager','href' => 'IdentityAPI.php',      'match' => array('IdentityAPI.php')),
                    array('label' => 'Airtime',                  'href' => 'Airtime.php',          'match' => array('Airtime.php')),
                    array('label' => 'Global Airtime API',       'href' => 'GlobalAirtime.php',    'match' => array('GlobalAirtime.php')),
                    array('label' => 'Shared Data',              'href' => 'SharedData.php',       'match' => array('SharedData.php')),
                    array('label' => 'SME Data',                 'href' => 'SmeData.php',          'match' => array('SmeData.php')),
                    array('label' => 'Corporate Data',           'href' => 'CorporateData.php',    'match' => array('CorporateData.php')),
                    array('label' => 'Direct Data',              'href' => 'DirectData.php',       'match' => array('DirectData.php')),
                    array('label' => 'Cable TV',                 'href' => 'Cable.php',            'match' => array('Cable.php')),
                    array('label' => 'Electricity',              'href' => 'Electric.php',         'match' => array('Electric.php')),
                    array('label' => 'Exam Pins',                'href' => 'Exam.php',             'match' => array('Exam.php')),
                    array('label' => 'Betting',                  'href' => 'Betting.php',          'match' => array('Betting.php')),
                    array('label' => 'Bulk SMS',                 'href' => 'BulkSMS.php',          'match' => array('BulkSMS.php')),
                    array('label' => 'Print Data Card',          'href' => 'DataBundleCard.php',   'match' => array('DataBundleCard.php')),
                    array('label' => 'Print Airtime Card',       'href' => 'DataBundleCard.php?type=airtime', 'match' => array('DataBundleCard.php')),
                    array('label' => 'Print Cable Card',         'href' => 'DataBundleCard.php?type=cable',   'match' => array('DataBundleCard.php')),
                    array('label' => 'Print Electric Token',     'href' => 'DataBundleCard.php?type=electric','match' => array('DataBundleCard.php')),
                    array('label' => 'Print Exam Pin',           'href' => 'DataBundleCard.php?type=exam',    'match' => array('DataBundleCard.php')),
                    array('label' => 'Print Betting Card',       'href' => 'DataBundleCard.php?type=betting', 'match' => array('DataBundleCard.php')),
                    array('label' => 'NIN Slip Requests',        'href' => 'NINCard.php',          'match' => array('NINCard.php')),
                    array('label' => 'BVN Verify Requests',      'href' => 'BVNVerification.php',  'match' => array('BVNVerification.php')),
                    array('label' => 'Gift Card',                'href' => 'GiftCard.php',         'match' => array('GiftCard.php')),
                    array('label' => 'Virtual Card',             'href' => 'VirtualCard.php',      'match' => array('VirtualCard.php')),
                    array('label' => 'Travel eSIM API',          'href' => 'ESIM.php',             'match' => array('ESIM.php')),
                )),
                array('label' => 'Subscription Manager', 'icon' => 'gem',
                      'match' => array('RenewSubscription.php','SubscriptionHistory.php','VendorPortal.php'), 'children' => $bc_menu_is_saas ? array(
                    array('label' => 'Renew Subscription',  'href' => 'RenewSubscription.php',  'match' => array('RenewSubscription.php')),
                    array('label' => 'Subscription History','href' => 'SubscriptionHistory.php','match' => array('SubscriptionHistory.php')),
                ) : array(
                    array('label' => 'View Subscription',   'href' => 'VendorPortal.php',       'match' => array('VendorPortal.php')),
                )),
                array('label' => 'Blog Manager', 'icon' => 'journal-text',
                      'match' => array('BlogPosts.php','BlogCategories.php'), 'children' => array(
                    array('label' => 'Posts',      'href' => 'BlogPosts.php',      'match' => array('BlogPosts.php')),
                    array('label' => 'Categories', 'href' => 'BlogCategories.php', 'match' => array('BlogCategories.php')),
                )),
            )),
        );
    }
}

if (!function_exists('bc_adm_head')) {
    /**
     * The <head>. $opts keys: 'area', 'css' (extra stylesheet hrefs),
     * 'brand' (brand colour override), 'title' handled by the first argument.
     */
    function bc_adm_head($title, $opts = array()) {
        $req_method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $is_prefetch = (($_SERVER['HTTP_X_PK_PREFETCH'] ?? '') === '1');
        if ($req_method === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
            if ($is_prefetch || (empty($opts['keep_session']) && empty($_SESSION['product_purchase_response']) && empty($_SESSION['admin_to_user_redirect']))) {
                if (function_exists('bc_generate_csrf_token')) {
                    bc_generate_csrf_token();
                }
                @session_write_close();
            }
        }
        $area   = bc_adm_area($opts);
        $site   = bc_adm_site($area);
        $brand  = isset($opts['brand']) ? (string)$opts['brand'] : bc_adm_colour($site['details']);
        $title  = $title !== '' ? (string)$title : $site['title'];
        $extra  = isset($opts['css']) && is_array($opts['css']) ? $opts['css'] : array();
        ?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="<?php echo htmlspecialchars($brand, ENT_QUOTES, 'UTF-8'); ?>">
    <meta name="author" content="Philmore Codes">
    <?php if (!empty($site['details']['site_desc'])): ?>
    <meta name="description" content="<?php echo htmlspecialchars((string)$site['details']['site_desc'], ENT_QUOTES, 'UTF-8'); ?>">
    <?php endif; ?>
    <title><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></title>
    <link rel="stylesheet" href="../assets-2/vendor/bootstrap-icons/bootstrap-icons.min.css">
    <?php foreach ($extra as $href): ?>
    <link rel="stylesheet" href="<?php echo htmlspecialchars((string)$href, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endforeach; ?>
    <?php
    // The app shell owns the design tokens and the Bootstrap-compat layer; this shell
    // only adds what the back offices need on top.
    if (!function_exists('bc_app_css')) {
        require_once __DIR__ . '/bc-plate-app.php';
    }
    bc_app_css($brand);
    bc_adm_css($brand, $area);
    ?>
    <script data-pk-shell-script="1">(function(){try{if(localStorage.getItem('bc_adm_theme')==='dark'){document.documentElement.classList.add('dark');}}catch(e){}})();</script>
</head>
        <?php
    }
}

if (!function_exists('bc_adm_css')) {
    /** Back-office additions: nav group headings, the topbar profile menu, print tweaks. */
    function bc_adm_css($brand, $area) {
        ?><style data-pk-shell-style="1">
        #pkAdmSpaBar {
            position: fixed; top: 0; left: 0; height: 2.5px; width: 0; opacity: 0; z-index: 2600;
            background: linear-gradient(90deg, var(--brand), #38bdf8);
            transition: width .16s ease, opacity .14s ease; pointer-events: none;
        }
        #pkAdmMain.is-spa-busy { opacity: .68; transition: opacity .1s ease; }
        .pk-adm-subbar {
            background: var(--surface); border-bottom: 1px solid var(--line);
            padding: 8px 22px; overflow-x: auto; scrollbar-width: none; -webkit-overflow-scrolling: touch;
        }
        .pk-adm-subbar[hidden] { display: none !important; }
        .pk-adm-subbar::-webkit-scrollbar { display: none; }
        .pk-adm-subbar__inner { display: flex; align-items: center; gap: 6px; width: max-content; min-width: 100%; }
        .pk-adm-subtab {
            display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 999px;
            font-size: .8rem; font-weight: 600; color: var(--muted); background: var(--wash);
            border: 1px solid var(--line); text-decoration: none; white-space: nowrap;
            transition: background .12s ease, color .12s ease, border-color .12s ease;
        }
        .pk-adm-subtab:hover { color: var(--brand-ink, var(--brand)); border-color: var(--brand); text-decoration: none; }
        .pk-adm-subtab.is-active { background: var(--brand); border-color: var(--brand); color: var(--brand-fg, #fff); }
        .pk-app__glink[data-pk-adm-group] .pk-app__chev { transition: transform .16s ease; }
        .pk-app__glink[data-pk-adm-group][aria-expanded="true"] .pk-app__chev { transform: rotate(90deg); }
        @media (max-width: 1080px) { .pk-adm-subbar { padding: 8px 14px; } }
        /* User confirmations can live after the content wrapper. Never depend on
           wrapper-scoped Bootstrap compatibility rules for these security forms. */
        #sec33UserModal:not([open]):not(.show) { display: none !important; }
        dialog#sec33UserModal { position: fixed; inset: 0; margin: auto; box-sizing: border-box;
            width: min(94vw, 520px); max-height: 90vh; overflow: auto; padding: 0;
            background: #fff; color: #172033; border: 0; border-radius: 18px;
            box-shadow: 0 24px 80px rgba(0,0,0,.28); }
        #sec33UserModal::backdrop { background: rgba(15,23,42,.6); }
        /* Also cover older cached page markup while a deployment rolls out. */
        div#sec33UserModal.modal.show { display: flex; position: fixed; inset: 0;
            z-index: 2100; align-items: center; justify-content: center;
            padding: 16px; overflow-y: auto; background: rgba(15,23,42,.6); }
        #sec33UserModal .modal-dialog { width: 100%; max-width: 520px; margin: auto; }
        #sec33UserModal .modal-content { box-sizing: border-box; background: #fff; color: #172033;
            padding: 22px; border-radius: 18px; width: 100%; }
        #sec33UserModal .modal-header { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
        #sec33UserModal .modal-title { margin: 0; font-size: 1.1rem; font-weight: 800; }
        #sec33UserModal .modal-body { padding: 18px 0; }
        #sec33UserModal .form-label { display: block; margin-bottom: 8px; }
        #sec33UserModal .form-control { box-sizing: border-box; display: block; width: 100%; min-height: 46px;
            padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 10px; background: #f8fafc; color: #172033; }
        #sec33UserModal .modal-footer { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 10px; }
        #sec33UserModal .btn-close { min-width: 32px; min-height: 32px; cursor: pointer; }
        #sec33UserModal .btn-close::before { content: '\00d7'; font-size: 24px; color: #172033; }
        .pk-app__glabel { letter-spacing: .01em; }
        /* \u00a733 settings tabs: the retired bundle used to hide inactive panes;
           without these rules every pane stacked and the tab rail looked
           distorted. Show the active pane only, and give settings pages a
           proper vertical rail that becomes a scroll strip on small screens. */
        .pk-app__wrap .tab-content > .tab-pane { display: none; }
        .pk-app__wrap .tab-content > .tab-pane.active { display: block; }
        .pk-app__wrap .tab-content > .tab-pane.fade { transition: opacity .15s ease; }
        .pk-app__wrap .tab-content > .tab-pane.fade:not(.show) { opacity: 0; }
        .pk-app__wrap .nav-pills .nav-link { border: 1px solid transparent; color: var(--ink); background: transparent; border-radius: 12px; font-weight: 600; text-align: left; padding: 12px 14px; width: 100%; cursor: pointer; }
        .pk-app__wrap .nav-pills .nav-link:hover { background: var(--wash); }
        .pk-app__wrap .nav-pills .nav-link.active { background: var(--brand); color: var(--brand-fg); }
        .pk-settings-nav { display: flex; flex-direction: column; gap: 6px; flex-wrap: nowrap; }
        .pk-settings-nav .nav-link { display: flex; align-items: center; white-space: normal; }
        .pk-settings-nav .nav-link i { font-size: 1rem; }
        .pk-settings-nav .nav-link::after { content: "\F285"; font-family: "bootstrap-icons"; margin-left: auto; font-size: .8rem; opacity: .55; }
        @media (max-width: 991.98px) {
            .pk-settings-nav { flex-direction: row; overflow-x: auto; padding-bottom: 8px; }
            .pk-settings-nav .nav-link { white-space: nowrap; flex: 0 0 auto; width: auto; }
            .pk-settings-nav .nav-link::after { display: none; }
        }
        .pk-app__wrap .sticky-top { position: sticky; top: 0; }
        /* \u00a737 settings layout: an exact rail/content split on desktop,
           full-width stacked panes on mobile, and the rail card must not
           stay pinned over the settings on small screens. */
        .pk-app__wrap .pk-settings-nav { flex-wrap: nowrap; }
        @media (min-width: 992px) {
            .pk-app__wrap .pk-settings .col-lg-3 { flex: 0 0 calc(25% - 15px); max-width: calc(25% - 15px); }
            .pk-app__wrap .pk-settings .col-lg-9 { flex: 0 0 calc(75% - 5px); max-width: calc(75% - 5px); }
        }
        @media (max-width: 991.98px) {
            .pk-app__wrap .pk-settings .col-lg-3, .pk-app__wrap .pk-settings .col-lg-9 { flex: 1 1 100%; max-width: 100%; }
            .pk-app__wrap .pk-settings .card:has(.pk-settings-nav) { position: static !important; }
        }
        /* Topbar actions are real buttons (icon + label), never bare underlined
           links: solid brand fill, readable on-brand foreground, pill shape. */
        .pk-app__action {
            display: inline-flex; align-items: center; gap: 7px; height: 38px; padding: 0 16px;
            border-radius: 999px; border: 1px solid transparent; font-family: inherit;
            background: var(--brand); color: var(--brand-fg, #fff) !important;
            font-size: .82rem; font-weight: 700; line-height: 1; text-decoration: none !important;
            cursor: pointer; white-space: nowrap;
            box-shadow: 0 8px 18px -8px color-mix(in srgb, var(--brand) 70%, transparent);
            transition: transform .15s ease, box-shadow .15s ease, filter .15s ease;
        }
        .pk-app__action:hover { color: var(--brand-fg, #fff) !important; text-decoration: none !important; transform: translateY(-1px); filter: none; box-shadow: 0 12px 22px -10px color-mix(in srgb, var(--brand) 70%, transparent); }
        .pk-app__action:active { transform: translateY(0); }
        .pk-app__action:focus-visible { outline: 2px solid var(--brand); outline-offset: 2px; }
        .pk-app__action i { font-size: .95rem; }
        .pk-app__action--danger { background: var(--bad); color: #fff !important; box-shadow: 0 8px 18px -8px color-mix(in srgb, var(--bad) 70%, transparent); }
        .pk-app__action--danger:hover { color: #fff !important; box-shadow: 0 12px 22px -10px color-mix(in srgb, var(--bad) 70%, transparent); }
        @media (max-width: 640px) { .pk-app__action { padding: 0 12px; height: 36px; font-size: .78rem; } }
        .pk-app__nav .pk-app__grouphead {
            font-size: .68rem; font-weight: 800; letter-spacing: .12em; text-transform: uppercase;
            color: var(--muted); padding: 18px 18px 6px;
        }
        .pk-app__sub a { font-size: .86rem; }
        .pk-app__badge { margin-left: auto; }
        .pk-app__gicon { display: inline-flex; }
        .pk-app__top .pk-app__titletxt { min-width: 0; flex: 1 1 auto; }
        .pk-app__top .pk-app__title { max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pk-app__top .pk-app__crumb { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pk-app__actions { flex-shrink: 0; }
        .pk-adm__me { display: flex; align-items: center; gap: 10px; width: 100%; max-width: 280px; padding: 10px 14px;
            border-radius: 12px; border: 1px solid var(--line); background: var(--surface); color: var(--ink);
            font: inherit; cursor: pointer; text-align: left; }
        .pk-adm__me:hover { border-color: var(--brand); }
        .pk-adm__memeta { display: flex; flex-direction: column; min-width: 0; }
        .pk-adm__mename { font-weight: 700; font-size: .9rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pk-adm__merole { font-size: .72rem; color: var(--muted); }
        .pk-app__menu { position: absolute; right: 0; top: calc(100% + 8px); min-width: 230px; max-width: calc(100vw - 24px);
            background: var(--surface); border: 1px solid var(--line); border-radius: 14px;
            box-shadow: var(--shadow); padding: 8px; display: none; z-index: 60; }
        .pk-app__menuhead strong { overflow-wrap: anywhere; }
        @media (max-width: 767.98px) {
            .pk-app__top { gap: 8px; }
            .pk-app__top .pk-app__title { font-size: .96rem; }
            .pk-app__actions { gap: 6px; }
            .pk-adm__me {
                width: 38px; height: 38px; max-width: none; padding: 0; gap: 0;
                justify-content: center; border-radius: 999px;
            }
            .pk-adm__me .pk-app__avatar { width: 32px; height: 32px; font-size: .82rem; }
            .pk-adm__memeta, .pk-adm__me .pk-app__chev { display: none; }
        }
        .pk-app__menu.is-open { display: block; }
        .pk-app__wrap .dropdown, .pk-app__wrap .btn-group { position: relative; }
        .pk-app__wrap .dropdown-menu { position: absolute; right: 0; top: calc(100% + 6px); z-index: 65; display: none; min-width: 220px;
            background: var(--surface); border: 1px solid var(--line); border-radius: 14px; box-shadow: var(--shadow); padding: 6px; list-style: none; margin: 0; }
        .pk-app__wrap .dropdown-menu.show { display: block; }
        .swal2-container { z-index: 2500 !important; }
        .pk-app__wrap .dropdown-item { display: flex; align-items: center; gap: 8px; width: 100%; padding: 9px 12px; border: 0; background: none;
            border-radius: 10px; color: var(--ink); text-decoration: none; font-size: .88rem; text-align: left; cursor: pointer; }
        .pk-app__wrap .dropdown-item:hover { background: var(--wash); color: var(--brand-ink, var(--brand)); }
        .pk-app__wrap .dropdown-divider { border: 0; border-top: 1px solid var(--line); margin: 6px 4px; }
        .pk-app__menu a { display: flex; align-items: center; gap: 10px; padding: 10px 12px;
            border-radius: 10px; color: var(--ink); text-decoration: none; font-size: .88rem; }
        .pk-app__menu a:hover { background: var(--wash); color: var(--brand); }
        .pk-app__menu hr { border: 0; border-top: 1px solid var(--line); margin: 6px 4px; }
        /* DataTables and Quill render inside the compat layer; keep them legible. */
        .pk-app__wrap .dataTables_wrapper .dataTables_paginate .paginate_button {
            border: 1px solid var(--line) !important; border-radius: 8px !important;
            padding: 4px 10px !important; margin: 0 2px; background: var(--surface) !important; color: var(--ink) !important; }
        .pk-app__wrap .dataTables_wrapper .dataTables_paginate .paginate_button.current {
            background: var(--brand) !important; border-color: var(--brand) !important; color: var(--brand-fg, #fff) !important; }
        .pk-app__wrap .dataTables_wrapper .dataTables_filter input,
        .pk-app__wrap .dataTables_wrapper .dataTables_length select {
            border: 1px solid var(--line); border-radius: 8px; padding: 6px 10px; background: var(--surface); color: var(--ink); }
        .pk-app__wrap .dataTables_wrapper table.dataTable thead th { border-bottom: 1px solid var(--line); }
        .pk-app__wrap .ql-toolbar.ql-snow, .pk-app__wrap .ql-container.ql-snow { border-color: var(--line); }
        .pk-app__wrap .ql-container.ql-snow { background: var(--surface); color: var(--ink); }
        .pk-app__wrap .tox-tinymce { border: 1px solid var(--line) !important; border-radius: 10px !important; }
        @media print {
            .pk-app__side, .pk-app__top, .pk-app__scrim, .pk-app__foot, .no-print { display: none !important; }
            .pk-app__main { margin-left: 0 !important; }
            .pk-app__wrap { padding: 0 !important; }
        }
        /* DataGifting DGV7.0 Admin Shell Redesign (2026-11): refined sidebar, frosted topbar & dark mode */
        :root { --wash: #f4f7fb; --side-w: 264px; }
        body { background: var(--wash); color: var(--ink); }
        .pk-app__side { width: var(--side-w); border-right: 1px solid rgba(226, 232, 240, .85); }
        .pk-app__brand { min-height: 64px; padding: 12px 16px; border-bottom: 1px solid var(--line); }
        .pk-app__mark {
            width: 36px; height: 36px; border-radius: 12px;
            background: linear-gradient(135deg, var(--brand), color-mix(in srgb, var(--brand) 68%, #4f46e5));
            color: var(--brand-fg, #fff);
            box-shadow: 0 8px 18px -6px color-mix(in srgb, var(--brand) 55%, transparent);
        }
        .pk-app__brandtxt { font-size: .86rem; font-weight: 800; letter-spacing: -.015em; }
        .pk-app__brandsub {
            display: inline-block; width: fit-content; margin-top: 3px; padding: 1px 6px; border-radius: 5px;
            font-size: 9px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase;
            background: rgba(var(--bs-primary-rgb), .10); color: var(--brand-ink);
            border: 1px solid rgba(var(--bs-primary-rgb), .22);
        }
        .pk-app__nav { padding: 14px 12px 18px; }
        .pk-app__nav .pk-app__grouphead { font-size: 10px; letter-spacing: .12em; padding: 16px 12px 6px; }
        .pk-app__glink {
            padding: 9px 12px; border-radius: 12px; font-size: .8rem; font-weight: 600;
            color: var(--muted); transition: background .15s ease, color .15s ease, box-shadow .15s ease;
        }
        .pk-app__glink:hover { color: var(--ink); background: var(--wash); text-decoration: none; }
        .pk-app__glink .pk-app__gicon { background: transparent; color: var(--muted); width: 22px; height: 22px; border-radius: 6px; font-size: .95rem; }
        .pk-app__glink:hover .pk-app__gicon { color: var(--brand-ink); }
        .pk-app__glink.is-active:not([data-pk-adm-group]) {
            background: linear-gradient(90deg, var(--brand), color-mix(in srgb, var(--brand) 72%, #4f46e5));
            color: var(--brand-fg, #fff) !important;
            box-shadow: 0 10px 22px -10px color-mix(in srgb, var(--brand) 72%, transparent);
        }
        .pk-app__glink.is-active:not([data-pk-adm-group]) .pk-app__gicon { background: rgba(255,255,255,.16); color: var(--brand-fg, #fff); }
        .pk-app__glink[data-pk-adm-group].is-active,
        .pk-app__glink[data-pk-adm-group][aria-expanded="true"] {
            background: rgba(var(--bs-primary-rgb), .08); color: var(--brand-ink);
        }
        .pk-app__glink[data-pk-adm-group].is-active .pk-app__gicon,
        .pk-app__glink[data-pk-adm-group][aria-expanded="true"] .pk-app__gicon {
            background: transparent; color: var(--brand-ink);
        }
        .pk-app__sub.pk-adm__side-sub { padding: 3px 0 6px 38px; }
        .pk-app__slink { font-size: .74rem; padding: 6px 10px; border-radius: 8px; }
        .pk-app__user {
            margin: 10px 12px 12px; padding: 10px 12px; border-radius: 12px;
            background: var(--wash); border: 1px solid var(--line);
        }
        .pk-app__user:hover { border-color: color-mix(in srgb, var(--brand) 45%, var(--line)); text-decoration: none; }
        .pk-app__user .pk-app__avatar {
            background: linear-gradient(135deg, var(--brand), color-mix(in srgb, var(--brand) 65%, #4f46e5));
        }
        .pk-app__top {
            min-height: 64px; padding: 10px 24px;
            background: rgba(255, 255, 255, .86);
            backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
            border-bottom: 1px solid rgba(226, 232, 240, .85);
        }
        .pk-app__top .pk-app__title { font-size: .98rem; font-weight: 800; letter-spacing: -.015em; line-height: 1.2; }
        .pk-app__top .pk-app__crumb { font-size: .7rem; margin-top: 1px; }
        .pk-adm-iconbtn {
            position: relative; display: inline-flex; align-items: center; justify-content: center;
            width: 38px; height: 38px; padding: 0; border-radius: 999px;
            border: 1px solid var(--line); background: var(--wash); color: var(--ink);
            font-size: .95rem; cursor: pointer; transition: background .15s ease, border-color .15s ease, transform .15s ease;
        }
        .pk-adm-iconbtn:hover { background: var(--surface); border-color: var(--brand); transform: translateY(-1px); }
        .pk-adm-iconbtn--theme { border-radius: 12px; }
        .pk-adm-iconbtn__badge {
            position: absolute; top: -3px; right: -3px; min-width: 17px; height: 17px; padding: 0 4px;
            border-radius: 999px; background: #ef4444; color: #fff; font-size: .64rem; font-weight: 800;
            display: inline-flex; align-items: center; justify-content: center;
            border: 2px solid var(--surface); line-height: 1;
        }
        .pk-adm__me {
            border-radius: 999px; padding: 4px 12px 4px 4px; background: var(--wash);
            border: 1px solid var(--line); gap: 9px;
        }
        .pk-adm__me .pk-app__avatar {
            width: 30px; height: 30px; font-size: .78rem;
            background: linear-gradient(135deg, var(--brand), color-mix(in srgb, var(--brand) 65%, #4f46e5));
        }
        .pk-adm__mename { font-size: .76rem; line-height: 1.2; }
        .pk-adm__merole { font-size: .64rem; line-height: 1.1; }
        .pk-app__foot {
            border-top: 1px solid var(--line); padding: 16px 24px 22px;
            display: flex; flex-wrap: wrap; align-items: center; gap: 14px;
            font-size: .76rem; color: var(--muted);
        }
        .pk-app__foot a { font-weight: 700; color: var(--ink); text-decoration: underline; }
        .pk-app__foot a:hover { color: var(--brand-ink); }
        #pkAdmThemeBtn .pk-theme-sun { display: none; }
        html.dark #pkAdmThemeBtn .pk-theme-sun { display: inline-block; }
        html.dark #pkAdmThemeBtn .pk-theme-moon { display: none; }
        html.dark {
            color-scheme: dark;
            --wash: #020617;
            --surface: #0f172a;
            --line: #1e293b;
            --ink: #f1f5f9;
            --muted: #94a3b8;
            --wash-rgb: 15, 23, 42;
            --ink-rgb: 241, 245, 249;
            --muted-rgb: 148, 163, 184;
            --shadow: 0 20px 48px rgba(0, 0, 0, .5);
        }
        html.dark .pk-app__bg {
            background:
                radial-gradient(760px 420px at 8% -6%, rgba(var(--bs-primary-rgb), .18), transparent 70%),
                radial-gradient(720px 460px at 94% 6%, rgba(var(--bs-primary-rgb), .12), transparent 70%),
                #020617;
        }
        html.dark .pk-app__side { background: #0f172a; border-right-color: #1e293b; }
        html.dark .pk-app__top { background: rgba(15, 23, 42, .86); border-bottom-color: #1e293b; }
        html.dark .pk-adm-iconbtn,
        html.dark .pk-adm__me,
        html.dark .pk-app__user { background: #1e293b; border-color: #334155; color: #f1f5f9; }
        html.dark .pk-app__menu,
        html.dark .pk-app__wrap .dropdown-menu { background: #0f172a; border-color: #1e293b; }
        html.dark .pk-app__wrap .card { background: #0f172a; border-color: #1e293b; color: #f1f5f9; }
        html.dark .pk-app__wrap .table { color: #e2e8f0; }
        html.dark .pk-app__wrap .table thead th,
        html.dark .pk-app__wrap .bg-light { background: #1e293b !important; color: #cbd5e1 !important; border-color: #334155 !important; }
        html.dark .pk-app__wrap .table td,
        html.dark .pk-app__wrap .table th { border-color: #1e293b !important; }
        html.dark .pk-app__wrap .text-dark { color: #f1f5f9 !important; }
        html.dark .pk-app__wrap .bg-white { background: #0f172a !important; }
        html.dark .pk-app__wrap .form-control,
        html.dark .pk-app__wrap .form-select { background: #1e293b; border-color: #334155; color: #f1f5f9; }
        html.dark .pk-app__wrap .modal-content { background: #0f172a; color: #f1f5f9; border: 1px solid #1e293b; }
        @media (max-width: 767.98px) {
            .pk-app__top { padding: 10px 14px; }
            .pk-adm__me { padding: 0; }
        }
        </style>
        <?php
    }
}

if (!function_exists('bc_adm_sidebar')) {
    /**
     * Opens the document body and prints the brand rail + back-office navigation.
     * $opts keys: 'area', 'active' (page filename), 'user'.
     */
    function bc_adm_sidebar($opts = array()) {
        $area   = bc_adm_area($opts);
        $site   = bc_adm_site($area);
        $active = isset($opts['active']) ? (string)$opts['active'] : bc_adm_current_page();
        $user   = isset($opts['user']) && is_array($opts['user']) ? $opts['user'] : $site['user'];
        $menu   = bc_adm_menu($area);
        $name   = $user['name'] !== '' ? $user['name'] : 'Account';
        $role   = $area === 'spadmin' ? 'Super admin' : 'Administrator';
        ?><body>
<div class="pk-app__bg" aria-hidden="true"></div>
<aside class="pk-app__side" id="pkAppSide" aria-label="Main navigation">
    <a class="pk-app__brand" href="<?php echo htmlspecialchars(bc_adm_url('Dashboard.php', $area)); ?>">
        <span class="pk-app__mark"><?php echo htmlspecialchars(strtoupper(substr($site['title'], 0, 1))); ?></span>
        <span class="pk-app__brandtxt"><?php echo htmlspecialchars($site['title']); ?><span class="pk-app__brandsub"><?php echo $area === 'spadmin' ? 'Super admin' : 'Admin'; ?></span></span>
    </a>
    <nav class="pk-app__nav">
        <?php
        $index = 0;
        foreach ($menu as $group):
            $items = array();
            foreach ((array)$group['items'] as $item) {
                if (bc_adm_item_visible($item, $area)) $items[] = $item;
            }
            if (!$items) continue;
            $group_label = isset($group['label']) ? (string)$group['label'] : '';
            if ($group_label !== '') {
                echo '<div class="pk-app__grouphead">' . htmlspecialchars($group_label) . '</div>';
            }
            foreach ($items as $item):
                $index++;
                $item_active = !empty($item['match']) && in_array($active, (array)$item['match'], true);
                $href = isset($item['href']) ? (string)$item['href'] : '';
                $icon = isset($item['icon']) ? (string)$item['icon'] : 'circle';
                if (empty($item['children'])):
                    ?><a class="pk-app__glink<?php echo $item_active ? ' is-active' : ''; ?>" href="<?php echo htmlspecialchars($href !== '' ? bc_adm_url($href, $area) : '#'); ?>">
                        <span class="pk-app__gicon"><?php echo bc_adm_icon($icon); ?></span>
                        <span class="pk-app__glabel"><?php echo htmlspecialchars($item['label']); ?></span>
                    </a><?php
                else:
                    $gslug = bc_adm_hub_slug($item['label']);
                    $visible_children = array();
                    foreach ((array)$item['children'] as $child) {
                        if (!bc_adm_item_visible($child, $area)) continue;
                        $chref = isset($child['href']) ? (string)$child['href'] : '';
                        if ($chref === '') continue;
                        $visible_children[] = array(
                            'label' => (string)($child['label'] ?? ''),
                            'href'  => $chref,
                            'match' => !empty($child['match']) ? array_values((array)$child['match']) : array(explode('?', $chref)[0]),
                        );
                    }
                    $adm_menu_groups[] = array(
                        'slug'     => $gslug,
                        'label'    => (string)$item['label'],
                        'hub'      => 'Hub.php?g=' . rawurlencode($gslug),
                        'children' => $visible_children,
                    );
                    ?><a class="pk-app__glink<?php echo $item_active ? ' is-active' : ''; ?>"
                       href="<?php echo htmlspecialchars(bc_adm_url('Hub.php?g=' . urlencode($gslug), $area)); ?>"
                       data-pk-adm-group="<?php echo htmlspecialchars($gslug, ENT_QUOTES, 'UTF-8'); ?>"
                       aria-expanded="<?php echo $item_active ? 'true' : 'false'; ?>">
                        <span class="pk-app__gicon"><?php echo bc_adm_icon($icon); ?></span>
                        <span class="pk-app__glabel"><?php echo htmlspecialchars($item['label']); ?></span>
                        <i class="bi bi-chevron-right pk-app__chev" aria-hidden="true"></i>
                    </a><?php
                endif;
            endforeach;
        endforeach;
        ?>
    </nav>
    <script type="application/json" id="pkAdmMenuData" data-area="<?php echo htmlspecialchars($area, ENT_QUOTES, 'UTF-8'); ?>"><?php echo json_encode(isset($adm_menu_groups) ? $adm_menu_groups : array(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
    <a class="pk-app__user" href="<?php echo htmlspecialchars(bc_adm_url('AccountSettings.php', $area)); ?>">
        <span class="pk-app__avatar"><?php echo htmlspecialchars(strtoupper(substr($name, 0, 1))); ?></span>
        <span class="pk-app__usertxt">
            <span class="pk-app__username"><?php echo htmlspecialchars($name); ?></span>
            <span class="pk-app__userplan"><?php echo htmlspecialchars($role); ?></span>
        </span>
    </a>
</aside>
<div class="pk-app__scrim" id="pkAppScrim"></div>
        <?php
    }
}

if (!function_exists('bc_adm_topbar')) {
    /**
     * The sticky header and the opening of the content column.
     * $opts keys: 'title', 'crumb', 'actions', 'notification', 'area'.
     */
    function bc_adm_topbar($opts = array()) {
        $area  = bc_adm_area($opts);
        $site  = bc_adm_site($area);
        $title = isset($opts['title']) ? (string)$opts['title'] : '';
        $crumb = isset($opts['crumb']) ? (string)$opts['crumb'] : '';
        if ($title === '') $title = ucwords(str_replace(array('.php', '-'), array('', ' '), bc_adm_current_page()));
        $user  = $site['user'];
        $name  = $user['name'] !== '' ? $user['name'] : 'Account';
        $dash = isset($opts['dashboard']) ? (string)$opts['dashboard'] : bc_adm_url('Dashboard.php', $area);
        // Section 38: the Portal button is a SAAS-only concept - the standalone
        // (NON-SAAS) install is a single business and has no portal to open.
        if (!function_exists("bc_is_saas_edition") && is_file(__DIR__ . "/bc-edition.php")) include_once(__DIR__ . "/bc-edition.php");
        $bc_top_saas = function_exists("bc_is_saas_edition") ? bc_is_saas_edition() : true;
        $adm_notifs = array('unread' => 0, 'items' => array());
        $adm_notif_lib = __DIR__ . '/bc-compliance-notifications.php';
        if (is_file($adm_notif_lib)) {
            include_once($adm_notif_lib);
            $adm_conn = isset($GLOBALS['connection_server']) ? $GLOBALS['connection_server'] : null;
            $adm_vid = ($area === 'spadmin') ? 0 : (int)($GLOBALS['get_logged_admin_details']['id'] ?? 0);
            if ($adm_conn instanceof mysqli && ($area === 'spadmin' || $adm_vid > 0)) {
                if (isset($_GET['bc_mark_adm_notifs']) && $_GET['bc_mark_adm_notifs'] === '1' && (($_SERVER['HTTP_X_PK_PREFETCH'] ?? '') !== '1')) {
                    bc_compliance_mark_admin_notifications_read($adm_conn, $adm_vid, $area);
                }
                $adm_notifs = bc_compliance_fetch_admin_notifications($adm_conn, $adm_vid, $area, 10);
            }
        }
        ?><div class="pk-app__main">
<div id="pkAdmSpaBar" aria-hidden="true"></div>
<header class="pk-app__top">
    <button class="pk-app__burger" type="button" id="pkAppBurger" aria-label="Open navigation" aria-expanded="false">
        <i class="bi bi-list" aria-hidden="true"></i>
    </button>
    <div class="pk-app__titletxt">
        <h1 class="pk-app__title" id="pkAdmTopTitle"><?php echo $title; ?></h1>
        <p class="pk-app__crumb" id="pkAdmTopCrumb"<?php echo $crumb === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($crumb); ?></p>
    </div>
    <div class="pk-app__actions">
        <button class="pk-adm-iconbtn pk-adm-iconbtn--theme" type="button" id="pkAdmThemeBtn" title="Toggle Light/Dark Mode" aria-label="Toggle Light/Dark Mode">
            <i class="bi bi-sun pk-theme-sun" aria-hidden="true"></i>
            <i class="bi bi-moon pk-theme-moon" aria-hidden="true"></i>
        </button>
        <?php if ($area === 'admin' && $bc_top_saas): ?>
            <a class="pk-app__action" href="<?php echo htmlspecialchars(bc_adm_url('VendorPortal.php', $area)); ?>"><?php echo bc_adm_icon('globe'); ?> Portal</a>
        <?php endif; ?>
        <?php if (!empty($opts['actions'])): ?>
            <?php foreach ((array)$opts['actions'] as $action): ?>
                <a class="pk-app__action<?php echo !empty($action['danger']) ? ' pk-app__action--danger' : ''; ?>"
                   href="<?php echo htmlspecialchars(isset($action['href']) ? (string)$action['href'] : '#'); ?>">
                    <?php if (!empty($action['icon'])): ?><?php echo bc_adm_icon($action['icon']); ?><?php endif; ?>
                    <?php echo htmlspecialchars(isset($action['label']) ? (string)$action['label'] : ''); ?>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
        <div class="pk-app__profile" style="position:relative;">
            <button class="pk-adm-iconbtn" type="button" id="pkAdmNotice" aria-expanded="false" aria-haspopup="true" title="Compliance & System Notifications" aria-label="Notifications">
                <?php echo bc_adm_icon('bell'); ?>
                <?php if ((int)$adm_notifs['unread'] > 0): ?>
                    <span id="pkAdmNoticeBadge" class="pk-adm-iconbtn__badge"><?php echo (int)$adm_notifs['unread'] > 9 ? '9+' : (int)$adm_notifs['unread']; ?></span>
                <?php endif; ?>
            </button>
            <div class="pk-app__menu" id="pkAdmNoticeMenu" role="dialog" aria-label="Notifications" style="max-width:360px;width:92vw;max-height:420px;overflow-y:auto;">
                <div class="pk-app__menuhead"><strong>Compliance &amp; Alerts</strong><span><?php echo (int)$adm_notifs['unread']; ?> unread</span></div>
                <?php if (!empty($adm_notifs['items'])): ?>
                    <?php foreach ($adm_notifs['items'] as $ani):
                        $ani_href = trim((string)($ani['link'] ?? ''));
                        if ($ani_href !== '' && strpos($ani_href, '/') !== 0) $ani_href = bc_adm_url($ani_href, $area);
                    ?>
                        <div style="padding:8px 12px;border-bottom:1px solid rgba(0,0,0,.06);<?php echo empty($ani['is_read']) ? 'background:rgba(40,123,255,.06);' : ''; ?>">
                            <div style="font-size:.82rem;font-weight:700;display:flex;justify-content:space-between;gap:6px;">
                                <span><?php echo htmlspecialchars((string)$ani['title']); ?></span>
                                <?php if (empty($ani['is_read'])): ?><span style="color:#287bff;font-size:.7rem;">NEW</span><?php endif; ?>
                            </div>
                            <div style="font-size:.78rem;line-height:1.45;color:var(--muted);margin-top:2px;"><?php echo htmlspecialchars((string)$ani['message']); ?></div>
                            <?php if ($ani_href !== ''): ?>
                                <a href="<?php echo htmlspecialchars($ani_href); ?>" style="font-size:.74rem;font-weight:600;display:inline-block;margin-top:4px;">Review now &rarr;</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div style="padding:12px;font-size:.82rem;color:var(--muted);">No alerts yet.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="pk-app__profile">
            <button class="pk-adm__me" type="button" id="pkAppProfile" aria-expanded="false" aria-haspopup="true" aria-label="<?php echo htmlspecialchars($name . ' profile menu', ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>">
                <span class="pk-app__avatar"><?php echo htmlspecialchars(strtoupper(substr($name, 0, 1))); ?></span>
                <span class="pk-adm__memeta">
                    <span class="pk-adm__mename"><?php echo htmlspecialchars($name); ?></span>
                    <span class="pk-adm__merole"><?php echo $area === 'spadmin' ? 'Super admin' : 'Administrator'; ?></span>
                </span>
                <i class="bi bi-chevron-down pk-app__chev" aria-hidden="true"></i>
            </button>
            <div class="pk-app__menu" id="pkAppProfileMenu" role="menu">
                <div class="pk-app__menuhead">
                    <strong><?php echo htmlspecialchars($name); ?></strong>
                    <span><?php echo $area === 'spadmin' ? 'Super admin' : 'Administrator'; ?></span>
                </div>
                <a href="<?php echo htmlspecialchars($dash); ?>"><?php echo bc_adm_icon('grid'); ?> Dashboard</a>
                <a href="<?php echo htmlspecialchars(bc_adm_url('AccountSettings.php', $area)); ?>"><?php echo bc_adm_icon('gear'); ?> Account settings</a>
                <a href="<?php echo htmlspecialchars(bc_adm_url('SiteMap.php', $area)); ?>"><?php echo bc_adm_icon('grid-3x3-gap'); ?> Platform guide</a>
                <hr>
                <a href="#" data-pk-logout><?php echo bc_adm_icon('box-arrow-right'); ?> Log out</a>
            </div>
        </div>
    </div>
</header>
<nav class="pk-adm-subbar" id="pkAdmSubBar" aria-label="Section submenu" hidden></nav>
<main class="pk-app__wrap">
<?php if ($area === 'admin' && function_exists('bc_is_temporary_vendor_host') && bc_is_temporary_vendor_host() && !empty($_SESSION['tmp_vendor_override'])): ?>
    <div class="alert alert-warning" role="status" style="margin-bottom:18px;">
        <strong>Temporary vendor website.</strong>
        Changes saved here are stored for your website and will appear there as soon as your domain is accessible.
    </div>
<?php endif; ?>
<div id="pkAdmMain">
        <?php
    }
}

if (!function_exists('bc_adm_flash')) {
    /**
     * The session flash dialog, ported from the retired back-office footers. Reads
     * $_SESSION['product_purchase_response'] (+ the status/ref keys some handlers set),
     * classifies it, renders a SweetAlert dialog, then clears the keys.
     */
    function bc_adm_flash() {
        if (empty($_SESSION['product_purchase_response']) || (($_SERVER['HTTP_X_PK_PREFETCH'] ?? '') === '1')) return;
        $message = (string)$_SESSION['product_purchase_response'];
        $status  = isset($_SESSION['product_purchase_status']) ? (string)$_SESSION['product_purchase_status'] : '';
        $ref     = isset($_SESSION['last_transaction_ref']) ? (string)$_SESSION['last_transaction_ref'] : '';
        $lower   = strtolower($message);
        $fail    = array('fail', 'error', 'invalid', 'insufficient', 'not found', 'unable', 'could not', 'unavailable', 'rejected', 'declined', 'restricted', 'blocked');
        $ok      = array('success', 'successful', 'completed', 'done', 'approved', 'confirmed', 'received', 'updated', 'saved');
        $is_fail = false;
        foreach ($fail as $word) { if (strpos($lower, $word) !== false) { $is_fail = true; break; } }
        $is_ok = false;
        if (!$is_fail) {
            foreach ($ok as $word) { if (strpos($lower, $word) !== false) { $is_ok = true; break; } }
        }
        if ($status === 'success' || $status === 'ok') { $is_ok = true; $is_fail = false; }
        if ($status === 'error' || $status === 'fail' || $status === 'failed') { $is_fail = true; $is_ok = false; }
        $icon  = $is_fail ? 'error' : ($is_ok ? 'success' : 'info');
        $title = $is_fail ? 'Processing Error!' : ($is_ok ? 'Successful!' : 'Notice');
        $body  = $message;
        if ($ref !== '' && stripos($message, $ref) === false) $body .= '<br><small style="opacity:.7">Ref: ' . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . '</small>';
        unset($_SESSION['product_purchase_response'], $_SESSION['product_purchase_status'], $_SESSION['last_transaction_ref']);
        ?>
<script data-pk-flash-script="1">
(function () {
    var payload = {
        title: <?php echo json_encode($title, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        html: <?php echo json_encode($body, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        icon: <?php echo json_encode($icon, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        confirmButtonText: 'OK'
    };
    var shown = false;
    function showFallbackBanner() {
        var host = document.querySelector('.pk-app__wrap') || document.querySelector('main') || document.body;
        if (!host) return;
        var alert = document.createElement('div');
        var bsClass = payload.icon === 'error' ? 'alert-danger' : (payload.icon === 'success' ? 'alert-success' : 'alert-info');
        alert.className = 'alert ' + bsClass + ' alert-dismissible fade show shadow-sm mb-3';
        alert.setAttribute('role', 'alert');
        var titleEl = document.createElement('strong');
        titleEl.textContent = payload.title + ' ';
        alert.appendChild(titleEl);
        var msgSpan = document.createElement('span');
        msgSpan.innerHTML = payload.html;
        alert.appendChild(msgSpan);
        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'btn-close';
        closeBtn.setAttribute('data-bs-dismiss', 'alert');
        closeBtn.setAttribute('aria-label', 'Close');
        alert.appendChild(closeBtn);
        host.insertBefore(alert, host.firstChild);
    }
    function presentFlash() {
        if (shown) return;
        shown = true;
        if (typeof Swal !== 'undefined') {
            Swal.fire(payload);
        } else {
            showFallbackBanner();
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', presentFlash, { once: true });
    } else {
        presentFlash();
    }
})();
</script>
        <?php
    }
}

if (!function_exists('bc_adm_widgets')) {
    /**
     * Page-level features the retired bc-admin-header.php injected on every admin
     * page, ported with their original gates:
     *
     *  - the AI assistant (vendor `ai_status` = 1, admin context),
     *  - the forced Security PIN setup modal (shown while the vendor has no PIN;
     *    it saves through AccountSettings.php's `quick_set_pin` AJAX action).
     *
     * The modal is shown/hidden with the shell's `.show` class instead of the
     * retired Bootstrap bundle; the fetch contract is unchanged.
     */
    function bc_adm_widgets($area) {
        if ($area !== 'admin') return;
        $details = isset($GLOBALS['get_logged_admin_details']) && is_array($GLOBALS['get_logged_admin_details'])
            ? $GLOBALS['get_logged_admin_details'] : null;

        $current_page = basename(isset($_SERVER['PHP_SELF']) ? (string)$_SERVER['PHP_SELF'] : '');
        if ($details && !empty($details['username']) && $current_page !== 'SupportChat.php'):
            $adm_base = rtrim(bc_adm_base(), '/');
            $admin_name = trim((string)($details['username'] ?? $details['email'] ?? 'Support Agent'));
            $chat_cfg = array(
                'endpoint'    => $adm_base . '/bc-admin/ajax-support-chat.php',
                'consoleUrl'  => $adm_base . '/bc-admin/SupportChat.php',
                'settingsUrl' => $adm_base . '/bc-admin/AISettings.php?tab=support',
                'adminName'   => $admin_name,
            );
            ?>
<script data-pk-shell-script="1">
  window.__bc_admin_chat = <?php echo json_encode($chat_cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
</script>
<script src="<?php echo htmlspecialchars($adm_base, ENT_QUOTES, 'UTF-8'); ?>/jsfile/ai-assistant.js" defer data-pk-shell-script="1"></script>
            <?php
        endif;

        if (!empty($GLOBALS['bc_admin_needs_pin'])):
            ?>
<!-- Forced Security PIN setup — required to self-unblock via the anti-brute-force
     lockout flow (web/LockoutResolution.php). Modal, not a redirect, so it works
     on whatever page the admin is already on. -->
<div class="modal" id="forcePinModal" tabindex="-1" aria-hidden="true" style="display:none;">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-body" style="padding:8px;">
        <div style="text-align:center; margin-bottom:14px;">
          <h5 style="font-weight:800; margin:0 0 6px;">Set Your Security PIN</h5>
          <p class="pk-app__crumb" style="margin:0;">You'll need this 4-digit PIN to unblock your own account if our anti-brute-force system ever locks you out. It only takes a second.</p>
        </div>
        <div id="forcePinError" role="alert" aria-live="polite" class="alert alert-danger" style="display:none; margin-bottom:14px;"></div>
        <div style="margin-bottom:14px;">
          <label class="pk-app__crumb" for="forcePinInput" style="display:block; font-weight:700; margin-bottom:6px;">NEW 4-DIGIT PIN</label>
          <input type="password" id="forcePinInput" maxlength="4" pattern="[0-9]{4}" inputmode="numeric" placeholder="****" style="width:100%; text-align:center; font-weight:700; letter-spacing:10px; padding:12px; border:1px solid var(--line); border-radius:12px;">
        </div>
        <div style="margin-bottom:14px;">
          <label class="pk-app__crumb" for="forcePinConfirm" style="display:block; font-weight:700; margin-bottom:6px;">CONFIRM PIN</label>
          <input type="password" id="forcePinConfirm" maxlength="4" pattern="[0-9]{4}" inputmode="numeric" placeholder="****" style="width:100%; text-align:center; font-weight:700; letter-spacing:10px; padding:12px; border:1px solid var(--line); border-radius:12px;">
        </div>
        <button type="button" id="forcePinSubmit" class="pk-app__action" style="width:100%; justify-content:center;">Save PIN &amp; Continue</button>
      </div>
    </div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var modalEl = document.getElementById('forcePinModal');
    if (!modalEl) return;
    modalEl.classList.add('show');
    modalEl.style.display = 'flex';

    var errBox = document.getElementById('forcePinError');
    var submitBtn = document.getElementById('forcePinSubmit');

    function showErr(msg) {
        errBox.textContent = msg;
        errBox.style.display = 'block';
    }

    submitBtn.addEventListener('click', function () {
        var pin = document.getElementById('forcePinInput').value.trim();
        var con = document.getElementById('forcePinConfirm').value.trim();
        errBox.style.display = 'none';

        if (!/^\d{4}$/.test(pin)) { showErr('PIN must be exactly 4 digits.'); return; }
        if (pin !== con) { showErr('PIN and Confirm PIN do not match.'); return; }

        if (submitBtn.disabled) return;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Saving…';

        fetch('/bc-admin/AccountSettings.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: new URLSearchParams({ action: 'quick_set_pin', admin_pin: pin, admin_pin_con: con, _csrf_token: <?php echo json_encode(bc_generate_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?> })
        })
        .then(function (r) {
            if (r.redirected) throw new Error('Your session or security requirements changed. Refresh this page and sign in again if requested.');
            var type = r.headers.get('Content-Type') || '';
            if (type.indexOf('application/json') === -1) throw new Error('The server did not return a PIN-save response. Refresh this page or contact support.');
            return r.json().catch(function () { throw new Error('The server returned an unreadable response. Refresh this page or contact support.'); });
        })
        .then(function (data) {
            if (data && data.ok === true && data.code === 'saved') {
                modalEl.classList.remove('show');
                modalEl.style.display = 'none';
            } else {
                showErr((data && (data.msg || data.message)) || 'Could not save PIN. Please try again.');
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save PIN & Continue';
            }
        })
        .catch(function (error) {
            showErr(error instanceof TypeError ? 'Unable to reach the server. Check your connection and try again.' : (error.message || 'Could not save PIN. Please refresh and try again.'));
            submitBtn.disabled = false;
            submitBtn.textContent = 'Save PIN & Continue';
        });
    });
});
</script>
            <?php
        endif;
    }
}

if (!function_exists('bc_adm_foot')) {
    /**
     * Closes the content column and the document, and prints the back-office script.
     *
     * $opts keys: 'note', 'nonav', 'bare', 'assets' (extra script srcs), 'area'.
     */
    function bc_adm_foot($opts = array()) {
        $area = bc_adm_area($opts);
        $site = bc_adm_site($area);
        $base = bc_adm_base();
        if (empty($opts['bare'])): ?></div><!-- #pkAdmMain -->
<?php endif; ?>
        <div id="pkAdmWidgets" data-pk-shell-region="1">
        <?php bc_adm_widgets($area); ?>
        </div>
        <?php if (empty($opts['bare'])): ?></div>
</main>
<!-- §32 transaction receipt: history rows + post-purchase "View Receipt" call
     showTransactionDetails(ref[, isAdmin]); it fetches a scoped JSON payload
     (provider internals are staff-only) and offers PDF / image downloads. -->
<!-- Keep the footer receipt in the shell CSS scope after main has closed. -->
<div class="pk-app__wrap bc-receipt-host" data-pk-shell-region="1">
<div class="modal" id="bcReceiptModal" tabindex="-1" aria-hidden="true" style="display:none;z-index:2000;">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow">
      <div class="modal-header border-0 pb-0">
        <h5 class="modal-title fw-bold" id="bcReceiptTitle"><i class="bi bi-receipt me-2"></i>Transaction Receipt</h5>
        <button type="button" class="btn-close" data-bc-receipt-close aria-label="Close"></button>
      </div>
      <div class="modal-body" id="bcReceiptBody"><div class="text-center text-muted py-4">Loading receipt&hellip;</div></div>
      <div class="modal-footer border-0 pt-0">
        <button type="button" class="btn btn-primary fw-bold" id="bcReceiptPdfBtn"><i class="bi bi-filetype-pdf me-1"></i>Download PDF</button>
        <button type="button" class="btn btn-outline-secondary fw-bold" id="bcReceiptImgBtn"><i class="bi bi-image me-1"></i>Download Image</button>
        <button type="button" class="btn btn-light fw-bold" data-bc-receipt-close>Close</button>
      </div>
    </div>
  </div>
</div>
</div><!-- .bc-receipt-host -->
<script>
(function () {
    'use strict';
    function esc(v) {
        var d = document.createElement('div');
        d.textContent = v == null ? '' : String(v);
        return d.innerHTML;
    }
    function row(k, v) {
        return '<div style="display:flex;justify-content:space-between;gap:14px;padding:7px 0;border-bottom:1px dashed #e5e7eb;font-size:13px;">'
            + '<span style="color:#6b7280;">' + esc(k) + '</span>'
            + '<span style="font-weight:700;text-align:right;word-break:break-all;">' + esc(v) + '</span></div>';
    }
    function card(d) {
        var color = d.status_code === 1 ? '#15803d' : (d.status_code === 2 ? '#b45309' : '#b91c1c');
        var tint = d.status_code === 1 ? '#f0fdf4' : (d.status_code === 2 ? '#fffbeb' : '#fef2f2');
        var h = '<div id="bcReceiptCard" style="background:#ffffff;border:1px solid #e5e7eb;border-radius:18px;padding:22px;font-family:Arial,Helvetica,sans-serif;color:#111827;max-width:460px;margin:0 auto;">'
            + '<div style="text-align:center;padding-bottom:12px;border-bottom:2px solid #111827;">'
            + '<div style="font-size:17px;font-weight:800;">' + esc(d.site) + '</div>'
            + '<div style="font-size:11px;color:#6b7280;text-transform:uppercase;letter-spacing:.14em;margin-top:2px;">Transaction Invoice &amp; Receipt</div></div>'
            + '<div style="text-align:center;margin:14px 0;"><span style="display:inline-block;padding:5px 16px;border-radius:999px;font-size:12px;font-weight:800;color:' + color + ';background:' + tint + ';border:1px solid ' + color + ';">' + esc(String(d.status_label).toUpperCase()) + '</span></div>'
            + row('Service', d.service)
            + (d.recipient ? row('Recipient', d.recipient) : '')
            + row('Amount Paid', '\u20A6' + d.amount)
            + (d.face_amount && d.face_amount !== d.amount ? row('Face Value', '\u20A6' + d.face_amount) : '')
            + row('Reference', d.reference)
            + row('Date', d.date)
            + (d.balance_before != null ? row('Balance Before', '\u20A6' + d.balance_before) : '')
            + (d.balance_after != null ? row('Balance After', '\u20A6' + d.balance_after) : '');
        if (d.utility) {
            h += row('Customer name', d.utility.customer_name || 'Not supplied');
            h += row('Customer address', d.utility.customer_address || 'Not supplied');
            h += row('Meter number', d.utility.meter_number || d.recipient || 'Not supplied');
            h += row('Meter type', d.utility.meter_type || 'Not supplied');
            if (d.utility.token) h += row('Prepaid token', d.utility.token);
            if (d.utility.units) h += row('Units', d.utility.units);
        }
        if (d.admin) {
            if (d.vendor_name) h += row('Vendor', d.vendor_name);
            if (d.vendor_email) h += row('Vendor Email', d.vendor_email);
            if (d.vendor_website) h += row('Vendor Site', d.vendor_website);
            if (d.username) h += row('Customer', d.username);
            if (d.mode) h += row('Channel / Mode', d.mode);
            if (d.provider_site) h += row('Provider', d.provider_site);
            if (d.provider_reference) h += row('Provider Ref', d.provider_reference);
            if (d.description) h += '<div style="padding-top:10px;font-size:12px;color:#374151;">' + esc(d.description) + '</div>';
        }
        return h + '<div style="text-align:center;color:#9ca3af;font-size:11px;margin-top:14px;">Thank you for your business.</div></div>';
    }
    var receiptRequest = 0;
    var receiptController = null;
    var receiptTrigger = null;
    function openModal(el) {
        // This is a shell-owned overlay; do not mix Bootstrap backdrops/body locks
        // with the shell shim. Its styles are supplied by .bc-receipt-host.
        if (el.getAttribute('aria-hidden') !== 'false') receiptTrigger = document.activeElement;
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-modal', 'true');
        el.setAttribute('aria-labelledby', 'bcReceiptTitle');
        el.setAttribute('aria-hidden', 'false');
        el.classList.add('show');
        el.style.display = 'flex';
        el.focus();
    }
    function closeModal(el) {
        receiptRequest++;
        if (receiptController) receiptController.abort();
        el.classList.remove('show');
        el.style.display = 'none';
        el.setAttribute('aria-hidden', 'true');
        if (receiptTrigger && receiptTrigger.isConnected) receiptTrigger.focus();
    }
    var currentRef = '';
    window.showTransactionDetails = function (ref, isAdmin, source) {
        var body = document.getElementById('bcReceiptBody');
        var modal = document.getElementById('bcReceiptModal');
        if (!body || !modal || !ref) return;
        currentRef = String(ref);
        body.innerHTML = '<div class="text-center text-muted py-4">Loading receipt&hellip;</div>';
        openModal(modal);
        var requestId = ++receiptRequest;
        if (receiptController) receiptController.abort();
        receiptController = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var qUrl = 'transaction-details.php?ref=' + encodeURIComponent(ref) + (source ? '&source=' + encodeURIComponent(source) : '');
        fetch(qUrl, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: receiptController ? receiptController.signal : undefined })
            .then(function (r) { if (!r.ok) throw new Error('Receipt request failed'); return r.json(); })
            .then(function (d) {
                if (requestId !== receiptRequest) return;
                if (!d || !d.ok) {
                    body.innerHTML = '<div class="alert alert-warning mb-0">Receipt unavailable for this transaction.</div>';
                    return;
                }
                body.innerHTML = card(d);
            })
            .catch(function () {
                if (requestId !== receiptRequest) return;
                body.innerHTML = '<div class="alert alert-warning mb-0">Could not load the receipt. Please try again.</div>';
            });
    };
    (function wire() {
        var modal = document.getElementById('bcReceiptModal');
        if (!modal) return;
        modal.addEventListener('click', function (e) {
            if (e.target === modal || e.target.closest('[data-bc-receipt-close]')) closeModal(modal);
        });
        modal.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); closeModal(modal); }
            if (e.key === 'Tab') {
                var buttons = modal.querySelectorAll('button:not([disabled])');
                var first = buttons[0], last = buttons[buttons.length - 1];
                if (e.shiftKey && (document.activeElement === first || document.activeElement === modal)) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && (document.activeElement === last || document.activeElement === modal)) { e.preventDefault(); first.focus(); }
            }
        });
        var pdfBtn = document.getElementById('bcReceiptPdfBtn');
        var imgBtn = document.getElementById('bcReceiptImgBtn');
        if (pdfBtn) pdfBtn.addEventListener('click', function () {
            var c = document.getElementById('bcReceiptCard');
            if (!c) return;
            var w = window.open('', '_blank', 'width=680,height=860');
            if (!w) { alert('Allow pop-ups to download the receipt as PDF.'); return; }
            w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>Receipt ' + esc(currentRef) + '</title></head><bo' + 'dy style="margin:24px;font-family:Arial,sans-serif;">' + c.outerHTML + '<scr' + 'ipt>window.onload=function(){setTimeout(function(){window.print();},200);};</scr' + 'ipt></bo' + 'dy></html>');
            w.document.close();
        });
        if (imgBtn) imgBtn.addEventListener('click', function () {
            var c = document.getElementById('bcReceiptCard');
            if (!c) return;
            try {
                var clone = c.cloneNode(true);
                clone.setAttribute('xmlns', 'http://www.w3.org/1999/xhtml');
                var wdt = Math.max(c.offsetWidth, 430);
                var hgt = c.offsetHeight;
                var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + wdt + '" height="' + hgt + '"><foreignObject width="100%" height="100%">' + new XMLSerializer().serializeToString(clone) + '</foreignObject></svg>';
                var img = new Image();
                img.onload = function () {
                    var scale = 2;
                    var cv = document.createElement('canvas');
                    cv.width = wdt * scale; cv.height = hgt * scale;
                    var ctx = cv.getContext('2d');
                    ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, cv.width, cv.height);
                    ctx.drawImage(img, 0, 0, cv.width, cv.height);
                    var a = document.createElement('a');
                    a.download = 'receipt-' + (currentRef || 'transaction') + '.png';
                    a.href = cv.toDataURL('image/png');
                    a.click();
                };
                img.onerror = function () { alert('Image download is not supported in this browser. Please use Download PDF.'); };
                img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
            } catch (err) {
                alert('Image download failed. Please use Download PDF.');
            }
        });
    })();
})();
</script>

</div>
<?php endif; ?>
<?php if (empty($opts['nonav'])): ?>
<footer class="pk-app__foot">
    <span>&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($site['title']); ?></span>
    <?php if (!empty($opts['note'])): ?><span> &middot; <?php echo $opts['note']; ?></span><?php endif; ?>
    <a href="<?php echo htmlspecialchars(bc_adm_url('SiteMap.php', $area)); ?>">Platform Guide</a>
</footer>
<?php endif; ?>
<?php bc_adm_assets($area, $opts); ?>
<script src="../assets-2/vendor/sweetalert2/sweetalert2.all.min.js?v=11.0.16" defer data-pk-shell-script="1"></script>
<?php bc_adm_flash(); if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); } ?>
<script data-pk-shell-script="1">
(function () {
    'use strict';
    var side = document.getElementById('pkAppSide');
    var scrim = document.getElementById('pkAppScrim');
    var burger = document.getElementById('pkAppBurger');
    var profile = document.getElementById('pkAppProfile');
    var profileMenu = document.getElementById('pkAppProfileMenu');

    function closeNav() {
        if (!side) return;
        side.classList.remove('is-open');
        if (scrim) scrim.classList.remove('is-open');
        if (burger) burger.setAttribute('aria-expanded', 'false');
    }
    if (burger) {
        burger.addEventListener('click', function () {
            if (!side) return;
            var open = side.classList.toggle('is-open');
            if (scrim) scrim.classList.toggle('is-open', open);
            burger.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }
    if (scrim) scrim.addEventListener('click', closeNav);

    // Nav groups: one open at a time, matching the old collapse behaviour.
    var groups = document.querySelectorAll('[data-pk-group]');
    Array.prototype.forEach.call(groups, function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.getAttribute('data-pk-group');
            var panel = document.getElementById('pk-app-sub-' + id);
            var open = panel && panel.classList.contains('is-open');
            Array.prototype.forEach.call(groups, function (other) {
                var p = document.getElementById('pk-app-sub-' + other.getAttribute('data-pk-group'));
                if (p) p.classList.remove('is-open');
                other.setAttribute('aria-expanded', 'false');
                other.classList.remove('is-active');
            });
            if (panel && !open) {
                panel.classList.add('is-open');
                btn.classList.add('is-active');
                btn.setAttribute('aria-expanded', 'true');
            }
        });
    });

    // Light/Dark theme toggle.
    var admThemeBtn = document.getElementById('pkAdmThemeBtn');
    if (admThemeBtn) {
        admThemeBtn.addEventListener('click', function () {
            var isDark = document.documentElement.classList.toggle('dark');
            try { localStorage.setItem('bc_adm_theme', isDark ? 'dark' : 'light'); } catch (e) {}
        });
    }

    // Profile & notification menus.
    var admNotice = document.getElementById('pkAdmNotice');
    var admNoticeMenu = document.getElementById('pkAdmNoticeMenu');
    if (profile && profileMenu) {
        profile.addEventListener('click', function (e) {
            e.stopPropagation();
            if (admNoticeMenu) admNoticeMenu.classList.remove('is-open');
            var open = profileMenu.classList.toggle('is-open');
            profile.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        profileMenu.addEventListener('click', function (e) { e.stopPropagation(); });
    }
    if (admNotice && admNoticeMenu) {
        admNotice.addEventListener('click', function (e) {
            e.stopPropagation();
            if (profileMenu) profileMenu.classList.remove('is-open');
            var open = admNoticeMenu.classList.toggle('is-open');
            admNotice.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open) {
                var badge = document.getElementById('pkAdmNoticeBadge');
                if (badge) {
                    badge.style.display = 'none';
                    try { fetch(window.location.pathname + '?bc_mark_adm_notifs=1', { credentials: 'same-origin' }).catch(function () {}); } catch (err) {}
                }
            }
        });
        admNoticeMenu.addEventListener('click', function (e) { e.stopPropagation(); });
    }
    document.addEventListener('click', function () {
        if (profileMenu) { profileMenu.classList.remove('is-open'); if (profile) profile.setAttribute('aria-expanded', 'false'); }
        if (admNoticeMenu) { admNoticeMenu.classList.remove('is-open'); if (admNotice) admNotice.setAttribute('aria-expanded', 'false'); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' || e.key === 'Esc') {
            closeNav();
            if (profileMenu) profileMenu.classList.remove('is-open');
            if (admNoticeMenu) admNoticeMenu.classList.remove('is-open');
        }
    });

    // Logout confirm, matching the old header.
    var logout = document.querySelector('[data-pk-logout]');
    if (logout) {
        logout.addEventListener('click', function (e) {
            e.preventDefault();
            if (window.confirm('Do you want to logout?')) {
                window.location.href = '<?php echo $area === 'spadmin' ? '/spadmin-logout.php' : '/admin-logout.php'; ?>';
            }
        });
    }

    // Bootstrap-compat: the retired bundle is gone, so the handful of data attributes the
    // compat layer renders are wired here instead of shipping all of Bootstrap's JS.
    function dispatchModalEvent(el, name, relatedTarget) {
        if (!el) return true;
        var ev;
        try {
            ev = new CustomEvent(name, { bubbles: true, cancelable: name === 'show.bs.modal' || name === 'hide.bs.modal' });
        } catch (err) {
            ev = document.createEvent('CustomEvent');
            ev.initCustomEvent(name, true, name === 'show.bs.modal' || name === 'hide.bs.modal', undefined);
        }
        if (relatedTarget !== undefined) {
            try { Object.defineProperty(ev, 'relatedTarget', { value: relatedTarget, configurable: true }); }
            catch (err2) { ev.relatedTarget = relatedTarget; }
        }
        return el.dispatchEvent(ev);
    }
    function showModalEl(m, relatedTarget) {
        if (!m) return;
        if (!dispatchModalEvent(m, 'show.bs.modal', relatedTarget)) return;
        m.classList.add('show');
        m.setAttribute('aria-modal', 'true');
        m.removeAttribute('aria-hidden');
        dispatchModalEvent(m, 'shown.bs.modal', relatedTarget);
    }
    function hideModalEl(m) {
        if (!m) return;
        if (!dispatchModalEvent(m, 'hide.bs.modal')) return;
        m.classList.remove('show');
        m.removeAttribute('aria-modal');
        m.setAttribute('aria-hidden', 'true');
        dispatchModalEvent(m, 'hidden.bs.modal');
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            Array.prototype.forEach.call(document.querySelectorAll('.dropdown-menu.show'), function (m) { m.classList.remove('show'); });
            Array.prototype.forEach.call(document.querySelectorAll('[data-bs-toggle="dropdown"][aria-expanded="true"]'), function (t) { t.setAttribute('aria-expanded', 'false'); });
            Array.prototype.forEach.call(document.querySelectorAll('.pk-app__wrap .modal.show'), function (m) {
                if (m.id === 'bcForcePinModal' || m.id === 'bcReceiptModal' || m.id === 'sec33UserModal') return;
                hideModalEl(m);
            });
        }
    });
    document.addEventListener('click', function (e) {
        if (!e.target || typeof e.target.closest !== 'function') return;
        var hasBsModal = !!(window.bootstrap && window.bootstrap.Modal && !window.bootstrap.Modal.__pkShim);
        var hasBsDrop = !!(window.bootstrap && window.bootstrap.Dropdown);
        var hasBsCollapse = !!(window.bootstrap && window.bootstrap.Collapse);
        var hasBsTab = !!(window.bootstrap && window.bootstrap.Tab);

        var dismiss = e.target.closest('[data-bs-dismiss]');
        if (dismiss) {
            var kind = dismiss.getAttribute('data-bs-dismiss');
            if (kind === 'alert') {
                var alert = dismiss.closest('.alert');
                if (alert) alert.parentNode.removeChild(alert);
            } else if (kind === 'modal' && !hasBsModal) {
                var modal = dismiss.closest('.modal');
                if (modal) hideModalEl(modal);
            }
        }
        // Dropdowns (§28): open only on click, close on any outside click or Esc.
        if (!hasBsDrop) {
            var dropToggle = e.target.closest('[data-bs-toggle="dropdown"]');
            var openMenus = document.querySelectorAll('.dropdown-menu.show');
            if (!dropToggle) {
                Array.prototype.forEach.call(openMenus, function (m) { m.classList.remove('show'); });
                Array.prototype.forEach.call(document.querySelectorAll('[data-bs-toggle="dropdown"][aria-expanded="true"]'), function (t) { t.setAttribute('aria-expanded', 'false'); });
            } else {
                e.preventDefault();
                var dropWrap = dropToggle.closest('.dropdown, .btn-group, .dropdown-center');
                var dropMenu = dropWrap ? dropWrap.querySelector('.dropdown-menu') : null;
                var willOpen = !(dropMenu && dropMenu.classList.contains('show'));
                Array.prototype.forEach.call(openMenus, function (m) { m.classList.remove('show'); });
                Array.prototype.forEach.call(document.querySelectorAll('[data-bs-toggle="dropdown"][aria-expanded="true"]'), function (t) { t.setAttribute('aria-expanded', 'false'); });
                if (dropMenu && willOpen) {
                    dropMenu.classList.add('show');
                    dropToggle.setAttribute('aria-expanded', 'true');
                }
            }
        }

        var toggle = e.target.closest('[data-bs-toggle]');
        if (!hasBsModal && toggle && toggle.getAttribute('data-bs-toggle') === 'modal') {
            var modalSelector = (toggle.getAttribute('data-bs-target') || toggle.getAttribute('href') || '').trim();
            if (modalSelector.charAt(0) === '#') {
                e.preventDefault();
                var m = document.getElementById(modalSelector.slice(1));
                if (m) {
                    if (m.classList.contains('show')) hideModalEl(m);
                    else showModalEl(m, toggle);
                }
            }
        } else if (!hasBsModal && e.target && e.target.classList && e.target.classList.contains('modal') && e.target.classList.contains('show')) {
            if (e.target.id !== 'bcForcePinModal' && e.target.id !== 'bcReceiptModal' && e.target.id !== 'sec33UserModal') {
                hideModalEl(e.target);
            }
        }

        var collapseToggle = e.target.closest('[data-bs-toggle="collapse"]');
        if (!hasBsCollapse && collapseToggle) {
            var collapseTarget = collapseToggle.getAttribute('data-bs-target') || collapseToggle.getAttribute('href');
            var collapsePane = collapseTarget ? document.querySelector(collapseTarget) : null;
            if (collapsePane) {
                e.preventDefault();
                var willShow = !collapsePane.classList.contains('show');
                var parentSel = collapsePane.getAttribute('data-bs-parent');
                var accordion = parentSel ? document.querySelector(parentSel) : collapsePane.closest('.accordion');
                if (accordion && willShow) {
                    Array.prototype.forEach.call(accordion.querySelectorAll('.collapse.show, .accordion-collapse.show'), function (p) {
                        if (p !== collapsePane) p.classList.remove('show');
                    });
                    Array.prototype.forEach.call(accordion.querySelectorAll('[data-bs-toggle="collapse"]'), function (b) {
                        b.classList.add('collapsed'); b.setAttribute('aria-expanded', 'false');
                    });
                }
                collapsePane.classList.toggle('show', willShow);
                collapseToggle.classList.toggle('collapsed', !willShow);
                collapseToggle.setAttribute('aria-expanded', willShow ? 'true' : 'false');
                if (collapsePane.id) {
                    Array.prototype.forEach.call(
                        document.querySelectorAll('[data-bs-toggle="collapse"][data-bs-target="#' + collapsePane.id + '"], [data-bs-toggle="collapse"][href="#' + collapsePane.id + '"]'),
                        function (b) { b.classList.toggle('collapsed', !willShow); b.setAttribute('aria-expanded', willShow ? 'true' : 'false'); }
                    );
                }
            }
        }

        var tabToggle = e.target.closest('[data-bs-toggle="pill"], [data-bs-toggle="tab"]');
        if (!hasBsTab && tabToggle) {
            e.preventDefault();
            var tabList = tabToggle.closest('.nav, [role="tablist"]');
            if (tabList) {
                Array.prototype.forEach.call(
                    tabList.querySelectorAll('[data-bs-toggle="pill"], [data-bs-toggle="tab"]'),
                    function (t) { t.classList.remove('active'); t.setAttribute('aria-selected', 'false'); }
                );
            }
            tabToggle.classList.add('active');
            tabToggle.setAttribute('aria-selected', 'true');
            var tabTarget = tabToggle.getAttribute('data-bs-target') || tabToggle.getAttribute('href');
            var tabPane = tabTarget ? document.querySelector(tabTarget) : null;
            if (tabPane) {
                var tabContent = tabPane.closest('.tab-content');
                if (tabContent) {
                    Array.prototype.forEach.call(
                        tabContent.querySelectorAll(':scope > .tab-pane'),
                        function (p) { p.classList.remove('active', 'show'); }
                    );
                }
                tabPane.classList.add('active');
                void tabPane.offsetWidth;
                tabPane.classList.add('show');
            }
        }
    });

    // Minimal bootstrap.Modal shim. Pages open dialogs with the Bootstrap JS API
    // (bootstrap.Modal.getOrCreateInstance(el).show()); the bundle is retired, so the
    // class is provided here on top of the compat layer's .modal.show display rule.
    if (!window.bootstrap || !window.bootstrap.Modal) {
        var PkModal = function (el) { this._el = el; };
        PkModal.__pkShim = true;
        PkModal.prototype.show = function (relatedTarget) { if (this._el) showModalEl(this._el, relatedTarget); };
        PkModal.prototype.hide = function () { if (this._el) hideModalEl(this._el); };
        PkModal.prototype.toggle = function (relatedTarget) {
            if (!this._el) return;
            if (this._el.classList.contains('show')) hideModalEl(this._el);
            else showModalEl(this._el, relatedTarget);
        };
        PkModal.getInstance = function (el) { return (el && el.__pkModal) ? el.__pkModal : null; };
        PkModal.getOrCreateInstance = function (el) {
            if (!el) return new PkModal(null);
            if (!el.__pkModal) el.__pkModal = new PkModal(el);
            return el.__pkModal;
        };
        window.bootstrap = window.bootstrap || {};
        window.bootstrap.Modal = PkModal;
    }
})();
</script>
<style data-pk-shell-style="1">
.bc-btn-locked{opacity:.55!important;pointer-events:none!important}
</style>
<script data-pk-shell-script="1">
/* §34: buy/payment submit lock. The instant a form is submitted, every
   submit control in it locks (disabled + spinner) so a double click, a
   double tap or a second Enter can never fire the same purchase/payment
   twice. GET (search/filter) forms are ignored, and a form can opt out
   with data-bc-nolock. AJAX flows never navigate away, so the lock
   auto-releases after 20s (and on pageshow) to allow a retry. */
(function () {
    'use strict';
    function unlockForm(form) {
        if (!form) return;
        try { delete form.dataset.bcLocked; } catch (e) { form.removeAttribute('data-bc-locked'); }
        form.querySelectorAll('[data-bc-locked-btn]').forEach(function (b) {
            b.disabled = false;
            b.classList.remove('bc-btn-locked');
            if (b.tagName === 'BUTTON' && b.hasAttribute('data-bc-orig-html')) {
                b.innerHTML = b.getAttribute('data-bc-orig-html');
                b.removeAttribute('data-bc-orig-html');
            }
            b.removeAttribute('data-bc-locked-btn');
        });
        var mirror = form.querySelector('input[data-bc-submitter-mirror]');
        if (mirror) mirror.parentNode.removeChild(mirror);
    }
    window.bcUnlockForm = unlockForm;
    document.addEventListener('click', function (e) {
        var t = e.target;
        var btn = t && t.closest ? t.closest('button[type="submit"], input[type="submit"], button:not([type])') : null;
        if (btn && btn.form) {
            if (btn.form.dataset.bcLocked) {
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            btn.form._bcLastSubmitter = btn;
        }
    }, true);
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        if (((form.getAttribute('method') || 'get').toLowerCase()) === 'get') return;
        if (form.hasAttribute('data-bc-nolock')) return;
        if (form.dataset.bcLocked) { e.preventDefault(); e.stopPropagation(); return; }
        form.dataset.bcLocked = '1';
        /* A disabled submitter can drop its name/value from the payload in
           some browsers, so mirror it into a hidden input BEFORE disabling. */
        var sub = e.submitter || form._bcLastSubmitter || null;
        form._bcLastSubmitter = null;
        if (sub && sub.name && !sub.disabled) {
            var m = document.createElement('input');
            m.type = 'hidden';
            m.name = sub.name;
            m.value = sub.value || '';
            m.setAttribute('data-bc-submitter-mirror', '1');
            form.appendChild(m);
        }
        form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])').forEach(function (b) {
            if (b.disabled) return;
            b.setAttribute('data-bc-locked-btn', '1');
            if (b.tagName === 'BUTTON') b.setAttribute('data-bc-orig-html', b.innerHTML);
            b.disabled = true;
            b.classList.add('bc-btn-locked');
            if (b.tagName === 'BUTTON') {
                b.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Processing&hellip;';
            }
        });
        setTimeout(function () { unlockForm(form); }, 20000);
    }, true);
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-bc-locked]').forEach(unlockForm);
    });
    window.addEventListener('pagehide', function () {
        document.querySelectorAll('form[data-bc-locked]').forEach(unlockForm);
    });
})();
</script>
<?php if (empty($opts['bare']) && empty($opts['nonav'])): ?>
<script data-pk-shell-script="1">
/* 0ms Sidebar Submenu Tabs + Zero-Reload Back-Office SPA Router & Prefetcher */
(function () {
    'use strict';
    var mainEl = document.getElementById('pkAdmMain');
    var sideEl = document.getElementById('pkAppSide');
    var subBarEl = document.getElementById('pkAdmSubBar');
    var menuDataEl = document.getElementById('pkAdmMenuData');
    if (!mainEl || !sideEl || !window.history || typeof window.history.pushState !== 'function' || typeof window.DOMParser !== 'function') {
        return;
    }
    try {
        if (window.location && window.location.search && window.location.search.indexOf('_unlocked=') !== -1 && typeof window.history.replaceState === 'function') {
            var cleanU = new URL(window.location.href);
            cleanU.searchParams.delete('_unlocked');
            window.history.replaceState(null, '', cleanU.pathname + cleanU.search + cleanU.hash);
        }
    } catch (e) {}

    var areaDir = window.location.pathname.replace(/\/[^\/]*$/, '/');
    var areaPrefix = areaDir;
    var htmlCache = new Map();
    var inflight = new Map();
    var extCache = new Map();
    var pageListeners = [];
    var navSeq = 0;
    var CACHE_TTL_MS = 300000;
    var FRESH_TTL_MS = 60000;
    var activeNavigations = 0;
    var prefetchQueue = [];
    var prefetchQueued = new Set();
    var prefetchInflight = 0;
    var MAX_PREFETCH_CONCURRENCY = 1;
    var MAX_PREFETCH_BATCH = 4;
    var prefetchControllers = new Set();
    var BLOCKED_FILES = {
        'Login.php': 1, 'PasswordRecovery.php': 1, 'VerifyOTP.php': 1, 'Error.php': 1,
        'VendorReg.php': 1, 'UpdateSystem.php': 1, 'ServiceControl.php': 1,
        'DatabaseTableCleaner.php': 1, 'RetiredProviderRepair.php': 1,
        'cleanup_platform.php': 1, 'CronJobs.php': 1,
        'spadmin-logout.php': 1, 'admin-logout.php': 1, 'logout.php': 1
    };
    var NO_CACHE_FILES = {
        'ShareFund.php': 1, 'ShareFund': 1,
        'BusinessKYB.php': 1, 'BusinessKYB': 1,
        'VendorKYC.php': 1, 'VendorKYC': 1,
        'UserUpgrade.php': 1, 'UserUpgrade': 1
    };
    function isNoCacheUrl(urlStr) {
        return !!NO_CACHE_FILES[fileOf(urlStr)];
    }

    var groups = [];
    var groupBySlug = {};
    try {
        groups = menuDataEl ? JSON.parse(menuDataEl.textContent || '[]') : [];
    } catch (e) { groups = []; }
    groups.forEach(function (g) {
        if (g && g.slug) groupBySlug[g.slug] = g;
    });

    function cacheKey(urlStr) {
        try {
            var u = new URL(urlStr, window.location.href);
            return u.pathname + u.search;
        } catch (e) {
            return String(urlStr || '');
        }
    }

    function fileOf(urlStr) {
        try {
            var u = new URL(urlStr, window.location.href);
            return (u.pathname.split('/').pop() || '');
        } catch (e) {
            return '';
        }
    }

    var isBlockedCurrent = !!BLOCKED_FILES[fileOf(window.location.href)];

    function shouldSkipBackgroundPrefetch() {
        if (isBlockedCurrent) return true;
        try {
            var c = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
            if (c && (c.saveData || /(?:^|\b)(?:slow-)?2g\b/i.test(String(c.effectiveType || '')))) return true;
        } catch (e) {}
        return false;
    }

    function abortAllPrefetches() {
        prefetchQueue.length = 0;
        prefetchQueued.clear();
        prefetchControllers.forEach(function (ctrl) {
            try { ctrl.abort(); } catch (e) {}
        });
        prefetchControllers.clear();
    }

    function resolveAreaUrl(relHref) {
        return areaDir + String(relHref || '').replace(/^\/+/, '');
    }

    function isEligibleHref(href) {
        if (!href) return false;
        var s = String(href).trim();
        if (!s || s.charAt(0) === '#' || /^(mailto:|tel:|javascript:)/i.test(s)) return false;
        try {
            var u = new URL(s, window.location.href);
            if (u.origin !== window.location.origin) return false;
            if (u.pathname.indexOf(areaPrefix) === -1) return false;
            var f = fileOf(u.href);
            if (!f || BLOCKED_FILES[f]) return false;
            if (/[?&](export|download|print|delete|remove|logout|logVendorToken|bc_mark_adm_notifs)=/i.test(u.search)) return false;
            return true;
        } catch (e) {
            return false;
        }
    }

    function detectGroupForUrl(urlStr) {
        try {
            var u = new URL(urlStr, window.location.href);
            var f = fileOf(u.href);
            if (f === 'Hub.php') {
                var gParam = u.searchParams.get('g') || '';
                if (gParam && groupBySlug[gParam]) return groupBySlug[gParam];
            }
            var relCur = f + u.search;
            for (var i = 0; i < groups.length; i++) {
                var g = groups[i];
                var children = g.children || [];
                for (var j = 0; j < children.length; j++) {
                    if (children[j].href === relCur) return g;
                }
                for (var k = 0; k < children.length; k++) {
                    var cFile = String(children[k].href || '').split('?')[0];
                    if (cFile === f || (Array.isArray(children[k].match) && children[k].match.indexOf(f) !== -1)) {
                        return g;
                    }
                }
            }
        } catch (e) {}
        return null;
    }

    function childMatchesUrl(child, urlStr) {
        try {
            var u = new URL(urlStr, window.location.href);
            var f = fileOf(u.href);
            var ch = String(child.href || '');
            if (ch.indexOf('?') !== -1) {
                return (f + u.search) === ch;
            }
            if (f === ch && !u.searchParams.get('tab') && !u.searchParams.get('type')) return true;
            if (f === ch && (!u.search || ch === 'DataBundleCard.php')) return false;
            return (f === ch);
        } catch (e) { return false; }
    }

    function renderSubBar(group, activeUrl) {
        if (!subBarEl) return;
        if (!group || !group.children || !group.children.length) {
            subBarEl.innerHTML = '';
            subBarEl.hidden = true;
            return;
        }
        var curUrl = activeUrl || window.location.href;
        var curFile = fileOf(curUrl);
        var curG = '';
        try { curG = new URL(curUrl, window.location.href).searchParams.get('g') || ''; } catch (e) {}

        var inner = document.createElement('div');
        inner.className = 'pk-adm-subbar__inner';

        var hubA = document.createElement('a');
        hubA.className = 'pk-adm-subtab' + ((curFile === 'Hub.php' && curG === group.slug) ? ' is-active' : '');
        hubA.href = resolveAreaUrl(group.hub);
        hubA.innerHTML = '<i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>';
        var hubTxt = document.createElement('span');
        hubTxt.textContent = group.label + ' Hub';
        hubA.appendChild(hubTxt);
        inner.appendChild(hubA);

        group.children.forEach(function (ch) {
            var a = document.createElement('a');
            var active = childMatchesUrl(ch, curUrl);
            a.className = 'pk-adm-subtab' + (active ? ' is-active' : '');
            a.href = resolveAreaUrl(ch.href);
            a.textContent = ch.label;
            inner.appendChild(a);
        });

        subBarEl.innerHTML = '';
        subBarEl.appendChild(inner);
        subBarEl.hidden = false;

        var activeTab = subBarEl.querySelector('.pk-adm-subtab.is-active');
        if (activeTab && typeof activeTab.scrollIntoView === 'function') {
            try { activeTab.scrollIntoView({ behavior: 'auto', block: 'nearest', inline: 'center' }); } catch (e) {}
        }
    }

    function buildSidebarDrawers() {
        var links = sideEl.querySelectorAll('a[data-pk-adm-group]');
        links.forEach(function (gLink) {
            var slug = gLink.getAttribute('data-pk-adm-group');
            var group = groupBySlug[slug];
            if (!group || !group.children || !group.children.length) return;
            if (gLink.nextElementSibling && gLink.nextElementSibling.classList && gLink.nextElementSibling.classList.contains('pk-adm__side-sub')) return;

            var ul = document.createElement('ul');
            ul.className = 'pk-app__sub pk-adm__side-sub';
            ul.setAttribute('data-pk-adm-drawer', slug);

            var hubLi = document.createElement('li');
            var hubA = document.createElement('a');
            hubA.className = 'pk-app__slink';
            hubA.href = resolveAreaUrl(group.hub);
            hubA.textContent = group.label + ' Overview';
            hubLi.appendChild(hubA);
            ul.appendChild(hubLi);

            group.children.forEach(function (ch) {
                var li = document.createElement('li');
                var a = document.createElement('a');
                a.className = 'pk-app__slink';
                a.href = resolveAreaUrl(ch.href);
                a.setAttribute('data-pk-child-href', ch.href);
                a.textContent = ch.label;
                li.appendChild(a);
                ul.appendChild(li);
            });
            gLink.insertAdjacentElement('afterend', ul);
        });
    }

    function syncSidebarDrawers(openSlug, activeUrl, toggleIfOpen) {
        var curUrl = activeUrl || window.location.href;
        var curFile = fileOf(curUrl);
        var curSearch = '';
        try { curSearch = new URL(curUrl, window.location.href).search; } catch (e) {}

        sideEl.querySelectorAll('a[data-pk-adm-group]').forEach(function (gLink) {
            var slug = gLink.getAttribute('data-pk-adm-group');
            var drawer = sideEl.querySelector('[data-pk-adm-drawer="' + slug + '"]');
            var isTarget = (slug === openSlug);
            var alreadyOpen = drawer && drawer.classList.contains('is-open');
            var shouldOpen = isTarget ? (toggleIfOpen ? !alreadyOpen : true) : false;
            gLink.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
            if (drawer) {
                drawer.classList.toggle('is-open', shouldOpen);
                drawer.querySelectorAll('a.pk-app__slink').forEach(function (slink) {
                    var chHref = slink.getAttribute('data-pk-child-href');
                    if (chHref) {
                        var match = childMatchesUrl({ href: chHref }, curUrl);
                        slink.classList.toggle('is-active', match);
                    } else {
                        slink.classList.toggle('is-active', curFile === 'Hub.php' && curSearch.indexOf('g=' + slug) !== -1);
                    }
                });
            }
        });
    }

    function pumpPrefetch() {
        while (activeNavigations === 0 && prefetchInflight < MAX_PREFETCH_CONCURRENCY && prefetchQueue.length) {
            var u = prefetchQueue.shift();
            prefetchQueued.delete(cacheKey(u));
            var k = cacheKey(u);
            var hit = htmlCache.get(k);
            if (hit && (Date.now() - hit.ts) < FRESH_TTL_MS) continue;
            prefetchInflight++;
            fetchPageHtml(u, true)
                .catch(function () {})
                .finally(function () {
                    prefetchInflight = Math.max(0, prefetchInflight - 1);
                    if (activeNavigations === 0) pumpPrefetch();
                });
        }
    }

    function prefetchUrls(urls, maxCount, concurrency, priority) {
        if (!urls || !urls.length) return;
        var limit = maxCount || 32;
        var added = 0;
        var batch = [];
        for (var i = 0; i < urls.length && added < limit; i++) {
            if (isNoCacheUrl(urls[i])) continue;
            var k = cacheKey(urls[i]);
            var hit = htmlCache.get(k);
            if (hit && (Date.now() - hit.ts) < FRESH_TTL_MS) continue;
            if (prefetchQueued.has(k) || inflight.has(k)) continue;
            prefetchQueued.add(k);
            batch.push(urls[i]);
            added++;
        }
        if (!batch.length) return;
        if (priority) {
            for (var p = batch.length - 1; p >= 0; p--) prefetchQueue.unshift(batch[p]);
        } else {
            for (var q = 0; q < batch.length; q++) prefetchQueue.push(batch[q]);
        }
        pumpPrefetch();
    }

    function setBar(pct, visible) {
        var bar = document.getElementById('pkAdmSpaBar');
        if (!bar) return;
        bar.style.opacity = visible ? '1' : '0';
        bar.style.width = pct + '%';
    }

    function normalizeTopLevelConstLet(code) {
        var out = '';
        var i = 0, len = code.length, depth = 0;
        var inStr = '', inComment = '';
        while (i < len) {
            var ch = code[i];
            var nx = (i + 1 < len) ? code[i + 1] : '';
            if (inComment === 'line') {
                out += ch;
                if (ch === '\n' || ch === '\r') inComment = '';
                i++; continue;
            }
            if (inComment === 'block') {
                out += ch;
                if (ch === '*' && nx === '/') { out += '/'; i += 2; inComment = ''; continue; }
                i++; continue;
            }
            if (inStr) {
                out += ch;
                if (ch === '\\' && i + 1 < len) { out += nx; i += 2; continue; }
                if (ch === inStr) inStr = '';
                i++; continue;
            }
            if (ch === '/' && nx === '/') { inComment = 'line'; out += '//'; i += 2; continue; }
            if (ch === '/' && nx === '*') { inComment = 'block'; out += '/*'; i += 2; continue; }
            if (ch === '"' || ch === "'" || ch === '`') { inStr = ch; out += ch; i++; continue; }
            if (ch === '{') { depth++; out += ch; i++; continue; }
            if (ch === '}') { if (depth > 0) depth--; out += ch; i++; continue; }
            if (depth === 0 && (ch === 'c' || ch === 'l')) {
                var prevOk = (i === 0) || !(/[A-Za-z0-9_$.]/.test(code[i - 1]));
                if (prevOk) {
                    var kw = (code.substr(i, 5) === 'const' && /\s/.test(code[i + 5] || '')) ? 'const'
                        : ((code.substr(i, 3) === 'let' && /\s/.test(code[i + 3] || '')) ? 'let' : '');
                    if (kw) {
                        var afterWs = code.slice(i + kw.length).match(/^\s+([A-Za-z_${[])/);
                        if (afterWs) {
                            out += 'var';
                            i += kw.length;
                            continue;
                        }
                    }
                }
            }
            out += ch;
            i++;
        }
        return out;
    }

    function cleanupPrevPage() {
        while (pageListeners.length) {
            var item = pageListeners.pop();
            try { item.target.removeEventListener(item.type, item.fn, item.opts); } catch (e) {}
        }
        if (window.tinymce && typeof window.tinymce.remove === 'function') {
            try { window.tinymce.remove(); } catch (e) {}
        }
        if (window.Chart && window.Chart.instances) {
            try {
                Object.keys(window.Chart.instances).forEach(function (cid) {
                    var inst = window.Chart.instances[cid];
                    if (inst && typeof inst.destroy === 'function') inst.destroy();
                });
            } catch (e) {}
        }
        document.querySelectorAll('.pk-app__wrap .modal.show, .modal-backdrop').forEach(function (el) {
            if (el.classList.contains('modal-backdrop')) el.remove();
            else el.classList.remove('show');
        });
        if (window.Swal && typeof window.Swal.isVisible === 'function' && window.Swal.isVisible()) {
            try { window.Swal.close(); } catch (e) {}
        }
        var scrim = document.getElementById('pkAppScrim');
        var burger = document.getElementById('pkAppBurger');
        sideEl.classList.remove('is-open');
        if (scrim) scrim.classList.remove('is-open');
        if (burger) burger.setAttribute('aria-expanded', 'false');
    }

    function fetchPageHtml(url, isPrefetch, forceRefresh) {
        var noCache = isNoCacheUrl(url);
        if (isPrefetch && noCache) return Promise.resolve(null);
        var key = cacheKey(url);
        var cached = noCache ? null : htmlCache.get(key);
        var maxAge = isPrefetch ? FRESH_TTL_MS : CACHE_TTL_MS;
        if (!forceRefresh && cached && (Date.now() - cached.ts) < maxAge) {
            return Promise.resolve(cached);
        }
        if (inflight.has(key)) return inflight.get(key);
        var headers = {};
        if (isPrefetch) headers['X-PK-Prefetch'] = '1';
        var ctrl = (typeof AbortController === 'function') ? new AbortController() : null;
        var timer = null;
        if (ctrl && isPrefetch) {
            prefetchControllers.add(ctrl);
            timer = setTimeout(function () { try { ctrl.abort(); } catch (e) {} }, 6000);
        }
        var fetchOpts = { credentials: 'same-origin', headers: headers };
        if (ctrl) fetchOpts.signal = ctrl.signal;
        var p = fetch(url, fetchOpts)
            .then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                var finalUrl = res.url || url;
                if (BLOCKED_FILES[fileOf(finalUrl)]) throw new Error('Blocked target');
                var cc = '';
                try { cc = (res.headers && typeof res.headers.get === 'function') ? String(res.headers.get('cache-control') || '') : ''; } catch (e) {}
                return res.text().then(function (html) {
                    if (html.indexOf('id="pkAdmMain"') === -1 && html.indexOf("id='pkAdmMain'") === -1) {
                        throw new Error('Non-shell response');
                    }
                    var entry = { html: html, finalUrl: finalUrl, ts: Date.now() };
                    if (!noCache && !isNoCacheUrl(finalUrl) && cc.toLowerCase().indexOf('no-store') === -1) {
                        htmlCache.set(key, entry);
                    }
                    return entry;
                });
            })
            .finally(function () {
                if (timer) clearTimeout(timer);
                if (ctrl) prefetchControllers.delete(ctrl);
                inflight.delete(key);
            });
        inflight.set(key, p);
        return p;
    }

    function vendorBundleLoaded(src) {
        var map = [
            ['apex' + 'charts', 'ApexCharts'],
            ['chart.umd.js', 'Chart'],
            ['ec' + 'harts', 'echarts'],
            ['quill/quill.js', 'Quill'],
            ['tinym' + 'ce', 'tinymce'],
            ['simple-datatables', 'simpleDatatables']
        ];
        for (var i = 0; i < map.length; i++) {
            if (src.indexOf(map[i][0]) !== -1 && typeof window[map[i][1]] !== 'undefined') return true;
        }
        return false;
    }

    function runPageScripts(scripts) {
        var readyQueue = [];
        var origDocAdd = document.addEventListener.bind(document);
        var origWinAdd = window.addEventListener.bind(window);
        window.__pkAdmSpaMounting = true;

        document.addEventListener = function (type, fn, opts) {
            if (type === 'DOMContentLoaded') {
                if (typeof fn === 'function') readyQueue.push(fn);
                return;
            }
            pageListeners.push({ target: document, type: type, fn: fn, opts: opts });
            return origDocAdd(type, fn, opts);
        };
        window.addEventListener = function (type, fn, opts) {
            if (type === 'DOMContentLoaded' || type === 'load') {
                if (typeof fn === 'function') readyQueue.push(fn);
                return;
            }
            pageListeners.push({ target: window, type: type, fn: fn, opts: opts });
            return origWinAdd(type, fn, opts);
        };

        // Pre-fetch any uncached external scripts in parallel while preserving DOM execution order.
        var preloadJobs = [];
        scripts.forEach(function (sc) {
            var src = sc.getAttribute('src');
            if (!src || vendorBundleLoaded(src)) return;
            try {
                var abs = new URL(src, window.location.href).href;
                if (!extCache.has(abs)) {
                    preloadJobs.push(
                        fetch(abs, { credentials: 'same-origin' })
                            .then(function (r) { if (!r.ok) throw new Error('Script fetch failed'); return r.text(); })
                            .then(function (code) { extCache.set(abs, code); })
                            .catch(function () {})
                    );
                }
            } catch (e) {}
        });

        function execOne(idx) {
            if (idx >= scripts.length) {
                window.__pkAdmSpaMounting = false;
                document.addEventListener = origDocAdd;
                window.addEventListener = origWinAdd;
                readyQueue.forEach(function (fn) {
                    try { fn(); } catch (err) { console.error(err); }
                });
                return Promise.resolve();
            }
            var sc = scripts[idx];
            var src = sc.getAttribute('src');
            var scType = (sc.getAttribute('type') || '').toLowerCase();
            if (src) {
                if (vendorBundleLoaded(src)) return execOne(idx + 1);
                var abs = new URL(src, window.location.href).href;
                if (extCache.has(abs)) {
                    try {
                        var elC = document.createElement('script');
                        if (scType === 'module') elC.type = 'module';
                        elC.text = (scType === 'module') ? extCache.get(abs) : normalizeTopLevelConstLet(extCache.get(abs));
                        document.body.appendChild(elC);
                        elC.remove();
                    } catch (errC) {
                        console.error('Admin SPA ext script error:', errC);
                    }
                    return execOne(idx + 1);
                }
                return fetch(abs, { credentials: 'same-origin' })
                    .then(function (r) { if (!r.ok) throw new Error('Script fetch failed'); return r.text(); })
                    .then(function (code) {
                        extCache.set(abs, code);
                        try {
                            var el = document.createElement('script');
                            if (scType === 'module') el.type = 'module';
                            el.text = (scType === 'module') ? code : normalizeTopLevelConstLet(code);
                            document.body.appendChild(el);
                            el.remove();
                        } catch (errE) {
                            console.error('Admin SPA ext script error:', errE);
                        }
                    })
                    .catch(function () {
                        return new Promise(function (resolve) {
                            var s = document.createElement('script');
                            s.src = abs;
                            s.onload = resolve; s.onerror = resolve;
                            document.body.appendChild(s);
                        });
                    })
                    .then(function () { return execOne(idx + 1); });
            }
            var raw = sc.textContent || '';
            if (raw.trim()) {
                try {
                    var inlineEl = document.createElement('script');
                    inlineEl.text = normalizeTopLevelConstLet(raw);
                    document.body.appendChild(inlineEl);
                    inlineEl.remove();
                } catch (err) {
                    console.error('Admin SPA script error:', err);
                }
            }
            return execOne(idx + 1);
        }

        return Promise.all(preloadJobs)
            .then(function () { return execOne(0); })
            .finally(function () {
                window.__pkAdmSpaMounting = false;
                document.addEventListener = origDocAdd;
                window.addEventListener = origWinAdd;
            });
    }

    function mountSpaEntry(entry, targetUrl, pushState) {
        var doc = new window.DOMParser().parseFromString(entry.html, 'text/html');
        var newMain = doc.getElementById('pkAdmMain');
        var liveMain = document.getElementById('pkAdmMain');
        if (!newMain || !liveMain) {
            window.location.assign(targetUrl);
            return Promise.resolve();
        }

        cleanupPrevPage();

        if (doc.title) document.title = doc.title;
        var newTitle = doc.getElementById('pkAdmTopTitle');
        var liveTitle = document.getElementById('pkAdmTopTitle');
        if (newTitle && liveTitle) liveTitle.textContent = newTitle.textContent;
        var newCrumb = doc.getElementById('pkAdmTopCrumb');
        var liveCrumb = document.getElementById('pkAdmTopCrumb');
        if (newCrumb && liveCrumb) {
            liveCrumb.textContent = newCrumb.textContent;
            liveCrumb.hidden = newCrumb.hasAttribute('hidden');
        }

        // Page-specific <link> and <style> sync
        document.head.querySelectorAll('style').forEach(function (el) {
            if (el.hasAttribute('data-pk-shell-style')) return;
            if (el.id === 'pkShellBaseCss') return;
            var txt = el.textContent || '';
            if (txt.indexOf('--brand:') !== -1 || txt.indexOf('.pk-app__side') !== -1 || txt.indexOf('#sec33UserModal') !== -1 || txt.indexOf('.swal2-') !== -1) return;
            el.remove();
        });
        var existingLinks = {};
        document.querySelectorAll('link[rel="stylesheet"][href]').forEach(function (lk) {
            try { existingLinks[new URL(lk.getAttribute('href'), window.location.href).href] = 1; } catch (e) {}
        });
        doc.querySelectorAll('link[rel="stylesheet"][href]').forEach(function (lk) {
            try {
                var absHref = new URL(lk.getAttribute('href'), entry.finalUrl || targetUrl).href;
                if (!existingLinks[absHref]) {
                    existingLinks[absHref] = 1;
                    var linkEl = document.createElement('link');
                    linkEl.rel = 'stylesheet';
                    linkEl.href = absHref;
                    linkEl.setAttribute('data-pk-spa-link', '1');
                    document.head.appendChild(linkEl);
                }
            } catch (e) {}
        });
        doc.querySelectorAll('style').forEach(function (st) {
            if (st.hasAttribute('data-pk-shell-style') || st.id === 'pkShellBaseCss') return;
            if (st.closest && st.closest('[data-pk-shell-region]')) return;
            var txt = st.textContent || '';
            if (txt.indexOf('--brand:') !== -1 || txt.indexOf('.pk-app__side') !== -1 || txt.indexOf('#sec33UserModal') !== -1 || txt.indexOf('.swal2-') !== -1) return;
            var newSt = document.createElement('style');
            newSt.setAttribute('data-pk-spa-style', '1');
            newSt.textContent = txt;
            document.head.appendChild(newSt);
        });

        var pageScripts = [];
        doc.querySelectorAll('script').forEach(function (sc) {
            if (sc.hasAttribute('data-pk-shell-script')) return;
            if (sc.getAttribute('type') === 'application/json') return;
            if (sc.closest && (sc.closest('[data-pk-shell-region]') || sc.closest('.bc-receipt-host'))) return;
            var t = (sc.getAttribute('type') || '').toLowerCase();
            if (t && t !== 'text/javascript' && t !== 'application/javascript' && t !== 'module') return;
            var src = sc.getAttribute('src') || '';
            if (src && /(?:jquery|sweetalert2|bc-custom-all|bc-custom-vendor|bc-custom-super|ai-assistant)/i.test(src)) return;
            if (!src && (sc.textContent || '').indexOf('window.showTransactionDetails =') !== -1) return;
            pageScripts.push(sc);
        });

        newMain.querySelectorAll('script').forEach(function (el) { el.remove(); });
        liveMain.innerHTML = newMain.innerHTML;

        var resolvedTarget = new URL(targetUrl, window.location.href);
        var cleanActionUrl = resolvedTarget.pathname + resolvedTarget.search;
        liveMain.querySelectorAll('form').forEach(function (f) {
            var act = f.getAttribute('action');
            if (act === null || act.trim() === '') f.setAttribute('action', cleanActionUrl);
        });

        var newActiveMap = {};
        doc.querySelectorAll('.pk-app__nav a.pk-app__glink.is-active').forEach(function (a) {
            newActiveMap[cacheKey(a.getAttribute('href') || '')] = 1;
        });
        document.querySelectorAll('.pk-app__nav a.pk-app__glink').forEach(function (a) {
            a.classList.toggle('is-active', !!newActiveMap[cacheKey(a.getAttribute('href') || '')]);
        });

        var activeGroup = detectGroupForUrl(resolvedTarget.href);
        renderSubBar(activeGroup, resolvedTarget.href);
        syncSidebarDrawers(activeGroup ? activeGroup.slug : '', resolvedTarget.href, false);

        var newNoticeMenu = doc.getElementById('pkAdmNoticeMenu');
        var liveNoticeMenu = document.getElementById('pkAdmNoticeMenu');
        if (newNoticeMenu && liveNoticeMenu) {
            liveNoticeMenu.innerHTML = newNoticeMenu.innerHTML;
        }
        var newNoticeBtn = doc.getElementById('pkAdmNotice');
        var liveNoticeBtn = document.getElementById('pkAdmNotice');
        if (newNoticeBtn && liveNoticeBtn) {
            var newBadge = newNoticeBtn.querySelector('#pkAdmNoticeBadge');
            var liveBadge = liveNoticeBtn.querySelector('#pkAdmNoticeBadge');
            if (newBadge && liveBadge) {
                liveBadge.textContent = newBadge.textContent;
            } else if (newBadge && !liveBadge) {
                liveNoticeBtn.appendChild(newBadge.cloneNode(true));
            } else if (!newBadge && liveBadge) {
                liveBadge.remove();
            }
        }

        if (pushState) {
            try {
                window.history.pushState({ pkAdmSpa: 1, url: resolvedTarget.href }, '', resolvedTarget.href);
            } catch (e) {}
        }

        return runPageScripts(pageScripts).then(function () {
            if (resolvedTarget.hash) {
                var targetEl = document.getElementById(resolvedTarget.hash.slice(1));
                if (targetEl) targetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
            } else {
                window.scrollTo({ top: 0, behavior: 'auto' });
            }
            setTimeout(collectAndPrefetch, 60);
        });
    }

    function navigateSpa(targetUrl, pushState) {
        var resolved = new URL(targetUrl, window.location.href);
        var targetKey = cacheKey(resolved.href);
        var currentKey = cacheKey(window.location.href);
        if (targetKey === currentKey && resolved.hash) {
            var hEl = document.getElementById(resolved.hash.slice(1));
            if (hEl) hEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
            return Promise.resolve();
        }

        var seq = ++navSeq;
        var cached = isNoCacheUrl(resolved.href) ? null : htmlCache.get(targetKey);
        var age = cached ? (Date.now() - cached.ts) : Infinity;
        if (cached && age < CACHE_TTL_MS) {
            if (age > FRESH_TTL_MS) {
                fetchPageHtml(resolved.href, true, true).catch(function () {});
            }
            return mountSpaEntry(cached, resolved.href, pushState)
                .catch(function () {
                    if (seq === navSeq) window.location.assign(resolved.href);
                });
        }

        activeNavigations++;
        abortAllPrefetches();
        mainEl.classList.add('is-spa-busy');
        setBar(68, true);

        return fetchPageHtml(resolved.href, false)
            .then(function (entry) {
                if (seq !== navSeq) return;
                setBar(100, true);
                return mountSpaEntry(entry, resolved.href, pushState);
            })
            .catch(function () {
                if (seq === navSeq) window.location.assign(resolved.href);
            })
            .finally(function () {
                activeNavigations = Math.max(0, activeNavigations - 1);
                if (seq === navSeq) {
                    mainEl.classList.remove('is-spa-busy');
                    setTimeout(function () { setBar(0, false); }, 140);
                }
                if (activeNavigations === 0) pumpPrefetch();
            });
    }

    function collectAndPrefetch() {
        if (shouldSkipBackgroundPrefetch()) return;
        var urls = [];
        var seen = {};
        document.querySelectorAll('#pkAdmSubBar a[href], .pk-app__top .pk-app__actions a[href], #pkAdmMain .pk-matrix a.pk-matrix__card[href]').forEach(function (a) {
            if (a.hasAttribute('data-pk-logout') || a.hasAttribute('download')) return;
            var h = a.getAttribute('href');
            if (!isEligibleHref(h)) return;
            var key = cacheKey(h);
            if (key === cacheKey(window.location.href) || seen[key]) return;
            seen[key] = 1;
            urls.push(new URL(h, window.location.href).href);
        });
        prefetchUrls(urls, MAX_PREFETCH_BATCH, MAX_PREFETCH_CONCURRENCY, true);
    }

    var menuWarmed = false;
    function scheduleMenuWarmup() {
        if (menuWarmed || shouldSkipBackgroundPrefetch()) return;
        menuWarmed = true;
        var runWarm = function () {
            if (shouldSkipBackgroundPrefetch()) return;
            var urls = [];
            var seen = {};
            var curGroup = detectGroupForUrl(window.location.href);
            if (curGroup) {
                if (curGroup.hub) {
                    var hu = resolveAreaUrl(curGroup.hub);
                    if (isEligibleHref(hu)) {
                        var hAbs = new URL(hu, window.location.href).href;
                        var hk = cacheKey(hAbs);
                        if (hk !== cacheKey(window.location.href) && !seen[hk]) { seen[hk] = 1; urls.push(hAbs); }
                    }
                }
                (curGroup.children || []).forEach(function (ch) {
                    var cu = resolveAreaUrl(ch.href);
                    if (!isEligibleHref(cu)) return;
                    var cAbs = new URL(cu, window.location.href).href;
                    var ck = cacheKey(cAbs);
                    if (ck !== cacheKey(window.location.href) && !seen[ck]) { seen[ck] = 1; urls.push(cAbs); }
                });
            }
            prefetchUrls(urls, MAX_PREFETCH_BATCH, MAX_PREFETCH_CONCURRENCY, false);
        };
        var startAfterLoad = function () {
            if (typeof window.requestIdleCallback === 'function') {
                window.requestIdleCallback(runWarm, { timeout: 1500 });
            } else {
                setTimeout(runWarm, 250);
            }
        };
        if (document.readyState === 'complete') {
            startAfterLoad();
        } else {
            window.addEventListener('load', startAfterLoad, { once: true });
        }
    }

    // Initialize 0ms sidebar submenu drawers & top submenu tab bar immediately (even on BLOCKED_FILES maintenance pages)
    buildSidebarDrawers();
    var initialGroup = detectGroupForUrl(window.location.href);
    renderSubBar(initialGroup, window.location.href);
    syncSidebarDrawers(initialGroup ? initialGroup.slug : '', window.location.href, false);
    if (!isBlockedCurrent) scheduleMenuWarmup();

    // 0ms reload-free sidebar submenu switching on group click
    sideEl.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        var gLink = e.target && e.target.closest ? e.target.closest('a[data-pk-adm-group]') : null;
        if (!gLink) return;
        e.preventDefault();
        var slug = gLink.getAttribute('data-pk-adm-group');
        var group = groupBySlug[slug];
        syncSidebarDrawers(slug, window.location.href, true);
        if (group) {
            renderSubBar(group, window.location.href);
        }
    });

    if (isBlockedCurrent) return;

    var SPA_CLICK_SELECTOR = '#pkAppSide a[href], #pkAdmSubBar a[href], .pk-app__top .pk-app__actions a[href], #pkAdmMain a[href], #pkAdmMain button[data-href], #pkAdmMain [data-pk-href], #pkAppProfileMenu a[href], #pkAdmNoticeMenu a[href]';

    // Warm cache immediately on hover/touch for 0ms clicks (and silently revalidate stale entries >60s)
    ['pointerenter', 'touchstart'].forEach(function (evName) {
        document.addEventListener(evName, function (e) {
            var el = e.target && e.target.closest ? e.target.closest(SPA_CLICK_SELECTOR) : null;
            if (!el || el.hasAttribute('data-pk-adm-group') || el.hasAttribute('data-pk-logout') || el.hasAttribute('download')) return;
            var h = el.getAttribute('href') || el.getAttribute('data-href') || el.getAttribute('data-pk-href');
            if (!isEligibleHref(h)) return;
            var abs = new URL(h, window.location.href).href;
            if (isNoCacheUrl(abs)) return;
            var key = cacheKey(abs);
            if (key === cacheKey(window.location.href)) return;
            var cached = htmlCache.get(key);
            var stale = cached && (Date.now() - cached.ts) > FRESH_TTL_MS;
            if (cached && !stale) return;
            fetchPageHtml(abs, true, stale).catch(function () {});
        }, { capture: true, passive: true });
    });

    // 0ms SPA click interception across sidebar sub-items, top submenu tabs, topbar actions, workspace cards/buttons/icons, profile & notice menus
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        var link = e.target && e.target.closest ? e.target.closest(SPA_CLICK_SELECTOR) : null;
        if (!link) return;
        if (link.hasAttribute('data-pk-adm-group') || link.hasAttribute('data-pk-logout') || link.hasAttribute('download') || link.hasAttribute('data-bs-toggle') || link.hasAttribute('onclick')) return;
        if ((link.getAttribute('target') || '').toLowerCase() === '_blank') return;
        var href = link.getAttribute('href') || link.getAttribute('data-href') || link.getAttribute('data-pk-href');
        if (!isEligibleHref(href)) return;
        e.preventDefault();
        navigateSpa(href, true);
    });

    document.addEventListener('submit', function (e) {
        abortAllPrefetches();
        var form = e.target;
        if (form && ((form.getAttribute('method') || 'get').toLowerCase()) === 'post') {
            htmlCache.clear();
        }
    });

    window.addEventListener('pagehide', abortAllPrefetches);
    window.addEventListener('beforeunload', abortAllPrefetches);

    window.addEventListener('popstate', function (e) {
        if (e.state && e.state.pkAdmSpa && e.state.url && isEligibleHref(e.state.url)) {
            navigateSpa(e.state.url, false);
        }
    });

    if (!window.history.state) {
        try {
            window.history.replaceState({ pkAdmSpa: 1, url: window.location.href }, '', window.location.href);
        } catch (e) {}
    }

    if (document.readyState === 'complete') {
        setTimeout(collectAndPrefetch, 180);
    } else {
        window.addEventListener('load', function () { setTimeout(collectAndPrefetch, 180); }, { once: true });
    }
})();
</script>
<?php endif; ?>
<script data-pk-shell-script="1">
(function () {
    function loadOptionalFont() {
        try {
            if (navigator.onLine === false) return;
            var c = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
            if (c && c.saveData) return;
            if (document.getElementById('pkInterFontCss')) return;
            var l = document.createElement('link');
            l.id = 'pkInterFontCss';
            l.rel = 'stylesheet';
            l.href = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap';
            document.head.appendChild(l);
        } catch (e) {}
    }
    var queueFont = function () {
        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(loadOptionalFont, { timeout: 2500 });
        } else {
            setTimeout(loadOptionalFont, 150);
        }
    };
    if (document.readyState === 'complete') {
        setTimeout(queueFont, 80);
    } else {
        window.addEventListener('load', function () { setTimeout(queueFont, 80); }, { once: true });
    }
})();
</script>
</body>
</html>
        <?php
    }
}

if (!function_exists('bc_adm_assets')) {
    /**
     * The back-office script bundles, loaded only where actually needed so heavy
     * unused vendor bundles never stall initial load or SPA warmup.
     */
    function bc_adm_assets($area, $opts = array()) {
        $page = bc_adm_current_page();
        $root = bc_adm_base();
        // Path relative to the area directory (the old partials used ../assets-2/...).
        $vendor = '../assets-2/vendor/';
        $area_prefix = $area === 'spadmin' ? 'super' : 'vendor';

        $charts = array('Dashboard.php', 'SalesAnalysis.php', 'SalesCalculator.php', 'SubscriptionReports.php');
        $tables = array('Transactions.php', 'UserManagement.php', 'PaymentOrders.php', 'GiftCard.php', 'Users.php', 'BatchTransactions.php', 'Withdrawals.php', 'FundTransferRequests.php', 'MarketPlace.php', 'APIRequests.php', 'KnowledgeBase.php', 'BlogPosts.php', 'TransactionLimits.php');

        echo '<script src="' . $vendor . 'jquery/jquery-3.3.1.min.js" defer data-pk-shell-script="1"></script>' . "\n";
        if (in_array($page, $charts, true)) {
            echo '<script src="' . $vendor . 'apexcharts/apexcharts.min.js" defer></script>' . "\n";
        }
        if (in_array($page, $tables, true)) {
            echo '<script src="' . $vendor . 'simple-datatables/simple-datatables.js" defer></script>' . "\n";
        }
        $all_helper_file = __DIR__ . '/../jsfile/bc-custom-all.js';
        $all_helper_version = is_file($all_helper_file) ? substr(hash_file('sha256', $all_helper_file), 0, 12) : '1';
        echo '<script src="' . htmlspecialchars($root, ENT_QUOTES, 'UTF-8') . '/jsfile/bc-custom-all.js?v=' . $all_helper_version . '" defer data-pk-shell-script="1"></script>' . "\n";
        // Content version prevents a stale footer helper from replacing repaired page handlers.
        $helper_file = __DIR__ . '/../jsfile/bc-custom-' . $area_prefix . '.js';
        $helper_version = is_file($helper_file) ? substr(hash_file('sha256', $helper_file), 0, 12) : '1';
        echo '<script src="' . htmlspecialchars($root, ENT_QUOTES, 'UTF-8') . '/jsfile/bc-custom-' . $area_prefix . '.js?v=' . $helper_version . '" defer data-pk-shell-script="1"></script>' . "\n";
        $inline_otp_file = __DIR__ . '/../asset/bc-admin-inline-otp.js';
        $inline_otp_version = is_file($inline_otp_file) ? substr(hash_file('sha256', $inline_otp_file), 0, 12) : '1';
        echo '<script src="../asset/bc-admin-inline-otp.js?v=' . $inline_otp_version . '" defer data-pk-shell-script="1"></script>' . "\n";
        if (!empty($opts['assets']) && is_array($opts['assets'])) {
            foreach ($opts['assets'] as $src) {
                echo '<script src="' . htmlspecialchars((string)$src, ENT_QUOTES, 'UTF-8') . '"></script>' . "\n";
            }
        }
    }
}

if (!function_exists('bc_adm_api_directory')) {
    /**
     * Authoritative map of every admin-configurable API: which service it powers,
     * its purpose, where the admin configures it, and which user-facing page(s) it links to.
     */
    function bc_adm_api_directory() {
        return array(
            'airtime' => array(
                'api_name'      => 'Airtime Top-Up API',
                'category'      => 'VTU & Bills',
                'service'       => 'VTU Airtime Recharge (MTN, Airtel, Glo, 9mobile)',
                'purpose'       => 'Processes instant mobile airtime top-ups, fetches network variation/discount rates, and settles purchase callbacks.',
                'admin_page'    => 'Airtime.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Buy Airtime (/web/Airtime.php)', 'path' => '../web/Airtime.php'),
                    array('label' => 'Admin Bulk/Product Setup (ProductSetUp.php)', 'path' => 'ProductSetUp.php'),
                ),
            ),
            'sme-data' => array(
                'api_name'      => 'SME Data API',
                'category'      => 'VTU & Bills',
                'service'       => 'SME Data Bundles',
                'purpose'       => 'Delivers discounted SME data plans, fetches live plan variations from your upstream gateway, and records data order statuses.',
                'admin_page'    => 'SmeData.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Buy Data — SME (/web/SmeData.php)', 'path' => '../web/SmeData.php'),
                ),
            ),
            'shared-data' => array(
                'api_name'      => 'Shared Data API',
                'category'      => 'VTU & Bills',
                'service'       => 'Shared / Gifting Data Bundles',
                'purpose'       => 'Handles shared data bundle provisioning and automated plan variation syncing across supported mobile networks.',
                'admin_page'    => 'SharedData.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Shared Data (/web/SharedData.php)', 'path' => '../web/SharedData.php'),
                ),
            ),
            'corporate-data' => array(
                'api_name'      => 'Corporate Gifting Data API',
                'category'      => 'VTU & Bills',
                'service'       => 'Corporate Gifting Data Plans',
                'purpose'       => 'Provisions corporate-gifting data bundles and pulls plan costs/codes from the selected data API.',
                'admin_page'    => 'CorporateData.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Corporate Data (/web/CorporateData.php)', 'path' => '../web/CorporateData.php'),
                ),
            ),
            'direct-data' => array(
                'api_name'      => 'Direct / Regular Data API',
                'category'      => 'VTU & Bills',
                'service'       => 'Direct Data Plans',
                'purpose'       => 'Executes direct carrier data top-ups and syncs official regular bundle pricing.',
                'admin_page'    => 'DirectData.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Direct Data (/web/DirectData.php)', 'path' => '../web/DirectData.php'),
                ),
            ),
            'cable' => array(
                'api_name'      => 'Cable TV Subscription API',
                'category'      => 'VTU & Bills',
                'service'       => 'DStv, GOtv, Startimes & Showmax Subscriptions',
                'purpose'       => 'Verifies decoder IUC/Smartcard numbers, fetches bouquet plans, and renews Cable TV packages.',
                'admin_page'    => 'Cable.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Cable TV (/web/Cable.php)', 'path' => '../web/Cable.php'),
                ),
            ),
            'electric' => array(
                'api_name'      => 'Electricity Token API',
                'category'      => 'VTU & Bills',
                'service'       => 'Prepaid & Postpaid Electricity Bills (All DISCOs)',
                'purpose'       => 'Validates customer meter numbers before payment and generates prepaid meter tokens or settles postpaid bills.',
                'admin_page'    => 'Electric.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Electricity (/web/Electric.php)', 'path' => '../web/Electric.php'),
                ),
            ),
            'exam' => array(
                'api_name'      => 'Exam PINs API',
                'category'      => 'VTU & Bills',
                'service'       => 'WAEC, NECO, NABTEB & JAMB Result Checker PINs',
                'purpose'       => 'Purchases and returns instant examination scratch-card/result-checker PINs and serial numbers.',
                'admin_page'    => 'Exam.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Exam PINs (/web/Exam.php)', 'path' => '../web/Exam.php'),
                ),
            ),
            'betting' => array(
                'api_name'      => 'Betting Wallet Funding API',
                'category'      => 'VTU & Bills',
                'service'       => 'Sports Betting Account Top-Ups',
                'purpose'       => 'Verifies customer betting account IDs and funds supported sportsbook wallets.',
                'admin_page'    => 'Betting.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Betting (/web/Betting.php)', 'path' => '../web/Betting.php'),
                ),
            ),
            'sms' => array(
                'api_name'      => 'Bulk SMS API',
                'category'      => 'VTU & Bills',
                'service'       => 'Bulk SMS & Sender ID Messaging',
                'purpose'       => 'Dispatches bulk SMS campaigns to recipient phone numbers using approved Sender IDs.',
                'admin_page'    => 'BulkSMS.php',
                'admin_section' => 'API Setting',
                'linked_pages'  => array(
                    array('label' => 'Bulk SMS (/web/BulkSMS.php)', 'path' => '../web/BulkSMS.php'),
                    array('label' => 'Sender ID Approvals (SenderIDRequests.php)', 'path' => 'SenderIDRequests.php'),
                ),
            ),
            'rechargecard' => array(
                'api_name'      => 'Recharge Card E-PIN API',
                'category'      => 'Print Hub',
                'service'       => 'Printable Airtime Recharge Card E-PINs',
                'purpose'       => 'Generates bulk airtime recharge PINs and serials for user printing via the Print Hub.',
                'admin_page'    => 'Rechargecard.php',
                'admin_section' => 'API Gateway Settings',
                'linked_pages'  => array(
                    array('label' => 'Recharge Card Printing (/web/Rechargecard.php)', 'path' => '../web/Rechargecard.php'),
                    array('label' => 'Print Hub (/web/PrintHub.php)', 'path' => '../web/PrintHub.php'),
                ),
            ),
            'datacard' => array(
                'api_name'      => 'Data Card E-PIN API',
                'category'      => 'Print Hub',
                'service'       => 'Printable Data Card E-PINs',
                'purpose'       => 'Generates printable data bundle E-PINs for users and agents.',
                'admin_page'    => 'Datacard.php',
                'admin_section' => 'API Gateway Settings',
                'linked_pages'  => array(
                    array('label' => 'Data Card Printing (/web/Datacard.php)', 'path' => '../web/Datacard.php'),
                    array('label' => 'Print Hub (/web/PrintHub.php)', 'path' => '../web/PrintHub.php'),
                ),
            ),
            'print-hub' => array(
                'api_name'      => 'Print Hub Manual & Plan Configuration',
                'category'      => 'Print Hub',
                'service'       => 'Print Hub E-PIN Cards (Data, Airtime, Cable, Electric, Exam, Betting)',
                'purpose'       => 'Configures Print Hub plan pricing, batch stock, and manual fulfillment tracking alongside your VTU APIs.',
                'admin_page'    => 'DataBundleCard.php',
                'admin_section' => 'Print Hub Settings',
                'linked_pages'  => array(
                    array('label' => 'Print Hub (/web/PrintHub.php)', 'path' => '../web/PrintHub.php'),
                    array('label' => 'Batch Transactions (BatchTransactions.php)', 'path' => 'BatchTransactions.php'),
                ),
            ),
            'gift-card' => array(
                'api_name'      => 'Reloadly Gift Card API',
                'category'      => 'Gift Cards & Crypto',
                'service'       => 'International Gift Cards Catalogue & Orders',
                'purpose'       => 'Authenticates with Reloadly (Client ID & Secret), syncs the global gift card product catalogue, and fulfils user gift card purchases.',
                'admin_page'    => 'GiftCard.php',
                'admin_section' => 'Reloadly Credentials',
                'linked_pages'  => array(
                    array('label' => 'Gift Cards (/web/GiftCard.php)', 'path' => '../web/GiftCard.php'),
                    array('label' => 'Gift Card Product Setup (GiftCardSetup.php)', 'path' => 'GiftCardSetup.php'),
                ),
            ),
            'payment-gateways' => array(
                'api_name'      => 'Integrated Payment Gateways (Paystack, PayHub, Monnify, Flutterwave, BeeWave, PayVessel)',
                'category'      => 'Payments & Payouts',
                'service'       => 'Wallet Funding Checkout & Dedicated Virtual Bank Accounts',
                'purpose'       => 'Processes card/bank/USSD wallet deposits, verifies webhook signatures, and issues/credits dedicated virtual bank accounts.',
                'admin_page'    => 'PaymentGateway.php',
                'admin_section' => 'Integrated Payment Gateways',
                'linked_pages'  => array(
                    array('label' => 'Fund Wallet (/web/Fund.php)', 'path' => '../web/Fund.php'),
                    array('label' => 'Virtual Banks (/web/VirtualBanks.php)', 'path' => '../web/VirtualBanks.php'),
                ),
            ),
            'payout-gateway' => array(
                'api_name'      => 'Withdrawal & Payout API (PayHub / Paystack)',
                'category'      => 'Payments & Payouts',
                'service'       => 'User & Vendor Bank Withdrawals / Transfers',
                'purpose'       => 'Resolves recipient bank accounts and executes automated NGN bank payouts when users withdraw from their wallet.',
                'admin_page'    => 'PaymentGateway.php',
                'admin_section' => 'Finance & Withdrawal Settings',
                'linked_pages'  => array(
                    array('label' => 'Send Fund / Bank Transfer (/web/SendFund.php)', 'path' => '../web/SendFund.php'),
                    array('label' => 'Withdrawals Queue (Withdrawals.php)', 'path' => 'Withdrawals.php'),
                ),
            ),
            'fintech-api' => array(
                'api_name'      => 'Fintech API Access (Klasha, Flutterwave, Platnova, 1GLOBAL)',
                'category'      => 'Fintech & Global',
                'service'       => 'Cross-Border Payouts, China Payout, Global Tuition, Travel eSIM, POS & Virtual Cards',
                'purpose'       => 'Unlocks and stores API credentials for international remittances, tuition payments, eSIM plans, POS requests, and USD virtual cards.',
                'admin_page'    => 'PaymentGateway.php',
                'admin_section' => 'Fintech API Access',
                'linked_pages'  => array(
                    array('label' => 'FinPay Multi-Currency (/web/FinPay.php)', 'path' => '../web/FinPay.php'),
                    array('label' => 'International Transfer (/web/IntlTransfer.php)', 'path' => '../web/IntlTransfer.php'),
                    array('label' => 'Global Tuition (/web/Tuition.php)', 'path' => '../web/Tuition.php'),
                    array('label' => 'Travel eSIM (/web/ESIM.php)', 'path' => '../web/ESIM.php'),
                    array('label' => 'POS Request (/web/POSRequest.php)', 'path' => '../web/POSRequest.php'),
                ),
            ),
            'klasha-gateway' => array(
                'api_name'      => 'Klasha Encrypted Gateway API',
                'category'      => 'Fintech & Global',
                'service'       => 'FinPay Multi-Currency (Global Wire, Pay to China, Virtual Accounts, Payment Links & Live FX)',
                'purpose'       => 'Stores encrypted Klasha merchant keys, login email, and Business ID used by FinPay multi-currency services.',
                'admin_page'    => 'PaymentGateway.php',
                'admin_section' => 'Klasha API Settings',
                'linked_pages'  => array(
                    array('label' => 'FinPay Multi-Currency (/web/FinPay.php)', 'path' => '../web/FinPay.php'),
                ),
            ),
            'fintech-routing' => array(
                'api_name'      => 'Fintech Service Routing & Provider Credentials (Platnova / 1GLOBAL / Klasha / Flutterwave)',
                'category'      => 'Fintech & Global',
                'service'       => 'Per-Service Request Routing (Intl Transfer, Tuition, eSIM, POS, Crypto Hub)',
                'purpose'       => 'Selects which enabled provider handles each fintech service route and stores Platnova/1GLOBAL/Klasha runtime keys.',
                'admin_page'    => 'ServiceControl.php',
                'admin_section' => 'Active Fintech Provider & Request Routes',
                'linked_pages'  => array(
                    array('label' => 'International Transfer (/web/IntlTransfer.php)', 'path' => '../web/IntlTransfer.php'),
                    array('label' => 'Global Tuition (/web/Tuition.php)', 'path' => '../web/Tuition.php'),
                    array('label' => 'Travel eSIM (/web/ESIM.php)', 'path' => '../web/ESIM.php'),
                    array('label' => 'Crypto Hub (/web/CryptoHub.php)', 'path' => '../web/CryptoHub.php'),
                ),
            ),
            'fx-api' => array(
                'api_name'      => 'Currency Conversion API (ExchangeRate-API)',
                'category'      => 'Platform & FX',
                'service'       => 'Live FX Rate Converter & Multi-Currency Pricing',
                'purpose'       => 'Fetches live currency exchange rates for the landing-page converter widget and currency-priced services.',
                'admin_page'    => 'ServiceControl.php',
                'admin_section' => 'Currency Conversion API',
                'linked_pages'  => array(
                    array('label' => 'Public Landing Converter (/index.php)', 'path' => '../index.php'),
                    array('label' => 'International Transfer (/web/IntlTransfer.php)', 'path' => '../web/IntlTransfer.php'),
                ),
            ),
            'identity-api' => array(
                'api_name'      => 'Identity Verification Provider API (Prembly, Dojah, QoreID, Smile Identity, Monnify, Localhost)',
                'category'      => 'Identity & KYC',
                'service'       => 'KYC Verification, BVN Lookup & NIN Slip Printing',
                'purpose'       => 'Verifies user BVN/NIN records against government/banking identity databases and performs name matching before KYC approval.',
                'admin_page'    => 'IdentityAPI.php',
                'admin_section' => 'Identity Verification Provider',
                'linked_pages'  => array(
                    array('label' => 'KYC Verification (/web/KYCVerification.php)', 'path' => '../web/KYCVerification.php'),
                    array('label' => 'BVN Verification (/web/BVNVerification.php)', 'path' => '../web/BVNVerification.php'),
                    array('label' => 'NIN Card (/web/NINCard.php)', 'path' => '../web/NINCard.php'),
                ),
            ),
            'virtual-card' => array(
                'api_name'      => 'Virtual Dollar Card API (Flutterwave)',
                'category'      => 'Fintech & Global',
                'service'       => 'USD Virtual Cards (Issuance, Funding, Freeze/Unfreeze)',
                'purpose'       => 'Issues, funds, and manages USD virtual debit cards using your configured Flutterwave gateway keys and profit margins.',
                'admin_page'    => 'VirtualCard.php',
                'admin_section' => 'Virtual Card Manager',
                'linked_pages'  => array(
                    array('label' => 'Virtual Cards (/web/VirtualCard.php)', 'path' => '../web/VirtualCard.php'),
                    array('label' => 'Gateway Keys (PaymentGateway.php)', 'path' => 'PaymentGateway.php'),
                ),
            ),
            'crypto-hub' => array(
                'api_name'      => 'Crypto Hub & Stablecoin Gateway Configuration',
                'category'      => 'Gift Cards & Crypto',
                'service'       => 'Stablecoin Wallets (USDC / USDT / RLUSD) & Crypto Withdrawals',
                'purpose'       => 'Controls crypto withdrawal approvals, swap fees, asset/network policies, and gateway settlement routing.',
                'admin_page'    => 'CryptoHub.php',
                'admin_section' => 'Crypto Hub Management',
                'linked_pages'  => array(
                    array('label' => 'Crypto Hub (/web/CryptoHub.php)', 'path' => '../web/CryptoHub.php'),
                    array('label' => 'Crypto Policies (CryptoPolicies.php)', 'path' => 'CryptoPolicies.php'),
                ),
            ),
            'esim' => array(
                'api_name'      => 'Travel eSIM API (1GLOBAL Connect & Platnova)',
                'category'      => 'Fintech & Global',
                'service'       => 'Travel eSIM Data Plans & QR Provisioning (190+ Countries)',
                'purpose'       => 'Configures 1GLOBAL Connect OAuth access tokens, Platnova X-API-Key live eSIM plan fetching, service visibility, and request routing.',
                'admin_page'    => 'ESIM.php',
                'admin_section' => 'Travel eSIM API Manager',
                'linked_pages'  => array(
                    array('label' => 'Travel eSIM (/web/ESIM.php)', 'path' => '../web/ESIM.php'),
                    array('label' => 'Service Control (ServiceControl.php)', 'path' => 'ServiceControl.php'),
                    array('label' => 'Fintech API Access (PaymentGateway.php)', 'path' => 'PaymentGateway.php'),
                ),
            ),
            'intl-airtime' => array(
                'api_name'      => 'Global Airtime APIs (VTPass, Reloadly, DingConnect, DT One, Sochitel, Zendit, Phaze)',
                'category'      => 'VTU & Global',
                'service'       => 'International Mobile Top-Ups across 170+ Countries',
                'purpose'       => 'Configures credentials, live route switching, USD/NGN FX rate, Personal/Business discounts, and automated country/operator catalog fetching.',
                'admin_page'    => 'GlobalAirtime.php',
                'admin_section' => 'Global Airtime API Manager',
                'linked_pages'  => array(
                    array('label' => 'Global Airtime (/web/GlobalAirtime.php)', 'path' => '../web/GlobalAirtime.php'),
                    array('label' => 'Pricing Page (/web/Pricing.php)', 'path' => '../web/Pricing.php'),
                    array('label' => 'Service Control (ServiceControl.php)', 'path' => 'ServiceControl.php'),
                ),
            ),
        );
    }
}

if (!function_exists('bc_adm_render_api_info_box')) {
    /**
     * Renders a compact, clear Purpose + Linked Page(s) banner inside any bc-admin API card.
     */
    function bc_adm_render_api_info_box($key) {
        $dir = bc_adm_api_directory();
        if (!isset($dir[$key])) {
            return;
        }
        $meta = $dir[$key];
        echo '<div class="alert alert-light border rounded-3 p-3 mb-3 small" data-api-info-box="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '">';
        echo '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">';
        echo '<span class="fw-bold text-primary"><i class="bi bi-diagram-2 me-1"></i>Service: ' . htmlspecialchars($meta['service'], ENT_QUOTES, 'UTF-8') . '</span>';
        echo '<span class="badge bg-primary bg-opacity-10 text-primary">' . htmlspecialchars($meta['category'], ENT_QUOTES, 'UTF-8') . '</span>';
        echo '</div>';
        echo '<div class="text-muted mb-2"><strong>Purpose:</strong> ' . htmlspecialchars($meta['purpose'], ENT_QUOTES, 'UTF-8') . '</div>';
        if (!empty($meta['linked_pages']) && is_array($meta['linked_pages'])) {
            echo '<div class="d-flex flex-wrap align-items-center gap-1"><strong class="text-dark me-1">Linked Page(s):</strong>';
            foreach ($meta['linked_pages'] as $lp) {
                $href = htmlspecialchars((string)$lp['path'], ENT_QUOTES, 'UTF-8');
                $lbl = htmlspecialchars((string)$lp['label'], ENT_QUOTES, 'UTF-8');
                echo '<a href="' . $href . '" class="badge bg-white text-dark border text-decoration-none"><i class="bi bi-link-45deg text-primary"></i> ' . $lbl . '</a>';
            }
            echo '</div>';
        }
        echo '</div>';
    }
}
