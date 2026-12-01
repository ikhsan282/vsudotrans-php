<?php
/**
 * Engine AI Quick-Fill untuk Form Booking Travel & Rental VSudoTrans.
 *
 * Arsitektur Hybrid Cepat:
 * 1. Pre-fetch master terarah berbasis token/alias/telepon (terisolasi per company_id).
 * 2. Parser deterministik lokal lengkap (tanggal Indo, range sewa, hari, bulan, geo alias/bigram,
 *    normalisasi HP 08xx/628xx, pemisahan BBM vs harga total, alamat multiline WA).
 * 3. LLM opsional via purpose 'fast_json' (prioritas DeepSeek Flash ~0.7s -> Antigravity -low -> 9Router),
 *    dengan merge cerdas antara hasil LLM dan fakta deterministik lokal.
 * 4. Auto-lookup tarif resmi rute Travel/Rental bila harga belum disebutkan user.
 */

require_once __DIR__ . '/transport_helpers.php';
require_once __DIR__ . '/ai.php';

/** Normalisasi nomor HP Indonesia menjadi format digit 628... untuk pencocokan konsisten. */
function _booking_ai_norm_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone);
    if ($digits === '' || strlen($digits) < 8) {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (str_starts_with($digits, '8')) {
        $digits = '62' . $digits;
    }
    return $digits;
}

/** Peta singkatan kota/wilayah umum Indonesia -> kata kunci pencarian kota/kecamatan kanonik. */
function _booking_ai_geo_alias_map(): array
{
    return [
        'jaksel'            => 'jakarta selatan',
        'jakbar'            => 'jakarta barat',
        'jaktim'            => 'jakarta timur',
        'jakut'             => 'jakarta utara',
        'jakpus'            => 'jakarta pusat',
        'jkt'               => 'jakarta',
        'tangsel'           => 'tangerang selatan',
        'bsd city'          => 'serpong tangerang selatan',
        'bsd'               => 'serpong tangerang selatan',
        'bintaro'           => 'pondok aren tangerang selatan',
        'gading serpong'    => 'kelapa dua kabupaten tangerang',
        'alam sutera'       => 'serpong utara tangerang selatan',
        'pantai indah kapuk'=> 'penjaringan jakarta utara',
        'pik'               => 'penjaringan jakarta utara',
        'scbd'              => 'kebayoran baru jakarta selatan',
        'puncak bogor'      => 'cisarua kabupaten bogor',
        'puncak'            => 'cisarua kabupaten bogor',
        'tgr'               => 'tangerang',
        'tng'               => 'tangerang',
        'bdg'               => 'bandung',
        'sby'               => 'surabaya',
        'smg'               => 'semarang',
        'jogja'             => 'yogyakarta',
        'yogya'             => 'yogyakarta',
        'solo'              => 'surakarta',
        'crb'               => 'cirebon',
        'mjl'               => 'majalengka',
        'kng'               => 'kuningan',
        'idr'               => 'indramayu',
        'bks'               => 'bekasi',
        'dpk'               => 'depok',
        'bgr'               => 'bogor',
        'krw'               => 'karawang',
        'pwk'               => 'purwakarta',
        'sbg'               => 'subang',
        'tsm'               => 'tasikmalaya',
        'grt'               => 'garut',
        'cms'               => 'ciamis',
        'skm'               => 'sukabumi',
        'cjr'               => 'cianjur',
        'pwt'               => 'purwokerto',
        'bms'               => 'banyumas',
        'tgl'               => 'tegal',
        'pkl'               => 'pekalongan',
        'soetta'            => 'benda tangerang',
        'cgk'               => 'benda tangerang',
        'halim'             => 'makasar jakarta timur',
    ];
}

/** Ekspansi alias wilayah pada teks lowercase dan hasilkan frasa pencarian bersih. */
function _booking_ai_expand_geo_aliases(string $lower): string
{
    $map     = _booking_ai_geo_alias_map();
    $isPapua = str_contains($lower, 'papua');
    foreach ($map as $abbr => $full) {
        if ($abbr === 'tgl' || $abbr === 'pkl') {
            // Hindari bentrok dengan kata 'tgl 10' atau 'pkl 08.00'
            continue;
        }
        if ($isPapua && ($abbr === 'puncak' || $abbr === 'puncak bogor')) {
            continue;
        }
        $lower = preg_replace('/\b' . preg_quote($abbr, '/') . '\b/u', $full, $lower) ?? $lower;
    }
    // Normalisasi 'kab ' / 'kab.' sebelum nama wilayah
    $lower = preg_replace('/\bkab\.?\s+/u', 'kabupaten ', $lower) ?? $lower;
    // "jakarta" berdiri sendiri (bukan diikuti pusat/barat/selatan/timur/utara) -> default ke Jakarta Pusat
    $lower = preg_replace('/\bjakarta\b(?!\s+(?:pusat|barat|selatan|timur|utara)\b)/u', 'jakarta pusat', $lower) ?? $lower;
    return trim((string) preg_replace('/\s+/u', ' ', $lower));
}

/** Bersihkan prefiks administrasi wilayah untuk pencocokan nama kota/kabupaten. */
function _booking_ai_clean_geo_name(string $name): string
{
    $s = mb_strtolower(trim($name), 'UTF-8');
    $s = preg_replace('/^(?:kota\s+adm\.?|kota\s+administrasi|kota|kabupaten|kab\.?)\s+/u', '', $s) ?? $s;
    return trim((string) preg_replace('/\s+/u', ' ', $s));
}

/** Kata arah/umum yang tidak boleh memicu query SQL LIKE tunggal tanpa konteks bigram. */
function _booking_ai_generic_geo_words(): array
{
    return [
        'barat' => true, 'timur' => true, 'utara' => true, 'selatan' => true, 'pusat' => true, 'tengah' => true,
        'baru' => true, 'lama' => true, 'kota' => true, 'kabupaten' => true, 'raya' => true, 'indah' => true,
        'jaya' => true, 'harapan' => true, 'mandiri' => true, 'sejahtera' => true, 'karya' => true,
        'merdeka' => true, 'sudirman' => true, 'permai' => true, 'sakura' => true, 'blok' => true,
        'nomor' => true, 'komplek' => true, 'perum' => true, 'perumahan' => true, 'apartemen' => true,
    ];
}

/** Bersihkan emoji, simbol dekoratif, bullet, dan markdown di awal baris template WA. */
function _booking_ai_clean_line_prefix(string $line): string
{
    $s = trim($line);
    $s = preg_replace('/^[\s\x{200D}\x{FE0E}\x{FE0F}\p{So}\p{Sk}\p{Cf}\p{Mn}\*\•\▪\▸\➤\►\|]+/u', '', $s) ?? $s;
    return trim($s);
}

/**
 * Bersihkan boilerplate template form WA (URL, garis pemisah, blok NOTE/disclaimer syarat, salam penutup)
 * agar kata seperti "travel carter" di dalam disclaimer tidak membajak kategori/lokasi.
 */
function _booking_ai_strip_boilerplate(string $raw): string
{
    $raw   = str_replace(["\r\n", "\r"], "\n", $raw);
    $lines = explode("\n", $raw);
    $kept  = [];
    $skipNoteBlock = false;

    foreach ($lines as $idx => $line) {
        $clean = _booking_ai_clean_line_prefix($line);
        // Hapus markdown link / URL mentah
        $clean = preg_replace('/\[[^\]]*\]\((?:https?:\/\/|www\.)[^)]+\)/iu', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(?:https?:\/\/|www\.)\S+/iu', ' ', $clean) ?? $clean;
        $clean = trim((string) preg_replace('/[*`]+/', '', $clean));

        if ($clean === '' || preg_match('/^[━─═\-_*~.=]{4,}$/u', $clean)) {
            if ($skipNoteBlock) {
                $skipNoteBlock = false;
            }
            continue;
        }
        // Deteksi blok NOTE / CATATAN yang diikuti syarat bernomor ("1. Jika ...")
        if (preg_match('/^(?:note|catatan|syarat|ketentuan)\s*:\s*$/iu', $clean)) {
            $nextClean = isset($lines[$idx + 1]) ? _booking_ai_clean_line_prefix((string) $lines[$idx + 1]) : '';
            if (preg_match('/^(?:\d+\.|•|-|\*)\s*jika\b/iu', $nextClean)) {
                $skipNoteBlock = true;
                continue;
            }
        }
        if ($skipNoteBlock) {
            if (preg_match('/^(?:\d+\.|•|-|\*|jika\b|terima\s+kasih\b)/iu', $clean)) {
                continue;
            }
            $skipNoteBlock = false;
        }
        if (preg_match('/^\d+\.\s*(?:jika\b|harap\b|apabila\b|disarankan\b)/iu', $clean)) {
            continue;
        }
        if (preg_match('/^(?:terima\s+kasih|thank\s+you|wassalam|salam)\b[\s.!]*$/iu', $clean)) {
            continue;
        }
        $kept[] = $clean;
    }

    $res = trim(implode("\n", $kept));
    return $res !== '' ? $res : trim($raw);
}

/**
 * Resolve nama kota & kecamatan hasil inferensi geografis AI secara langsung ke tabel `cities` & `districts`.
 *
 * @return array{city_id:int,city_name:string,district_id:int,district_name:string,province_id:int}
 */
function _booking_ai_resolve_geo_by_name(string $cityName, string $distName = '', array $routeCityIds = []): array
{
    $out = ['city_id' => 0, 'city_name' => '', 'district_id' => 0, 'district_name' => '', 'province_id' => 0];
    $db  = db();

    $cityRaw = trim($cityName);
    if ($cityRaw !== '') {
        $cityExp   = _booking_ai_expand_geo_aliases(mb_strtolower($cityRaw, 'UTF-8'));
        $cityClean = _booking_ai_clean_geo_name($cityExp);
        if (mb_strlen($cityClean, 'UTF-8') >= 3) {
            $like = '%' . $cityClean . '%';
            $st   = $db->prepare('SELECT id, name, province_id FROM cities WHERE name LIKE ? ORDER BY LENGTH(name) ASC LIMIT 12');
            $st->bind_param('s', $like);
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();

            $wantKab   = (bool) preg_match('/\bkab(?:upaten)?\b/iu', $cityExp);
            $bestScore = -999;
            foreach ($rows as $r) {
                $rId    = (int) $r['id'];
                $rName  = (string) $r['name'];
                $rLow   = mb_strtolower(trim($rName), 'UTF-8');
                $rClean = _booking_ai_clean_geo_name($rLow);
                $sc     = 0;
                if ($rClean === $cityClean) {
                    $sc += 80;
                } elseif (str_contains($rClean, $cityClean)) {
                    $sc += 25;
                }
                $isKab = str_starts_with($rLow, 'kabupaten ') || str_starts_with($rLow, 'kab.');
                if ($wantKab) {
                    $sc += $isKab ? 30 : -15;
                } else {
                    $sc += $isKab ? -5 : 20;
                }
                if (!empty($routeCityIds[$rId])) {
                    $sc += 12;
                }
                if ($sc > $bestScore) {
                    $bestScore          = $sc;
                    $out['city_id']     = $rId;
                    $out['city_name']   = $rName;
                    $out['province_id'] = (int) ($r['province_id'] ?? 0);
                }
            }
        }
    }

    $distClean = trim((string) preg_replace('/^(?:kec(?:amatan)?\.?\s+)/iu', '', trim($distName)));
    $cityCleanResolved = $out['city_name'] !== '' ? _booking_ai_clean_geo_name($out['city_name']) : '';
    if ($distClean !== '' && mb_strlen($distClean, 'UTF-8') >= 3
        && ($cityCleanResolved === '' || mb_strtolower($distClean, 'UTF-8') !== $cityCleanResolved)) {
        $dLow  = mb_strtolower($distClean, 'UTF-8');
        $dLike = '%' . $dLow . '%';
        if ($out['city_id'] > 0) {
            $stD = $db->prepare(
                'SELECT id, name, city_id, province_id FROM districts WHERE city_id = ? AND (LOWER(name) = ? OR name LIKE ?)
                  ORDER BY CASE WHEN LOWER(name) = ? THEN 0 ELSE 1 END, LENGTH(name) ASC LIMIT 1'
            );
            $stD->bind_param('isss', $out['city_id'], $dLow, $dLike, $dLow);
            $stD->execute();
            $dRow = $stD->get_result()->fetch_assoc();
            $stD->close();
            if ($dRow) {
                $out['district_id']   = (int) $dRow['id'];
                $out['district_name'] = (string) $dRow['name'];
                if ((int) ($dRow['province_id'] ?? 0) > 0) {
                    $out['province_id'] = (int) $dRow['province_id'];
                }
            }
        } else {
            $stD = $db->prepare(
                'SELECT d.id, d.name, d.city_id, d.province_id, c.name AS city_name
                   FROM districts d LEFT JOIN cities c ON c.id = d.city_id
                  WHERE LOWER(d.name) = ? OR d.name LIKE ?
                  ORDER BY CASE WHEN LOWER(d.name) = ? THEN 0 ELSE 1 END, LENGTH(d.name) ASC LIMIT 1'
            );
            $stD->bind_param('sss', $dLow, $dLike, $dLow);
            $stD->execute();
            $dRow = $stD->get_result()->fetch_assoc();
            $stD->close();
            if ($dRow) {
                $out['district_id']   = (int) $dRow['id'];
                $out['district_name'] = (string) $dRow['name'];
                $out['city_id']       = (int) ($dRow['city_id'] ?? 0);
                $out['city_name']     = (string) ($dRow['city_name'] ?? '');
                $out['province_id']   = (int) ($dRow['province_id'] ?? 0);
            }
        }
    }

    return $out;
}

/** Ambil token kata kunci, bigram lokasi, nomor telepon, dan plat nomor dari teks user. */
function _booking_ai_extract_tokens(string $raw, string $geoPriorityText = ''): array
{
    $stop = [
        'yang', 'dan', 'atau', 'untuk', 'dengan', 'dari', 'pada', 'jam', 'pukul', 'pkl',
        'pagi', 'siang', 'sore', 'malam', 'malem', 'dini', 'hari', 'ini', 'besok', 'bsk', 'lusa',
        'depan', 'nanti', 'minggu', 'tgl', 'tanggal', 'bulan', 'tahun', 'sewa', 'travel', 'rental',
        'mobil', 'unit', 'armada', 'jemput', 'penjemputan', 'antar', 'pengantaran', 'tujuan', 'asal',
        'alamat', 'jalan', 'jln', 'gang', 'komplek', 'perum', 'nomor', 'no', 'dekat', 'samping', 'depan',
        'harga', 'tarif', 'total', 'ongkos', 'biaya', 'deal', 'net', 'nett', 'bayar', 'dp', 'lunas',
        'bbm', 'bensin', 'solar', 'include', 'termasuk', 'exclude', 'belum', 'kursi', 'orang', 'org',
        'pax', 'seat', 'penumpang', 'pemesan', 'pelanggan', 'customer', 'cust', 'nama', 'atas',
        'telp', 'tlp', 'hp', 'wa', 'whatsapp', 'catatan', 'ket', 'keterangan', 'note',
        'reguler', 'carter', 'drop', 'paket', 'dokumen', 'barang', 'hewan', 'kirim', 'pesan', 'booking',
        'order', 'mau', 'ingin', 'butuh', 'minta', 'tolong', 'mohon', 'bantu', 'halo', 'hallo', 'hai',
        'kak', 'min', 'admin', 'bos', 'pak', 'bapak', 'ibu', 'mas', 'mba', 'mbak', 'bang', 'selamat',
        'rp', 'idr', 'ribu', 'juta', 'sampai', 'menuju', 'ke', 'di', 'via', 'cabang', 'kantor',
        'form', 'pemesanan', 'tiket', 'door', 'bawaan', 'jumlah', 'berangkat', 'terima', 'kasih',
        'senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu', 'ahad',
        'januari', 'februari', 'pebruari', 'maret', 'april', 'mei', 'juni', 'juli', 'agustus',
        'september', 'oktober', 'november', 'nopember', 'desember',
        'jan', 'feb', 'peb', 'mar', 'apr', 'jun', 'jul', 'agu', 'agst', 'agt', 'sep', 'sept',
        'okt', 'nov', 'nop', 'des',
    ];
    $stopMap           = array_flip($stop);
    $nonStopBigramStop = array_flip(array_diff($stop, ['barat', 'timur', 'utara', 'selatan', 'pusat', 'tengah', 'baru', 'lama']));

    $words   = [];
    $bigrams = [];
    $scanChunk = static function (string $txt) use ($stopMap, $nonStopBigramStop, &$words, &$bigrams): void {
        if (trim($txt) === '') {
            return;
        }
        $expanded = _booking_ai_expand_geo_aliases(mb_strtolower($txt, 'UTF-8'));
        $cleaned  = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $expanded) ?? $expanded;
        $parts    = preg_split('/\s+/u', trim($cleaned)) ?: [];

        foreach ($parts as $w) {
            if (mb_strlen($w, 'UTF-8') < 3 || preg_match('/^\d+$/', $w) || isset($stopMap[$w])) {
                continue;
            }
            $words[$w] = true;
        }

        $prev = '';
        foreach ($parts as $tok) {
            if (mb_strlen($tok, 'UTF-8') < 2 || preg_match('/^\d+$/', $tok) || isset($nonStopBigramStop[$tok])) {
                $prev = '';
                continue;
            }
            if ($prev !== '' && $prev !== $tok) {
                $bigrams[$prev . ' ' . $tok] = true;
            }
            $prev = $tok;
        }
    };

    // Prioritaskan token & bigram dari klausa alamat/lokasi lebih dulu sebelum sisa teks
    $scanChunk($geoPriorityText);
    $scanChunk($raw);

    // Ekstrak nomor HP
    $phones = [];
    if (preg_match_all('/(?:(?:\+62|62|0)8[0-9]{1,3}(?:[\s.-]?[0-9]{2,5}){2,3})/u', $raw, $pm)) {
        foreach ($pm[0] as $p) {
            $norm = _booking_ai_norm_phone($p);
            if ($norm !== '') {
                $phones[$norm] = true;
            }
        }
    }

    // Ekstrak kandidat plat nomor kendaraan (cth: B 1234 ABC / B1234ABC / F 123 XY)
    $plates = [];
    if (preg_match_all('/\b([A-Z]{1,2}\s?\d{1,4}\s?[A-Z]{1,3})\b/i', $raw, $plm)) {
        foreach ($plm[1] as $pl) {
            $pNorm = strtoupper((string) preg_replace('/\s+/', '', $pl));
            if (strlen($pNorm) >= 4) {
                $plates[$pNorm] = true;
            }
        }
    }

    return [
        'words'   => array_slice(array_keys($words), 0, 28),
        'bigrams' => array_slice(array_keys($bigrams), 0, 24),
        'phones'  => array_keys($phones),
        'plates'  => array_keys($plates),
    ];
}

