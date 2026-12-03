<?php
/**
 * Ringkasan Chat + Ekstraksi Form Pesanan Cepat dengan AI untuk Inbox WhatsApp Omnichannel.
 * Menggunakan mode `fast_json` (prioritas non-reasoning ~1 detik) + cache per (conv_id, last_msg_id)
 * serta fallback deterministik agar selalu cepat dan tidak pernah gagal.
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
    LIMIT 25");
$stM->bind_param('i', $convId);
$stM->execute();
$rows = array_reverse($stM->get_result()->fetch_all(MYSQLI_ASSOC));
$stM->close();

// Lepaskan lock session secepat mungkin sebelum cache / pemanggilan HTTP AI
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$defaultForm = static function (array $c): array {
    $isGrp = !empty($c['is_group']);
    $rawName = trim((string) ($c['contact_name'] ?? ''));
    $phone   = !$isGrp ? trim((string) ($c['phone'] ?? '')) : '';
    $cName   = (!$isGrp && $rawName !== '' && $rawName !== $phone && !preg_match('/^\+?\d{8,}$/', $rawName))
        ? $rawName
        : ($isGrp ? $rawName : '');
    return [
        'service_type'     => 'travel',
        'customer_name'    => $cName,
        'phone'            => $phone,
        'route_or_package' => '',
        'travel_date'      => '',
        'departure_time'   => '',
        'pax_or_unit'      => '',
        'pickup_address'   => '',
        'dropoff_address'  => '',
        'price_or_dp'      => '',
        'payment_status'   => 'belum_bayar',
        'notes'            => '',
        'follow_up'        => '',
    ];
};

if (!$rows) {
    echo json_encode([
        'ok'           => true,
        'source'       => 'fallback',
        'cached'       => false,
        'elapsed_ms'   => (int) round((microtime(true) - $t0) * 1000),
        'msg_count'    => 0,
        'last_msg_id'  => 0,
        'summary'      => 'Belum ada riwayat pesan pada percakapan ini.',
        'form'         => $defaultForm($conv),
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
$cachePrefix = "c{$compId}_conv{$convId}_m";
$cacheFile   = $cacheDir . "/{$cachePrefix}{$lastMsgId}.json";

if (!$force && $lastMsgId > 0 && is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 1800) {
    $cachedJson = @file_get_contents($cacheFile);
    $cachedData = is_string($cachedJson) ? json_decode($cachedJson, true) : null;
    if (is_array($cachedData) && !empty($cachedData['ok']) && is_array($cachedData['form'] ?? null)) {
        $cachedData['cached']     = true;
        $cachedData['elapsed_ms'] = (int) round((microtime(true) - $t0) * 1000);
        echo json_encode($cachedData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

/** Ekstraktor deterministik instan (dipakai sebagai fallback & pengisi awal jika AI melewatkan field). */
function wa_ai_summary_fallback_data(array $conv, array $rows, array $baseForm): array
{
    $allIn    = [];
    $allNotes = [];
    $blobArr  = [];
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
            if (!str_starts_with($txt, '[Ringkasan AI]') && !str_starts_with($txt, '[Form Ringkasan AI]')) {
                $allNotes[] = $txt;
            }
        } elseif (($r['direction'] ?? '') === 'in') {
            $who = !empty($r['participant_name']) ? ($r['participant_name'] . ': ') : '';
            $allIn[] = $who . $txt;
        }
    }
    $blob = implode(' | ', $blobArr);

    // Deteksi jenis layanan
    $svc = 'travel';
    if (preg_match('/\b(open\s*trip|paket\s*wisata|tour|wisata|city\s*tour|brom[oa]|karimunjawa|dieng|bali|jogja\s*tour)\b/i', $blob)) {
        $svc = 'tour';
    } elseif (preg_match('/\b(sewa|charter|rental|lepas\s*kunci|medium\s*bus|big\s*bus|elf\s*long|hiace|innova|avanza)\b/i', $blob)) {
        $svc = 'rental';
    } elseif (!preg_match('/\b(travel|seat|kursi|jemput|antar|jurusan|rute)\b/i', $blob)) {
        $svc = 'other';
    }

    preg_match_all('/(?:rp\.?\s*[\d.,]+(?:\s*(?:rb|ribu|jt|juta|k))?)/i', $blob, $mPrices);
    preg_match_all('/(?:\d{1,2}[-\/]\d{1,2}(?:[-\/]\d{2,4})?|\d{1,2}\s+(?:jan|feb|mar|apr|mei|jun|jul|agu|sep|okt|nov|des)[a-z]*(?:\s+\d{4})?|\b(?:besok|lusa|hari\s+ini|sabtu|minggu|senin|selasa|rabu|kamis|jumat|nataru|lebaran)\b)/i', $blob, $mDates);
    preg_match_all('/(?:\b\d{1,3}\s*(?:orang|pax|kursi|seat|unit|bus|mobil)\b)/i', $blob, $mPax);

    $depTime = '';
    if (preg_match('/\b(?:jam|pukul)\s*([0-2]?\d(?:[:.]\d{2})?(?:\s*(?:pagi|siang|sore|malam|wib|wita|wit))?)\b/i', $blob, $mTm)) {
        $depTime = trim($mTm[1]);
    } elseif (preg_match('/\b([0-2]\d[:.]\d{2})\b/', $blob, $mTm2)) {
        $depTime = str_replace('.', ':', $mTm2[1]);
    }

    $routeOrPkg = '';
    if (preg_match('/\b(?:rute|travel|paket|jurusan)\s+([A-Za-z0-9\s\-\>]{4,50})/i', $blob, $mRt)) {
        $routeOrPkg = trim((string) preg_replace('/\b(besok|lusa|hari\s+ini|jam|pukul|untuk|\d+\s*(?:orang|pax|seat)).*$/i', '', $mRt[1]));
    } elseif ($allIn) {
        $routeOrPkg = mb_substr($allIn[0], 0, 75, 'UTF-8');
    }

    $pickup = '';
    if (preg_match('/\b(?:jemput|penjemputan|dari)\s+(?:di\s+)?([^,|.\n]{3,60})/i', $blob, $mPu)) {
        $pickup = trim((string) preg_replace('/\b(kak|ya|dong|nih|besok|lusa|nanti).*$/i', '', $mPu[1]));
    }
    $dropoff = '';
    if (preg_match('/\b(?:tujuan|antar(?:\s+ke)?|turun(?:\s+di)?|ke)\s+([^,|.\n]{3,60})/i', $blob, $mDo)) {
        $dropoff = trim((string) preg_replace('/\b(kak|ya|dong|nih|besok|lusa|jam|pukul|untuk).*$/i', '', $mDo[1]));
    }

    $prices = array_values(array_unique(array_slice($mPrices[0] ?? [], 0, 3)));
    $dates  = array_values(array_unique(array_slice($mDates[0] ?? [], 0, 3)));
    $paxes  = array_values(array_unique(array_slice($mPax[0] ?? [], 0, 3)));

    $payEnum   = 'belum_bayar';
    $payStatus = 'Belum ada konfirmasi bayar';
    if (preg_match('/\b(lunas|sudah\s+transfer|terbayar|settled)\b/i', $blob)) {
        $payEnum   = 'lunas';
        $payStatus = 'Lunas / sudah transfer (cek bukti)';
    } elseif (preg_match('/\b(dp|uang\s*muka|transfer|rekening|qris|bayar)\b/i', $blob)) {
        $payEnum   = 'dp';
        $payStatus = 'Proses DP / Pembayaran / QRIS';
    } elseif (preg_match('/\b(nego|diskon|harga|tarif|biaya|tanya)\b/i', $blob)) {
        $payEnum   = 'negosiasi';
        $payStatus = 'Masih tanya harga / penawaran';
    }

    $lastRow   = end($rows);
    $needReply = (($lastRow['direction'] ?? '') === 'in');
    $followUp  = $needReply
        ? 'Pesan terakhir dari pelanggan — segera balas & konfirmasi detail pesanan.'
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
        $lines[] = '• Catatan Internal: ' . mb_substr(end($allNotes), 0, 140, 'UTF-8');
    }
    $lines[] = '➡️ *Tindak Lanjut CS:* ' . $followUp;

    $form = array_merge($baseForm, [
        'service_type'     => $svc,
        'route_or_package' => trim($routeOrPkg, " .,-:"),
        'travel_date'      => implode(', ', $dates),
        'departure_time'   => $depTime,
        'pax_or_unit'      => implode(', ', $paxes),
        'pickup_address'   => trim($pickup, " .,-:"),
        'dropoff_address'  => trim($dropoff, " .,-:"),
        'price_or_dp'      => implode(' / ', $prices),
        'payment_status'   => $payEnum,
        'notes'            => $allNotes ? mb_substr(end($allNotes), 0, 180, 'UTF-8') : '',
        'follow_up'        => $followUp,
    ]);

    return [
        'summary' => implode("\n", $lines),
        'form'    => $form,
    ];
}

