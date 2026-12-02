<?php
/**
 * Pencarian pesan di dalam satu percakapan / grup WA (Search in Chat).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

wa_omni_ensure_schema();
$convId = (int) ($_GET['conv_id'] ?? 0);
$q      = trim((string) ($_GET['q'] ?? ''));

if ($convId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'conv_id tidak valid']);
    exit;
}

$db = db();
$stC = $db->prepare('SELECT session_id FROM wa_conversations WHERE id = ? LIMIT 1');
$stC->bind_param('i', $convId);
$stC->execute();
$sid = (int) ($stC->get_result()->fetch_column() ?: 0);
$stC->close();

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

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (mb_strlen($q, 'UTF-8') < 2) {
    echo json_encode(['ok' => true, 'matches' => []]);
    exit;
}

$escaped = addcslashes($q, '%_\\');
$like    = '%' . $escaped . '%';
$stM = $db->prepare("SELECT id, wa_message_id, direction, msg_type, sender_name, participant_name, body, media_name, wa_timestamp
    FROM wa_messages
    WHERE conversation_id = ?
      AND msg_type <> 'deleted'
      AND (body LIKE ? OR media_name LIKE ?)
    ORDER BY wa_timestamp DESC, id DESC
    LIMIT 40");
$stM->bind_param('iss', $convId, $like, $like);
$stM->execute();
$rows = $stM->get_result()->fetch_all(MYSQLI_ASSOC);
$stM->close();

$matches = [];
foreach ($rows as $r) {
    $bodyTxt = trim((string) ($r['body'] ?? ''));
    if ($bodyTxt === '' && !empty($r['media_name'])) {
        $bodyTxt = '[' . ($r['msg_type'] ?? 'media') . '] ' . $r['media_name'];
    }
    $matches[] = [
        'id'            => (int) $r['id'],
        'wa_message_id' => $r['wa_message_id'] !== null ? (string) $r['wa_message_id'] : '',
        'direction'     => (string) $r['direction'],
        'msg_type'      => (string) $r['msg_type'],
        'author'        => ($r['direction'] === 'out')
            ? ($r['sender_name'] ?: 'CS')
            : ($r['participant_name'] ?: 'Pelanggan'),
        'snippet'       => mb_substr(preg_replace('/\s+/', ' ', $bodyTxt) ?? $bodyTxt, 0, 140, 'UTF-8'),
        'wa_timestamp'  => (string) $r['wa_timestamp'],
    ];
}

echo json_encode(['ok' => true, 'matches' => $matches], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
