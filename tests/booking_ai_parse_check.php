<?php
/**
 * Integration & Regression Check: Engine AI Quick-Fill Booking (`booking_ai_parse.php` + `ai.php`).
 *
 * Menguji 29 skenario parsing deterministik Travel & Rental (tanggal Indo, range, minggu/hari,
 * jam malam/siang, geo alias & bigram kecamatan, alamat berkoma, WA multiline, normalisasi HP,
 * BBM vs DP vs Total Harga, tarif resmi rute Travel x pax, plat kendaraan, cabang, & fast_json routing).
 *
 * Usage:
 *   C:\xampp\php\php.exe tests/booking_ai_parse_check.php
 *   C:\xampp\php\php.exe tests/booking_ai_parse_check.php --live-ai
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/booking_ai_parse.php';

$db = db();
$liveAiMode = in_array('--live-ai', $argv ?? [], true);

$passes = 0;
$fails  = 0;
function bap_ok(bool $cond, string $msg): void
{
    global $passes, $fails;
    if ($cond) {
        $passes++;
        echo "  ok    {$msg}\n";
    } else {
        $fails++;
        echo "  FAIL  {$msg}\n";
    }
}

$CID = 996;
$cleanup = static function () use ($db, $CID): void {
    $db->query("DELETE FROM rutes WHERE company_id = {$CID}");
    $db->query("DELETE FROM vehicles WHERE company_id = {$CID}");
    $db->query("DELETE FROM model_units WHERE company_id = {$CID}");
    $db->query("DELETE FROM brand_vehicles WHERE company_id = {$CID}");
    $db->query("DELETE FROM category_vehicles WHERE company_id = {$CID}");
    $db->query("DELETE FROM passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM branches WHERE company_id = {$CID}");
    $db->query("DELETE FROM companies WHERE id = {$CID}");
};
$cleanup();

try {
    echo "=== 1. AI PURPOSE ROUTING CHECK ===\n";
    $fastCfg = _ai_provider_configs('fast_json');
    $jsonCfg = _ai_provider_configs('json');
    $chatCfg = _ai_provider_configs('chat');
    if (count($fastCfg) >= 2 && defined('AI_FALLBACK_API_KEY') && AI_FALLBACK_API_KEY !== '') {
        bap_ok($fastCfg[0]['name'] === 'fallback_deepseek', 'fast_json prioritas pertama adalah fallback_deepseek');
        $primFast = null;
        foreach ($fastCfg as $p) {
            if ($p['name'] === 'primary_antigravity') {
                $primFast = $p;
            }
        }
        if ($primFast !== null) {
            bap_ok(!preg_match('/-(medium|high|xhigh|max)$/i', $primFast['model']), 'fast_json menurunkan effort Antigravity ke -low (' . $primFast['model'] . ')');
        }
    } else {
        bap_ok(true, 'fast_json routing melewati provider opsional yang belum dikonfigurasi');
    }
    if (count($jsonCfg) >= 1 && defined('AI_PRIMARY_API_KEY') && AI_PRIMARY_API_KEY !== '') {
        bap_ok($jsonCfg[0]['name'] === 'primary_antigravity', 'json normal tetap mempertahankan primary_antigravity di urutan 1');
        bap_ok($chatCfg[0]['name'] === 'primary_antigravity', 'chat normal tetap mempertahankan primary_antigravity di urutan 1');
    }

    echo "\n=== 2. SETUP FIXTURE MULTI-CASE (COMPANY #{$CID}) ===\n";
    $findDistrict = static function (string $distLike, string $cityLike = '') use ($db): ?array {
        $dl = '%' . $distLike . '%';
        if ($cityLike !== '') {
            $cl = '%' . $cityLike . '%';
            $st = $db->prepare(
                "SELECT d.id, d.city_id, d.province_id, d.name, c.name AS city_name
                   FROM districts d JOIN cities c ON c.id = d.city_id
                  WHERE d.name LIKE ? AND c.name LIKE ? LIMIT 1"
            );
            $st->bind_param('ss', $dl, $cl);
        } else {
            $st = $db->prepare(
                "SELECT d.id, d.city_id, d.province_id, d.name, c.name AS city_name
                   FROM districts d JOIN cities c ON c.id = d.city_id
                  WHERE d.name LIKE ? LIMIT 1"
            );
            $st->bind_param('s', $dl);
        }
        $st->execute();
        $row = $st->get_result()->fetch_assoc() ?: null;
        $st->close();
        return $row;
    };
    $findCity = static function (string $cityLike) use ($db): ?array {
        $cl = '%' . $cityLike . '%';
        $st = $db->prepare("SELECT id, province_id, name FROM cities WHERE name LIKE ? ORDER BY CASE WHEN name LIKE 'Kota %' THEN 0 ELSE 1 END, id ASC LIMIT 1");
        $st->bind_param('s', $cl);
        $st->execute();
        $row = $st->get_result()->fetch_assoc() ?: null;
        $st->close();
        return $row;
    };

    $dPondokAren   = $findDistrict('Pondok Aren', 'Tangerang Selatan');
    $dCipondoh     = $findDistrict('Cipondoh', 'Tangerang');
    $dCikarangBrt  = $findDistrict('Cikarang Barat', 'Bekasi');
    $cTangsel      = $findCity('Tangerang Selatan');
    $cBandung      = $findCity('Kota Bandung') ?: $findCity('Bandung');
    $cCirebon      = $findCity('Kota Cirebon') ?: $findCity('Cirebon');
    $cJaksel       = $findCity('Jakarta Selatan');
    $cJakpus       = $findCity('Jakarta Pusat');
    $cBogorKab     = $findCity('Kabupaten Bogor');
    $cMajalengka   = $findCity('Majalengka');

    bap_ok($dPondokAren !== null && $dCipondoh !== null && $dCikarangBrt !== null, 'Referensi kecamatan multi-kata tersedia di DB');
    bap_ok($cTangsel !== null && $cBandung !== null && $cCirebon !== null && $cJaksel !== null && $cJakpus !== null && $cBogorKab !== null && $cMajalengka !== null, 'Referensi kota rute & alias tersedia di DB');

    $db->query("INSERT INTO companies (id, group_id, code, name, phone_number, is_active) VALUES ({$CID}, 1, 'TST996', 'Uji AI Parse 996', '08111111996', 1)");
    $db->query("INSERT INTO branches (id, company_id, code, name, phone_number, is_active) VALUES
        (996001, {$CID}, 'HO-RGC', 'Cabang Regency - Tangerang', '081100001', 1),
        (996002, {$CID}, 'CBG-PML', 'Cabang Pamulang - Tangerang Selatan', '081100002', 1)");

    $db->query("INSERT INTO passengers (id, company_id, code, name, phone_number) VALUES
        (996001, {$CID}, 'PAX-01', 'Ahmad Fauzi', '6281234567890'),
        (996002, {$CID}, 'PAX-02', 'Dewi Sartika', '081398765432')");

    $db->query("INSERT INTO category_vehicles (id, company_id, code, name, service_type, pricing_unit, is_active, created_user) VALUES
        (996011, {$CID}, 'REG', 'Travel Reguler', 'travel', 'per_seat', 1, 'test'),
        (996012, {$CID}, 'PKT', 'Paket Dokumen/Barang', 'travel', 'per_package', 1, 'test'),
        (996013, {$CID}, 'HWN', 'Paket Hewan', 'travel', 'per_package', 1, 'test'),
        (996014, {$CID}, 'CHC', 'Carter Drop Hiace', 'travel', 'per_vehicle', 1, 'test'),
        (996021, {$CID}, 'SMV', 'Sewa Mini Bus', 'rental', 'per_day', 1, 'test'),
        (996022, {$CID}, 'SHC', 'Sewa Hiace', 'rental', 'per_day', 1, 'test')");

    $db->query("INSERT INTO brand_vehicles (id, company_id, code, name) VALUES (996001, {$CID}, 'TYT', 'Toyota')");
    $db->query("INSERT INTO model_units (id, company_id, brand_id, code, name) VALUES
        (996001, {$CID}, 996001, 'HAC', 'Hiace Premio'),
        (996002, {$CID}, 996001, 'AVZ', 'Avanza')");
    $db->query("INSERT INTO vehicles (id, company_id, brand_id, model_unit_id, category_vehicle_id, frame_number, machine_number, seat, production_year, vehicle_color, vehicle_number, ownership, is_active) VALUES
        (996001, {$CID}, 996001, 996001, 996022, 'FRM9961', 'MCH9961', 14, 2024, 'Putih', 'B 9961 AI', 'Internal', 1),
        (996002, {$CID}, 996001, 996002, 996021, 'FRM9962', 'MCH9962', 7, 2024, 'Hitam', 'B 9962 AI', 'Internal', 1)");

    if ($cTangsel && $cBandung && $cJaksel && $cCirebon) {
        $stRt = $db->prepare("INSERT INTO rutes (company_id, code, name, pickup_point_city_id, delivery_point_city_id, category_vehicle_id, min_price, price, max_price, is_active, created_user)
            VALUES (?, ?, ?, ?, ?, ?, 150000, ?, 400000, 1, 'test')");
        $rtCode1 = 'RT-TGS-BDG';
        $rtName1 = 'Tangsel - Bandung';
        $p1 = 225000.0;
        $catReg = 996011;
        $stRt->bind_param('issiiid', $CID, $rtCode1, $rtName1, $cTangsel['id'], $cBandung['id'], $catReg, $p1);
        $stRt->execute();

        $rtCode2 = 'RT-JKS-CRB';
        $rtName2 = 'Jaksel - Cirebon';
        $p2 = 250000.0;
        $stRt->bind_param('issiiid', $CID, $rtCode2, $rtName2, $cJaksel['id'], $cCirebon['id'], $catReg, $p2);
        $stRt->execute();
        $stRt->close();
    }

    $TODAY = '2026-12-01'; // Hari Selasa
    $runLocal = static fn (string $mode, string $text): array => booking_ai_parse_run($mode, $text, $CID, [
        'use_ai' => false,
        'today'  => $TODAY,
    ]);

    echo "\n=== 3. UJI 29 KASUS DETERMINISTIK TRAVEL & RENTAL ===\n";

    // Case 1: Travel reguler lengkap + nama terdaftar + besok + jam 08.00
    $r1 = $runLocal('travel', 'Travel reguler Ahmad Fauzi besok jam 08.00 jemput Pondok Aren Tangsel antar ke Bandung');
    bap_ok(!empty($r1['ok']) && ($r1['candidate']['passenger_id'] ?? 0) === 996001, 'C1: Nama penumpang eksisting cocok');
    bap_ok(($r1['candidate']['date'] ?? '') === '2026-12-02' && ($r1['candidate']['time'] ?? '') === '08:00', 'C1: besok & jam 08.00 -> 2026-12-02 08:00');
    bap_ok((int) ($r1['candidate']['pickup_point_district_id'] ?? 0) === (int) $dPondokAren['id']
        && (int) ($r1['candidate']['delivery_point_city_id'] ?? 0) === (int) $cBandung['id'], 'C1: Geo Pondok Aren Tangsel -> Bandung');
    bap_ok((int) ($r1['candidate']['category_vehicle_id'] ?? 0) === 996011, 'C1: Kategori Travel Reguler (REG)');

    // Case 2: HP terformat dash 0812-3456-7890 cocok dengan 6281234567890
    $r2 = $runLocal('travel', 'Booking travel no hp 0812-3456-7890 tgl 5 Des dari Jaksel ke Cirebon');
    bap_ok((int) ($r2['candidate']['passenger_id'] ?? 0) === 996001, 'C2: Normalisasi HP 0812-3456-7890 cocok ke 6281234567890');
    bap_ok(($r2['candidate']['date'] ?? '') === '2026-12-05', 'C2: Tanggal bulan Indonesia "5 Des" -> 2026-12-05');

    // Case 3: Pelanggan baru a.n. Rina Kusuma + HP
    $r3 = $runLocal('travel', 'Travel a.n. Rina Kusuma 0857-9988-7766 besok Tangsel ke Bandung');
    bap_ok(empty($r3['candidate']['passenger_id'])
        && ($r3['new_passenger']['name'] ?? '') === 'Rina Kusuma'
        && ($r3['new_passenger']['phone'] ?? '') === '6285799887766', 'C3: Pelanggan baru a.n. Rina Kusuma & normalisasi HP 628...');

    // Case 4: Sapaan kasual WA & kata "antar" tidak boleh memicu false-positive pelanggan baru
    $r4 = $runLocal('travel', 'Halo kak mau pesan travel besok ke Bandung');
    bap_ok(empty($r4['new_passenger']), 'C4: "Halo kak mau pesan travel" tidak menghasilkan new_passenger palsu');
    $r4b = $runLocal('travel', 'Travel reguler 2 orang besok jam 08.00 jemput Pondok Aren Tangsel antar ke Cirebon');
    bap_ok(empty($r4b['new_passenger']), 'C4b: Kata "antar" tidak menghasilkan new_passenger palsu "Tar"');

    // Case 5: Input noise / basa-basi tanpa entitas
    $r5 = $runLocal('travel', 'halo min apa kabar tes 123 oke sip');
    bap_ok(!empty($r5['ok']) && empty($r5['candidate']), 'C5: Noise input mengembalikan candidate kosong tanpa halusinasi');

    // Case 6: Geo aliases jaksel, crb, tangsel, bdg, mjl
    $r6 = $runLocal('travel', 'Travel dari jaksel ke mjl lusa jam 09.00');
    bap_ok((int) ($r6['candidate']['pickup_point_city_id'] ?? 0) === (int) $cJaksel['id']
        && (int) ($r6['candidate']['delivery_point_city_id'] ?? 0) === (int) $cMajalengka['id'], 'C6: Alias jaksel -> mjl terdeteksi akurat');
    bap_ok(($r6['candidate']['date'] ?? '') === '2026-12-03', 'C6: Relative "lusa" -> 2026-12-03');

    // Case 7: Multi-word district Cikarang Barat + sinkron Kota/Provinsi
    $r7 = $runLocal('travel', 'Travel jemput di Cikarang Barat antar ke Kota Bandung hari ini');
    bap_ok((int) ($r7['candidate']['pickup_point_district_id'] ?? 0) === (int) $dCikarangBrt['id']
        && (int) ($r7['candidate']['pickup_point_city_id'] ?? 0) === (int) $dCikarangBrt['city_id']
        && (int) ($r7['candidate']['pickup_point_province_id'] ?? 0) === (int) $dCikarangBrt['province_id'], 'C7: Multi-kata Cikarang Barat + city/province sinkron');
    bap_ok(($r7['candidate']['date'] ?? '') === $TODAY, 'C7: "hari ini" -> ' . $TODAY);

    // Case 8: Alamat berkoma & bernomor jalan + Kecamatan Cipondoh
    $r8 = $runLocal('travel', 'Jemput Jl. Merdeka No. 12, Cipondoh, Tangerang antar ke Kota Bandung besok');
    bap_ok((int) ($r8['candidate']['pickup_point_district_id'] ?? 0) === (int) $dCipondoh['id'], 'C8: Kecamatan Cipondoh terbaca walau diapit koma');
    bap_ok(str_contains((string) ($r8['candidate']['pickup_address'] ?? ''), 'Jl. Merdeka No. 12'), 'C8: Alamat lengkap berkoma tidak terpotong di titik/koma');

    // Case 9: Klausa tujuan lebih dulu daripada jemput ("tujuan ke X jemput di Y")
    $r9 = $runLocal('travel', 'Travel tujuan ke Bandung jemput di Pondok Aren Tangsel besok');
    bap_ok((int) ($r9['candidate']['pickup_point_district_id'] ?? 0) === (int) $dPondokAren['id']
        && (int) ($r9['candidate']['delivery_point_city_id'] ?? 0) === (int) $cBandung['id'], 'C9: Urutan terbalik (tujuan ... jemput ...) tetap benar arahnya');

    // Case 10-12: Kategori Paket Dokumen (PKT), Paket Hewan (HWN), Carter Hiace (CHC)
    $r10 = $runLocal('travel', 'Kirim paket dokumen besok dari Tangsel ke Bandung');
    bap_ok((int) ($r10['candidate']['category_vehicle_id'] ?? 0) === 996012, 'C10: Kategori Paket Dokumen -> PKT');
    $r11 = $runLocal('travel', 'Kirim paket hewan kucing besok Tangsel ke Bandung');
    bap_ok((int) ($r11['candidate']['category_vehicle_id'] ?? 0) === 996013, 'C11: Kategori Paket Hewan -> HWN');
    $r12 = $runLocal('travel', 'Carter drop hiace besok dari Jaksel ke Cirebon');
    bap_ok((int) ($r12['candidate']['category_vehicle_id'] ?? 0) === 996014, 'C12: Kategori Carter Drop Hiace -> CHC');

    // Case 13-15: Auto-tarif resmi rute Travel (1 pax, 2 pax, override explicit)
    $r13 = $runLocal('travel', 'Travel reguler Dewi Sartika besok dari Tangsel ke Bandung');
    bap_ok((int) ($r13['candidate']['total_price'] ?? 0) === 225000 && ($r13['tariff_source'] ?? '') === 'route', 'C13: Auto-lookup tarif resmi rute Tangsel-Bandung 1 pax (225000)');
    $r14 = $runLocal('travel', 'Travel reguler 2 orang besok dari Tangsel ke Bandung');
    bap_ok((int) ($r14['candidate']['total_price'] ?? 0) === 450000 && ($r14['tariff_source'] ?? '') === 'route', 'C14: Tarif resmi rute x 2 orang (450000)');
    $r15 = $runLocal('travel', 'Travel reguler 2 orang besok dari Tangsel ke Bandung harga deal 400rb');
    bap_ok((int) ($r15['candidate']['total_price'] ?? 0) === 400000 && ($r15['tariff_source'] ?? '') === 'explicit', 'C15: Harga eksplisit mengungguli tarif resmi rute');

    // Case 16-20: Tanggal H+60..H+180, rollover tahun Jan, weekday Senin depan & Jumat, format jam malam/siang/dot
    $r16 = $runLocal('travel', 'Travel tangsel ke bdg 15 Maret 2027 jam 7 malam');
    bap_ok(($r16['candidate']['date'] ?? '') === '2027-03-15' && ($r16['candidate']['time'] ?? '') === '19:00', 'C16: Tanggal > H+60 (15 Maret 2027) & jam 7 malam -> 19:00');
    $r17 = $runLocal('travel', 'Travel tangsel ke bdg tgl 12 Jan jam 2 siang');
    bap_ok(($r17['candidate']['date'] ?? '') === '2027-01-12' && ($r17['candidate']['time'] ?? '') === '14:00', 'C17: Rollover tahun "12 Jan" -> 2027-01-12 & jam 2 siang -> 14:00');
    $r18 = $runLocal('travel', 'Travel tangsel ke bdg Senin depan 07.30 malam');
    bap_ok(($r18['candidate']['date'] ?? '') === '2026-12-07' && ($r18['candidate']['time'] ?? '') === '19:30', 'C18: "Senin depan" dari Selasa 2026-12-01 -> 2026-12-07 & 07.30 malam -> 19:30');
    $r19 = $runLocal('travel', 'Travel tangsel ke bdg Jumat 09:15 wib');
    bap_ok(($r19['candidate']['date'] ?? '') === '2026-12-04' && ($r19['candidate']['time'] ?? '') === '09:15', 'C19: "Jumat" -> 2026-12-04 & 09:15');

    // Case 20-26: RENTAL date range, cross-month, durasi + per/hari, 2 minggu, BBM & DP vs Total, trip km
    $r20 = $runLocal('rental', 'Sewa mini bus tgl 10-12 Des 2026 cabang Pamulang');
    bap_ok(($r20['candidate']['start_date'] ?? '') === '2026-12-10'
        && ($r20['candidate']['end_date'] ?? '') === '2026-12-12'
        && (int) ($r20['candidate']['duration_days'] ?? 0) === 3, 'C20: Range rental 10-12 Des -> duration_days=3');
    bap_ok((int) ($r20['candidate']['branch_id'] ?? 0) === 996002, 'C20: Cabang Pamulang terdeteksi');
    bap_ok(empty($r20['candidate']['pickup_point_district_id']) && empty($r20['candidate']['pickup_point_city_id']), 'C20: "cabang Pamulang" tidak bocor menjadi lokasi penjemputan');

    $r21 = $runLocal('rental', 'Sewa hiace 30 Des - 2 Jan');
    bap_ok(($r21['candidate']['start_date'] ?? '') === '2026-12-30'
        && ($r21['candidate']['end_date'] ?? '') === '2027-01-02'
        && (int) ($r21['candidate']['duration_days'] ?? 0) === 4, 'C21: Cross-month range 30 Des - 2 Jan -> 4 hari');

    $r22 = $runLocal('rental', 'Sewa hiace 3 hari tgl 5 Des harga 500rb/hari');
    bap_ok((int) ($r22['candidate']['category_vehicle_id'] ?? 0) === 996022
        && (int) ($r22['candidate']['duration_days'] ?? 0) === 3
        && (int) ($r22['candidate']['total_price'] ?? 0) === 1500000, 'C22: Sewa Hiace 3 hari 500rb/hari -> SHC, total=1500000');

    $r23 = $runLocal('rental', 'Sewa avanza 2 minggu tgl 5 Des');
    bap_ok(($r23['candidate']['start_date'] ?? '') === '2026-12-05'
        && (int) ($r23['candidate']['duration_days'] ?? 0) === 14
        && ($r23['candidate']['end_date'] ?? '') === '2026-12-18', 'C23: "2 minggu" -> 14 hari tanpa rancu hari Minggu');

    $r24 = $runLocal('rental', 'Sewa avanza besok bbm 200rb');
    bap_ok((int) ($r24['candidate']['bbm'] ?? 0) === 200000 && !isset($r24['candidate']['total_price']), 'C24: "bbm 200rb" tidak bocor ke total_price');

    $r25 = $runLocal('rental', 'Sewa hiace besok total 1.5jt include bbm');
    bap_ok((int) ($r25['candidate']['total_price'] ?? 0) === 1500000
        && !isset($r25['candidate']['bbm'])
        && str_contains((string) ($r25['candidate']['note'] ?? ''), 'Include BBM'), 'C25: "include bbm" masuk ke note & total=1500000');

    $r26 = $runLocal('rental', 'Sewa unit B 9961 AI CBG-PML dp 300rb, total 1.2jt, bbm 200rb, trip 150 km besok');
    bap_ok((int) ($r26['candidate']['vehicle_id'] ?? 0) === 996001
        && (int) ($r26['candidate']['category_vehicle_id'] ?? 0) === 996022, 'C26: Plat B 9961 AI cocok & kategori tersinkron');
    bap_ok((int) ($r26['candidate']['branch_id'] ?? 0) === 996002, 'C26: Kode cabang CBG-PML cocok');
    bap_ok((int) ($r26['candidate']['total_price'] ?? 0) === 1200000
        && (int) ($r26['candidate']['bbm'] ?? 0) === 200000
        && (string) ($r26['candidate']['trip'] ?? '') === '150', 'C26: DP 300rb dipisah, total=1200000, bbm=200000, trip=150');

    // Case 27: Template WA Multi-baris lengkap
    $waTpl = "Nama: Dewi Sartika\nNo HP: 0813-9876-5432\nTgl: 8 Des 2026\nJam: 06.30\n"
        . "Alamat Jemput: Perum Puri Indah Blok C4, Pondok Aren, Tangsel\n"
        . "Alamat Tujuan: Stasiun Bandung, Kota Bandung\nCatatan: Bawa 2 koper besar";
    $r27 = $runLocal('travel', $waTpl);
    bap_ok((int) ($r27['candidate']['passenger_id'] ?? 0) === 996002
        && ($r27['candidate']['date'] ?? '') === '2026-12-08'
        && ($r27['candidate']['time'] ?? '') === '06:30', 'C27: Template WA multi-baris pax/tgl/jam');
    bap_ok((int) ($r27['candidate']['pickup_point_district_id'] ?? 0) === (int) $dPondokAren['id']
        && (int) ($r27['candidate']['delivery_point_city_id'] ?? 0) === (int) $cBandung['id']
        && str_contains((string) ($r27['candidate']['pickup_address'] ?? ''), 'Perum Puri Indah')
        && str_contains((string) ($r27['candidate']['note'] ?? ''), 'Bawa 2 koper'), 'C27: Template WA alamat jemput/tujuan/catatan');

    // Case 28: Template Form Pemesanan WA ber-emoji + URL + boilerplate NOTE berisi kata "travel carter" + alamat jalan tanpa kota di jemput
    $waDoorTpl = "Form Pemesanan Tiket Travel Door to Door\n"
        . "━━━━━━━━━━━━━━━━━━━━━━\n"
        . "*[https://mauratransmandiri.com*](https://mauratransmandiri.com%2A/)\n"
        . "👱♂️ Nama : Bella Vista\n"
        . "📱 No. HP : 087704409574\n"
        . "🏠 Alamat Penjemputan : Jl. Terusan Cikutra Baru No. 40A\n"
        . "🚘 Alamat Tujuan : Jl. Kebon Nanas V No. 24A, Jakarta Selatan\n"
        . "👨👩👦 Jumlah Tiket/Kursi : 1\n"
        . "📆 Hari & Tanggal : Jumat, 4 Desember 2026\n"
        . "⏰ Jam Berangkat : 07:00\n"
        . "🛍️ Barang Bawaan :\n"
        . "💰 Tarif : Rp250.000\n"
        . "NOTE :\n"
        . "1. Jika barang bawaan lebih dari satu harap info ke admin 🙏🙏\n"
        . "2. Jika ada keperluan kejar waktu untuk acara atau kerjaan lain yang mendesak disarankan memilih travel carter agar tidak terlambat\n"
        . "Terima kasih 🙏";
    $r28 = $runLocal('travel', $waDoorTpl);
    bap_ok((int) ($r28['candidate']['category_vehicle_id'] ?? 0) === 996011, 'C28: Template WA Door-to-Door memilih REG (bukan CMB dari boilerplate NOTE)');
    bap_ok((int) ($r28['candidate']['delivery_point_city_id'] ?? 0) === (int) $cJaksel['id'], 'C28: Tujuan Jakarta Selatan terdeteksi di DB walau banyak teks header');
    bap_ok(($r28['candidate']['date'] ?? '') === '2026-12-04' && ($r28['candidate']['time'] ?? '') === '07:00', 'C28: Emoji tanggal Jumat 4 Desember 2026 & 07:00 terparse');
    bap_ok((int) ($r28['candidate']['total_price'] ?? 0) === 250000, 'C28: Emoji Tarif Rp250.000 terparse');
    bap_ok(($r28['candidate']['pickup_address'] ?? '') === 'Jl. Terusan Cikutra Baru No. 40A'
        && ($r28['candidate']['delivery_address'] ?? '') === 'Jl. Kebon Nanas V No. 24A, Jakarta Selatan', 'C28: Emoji Alamat Penjemputan & Tujuan bersih');
    bap_ok(empty($r28['candidate']['passenger_id'])
        && ($r28['new_passenger']['name'] ?? '') === 'Bella Vista'
        && ($r28['new_passenger']['phone'] ?? '') === '6287704409574', 'C28: Emoji Nama Bella Vista & HP 087704409574 terdeteksi sebagai new_passenger');
    bap_ok(!str_contains((string) ($r28['candidate']['note'] ?? ''), 'kejar waktu'), 'C28: Disclaimer NOTE boilerplate tidak bocor ke note');

    // Case 29-35: Audit kasus lapangan ("besok dari jakarta ke cirebon jam 9 malam", posisi tanpa "dari/ke", reversed "ke..dari..", alias BSD/Bintaro/Puncak, tujuan tunggal)
    $r29 = $runLocal('travel', 'besok dari jakarta ke cirebon jam 9 malam');
    bap_ok((int) ($r29['candidate']['pickup_point_city_id'] ?? 0) === (int) $cJakpus['id']
        && (int) ($r29['candidate']['delivery_point_city_id'] ?? 0) === (int) $cCirebon['id']
        && ($r29['candidate']['date'] ?? '') === '2026-12-02'
        && ($r29['candidate']['time'] ?? '') === '21:00', 'C29: "besok dari jakarta ke cirebon jam 9 malam" -> Jakarta Pusat ke Kota Cirebon 21:00');

    $r30 = $runLocal('travel', 'besok dari cirebon ke jakarta jam 7 pagi');
    bap_ok((int) ($r30['candidate']['pickup_point_city_id'] ?? 0) === (int) $cCirebon['id']
        && (int) ($r30['candidate']['delivery_point_city_id'] ?? 0) === (int) $cJakpus['id']
        && ($r30['candidate']['time'] ?? '') === '07:00', 'C30: "besok dari cirebon ke jakarta jam 7 pagi" -> Kota Cirebon ke Jakarta Pusat 07:00');

    $r31a = $runLocal('travel', 'travel jakarta bandung besok jam 8');
    $r31b = $runLocal('travel', 'cirebon jakarta besok jam 9 malam');
    bap_ok((int) ($r31a['candidate']['pickup_point_city_id'] ?? 0) === (int) $cJakpus['id']
        && (int) ($r31a['candidate']['delivery_point_city_id'] ?? 0) === (int) $cBandung['id'], 'C31a: "travel jakarta bandung" -> Jakarta Pusat ke Kota Bandung');
    bap_ok((int) ($r31b['candidate']['pickup_point_city_id'] ?? 0) === (int) $cCirebon['id']
        && (int) ($r31b['candidate']['delivery_point_city_id'] ?? 0) === (int) $cJakpus['id'], 'C31b: "cirebon jakarta" -> Kota Cirebon ke Jakarta Pusat');

    $r32 = $runLocal('travel', 'ke bandung dari jakarta besok jam 7');
    bap_ok((int) ($r32['candidate']['pickup_point_city_id'] ?? 0) === (int) $cJakpus['id']
        && (int) ($r32['candidate']['delivery_point_city_id'] ?? 0) === (int) $cBandung['id'], 'C32: Urutan terbalik "ke bandung dari jakarta" -> Jakarta Pusat ke Kota Bandung');

    $r33a = $runLocal('travel', 'dari bsd ke bandung besok jam 6 pagi');
    $r33b = $runLocal('travel', 'dari bintaro ke cirebon besok 2 orang');
    bap_ok((int) ($r33a['candidate']['pickup_point_city_id'] ?? 0) === (int) $cTangsel['id']
        && (int) ($r33a['candidate']['delivery_point_city_id'] ?? 0) === (int) $cBandung['id'], 'C33a: Alias "bsd" -> Kota Tangerang Selatan ke Kota Bandung');
    bap_ok((int) ($r33b['candidate']['pickup_point_district_id'] ?? 0) === (int) $dPondokAren['id']
        && (int) ($r33b['candidate']['delivery_point_city_id'] ?? 0) === (int) $cCirebon['id'], 'C33b: Alias "bintaro" -> Pondok Aren ke Kota Cirebon');

    $r34 = $runLocal('rental', 'sewa avanza dari jakarta ke puncak bogor 2 hari besok');
    bap_ok((int) ($r34['candidate']['pickup_point_city_id'] ?? 0) === (int) $cJakpus['id']
        && (int) ($r34['candidate']['delivery_point_city_id'] ?? 0) === (int) $cBogorKab['id'], 'C34: "puncak bogor" -> Kabupaten Bogor (bukan Kabupaten Puncak Papua)');

    $r35 = $runLocal('travel', 'besok ke cirebon');
    bap_ok(empty($r35['candidate']['pickup_point_city_id'])
        && (int) ($r35['candidate']['delivery_point_city_id'] ?? 0) === (int) $cCirebon['id'], 'C35: Tujuan tunggal "besok ke cirebon" tidak menduplikasi Cirebon ke penjemputan');

    if ($liveAiMode) {
        echo "\n=== 4. LIVE AI LATENCY & ACCURACY BENCHMARK (--live-ai) ===\n";
        $hasComp1 = (bool) $db->query('SELECT id FROM companies WHERE id = 1 LIMIT 1')->fetch_assoc();
        $liveCid  = $hasComp1 ? 1 : $CID;
        $liveCases = [
            ['travel', 'Travel reguler Ahmad Fauzi 081234567890 besok jam 08.00 jemput Pondok Aren Tangsel ke Cirebon', ['date', 'time', 'pickup_point_city_id', 'delivery_point_city_id']],
            ['travel', 'Kirim paket dokumen besok dari Jaksel ke Majalengka jam 10.00', ['date', 'time', 'pickup_point_city_id', 'delivery_point_city_id', 'category_vehicle_id']],
            ['travel', 'Travel a.n. Bagus Pratama 085711223344 tgl 12 Des jam 7 malam dari Bandung ke Tangsel 2 orang', ['date', 'time', 'pickup_point_city_id', 'delivery_point_city_id']],
            ['travel', "Nama: Ibu Ratna\nNo HP: 081900112233\nTgl: Senin depan\nJam: 06.00\nJemput: Jl. Raya Cipondoh No 5, Tangerang\nTujuan: Kota Cirebon", ['date', 'time', 'pickup_point_city_id', 'delivery_point_city_id', 'pickup_address']],
            ['rental', 'Sewa hiace 10-12 Des 2026 cabang Pamulang total 3.5jt include bbm', ['start_date', 'end_date', 'duration_days', 'category_vehicle_id', 'total_price']],
            ['rental', 'Sewa mini bus avanza 3 hari tgl 5 Des harga 500rb/hari bbm 200rb', ['start_date', 'end_date', 'duration_days', 'total_price', 'bbm']],
            ['rental', 'Carter drop elf besok dari Cikarang Barat Bekasi ke Bandung jam 2 siang deal 1.8jt', ['start_date', 'pickup_point_district_id', 'delivery_point_city_id', 'total_price']],
            ['travel', 'halo kak mau tanya travel ke cirebon kapan aja?', []],
            ['travel', $waDoorTpl, ['category_vehicle_id', 'pickup_point_city_id', 'delivery_point_city_id', 'date', 'time', 'pickup_address', 'delivery_address', 'total_price']],
        ];
        $times = [];
        foreach ($liveCases as $i => $lc) {
            [$mType, $prompt, $reqKeys] = $lc;
            $res = booking_ai_parse_run($mType, $prompt, $liveCid, ['use_ai' => true]);
            $ms  = (int) ($res['elapsed_ms'] ?? 0);
            $times[] = $ms;
            $prov = (string) ($res['provider'] ?? '-');
            $cand = $res['candidate'] ?? [];
            $missing = [];
            foreach ($reqKeys as $rk) {
                if (empty($cand[$rk])) {
                    $missing[] = $rk;
                }
            }
            bap_ok(!empty($res['ok']) && empty($missing), sprintf(
                'LIVE #%d (%s) [%s | %d ms] fields=%s%s',
                $i + 1,
                $mType,
                $prov,
                $ms,
                implode(',', array_keys($cand)),
                $missing ? ' MISSING=' . implode(',', $missing) : ''
            ));
            if ($i === 8) {
                $pkCityName = (string) ($res['peta']['pickup_point_city_id'][$cand['pickup_point_city_id'] ?? 0] ?? '');
                $dlCityName = (string) ($res['peta']['delivery_point_city_id'][$cand['delivery_point_city_id'] ?? 0] ?? '');
                $catName    = (string) ($res['peta']['category_vehicle_id'][$cand['category_vehicle_id'] ?? 0] ?? '');
                bap_ok(str_contains($pkCityName, 'Bandung') && str_contains($dlCityName, 'Jakarta Selatan'), "LIVE #9 Geo inferensi: {$pkCityName} -> {$dlCityName}");
                $paxLbl = (string) ($res['peta']['passenger_id'][$cand['passenger_id'] ?? 0] ?? ($res['new_passenger']['name'] ?? '-'));
                $paxOk  = (!empty($cand['passenger_id']) && str_contains(strtolower($paxLbl), 'bella'))
                    || (($res['new_passenger']['name'] ?? '') === 'Bella Vista');
                bap_ok(str_contains($catName, 'REG') && (int) ($cand['total_price'] ?? 0) === 250000
                    && $paxOk, "LIVE #9 Detail: cat={$catName}, harga={$cand['total_price']}, pax={$paxLbl}");
            }
        }
        sort($times);
        $avg = count($times) ? round(array_sum($times) / count($times)) : 0;
        $p95 = count($times) ? $times[(int) floor((count($times) - 1) * 0.95)] : 0;
        echo "  LIVE SUMMARY: avg={$avg} ms, p95={$p95} ms, min=" . ($times[0] ?? 0) . " ms, max=" . (end($times) ?: 0) . " ms\n";
        bap_ok($avg <= 3000, "Rata-rata latency live <= 3000 ms (actual {$avg} ms)");
    }
} finally {
    $cleanup();
}

echo "\nTotal checks: " . ($passes + $fails) . " | Passed: {$passes} | Failed: {$fails}\n";
exit($fails > 0 ? 1 : 0);