/** Konversi angka + satuan ("1.2jt", "350rb", "1,5 juta", "200.000", "250k") menjadi float Rupiah. */
function _booking_ai_parse_amount_expr(string $numStr, string $unit = ''): float
{
    $u = mb_strtolower(trim($unit), 'UTF-8');
    $s = trim($numStr);
    if ($s === '') {
        return 0.0;
    }

    if ($u !== '') {
        // Jika satuan disebutkan eksplisit (jt/juta/rb/ribu/k): "1,5" atau "1.5" = desimal
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $s)) {
            $val = (float) str_replace('.', '', $s);
        } else {
            $val = (float) str_replace(',', '.', preg_replace('/(?<=\d)\.(?=\d{3}\b)/', '', $s));
        }
        if (in_array($u, ['jt', 'juta'], true)) {
            return $val * 1000000.0;
        }
        if (in_array($u, ['rb', 'ribu', 'k'], true)) {
            return $val * 1000.0;
        }
        return $val;
    }

    // Tanpa satuan: "1.200.000" / "350.000" / "1,200,000" -> buang pemisah ribuan
    $clean = preg_replace('/[.,](?=\d{3}(?:\D|$))/', '', $s) ?? $s;
    $clean = str_replace(',', '.', $clean);
    return (float) $clean;
}

/** Peta nama bulan Indonesia ke angka 1..12. */
function _booking_ai_month_map(): array
{
    return [
        'jan' => 1, 'januari' => 1,
        'feb' => 2, 'februari' => 2, 'peb' => 2, 'pebruari' => 2,
        'mar' => 3, 'maret' => 3,
        'apr' => 4, 'april' => 4,
        'mei' => 5,
        'jun' => 6, 'juni' => 6,
        'jul' => 7, 'juli' => 7,
        'agu' => 8, 'agst' => 8, 'agt' => 8, 'agustus' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9,
        'okt' => 10, 'oktober' => 10,
        'nov' => 11, 'nop' => 11, 'november' => 11, 'nopember' => 11,
        'des' => 12, 'desember' => 12,
    ];
}

/** Validasi tanggal Y-m-d dalam rentang aman (H-1 hingga H+180 dari $todayYmd). */
function _booking_ai_is_valid_date_window(string $ymd, string $todayYmd): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
        return false;
    }
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return false;
    }
    $ts    = strtotime($ymd . ' 00:00:00');
    $today = strtotime($todayYmd . ' 00:00:00');
    if ($ts === false || $today === false) {
        return false;
    }
    $minTs = strtotime('-1 day', $today);
    $maxTs = strtotime('+180 days', $today);
    return $ts >= $minTs && $ts <= $maxTs;
}

/** Resolve tanggal dari (day, month, optional year) dengan rollover tahun otomatis jika bulan sudah lewat. */
function _booking_ai_resolve_dmy(int $d, int $m, ?int $y, string $todayYmd): string
{
    if ($d < 1 || $d > 31 || $m < 1 || $m > 12) {
        return '';
    }
    $todayTs   = strtotime($todayYmd . ' 00:00:00');
    $baseYear  = (int) date('Y', $todayTs);
    if ($y !== null && $y >= 0 && $y < 100) {
        $y += 2000;
    }
    $year = ($y !== null && $y >= 2024 && $y <= 2035) ? $y : $baseYear;
    if (!checkdate($m, $d, $year)) {
        return '';
    }
    $cand = sprintf('%04d-%02d-%02d', $year, $m, $d);
    if ($y === null) {
        // Jika tanggal di bulan tsb sudah lebih dari 7 hari lalu, kemungkinan mengacu tahun depan (misal Des -> Jan)
        $minPast = date('Y-m-d', strtotime('-7 days', $todayTs));
        if ($cand < $minPast && checkdate($m, $d, $year + 1)) {
            $candNext = sprintf('%04d-%02d-%02d', $year + 1, $m, $d);
            if (_booking_ai_is_valid_date_window($candNext, $todayYmd)) {
                return $candNext;
            }
        }
    }
    return _booking_ai_is_valid_date_window($cand, $todayYmd) ? $cand : '';
}

/** Parser tanggal & jam deterministik lengkap untuk bahasa Indonesia. */
function _booking_ai_parse_dates_and_time(string $raw, string $mode, string $todayYmd): array
{
    $out     = [];
    $qLower  = mb_strtolower($raw, 'UTF-8');
    $todayTs = strtotime($todayYmd . ' 00:00:00');
    $months  = _booking_ai_month_map();
    $monRe   = implode('|', array_map(static fn (string $k): string => preg_quote($k, '/'), array_keys($months)));

    $start = '';
    $end   = '';

    // 1. Cek range tanggal dengan nama bulan beda atau sama: "10-12 Des 2026", "10 s/d 12 Des", "30 Des - 2 Jan"
    if (preg_match('/\b(\d{1,2})\s*(?:-|–|s\/?d|sampai(?:\s+dengan)?|hingga)\s*(\d{1,2})\s+(' . $monRe . ')(?:\s+(\d{4}))?\b/iu', $qLower, $rm)) {
        $mon = $months[mb_strtolower($rm[3], 'UTF-8')] ?? 0;
        $yr  = !empty($rm[4]) ? (int) $rm[4] : null;
        $s1  = _booking_ai_resolve_dmy((int) $rm[1], $mon, $yr, $todayYmd);
        $e1  = _booking_ai_resolve_dmy((int) $rm[2], $mon, $yr, $todayYmd);
        if ($s1 !== '') {
            $start = $s1;
            if ($e1 !== '' && $e1 >= $s1) {
                $end = $e1;
            }
        }
    } elseif (preg_match('/\b(\d{1,2})\s+(' . $monRe . ')(?:\s+(\d{4}))?\s*(?:-|–|s\/?d|sampai(?:\s+dengan)?|hingga)\s*(\d{1,2})\s+(' . $monRe . ')(?:\s+(\d{4}))?\b/iu', $qLower, $rm2)) {
        $m1 = $months[mb_strtolower($rm2[2], 'UTF-8')] ?? 0;
        $y1 = !empty($rm2[3]) ? (int) $rm2[3] : null;
        $m2 = $months[mb_strtolower($rm2[5], 'UTF-8')] ?? 0;
        $y2 = !empty($rm2[6]) ? (int) $rm2[6] : $y1;
        $s1 = _booking_ai_resolve_dmy((int) $rm2[1], $m1, $y1, $todayYmd);
        $e1 = _booking_ai_resolve_dmy((int) $rm2[4], $m2, $y2, $todayYmd);
        if ($s1 !== '') {
            $start = $s1;
            if ($e1 !== '' && $e1 >= $s1) {
                $end = $e1;
            }
        }
    }

    // 2. Cek tanggal numerik atau format ISO / slash
    if ($start === '') {
        if (preg_match_all('/\b(\d{4}-\d{2}-\d{2})\b/', $raw, $isoM)) {
            $validIso = [];
            foreach ($isoM[1] as $dStr) {
                if (_booking_ai_is_valid_date_window($dStr, $todayYmd)) {
                    $validIso[] = $dStr;
                }
            }
            if (!empty($validIso)) {
                $start = $validIso[0];
                if (isset($validIso[1]) && $validIso[1] >= $start) {
                    $end = $validIso[1];
                }
            }
        }
    }

    // 3. Cek nama bulan tunggal ("5 Des", "15 Maret 2027", "tgl 20 Des")
    if ($start === '' && preg_match_all('/\b(\d{1,2})\s+(' . $monRe . ')(?:\s+(\d{2,4}))?\b/iu', $qLower, $dm)) {
        $validM = [];
        foreach ($dm[1] as $idx => $dayStr) {
            $mon = $months[mb_strtolower($dm[2][$idx], 'UTF-8')] ?? 0;
            $yr  = !empty($dm[3][$idx]) ? (int) $dm[3][$idx] : null;
            $res = _booking_ai_resolve_dmy((int) $dayStr, $mon, $yr, $todayYmd);
            if ($res !== '') {
                $validM[] = $res;
            }
        }
        if (!empty($validM)) {
            $start = $validM[0];
            if (isset($validM[1]) && $validM[1] >= $start) {
                $end = $validM[1];
            }
        }
    }

    // 4. Cek DD/MM/YYYY atau DD-MM-YYYY atau DD/MM
    if ($start === '' && preg_match_all('/\b(\d{1,2})[\/\-](\d{1,2})(?:[\/\-](\d{2,4}))?\b/', $raw, $slm)) {
        $validSl = [];
        foreach ($slm[1] as $idx => $dStr) {
            $yr  = !empty($slm[3][$idx]) ? (int) $slm[3][$idx] : null;
            $res = _booking_ai_resolve_dmy((int) $dStr, (int) $slm[2][$idx], $yr, $todayYmd);
            if ($res !== '') {
                $validSl[] = $res;
            }
        }
        if (!empty($validSl)) {
            $start = $validSl[0];
            if (isset($validSl[1]) && $validSl[1] >= $start) {
                $end = $validSl[1];
            }
        }
    }

    // 5. Cek "hari ini", "besok", "lusa"
    if ($start === '') {
        if (preg_match('/\b(?:hari\s+ini|hr\s+ini|skrg|sekarang)\b/u', $qLower)) {
            $start = $todayYmd;
        } elseif (preg_match('/\b(?:besok|bsk)\b/u', $qLower)) {
            $start = date('Y-m-d', strtotime('+1 day', $todayTs));
        } elseif (preg_match('/\blusa\b/u', $qLower)) {
            $start = date('Y-m-d', strtotime('+2 days', $todayTs));
        }
    }

    // 6. Cek nama hari Indonesia ("Senin depan", "Jumat nanti", "Sabtu") - hindari "2 minggu" / "seminggu"
    $qForWeekday = preg_replace('/\b(?:\d{1,2}|se)\s*minggu\b/u', ' ', $qLower) ?? $qLower;
    if ($start === '' && preg_match('/\b(senin|selasa|rabu|kamis|jumat|jum\'at|sabtu|minggu|ahad)(?:\s+(minggu\s+depan|depan|nanti|ini))?\b/u', $qForWeekday, $wm)) {
        $dayMap = [
            'senin' => 1, 'selasa' => 2, 'rabu' => 3, 'kamis' => 4,
            'jumat' => 5, "jum'at" => 5, 'sabtu' => 6, 'minggu' => 7, 'ahad' => 7,
        ];
        $targetIso = $dayMap[$wm[1]] ?? 0;
        if ($targetIso > 0) {
            $todayIso = (int) date('N', $todayTs);
            $diff     = ($targetIso - $todayIso + 7) % 7;
            $mod      = trim((string) ($wm[2] ?? ''));
            if ($diff === 0 && $mod !== 'ini') {
                $diff = 7;
            } elseif ($mod === 'minggu depan') {
                // "minggu depan": pastikan lompat ke pekan kalender berikutnya bila diff masih pekan ini
                if ($todayIso <= $targetIso && $diff < 7) {
                    $diff += 7;
                }
            }
            $start = date('Y-m-d', strtotime('+' . $diff . ' days', $todayTs));
        }
    }

    // 7. Durasi sewa ("3 hari", "seminggu", "2 minggu")
    $durationDays = 0;
    if (preg_match('/\b(\d{1,2})\s*hari\b/u', $qLower, $hd)) {
        $dVal = (int) $hd[1];
        if ($dVal >= 1 && $dVal <= 90) {
            $durationDays = $dVal;
        }
    } elseif (preg_match('/\b(?:se|1)\s*minggu\b/u', $qLower)) {
        $durationDays = 7;
    } elseif (preg_match('/\b(\d{1,2})\s*minggu\b/u', $qLower, $wm2)) {
        $durationDays = max(1, min(90, ((int) $wm2[1]) * 7));
    }

    if ($start !== '') {
        if ($mode === 'rental') {
            $out['start_date'] = $start;
            if ($end !== '' && $end >= $start) {
                $out['end_date'] = $end;
            } elseif ($durationDays > 0) {
                $out['end_date'] = date('Y-m-d', strtotime('+' . max(0, $durationDays - 1) . ' days', strtotime($start)));
            } else {
                $out['end_date'] = $start;
            }
            $calcDays = (int) round((strtotime($out['end_date']) - strtotime($out['start_date'])) / 86400) + 1;
            if ($calcDays >= 1) {
                $out['duration_days'] = $calcDays;
            }
        } else {
            $out['date'] = $start;
        }
    }

    // 8. Parsing Jam ("jam 08.00", "Jam: 06.30", "pkl 14:30", "jam 7 malam", "09.00 wib", "jam 2 siang")
    if (preg_match('/\b(?:jam|pukul|pkl)\s*[:=\-]?\s*(\d{1,2})(?:[:.](\d{2}))?\s*(pagi|siang|sore|malam|malem|dini\s*hari|wib|wita|wit)?\b/iu', $qLower, $tm)) {
        $hh  = (int) $tm[1];
        $mm  = isset($tm[2]) && $tm[2] !== '' ? (int) $tm[2] : 0;
        $amp = trim((string) ($tm[3] ?? ''));
        if (in_array($amp, ['sore', 'malam', 'malem'], true) && $hh >= 1 && $hh <= 11) {
            $hh += 12;
        } elseif ($amp === 'siang' && $hh >= 1 && $hh <= 4) {
            $hh += 12;
        } elseif ($amp === 'pagi' && $hh === 12) {
            $hh = 0;
        }
        if ($hh >= 0 && $hh <= 23 && $mm >= 0 && $mm <= 59) {
            $out['time'] = sprintf('%02d:%02d', $hh, $mm);
        }
    } elseif (preg_match('/\b([01]?\d|2[0-3]):([0-5]\d)(?:\s*(?:wib|wita|wit))?\b/i', $qLower, $tm2)) {
        $out['time'] = sprintf('%02d:%02d', (int) $tm2[1], (int) $tm2[2]);
    } elseif (preg_match('/\b([01]?\d|2[0-3])\.([0-5]\d)\s*(pagi|siang|sore|malam|malem|wib|wita|wit)\b/i', $qLower, $tm3)) {
        $hh  = (int) $tm3[1];
        $mm  = (int) $tm3[2];
        $amp = strtolower(trim((string) ($tm3[3] ?? '')));
        if (in_array($amp, ['sore', 'malam', 'malem'], true) && $hh >= 1 && $hh <= 11) {
            $hh += 12;
        } elseif ($amp === 'siang' && $hh >= 1 && $hh <= 4) {
            $hh += 12;
        } elseif ($amp === 'pagi' && $hh === 12) {
            $hh = 0;
        }
        $out['time'] = sprintf('%02d:%02d', $hh, $mm);
    }

    return $out;
}

