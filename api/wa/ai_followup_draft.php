<?php
/**
 * Generator Draft Follow-Up 1-on-1 Personal berbasis konteks chat terakhir + histori booking VSudoTrans.
 * Mengembalikan JSON {ok, source: 'ai'|'fallback', draft, elapsed_ms}.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.reply');
require_once __DIR__ . '/../../includes/wa_followup_service.php';
require_once __DIR__ . '/../../includes/ai.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$t0 = microtime(true);
wa_omni_ensure_schema();
wa_followup_ensure_schema();

$ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ct, 'application/json')) {
    $data = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $_POST = array_merge($_POST, is_array($data) ? $data : []);
}
verify_csrf();

$convId = (int) ($_POST['conv_id'] ?? 0);
if ($convId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'conv_id wajib diisi.']);
    exit;
}

$db = db();
$stC = $db->prepare('SELECT wc.*, c.name AS company_name
    FROM wa_conversations wc
    LEFT JOIN companies c ON c.id = wc.company_id
    WHERE wc.id = ? LIMIT 1');
$stC->bind_param('i', $convId);
$stC->execute();
$conv = $stC->get_result()->fetch_assoc();
$stC->close();

if (!$conv) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Percakapan tidak ditemukan.']);
    exit;
}
if ((int) ($conv['is_group'] ?? 0) === 1) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Draft Follow-Up AI hanya untuk chat 1-on-1 pelanggan.']);
    exit;
}

try {
    wa_omni_assert_session_access((int) $conv['session_id'], true);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

$compId   = (int) ($conv['company_id'] ?? 0);
$compName = trim((string) ($conv['company_name'] ?? '')) ?: APP_NAME;

$stM = $db->prepare("SELECT direction, sender_type, body, msg_type, wa_timestamp
    FROM wa_messages
    WHERE conversation_id = ?
      AND msg_type <> 'deleted'
      AND NOT (msg_type = 'note' AND (body LIKE '[Ringkasan AI]%' OR body LIKE '[Form Ringkasan AI]%'))
    ORDER BY id DESC
    LIMIT 15");
$stM->bind_param('i', $convId);
$stM->execute();
$rows = array_reverse($stM->get_result()->fetch_all(MYSQLI_ASSOC));
$stM->close();

$crm = wa_omni_crm_context($convId, $compId);

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$bookings = is_array($crm['bookings'] ?? null) ? $crm['bookings'] : [];
$paxInfo  = is_array($crm['passenger'] ?? null) ? $crm['passenger'] : null;

$rawName  = trim((string) ($paxInfo['name'] ?? ($conv['contact_name'] ?? '')));
$phoneStr = trim((string) ($conv['phone'] ?? ''));
$custName = ($rawName !== '' && $rawName !== $phoneStr && !preg_match('/^\+?\d{8,}$/', $rawName)) ? $rawName : '';
$firstName = $custName !== '' ? (preg_split('/\s+/', $custName)[0] ?? $custName) : '';
$sapaan = $firstName !== '' ? ('Kak ' . $firstName) : 'Kak';

// Susun fallback deterministik dari booking terakhir atau chat terakhir
$fallbackDraft = "Halo {$sapaan}, selamat siang/sore dari {$compName} 😊\n"
    . "Izin follow up rencana perjalanannya kemarin, apakah sudah ada jadwal terbaru yang bisa kami bantu cek unit atau seat-nya? Silakan kabari ya Kak 🙏";

$bookingCtxLines = [];
$topSummary = null;
$topCat = 'cancelled';
foreach (array_slice($bookings, 0, 3) as $idx => $bk) {
    $bt  = (string) ($bk['btype'] ?? 'travel');
    $bid = (int) ($bk['id'] ?? 0);
    $stB = (string) ($bk['current_status'] ?? 'draft');
    $tp  = (float) ($bk['total_price'] ?? 0);
    $py  = (float) ($bk['total_payment'] ?? 0);
    $dt  = (string) ($bk['date'] ?? '');
    $rute = trim((string) ($bk['asal'] ?? '')) !== '' && trim((string) ($bk['tujuan'] ?? '')) !== ''
        ? (trim((string) $bk['asal']) . ' - ' . trim((string) $bk['tujuan']))
        : trim((string) ($bk['tujuan'] ?? $bk['city_from'] ?? ''));
    $bookingCtxLines[] = sprintf(
        '%s #%s | Status: %s | Rute/Paket: %s | Tgl: %s | Harga: %s | Dibayar: %s',
        strtoupper($bt),
        (string) ($bk['document_number'] ?? $bid),
        $stB,
        $rute !== '' ? $rute : '-',
        $dt !== '' ? $dt : '-',
        rupiah($tp),
        rupiah($py)
    );
    if ($idx === 0) {
        $topSummary = wa_followup_fetch_booking_summary($compId, $bt, $bid);
        if ($stB === 'cancelled') {
            $topCat = 'cancelled';
        } elseif ($dt === date('Y-m-d', strtotime('+1 day'))) {
            $topCat = 'h1_confirm';
        } elseif ($py <= 0.001 && $tp > 0) {
            $topCat = 'unpaid_dp';
        }
    }
}

if ($topSummary) {
    $fallbackDraft = wa_followup_build_draft($topSummary, $topCat, $compName);
}

// Bangun transkrip singkat
$chatLines = [];
foreach ($rows as $r) {
    $txt = trim((string) ($r['body'] ?? ''));
    if ($txt === '' && !empty($r['msg_type']) && $r['msg_type'] !== 'text') {
        $txt = '[' . $r['msg_type'] . ']';
    }
    if ($txt === '') continue;
    if (($r['msg_type'] ?? '') === 'note') {
        $role = 'CATATAN_INTERNAL_CS';
    } elseif (($r['direction'] ?? '') === 'in') {
        $role = 'PELANGGAN';
    } else {
        $role = 'ADMIN';
    }
    $chatLines[] = "[{$role}] " . mb_substr(preg_replace('/\s+/', ' ', $txt), 0, 260, 'UTF-8');
}

if (!ai_has_configured_provider('fast_json') || (!$chatLines && !$bookingCtxLines)) {
    echo json_encode([
        'ok'         => true,
        'source'     => 'fallback',
        'draft'      => $fallbackDraft,
        'elapsed_ms' => (int) round((microtime(true) - $t0) * 1000),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$sysPrompt = "Kamu adalah asisten penulis balasan WhatsApp CS untuk perusahaan transportasi/wisata '{$compName}'.\n"
    . "Tugas: tulis SATU draft pesan follow-up 1-on-1 personal dalam Bahasa Indonesia yang ramah, natural, singkat (2-4 kalimat), tidak terdengar seperti template robot atau pesan broadcast massal.\n"
    . "Aturan ketat:\n"
    . "1. Nyambung langsung dengan obrolan terakhir & status pemesanan (jika cancel tanpa DP: tawarkan cek ulang jadwal/opsi hemat; jika cancel sudah DP: tawarkan geser tanggal/simpan deposit; jika belum DP: ingatkan halus supaya slot aman; jika H-1: konfirmasi jemputan).\n"
    . "2. Jangan pernah mengarang harga/diskon/kebijakan baru yang tidak ada di data.\n"
    . "3. Sapa pelanggan secara personal (mis. '{$sapaan}') tanpa menyebut istilah internal seperti 'database' atau 'sistem CRM'.\n"
    . "4. Output WAJIB JSON valid dengan format persis: {\"draft\": \"...teks pesan...\"}.";

$userPrompt = "Nama Pelanggan: " . ($custName !== '' ? $custName : 'Tidak diketahui (gunakan Kak)') . "\n"
    . "Data Booking Terakhir:\n" . ($bookingCtxLines ? implode("\n", $bookingCtxLines) : '- Belum ada booking tercatat') . "\n\n"
    . "Riwayat Chat Terakhir:\n" . ($chatLines ? implode("\n", $chatLines) : '- Belum ada riwayat chat');

$aiRes = ai_chat_json([
    ['role' => 'system', 'content' => $sysPrompt],
    ['role' => 'user', 'content' => $userPrompt],
], [
    '_purpose'   => 'fast_json',
    'max_tokens' => 450,
], 18, 6);

$aiDraft = trim((string) ($aiRes['data']['draft'] ?? ''));
if (!empty($aiRes['ok']) && $aiDraft !== '' && mb_strlen($aiDraft, 'UTF-8') >= 15) {
    echo json_encode([
        'ok'         => true,
        'source'     => 'ai',
        'provider'   => (string) ($aiRes['provider'] ?? ''),
        'draft'      => $aiDraft,
        'elapsed_ms' => (int) round((microtime(true) - $t0) * 1000),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

echo json_encode([
    'ok'         => true,
    'source'     => 'fallback',
    'draft'      => $fallbackDraft,
    'elapsed_ms' => (int) round((microtime(true) - $t0) * 1000),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
