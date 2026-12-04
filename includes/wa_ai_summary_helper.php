<?php
/**
 * Helper pembersihan transkrip, ekstraksi multi-form deterministik, dan normalisasi
 * hasil AI untuk fitur "Ringkas & Form (AI)" pada Inbox WhatsApp Omnichannel.
 */

require_once __DIR__ . '/bot_auth.php';
require_once __DIR__ . '/bot_staff_booking.php';

/** Bentuk struktur form default yang aman & seragam untuk API dan UI. */
function wa_ai_summary_default_form(array $conv): array
{
    $isGrp   = !empty($conv['is_group']);
    $rawName = trim((string) ($conv['contact_name'] ?? ''));
    $phone   = !$isGrp ? trim((string) ($conv['phone'] ?? '')) : '';
    $cName   = (!$isGrp && $rawName !== '' && $rawName !== $phone && !preg_match('/^\+?\d{8,}$/', $rawName))
        ? $rawName
        : ($isGrp ? $rawName : '');

    return [
        'label'            => '',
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
}

/** Deteksi apakah pesan berisi template Form Pemesanan terstruktur. */
function wa_ai_summary_is_form_message(string $txt): bool
{
    if (preg_match('/Form\s+Pemesanan/i', $txt)) {
        return true;
    }
    $hits = 0;
    foreach ([
        '/\bNama\b[*_~\s]*:/i',
        '/\b(?:No\.?\s*Hp|No\.?\s*WA|HP|Telp)\b[*_~\s]*:/i',
        '/\b(?:Alamat\s+Penjemputan|Jemput)\b[*_~\s]*:/i',
        '/\b(?:Alamat\s+Tujuan|Tujuan|Antar)\b[*_~\s]*:/i',
        '/\b(?:Jumlah\s+(?:Tiket|Kursi)|Kursi|Seat)\b[*_~\s]*:/i',
        '/\b(?:Hari\s*[&\/\-]?\s*Tanggal|Tanggal)\b[*_~\s]*:/i',
        '/\b(?:Jam\s+Berangkat|Jam)\b[*_~\s]*:/i',
        '/\b(?:Tarif|Harga)\b[*_~\s]*:/i',
    ] as $rx) {
        if (preg_match($rx, $txt)) {
            $hits++;
        }
    }
    return $hits >= 3;
}

/**
 * Rapikan isi pesan untuk transkrip AI:
 * - Pesan form: buang garis pemisah, URL website & footer NOTE boilerplate agar isi form utuh (<= 900 char).
 * - Pesan chat biasa: rapikan spasi (<= 350 char).
 */
function wa_ai_summary_clean_msg(string $msgTxt): string
{
    $txt = trim($msgTxt);
    if ($txt === '') {
        return '';
    }

    if (wa_ai_summary_is_form_message($txt)) {
        // Buang footer boilerplate NOTE / 𝙽𝙾𝚃𝙴 beserta aturan umum di bawahnya
        $txt = (string) preg_replace('/(?:^|\R)\s*\*?(?:NOTE|𝙽𝙾𝚃𝙴)\*?\s*:?[\s\S]*$/ui', '', $txt);
        // Buang garis pembatas panjang & URL domain template
        $txt = (string) preg_replace('/^[_\-=*~]{4,}\s*$/mu', '', $txt);
        $txt = (string) preg_replace('/^\*?\s*https?:\/\/\S+\*?\s*$/imu', '', $txt);
        $lines = array_values(array_filter(
            array_map(static fn(string $l): string => trim($l), preg_split('/\R/u', $txt) ?: []),
            static fn(string $l): bool => $l !== '' && !preg_match('/^terima\s*kasih[.!🙏\s]*$/iu', $l)
        ));
        $joined = implode(' | ', $lines);
        $joined = (string) preg_replace('/\s+/', ' ', $joined);
        return mb_substr(trim($joined), 0, 900, 'UTF-8');
    }

    $compact = (string) preg_replace('/\s+/', ' ', $txt);
    return mb_substr(trim($compact), 0, 350, 'UTF-8');
}

/**
 * Susun transkrip chat untuk prompt AI sambil menjaga pesan PALING BARU tetap utuh
 * jika total karakter melebihi `$maxChars` (potong pesan paling lama di depan).
 */
function wa_ai_summary_build_transcript(array $conv, array $rows, int $maxChars = 6000): string
{
    $lines = [];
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

        $cleaned = wa_ai_summary_clean_msg($msgTxt);
        if ($cleaned === '') {
            continue;
        }
        $who = ($r['msg_type'] === 'note')
            ? ('NOTE(' . ($r['sender_name'] ?: 'CS') . ')')
            : (($r['direction'] === 'out')
                ? ('CS(' . ($r['sender_name'] ?: 'Admin') . ')')
                : (!empty($r['participant_name']) ? $r['participant_name'] : ($conv['contact_name'] ?: 'Cust')));
        $lines[] = trim("[{$ts}] {$who}: {$cleaned}");
    }

    if (!$lines) {
        return '';
    }

    // Ambil dari belakang (terbaru -> terlama) agar form/konfirmasi terakhir tidak pernah terpotong
    $kept  = [];
    $total = 0;
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $l   = $lines[$i];
        $len = mb_strlen($l, 'UTF-8') + 1;
        if ($kept && ($total + $len) > $maxChars) {
            break;
        }
        if (!$kept && $len > $maxChars) {
            $kept[] = mb_substr($l, 0, $maxChars, 'UTF-8');
            break;
        }
        $kept[] = $l;
        $total += $len;
    }

    return implode("\n", array_reverse($kept));
}

