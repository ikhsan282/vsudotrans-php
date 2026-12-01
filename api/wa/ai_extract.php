<?php
/**
 * Fase 2: Ekstrak ringkasan 15 pesan terakhir chat WA menjadi teks input AI Isi Cepat (`booking_ai_parse`).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

wa_omni_ensure_schema();
$convId = (int) ($_GET['conv_id'] ?? 0);
if ($convId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'conv_id wajib diisi']);
    exit;
}

$db = db();
$st = $db->prepare('SELECT id, session_id, is_group, phone, contact_name FROM wa_conversations WHERE id = ? LIMIT 1');
$st->bind_param('i', $convId);
$st->execute();
$conv = $st->get_result()->fetch_assoc();
$st->close();
if (!$conv) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Percakapan tidak ditemukan']);
    exit;
}

try {
    wa_omni_assert_session_access((int) $conv['session_id'], false);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

$stM = $db->prepare("SELECT direction, body, msg_type, participant_name
    FROM wa_messages
    WHERE conversation_id = ? AND msg_type <> 'note' AND body IS NOT NULL AND body <> ''
    ORDER BY id DESC LIMIT 12");
$stM->bind_param('i', $convId);
$stM->execute();
$rows = array_reverse($stM->get_result()->fetch_all(MYSQLI_ASSOC));
$stM->close();

$parts = [];
if (empty($conv['is_group'])) {
    $cname = trim((string) ($conv['contact_name'] ?? ''));
    $phone = trim((string) ($conv['phone'] ?? ''));
    if ($cname !== '' && $cname !== $phone) {
        $parts[] = 'Pelanggan: ' . $cname . ($phone !== '' ? ' ' . $phone : '');
    } elseif ($phone !== '') {
        $parts[] = 'HP: ' . $phone;
    }
}
foreach ($rows as $r) {
    if (($r['direction'] ?? '') === 'in') {
        $parts[] = trim((string) preg_replace('/[^\S\r\n]+/', ' ', (string) $r['body']));
    }
}
if (count($parts) <= 1) {
    // Jika semua pesan dari agent/bot atau kosong, sertakan ringkasannya
    foreach ($rows as $r) {
        $parts[] = trim((string) preg_replace('/[^\S\r\n]+/', ' ', (string) $r['body']));
    }
}

$text = mb_substr(implode("\n", array_filter($parts)), 0, 1450, 'UTF-8');
echo json_encode(['ok' => true, 'text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