$baseForm = $defaultForm($conv);
$fallback = wa_ai_summary_fallback_data($conv, $rows, $baseForm);
$summary  = $fallback['summary'];
$formOut  = $fallback['form'];
$source   = 'fallback';

$transcript = [];
foreach ($rows as $r) {
    $ts     = !empty($r['wa_timestamp']) ? substr((string) $r['wa_timestamp'], 11, 5) : '';
    $msgTxt = trim((string) ($r['body'] ?? ''));
    if ($msgTxt === '' && !empty($r['media_name'])) {
        $msgTxt = '[' . ($r['msg_type'] ?? 'media') . ': ' . $r['media_name'] . ']';
    } elseif ($msgTxt === '' && ($r['msg_type'] ?? '') !== 'text') {
        $msgTxt = '[' . $r['msg_type'] . ']';
    }
    if ($msgTxt === '' || str_starts_with($msgTxt, '[Ringkasan AI]') || str_starts_with($msgTxt, '[Form Ringkasan AI]')) {
        continue;
    }
    $who = ($r['msg_type'] === 'note')
        ? ('NOTE(' . ($r['sender_name'] ?: 'CS') . ')')
        : (($r['direction'] === 'out')
            ? ('CS(' . ($r['sender_name'] ?: 'Admin') . ')')
            : (!empty($r['participant_name']) ? $r['participant_name'] : ($conv['contact_name'] ?: 'Cust')));
    $transcript[] = trim("[{$ts}] {$who}: " . mb_substr(preg_replace('/\s+/', ' ', $msgTxt) ?? $msgTxt, 0, 190, 'UTF-8'));
}
$transcriptText = mb_substr(implode("\n", $transcript), 0, 3200, 'UTF-8');