/** Ekstrak kandidat nama & nomor HP pelanggan baru dari berbagai pola chat/template WA. */
function _booking_ai_extract_new_passenger(string $raw): array
{
    $raw   = _booking_ai_strip_boilerplate($raw);
    $phone = '';
    if (preg_match('/(?:(?:\+62|62|0)8[0-9]{1,3}(?:[\s.-]?[0-9]{2,5}){2,3})/u', $raw, $pm)) {
        $phone = _booking_ai_norm_phone($pm[0]);
    }

    $nonName = array_flip([
        'travel', 'rental', 'sewa', 'mobil', 'reguler', 'carter', 'drop', 'paket', 'dokumen', 'barang', 'hewan',
        'jakarta', 'jaksel', 'jaktim', 'jakbar', 'jakut', 'jakpus', 'tangerang', 'tangsel', 'pamulang',
        'bandung', 'cirebon', 'majalengka', 'kuningan', 'indramayu', 'bekasi', 'depok', 'bogor', 'karawang',
        'semarang', 'surabaya', 'yogyakarta', 'jogja', 'solo', 'hiace', 'elf', 'avanza', 'innova', 'brio',
        'besok', 'lusa', 'hari', 'ini', 'jam', 'pukul', 'tgl', 'tanggal', 'alamat', 'jemput', 'antar', 'tujuan',
        'bbm', 'total', 'harga', 'include', 'termasuk', 'cabang', 'kantor', 'orang', 'kursi', 'pax',
        'mau', 'ingin', 'butuh', 'minta', 'tolong', 'mohon', 'bantu', 'pesan', 'booking', 'order', 'tanya',
        'cek', 'info', 'ada', 'bisa', 'saya', 'aku', 'kami', 'kita', 'min', 'admin', 'bos', 'kak', 'halo', 'hai',
        'selamat', 'pagi', 'siang', 'sore', 'malam', 'apa', 'kabar', 'tes', 'test', 'coba', 'kirim', 'titip',
        'naik', 'turun', 'berangkat', 'pulang', 'pergi', 'lewat', 'via', 'untuk', 'buat', 'dari', 'yang',
        'sudah', 'belum', 'dong', 'ya', 'yah', 'nih', 'sih',
    ]);

    $cleanName = static function (string $cand) use ($nonName): string {
        // Potong sebelum nomor telepon / pemisah / kata kunci field
        $cand = preg_split('/(?:(?:\+62|62|0)8\d|\r|\n|,|;|\||\/|\(|\b(?:dari|ke|tgl|tanggal|jam|pukul|pkl|jemput|antar|tujuan|asal|alamat|hp|wa|telp|no\b|bbm|harga|total|sewa|travel|rental)\b)/iu', $cand)[0] ?? $cand;
        $cand = trim((string) preg_replace('/^[\s:\-=.]+|[\s:\-=.]+$/u', '', $cand));
        $cand = trim((string) preg_replace('/\s+/u', ' ', $cand));
        if (mb_strlen($cand, 'UTF-8') < 2 || mb_strlen($cand, 'UTF-8') > 45 || preg_match('/\d/', $cand)) {
            return '';
        }
        $words = preg_split('/\s+/u', $cand) ?: [];
        if (count($words) > 4) {
            return '';
        }
        foreach ($words as $w) {
            if (isset($nonName[mb_strtolower($w, 'UTF-8')])) {
                return '';
            }
        }
        return ucwords(mb_strtolower($cand, 'UTF-8'));
    };

    $name = '';
    // Pola 1: label eksplisit ("Nama: Budi Santoso", "a/n Siti Rahayu", "Penumpang - Agus") - wajib spasi atau pemisah setelah label
    if (preg_match('/\b(?:nama(?:\s+penumpang|\s+pemesan)?|a\.?\s*n\.?|atas\s+nama|penumpang|pemesan|pelanggan|cust(?:omer)?)(?:\s*[:=\-]\s*|\s+)([^\r\n,;|\/\(]+)/iu', $raw, $nm)) {
        $name = $cleanName($nm[1]);
    }
    // Pola 2: sapaan/kehormatan ("Pak Budi Santoso", "Ibu Dewi", "Kak Rina") - wajib huruf awal nama Kapital
    if ($name === '' && preg_match('/\b(?:[Pp]ak|[Bb]apak|[Ii]bu|[Bb]u|[Mm]as|[Mm]ba|[Mm]bak|[Kk]ak|[Bb]ang|[Oo]m|[Tt]ante|[Tt]n|[Nn]y|[Ss]dri?)\.?\s+([A-Z][a-zA-Z.\'\-]*(?:\s+[A-Z][a-zA-Z.\'\-]*){0,2})\b/u', $raw, $nm2)) {
        $name = $cleanName($nm2[1]);
    }
    // Pola 3: nama tepat sebelum atau sesudah nomor HP ("Andi Wijaya 08123456789" / "08123456789 - Andi Wijaya")
    if ($name === '' && $phone !== '') {
        if (preg_match('/(?:^|[\n,|])\s*([A-Za-z][A-Za-z.\'\-]*(?:\s+[A-Za-z][A-Za-z.\'\-]*){0,2})\s*[-–:|]?\s*(?:(?:\+62|62|0)8\d)/um', $raw, $nm3)) {
            $name = $cleanName($nm3[1]);
        } elseif (preg_match('/(?:(?:\+62|62|0)8[0-9\s.\-]{7,16})\s*(?:\(|[-–:|]|\s)+([A-Za-z][A-Za-z.\'\-]*(?:\s+[A-Za-z][A-Za-z.\'\-]*){0,2})/u', $raw, $nm4)) {
            $name = $cleanName($nm4[1]);
        }
    }

    return ['name' => $name, 'phone' => $phone];
}

/**
 * Muat kandidat master terfokus per company_id agar akurasi tinggi dan query tetap ringan (<20ms).
 * @return array{branches:array,categories:array,vehicles:array,passengers:array,cities:array,districts:array,route_city_ids:array,district_to_city:array,city_to_province:array}
 */
function _booking_ai_load_masters(int $cid, string $mode, string $raw, array $tokens): array
{
    $db = db();
    $branches   = opts_branches($cid);
    $categories = opts_categories($cid, [], 200, $mode);
    $vehicles   = opts_vehicles($cid, [], 100);
    $passengers = opts_passengers($cid, [], 40);

    // Perluas penumpang via nomor HP (tahan hingga ratusan ribu data pelanggan)
    $existingPaxIds = [];
    foreach ($passengers as $p) {
        $existingPaxIds[(int) $p['id']] = true;
    }
    foreach ($tokens['phones'] as $normPhone) {
        $suffix = substr($normPhone, -8);
        if (strlen($suffix) < 7) {
            continue;
        }
        $likeSuffix = '%' . $suffix . '%';
        $st = $db->prepare(
            "SELECT id, CONCAT(name, IF(COALESCE(phone_number,'')='', '', CONCAT(' - ', phone_number))) AS name
               FROM passengers
              WHERE company_id = ? AND COALESCE(phone_number,'') <> ''
                AND REPLACE(REPLACE(REPLACE(REPLACE(phone_number, '-', ''), ' ', ''), '.', ''), '+', '') LIKE ?
              LIMIT 10"
        );
        $st->bind_param('is', $cid, $likeSuffix);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $pid = (int) $r['id'];
            if (!isset($existingPaxIds[$pid])) {
                $existingPaxIds[$pid] = true;
                $passengers[] = $r;
            }
        }
        $st->close();
    }

    // Perluas penumpang via token nama bermakna (maks 6 token terawal yang bukan geo umum)
    foreach (array_slice($tokens['words'], 0, 6) as $tok) {
        if (mb_strlen($tok, 'UTF-8') < 3) {
            continue;
        }
        $like = '%' . $tok . '%';
        $st = $db->prepare(
            "SELECT id, CONCAT(name, IF(COALESCE(phone_number,'')='', '', CONCAT(' - ', phone_number))) AS name
               FROM passengers
              WHERE company_id = ? AND name LIKE ?
              LIMIT 10"
        );
        $st->bind_param('is', $cid, $like);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $pid = (int) $r['id'];
            if (!isset($existingPaxIds[$pid])) {
                $existingPaxIds[$pid] = true;
                $passengers[] = $r;
            }
        }
        $st->close();
    }

    // Perluas kendaraan via plat nomor atau token model jika daftar utama terpotong (>100 unit)
    $existingVehIds = [];
    foreach ($vehicles as $v) {
        $existingVehIds[(int) $v['id']] = true;
    }
    foreach ($tokens['plates'] as $pl) {
        $likePl = '%' . substr($pl, 0, 5) . '%';
        $st = $db->prepare(
            "SELECT v.id, v.vehicle_category,
                    CONCAT_WS(' - ', bv.name, mu.name, v.vehicle_number, v.vehicle_color, v.seat) AS name
               FROM vehicles v
               LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
               LEFT JOIN model_units mu ON mu.id = v.model_unit_id
              WHERE v.company_id = ? AND v.is_active = 1
                AND REPLACE(UPPER(COALESCE(v.vehicle_number,'')), ' ', '') LIKE ?
              LIMIT 5"
        );
        $st->bind_param('is', $cid, $likePl);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $vid = (int) $r['id'];
            if (!isset($existingVehIds[$vid])) {
                $existingVehIds[$vid] = true;
                $vehicles[] = $r;
            }
        }
        $st->close();
    }

    // Kota: 1) Muat SELURUH kota dari rutes aktif perusahaan TANPA LIMIT 30 agar 'Kota ...' tidak terpotong
    $cities       = [];
    $routeCityIds = [];
    $stRc = $db->prepare(
        "SELECT DISTINCT c.id, c.name, c.province_id
           FROM cities c
          WHERE c.id IN (
              SELECT pickup_point_city_id FROM rutes WHERE company_id = ? AND is_active = 1 AND pickup_point_city_id IS NOT NULL
              UNION
              SELECT delivery_point_city_id FROM rutes WHERE company_id = ? AND is_active = 1 AND delivery_point_city_id IS NOT NULL
          )
          ORDER BY c.name ASC"
    );
    $stRc->bind_param('ii', $cid, $cid);
    $stRc->execute();
    foreach ($stRc->get_result()->fetch_all(MYSQLI_ASSOC) as $cRow) {
        $cityId = (int) $cRow['id'];
        $cities[$cityId] = ['id' => $cityId, 'name' => (string) $cRow['name'], 'province_id' => (int) ($cRow['province_id'] ?? 0)];
        $routeCityIds[$cityId] = true;
    }
    $stRc->close();

    // Kota: 2) Cari kota tambahan dari bigram & token teks yang sudah diekspansi aliasnya
    $genericGeo   = _booking_ai_generic_geo_words();
    $cityTerms    = [];
    foreach ($tokens['bigrams'] as $bg) {
        $cityTerms[$bg] = true;
    }
    foreach ($tokens['words'] as $w) {
        if (!isset($genericGeo[$w])) {
            $cityTerms[$w] = true;
        }
    }
    $cityTermsList = array_slice(array_keys($cityTerms), 0, 24);
    if ($cityTermsList) {
        $conds = [];
        $types = '';
        $binds = [];
        foreach ($cityTermsList as $term) {
            $conds[] = 'name LIKE ?';
            $types  .= 's';
            $binds[] = '%' . $term . '%';
        }
        $sqlCity = 'SELECT id, name, province_id FROM cities WHERE ' . implode(' OR ', $conds)
            . " ORDER BY CASE WHEN name LIKE 'Kota %' THEN 0 ELSE 1 END, LENGTH(name) ASC, id ASC LIMIT 60";
        $stC = $db->prepare($sqlCity);
        $stC->bind_param($types, ...$binds);
        $stC->execute();
        foreach ($stC->get_result()->fetch_all(MYSQLI_ASSOC) as $cRow) {
            $cityId = (int) $cRow['id'];
            if (!isset($cities[$cityId])) {
                $cities[$cityId] = ['id' => $cityId, 'name' => (string) $cRow['name'], 'province_id' => (int) ($cRow['province_id'] ?? 0)];
            }
        }
        $stC->close();
    }

    // Kecamatan: prioritaskan bigram dulu ("pondok aren", "cikarang barat", "kelapa gading") lalu token non-generik
    $districts    = [];
    $distTerms    = [];
    foreach ($tokens['bigrams'] as $bg) {
        $distTerms[$bg] = true;
    }
    foreach ($tokens['words'] as $w) {
        if (!isset($genericGeo[$w]) && mb_strlen($w, 'UTF-8') >= 4) {
            $distTerms[$w] = true;
        }
    }
    $distTermsList = array_slice(array_keys($distTerms), 0, 24);
    if ($distTermsList) {
        $conds = [];
        $types = '';
        $binds = [];
        foreach ($distTermsList as $term) {
            $conds[] = 'd.name LIKE ?';
            $types  .= 's';
            $binds[] = '%' . $term . '%';
        }
        $cityIdKeys = array_keys($cities);
        $inListSql  = $cityIdKeys ? implode(',', array_map('intval', $cityIdKeys)) : '0';
        $sqlDist    = "SELECT d.id, d.name, d.city_id, d.province_id, c.name AS city_name, p.name AS province_name
                         FROM districts d
                         LEFT JOIN cities c ON c.id = d.city_id
                         LEFT JOIN provinces p ON p.id = d.province_id
                        WHERE " . implode(' OR ', $conds) . "
                        ORDER BY CASE WHEN d.city_id IN ({$inListSql}) THEN 0 ELSE 1 END, LENGTH(d.name) ASC, d.id ASC
                        LIMIT 60";
        $stD = $db->prepare($sqlDist);
        $stD->bind_param($types, ...$binds);
        $stD->execute();
        foreach ($stD->get_result()->fetch_all(MYSQLI_ASSOC) as $dRow) {
            $did = (int) $dRow['id'];
            $districts[$did] = [
                'id'            => $did,
                'name'          => (string) $dRow['name'],
                'city_id'       => (int) ($dRow['city_id'] ?? 0),
                'province_id'   => (int) ($dRow['province_id'] ?? 0),
                'city_name'     => (string) ($dRow['city_name'] ?? ''),
                'province_name' => (string) ($dRow['province_name'] ?? ''),
            ];
            if ((int) $dRow['city_id'] > 0 && !isset($cities[(int) $dRow['city_id']]) && !empty($dRow['city_name'])) {
                $cities[(int) $dRow['city_id']] = [
                    'id'          => (int) $dRow['city_id'],
                    'name'        => (string) $dRow['city_name'],
                    'province_id' => (int) ($dRow['province_id'] ?? 0),
                ];
            }
        }
        $stD->close();
    }

    $distToCity = [];
    foreach ($districts as $did => $dRow) {
        $distToCity[$did] = $dRow;
    }
    $cityToProv = [];
    foreach ($cities as $cidKey => $cRow) {
        if ($cRow['province_id'] > 0) {
            $cityToProv[$cidKey] = $cRow['province_id'];
        }
    }

    return [
        'branches'         => $branches,
        'categories'       => $categories,
        'vehicles'         => $vehicles,
        'passengers'       => $passengers,
        'cities'           => array_values($cities),
        'districts'        => array_values($districts),
        'route_city_ids'   => $routeCityIds,
        'district_to_city' => $distToCity,
        'city_to_province' => $cityToProv,
    ];
}

