<?php
/**
 * Jembatan Studio Konten <-> WhatsApp Omnichannel:
 * - GET ?action=targets : ambil daftar nomor WA (sessions) & 30 chat/grup terbaru perusahaan.
 * - POST                : kirim gambar hasil Canvas + caption langsung via `wa_omni_send_message` / `wa_omni_send_by_phone`.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/wa_omni.php';
require_login();

header('Content-Type: application/json; charset=UTF-8');

$reqCid = (int) ($_REQUEST['company_id'] ?? 0);
if (is_super_admin() && $reqCid > 0) {
    $cid = $reqCid;
} else {
    $cid = (int) (active_company_id() ?? 0);
}
if ($cid <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Perusahaan aktif belum dipilih.']);
    exit;
}
assert_company_access($cid);
wa_omni_ensure_schema();

$db     = db();
$userId = (int) ($_SESSION['user_id'] ?? 0);

// Daftar session WA aktif milik user untuk perusahaan ini (hanya yang berhak balas)
$allSessions = wa_omni_user_sessions($userId, $cid, true);
$replySessions = array_values(array_filter(
    $allSessions,
    static fn(array $s): bool => (int) ($s['access_can_reply'] ?? 0) === 1
));
$sessById = [];
$sessByKey = [];
foreach ($replySessions as $s) {
    $sessById[(int) $s['id']] = $s;
    $sessByKey[(string) $s['session_key']] = $s;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $sessionsOut = [];
    foreach ($replySessions as $s) {
        $sessionsOut[] = [
            'id'           => (int) $s['id'],
            'session_key'  => (string) $s['session_key'],
            'label'        => (string) $s['label'],
            'phone_number' => (string) ($s['phone_number'] ?? ''),
            'status'       => (string) ($s['status'] ?? 'disconnected'),
        ];
    }

    $convsOut = [];
    if (!empty($sessById)) {
        $sidList = implode(',', array_map('intval', array_keys($sessById)));
        $sql = "SELECT id, session_id, contact_name, phone, is_group, remote_jid, last_message_at
                  FROM wa_conversations
                 WHERE company_id = ?
                   AND session_id IN ({$sidList})
                 ORDER BY COALESCE(last_message_at, created_date) DESC, id DESC
                 LIMIT 30";
        $st = $db->prepare($sql);
        $st->bind_param('i', $cid);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        foreach ($rows as $r) {
            $sid = (int) $r['session_id'];
            $convsOut[] = [
                'id'           => (int) $r['id'],
                'session_id'   => $sid,
                'session_label'=> (string) ($sessById[$sid]['label'] ?? ''),
                'contact_name' => (string) ($r['contact_name'] ?: $r['phone'] ?: $r['remote_jid']),
                'phone'        => (string) ($r['phone'] ?? ''),
                'is_group'     => (int) ($r['is_group'] ?? 0),
                'last_at'      => (string) ($r['last_message_at'] ?? ''),
            ];
        }
    }

    echo json_encode([
        'ok'            => true,
        'company_id'    => $cid,
        'can_reply'     => !empty($sessionsOut),
        'sessions'      => $sessionsOut,
        'conversations' => $convsOut,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method tidak diizinkan.']);
    exit;
}

verify_csrf();

if (empty($replySessions)) {
    http_response_code(403);
    echo json_encode([
        'ok'    => false,
        'error' => 'Akun Anda belum memiliki akses balas pada perangkat WhatsApp Omnichannel perusahaan ini.',
    ]);
    exit;
}

$targetMode = trim((string) ($_POST['target_mode'] ?? 'conversation'));
$caption    = mb_substr(trim((string) ($_POST['caption'] ?? '')), 0, 3500, 'UTF-8');
$imgDataUri = trim((string) ($_POST['image_base64'] ?? ''));
$filename   = preg_replace('/[^a-zA-Z0-9._-]+/', '-', trim((string) ($_POST['filename'] ?? 'konten.jpg')));
if ($filename === '' || $filename === '-' || $filename === '.') {
    $filename = 'studio-konten.jpg';
}

if (!preg_match('#^data:(image/(?:jpeg|jpg|png|webp));base64,(.+)$#si', $imgDataUri, $m)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Format gambar canvas tidak valid.']);
    exit;
}
$mime = strtolower($m[1]) === 'image/jpg' ? 'image/jpeg' : strtolower($m[1]);
$bin  = base64_decode($m[2], true);
if ($bin === false || $bin === '' || strlen($bin) > 5 * 1024 * 1024) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Ukuran gambar kosong atau melebihi batas 5 MB.']);
    exit;
}

if ($targetMode === 'conversation') {
    $convId = (int) ($_POST['conversation_id'] ?? 0);
    if ($convId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Pilih chat atau grup tujuan terlebih dahulu.']);
        exit;
    }
    $stC = $db->prepare('SELECT id, company_id, session_id FROM wa_conversations WHERE id = ? AND company_id = ? LIMIT 1');
    $stC->bind_param('ii', $convId, $cid);
    $stC->execute();
    $convRow = $stC->get_result()->fetch_assoc();
    $stC->close();
    if (!$convRow) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Percakapan WhatsApp tidak ditemukan.']);
        exit;
    }
    $sid = (int) $convRow['session_id'];
    if (!isset($sessById[$sid])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Anda tidak memiliki izin balas untuk perangkat WA percakapan ini.']);
        exit;
    }

    $res = wa_omni_send_message($convId, $userId, $caption, [
        'media_binary' => $bin,
        'media_mime'   => $mime,
        'media_name'   => $filename,
        'sender_type'  => 'agent',
    ]);
} elseif ($targetMode === 'phone') {
    $phone      = trim((string) ($_POST['phone'] ?? ''));
    $sessionKey = trim((string) ($_POST['session_key'] ?? ''));
    if ($phone === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Nomor WhatsApp tujuan wajib diisi.']);
        exit;
    }
    if ($sessionKey !== '') {
        if (!isset($sessByKey[$sessionKey])) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Perangkat WhatsApp yang dipilih tidak tersedia untuk akun Anda.']);
            exit;
        }
    } else {
        $sessionKey = (string) ($replySessions[0]['session_key'] ?? '');
    }

    $res = wa_omni_send_by_phone($cid, $phone, $caption, $sessionKey, [
        'media_binary' => $bin,
        'media_mime'   => $mime,
        'media_name'   => $filename,
        'sender_type'  => 'agent',
    ]);
} else {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Mode tujuan WhatsApp tidak dikenali.']);
    exit;
}

if (empty($res['ok'])) {
    http_response_code(422);
    echo json_encode([
        'ok'    => false,
        'error' => (string) ($res['error'] ?? 'Gagal mengirim pesan WhatsApp.'),
    ]);
    exit;
}

echo json_encode([
    'ok'         => true,
    'message_id' => $res['message_id'] ?? null,
]);
