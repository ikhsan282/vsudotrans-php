<?php
/**
 * Ringkasan Chat Panjang dengan AI untuk Handover Shift CS di Inbox WhatsApp Omnichannel.
 * Menggunakan includes/ai.php (_ai_post_chat_completions timeout cepat) + fallback deterministik agar tidak pernah gagal.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';
require_once __DIR__ . '/../../includes/ai.php';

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

$convId = (int) ($_POST['conv_id'] ?? 0);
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

$stM = $db->prepare("SELECT direction, sender_type, sender_name, participant_name, msg_type, body, media_name, wa_timestamp
    FROM wa_messages
    WHERE conversation_id = ? AND msg_type <> 'deleted'
    ORDER BY id DESC
    LIMIT 35");
$stM->bind_param('i', $convId);
$stM->execute();
$rows = array_reverse($stM->get_result()->fetch_all(MYSQLI_ASSOC));
$stM->close();

// Lepaskan lock session sebelum pemanggilan HTTP AI eksternal
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!$rows) {
    echo json_encode([
        'ok'           => true,
        'source'       => 'fallback',
        'msg_count'    => 0,
        'summary'      => "Belum ada riwayat pesan pada percakapan ini.",
        'generated_at' => date('H:i'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function wa_ai_summary_fallback(array $conv, array $rows): string
{
    $allIn   = [];
    $allOut  = [];
    $allNotes = [];
    $blobArr = [];
    foreach ($rows as $r) {
        $txt = trim(preg_replace('/\s+/', ' ', (string) ($r['body'] ?? '')) ?? '');
        if ($txt === '' && !empty($r['media_name'])) {
            $txt = '[' . ($r['msg_type'] ?? 'media') . ' ' . $r['media_name'] . ']';
        }
        if ($txt === '') {
            continue;
        }
        $blobArr[] = $txt;
        if (($r['msg_type'] ?? '') === 'note') {
            $allNotes[] = $txt;
        } elseif (($r['direction'] ?? '') === 'in') {
            $who = !empty($r['participant_name']) ? ($r['participant_name'] . ': ') : '';
            $allIn[] = $who . $txt;
        } else {
            $allOut[] = $txt;
        }
    }
    $blob = implode(' | ', $blobArr);

    preg_match_all('/(?:rp\.?\s*[\d.,]+(?:\s*(?:rb|ribu|jt|juta|k))?)/i', $blob, $mPrices);
    preg_match_all('/(?:\d{1,2}\s+(?:jan|feb|mar|apr|mei|jun|jul|agu|sep|okt|nov|des)[a-z]*|\b(?:besok|lusa|sabtu|minggu|senin|selasa|rabu|kamis|jumat|nataru|lebaran)\b)/i', $blob, $mDates);
    preg_match_all('/(?:\b\d{1,3}\s*(?:orang|pax|kursi|seat|unit|bus)\b)/i', $blob, $mPax);

    $prices = array_values(array_unique(array_slice($mPrices[0] ?? [], 0, 4)));
    $dates  = array_values(array_unique(array_slice($mDates[0] ?? [], 0, 4)));
    $paxes  = array_values(array_unique(array_slice($mPax[0] ?? [], 0, 4)));

    $payStatus = 'Belum ada konfirmasi bayar';
    if (preg_match('/\b(lunas|sudah\s+transfer|terbayar|settled)\b/i', $blob)) {
        $payStatus = 'Ada indikasi sudah transfer / lunas (cek bukti/invoice)';
    } elseif (preg_match('/\b(dp|uang\s*muka|transfer|rekening|qris|bayar)\b/i', $blob)) {
        $payStatus = 'Membahas pembayaran / DP / QRIS';
    }

    $lastRow  = end($rows);
    $needReply = (($lastRow['direction'] ?? '') === 'in');
    $followUp = $needReply
        ? 'Pesan terakhir berasal dari pelanggan/grup — segera balas & konfirmasi detail.'
        : 'Pesan terakhir sudah dibalas tim — pantau respons lanjutan pelanggan.';

    $cName = trim((string) ($conv['contact_name'] ?: $conv['phone'] ?: 'Kontak'));
    $lines = [];
    $lines[] = '📌 *Ringkasan Percakapan (' . count($rows) . ' pesan terakhir)*';
    $lines[] = '• Kontak/Grup: ' . $cName . (!empty($conv['assigned_name']) ? (' (PIC: ' . $conv['assigned_name'] . ')') : '');
    if ($allIn) {
        $lines[] = '• Topik / Pesan Masuk Awal: ' . mb_substr($allIn[0], 0, 140, 'UTF-8');
        if (count($allIn) > 1) {
            $lines[] = '• Pesan Masuk Terbaru: ' . mb_substr(end($allIn), 0, 140, 'UTF-8');
        }
    }
    if ($dates || $paxes || $prices) {
        $det = [];
        if ($dates)  $det[] = 'Tanggal: ' . implode(', ', $dates);
        if ($paxes)  $det[] = 'Jumlah: ' . implode(', ', $paxes);
        if ($prices) $det[] = 'Nominal: ' . implode(', ', $prices);
        $lines[] = '• Detail Terdeteksi: ' . implode(' | ', $det);
    }
    $lines[] = '• Status Pembayaran: ' . $payStatus;
    if ($allNotes) {
        $lines[] = '• Catatan Internal Terakhir: ' . mb_substr(end($allNotes), 0, 140, 'UTF-8');
    }
    $lines[] = '➡️ *Tindak Lanjut CS:* ' . $followUp;

    return implode("\n", $lines);
}

$transcript = [];
foreach ($rows as $r) {
    $ts  = !empty($r['wa_timestamp']) ? substr((string) $r['wa_timestamp'], 11, 5) : '';
    $msgTxt = trim((string) ($r['body'] ?? ''));
    if ($msgTxt === '' && !empty($r['media_name'])) {
        $msgTxt = '[' . ($r['msg_type'] ?? 'media') . ': ' . $r['media_name'] . ']';
    } elseif ($msgTxt === '' && ($r['msg_type'] ?? '') !== 'text') {
        $msgTxt = '[' . $r['msg_type'] . ']';
    }
    if ($msgTxt === '') {
        continue;
    }
    $who = ($r['msg_type'] === 'note')
        ? ('CATATAN (' . ($r['sender_name'] ?: 'CS') . ')')
        : (($r['direction'] === 'out')
            ? ('CS ' . ($r['sender_name'] ?: ''))
            : (!empty($r['participant_name']) ? $r['participant_name'] : ($conv['contact_name'] ?: 'Pelanggan')));
    $transcript[] = trim("[{$ts}] {$who}: " . mb_substr(preg_replace('/\s+/', ' ', $msgTxt) ?? $msgTxt, 0, 260, 'UTF-8'));
}
$transcriptText = mb_substr(implode("\n", $transcript), 0, 6500, 'UTF-8');

$summary = '';
$source  = 'fallback';

if ($transcriptText !== '' && ai_has_configured_provider('chat')) {
    $sysPrompt = "Kamu asisten handover CS perusahaan transportasi & wisata Indonesia (Travel, PO Bus, Paket Wisata).\n"
        . "Ringkas transkrip chat WhatsApp berikut dalam Bahasa Indonesia yang padat, akurat, dan siap dibaca CS shift berikutnya.\n"
        . "Format wajib maksimal 6 poin singkat:\n"
        . "1. *Kebutuhan Utama:* (rute/paket/bus yang ditanyakan)\n"
        . "2. *Detail Penting:* (tanggal, jumlah pax/seat, titik jemput, atau sebut 'belum disebut' jika tidak ada)\n"
        . "3. *Status Pembayaran / Kesepakatan:* (DP/lunas/penawaran/menunggu konfirmasi)\n"
        . "4. *Tindak Lanjut CS:* (aksi konkret yang harus dilakukan sekarang)\n"
        . "Aturan: Hanya tulis fakta yang ada di transkrip. Jangan mengarang harga/tanggal.";

    $userPrompt = 'Percakapan: ' . ($conv['contact_name'] ?: $conv['phone'] ?: 'Chat WA')
        . (!empty($conv['tags']) ? (' | Tag: ' . $conv['tags']) : '')
        . "\n\nTranskrip terbaru:\n" . $transcriptText;

    $messages = [
        ['role' => 'system', 'content' => $sysPrompt],
        ['role' => 'user', 'content' => $userPrompt],
    ];

    $providers = _ai_provider_configs('chat');
    foreach ($providers as $prov) {
        $res = _ai_post_chat_completions([
            'model'       => $prov['model'],
            'messages'    => $messages,
            'temperature' => 0.25,
            'max_tokens'  => 420,
        ], 8, 2, $prov);
        if (!empty($res['ok']) && trim((string) ($res['content'] ?? '')) !== '') {
            $parsed = _ai_parse_assistant_reply((string) $res['content'], $prov['model']);
            $txt = !empty($parsed['ok']) ? trim((string) ($parsed['reply'] ?? '')) : trim(ai_strip_reasoning((string) $res['content']));
            if ($txt !== '') {
                $summary = $txt;
                $source  = 'ai';
                break;
            }
        }
    }
}

if ($summary === '') {
    $summary = wa_ai_summary_fallback($conv, $rows);
    $source  = 'fallback';
}

echo json_encode([
    'ok'           => true,
    'source'       => $source,
    'msg_count'    => count($rows),
    'summary'      => $summary,
    'generated_at' => date('H:i'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