/** Pisahkan klausa penjemputan vs pengantaran dari teks campuran maupun template WA multi-baris. */
function _booking_ai_split_geo_clauses(string $raw): array
{
    $pickupClauses   = [];
    $deliveryClauses = [];

    // 1. Cek baris terstruktur ("Jemput: ...", "Alamat Penjemputan: ...", "Tujuan: ...", "Alamat Tujuan: ...")
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    foreach ($lines as $line) {
        $l = _booking_ai_clean_line_prefix($line);
        if ($l === '') {
            continue;
        }
        if (preg_match('/^(?:alamat\s+)?(?:jemput|penjemputan|pick\s*up|pickup|asal|berangkat(?:\s+dari)?)\s*[:=\-]\s*(.+)$/iu', $l, $m)) {
            $pickupClauses[] = trim($m[1]);
        } elseif (preg_match('/^(?:alamat\s+)?(?:tujuan|antar|pengantaran|drop(?:\s*off)?|dropoff|menuju)\s*[:=\-]\s*(.+)$/iu', $l, $m)) {
            $deliveryClauses[] = trim($m[1]);
        }
    }

    // 2. Lindungi angka bertanda hubung (tanggal 2026-12-05, range 10-12, HP 0812-3456) lalu cek pola panah/rute
    $safe = preg_replace('/(?<=\d)\s*-\s*(?=\d)/', '__HY__', $raw) ?? $raw;
    $stopBoundary = '(?=\s+(?:jam|pukul|pkl|tgl|tanggal|besok|bsk|lusa|hari|senin|selasa|rabu|kamis|jumat|sabtu|minggu|\d+\s+hari|harga|tarif|total|bbm|dp|note|catatan|no\s*hp|hp|wa)\b|$|;)';
    if (preg_match('/\b(?:jemput|penjemputan|pick\s*up|pickup|dari|asal|naik(?:\s+di)?)\s+(.+?)\s+(?:antar(?:\s+ke)?|tujuan(?:\s+ke)?|menuju|drop(?:\s*off)?(?:\s+ke)?|ke|->|=>|→)\s+([^\r\n;]+?)' . $stopBoundary . '/iu', $safe, $rm)) {
        $pickupClauses[]   = str_replace('__HY__', '-', trim($rm[1]));
        $deliveryClauses[] = str_replace('__HY__', '-', trim($rm[2]));
    } elseif (preg_match('/\b(?:tujuan(?:\s+ke)?|antar(?:\s+ke)?|drop(?:\s*off)?(?:\s+ke)?|ke)\s+([^\r\n;]+?)\s+(?:jemput(?:\s+di)?|dari|asal)\s+([^\r\n;]+?)' . $stopBoundary . '/iu', $safe, $rmRev)) {
        $deliveryClauses[] = str_replace('__HY__', '-', trim($rmRev[1]));
        $pickupClauses[]   = str_replace('__HY__', '-', trim($rmRev[2]));
    } elseif (preg_match('/(?:^|\b(?:rute|travel|sewa|carter|drop|paket)\s+)([A-Za-z][A-Za-z.\s]{2,35}?)\s*(?:->|=>|→|\s-\s|\bke\b)\s*([A-Za-z][A-Za-z.\s]{2,35}?)(?=\s+(?:tgl|tanggal|jam|pukul|pkl|besok|bsk|lusa|hari|senin|selasa|rabu|kamis|jumat|sabtu|minggu|harga|tarif|total|bbm|\d)|$|,|\n)/iu', $safe, $rmArr)) {
        $pickupClauses[]   = str_replace('__HY__', '-', trim($rmArr[1]));
        $deliveryClauses[] = str_replace('__HY__', '-', trim($rmArr[2]));
    } else {
        // Deteksi satu sisi saja ("jemput di X" atau "antar ke Y")
        if (preg_match_all('/\b(?:jemput(?:\s+di)?|penjemputan(?:\s+di)?|asal|berangkat\s+dari|alamat\s+jemput)\s*[:=\-]?\s*([^\r\n;]+)/iu', $safe, $pmAll)) {
            foreach ($pmAll[1] as $seg) {
                $pickupClauses[] = str_replace('__HY__', '-', trim($seg));
            }
        }
        if (preg_match_all('/\b(?:tujuan(?:\s+ke)?|antar(?:\s+ke)?|pengantaran(?:\s+ke)?|drop(?:\s*off)?(?:\s+ke)?|menuju|alamat\s+tujuan)\s*[:=\-]?\s*([^\r\n;]+)/iu', $safe, $dmAll)) {
            foreach ($dmAll[1] as $seg) {
                $deliveryClauses[] = str_replace('__HY__', '-', trim($seg));
            }
        }
    }

    return [
        'pickup'   => implode(' | ', array_unique(array_filter($pickupClauses))),
        'delivery' => implode(' | ', array_unique(array_filter($deliveryClauses))),
    ];
}

/** Cari kandidat kota & kecamatan terbaik dari sebuah fragmen teks beserta posisi kemunculannya. */
function _booking_ai_match_geo_in_fragment(string $fragment, array $masters, string $fullLowerExpanded): array
{
    $expFrag = _booking_ai_expand_geo_aliases(mb_strtolower($fragment, 'UTF-8'));
    if ($expFrag === '') {
        return ['city_id' => 0, 'district_id' => 0, 'province_id' => 0];
    }

    $routeCities = $masters['route_city_ids'] ?? [];

    // Kumpulkan nama bersih seluruh kota kandidat agar kecamatan homonim (mis. Kec. Bandung di Tulungagung vs Kota Bandung) tidak membajak nama kota
    $cityCleanSet = [];
    foreach ($masters['cities'] as $c) {
        $cc = _booking_ai_clean_geo_name((string) $c['name']);
        if ($cc !== '') {
            $cityCleanSet[$cc] = true;
        }
    }
    $compModifiersRe = '(?:selatan|utara|barat|timur|pusat|tengah)';

    // 1. Cari Kecamatan paling cocok (prioritaskan kecocokan utuh terpanjang, lalu cocokkan dengan kota bila ada)
    $bestDistId    = 0;
    $bestDistScore = 0;
    $distMatches   = [];

    foreach ($masters['districts'] as $d) {
        $dNameLower = mb_strtolower(trim((string) $d['name']), 'UTF-8');
        if ($dNameLower === '' || mb_strlen($dNameLower, 'UTF-8') < 4) {
            continue;
        }
        $pos = null;
        if (preg_match('/\b' . preg_quote($dNameLower, '/') . '\b(?!\s+' . $compModifiersRe . '\b)/u', $expFrag, $dm, PREG_OFFSET_CAPTURE)) {
            $pos = (int) $dm[0][1];
        } else {
            continue;
        }
        $dCityClean   = _booking_ai_clean_geo_name((string) ($d['city_name'] ?? ''));
        $hasCityCtx   = ($dCityClean !== '' && preg_match('/\b' . preg_quote($dCityClean, '/') . '\b(?!\s+' . $compModifiersRe . '\b)/u', $expFrag));
        $hasKecPrefix = (bool) preg_match('/\bkec(?:amatan)?\.?\s+' . preg_quote($dNameLower, '/') . '\b/u', $expFrag);

        // Jika nama kecamatan sama persis dengan nama sebuah kota (mis. Kec. Bandung vs Kota Bandung, Kec. Tangerang vs Kota Tangerang),
        // hanya izinkan cocok sebagai kecamatan apabila user menulis 'kec./kecamatan' ATAU menyebut kota induknya yang berbeda (mis. Tulungagung)
        if (isset($cityCleanSet[$dNameLower]) && !$hasKecPrefix && !($hasCityCtx && $dCityClean !== $dNameLower)) {
            continue;
        }

        $score = 40 + (mb_strlen($dNameLower, 'UTF-8') * 2);
        if ($hasCityCtx) {
            $score += 35;
        }
        if ($hasKecPrefix) {
            $score += 20;
        }
        if (!empty($routeCities[(int) $d['city_id']])) {
            $score += 10;
        }
        $distMatches[] = [
            'id'          => (int) $d['id'],
            'city_id'     => (int) $d['city_id'],
            'province_id' => (int) $d['province_id'],
            'score'       => $score,
            'pos'         => $pos,
            'len'         => mb_strlen($dNameLower, 'UTF-8'),
        ];
        if ($score > $bestDistScore) {
            $bestDistScore = $score;
            $bestDistId    = (int) $d['id'];
        }
    }

    // 2. Cari Kota/Kabupaten paling cocok
    $bestCityId    = 0;
    $bestCityScore = 0;
    $cityMatches   = [];

    foreach ($masters['cities'] as $c) {
        $cId       = (int) $c['id'];
        $cRawLower = mb_strtolower(trim((string) $c['name']), 'UTF-8');
        $cClean    = _booking_ai_clean_geo_name($cRawLower);
        if ($cClean === '' || mb_strlen($cClean, 'UTF-8') < 3) {
            continue;
        }
        // Jangan biarkan "tangerang" mencocokkan frasa "tangerang selatan", atau "bandung" mencocokkan "bandung barat"
        $pos = null;
        if (preg_match('/\b' . preg_quote($cClean, '/') . '\b(?!\s+' . $compModifiersRe . '\b)/u', $expFrag, $cm, PREG_OFFSET_CAPTURE)) {
            $pos = (int) $cm[0][1];
        } else {
            continue;
        }
        $score = 30 + (mb_strlen($cClean, 'UTF-8') * 2);
        // Preferensi Kab vs Kota berdasarkan kata eksplisit di teks
        $isKabRow  = str_starts_with($cRawLower, 'kabupaten ') || str_starts_with($cRawLower, 'kab.');
        $isKotaRow = str_starts_with($cRawLower, 'kota ');
        $hasKabTxt = (bool) preg_match('/\bkabupaten\s+' . preg_quote($cClean, '/') . '\b/u', $expFrag);
        $hasKotTxt = (bool) preg_match('/\bkota\s+' . preg_quote($cClean, '/') . '\b/u', $expFrag);

        if ($hasKabTxt) {
            $score += $isKabRow ? 35 : -10;
        } elseif ($hasKotTxt) {
            $score += $isKotaRow ? 35 : -10;
        } elseif ($isKotaRow) {
            $score += 6; // Default condong ke "Kota X" dibanding "Kabupaten X" kecuali ada kecamatan kabupaten
        }
        if (!empty($routeCities[$cId])) {
            $score += 12;
        }
        $cityMatches[] = [
            'id'          => $cId,
            'province_id' => (int) ($c['province_id'] ?? 0),
            'score'       => $score,
            'pos'         => $pos,
            'len'         => mb_strlen($cClean, 'UTF-8'),
        ];
        if ($score > $bestCityScore) {
            $bestCityScore = $score;
            $bestCityId    = $cId;
        }
    }

    // Jika District ditemukan kuat (mis. Pondok Aren di Tangsel atau Cipondoh di Kota Tangerang), selaraskan City + Province
    $provId = 0;
    if ($bestDistId > 0) {
        $dInfo = $masters['district_to_city'][$bestDistId] ?? null;
        if ($dInfo && (int) $dInfo['city_id'] > 0) {
            $bestCityId = (int) $dInfo['city_id'];
            $provId     = (int) ($dInfo['province_id'] ?? 0);
        }
    } elseif ($bestCityId > 0) {
        $provId = (int) ($masters['city_to_province'][$bestCityId] ?? 0);
    }

    return [
        'city_id'     => $bestCityId,
        'district_id' => $bestDistId,
        'province_id' => $provId,
        'dist_hits'   => $distMatches,
        'city_hits'   => $cityMatches,
    ];
}

