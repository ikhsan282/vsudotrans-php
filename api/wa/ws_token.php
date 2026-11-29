<?php
/**
 * Fase 2: Terbitkan token HMAC jangka pendek (5 menit) untuk WebSocket push realtime (`/ws`).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

wa_omni_ensure_schema();
$wsUrl = defined('WA_GATEWAY_WS_URL') ? trim((string) WA_GATEWAY_WS_URL) : '';
if ($wsUrl === '') {
    echo json_encode(['ok' => true, 'enabled' => false]);
    exit;
}

$uid      = (int) ($_SESSION['user_id'] ?? 0);
$cid      = active_company_id();
$sessions = wa_omni_user_sessions($uid, $cid, true);
$keys     = array_values(array_unique(array_filter(array_map(static fn($s) => (string) $s['session_key'], $sessions))));
if (!$keys) {
    echo json_encode(['ok' => true, 'enabled' => false]);
    exit;
}
$tok      = wa_omni_ws_token($uid, $cid, $keys);

echo json_encode([
    'ok'         => true,
    'enabled'    => true,
    'ws_url'     => $wsUrl,
    'token'      => $tok['token'],
    'expires_at' => $tok['expires_at'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
