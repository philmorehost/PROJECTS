<?php
include_once(__DIR__ . "/../../func/bc-connect.php");

$id_param = trim((string)($_GET['id'] ?? ''));
$cacheDir = __DIR__ . "/../../asset/gift-card/";
$data = null;
$localFile = '';

if ($id_param !== '' && ctype_digit($id_param)) {
    $productId = (int)$id_param;
    $localFile = $cacheDir . $productId . ".png";

    if ($productId > 0 && is_file($localFile)) {
        header('Content-Type: image/png');
        header('Cache-Control: public, max-age=604800, immutable');
        readfile($localFile);
        exit;
    }

    if ($productId > 0 && ($connection_server instanceof mysqli)) {
        $q = mysqli_query($connection_server, "SELECT logo_url FROM sas_vendor_giftcard_products WHERE reloadly_product_id = '$productId' LIMIT 1");
        $data = $q ? mysqli_fetch_assoc($q) : null;

        if (!$data || empty($data['logo_url'])) {
            $q = mysqli_query($connection_server, "SELECT logo_url FROM sas_global_giftcard_products WHERE reloadly_product_id = '$productId' LIMIT 1");
            $data = $q ? mysqli_fetch_assoc($q) : null;
        }
    }
} elseif ($id_param !== '') {
    $safeSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower($id_param));
    $localFile = $safeSlug !== '' ? ($cacheDir . $safeSlug . ".png") : '';

    if ($localFile !== '' && is_file($localFile)) {
        header('Content-Type: image/png');
        header('Cache-Control: public, max-age=604800, immutable');
        readfile($localFile);
        exit;
    }

    if ($connection_server instanceof mysqli) {
        $name = mysqli_real_escape_string($connection_server, $id_param);
        $q = mysqli_query($connection_server, "SELECT logo_url FROM sas_global_giftcard_products WHERE product_name LIKE '%$name%' LIMIT 1");
        $data = $q ? mysqli_fetch_assoc($q) : null;
    }
}

$logoUrl = trim((string)($data['logo_url'] ?? ''));
if ($logoUrl !== '' && preg_match('#^https?://#i', $logoUrl)) {
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 3,
            'follow_location' => 1,
            'header' => "User-Agent: Mozilla/5.0\r\n"
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true
        ]
    ]);
    $imgData = @file_get_contents($logoUrl, false, $ctx);
    if ($imgData !== false && $imgData !== '' && $localFile !== '') {
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0775, true);
        @file_put_contents($localFile, $imgData);

        header('Content-Type: image/png');
        header('Cache-Control: public, max-age=604800, immutable');
        echo $imgData;
        exit;
    }
}

if (is_file(__DIR__ . "/../../asset/dash_unknown.jpg")) {
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=3600');
    readfile(__DIR__ . "/../../asset/dash_unknown.jpg");
} else {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=3600');
    $im = imagecreatetruecolor(100, 100);
    $bg = imagecolorallocate($im, 240, 240, 240);
    imagefill($im, 0, 0, $bg);
    $text_color = imagecolorallocate($im, 100, 100, 100);
    imagestring($im, 2, 20, 40, 'GIFT CARD', $text_color);
    imagepng($im);
    imagedestroy($im);
}
?>