if ($transcriptText !== '' && ai_has_configured_provider('fast_json')) {
    $sysPrompt = "Ekstrak chat WA transportasi/wisata Indonesia menjadi STRICT JSON tanpa teks lain.\n"
        . "Schema JSON:\n"
        . "{\n"
        . "  \"service_type\": \"travel|rental|tour|other\",\n"
        . "  \"customer_name\": \"string\",\n"
        . "  \"phone\": \"string\",\n"
        . "  \"route_or_package\": \"string\",\n"
        . "  \"travel_date\": \"string\",\n"
        . "  \"departure_time\": \"string\",\n"
        . "  \"pax_or_unit\": \"string\",\n"
        . "  \"pickup_address\": \"string\",\n"
        . "  \"dropoff_address\": \"string\",\n"
        . "  \"price_or_dp\": \"string\",\n"
        . "  \"payment_status\": \"belum_bayar|dp|lunas|negosiasi\",\n"
        . "  \"notes\": \"string\",\n"
        . "  \"follow_up\": \"string\",\n"
        . "  \"summary_bullets\": [\"3-5 poin ringkas Bahasa Indonesia\"]\n"
        . "}\n"
        . "Aturan: hanya isi fakta eksplisit dari transkrip, jika tidak disebut isi string kosong \"\".";

    $userPrompt = 'Kontak: ' . ($conv['contact_name'] ?: $conv['phone'] ?: 'Chat WA')
        . (!empty($conv['phone']) && empty($conv['is_group']) ? (' (' . $conv['phone'] . ')') : '')
        . (!empty($conv['tags']) ? (' | Tag: ' . $conv['tags']) : '')
        . "\n\nTranskrip:\n" . $transcriptText;

    $aiRes = ai_chat_json([
        ['role' => 'system', 'content' => $sysPrompt],
        ['role' => 'user', 'content' => $userPrompt],
    ], [
        '_purpose'    => 'fast_json',
        'max_tokens'  => 420,
        'temperature' => 0.1,
    ], 5, 2);

    if (!empty($aiRes['ok']) && is_array($aiRes['data'] ?? null)) {
        $d      = $aiRes['data'];
        $source = 'ai';
        $strFld = static function (string $k, string $def = '') use ($d): string {
            $v = trim((string) ($d[$k] ?? ''));
            return $v !== '' ? mb_substr($v, 0, 220, 'UTF-8') : $def;
        };
        $svcAi = strtolower(trim((string) ($d['service_type'] ?? '')));
        $payAi = strtolower(trim((string) ($d['payment_status'] ?? '')));
        $formOut = [
            'service_type'     => in_array($svcAi, ['travel', 'rental', 'tour', 'other'], true) ? $svcAi : $fallback['form']['service_type'],
            'customer_name'    => $strFld('customer_name', $fallback['form']['customer_name']),
            'phone'            => $strFld('phone', $fallback['form']['phone']),
            'route_or_package' => $strFld('route_or_package', $fallback['form']['route_or_package']),
            'travel_date'      => $strFld('travel_date'),
            'departure_time'   => $strFld('departure_time'),
            'pax_or_unit'      => $strFld('pax_or_unit'),
            'pickup_address'   => $strFld('pickup_address'),
            'dropoff_address'  => $strFld('dropoff_address'),
            'price_or_dp'      => $strFld('price_or_dp'),
            'payment_status'   => in_array($payAi, ['belum_bayar', 'dp', 'lunas', 'negosiasi'], true) ? $payAi : $fallback['form']['payment_status'],
            'notes'            => $strFld('notes', $fallback['form']['notes']),
            'follow_up'        => $strFld('follow_up', $fallback['form']['follow_up']),
        ];

        $bullets = [];
        if (is_array($d['summary_bullets'] ?? null)) {
            foreach (array_slice($d['summary_bullets'], 0, 6) as $b) {
                $bt = trim((string) $b);
                if ($bt !== '') {
                    $bullets[] = str_starts_with($bt, '•') || str_starts_with($bt, '-') ? $bt : ('• ' . $bt);
                }
            }
        }
        if ($bullets) {
            $summary = '📌 *Ringkasan AI (' . count($rows) . ' pesan)*' . "\n" . implode("\n", $bullets);
        }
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
    'form'         => $formOut,
    'generated_at' => date('H:i'),
];

if (is_dir($cacheDir) && $lastMsgId > 0) {
    foreach (glob($cacheDir . "/{$cachePrefix}*.json") ?: [] as $oldFile) {
        if ($oldFile !== $cacheFile) {
            @unlink($oldFile);
        }
    }
    if (@file_put_contents($cacheFile, json_encode($outPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
        @chmod($cacheFile, 0640);
    }
}
echo json_encode($outPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
