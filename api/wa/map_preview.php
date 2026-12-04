<?php
/**
 * Proxy aman + cache untuk Preview Peta Mini & Alamat Ringkas Google Maps di Inbox WA.
 * Menghindari CORS / CSP block karena tile dan reverse geocode di-cache di server ERP.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_map_preview.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$cacheDir = dirname(__DIR__, 2) . '/storage/cache/wa_map_preview';
wa_map_ensure_cache_dir($cacheDir);

$mode = trim((string) ($_GET['mode'] ?? 'meta'));

if ($mode === 'img') {
    $latRaw = $_GET['lat'] ?? '';
    $lngRaw = $_GET['lng'] ?? '';
    $zoom   = (int) ($_GET['z'] ?? 15);
    if (!is_numeric($latRaw) || !is_numeric($lngRaw)) {
        http_response_code(400);
        exit;
    }
    $lat = (float) $latRaw;
    $lng = (float) $lngRaw;
    $png = wa_map_render_preview_png($lat, $lng, $zoom, $cacheDir);
    if ($png === null) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/png');
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    echo $png;
    exit;
}

header('Content-Type: application/json; charset=utf-8');
$url = trim((string) ($_GET['url'] ?? ''));
if (!wa_map_is_allowed_url($url)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'URL lokasi bukan tautan Google Maps yang valid.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$res = wa_map_resolve_preview($url, $cacheDir, APP_URL . '/api/wa/map_preview.php');
if (empty($res['ok'])) {
    http_response_code(422);
    header('Cache-Control: no-store');
} else {
    header('Cache-Control: private, max-age=3600');
}
echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