/** Ringkas nama tempat/kota dari string alamat agar enak dibaca di kolom Rute / label pill. */
function wa_ai_summary_short_place(string $addr): string
{
    $s = trim($addr);
    if ($s === '') {
        return '';
    }
    // Jika ada nama Kabupaten / Kota di akhir, utamakan itu (mis. "Jl. ... Kabupaten Tasikmalaya")
    if (preg_match('/\b((?:Kabupaten|Kab\.?|Kota)\s+[A-Za-z.\s]{3,30})$/iu', $s, $m)) {
        // Jika didahului nama kecamatan seperti "-Ciawi Kabupaten Tasikmalaya", sertakan agar lebih jelas
        if (preg_match('/([A-Za-z]{3,20})\s+(?:Kabupaten|Kab\.?|Kota)\s+([A-Za-z.\s]{3,25})$/iu', $s, $m2)
            && !preg_match('/^(?:jl|jalan|raya|desa|kec|no|blok|rt|rw)$/i', $m2[1])) {
            return trim($m2[1] . ' ' . $m2[2]);
        }
        return trim($m[1]);
    }
    // Buang bagian Jalan / No / RT di belakang jika di depan sudah ada nama kawasan/wilayah
    $noJl = trim((string) preg_replace('/\b(?:jl\.?|jalan|no\.?|rt\.?|rw\.?|blok)\b.*$/iu', '', $s));
    if (mb_strlen($noJl, 'UTF-8') >= 4) {
        $s = $noJl;
    }
    $s = trim($s, " ,.-");
    return mb_strlen($s, 'UTF-8') > 34 ? (mb_substr($s, 0, 34, 'UTF-8') . '...') : $s;
}

/** Cek apakah string rute hanya merupakan pertanyaan pelanggan (bukan nama rute). */
function wa_ai_summary_is_question_noise(string $txt): bool
{
    $s = trim($txt);
    if ($s === '') {
        return true;
    }
    return (bool) preg_match('/\b(?:itu\s+apa|apa\s+itu|bagaimana|gimana|kenapa|kapan|berapa|ada\s+ga|ada\s+nggak|\?)\b/iu', $s);
}

/** Ekstrak field mentah `Label : Nilai` tertentu dari teks form sebagai cadangan bila tanggal/jam tidak standar. */
function wa_ai_summary_raw_form_field(string $txt, string $labelRegex): string
{
    foreach (preg_split('/\R/u', $txt) ?: [] as $line) {
        $clean = trim((string) preg_replace('/^[\p{So}\p{Cs}\p{Cf}\p{Sk}\p{M}\x{200D}\x{FE0E}\x{FE0F}\*\-\•\s]+/u', '', $line));
        if (preg_match('/^(' . $labelRegex . ')[*_~\s]*:\s*(.+)$/iu', $clean, $m)) {
            return trim($m[2]);
        }
    }
    return '';
}

/**
 * Ekstrak seluruh Form Pemesanan yang ditemukan di chat secara deterministik
 * memakai `bot_staff_parse_form_text()` (tanpa panggilan AI tambahan).
 *
 * @return array<int,array<string,string>>
 */
