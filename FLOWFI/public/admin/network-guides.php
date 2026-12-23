<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';
flowfi_admin_require();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$hotspotName = trim((string)flowfi_env('FLOWFI_HOTSPOT_NAME', 'FlowFi'));
if ($hotspotName === '') {
    $hotspotName = 'FlowFi';
}

$routerGuides = [
    [
        'name' => 'MikroTik RouterOS',
        'category' => 'Router and gateway',
        'summary' => 'Use RouterOS HotSpot or your existing captive portal with a separate accounting adapter.',
        'steps' => [
            'Back up the RouterOS configuration and confirm the exact RouterOS version before changing a live gateway.',
            'Create a dedicated guest bridge or VLAN, DHCP scope, and firewall policy. Isolate guest clients from management and private LAN networks.',
            'If using RouterOS HotSpot, bind it only to the guest interface and confirm the portal redirects to the intended guest experience.',
            'If using RADIUS, configure an actual RADIUS server for authentication and accounting. Request session start, interim, and stop updates every 30–60 seconds where supported.',
            'Deploy a venue adapter to translate trusted router/RADIUS accounting into signed FlowFi HTTP events and to apply queued actions. FlowFi is not itself a RADIUS server.',
            'Test IP changes, disconnects, accounting counters, portal/payment reachability, and block/unblock actions with a test device before launch.',
        ],
        'links' => [
            ['label' => 'MikroTik RouterOS documentation', 'url' => 'https://help.mikrotik.com/docs/'],
        ],
    ],
    [
        'name' => 'TP-Link Omada Gateway',
        'category' => 'Router and gateway',
        'summary' => 'Manage the guest network and portal from the Omada Controller; menu labels vary by controller version.',
        'steps' => [
            'Back up the Omada site and confirm the controller, gateway, and firmware versions are supported together.',
            'Create a guest network/VLAN and DHCP scope. Apply gateway rules that prevent access to private LAN and device-management networks.',
            'Create or select the guest SSID, map it to the guest network, and enable client isolation if appropriate for the venue.',
            'In the Omada Controller portal/authentication settings, bind the portal to the guest SSID. Select an external portal or RADIUS option only if that component is deployed and compatible.',
            'Configure the external RADIUS/accounting service and adapter separately. Do not enter a FlowFi HTTP API URL into a RADIUS-server field.',
            'Test portal redirection, session accounting, roaming, and the adapter\'s block/unblock handling on the exact controller and firmware version.',
        ],
        'links' => [
            ['label' => 'Omada portal authentication guide', 'url' => 'https://support.omadanetworks.com/en/document/12909/'],
        ],
    ],
    [
        'name' => 'Ubiquiti UniFi Gateway',
        'category' => 'Router and gateway',
        'summary' => 'Use UniFi Network guest WiFi and portal capabilities with the gateway/controller and a compatible adapter.',
        'steps' => [
            'Back up the UniFi Network site and note the gateway, Network application, and firmware versions.',
            'Create a dedicated guest virtual network/VLAN and WiFi network. Apply guest isolation and firewall rules at the gateway.',
            'Enable the guest portal or hotspot feature supported by your installed UniFi Network version and associate it with the guest WiFi network.',
            'If using external RADIUS, configure the external RADIUS service; FlowFi accepts signed HTTP accounting events, not RADIUS packets.',
            'Connect a tested venue adapter that sends the required accounting fields and applies FlowFi actions at the gateway/controller.',
            'Test new sessions, client MAC randomization, usage updates, captive portal exceptions, and successful block/unblock acknowledgements.',
        ],
        'links' => [
            ['label' => 'UniFi Hotspots and Captive Portals', 'url' => 'https://help.ui.com/hc/en-us/articles/115000166827-UniFi-Hotspots-and-Captive-Portals'],
        ],
    ],
    [
        'name' => 'Generic RADIUS-capable router',
        'category' => 'Router and gateway',
        'summary' => 'For other gateways that support an external portal, RADIUS accounting, and a custom action adapter.',
        'steps' => [
            'Create a guest-only subnet/VLAN with its own DHCP scope and firewall rules; block access to private and management networks.',
            'Enable an external captive portal and allowlist only the FlowFi portal, payment-provider, DNS, and other required guest sign-in destinations.',
            'Configure a real RADIUS server if required by the gateway. Ensure it reports authenticated identity, session ID, MAC, IP, and cumulative counters.',
            'Run a trusted adapter that signs FlowFi events with FLOWFI_ROUTER_WEBHOOK_SECRET and polls/acknowledges actions using FLOWFI_ROUTER_API_KEY.',
            'Verify the adapter can apply actions idempotently and retain portal/payment access when general internet access is blocked.',
            'Run a controlled test with known traffic counters and verify the rolling 1 GiB/60-minute threshold before enabling production enforcement.',
        ],
        'links' => [],
    ],
];

