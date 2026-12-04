<?php
/**
 * Ringkasan Chat + Ekstraksi Multi-Form Pesanan Cepat dengan AI untuk Inbox WhatsApp Omnichannel.
 * Menggunakan mode `fast_json` + cache per (conv_id, last_msg_id) + fallback deterministik multi-form.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';
require_once __DIR__ . '/../../includes/ai.php';
require_once __DIR__ . '/../../includes/wa_ai_summary_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$t0 = microtime(true);
wa_omni_ensure_schema();
$ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ct, 'application/json')) {
    $data = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $_POST = array_merge($_POST, is_array($data) ? $data : []);
}
verify_csrf();

$convId = (int) ($_POST['conv_id'] ?? 0);
$force  = !empty($_POST['force']);
if ($convId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'conv_id wajib diisi']);
    exit;
}

$db = db();
$stC = $db->prepare('SELECT wc.*, ws.label AS session_label, ua.full_name AS assigned_name
    FROM wa_conversations wc
    JOIN wa_sessions ws ON ws.id = wc.session_id
    LEFT JOIN users ua ON ua.id = wc.assigned_user_id
    WHERE wc.id = ? LIMIT 1');
$stC->bind_param('i', $convId);
$stC->execute();
$conv = $stC->get_result()->fetch_assoc();
$stC->close();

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

$stM = $db->prepare("SELECT id, direction, sender_type, sender_name, participant_name, msg_type, body, media_name, wa_timestamp
    FROM wa_messages
    WHERE conversation_id = ?
      AND msg_type <> 'deleted'
      AND NOT (msg_type = 'note' AND (body LIKE '[Ringkasan AI]%' OR body LIKE '[Form Ringkasan AI]%'))
    ORDER BY id DESC
    LIMIT 30");
$stM->bind_param('i', $convId);
$stM->execute();
$rows = array_reverse($stM->get_result()->fetch_all(MYSQLI_ASSOC));
$stM->close();

// Lepaskan lock session secepat mungkin sebelum cache / pemanggilan HTTP AI
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$baseForm = wa_ai_summary_default_form($conv);

if (!$rows) {
    echo json_encode([
        'ok'           => true,
        'source'       => 'fallback',
        'cached'       => false,
        'elapsed_ms'   => (int) round((microtime(true) - $t0) * 1000),
        'msg_count'    => 0,
        'last_msg_id'  => 0,
        'summary'      => 'Belum ada riwayat pesan pada percakapan ini.',
        'form'         => $baseForm,
        'forms'        => [$baseForm],
        'form_count'   => 1,
        'generated_at' => date('H:i'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$lastRow   = end($rows);
$lastMsgId = (int) ($lastRow['id'] ?? 0);
$compId    = (int) ($conv['company_id'] ?? 0);
$cacheDir  = dirname(__DIR__, 2) . '/storage/cache/wa_ai_summary';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0750, true);
}
$htaFile = $cacheDir . '/.htaccess';
if (is_dir($cacheDir) && !is_file($htaFile)) {
    @file_put_contents($htaFile, "Deny from all\n", LOCK_EX);
}
$oldPrefix   = "c{$compId}_conv{$convId}_m";
$cachePrefix = "v2_{$oldPrefix}";
$cacheFile   = $cacheDir . "/{$cachePrefix}{$lastMsgId}.json";

if (!$force && $lastMsgId > 0 && is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 1800) {
    $cachedJson = @file_get_contents($cacheFile);
    $cachedData = is_string($cachedJson) ? json_decode($cachedJson, true) : null;
    if (is_array($cachedData) && !empty($cachedData['ok']) && is_array($cachedData['forms'] ?? null)) {
        $cachedData['cached']     = true;
        $cachedData['elapsed_ms'] = (int) round((microtime(true) - $t0) * 1000);
        echo json_encode($cachedData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

$fallback = wa_ai_summary_fallback_data($conv, $rows, $baseForm);
$summary  = $fallback['summary'];
$formsOut = $fallback['forms'];
$source   = 'fallback';

$transcriptText = wa_ai_summary_build_transcript($conv, $rows, 6000);

if ($transcriptText !== '' && ai_has_configured_provider('fast_json')) {
    $sysPrompt = "Ekstrak chat WA transportasi/wisata Indonesia menjadi STRICT JSON tanpa teks lain.\n"
        . "Schema JSON:\n"
        . "{\n"
        . "  \"forms\": [\n"
        . "    {\n"
        . "      \"label\": \"string singkat misal Form 1 (Berangkat 11 Des) atau Form 2 (Pulang 13 Des)\",\n"
        . "      \"service_type\": \"travel|rental|tour|other\",\n"
        . "      \"customer_name\": \"string\",\n"
        . "      \"phone\": \"string\",\n"
        . "      \"route_or_package\": \"string asal -> tujuan ringkas\",\n"
        . "      \"travel_date\": \"string\",\n"
        . "      \"departure_time\": \"string\",\n"
        . "      \"pax_or_unit\": \"string\",\n"
        . "      \"pickup_address\": \"string\",\n"
        . "      \"dropoff_address\": \"string\",\n"
        . "      \"price_or_dp\": \"string\",\n"
        . "      \"payment_status\": \"belum_bayar|dp|lunas|negosiasi\",\n"
        . "      \"notes\": \"string\",\n"
        . "      \"follow_up\": \"string\"\n"
        . "    }\n"
        . "  ],\n"
        . "  \"summary_bullets\": [\"3-6 poin ringkas Bahasa Indonesia mencakup semua pesanan/form\"]\n"
        . "}\n"
        . "Aturan ketat:\n"
        . "1. Jika pelanggan mengisi 2 atau lebih Form Pemesanan / perjalanan Pulang-Pergi (PP), WAJIB pisahkan menjadi elemen terpisah di array `forms` secara kronologis.\n"
        . "2. Prioritaskan Nama, No HP, Alamat Penjemputan, Alamat Tujuan, Jumlah Kursi, Tanggal, Jam Berangkat, Barang Bawaan, dan Tarif langsung dari isi Form.\n"
        . "3. Jangan klasifikasikan Travel Door to Door sebagai rental hanya karena penyebutan unit (Avanza/Hiace) atau pertanyaan tentang arti carter; jangan isi route_or_package dengan kalimat tanya.\n"
        . "4. summary_bullets wajib merangkum seluruh perjalanan (misal pergi + pulang), tanggal & jam masing-masing, rute/alamat inti, tarif, armada (jika disebut), serta info pembayaran.\n"
        . "5. Hanya isi fakta eksplisit dari transkrip, jika tidak disebut isi string kosong \"\".";

    $userPrompt = 'Kontak: ' . ($conv['contact_name'] ?: $conv['phone'] ?: 'Chat WA')
        . (!empty($conv['phone']) && empty($conv['is_group']) ? (' (' . $conv['phone'] . ')') : '')
        . (!empty($conv['tags']) ? (' | Tag: ' . $conv['tags']) : '')
        . "\n\nTranskrip:\n" . $transcriptText;

    $aiRes = ai_chat_json([
        ['role' => 'system', 'content' => $sysPrompt],
        ['role' => 'user', 'content' => $userPrompt],
    ], [
        '_purpose'    => 'fast_json',
        'max_tokens'  => 950,
        'temperature' => 0.1,
    ], 9, 2);

    if (!empty($aiRes['ok']) && is_array($aiRes['data'] ?? null)) {
        $norm     = wa_ai_summary_normalize_ai_result($aiRes['data'], $fallback, count($rows));
        $source   = 'ai';
        $summary  = $norm['summary'];
        $formsOut = $norm['forms'];
    }
}

$outPayload = [
    'ok'           => true,
    'source'       => $source,
    'cached'       => false,
    'elapsed_ms'   => (int) round((microtime(true) - $t0) * 1000),
    'msg_count'    => count($rows),
    'last_msg_id'  => $lastMsgId,
    'summary'      => $summary,
    'form'         => $formsOut[0],
    'forms'        => $formsOut,
    'form_count'   => count($formsOut),
    'generated_at' => date('H:i'),
];

if (is_dir($cacheDir) && $lastMsgId > 0) {
    foreach (array_merge(glob($cacheDir . "/{$cachePrefix}*.json") ?: [], glob($cacheDir . "/{$oldPrefix}*.json") ?: []) as $oldFile) {
        if ($oldFile !== $cacheFile) {
            @unlink($oldFile);
        }
    }
    if (@file_put_contents($cacheFile, json_encode($outPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
        @chmod($cacheFile, 0640);
    }
}
echo json_encode($outPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
