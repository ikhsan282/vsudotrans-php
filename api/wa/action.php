<?php
/**
 * Aksi Inbox & Kontrol Device WA (`mark_read`, `assign`, `resolve`, `reopen`, `link_passenger`,
 * serta kontrol gateway `session_start`, `session_pairing`, `session_logout`, `session_sync`).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

wa_omni_ensure_schema();
$ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ct, 'application/json')) {
    $data = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $_POST = array_merge($_POST, is_array($data) ? $data : []);
}
verify_csrf();

$action = trim((string) ($_POST['action'] ?? ''));
$uid    = (int) ($_SESSION['user_id'] ?? 0);
$db     = db();

// --- Aksi Kontrol Gateway WA (khusus wa.manage) -------------------------
if (in_array($action, ['session_start', 'session_pairing', 'session_logout', 'session_sync', 'session_set_sound'], true)) {
    if (!can('wa.manage')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Izin wa.manage diperlukan.']);
        exit;
    }

    if ($action === 'session_sync') {
        $allowedSessions = wa_omni_user_sessions($uid, active_company_id(), false);
        $allowedMap      = [];
        foreach ($allowedSessions as $as) {
            $allowedMap[(string) $as['session_key']] = (int) $as['company_id'];
        }
        $gw = wa_omni_gateway_request('GET', '/sessions');
        $filteredData = [];
        if ($gw['ok'] && is_array($gw['data'])) {
            foreach ($gw['data'] as $sKey => $st) {
                if (!isset($allowedMap[$sKey])) {
                    continue;
                }
                $filteredData[$sKey] = $st;
                $ownCid = $allowedMap[$sKey];
                $status = (string) ($st['status'] ?? 'disconnected');
                $qr     = isset($st['qr_code']) ? (string) $st['qr_code'] : null;
                $pair   = isset($st['pairing_code']) ? (string) $st['pairing_code'] : null;
                $phone  = !empty($st['phone_number']) ? wa_omni_jid_to_phone((string) $st['phone_number']) : '';
                $err    = isset($st['last_error']) ? substr((string) $st['last_error'], 0, 500) : null;
                $up = $db->prepare('UPDATE wa_sessions SET status = ?, qr_code = ?, pairing_code = ?, last_error = ?,
                    phone_number = COALESCE(NULLIF(?, \'\'), phone_number), last_seen_at = NOW() WHERE session_key = ? AND company_id = ?');
                $up->bind_param('ssssssi', $status, $qr, $pair, $err, $phone, $sKey, $ownCid);
                $up->execute();
                $up->close();
            }
        }
        echo json_encode([
            'ok'      => $gw['ok'],
            'gateway' => [
                'ok'    => $gw['ok'],
                'data'  => $filteredData,
                'error' => $gw['error'] ?? '',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $sid = (int) ($_POST['session_id'] ?? 0);
    $stS = $db->prepare('SELECT * FROM wa_sessions WHERE id = ? LIMIT 1');
    $stS->bind_param('i', $sid);
    $stS->execute();
    $sess = $stS->get_result()->fetch_assoc();
    $stS->close();
    if (!$sess) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Session WA tidak ditemukan.']);
        exit;
    }
    assert_company_access((int) $sess['company_id']);
    $sKey = (string) $sess['session_key'];

    if ($action === 'session_start') {
        $gw = wa_omni_gateway_request('POST', '/sessions/start', ['session_key' => $sKey], 15);
        if ($gw['ok']) {
            $status = (string) ($gw['data']['status'] ?? 'connecting');
            $qr     = isset($gw['data']['qr_code']) ? (string) $gw['data']['qr_code'] : null;
            $up = $db->prepare('UPDATE wa_sessions SET status = ?, qr_code = ?, last_seen_at = NOW() WHERE id = ?');
            $up->bind_param('ssi', $status, $qr, $sid);
            $up->execute();
            $up->close();
        }
        echo json_encode($gw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action === 'session_pairing') {
        $phone = normalize_phone_62((string) ($_POST['phone_number'] ?? '')) ?? preg_replace('/\D+/', '', (string) ($_POST['phone_number'] ?? ''));
        if ($phone === '' || strlen($phone) < 10) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Nomor HP untuk Pairing Code tidak valid (contoh: 62812...).']);
            exit;
        }
        $gw = wa_omni_gateway_request('POST', '/sessions/pairing-code', ['session_key' => $sKey, 'phone_number' => $phone], 15);
        if ($gw['ok'] && !empty($gw['data']['pairing_code'])) {
            $code = (string) $gw['data']['pairing_code'];
            $up = $db->prepare('UPDATE wa_sessions SET pairing_code = ?, last_seen_at = NOW() WHERE id = ?');
            $up->bind_param('si', $code, $sid);
            $up->execute();
            $up->close();
        }
        echo json_encode($gw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action === 'session_logout') {
        $gw = wa_omni_gateway_request('POST', '/sessions/logout', ['session_key' => $sKey], 12);
        $db->query("UPDATE wa_sessions SET status = 'disconnected', qr_code = NULL, pairing_code = NULL WHERE id = {$sid}");
        echo json_encode(['ok' => true, 'gateway' => $gw]);
        exit;
    }

    if ($action === 'session_set_sound') {
        $sound = trim((string) ($_POST['notif_sound'] ?? 'wa_web'));
        if (!array_key_exists($sound, wa_omni_sound_presets())) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Preset nada notifikasi tidak valid.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $uname = (string) ($_SESSION['username'] ?? 'admin');
        $up = $db->prepare('UPDATE wa_sessions SET notif_sound = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
        $ownCid = (int) $sess['company_id'];
        $up->bind_param('ssii', $sound, $uname, $sid, $ownCid);
        $up->execute();
        $up->close();
        audit('wa.session.sound', "Ubah nada notifikasi perangkat #{$sid} ({$sess['label']}) -> {$sound}");
        echo json_encode(['ok' => true, 'session_id' => $sid, 'notif_sound' => $sound], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

// --- Aksi Percakapan Inbox (butuh wa.reply + akses nomor) -----------------
if (!can('wa.reply')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Izin wa.reply diperlukan.']);
    exit;
}

if ($action === 'start_chat') {
    $sid         = (int) ($_POST['session_id'] ?? 0);
    $phone       = trim((string) ($_POST['phone'] ?? ''));
    $contactName = trim((string) ($_POST['contact_name'] ?? ''));
    $initialBody = (string) ($_POST['body'] ?? '');
    if ($sid <= 0 || $phone === '') {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'Perangkat WA dan nomor HP tujuan wajib diisi.']);
        exit;
    }
    try {
        wa_omni_assert_session_access($sid, true);
    } catch (Throwable $e) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $scRes = wa_omni_start_chat($sid, $phone, $uid, $contactName, $initialBody);
    if (empty($scRes['ok'])) {
        http_response_code(422);
    }
    echo json_encode($scRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$convId = (int) ($_POST['conv_id'] ?? 0);
$stC = $db->prepare('SELECT id, company_id, session_id FROM wa_conversations WHERE id = ? LIMIT 1');
$stC->bind_param('i', $convId);
$stC->execute();
$conv = $stC->get_result()->fetch_assoc();
$stC->close();
if (!$conv) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Percakapan tidak ditemukan.']);
    exit;
}

try {
    // Forward diizinkan membaca dari chat sumber meski akses perangkat sumber read-only; izin kirim dicek ketat di target_conv_id.
    $requireReplyOnSource = ($action !== 'forward_message');
    wa_omni_assert_session_access((int) $conv['session_id'], $requireReplyOnSource);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

if ($action === 'mark_read') {
    $db->query("UPDATE wa_conversations SET unread_count = 0 WHERE id = {$convId}");
    echo json_encode(['ok' => true]);
    exit;
}
if ($action === 'mark_unread') {
    $db->query("UPDATE wa_conversations SET unread_count = GREATEST(unread_count, 1), viewing_user_id = NULL, viewing_at = NULL, modified_date = NOW() WHERE id = {$convId}");
    echo json_encode(['ok' => true, 'unread_count' => 1]);
    exit;
}
if ($action === 'pin') {
    $db->query("UPDATE wa_conversations SET is_pinned = 1, pinned_at = NOW(), modified_date = NOW() WHERE id = {$convId}");
    echo json_encode(['ok' => true, 'is_pinned' => 1]);
    exit;
}
if ($action === 'unpin') {
    $db->query("UPDATE wa_conversations SET is_pinned = 0, pinned_at = NULL, modified_date = NOW() WHERE id = {$convId}");
    echo json_encode(['ok' => true, 'is_pinned' => 0]);
    exit;
}
if ($action === 'resolve') {
    $db->query("UPDATE wa_conversations SET status = 'resolved', unread_count = 0, modified_date = NOW() WHERE id = {$convId}");
    echo json_encode(['ok' => true, 'status' => 'resolved']);
    exit;
}
if ($action === 'reopen') {
    $db->query("UPDATE wa_conversations SET status = 'open', modified_date = NOW() WHERE id = {$convId}");
    echo json_encode(['ok' => true, 'status' => 'open']);
    exit;
}
if ($action === 'assign') {
    $targetUid = (int) ($_POST['user_id'] ?? 0);
    if ($targetUid <= 0) {
        $db->query("UPDATE wa_conversations SET assigned_user_id = NULL, modified_date = NOW() WHERE id = {$convId}");
    } else {
        $compId = (int) $conv['company_id'];
        $allowGlobalSup = is_super_admin() ? 1 : 0;
        $chkU = $db->prepare('SELECT u.id FROM users u
            LEFT JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id = ?
            WHERE u.id = ? AND u.is_active = 1
              AND (u.company_id = ? OR uc.company_id = ? OR (? = 1 AND u.company_id IS NULL))
            LIMIT 1');
        $chkU->bind_param('iiiii', $compId, $targetUid, $compId, $compId, $allowGlobalSup);
        $chkU->execute();
        $foundU = $chkU->get_result()->num_rows > 0;
        $chkU->close();
        if (!$foundU) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'User CS tidak ditemukan atau tidak memiliki akses ke perusahaan ini.']);
            exit;
        }
        $up = $db->prepare('UPDATE wa_conversations SET assigned_user_id = ?, modified_date = NOW() WHERE id = ?');
        $up->bind_param('ii', $targetUid, $convId);
        $up->execute();
        $up->close();
    }
    echo json_encode(['ok' => true]);
    exit;
}
if ($action === 'link_passenger') {
    $paxId = (int) ($_POST['passenger_id'] ?? 0);
    if ($paxId <= 0) {
        $db->query("UPDATE wa_conversations SET passenger_id = NULL, modified_date = NOW() WHERE id = {$convId}");
    } else {
        $compId = (int) $conv['company_id'];
        $chkP = $db->prepare('SELECT id FROM passengers WHERE id = ? AND company_id = ? LIMIT 1');
        $chkP->bind_param('ii', $paxId, $compId);
        $chkP->execute();
        $okP = $chkP->get_result()->num_rows > 0;
        $chkP->close();
        if (!$okP) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Penumpang tidak ditemukan pada perusahaan ini.']);
            exit;
        }
        $up = $db->prepare('UPDATE wa_conversations SET passenger_id = ?, modified_date = NOW() WHERE id = ?');
        $up->bind_param('ii', $paxId, $convId);
        $up->execute();
        $up->close();
    }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'set_tags') {
    $rawTags = is_array($_POST['tags'] ?? null) ? $_POST['tags'] : explode(',', (string) ($_POST['tags'] ?? ''));
    $clean   = [];
    foreach ($rawTags as $t) {
        $t = trim(preg_replace('/[^a-zA-Z0-9 _-]/', '', (string) $t));
        if ($t !== '' && !in_array($t, $clean, true)) {
            $clean[] = mb_substr($t, 0, 32, 'UTF-8');
        }
    }
    $joined = mb_substr(implode(',', array_slice($clean, 0, 8)), 0, 255, 'UTF-8');
    $up = $db->prepare('UPDATE wa_conversations SET tags = ?, modified_date = NOW() WHERE id = ?');
    $up->bind_param('si', $joined, $convId);
    $up->execute();
    $up->close();
    echo json_encode(['ok' => true, 'tags' => $joined]);
    exit;
}

if ($action === 'send_booking_pdf') {
    $btype = (string) ($_POST['booking_type'] ?? 'travel');
    $bid   = (int) ($_POST['booking_id'] ?? 0);
    if ($bid <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'booking_id tidak valid']);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $pdfRes = wa_omni_build_ticket_pdf($btype, $bid, (int) $conv['company_id']);
    if (empty($pdfRes['ok'])) {
        http_response_code(422);
        echo json_encode($pdfRes, JSON_UNESCAPED_UNICODE);
        exit;
    }
    $sendRes = wa_omni_send_message($convId, $uid, (string) $pdfRes['caption'], [
        'media_binary' => $pdfRes['pdf_binary'],
        'media_mime'   => 'application/pdf',
        'media_name'   => $pdfRes['filename'],
    ]);
    if (empty($sendRes['ok'])) {
        http_response_code(422);
    }
    echo json_encode($sendRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'send_booking_qris') {
    $btype = (string) ($_POST['booking_type'] ?? 'travel');
    $bid   = (int) ($_POST['booking_id'] ?? 0);
    if ($bid <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'booking_id tidak valid']);
        exit;
    }
    $actor = (string) ($_SESSION['username'] ?? 'wa-inbox');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $qrisRes = wa_omni_build_qris_payment($btype, $bid, (int) $conv['company_id'], $actor);
    if (empty($qrisRes['ok'])) {
        http_response_code(422);
        echo json_encode($qrisRes, JSON_UNESCAPED_UNICODE);
        exit;
    }
    $sendRes = wa_omni_send_message($convId, $uid, (string) $qrisRes['caption'], [
        'media_binary' => $qrisRes['image_binary'],
        'media_mime'   => $qrisRes['image_mime'],
        'media_name'   => $qrisRes['filename'],
    ]);
    if (empty($sendRes['ok'])) {
        http_response_code(422);
    }
    echo json_encode($sendRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'delete_message') {
    $msgId = (int) ($_POST['message_id'] ?? 0);
    $scope = trim((string) ($_POST['scope'] ?? 'local'));
    if ($msgId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'message_id tidak valid']);
        exit;
    }
    if (!in_array($scope, ['local', 'for_everyone'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'scope tidak valid']);
        exit;
    }
    if ($scope === 'for_everyone' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $delRes = wa_omni_delete_message($convId, $msgId, $uid, $scope);
    if (empty($delRes['ok'])) {
        http_response_code(422);
    }
    echo json_encode($delRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'react_message') {
    $msgId = (int) ($_POST['message_id'] ?? 0);
    $emoji = trim((string) ($_POST['emoji'] ?? ''));
    if ($msgId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'message_id tidak valid']);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $rRes = wa_omni_react_message($convId, $msgId, $uid, $emoji);
    if (empty($rRes['ok'])) {
        http_response_code(422);
    }
    echo json_encode($rRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'forward_message') {
    $msgId        = (int) ($_POST['message_id'] ?? 0);
    $targetConvId = (int) ($_POST['target_conv_id'] ?? 0);
    $notePrefix   = trim((string) ($_POST['note_prefix'] ?? ''));
    if ($msgId <= 0 || $targetConvId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Pesan sumber & percakapan tujuan wajib dipilih.']);
        exit;
    }
    if ($targetConvId === $convId) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'Tidak perlu meneruskan ke percakapan yang sama.']);
        exit;
    }
    $stTgt = $db->prepare('SELECT session_id FROM wa_conversations WHERE id = ? LIMIT 1');
    $stTgt->bind_param('i', $targetConvId);
    $stTgt->execute();
    $tgtSid = (int) ($stTgt->get_result()->fetch_column() ?: 0);
    $stTgt->close();
    if ($tgtSid <= 0) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Percakapan tujuan tidak ditemukan.']);
        exit;
    }
    try {
        wa_omni_assert_session_access($tgtSid, true);
    } catch (Throwable $e) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Anda tidak punya akses kirim pada perangkat tujuan.']);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $fRes = wa_omni_forward_message($convId, $msgId, $targetConvId, $uid, $notePrefix);
    if (empty($fRes['ok'])) {
        http_response_code(422);
    }
    echo json_encode($fRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Aksi tidak dikenal.']);
