<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';
flowfi_require_installed();

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$base = rtrim((string)flowfi_env('APP_BASE_URL', ''), '/');
if ($base === '') {
    $scheme = flowfi_request_is_https() ? 'https' : 'http';
    $base = $scheme . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
}
$pages = [
    ['loc' => '/', 'changefreq' => 'daily', 'priority' => '1.0'],
    ['loc' => '/about.php', 'changefreq' => 'monthly', 'priority' => '0.7'],
    ['loc' => '/contact.php', 'changefreq' => 'monthly', 'priority' => '0.5'],
    ['loc' => '/terms.php', 'changefreq' => 'yearly', 'priority' => '0.3'],
    ['loc' => '/privacy.php', 'changefreq' => 'yearly', 'priority' => '0.3'],
];
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($pages as $page) {
    echo '  <url>' . "\n";
    echo '    <loc>' . htmlspecialchars($base . $page['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>' . "\n";
    echo '    <lastmod>' . gmdate('Y-m-d') . '</lastmod>' . "\n";
    echo '    <changefreq>' . $page['changefreq'] . '</changefreq>' . "\n";
    echo '    <priority>' . $page['priority'] . '</priority>' . "\n";
    echo '  </url>' . "\n";
}
echo '</urlset>' . "\n";