/**
 * Parser deterministik lokal (tanpa LLM) yang cepat, akurat, dan konsisten untuk Travel & Rental.
 */
function booking_ai_local_parse(string $mode, string $raw, array $masters, string $todayYmd = ''): array
{
    $out = [];
    if (trim($raw) === '') {
        return $out;
    }
    $raw = _booking_ai_strip_boilerplate($raw);
    if ($todayYmd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $todayYmd)) {
        $todayYmd = date('Y-m-d');
    }

    $qLower         = mb_strtolower($raw, 'UTF-8');
    $qLowerExpanded = _booking_ai_expand_geo_aliases($qLower);
    $tokens         = _booking_ai_extract_tokens($raw);

    // 1. Tanggal & Jam
    $dt = _booking_ai_parse_dates_and_time($raw, $mode, $todayYmd);
    foreach ($dt as $k => $v) {
        $out[$k] = $v;
    }

    // 2. Jumlah pax/penumpang (dukung "2 orang" maupun "Jumlah Tiket/Kursi : 1")
    if (preg_match('/\b(\d{1,2})\s*(?:orang|org|pax|kursi|seat|penumpang)\b/iu', $qLower, $pxm)) {
        $paxCnt = (int) $pxm[1];
        if ($paxCnt >= 1 && $paxCnt <= 50) {
            $out['_pax_count'] = $paxCnt;
        }
    } elseif (preg_match('/\bjumlah(?:\s+tiket|\s+kursi|\s+penumpang|\s+orang)?(?:\s*\/\s*(?:kursi|orang|tiket|pax))?\s*[:=\-]?\s*(\d{1,2})\b/iu', $qLower, $pxm2)) {
        $paxCnt = (int) $pxm2[1];
        if ($paxCnt >= 1 && $paxCnt <= 50) {
            $out['_pax_count'] = $paxCnt;
        }
    }

    // 3. Trip (km) - pastikan tidak bocor ke harga
    $rawNoTrip = $raw;
    if (preg_match('/\b(?:trip|jarak)?\s*(\d{1,5}(?:[.,]\d+)?)\s*km\b/iu', $raw, $kmM, PREG_OFFSET_CAPTURE)) {
        $kmVal = (float) str_replace(',', '.', $kmM[1][0]);
        if ($kmVal > 0 && $kmVal <= 20000) {
            $out['trip'] = (string) $kmVal;
        }
        $rawNoTrip = substr_replace($raw, ' ', (int) $kmM[0][1], strlen($kmM[0][0]));
    }

    // 4. BBM terlebih dahulu agar "bbm 200rb" tidak pernah nyasar menjadi total_price
    $rawForPrice = $rawNoTrip;
    $includeBbm  = (bool) preg_match('/\b(?:include|termasuk|sudah\s+termasuk|inc)\s+bbm\b/iu', $qLower);
    if (preg_match('/\b(?:uang\s+)?(?:bbm|bensin|solar)\s*[:=\-]?\s*(?:rp\.?\s*)?([0-9][0-9.,]*)\s*(rb|ribu|jt|juta|k)?\b/iu', $rawForPrice, $bm, PREG_OFFSET_CAPTURE)) {
        $bVal = _booking_ai_parse_amount_expr($bm[1][0], $bm[2][0] ?? '');
        if ($bVal >= 1000 && $bVal <= 50000000) {
            $out['bbm'] = (int) round($bVal);
        }
        // Hapus segmen BBM sebelum mencari harga total
        $rawForPrice = substr_replace($rawForPrice, ' ', (int) $bm[0][1], strlen($bm[0][0]));
    }

    // Hapus segmen DP agar "dp 300rb, total 1.2jt" atau "dp 300rb" tidak tertukar menjadi total_price
    $rawForPrice = preg_replace('/\bdp\s*[:=\-]?\s*(?:rp\.?\s*)?[0-9][0-9.,]*\s*(?:rb|ribu|jt|juta|k)?\b/iu', ' ', $rawForPrice) ?? $rawForPrice;

    // 5. Harga Total (dukung "500rb/hari 3 hari", "total 1.2jt", "Rp 350.000", "250rb")
    $priceVal = 0.0;
    if (preg_match('/(?:rp\.?\s*)?([0-9][0-9.,]*)\s*(rb|ribu|jt|juta|k)?\s*(?:\/|\s+per\s+)\s*hari\b/iu', $rawForPrice, $phm)) {
        $unitP = _booking_ai_parse_amount_expr($phm[1], $phm[2] ?? '');
        if ($unitP >= 1000 && $unitP <= 500000000) {
            $daysMult = (int) ($out['duration_days'] ?? 1);
            $priceVal = $unitP * max(1, $daysMult);
        }
    } elseif (preg_match('/\b(?:total(?:\s+harga)?|harga|tarif|ongkos|biaya|deal|nett?|bayar)\s*[:=\-]?\s*(?:rp\.?\s*)?([0-9][0-9.,]*)\s*(rb|ribu|jt|juta|k)?\b/iu', $rawForPrice, $pm)) {
        $priceVal = _booking_ai_parse_amount_expr($pm[1], $pm[2] ?? '');
    } elseif (preg_match('/\brp\.?\s*([0-9][0-9.,]*)\s*(rb|ribu|jt|juta|k)?\b/iu', $rawForPrice, $pm2)) {
        $priceVal = _booking_ai_parse_amount_expr($pm2[1], $pm2[2] ?? '');
    } elseif (preg_match('/\b([0-9]+(?:[.,][0-9]+)?)\s*(rb|ribu|jt|juta|k)\b/iu', $rawForPrice, $pm3)) {
        $priceVal = _booking_ai_parse_amount_expr($pm3[1], $pm3[2]);
    }
    if ($priceVal >= 1000 && $priceVal <= 500000000) {
        $out['total_price'] = (int) round($priceVal);
    }

    // 6. Pelanggan (Prioritas 1: nomor HP ternormalisasi, Prioritas 2: nama penuh/multi-token)
    $bestPaxId    = 0;
    $bestPaxScore = 0;
    $paxMatchedByPhone = false;
    $explicitPax  = '';
    if (preg_match('/\b(?:nama(?:\s+penumpang|\s+pemesan)?|a\.?\s*n\.?|atas\s+nama|penumpang|pemesan|pelanggan|cust(?:omer)?)(?:\s*[:=\-]\s*|\s+)([^\r\n,;|\(]+)/iu', $raw, $epm)) {
        $explicitPax = mb_strtolower(trim($epm[1]), 'UTF-8');
    }

    foreach ($masters['passengers'] as $p) {
        $pid   = (int) $p['id'];
        $pRaw  = (string) $p['name'];
        $parts = explode(' - ', $pRaw, 2);
        $pName = mb_strtolower(trim($parts[0]), 'UTF-8');
        $pPh   = isset($parts[1]) ? _booking_ai_norm_phone($parts[1]) : '';

        $score = 0;
        $byPhoneHit = false;
        if ($pPh !== '' && !empty($tokens['phones'])) {
            foreach ($tokens['phones'] as $inPh) {
                if ($inPh === $pPh || substr($inPh, -9) === substr($pPh, -9)) {
                    $score += 120;
                    $byPhoneHit = true;
                    break;
                }
            }
        }
        if ($pName !== '' && mb_strlen($pName, 'UTF-8') >= 3) {
            if (preg_match('/\b' . preg_quote($pName, '/') . '\b/u', $qLower)) {
                $score += 70 + mb_strlen($pName, 'UTF-8');
            } elseif ($explicitPax !== '' && str_contains($explicitPax, $pName)) {
                $score += 65;
            } else {
                $nameWords = array_values(array_filter(preg_split('/\s+/u', $pName) ?: [], static fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 3));
                $hitWords  = 0;
                foreach ($nameWords as $nw) {
                    if (preg_match('/\b' . preg_quote($nw, '/') . '\b/u', $qLower)) {
                        $hitWords++;
                    }
                }
                if ($hitWords >= 2) {
                    $score += 35 + ($hitWords * 10);
                } elseif ($hitWords === 1 && count($nameWords) === 1 && mb_strlen($nameWords[0], 'UTF-8') >= 4) {
                    $score += 20;
                }
            }
        }
        if ($score > $bestPaxScore) {
            $bestPaxScore      = $score;
            $bestPaxId         = $pid;
            $paxMatchedByPhone = $byPhoneHit;
        }
    }
    if ($bestPaxId > 0 && $bestPaxScore >= 20) {
        $out['passenger_id'] = $bestPaxId;
        if ($paxMatchedByPhone) {
            $out['_pax_by_phone'] = true;
        }
    }

    // 7. Cabang (`branch_id`) - format opts_branches: "CODE - Name - Phone"
    $bestBranchId    = 0;
    $bestBranchScore = 0;
    $genericBranchCities = array_flip([
        'tangerang', 'jakarta', 'bandung', 'bekasi', 'depok', 'bogor', 'cirebon', 'surabaya', 'semarang', 'tangerang selatan',
    ]);
    foreach ($masters['branches'] as $b) {
        $bid       = (int) $b['id'];
        $bParts    = array_map('trim', explode(' - ', (string) $b['name']));
        $bCode     = mb_strtolower((string) ($bParts[0] ?? ''), 'UTF-8');
        $nameSegs  = [];
        foreach (array_slice($bParts, 1) as $seg) {
            $sLow = mb_strtolower($seg, 'UTF-8');
            if ($sLow === '' || preg_match('/^(?:\+?62|0)\d{6,}$/', preg_replace('/[\s.\-]+/', '', $sLow))) {
                continue;
            }
            $sClean = trim((string) preg_replace('/^cabang\s+/iu', '', $sLow));
            if ($sClean !== '') {
                $nameSegs[] = $sClean;
            }
        }
        $bNoPrefix = implode(' - ', $nameSegs);

        $score = 0;
        if ($bCode !== '' && preg_match('/\b' . preg_quote($bCode, '/') . '\b/u', $qLower)) {
            $score = max($score, 90);
        }
        if ($bNoPrefix !== '' && str_contains($qLower, $bNoPrefix)) {
            $score = max($score, 80);
        }
        if (preg_match('/\b(?:cabang|kantor|pool)\s+([a-z\s]{3,35})/iu', $qLower, $bm)) {
            $bCtx = trim($bm[1]);
            foreach ($nameSegs as $sg) {
                if ($sg !== '' && (str_contains($bCtx, $sg) || str_contains($sg, $bCtx))) {
                    $score = max($score, 75);
                }
            }
        }
        // Kata pertama khas cabang (mis. "pamulang", "regency") jika bukan nama kota generik tanpa konteks "cabang"
        if (!empty($nameSegs[0])) {
            $kw = trim($nameSegs[0]);
            if (mb_strlen($kw, 'UTF-8') >= 5 && !isset($genericBranchCities[$kw])
                && preg_match('/\b' . preg_quote($kw, '/') . '\b/u', $qLower)) {
                $score = max($score, 35);
            }
        }
        if ($score > $bestBranchScore) {
            $bestBranchScore = $score;
            $bestBranchId    = $bid;
        }
    }
    if ($bestBranchId > 0 && $bestBranchScore >= 35) {
        $out['branch_id'] = $bestBranchId;
    }

    // 8. Kendaraan (`vehicle_id`) - format opts_vehicles: "Brand - Model - B 1234 ABC - Warna - Kursi"
    $bestVehId    = 0;
    $bestVehScore = 0;
    $vehTieCount  = 0;
    $rawCompact   = strtoupper((string) preg_replace('/\s+/', '', $raw));
    foreach ($masters['vehicles'] as $v) {
        $vid    = (int) $v['id'];
        $vLabel = (string) $v['name'];
        $segs   = array_values(array_filter(array_map('trim', explode(' - ', $vLabel))));

        $vPlate = '';
        $modelSegs = [];
        foreach ($segs as $idxSeg => $seg) {
            if (preg_match('/^[A-Z]{1,2}\s?\d{1,4}\s?[A-Z]{1,3}$/i', $seg)) {
                $vPlate = strtoupper((string) preg_replace('/\s+/', '', $seg));
            } elseif (!preg_match('/^\d{1,2}$/', $seg) && $idxSeg <= 2) {
                $modelSegs[] = mb_strtolower($seg, 'UTF-8');
            }
        }
        $vBrandModel = trim(implode(' ', $modelSegs));
        $vModelOnly  = trim((string) ($modelSegs[1] ?? ($modelSegs[0] ?? '')));

        $score = 0;
        if ($vPlate !== '' && str_contains($rawCompact, $vPlate)) {
            $score += 120;
        }
        if ($vBrandModel !== '' && mb_strlen($vBrandModel, 'UTF-8') >= 5 && preg_match('/\b' . preg_quote($vBrandModel, '/') . '\b/u', $qLower)) {
            $score += 75 + mb_strlen($vBrandModel, 'UTF-8');
        } elseif ($vModelOnly !== '' && mb_strlen($vModelOnly, 'UTF-8') >= 4 && preg_match('/\b' . preg_quote($vModelOnly, '/') . '\b/u', $qLower)) {
            $score += 65 + mb_strlen($vModelOnly, 'UTF-8');
        } else {
            $mWords = array_values(array_filter(preg_split('/[\s\/-]+/u', $vModelOnly) ?: [], static fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 4));
            foreach ($mWords as $mw) {
                if (!isset(['mini' => 1, 'long' => 1, 'bus' => 1, 'unit' => 1, 'mobil' => 1, 'toyota' => 1, 'isuzu' => 1, 'daihatsu' => 1, 'honda' => 1, 'suzuki' => 1, 'mitsubishi' => 1][$mw])
                    && preg_match('/\b' . preg_quote($mw, '/') . '\b/u', $qLower)) {
                    $score += 20;
                }
            }
        }
        if ($score > $bestVehScore) {
            $bestVehScore = $score;
            $bestVehId    = $vid;
            $vehTieCount  = 1;
        } elseif ($score > 0 && $score === $bestVehScore) {
            $vehTieCount++;
        }
    }
    // Pilih unit spesifik jika plat cocok (>=120) atau kecocokan model/unit tunggal yang tidak ambigu
    if ($bestVehId > 0 && ($bestVehScore >= 120 || ($bestVehScore >= 20 && $vehTieCount === 1))) {
        $out['vehicle_id'] = $bestVehId;
    }

    // 9. Kategori Layanan (`category_vehicle_id`) dengan pemetaan kata kunci Travel & Rental
    $bestCatId    = 0;
    $bestCatScore = 0;
    $keywordRules = $mode === 'rental'
        ? [
            'SHC' => ['hiace', 'premio', 'commuter'],
            'SEL' => ['elf', 'isuzu elf'],
            'SMB' => ['medium bus', 'bus medium', '3/4'],
            'SBB' => ['big bus', 'bus besar', 'pariwisata', 'shd', 'hdd'],
            'SMV' => ['mini bus', 'minibus', 'avanza', 'xenia', 'innova', 'xpander', 'brio', 'mobilio', 'ertiga', 'calya', 'sigra', 'luxio', 'granmax', 'mpv', 'suv'],
        ]
        : [
            'PKT' => ['paket', 'dokumen', 'barang', 'kirim barang', 'kirim dokumen', 'titip paket'],
            'HWN' => ['hewan', 'kucing', 'anjing', 'pet'],
            'CHC' => ['carter hiace', 'drop hiace', 'carter drop hiace'],
            'CEL' => ['carter elf', 'drop elf', 'carter drop elf'],
            'CMB' => ['carter', 'drop off', 'dropoff', 'carteran', 'private drop'],
            'REG' => ['reguler', 'regular', 'travel reguler', 'tiket travel', 'door to door', 'jumlah tiket', 'perjalanan', 'kursi', 'seat'],
        ];

    foreach ($masters['categories'] as $cat) {
        $catId    = (int) $cat['id'];
        $catCode  = strtoupper(trim((string) ($cat['code'] ?? '')));
        $catRaw   = mb_strtolower((string) $cat['name'], 'UTF-8');
        $catClean = str_contains($catRaw, ' - ') ? trim(explode(' - ', $catRaw, 2)[1]) : $catRaw;
        $score    = 0;

        if ($catCode !== '' && preg_match('/\b' . preg_quote(strtolower($catCode), '/') . '\b/u', $qLower)) {
            $score = max($score, 90);
        }
        if ($catClean !== '' && str_contains($qLower, $catClean)) {
            $score = max($score, 85);
        }
        if ($catCode !== '' && !empty($keywordRules[$catCode])) {
            foreach ($keywordRules[$catCode] as $kw) {
                if (preg_match('/\b' . preg_quote($kw, '/') . '\b/u', $qLower)) {
                    $score = max($score, str_contains($kw, ' ') ? 75 : 55);
                }
            }
        }
        // Cek kecocokan kata per kata nama kategori ("paket dokumen" -> "dokumen")
        if ($score === 0) {
            foreach (preg_split('/[\s\/-]+/u', $catClean) ?: [] as $cw) {
                if (mb_strlen($cw, 'UTF-8') >= 4 && !in_array($cw, ['sewa', 'travel', 'carter', 'mini', 'long', 'paket'], true)) {
                    if (preg_match('/\b' . preg_quote($cw, '/') . '\b/u', $qLower)) {
                        $score += 25;
                    }
                }
            }
        }
        if ($score > $bestCatScore) {
            $bestCatScore = $score;
            $bestCatId    = $catId;
        }
    }
    if ($bestCatId > 0 && $bestCatScore >= 25) {
        $out['category_vehicle_id'] = $bestCatId;
    }

    // 10. Geo Matching (Penjemputan & Pengantaran)
    $clauses  = _booking_ai_split_geo_clauses($raw);
    $pkGeo    = $clauses['pickup'] !== '' ? _booking_ai_match_geo_in_fragment($clauses['pickup'], $masters, $qLowerExpanded) : ['city_id' => 0, 'district_id' => 0, 'province_id' => 0];
    $dlGeo    = $clauses['delivery'] !== '' ? _booking_ai_match_geo_in_fragment($clauses['delivery'], $masters, $qLowerExpanded) : ['city_id' => 0, 'district_id' => 0, 'province_id' => 0];

    // Fallback posisi kemunculan HANYA jika salah satu atau kedua klausa eksplisit kosong (agar sisi yang sudah menyebut alamat tidak ketimpa sisi sebelah)
    $bothClausesExplicit = ($clauses['pickup'] !== '' && $clauses['delivery'] !== '');
    if (!$bothClausesExplicit && ($pkGeo['city_id'] === 0 || $dlGeo['city_id'] === 0)) {
        $rawNoBranch = preg_replace('/\b(?:cabang|kantor|pool)\s+[a-z0-9.\-]+(?:\s+[a-z0-9.\-]+)?\b/iu', ' ', $raw) ?? $raw;
        $allGeo = _booking_ai_match_geo_in_fragment($rawNoBranch, $masters, _booking_ai_expand_geo_aliases(mb_strtolower($rawNoBranch, 'UTF-8')));
        $hits   = [];
        foreach ($allGeo['dist_hits'] ?? [] as $dh) {
            $hits[] = ['pos' => $dh['pos'], 'city_id' => $dh['city_id'], 'district_id' => $dh['id'], 'province_id' => $dh['province_id'], 'pri' => 2, 'score' => (int) ($dh['score'] ?? 0)];
        }
        foreach ($allGeo['city_hits'] ?? [] as $ch) {
            $hits[] = ['pos' => $ch['pos'], 'city_id' => $ch['id'], 'district_id' => 0, 'province_id' => $ch['province_id'], 'pri' => 1, 'score' => (int) ($ch['score'] ?? 0)];
        }
        usort($hits, static function (array $a, array $b): int {
            if ($a['pos'] !== $b['pos']) {
                return $a['pos'] <=> $b['pos'];
            }
            if ($a['pri'] !== $b['pri']) {
                return $b['pri'] <=> $a['pri'];
            }
            return $b['score'] <=> $a['score'];
        });

        // Deduplikasi span/posisi byte: 1 kata/posisi teks hanya menghasilkan 1 kandidat terbaik (mencegah Kota & Kabupaten muncul ganda dari 1 kata)
        $spanFiltered = [];
        foreach ($hits as $h) {
            $lastIdx = count($spanFiltered) - 1;
            if ($lastIdx >= 0 && abs($h['pos'] - $spanFiltered[$lastIdx]['pos']) <= 3) {
                continue;
            }
            $spanFiltered[] = $h;
        }

        // Dedup berdasarkan city_id berbeda dalam urutan kemunculan di teks
        $orderedCities = [];
        foreach ($spanFiltered as $h) {
            $cKey = (int) $h['city_id'];
            if ($cKey <= 0) {
                continue;
            }
            if (!isset($orderedCities[$cKey])) {
                $orderedCities[$cKey] = $h;
            } elseif ((int) $orderedCities[$cKey]['district_id'] === 0 && (int) $h['district_id'] > 0) {
                $orderedCities[$cKey]['district_id'] = (int) $h['district_id'];
                if ((int) $h['province_id'] > 0) {
                    $orderedCities[$cKey]['province_id'] = (int) $h['province_id'];
                }
            }
        }
        $orderedList = array_values($orderedCities);
        if ($pkGeo['city_id'] === 0 && $clauses['pickup'] === '' && !($clauses['delivery'] !== '' && count($orderedList) <= 1) && isset($orderedList[0])) {
            $pick = $orderedList[0];
            // Jangan tabrakkan dengan delivery yang sudah terdeteksi dari klausa eksplisit
            if ($dlGeo['city_id'] > 0 && (int) $pick['city_id'] === (int) $dlGeo['city_id'] && isset($orderedList[1])) {
                $pick = $orderedList[1];
            }
            if ((int) $pick['city_id'] !== (int) $dlGeo['city_id']) {
                $pkGeo = $pick;
            }
        }
        if ($dlGeo['city_id'] === 0 && $clauses['delivery'] === '' && !($clauses['pickup'] !== '' && count($orderedList) <= 1)) {
            foreach ($orderedList as $cand) {
                if ((int) $cand['city_id'] !== (int) $pkGeo['city_id']) {
                    $dlGeo = $cand;
                    break;
                }
            }
        }
    }

    if ((int) ($pkGeo['province_id'] ?? 0) > 0) {
        $out['pickup_point_province_id'] = (int) $pkGeo['province_id'];
    }
    if ((int) ($pkGeo['city_id'] ?? 0) > 0) {
        $out['pickup_point_city_id'] = (int) $pkGeo['city_id'];
    }
    if ((int) ($pkGeo['district_id'] ?? 0) > 0) {
        $out['pickup_point_district_id'] = (int) $pkGeo['district_id'];
    }
    if ((int) ($dlGeo['province_id'] ?? 0) > 0) {
        $out['delivery_point_province_id'] = (int) $dlGeo['province_id'];
    }
    if ((int) ($dlGeo['city_id'] ?? 0) > 0) {
        $out['delivery_point_city_id'] = (int) $dlGeo['city_id'];
    }
    if ((int) ($dlGeo['district_id'] ?? 0) > 0) {
        $out['delivery_point_district_id'] = (int) $dlGeo['district_id'];
    }

    // 11. Ekstrak Alamat Penjemputan, Alamat Tujuan, & Catatan (mendukung koma jalan, nomor, dan format WA multiline)
    $cleanAddr = static function (string $s): string {
        $s = preg_split('/\b(?:antar(?:\s+ke)?|tujuan(?:\s+ke)?|menuju|drop(?:\s*off)?(?:\s+ke)?|->|=>|→|jam|pukul|pkl|tgl|tanggal|besok|lusa|hari\s+ini|harga|tarif|total|bbm|dp|note|catatan|ket|no\s*hp)\b/iu', $s)[0] ?? $s;
        $s = trim((string) preg_replace('/\s+/', ' ', $s), " \t\n\r\0\x0B.;:-");
        return mb_strlen($s, 'UTF-8') >= 5 ? mb_substr($s, 0, 500, 'UTF-8') : '';
    };
    $streetHintRe = '/\b(?:jl\.?|jalan|komplek|perum(?:ahan)?|apartemen|apt\.?|gg\.?|gang|blok|no\.?|nomor|rt\.?|rw\.?|kav\.?|ruko|stasiun|bandara|terminal|rs\.?|hotel|mall|gedung|gd\.?|kampus|pasar)\b/iu';

    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    foreach ($lines as $line) {
        $l = _booking_ai_clean_line_prefix($line);
        if (empty($out['pickup_address']) && preg_match('/^(?:alamat\s+(?:jemput|penjemputan|asal)|titik\s+jemput|jemput)\s*[:=\-]\s*(.+)$/iu', $l, $am)) {
            $v = $cleanAddr($am[1]);
            if ($v !== '') {
                $out['pickup_address'] = $v;
            }
        }
        if (empty($out['delivery_address']) && preg_match('/^(?:alamat\s+(?:tujuan|antar|pengantaran|drop)|titik\s+antar|tujuan|antar)\s*[:=\-]\s*(.+)$/iu', $l, $am2)) {
            $v = $cleanAddr($am2[1]);
            if ($v !== '') {
                $out['delivery_address'] = $v;
            }
        }
        if (empty($out['note']) && preg_match('/^(?:catatan|ket(?:erangan)?|note|request|barang\s+bawaan)\s*[:=\-]\s*(.+)$/iu', $l, $nm)) {
            $nv = trim((string) preg_replace('/\s+/', ' ', $nm[1]));
            if ($nv !== '' && $nv !== '-') {
                $out['note'] = mb_substr($nv, 0, 500, 'UTF-8');
            }
        }
    }

    if (empty($out['pickup_address']) && preg_match('/\b(?:alamat\s+jemput|jemput\s+di|jl\.?|jalan|komplek|perum(?:ahan)?|apartemen)\s*[:=\-]?\s*([^\r\n;]{6,200})/iu', $raw, $ajm)) {
        $candAddr = (str_starts_with(mb_strtolower($ajm[0], 'UTF-8'), 'jl') || str_starts_with(mb_strtolower($ajm[0], 'UTF-8'), 'jalan') || str_starts_with(mb_strtolower($ajm[0], 'UTF-8'), 'komplek') || str_starts_with(mb_strtolower($ajm[0], 'UTF-8'), 'perum')) ? $ajm[0] : $ajm[1];
        $v = $cleanAddr($candAddr);
        if ($v !== '' && preg_match($streetHintRe, $v)) {
            $out['pickup_address'] = $v;
        }
    }
    if (empty($out['delivery_address']) && preg_match('/\b(?:alamat\s+tujuan|alamat\s+antar|antar\s+ke|drop\s+(?:di|ke))\s*[:=\-]?\s*((?:jl\.?|jalan|komplek|perum|gd\.?|gedung|stasiun|bandara|terminal|rs\.?|hotel|mall)[^\r\n;]{4,200})/iu', $raw, $adm)) {
        $v = $cleanAddr($adm[1]);
        if ($v !== '' && preg_match($streetHintRe, $v)) {
            $out['delivery_address'] = $v;
        }
    }

    if ($includeBbm) {
        $curNote = trim((string) ($out['note'] ?? ''));
        if (!str_contains(mb_strtolower($curNote, 'UTF-8'), 'bbm')) {
            $out['note'] = trim($curNote !== '' ? ($curNote . ' | Include BBM') : 'Include BBM');
        }
    }

    return $out;
}