$accessPointGuides = [
    [
        'name' => 'TP-Link Omada EAP',
        'category' => 'Managed access point',
        'summary' => 'Adopt the AP into an Omada Controller and keep guest policy on the gateway/controller.',
        'steps' => [
            'Adopt the EAP into the intended Omada Controller site and update it to a compatible firmware release.',
            'Create the guest SSID and map it to the guest VLAN/network. Use client isolation when guests should not reach one another.',
            'Confirm the gateway, not an isolated AP-only feature, provides DHCP, firewall policy, captive portal, and accounting for that VLAN.',
            'Check that roaming between APs keeps the same guest network and that the gateway/RADIUS accounting source reports the client MAC and IP.',
            'Run a test from multiple APs and verify that changing APs does not bypass the gateway\'s subscription and usage policy.',
        ],
        'links' => [
            ['label' => 'Omada portal authentication guide', 'url' => 'https://support.omadanetworks.com/en/document/12909/'],
        ],
    ],
    [
        'name' => 'Ubiquiti UniFi AP',
        'category' => 'Managed access point',
        'summary' => 'Adopt the AP into UniFi Network; enforce guest access and accounting at the gateway/controller.',
        'steps' => [
            'Adopt the AP into the correct UniFi Network site and check that its firmware is compatible with the controller.',
            'Broadcast a guest WiFi network mapped to a dedicated guest VLAN. Avoid bridging guests into the management or private LAN.',
            'Enable guest/client isolation and portal settings that are supported by the installed UniFi Network version.',
            'Keep DHCP, firewall enforcement, RADIUS/accounting, and FlowFi action handling on a compatible gateway or adapter.',
            'Test roaming across APs, portal access, reported usage, and blocked-device behavior before enabling the venue-wide SSID.',
        ],
        'links' => [
            ['label' => 'UniFi Hotspots and Captive Portals', 'url' => 'https://help.ui.com/hc/en-us/articles/115000166827-UniFi-Hotspots-and-Captive-Portals'],
        ],
    ],
    [
        'name' => 'MikroTik cAP or hAP in AP mode',
        'category' => 'Access point',
        'summary' => 'Use the device as a guest access point while a gateway/RADIUS adapter owns enforcement.',
        'steps' => [
            'Back up the device configuration and confirm whether it is managed standalone or through CAPsMAN.',
            'Create or select a guest SSID and bridge it only to the guest VLAN/network provided by the gateway.',
            'Do not enable a second DHCP server, NAT boundary, or independent guest portal unless that is the venue network design.',
            'Keep the gateway/RADIUS accounting source responsible for client identity, usage counters, and block/unblock actions.',
            'Test DHCP, isolation, roaming, and traffic accounting from a client attached to this AP.',
        ],
        'links' => [
            ['label' => 'MikroTik RouterOS documentation', 'url' => 'https://help.mikrotik.com/docs/'],
        ],
    ],
    [
        'name' => 'Generic access point',
        'category' => 'Access point',
        'summary' => 'For standalone or controller-managed APs that bridge a guest SSID to an enforcing gateway.',
        'steps' => [
            'Configure the AP in bridge/access-point mode and map the guest SSID to the guest VLAN.',
            'Disable guest-to-LAN access and enable client isolation if required by the venue.',
            'Leave DHCP, captive portal, RADIUS accounting, and subscription enforcement to the gateway/controller that can report trusted sessions.',
            'Ensure all APs use the same guest VLAN and security policy so roaming does not create an alternate path around enforcement.',
            'Test a client on every AP model and confirm the gateway/adapter reports consistent MAC, IP, session, and byte counters.',
        ],
        'links' => [],
    ],
];