function wa_ai_summary_extract_deterministic_forms(array $conv, array $rows, array $baseForm): array
{
    $db  = db();
    $cid = max(1, (int) ($conv['company_id'] ?? 1));
    $refDate = !empty($conv['last_message_at']) ? substr((string) $conv['last_message_at'], 0, 10) : date('Y-m-d');

    $blobArr = [];
    foreach ($rows as $r) {
        $b = trim((string) ($r['body'] ?? ''));
        if ($b !== '' && ($r['msg_type'] ?? '') !== 'note') {
            $blobArr[] = preg_replace('/\s+/', ' ', $b) ?? $b;
        }
    }
    $chatBlob = implode(' | ', $blobArr);

    // Deteksi status bayar & kendaraan dari keseluruhan chat
    $payEnum = 'belum_bayar';
    if (preg_match('/\b(lunas|sudah\s+transfer|terbayar|settled)\b/i', $chatBlob)) {
        $payEnum = 'lunas';
    } elseif (preg_match('/\b(sudah\s+dp|tf\s+dp|transfer\s+dp|bukti\s+transfer)\b/i', $chatBlob)) {
        $payEnum = 'dp';
    }
    $extraVehicleNote = '';
    if (preg_match('/\bmobil(?:nya)?\s+([A-Za-z0-9\s]{3,25})/i', $chatBlob, $mv)) {
        $vTxt = trim((string) preg_replace('/\b(kak|ya|pak|bu|mas).*$/i', '', $mv[1]));
        if ($vTxt !== '') {
            $extraVehicleNote = 'Armada: ' . $vTxt;
        }
    }
    $payHintNote = '';
    if (preg_match('/(?:di\s+lokasi|pas\s+mau\s+keberangkatan|bayar\s+nanti|cash\s+ke\s+driver)/i', $chatBlob)) {
        $payHintNote = 'Bayar saat keberangkatan (cash/QRIS/transfer)';
    }

    $lastRow   = end($rows);
    $needReply = is_array($lastRow) && (($lastRow['direction'] ?? '') === 'in');
    $followUp  = $needReply
        ? 'Pesan terakhir dari pelanggan — segera balas & konfirmasi detail pesanan.'
        : 'Jadwal & form sudah ditanggapi CS — konfirmasi H-1 dan data penjemputan jika belum final.';

    $forms = [];
    foreach ($rows as $r) {
        if (($r['msg_type'] ?? 'text') === 'note') {
            continue;
        }
        $body = trim((string) ($r['body'] ?? ''));
        if ($body === '' || !wa_ai_summary_is_form_message($body)) {
            continue;
        }

        $msgRefDate = !empty($r['wa_timestamp']) ? substr((string) $r['wa_timestamp'], 0, 10) : $refDate;
        $p = bot_staff_parse_form_text($db, $cid, $body, 'travel', false, $msgRefDate);

        $paxName = trim((string) ($p['passenger_name'] ?? ''));
        $pickup  = trim((string) ($p['pickup_address'] ?? ''));
        $dropoff = trim((string) ($p['delivery_address'] ?? ''));
        if ($paxName === '' && $pickup === '' && $dropoff === '') {
            continue;
        }

        $rawDateStr = wa_ai_summary_raw_form_field($body, 'Hari\s*[&\/\-]?\s*Tanggal|Tanggal(?:\s+Berangkat)?|Tgl(?:\s+Berangkat)?');
        $dateIso    = trim((string) ($p['date'] ?? ''));
        $dateShow   = $dateIso !== '' ? tanggal_indo($dateIso) : $rawDateStr;

        $rawTimeStr = wa_ai_summary_raw_form_field($body, 'Jam(?:\s+Berangkat|\s+Keberangkatan)?|Pukul|Pkl|Waktu');
        $timeParsed = trim((string) ($p['time'] ?? ''));
        $timeShow   = ($timeParsed !== '' && $timeParsed !== '00:00:00')
            ? substr($timeParsed, 0, 5) . ($rawTimeStr !== '' && !str_contains($rawTimeStr, substr($timeParsed, 0, 5)) ? ' (' . $rawTimeStr . ')' : ' WIB')
            : $rawTimeStr;

        $seats = (int) ($p['seats'] ?? 0);
        $paxOrUnit = $seats > 0 ? ($seats . ' kursi') : '';
        $price = (float) ($p['total_price'] ?? 0);
        $priceStr = $price > 0 ? rupiah($price) : wa_ai_summary_raw_form_field($body, 'Tarif|Harga|Total');

        $fromShort = wa_ai_summary_short_place($pickup);
        $toShort   = wa_ai_summary_short_place($dropoff);
        $routeStr  = trim($fromShort . ($fromShort !== '' && $toShort !== '' ? ' -> ' : '') . $toShort);

        $noteParts = [];
        $baggage = trim((string) ($p['baggage'] ?? ''));
        if ($baggage !== '') {
            $noteParts[] = 'Barang: ' . $baggage;
        }
        if ($extraVehicleNote !== '') {
            $noteParts[] = $extraVehicleNote;
        }
        if ($payHintNote !== '') {
            $noteParts[] = $payHintNote;
        }

        $idx = count($forms) + 1;
        $shortDateLbl = $dateIso !== '' ? tanggal_indo($dateIso) : '';
        $forms[] = array_merge($baseForm, [
            'label'            => 'Form ' . $idx . ($shortDateLbl !== '' ? (' · ' . $shortDateLbl) : ''),
            'service_type'     => 'travel',
            'customer_name'    => $paxName !== '' ? $paxName : ($baseForm['customer_name'] ?? ''),
            'phone'            => trim((string) ($p['passenger_phone'] ?? '')) ?: ($baseForm['phone'] ?? ''),
            'route_or_package' => $routeStr,
            'travel_date'      => $dateShow,
            'departure_time'   => $timeShow,
            'pax_or_unit'      => $paxOrUnit,
            'pickup_address'   => $pickup,
            'dropoff_address'  => $dropoff,
            'price_or_dp'      => $priceStr,
            'payment_status'   => $payEnum,
            'notes'            => implode(' | ', $noteParts),
            'follow_up'        => $followUp,
        ]);
    }

    // Beri label Berangkat / Pulang otomatis bila ada 2 form pulang-pergi
    if (count($forms) === 2) {
        $f0Pick = mb_strtolower($forms[0]['pickup_address'], 'UTF-8');
        $f0Drop = mb_strtolower($forms[0]['dropoff_address'], 'UTF-8');
        $f1Pick = mb_strtolower($forms[1]['pickup_address'], 'UTF-8');
        $f1Drop = mb_strtolower($forms[1]['dropoff_address'], 'UTF-8');
        $isRoundTrip = ($f0Pick !== '' && $f1Drop !== '' && (similar_text($f0Pick, $f1Drop) > 10 || similar_text($f0Drop, $f1Pick) > 10))
            || (bool) preg_match('/\buntuk\s+pulang(?:nya)?\b/i', $chatBlob);
        if ($isRoundTrip) {
            $d0 = trim((string) preg_replace('/^Form\s+\d+\s*·?\s*/', '', $forms[0]['label']));
            $d1 = trim((string) preg_replace('/^Form\s+\d+\s*·?\s*/', '', $forms[1]['label']));
            $forms[0]['label'] = 'Form 1 (Berangkat' . ($d0 !== '' ? ': ' . $d0 : '') . ')';
            $forms[1]['label'] = 'Form 2 (Pulang' . ($d1 !== '' ? ': ' . $d1 : '') . ')';
        }
    }

    return $forms;
}

