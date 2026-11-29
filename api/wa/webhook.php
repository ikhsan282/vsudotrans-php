<?php
/**
 * Webhook penerima event dari service Node.js wa-gateway (`connection`, `message`, `ack`, `group_subject`).
 * Diautentikasi via HMAC-SHA256 (`X-Wa-Timestamp` + `X-Wa-Signature`).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$raw = (string) file_get_contents('php://input');
if (strlen($raw) > 26 * 1024 * 1024) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Payload too large']);
    exit;
}

$hdrs = function_exists('getallheaders') ? (array) getallheaders() : [];
$mergedHdrs = array_merge($_SERVER, $hdrs);
if (!wa_omni_verify_sig($mergedHdrs, $raw)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Invalid HMAC signature']);
    exit;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
    exit;
}

$res = wa_omni_ingest_webhook($payload);
if (empty($res['ok'])) {
    http_response_code(400);
}
echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