function flowfi_render_network_guides(array $guides, string $group): void
{
    foreach ($guides as $index => $guide):
        $id = $group . '-' . ($index + 1);
        ?>
        <details class="guide-item">
            <summary aria-controls="<?= flowfi_h($id) ?>">
                <span class="guide-summary-copy">
                    <span class="guide-category"><?= flowfi_h($guide['category']) ?></span>
                    <span class="guide-name"><?= flowfi_h($guide['name']) ?></span>
                    <span class="guide-summary"><?= flowfi_h($guide['summary']) ?></span>
                </span>
                <span class="guide-toggle" aria-hidden="true"></span>
            </summary>
            <div class="guide-content" id="<?= flowfi_h($id) ?>">
                <ol>
                    <?php foreach ($guide['steps'] as $step): ?>
                        <li><?= flowfi_h($step) ?></li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($guide['links']): ?>
                    <div class="guide-links">
                        <?php foreach ($guide['links'] as $link): ?>
                            <a href="<?= flowfi_h($link['url']) ?>" target="_blank" rel="noopener noreferrer">
                                <?= flowfi_h($link['label']) ?> <span aria-hidden="true">↗</span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </details>
        <?php
    endforeach;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Router and AP setup guide — <?= flowfi_h($hotspotName) ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
    <header class="site-header">
        <nav class="admin-nav page-shell" aria-label="Admin navigation">
            <a class="brand admin-brand" href="/" aria-label="<?= flowfi_h($hotspotName) ?> guest portal">
                <img src="/assets/images/flowfi-mark.svg" width="36" height="36" alt="">
                <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
            </a>
            <div class="admin-nav-actions">
                <a class="admin-back-link" href="/">View guest portal <span aria-hidden="true">↗</span></a>
                <form method="post" action="/admin/logout.php">
                    <input type="hidden" name="csrf_token" value="<?= flowfi_h(flowfi_admin_csrf_token()) ?>">
                    <button class="admin-logout" type="submit">Sign out</button>
                </form>
            </div>
        </nav>
    </header>

    <main class="admin-guide page-shell">
        <section class="admin-intro">
            <span class="section-kicker">NETWORK SETUP</span>
            <h1>One clear step at a time.</h1>
            <p>Choose your router or access point to open its setup checklist. Only the selected guide expands, so the page stays easy to scan.</p>
        </section>

        <aside class="guide-notice" aria-label="Integration status">
            <span class="notice-icon" aria-hidden="true">i</span>
            <p><strong>Adapter required for live enforcement.</strong> These are setup checklists, not direct vendor integrations. FlowFi accepts signed HTTP accounting events; it is not a RADIUS server or router controller. A compatible venue adapter must still report usage and apply queued actions. The project includes the full contract in <code>docs/router-integration.md</code>.</p>
        </aside>

        <section class="guide-section" aria-labelledby="routers-heading" data-guide-group="routers">
            <div class="guide-section-heading">
                <div>
                    <span class="section-kicker">GATEWAYS</span>
                    <h2 id="routers-heading">Routers and gateways</h2>
                </div>
                <span class="guide-count"><?= count($routerGuides) ?> guides</span>
            </div>
            <div class="guide-list">
                <?php flowfi_render_network_guides($routerGuides, 'router-guide'); ?>
            </div>
        </section>

        <section class="guide-section" aria-labelledby="access-points-heading" data-guide-group="access-points">
            <div class="guide-section-heading">
                <div>
                    <span class="section-kicker">WIRELESS COVERAGE</span>
                    <h2 id="access-points-heading">Access points</h2>
                </div>
                <span class="guide-count"><?= count($accessPointGuides) ?> guides</span>
            </div>
            <div class="guide-list">
                <?php flowfi_render_network_guides($accessPointGuides, 'ap-guide'); ?>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="page-shell admin-footer">
            <span><?= flowfi_h($hotspotName) ?> network setup</span>
            <span>Adapter API: POST /api/router-events.php · GET/POST /api/router-actions.php</span>
        </div>
    </footer>
    <script src="/assets/js/admin-guides.js" defer></script>
</body>
</html>
