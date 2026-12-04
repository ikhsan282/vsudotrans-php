<?php
/**
 * Kirim pesan teks, lampiran gambar/dokumen, atau Catatan Internal dari Inbox Omnichannel WA.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.reply');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

wa_omni_ensure_schema();
$uid = (int) ($_SESSION['user_id'] ?? 0);

// Terima JSON atau multipart/form-data
$ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ct, 'application/json')) {
    $data = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $_POST = array_merge($_POST, is_array($data) ? $data : []);
}
verify_csrf();

$convId = (int) ($_POST['conv_id'] ?? 0);
$body   = (string) ($_POST['body'] ?? '');
$isNote      = !empty($_POST['is_note']) && (string) $_POST['is_note'] !== '0';
$quoted      = trim((string) ($_POST['quoted_wa_msg_id'] ?? ''));
$mentionsRaw = $_POST['mentions'] ?? null;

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
    wa_omni_assert_session_access($sid, true);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

$opts = [
    'is_note'          => $isNote,
    'quoted_wa_msg_id' => $quoted !== '' ? $quoted : null,
    'mentions'         => $isNote ? [] : wa_omni_sanitize_mentions($mentionsRaw),
    'followup_id'      => (int) ($_POST['followup_id'] ?? 0),
];

if (!$isNote && !empty($_FILES['media']) && (int) ($_FILES['media']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
    $tmp  = (string) $_FILES['media']['tmp_name'];
    $size = (int) $_FILES['media']['size'];
    if ($size <= 0 || $size > 15 * 1024 * 1024) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Ukuran lampiran maksimal 15 MB.']);
        exit;
    }
    $bin  = (string) file_get_contents($tmp);
    $mime = mime_content_type($tmp) ?: (string) ($_FILES['media']['type'] ?? 'application/octet-stream');
    $opts['media_binary'] = $bin;
    $opts['media_mime']   = $mime;
    $opts['media_name']   = (string) ($_FILES['media']['name'] ?? 'lampiran');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $res = wa_omni_send_message($convId, $uid, $body, $opts);
    if (empty($res['ok'])) {
        http_response_code(422);
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('[api/wa/send] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'Gagal memproses pengiriman pesan: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