/**
 * Ekstraktor deterministik instan (dipakai sebagai fallback & pengisi awal jika AI melewatkan field).
 *
 * @return array{summary:string, form:array<string,string>, forms:array<int,array<string,string>>}
 */
function wa_ai_summary_fallback_data(array $conv, array $rows, array $baseForm): array
{
    $detForms = wa_ai_summary_extract_deterministic_forms($conv, $rows, $baseForm);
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

    if ($detForms) {
        $cName = trim((string) ($conv['contact_name'] ?: $conv['phone'] ?: 'Kontak'));
        $f0    = $detForms[0];
        $lines = [];
        $lines[] = '📌 *Ringkasan Percakapan (' . count($rows) . ' pesan · ' . count($detForms) . ' form)*';
        $lines[] = '• Pemesan / Tamu: ' . ($f0['customer_name'] ?: $cName)
            . ($f0['phone'] !== '' ? (' (' . $f0['phone'] . ')') : '')
            . ($cName !== '' && $f0['customer_name'] !== '' && strcasecmp($cName, $f0['customer_name']) !== 0 ? (' via WA ' . $cName) : '');
        foreach ($detForms as $idx => $df) {
            $tag = $df['label'] !== '' ? $df['label'] : ('Form ' . ($idx + 1));
            $lines[] = '• *' . $tag . ':* ' . ($df['route_or_package'] ?: ($df['pickup_address'] . ' -> ' . $df['dropoff_address']))
                . ($df['travel_date'] !== '' ? (' | ' . $df['travel_date']) : '')
                . ($df['departure_time'] !== '' ? (' ' . $df['departure_time']) : '')
                . ($df['pax_or_unit'] !== '' ? (' | ' . $df['pax_or_unit']) : '')
                . ($df['price_or_dp'] !== '' ? (' | ' . $df['price_or_dp']) : '');
        }
        if ($f0['notes'] !== '') {
            $lines[] = '• Catatan & Armada: ' . $f0['notes'];
        }
        $lines[] = '➡️ *Tindak Lanjut CS:* ' . $f0['follow_up'];

        return [
            'summary' => implode("\n", $lines),
            'form'    => $f0,
            'forms'   => $detForms,
        ];
    }

    // Tidak ada form terstruktur -> heuristik chat percakapan bebas
    $svc = 'travel';
    $hasTravelCue = (bool) preg_match('/\b(travel|door\s*to\s*door|seat|kursi|jemput|antar|jurusan|rute)\b/i', $blob);
    if (preg_match('/\b(open\s*trip|paket\s*wisata|tour|wisata|city\s*tour|brom[oa]|karimunjawa|dieng|bali|jogja\s*tour)\b/i', $blob)) {
        $svc = 'tour';
    } elseif (preg_match('/\b(sewa|rental|lepas\s*kunci|medium\s*bus|big\s*bus|elf\s*long)\b/i', $blob)
        || (!$hasTravelCue && preg_match('/\b(charter|hiace|innova|avanza)\b/i', $blob))) {
        $svc = 'rental';
    } elseif (!$hasTravelCue) {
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
    if (preg_match('/\b(?:rute|jurusan|paket)\s+([A-Za-z0-9\s\-\>]{4,50})/i', $blob, $mRt)) {
        $candRt = trim((string) preg_replace('/\b(besok|lusa|hari\s+ini|jam|pukul|untuk|\d+\s*(?:orang|pax|seat)).*$/i', '', $mRt[1]));
        if (!wa_ai_summary_is_question_noise($candRt)) {
            $routeOrPkg = $candRt;
        }
    }

    $pickup = '';
    if (preg_match('/\b(?:jemput|penjemputan|dari)\s+(?:di\s+)?([^,|.\n]{3,60})/i', $blob, $mPu)) {
        $candPu = trim((string) preg_replace('/\b(kak|ya|dong|nih|besok|lusa|nanti).*$/i', '', $mPu[1]));
        if (!wa_ai_summary_is_question_noise($candPu)) {
            $pickup = $candPu;
        }
    }
    $dropoff = '';
    if (preg_match('/\b(?:tujuan|antar(?:\s+ke)?|turun(?:\s+di)?|ke)\s+([^,|.\n]{3,60})/i', $blob, $mDo)) {
        $candDo = trim((string) preg_replace('/\b(kak|ya|dong|nih|besok|lusa|jam|pukul|untuk).*$/i', '', $mDo[1]));
        if (!wa_ai_summary_is_question_noise($candDo)) {
            $dropoff = $candDo;
        }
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
    $needReply = is_array($lastRow) && (($lastRow['direction'] ?? '') === 'in');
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
        'forms'   => [$form],
    ];
}

/**
 * Normalisasi hasil JSON AI (mendukung skema multi-form `forms[]` maupun single flat object)
 * serta melengkapi field kosong menggunakan form deterministik yang sejajar index-nya.
 *
 * @return array{summary:string, form:array<string,string>, forms:array<int,array<string,string>>}
 */
function wa_ai_summary_normalize_ai_result(array $d, array $fallback, int $msgCount): array
{
    $fbForms = is_array($fallback['forms'] ?? null) && $fallback['forms']
        ? $fallback['forms']
        : [$fallback['form']];

    $rawForms = [];
    if (!empty($d['forms']) && is_array($d['forms'])) {
        foreach (array_slice($d['forms'], 0, 6) as $item) {
            if (is_array($item)) {
                $rawForms[] = $item;
            }
        }
    } elseif (isset($d['customer_name']) || isset($d['pickup_address']) || isset($d['service_type'])) {
        $rawForms[] = $d;
    }

    $formsOut = [];
    foreach ($rawForms as $idx => $item) {
        $fb = $fbForms[$idx] ?? $fbForms[0];
        $strFld = static function (string $k, string $def = '') use ($item): string {
            $v = trim((string) ($item[$k] ?? ''));
            return $v !== '' ? mb_substr($v, 0, 220, 'UTF-8') : $def;
        };
        $svcAi = strtolower(trim((string) ($item['service_type'] ?? '')));
        $payAi = strtolower(trim((string) ($item['payment_status'] ?? '')));

        $pickup  = $strFld('pickup_address', (string) ($fb['pickup_address'] ?? ''));
        $dropoff = $strFld('dropoff_address', (string) ($fb['dropoff_address'] ?? ''));
        $route   = $strFld('route_or_package', '');
        if ($route === '' || wa_ai_summary_is_question_noise($route)) {
            $fbRt = (string) ($fb['route_or_package'] ?? '');
            if ($fbRt !== '' && !wa_ai_summary_is_question_noise($fbRt)) {
                $route = $fbRt;
            } elseif ($pickup !== '' && $dropoff !== '') {
                $route = wa_ai_summary_short_place($pickup) . ' -> ' . wa_ai_summary_short_place($dropoff);
            } else {
                $route = '';
            }
        }

        $lbl = $strFld('label', (string) ($fb['label'] ?? ''));
        $formsOut[] = [
            'label'            => $lbl,
            'service_type'     => in_array($svcAi, ['travel', 'rental', 'tour', 'other'], true) ? $svcAi : (string) ($fb['service_type'] ?? 'travel'),
            'customer_name'    => $strFld('customer_name', (string) ($fb['customer_name'] ?? '')),
            'phone'            => $strFld('phone', (string) ($fb['phone'] ?? '')),
            'route_or_package' => $route,
            'travel_date'      => $strFld('travel_date', (string) ($fb['travel_date'] ?? '')),
            'departure_time'   => $strFld('departure_time', (string) ($fb['departure_time'] ?? '')),
            'pax_or_unit'      => $strFld('pax_or_unit', (string) ($fb['pax_or_unit'] ?? '')),
            'pickup_address'   => $pickup,
            'dropoff_address'  => $dropoff,
            'price_or_dp'      => $strFld('price_or_dp', (string) ($fb['price_or_dp'] ?? '')),
            'payment_status'   => in_array($payAi, ['belum_bayar', 'dp', 'lunas', 'negosiasi'], true) ? $payAi : (string) ($fb['payment_status'] ?? 'belum_bayar'),
            'notes'            => $strFld('notes', (string) ($fb['notes'] ?? '')),
            'follow_up'        => $strFld('follow_up', (string) ($fb['follow_up'] ?? '')),
        ];
    }

    // Jika parser deterministik menangkap lebih banyak form terpisah (mis. 2 form PP), pastikan tidak ada yang terlewat
    if (count($fbForms) > count($formsOut) && !empty($fbForms[0]['pickup_address']) && !empty($fbForms[0]['dropoff_address'])) {
        for ($i = count($formsOut); $i < count($fbForms); $i++) {
            $formsOut[] = $fbForms[$i];
        }
    }

    if (!$formsOut) {
        $formsOut = $fbForms;
    }

    if (count($formsOut) > 1) {
        foreach ($formsOut as $i => &$fo) {
            if (trim((string) $fo['label']) === '') {
                $fo['label'] = 'Form ' . ($i + 1) . ($fo['travel_date'] !== '' ? (' · ' . $fo['travel_date']) : '');
            }
        }
        unset($fo);
    }

    $summary = (string) ($fallback['summary'] ?? '');
    $bullets = [];
    if (is_array($d['summary_bullets'] ?? null)) {
        foreach (array_slice($d['summary_bullets'], 0, 7) as $b) {
            $bt = trim((string) $b);
            if ($bt !== '') {
                $bullets[] = str_starts_with($bt, '•') || str_starts_with($bt, '-') ? $bt : ('• ' . $bt);
            }
        }
    }
    if ($bullets) {
        $summary = '📌 *Ringkasan AI (' . $msgCount . ' pesan)*' . "\n" . implode("\n", $bullets);
    }

    return [
        'summary' => $summary,
        'form'    => $formsOut[0],
        'forms'   => $formsOut,
    ];
}
