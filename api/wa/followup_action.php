<?php
/**
 * Endpoint aksi Antrean Follow-Up WA (`open_chat`, `snooze`, `dismiss`, `reopen`).
 * Semua aksi mengubah status antrean atau membuka percakapan 1-on-1 dengan draft siap edit (tidak pernah mengirim pesan otomatis).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.reply');
require_once __DIR__ . '/../../includes/wa_followup_service.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

wa_omni_ensure_schema();
wa_followup_ensure_schema();

$ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ct, 'application/json')) {
    $data = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $_POST = array_merge($_POST, is_array($data) ? $data : []);
}
verify_csrf();

$action      = trim((string) ($_POST['action'] ?? ''));
$cid         = (int) ($_POST['company_id'] ?? 0);
$bookingType = trim((string) ($_POST['booking_type'] ?? ''));
$bookingId   = (int) ($_POST['booking_id'] ?? 0);
$category    = trim((string) ($_POST['category'] ?? 'cancelled'));
$uid         = (int) ($_SESSION['user_id'] ?? 0);

if ($cid <= 0 || !in_array($bookingType, ['rental', 'travel', 'tour'], true) || $bookingId <= 0) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Parameter booking tidak valid.']);
    exit;
}
if (!in_array($category, ['unpaid_dp', 'cancelled', 'h1_confirm'], true)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Kategori follow-up tidak valid.']);
    exit;
}

try {
    assert_company_access($cid);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

$db = db();

if ($action === 'open_chat') {
    $summary = wa_followup_fetch_booking_summary($cid, $bookingType, $bookingId);
    if (!$summary) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Data pemesanan tidak ditemukan.']);
        exit;
    }
    $phone62 = (string) ($summary['phone_62'] ?? '');
    if ($phone62 === '' || strlen($phone62) < 9) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'Nomor WhatsApp pelanggan belum diisi atau tidak valid.']);
        exit;
    }

    $requestedSid = (int) ($_POST['session_id'] ?? 0);
    $sessions = wa_omni_user_sessions($uid, $cid, true);
    $writable = array_values(array_filter($sessions, static fn ($s) => (int) ($s['access_can_reply'] ?? 0) === 1));
    if (!$writable) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Akun Anda belum memiliki akses balas pada perangkat WhatsApp aktif perusahaan ini.']);
        exit;
    }

    $chosen = null;
    if ($requestedSid > 0) {
        foreach ($writable as $ws) {
            if ((int) $ws['id'] === $requestedSid) {
                $chosen = $ws;
                break;
            }
        }
    }
    if ($chosen === null) {
        // Prioritaskan perangkat CS yang connected, lalu connected apapun, lalu pertama
        usort($writable, static function ($a, $b) {
            $aConn = (($a['status'] ?? '') === 'connected') ? 0 : 1;
            $bConn = (($b['status'] ?? '') === 'connected') ? 0 : 1;
            if ($aConn !== $bConn) return $aConn <=> $bConn;
            $aCs = (($a['session_type'] ?? '') !== 'bot_hermes') ? 0 : 1;
            $bCs = (($b['session_type'] ?? '') !== 'bot_hermes') ? 0 : 1;
            return $aCs <=> $bCs ?: ((int) $a['id'] <=> (int) $b['id']);
        });
        $chosen = $writable[0];
    }

    $chosenSid = (int) $chosen['id'];
    try {
        wa_omni_assert_session_access($chosenSid, true);
    } catch (Throwable $e) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        exit;
    }

    // Pastikan baris follow-up ada tanpa mereset status jika sudah pernah ada
    $stEx = $db->prepare('SELECT id FROM wa_followups WHERE company_id = ? AND booking_type = ? AND booking_id = ? AND category = ? LIMIT 1');
    $stEx->bind_param('isis', $cid, $bookingType, $bookingId, $category);
    $stEx->execute();
    $followupId = (int) ($stEx->get_result()->fetch_column() ?: 0);
    $stEx->close();
    if ($followupId <= 0) {
        $followupId = wa_followup_upsert_row($cid, $bookingType, $bookingId, $category, 'pending', date('Y-m-d H:i:s'));
    }

    $stComp = $db->prepare('SELECT name FROM companies WHERE id = ? LIMIT 1');
    $stComp->bind_param('i', $cid);
    $stComp->execute();
    $compName = trim((string) ($stComp->get_result()->fetch_column() ?: '')) ?: APP_NAME;
    $stComp->close();

    $draft = wa_followup_build_draft($summary, $category, $compName);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $scRes = wa_omni_start_chat($chosenSid, $phone62, $uid, (string) ($summary['passenger_name'] ?? ''), '');
    if (empty($scRes['ok']) || empty($scRes['conv_id'])) {
        http_response_code(422);
        echo json_encode([
            'ok'    => false,
            'error' => (string) ($scRes['error'] ?? 'Gagal membuka percakapan WhatsApp.'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    echo json_encode([
        'ok'            => true,
        'conv_id'       => (int) $scRes['conv_id'],
        'followup_id'   => $followupId,
        'draft'         => $draft,
        'session_id'    => $chosenSid,
        'session_label' => (string) ($chosen['label'] ?? ''),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'snooze') {
    $days  = (int) ($_POST['days'] ?? 3);
    $until = trim((string) ($_POST['until'] ?? ''));
    $note  = isset($_POST['note']) ? trim((string) $_POST['note']) : null;
    if ($until !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
        $nextAt = $until . ' 09:00:00';
    } else {
        $days = max(1, min(60, $days));
        $nextAt = date('Y-m-d 09:00:00', strtotime("+{$days} days"));
    }
    $id = wa_followup_upsert_row($cid, $bookingType, $bookingId, $category, 'snoozed', $nextAt, $note);
    echo json_encode(['ok' => true, 'followup_id' => $id, 'status' => 'snoozed', 'next_followup_at' => $nextAt]);
    exit;
}

if ($action === 'dismiss') {
    $note = isset($_POST['note']) ? trim((string) $_POST['note']) : null;
    $id   = wa_followup_upsert_row($cid, $bookingType, $bookingId, $category, 'dismissed', null, $note);
    echo json_encode(['ok' => true, 'followup_id' => $id, 'status' => 'dismissed']);
    exit;
}

if ($action === 'reopen') {
    $now = date('Y-m-d H:i:s');
    $id  = wa_followup_upsert_row($cid, $bookingType, $bookingId, $category, 'pending', $now);
    echo json_encode(['ok' => true, 'followup_id' => $id, 'status' => 'pending', 'next_followup_at' => $now]);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Aksi tidak dikenal.']);