/**
 * Jalankan AI Quick-Fill end-to-end (dapat dipanggil langsung dari endpoint HTTP maupun CLI test suite).
 *
 * @param array{use_ai?:bool,today?:string} $opts
 */
function booking_ai_parse_run(string $mode, string $raw, int $cid, array $opts = []): array
{
    $tStart = microtime(true);
    $mode   = ($mode === 'rental') ? 'rental' : 'travel';
    $raw    = trim($raw);
    if ($raw === '' || mb_strlen($raw, 'UTF-8') > 1500) {
        return ['ok' => false, 'error' => 'Teks harus 1–1500 karakter.'];
    }

    $todayYmd = (string) ($opts['today'] ?? date('Y-m-d'));
    $useAiOpt = array_key_exists('use_ai', $opts) ? (bool) $opts['use_ai'] : true;

    $mapIdName = static function (array $rows): array {
        $m = [];
        foreach ($rows as $r) {
            $m[(int) $r['id']] = (string) $r['name'];
        }
        return $m;
    };

    $cleanRaw     = _booking_ai_strip_boilerplate($raw);
    $cleanClauses = _booking_ai_split_geo_clauses($cleanRaw);
    $geoPrioTxt   = trim($cleanClauses['pickup'] . ' ' . $cleanClauses['delivery']);

    $tokens  = _booking_ai_extract_tokens($cleanRaw, $geoPrioTxt);
    $masters = _booking_ai_load_masters($cid, $mode, $cleanRaw, $tokens);

    $peta = [
        'branch_id'                  => $mapIdName($masters['branches']),
        'category_vehicle_id'        => $mapIdName($masters['categories']),
        'vehicle_id'                 => $mapIdName($masters['vehicles']),
        'passenger_id'               => $mapIdName($masters['passengers']),
        'pickup_point_city_id'       => $mapIdName($masters['cities']),
        'delivery_point_city_id'     => $mapIdName($masters['cities']),
        'pickup_point_district_id'   => $mapIdName($masters['districts']),
        'delivery_point_district_id' => $mapIdName($masters['districts']),
        'pickup_point_province_id'   => [],
        'delivery_point_province_id' => [],
    ];

    $fields = $mode === 'rental'
        ? [
            'date' => 10, 'start_date' => 10, 'end_date' => 10, 'time' => 5,
            'trip' => 12, 'bbm' => 12,
            'pickup_address' => 500, 'delivery_address' => 500, 'total_price' => 15, 'note' => 500,
        ]
        : [
            'date' => 10, 'time' => 5,
            'pickup_address' => 500, 'delivery_address' => 500, 'total_price' => 15, 'note' => 500,
        ];

    // Selalu jalankan parser deterministik lokal terlebih dahulu (instan <5ms)
    $localParsed  = booking_ai_local_parse($mode, $cleanRaw, $masters, $todayYmd);
    $paxCount     = max(1, (int) ($localParsed['_pax_count'] ?? 1));
    $paxByPhone   = !empty($localParsed['_pax_by_phone']);
    unset($localParsed['_pax_count'], $localParsed['_pax_by_phone']);

    // Siapkan konteks ringkas untuk LLM fast_json agar selesai dalam ~0.7s
    $aiConfigured = $useAiOpt && ai_has_configured_provider('fast_json');
    $rawCandidate = [];
    $usedAi       = false;
    $aiProvider   = 'local';
    $aiModel      = 'local-regex';

    if ($aiConfigured) {
        $fmtList = static function (array $items): string {
            if (!$items) {
                return '-';
            }
            $lines = [];
            foreach ($items as $it) {
                $lines[] = (int) $it['id'] . ':' . (string) $it['name'];
            }
            return implode(' | ', $lines);
        };
        $prioritize = static function (array $items, array $priorityIds, array $terms, int $limit): array {
            $prioMap = array_flip(array_map('intval', array_filter($priorityIds)));
            $top     = [];
            $mid     = [];
            $rest    = [];
            foreach ($items as $it) {
                $id = (int) ($it['id'] ?? 0);
                if ($id > 0 && isset($prioMap[$id])) {
                    $top[] = $it;
                    continue;
                }
                $nLow    = mb_strtolower((string) ($it['name'] ?? ''), 'UTF-8');
                $matched = false;
                foreach ($terms as $t) {
                    if ($t !== '' && str_contains($nLow, $t)) {
                        $matched = true;
                        break;
                    }
                }
                if ($matched) {
                    $mid[] = $it;
                } else {
                    $rest[] = $it;
                }
            }
            return array_slice(array_merge($top, $mid, $rest), 0, $limit);
        };

        $cityTerms  = array_merge($tokens['bigrams'], $tokens['words']);
        $paxTerms   = array_merge($tokens['words'], array_map(static fn (string $p): string => substr($p, -7), $tokens['phones']));
        $vehTerms   = array_merge($tokens['words'], array_map('strtolower', $tokens['plates']));

        // Prioritaskan kandidat hasil cocok lokal/token agar tidak pernah terpotong urutan abjad
        $promptCities = $prioritize($masters['cities'], [
            (int) ($localParsed['pickup_point_city_id'] ?? 0),
            (int) ($localParsed['delivery_point_city_id'] ?? 0),
        ], $cityTerms, 25);
        $promptDists = $prioritize($masters['districts'], [
            (int) ($localParsed['pickup_point_district_id'] ?? 0),
            (int) ($localParsed['delivery_point_district_id'] ?? 0),
        ], $cityTerms, 20);
        $promptPax = $prioritize($masters['passengers'], [(int) ($localParsed['passenger_id'] ?? 0)], $paxTerms, 12);
        $promptVehs = $prioritize($masters['vehicles'], [(int) ($localParsed['vehicle_id'] ?? 0)], $vehTerms, 18);

        $hariIndo = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $todayTs  = strtotime($todayYmd . ' 00:00:00');
        $dowName  = $hariIndo[(int) date('w', $todayTs)] ?? '';
        $besokYmd = date('Y-m-d', strtotime('+1 day', $todayTs));
        $lusaYmd  = date('Y-m-d', strtotime('+2 days', $todayTs));

        $pilihTxt = "branches: " . $fmtList($masters['branches']) . "\n"
            . "categories: " . $fmtList($masters['categories']) . "\n"
            . "vehicles: " . $fmtList($promptVehs) . "\n"
            . "passengers: " . $fmtList($promptPax) . "\n"
            . "cities: " . $fmtList($promptCities) . "\n"
            . "districts: " . $fmtList($promptDists);

        if ($mode === 'rental') {
            $system = "Parser cepat booking RENTAL mobil Indonesia. "
                . "Hari ini {$dowName} {$todayYmd}, besok {$besokYmd}, lusa {$lusaYmd} (tahun " . date('Y', $todayTs) . "). "
                . "Kembalikan JSON SAJA: "
                . '{"branch_id":int|null,"category_vehicle_id":int|null,"vehicle_id":int|null,"passenger_id":int|null,'
                . '"pickup_point_city_id":int|null,"pickup_point_district_id":int|null,"delivery_point_city_id":int|null,"delivery_point_district_id":int|null,'
                . '"pickup_city_name":string|null,"pickup_district_name":string|null,"delivery_city_name":string|null,"delivery_district_name":string|null,'
                . '"start_date":"YYYY-MM-DD"|null,"end_date":"YYYY-MM-DD"|null,"time":"HH:MM"|null,"trip":number|null,"bbm":number|null,'
                . '"pickup_address":string|null,"delivery_address":string|null,"total_price":number|null,"note":string|null}. '
                . 'ATURAN KERAS: Jika field TIDAK disebut di Input, WAJIB null (JANGAN tebak ID). Jika alamat hanya menyebut nama jalan/kelurahan (mis. Jl. Terusan Cikutra Baru -> Kota Bandung), isi *_city_name; *_district_name isi HANYA jika yakin kecamatannya (jika ragu, null). Sewa N hari => end_date = start_date + (N-1) hari. Jangan campur bbm ke total_price.';
        } else {
            $system = "Parser cepat booking TRAVEL Indonesia. "
                . "Hari ini {$dowName} {$todayYmd}, besok {$besokYmd}, lusa {$lusaYmd} (tahun " . date('Y', $todayTs) . "). "
                . "Kembalikan JSON SAJA: "
                . '{"branch_id":int|null,"category_vehicle_id":int|null,"vehicle_id":int|null,"passenger_id":int|null,'
                . '"pickup_point_city_id":int|null,"pickup_point_district_id":int|null,"delivery_point_city_id":int|null,"delivery_point_district_id":int|null,'
                . '"pickup_city_name":string|null,"pickup_district_name":string|null,"delivery_city_name":string|null,"delivery_district_name":string|null,'
                . '"date":"YYYY-MM-DD"|null,"time":"HH:MM"|null,"pickup_address":string|null,"delivery_address":string|null,"total_price":number|null,"note":string|null}. '
                . 'ATURAN KERAS: Jika field TIDAK disebut di Input, WAJIB null (JANGAN tebak ID). Jika alamat hanya menyebut nama jalan/kelurahan (mis. Jl. Terusan Cikutra Baru -> Kota Bandung), isi *_city_name berdasarkan geografi Indonesia; *_district_name isi HANYA jika yakin kecamatannya (jika ragu, null). Abaikan teks disclaimer NOTE/Syarat.';
        }

        $res = ai_chat_json([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => "Pilihan:\n{$pilihTxt}\nInput:\n{$cleanRaw}"],
        ], ['_purpose' => 'fast_json', 'max_tokens' => 650, 'stream' => false], 8, 3);

        if (!empty($res['ok']) && !empty($res['data']) && is_array($res['data'])) {
            $rawCandidate = $res['data'];
            $usedAi       = true;
            $aiProvider   = (string) ($res['provider'] ?? 'ai');
            $aiModel      = (string) ($res['model'] ?? '');
        }
    }

    // Merge cerdas LLM + fakta deterministik lokal + anti-halusinasi field tak disebut user
    $explicitPriceUser = isset($localParsed['total_price']) && (int) $localParsed['total_price'] > 0;
    if (!$usedAi || !$rawCandidate) {
        $rawCandidate = $localParsed;
    } else {
        $rawLower         = mb_strtolower($cleanRaw, 'UTF-8');
        $rawNoBranchLow   = preg_replace('/\b(?:cabang|kantor|pool)\s+[a-z0-9.\-]+(?:\s+[a-z0-9.\-]+)?\b/iu', ' ', $rawLower) ?? $rawLower;
        $rawExpandedLower = _booking_ai_expand_geo_aliases($rawNoBranchLow);

        // Guard 1: Hapus ID cabang/penumpang/kendaraan/geo dari LLM bila label/namanya sama sekali tidak ada di teks & tidak lolos parser lokal
        if (empty($localParsed['branch_id']) && !empty($rawCandidate['branch_id'])) {
            $bLbl = mb_strtolower((string) ($peta['branch_id'][(int) $rawCandidate['branch_id']] ?? ''), 'UTF-8');
            $bWords = array_filter(preg_split('/[\s\-–|\/]+/u', $bLbl) ?: [], static fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 3 && !in_array($w, ['cabang', 'kantor', 'tangerang', 'jakarta', 'selatan'], true));
            $bHit = false;
            foreach ($bWords as $bw) {
                if (str_contains($rawLower, $bw)) {
                    $bHit = true;
                    break;
                }
            }
            if (!$bHit) {
                unset($rawCandidate['branch_id']);
            }
        }
        if (empty($localParsed['passenger_id']) && !empty($rawCandidate['passenger_id'])) {
            $pLbl = (string) ($peta['passenger_id'][(int) $rawCandidate['passenger_id']] ?? '');
            $pParts = explode(' - ', $pLbl, 2);
            $pNm = mb_strtolower(trim($pParts[0]), 'UTF-8');
            $pPh = isset($pParts[1]) ? _booking_ai_norm_phone($pParts[1]) : '';
            $pHit = false;
            if ($pPh !== '' && !empty($tokens['phones'])) {
                foreach ($tokens['phones'] as $inP) {
                    if ($inP === $pPh || substr($inP, -9) === substr($pPh, -9)) {
                        $pHit = true;
                        break;
                    }
                }
            }
            if (!$pHit && $pNm !== '') {
                foreach (preg_split('/\s+/u', $pNm) ?: [] as $nw) {
                    if (mb_strlen($nw, 'UTF-8') >= 4 && preg_match('/\b' . preg_quote($nw, '/') . '\b/u', $rawLower)) {
                        $pHit = true;
                        break;
                    }
                }
            }
            if (!$pHit) {
                unset($rawCandidate['passenger_id']);
            }
        }
        if (empty($localParsed['vehicle_id']) && !empty($rawCandidate['vehicle_id'])) {
            $vLbl = mb_strtolower((string) ($peta['vehicle_id'][(int) $rawCandidate['vehicle_id']] ?? ''), 'UTF-8');
            $vWords = array_filter(preg_split('/[\s\-–\/]+/u', $vLbl) ?: [], static fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 4 && !in_array($w, ['toyota', 'isuzu', 'honda', 'suzuki', 'daihatsu', 'mitsubishi', 'putih', 'hitam', 'silver', 'grey', 'biru', 'merah'], true));
            $vHit = false;
            $rawCmp = strtoupper((string) preg_replace('/\s+/', '', $cleanRaw));
            foreach ($vWords as $vw) {
                if (str_contains($rawLower, $vw) || str_contains($rawCmp, strtoupper($vw))) {
                    $vHit = true;
                    break;
                }
            }
            if (!$vHit) {
                unset($rawCandidate['vehicle_id']);
            }
        }
        foreach (['pickup_point_city_id', 'delivery_point_city_id'] as $ck) {
            if (!empty($rawCandidate[$ck])) {
                $llmCName  = $peta[$ck][(int) $rawCandidate[$ck]] ?? '';
                $llmCClean = $llmCName !== '' ? _booking_ai_clean_geo_name($llmCName) : '';
                if ($llmCClean === '' || !preg_match('/\b' . preg_quote($llmCClean, '/') . '\b/u', $rawExpandedLower)) {
                    if (!empty($localParsed[$ck])) {
                        $rawCandidate[$ck] = $localParsed[$ck];
                    } else {
                        unset($rawCandidate[$ck]);
                    }
                }
            }
        }
        $cityCleanGuardSet = [];
        foreach ($masters['cities'] as $mc) {
            $mcc = _booking_ai_clean_geo_name((string) $mc['name']);
            if ($mcc !== '') {
                $cityCleanGuardSet[$mcc] = true;
            }
        }
        foreach (['pickup_point_district_id', 'delivery_point_district_id'] as $dk) {
            if (empty($localParsed[$dk]) && !empty($rawCandidate[$dk])) {
                $llmDName = mb_strtolower(trim((string) ($peta[$dk][(int) $rawCandidate[$dk]] ?? '')), 'UTF-8');
                $isHomonimCity = ($llmDName !== '' && isset($cityCleanGuardSet[$llmDName])
                    && !preg_match('/\bkec(?:amatan)?\.?\s+' . preg_quote($llmDName, '/') . '\b/u', $rawExpandedLower));
                if ($llmDName === '' || $isHomonimCity || !preg_match('/\b' . preg_quote($llmDName, '/') . '\b/u', $rawExpandedLower)) {
                    unset($rawCandidate[$dk]);
                }
            }
        }

        // Resolve nama kota/kecamatan inferensi jalan dari LLM HANYA bila sisi tsb memang memiliki teks alamat/klausa lokasi
        $hasPickupText = !empty($cleanClauses['pickup']) || !empty($localParsed['pickup_address']) || !empty($localParsed['pickup_point_city_id']);
        $hasDeliveryText = !empty($cleanClauses['delivery']) || !empty($localParsed['delivery_address']) || !empty($localParsed['delivery_point_city_id']);
        foreach ([
            ['side' => 'pickup', 'has' => $hasPickupText],
            ['side' => 'delivery', 'has' => $hasDeliveryText],
        ] as $geoSide) {
            $sd   = $geoSide['side'];
            $cKey = $sd . '_point_city_id';
            $dKey = $sd . '_point_district_id';
            $pKey = $sd . '_point_province_id';
            if ($geoSide['has'] && empty($localParsed[$cKey]) && empty($rawCandidate[$cKey])) {
                $cName = trim((string) ($rawCandidate[$sd . '_city_name'] ?? ''));
                $dName = trim((string) ($rawCandidate[$sd . '_district_name'] ?? ''));
                if ($cName !== '' || $dName !== '') {
                    $resolved = _booking_ai_resolve_geo_by_name($cName, $dName, $masters['route_city_ids']);
                    if ($resolved['city_id'] > 0) {
                        $rawCandidate[$cKey]              = $resolved['city_id'];
                        $peta[$cKey][$resolved['city_id']] = $resolved['city_name'];
                        if ($resolved['province_id'] > 0) {
                            $rawCandidate[$pKey] = $resolved['province_id'];
                        }
                        if ($resolved['district_id'] > 0) {
                            $rawCandidate[$dKey]                  = $resolved['district_id'];
                            $peta[$dKey][$resolved['district_id']] = $resolved['district_name'];
                        }
                    }
                }
            }
        }

        // Guard 2: Hapus time/trip/note dari LLM bila tidak berdasar atau menyalin disclaimer boilerplate
        if (empty($localParsed['time']) && !empty($rawCandidate['time'])
            && !preg_match('/\b(?:jam|pukul|pkl|wib|wita|wit|pagi|siang|sore|malam|malem)\b|\b\d{1,2}[:.]\d{2}\b/iu', $cleanRaw)) {
            unset($rawCandidate['time']);
        }
        if (empty($localParsed['trip']) && !empty($rawCandidate['trip'])
            && !preg_match('/\b(?:\d+\s*km|trip|jarak)\b/iu', $cleanRaw)) {
            unset($rawCandidate['trip']);
        }
        if (empty($localParsed['note']) && !empty($rawCandidate['note'])
            && preg_match('/\bjika\s+barang\b|\bkejar\s+waktu\b|\bmemilih\s+travel\s+carter\b/iu', (string) $rawCandidate['note'])) {
            unset($rawCandidate['note']);
        }

        // Prioritaskan fakta deterministik lokal untuk tanggal tervalidasi, penumpang via HP, BBM terpisah, dan kecamatan pasti
        foreach (['passenger_id', 'date', 'start_date', 'end_date', 'duration_days', 'bbm', 'trip', 'pickup_point_district_id', 'delivery_point_district_id'] as $detKey) {
            if (!empty($localParsed[$detKey])) {
                if ($detKey === 'date' || $detKey === 'start_date' || $detKey === 'end_date' || $detKey === 'duration_days') {
                    // Selalu hormati hasil parsing tanggal lokal bila valid pada jendela hari ini (menghindari halusinasi tahun/bulan LLM)
                    $rawCandidate[$detKey] = $localParsed[$detKey];
                } elseif ($detKey === 'passenger_id' && $paxByPhone) {
                    // Kecocokan nomor HP persis selalu mengalahkan tebakan LLM
                    $rawCandidate['passenger_id'] = $localParsed['passenger_id'];
                } elseif (empty($rawCandidate[$detKey]) || (isset($peta[$detKey]) && !isset($peta[$detKey][(int) $rawCandidate[$detKey]]))) {
                    $rawCandidate[$detKey] = $localParsed[$detKey];
                }
            }
        }
        // Pastikan bbm tidak ikut masuk menjadi total_price jika user hanya menyebut bbm
        if (!$explicitPriceUser && !empty($localParsed['bbm']) && isset($rawCandidate['total_price'])
            && (int) $rawCandidate['total_price'] === (int) $localParsed['bbm']) {
            unset($rawCandidate['total_price']);
        }
        // Lengkapi field lain yang terlewat LLM
        foreach ($localParsed as $lk => $lv) {
            if (!isset($rawCandidate[$lk]) || $rawCandidate[$lk] === '' || $rawCandidate[$lk] === 0 || $rawCandidate[$lk] === '0') {
                $rawCandidate[$lk] = $lv;
            }
        }
    }

    $candidate = ai_sanitize_candidate($rawCandidate, $peta, $fields);

    // Validasi tanggal pada rentang aman H-1..H+180
    if ($mode === 'rental') {
        foreach (['start_date', 'end_date'] as $dk) {
            if (isset($candidate[$dk]) && !_booking_ai_is_valid_date_window((string) $candidate[$dk], $todayYmd)) {
                unset($candidate[$dk]);
            }
        }
        if (empty($candidate['start_date']) && !empty($localParsed['start_date'])) {
            $candidate['start_date'] = $localParsed['start_date'];
        }
        if (!empty($candidate['start_date'])) {
            if (empty($candidate['end_date']) || $candidate['end_date'] < $candidate['start_date']) {
                $candidate['end_date'] = !empty($localParsed['end_date']) && $localParsed['end_date'] >= $candidate['start_date']
                    ? $localParsed['end_date']
                    : $candidate['start_date'];
            }
            $days = (int) round((strtotime((string) $candidate['end_date']) - strtotime((string) $candidate['start_date'])) / 86400) + 1;
            if ($days >= 1) {
                $candidate['duration_days'] = $days;
            }
        }
    } else {
        if (isset($candidate['date']) && !_booking_ai_is_valid_date_window((string) $candidate['date'], $todayYmd)) {
            unset($candidate['date']);
        }
        if (empty($candidate['date']) && !empty($localParsed['date'])) {
            $candidate['date'] = $localParsed['date'];
        }
    }

    // Validasi HH:MM
    if (isset($candidate['time'])) {
        $tClean = str_replace('.', ':', trim((string) $candidate['time']));
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)/', $tClean, $tm)) {
            $candidate['time'] = sprintf('%02d:%02d', (int) $tm[1], (int) $tm[2]);
        } else {
            unset($candidate['time']);
        }
    }

    // Normalisasi angka harga, bbm, trip
    foreach (['total_price', 'bbm'] as $numF) {
        if (isset($candidate[$numF])) {
            $numClean = preg_replace('/[^\d]/', '', (string) $candidate[$numF]);
            if ($numClean !== '' && (int) $numClean >= 1000) {
                $candidate[$numF] = (int) $numClean;
            } else {
                unset($candidate[$numF]);
            }
        }
    }
    if (isset($candidate['trip'])) {
        $tripFloat = (float) str_replace(',', '.', preg_replace('/[^\d.,]/', '', (string) $candidate['trip']));
        if ($tripFloat > 0) {
            $candidate['trip'] = (string) $tripFloat;
        } else {
            unset($candidate['trip']);
        }
    }

    // Sinkronisasi kategori dari kendaraan yang dipilih bila category_vehicle_id masih kosong
    $db = db();
    if (!empty($candidate['vehicle_id']) && empty($candidate['category_vehicle_id'])) {
        $stVc = $db->prepare('SELECT category_vehicle_id FROM vehicles WHERE id = ? AND company_id = ? LIMIT 1');
        $vid  = (int) $candidate['vehicle_id'];
        $stVc->bind_param('ii', $vid, $cid);
        $stVc->execute();
        $vCatId = (int) ($stVc->get_result()->fetch_column() ?: 0);
        $stVc->close();
        if ($vCatId > 0 && isset($peta['category_vehicle_id'][$vCatId])) {
            $candidate['category_vehicle_id'] = $vCatId;
        }
    }

    // Sinkronisasi konsistensi Geo: District -> City -> Province
    $provNames = [];
    $loadProvName = static function (int $provId) use ($db, &$provNames): string {
        if ($provId <= 0) {
            return '';
        }
        if (isset($provNames[$provId])) {
            return $provNames[$provId];
        }
        $st = $db->prepare('SELECT name FROM provinces WHERE id = ? LIMIT 1');
        $st->bind_param('i', $provId);
        $st->execute();
        $name = (string) ($st->get_result()->fetch_column() ?: '');
        $st->close();
        if ($name !== '') {
            $provNames[$provId] = $name;
        }
        return $name;
    };

    foreach (['pickup', 'delivery'] as $side) {
        $distKey = $side . '_point_district_id';
        $cityKey = $side . '_point_city_id';
        $provKey = $side . '_point_province_id';

        if (!empty($candidate[$distKey])) {
            $dInfo = resolve_district_info((int) $candidate[$distKey]);
            if ($dInfo) {
                $candidate[$distKey] = $dInfo['id'];
                $peta[$distKey][$dInfo['id']] = $dInfo['name'];
                if ($dInfo['city_id'] > 0) {
                    $candidate[$cityKey] = $dInfo['city_id'];
                    if (!isset($peta[$cityKey][$dInfo['city_id']])) {
                        $stCn = $db->prepare('SELECT name FROM cities WHERE id = ? LIMIT 1');
                        $stCn->bind_param('i', $dInfo['city_id']);
                        $stCn->execute();
                        $cName = (string) ($stCn->get_result()->fetch_column() ?: '');
                        $stCn->close();
                        if ($cName !== '') {
                            $peta[$cityKey][$dInfo['city_id']] = $cName;
                        }
                    }
                }
                if ($dInfo['province_id'] > 0) {
                    $candidate[$provKey] = $dInfo['province_id'];
                    $pName = $loadProvName($dInfo['province_id']);
                    if ($pName !== '') {
                        $peta[$provKey][$dInfo['province_id']] = $pName;
                    }
                }
            } else {
                unset($candidate[$distKey]);
            }
        }
        if (!empty($candidate[$cityKey]) && empty($candidate[$provKey])) {
            $pid = resolve_city_province_id((int) $candidate[$cityKey]);
            if ($pid > 0) {
                $candidate[$provKey] = $pid;
                $pName = $loadProvName($pid);
                if ($pName !== '') {
                    $peta[$provKey][$pid] = $pName;
                }
            }
        }
    }

    // Lookup tarif resmi rute Travel / Rental jika harga belum diisi user dan kedua kota terdeteksi
    $tariffSource = !empty($candidate['total_price']) ? 'explicit' : 'none';
    $routeInfo    = null;
    if (!empty($candidate['pickup_point_city_id']) && !empty($candidate['delivery_point_city_id'])) {
        $routeMatch = travel_lookup_route_tariff(
            $cid,
            (int) $candidate['pickup_point_city_id'],
            (int) $candidate['delivery_point_city_id'],
            (int) ($candidate['category_vehicle_id'] ?? 0),
            (int) ($candidate['pickup_point_district_id'] ?? 0),
            (int) ($candidate['delivery_point_district_id'] ?? 0),
            $mode
        );
        if ($routeMatch) {
            if (empty($candidate['category_vehicle_id']) && !empty($routeMatch['category_vehicle_id'])) {
                $rcid = (int) $routeMatch['category_vehicle_id'];
                if (isset($peta['category_vehicle_id'][$rcid])) {
                    $candidate['category_vehicle_id'] = $rcid;
                }
            }
            $unit     = (string) ($routeMatch['pricing_unit'] ?? ($mode === 'rental' ? 'per_day' : 'per_seat'));
            $basePrc  = (float) ($routeMatch['price'] ?? 0);
            $radExtra = (int) round((float) ($routeMatch['pickup_district_extra'] ?? 0) + (float) ($routeMatch['delivery_district_extra'] ?? 0));
            $billQty  = 1;
            if ($unit === 'per_day') {
                $billQty = ($mode === 'rental') ? max(1, (int) ($candidate['duration_days'] ?? 1)) : $paxCount;
            } elseif ($unit !== 'per_vehicle') {
                $billQty = $paxCount;
            }
            $calcRouteTotal = $basePrc > 0 ? ((int) round($billQty * $basePrc) + $radExtra) : 0;
            $routeInfo = [
                'id'           => (int) $routeMatch['id'],
                'name'         => (string) ($routeMatch['name'] ?? ''),
                'unit_price'   => (int) round($basePrc),
                'pricing_unit' => $unit,
                'bill_qty'     => $billQty,
                'radius_extra' => $radExtra,
                'calc_total'   => $calcRouteTotal,
                'schedules'    => $routeMatch['schedules'] ?? [],
            ];
            if (empty($candidate['total_price']) && $calcRouteTotal > 0) {
                $candidate['total_price'] = $calcRouteTotal;
                $tariffSource             = 'route';
            }
        }
    }

    // Deteksi pelanggan baru jika passenger_id belum cocok
    $newPassenger = null;
    if (empty($candidate['passenger_id'])) {
        $extractedPax = _booking_ai_extract_new_passenger($raw);
        $candName     = $extractedPax['name'];
        $candPhone    = $extractedPax['phone'];

        if ($candPhone !== '') {
            $suf = substr($candPhone, -9);
            $lk  = '%' . $suf . '%';
            $stCk = $db->prepare(
                "SELECT id, CONCAT(name, IF(COALESCE(phone_number,'')='', '', CONCAT(' - ', phone_number))) AS label
                   FROM passengers
                  WHERE company_id = ? AND COALESCE(phone_number,'') <> ''
                    AND REPLACE(REPLACE(REPLACE(REPLACE(phone_number, '-', ''), ' ', ''), '.', ''), '+', '') LIKE ?
                  LIMIT 1"
            );
            $stCk->bind_param('is', $cid, $lk);
            $stCk->execute();
            $hit = $stCk->get_result()->fetch_assoc();
            $stCk->close();
            if ($hit) {
                $pid = (int) $hit['id'];
                $candidate['passenger_id']       = $pid;
                $peta['passenger_id'][$pid]      = (string) $hit['label'];
            }
        }
        if (empty($candidate['passenger_id']) && $candName !== '') {
            $stNm = $db->prepare(
                "SELECT id, CONCAT(name, IF(COALESCE(phone_number,'')='', '', CONCAT(' - ', phone_number))) AS label
                   FROM passengers
                  WHERE company_id = ? AND LOWER(TRIM(name)) = LOWER(TRIM(?))
                  LIMIT 1"
            );
            $stNm->bind_param('is', $cid, $candName);
            $stNm->execute();
            $hitNm = $stNm->get_result()->fetch_assoc();
            $stNm->close();
            if ($hitNm) {
                $pid = (int) $hitNm['id'];
                $candidate['passenger_id']  = $pid;
                $peta['passenger_id'][$pid] = (string) $hitNm['label'];
            } else {
                $newPassenger = ['name' => $candName, 'phone' => $candPhone];
            }
        }
    }

    $elapsedMs = (int) round((microtime(true) - $tStart) * 1000);

    return [
        'ok'            => true,
        'candidate'     => $candidate,
        'peta'          => $peta,
        'new_passenger' => $newPassenger,
        'fallback'      => !$usedAi,
        'provider'      => $aiProvider,
        'model'         => $aiModel,
        'elapsed_ms'    => $elapsedMs,
        'tariff_source' => $tariffSource,
        'route_info'    => $routeInfo,
        'pax_count'     => $paxCount,
    ];
}

/** Endpoint JSON AI Quick-Fill untuk `pages/travel/bookings/ai_parse.php` dan `pages/rental/bookings/ai_parse.php`. */
function booking_ai_parse_handle(string $mode = 'travel'): void
{
    $mode = ($mode === 'rental') ? 'rental' : 'travel';
    require_permission($mode === 'rental' ? 'rental.manage' : 'travel.manage');

    header('Content-Type: application/json; charset=utf-8');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Metode harus POST.']);
        exit;
    }
    verify_csrf();

    $raw = trim((string) ($_POST['text'] ?? ''));
    if ($raw === '') {
        $jsonBody = json_decode((string) file_get_contents('php://input'), true);
        if (is_array($jsonBody) && isset($jsonBody['text'])) {
            $raw = trim((string) $jsonBody['text']);
        }
    }
    if ($raw === '' || mb_strlen($raw, 'UTF-8') > 1500) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => 'Teks 1–1500 karakter.']);
        exit;
    }

    $cid = require_active_company();

    // Bebaskan lock session PHP sebelum memanggil database ekstensif & HTTP AI agar request paralel tidak mengantre
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $res = booking_ai_parse_run($mode, $raw, $cid);
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
}
