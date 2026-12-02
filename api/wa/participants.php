<?php
/**
 * Ambil daftar anggota grup WA (atau kosong jika chat 1-on-1) untuk fitur @mention di Inbox WhatsApp.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

wa_omni_ensure_schema();
$convId       = (int) ($_GET['conv_id'] ?? 0);
$forceRefresh = ((string) ($_GET['refresh'] ?? '0')) === '1';

if ($convId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'conv_id tidak valid']);
    exit;
}

$st = db()->prepare('SELECT session_id FROM wa_conversations WHERE id = ? LIMIT 1');
$st->bind_param('i', $convId);
$st->execute();
$sid = (int) ($st->get_result()->fetch_column() ?: 0);
$st->close();

if ($sid <= 0) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Percakapan tidak ditemukan']);
    exit;
}

try {
    wa_omni_assert_session_access($sid, false);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

// Tutup lock session PHP sebelum memanggil wa-gateway HTTP
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$res = wa_omni_group_participants($convId, $forceRefresh);
echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
