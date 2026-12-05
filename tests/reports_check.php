<?php
/**
 * Self-check: laporan booking + export (tanpa HTTP).
 * Butuh DB dev. Jalankan: php -d mysqli.default_socket=... tests/reports_check.php
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../pages/reports/_query.php';
require_once __DIR__ . '/../includes/xlsx.php';

$fails = 0;
function ok(bool $c, string $msg): void { global $fails; echo ($c ? '  ok  ' : '  FAIL') . "  $msg\n"; if (!$c) $fails++; }

$c = db();
// Fixture sementara: perusahaan B + booking travel B untuk uji scoping. Dibersihkan di akhir.
// DB fresh kosong: fixture wajib lengkap (wilayah + penumpang) agar FK booking terpenuhi.
$c->query("DELETE FROM booking_status_history WHERE changed_by = 'reports-check'");
$c->query("DELETE FROM trip_assignments WHERE company_id = 990 OR reason = 'reports-check'");
$c->query("DELETE FROM rental_car_bookings WHERE company_id = 990 OR document_number LIKE 'RNT-CHK%'");
$c->query("DELETE FROM travel_ticket_bookings WHERE company_id = 990 OR document_number LIKE 'TRV-CHK%'");
$c->query("DELETE FROM vehicles WHERE company_id = 990 OR vehicle_number = 'B 999 CHK'");
$c->query("DELETE FROM employees WHERE company_id = 990 OR code = 'CHK-DRV990'");
$c->query("DELETE FROM category_vehicles WHERE company_id = 990 OR code IN ('CHK-C1', 'CHK-C2')");
$c->query("DELETE FROM passengers WHERE code = 'CHK-PAX'");
$c->query("DELETE FROM branches WHERE code = 'CHK-BR' OR id = 9901");
$c->query("DELETE FROM companies WHERE code = 'CHK-B' OR id = 990");
$c->query("INSERT IGNORE INTO countries (id, code, name) VALUES (1, 'ID', 'Indonesia')");
$c->query("INSERT IGNORE INTO provinces (id, country_id, code, name) VALUES (1, 1, 'BANTEN', 'Banten')");
$c->query("INSERT IGNORE INTO cities (id, country_id, province_id, code, name) VALUES (1, 1, 1, 'TNG', 'Tangerang')");
$c->query("INSERT IGNORE INTO districts (id, country_id, province_id, city_id, code, name) VALUES (1, 1, 1, 1, 'CBT', 'Cibodas')");
$c->query("INSERT INTO companies (id, group_id, code, name, is_active)
           VALUES (990, 1, 'CHK-B', 'Perusahaan Cek B', 1)");
$c->query("INSERT INTO branches (id, company_id, code, name) VALUES (9901, 990, 'CHK-BR', 'Cabang Cek')");
$c->query("INSERT INTO passengers (id, company_id, code, name, phone_number)
           VALUES (990, 990, 'CHK-PAX', 'Penumpang Cek', '62800')");
$bid = 99001;
$c->query("INSERT INTO travel_ticket_bookings
    (id, company_id, branch_id, document_number, date, time, pickup_point_district_id, delivery_point_district_id,
     total_price, total_payment, passenger_id, created_user)
    VALUES ($bid, 990, 9901, 'TRV-CHKB01', '2026-10-15', '09:00:00', 1, 1, 777777, 0, 990, 'reports-check')");
// Rental dibuat 2026-09-29 tapi start_date 2026-10-20 -> harus ikut Oktober
$c->query("INSERT INTO rental_car_bookings
    (id, company_id, branch_id, document_number, date, start_date, end_date, time,
     pickup_point_district_id, delivery_point_district_id, total_price, total_payment, passenger_id, created_user)
    VALUES (99002, 990, 9901, 'RNT-CHKB02', '2026-09-29', '2026-10-20', '2026-10-22', '08:00:00', 1, 1, 500000, 500000, 990, 'reports-check')");
// Travel cancelled pada 2026-10-18 -> dikecualikan di filter default (status=active)
$c->query("INSERT INTO travel_ticket_bookings
    (id, company_id, branch_id, document_number, date, time, pickup_point_district_id, delivery_point_district_id,
     total_price, total_payment, passenger_id, created_user)
    VALUES (99003, 990, 9901, 'TRV-CHKCXL', '2026-10-18', '10:00:00', 1, 1, 333000, 0, 990, 'reports-check')");
$c->query("INSERT INTO booking_status_history (company_id, booking_type, booking_id, from_status, to_status, reason, changed_by)
    VALUES (990, 'travel', 99003, 'draft', 'cancelled', 'Uji batal reports_check', 'reports-check')");

try {
    // --- 1. Rentang uji: super admin (lihat semua, default status=active mengecualikan cancelled) ---
    $f_all = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'booking_type' => 'all']);

    // Super Admin: cocokkan dengan COUNT/SUM langsung di DB (non-cancelled, rental pakai start_date, termasuk tour jika ada).
    $_SESSION['role_name'] = 'Super Admin';
    $_SESSION['company_id'] = 1;
    $s = report_summary($f_all);
    $nc = static fn(string $tp, string $col): string =>
        "COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type='{$tp}' AND h.booking_id={$col} ORDER BY h.id DESC LIMIT 1),'draft') <> 'cancelled'";
    $hasTour = report_has_tour_table();
    $tourCntSql = $hasTour ? " + (SELECT COUNT(*) FROM tour_bookings tb WHERE tb.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('tour', 'tb.id') . ")" : '';
    $tourSumSql = $hasTour ? " + (SELECT COALESCE(SUM(total_price),0) FROM tour_bookings tb WHERE tb.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('tour', 'tb.id') . ")" : '';
    $tourPaySql = $hasTour ? " + (SELECT COALESCE(SUM(total_payment),0) FROM tour_bookings tb WHERE tb.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('tour', 'tb.id') . ")" : '';

    $direct = $c->query("SELECT (SELECT COUNT(*) FROM travel_ticket_bookings b WHERE b.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('travel', 'b.id') . ")
        + (SELECT COUNT(*) FROM rental_car_bookings b WHERE COALESCE(b.start_date, b.date) BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('rental', 'b.id') . "){$tourCntSql} AS n")->fetch_assoc();
    $dsum = $c->query("SELECT
        (SELECT COALESCE(SUM(total_price),0) FROM travel_ticket_bookings b WHERE b.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('travel', 'b.id') . ")
      + (SELECT COALESCE(SUM(total_price),0) FROM rental_car_bookings b WHERE COALESCE(b.start_date, b.date) BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('rental', 'b.id') . "){$tourSumSql} AS tp,
        (SELECT COALESCE(SUM(total_payment),0) FROM travel_ticket_bookings b WHERE b.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('travel', 'b.id') . ")
      + (SELECT COALESCE(SUM(total_payment),0) FROM rental_car_bookings b WHERE COALESCE(b.start_date, b.date) BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('rental', 'b.id') . "){$tourPaySql} AS pay")->fetch_assoc();
    ok((int) $s['total_bookings'] === (int) $direct['n'],
        "summary.total_bookings cocok DB ({$s['total_bookings']} = {$direct['n']})");
    ok(abs((float) $s['total_price'] - (float) $dsum['tp']) < 0.01,
        "summary.total_price cocok DB ({$s['total_price']} = {$dsum['tp']})");
    ok(abs((float) $s['total_payment'] - (float) $dsum['pay']) < 0.01,
        "summary.total_payment cocok DB ({$s['total_payment']} = {$dsum['pay']})");
    ok(abs((float) $s['total_receivable'] - ((float) $dsum['tp'] - (float) $dsum['pay'])) < 0.01,
        'summary.total_receivable = nilai - terbayar');
    // Verifikasi cancelled dikecualikan secara default, rental start_date masuk, dan filter status=cancelled menemukan TRV-CHKCXL
    $detAll = report_details($f_all, null);
    $detDocs = array_column($detAll, 'document_number');
    ok(count($detAll) === (int) $s['total_bookings'], 'report_details cocok dengan summary.total_bookings');
    ok(in_array('RNT-CHKB02', $detDocs, true), 'rental start_date 2026-10-20 masuk periode Oktober');
    ok(!in_array('TRV-CHKCXL', $detDocs, true), 'booking cancelled (TRV-CHKCXL) dikecualikan di filter default active');
    $f_cxl = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'status' => 'cancelled']);
    $cxlDocs = array_column(report_details($f_cxl, null), 'document_number');
    ok(in_array('TRV-CHKCXL', $cxlDocs, true), 'filter status=cancelled menampilkan TRV-CHKCXL');
    // Booking company 990 harus terlihat oleh Super Admin.
    ok((int) $s['total_bookings'] >= 2, 'Super Admin melihat lintas perusahaan');

    // --- 2. Scoping: perusahaan 1 tidak boleh melihat baris company 990 ---
    $_SESSION['role_name'] = 'Admin Perusahaan';
    $_SESSION['company_id'] = 1;
    $s1 = report_summary($f_all);
    $p1 = report_by_period($f_all);
    $seen_b = false;
    foreach ($p1 as $r) { if ((float) $r['total_receivable'] > 700000) { $seen_b = true; } }
    $own = $c->query("SELECT COUNT(*) FROM travel_ticket_bookings b WHERE b.company_id = 1 AND b.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('travel', 'b.id'))->fetch_row()[0];
    $own_rental = $c->query("SELECT COUNT(*) FROM rental_car_bookings b WHERE b.company_id = 1 AND COALESCE(b.start_date, b.date) BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('rental', 'b.id'))->fetch_row()[0];
    $own_tour = $hasTour ? (int) $c->query("SELECT COUNT(*) FROM tour_bookings b WHERE b.company_id = 1 AND b.date BETWEEN '2026-10-01' AND '2026-10-31' AND " . $nc('tour', 'b.id'))->fetch_row()[0] : 0;
    ok((int) $s1['total_bookings'] === (int) $own + (int) $own_rental + $own_tour,
        "scoping: company 1 hanya melihat booking-nya ({$s1['total_bookings']} = $own + $own_rental + $own_tour)");
    ok(!$seen_b, 'scoping: baris company 990 (777777) tidak bocor ke laporan company 1');
    // Query mentah sebagai cross-check
    $leak = $c->query("SELECT COUNT(*) FROM travel_ticket_bookings WHERE company_id = 990")->fetch_row()[0];
    ok((int) $leak >= 1, 'fixture company 990 memang ada di DB (bukti uji scoping valid)');

    // --- 3. booking_type ngawur tidak error & tidak bocor ---
    $fx = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'booking_type' => 'xxx']);
    ok($fx['booking_type'] === 'all', "whitelist: 'xxx' → 'all' (dapat: {$fx['booking_type']})");
    $sqlinj = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'booking_type' => "travel' UNION SELECT 1 -- "]);
    ok($sqlinj['booking_type'] === 'all', 'whitelist: percobaan injeksi juga → all');
    $err = null;
    try { report_summary($sqlinj); report_by_period($sqlinj); } catch (Throwable $e) { $err = $e->getMessage(); }
    ok($err === null, 'whitelist: tidak ada SQL error untuk input ngawur');

    // --- 4. Tanggal ngawur → default, tanpa error ---
    $fd = report_filter(['from' => 'bukan-tanggal', 'to' => '', 'booking_type' => 'travel']);
    ok((bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $fd['from']), "tanggal ngawur → default valid ({$fd['from']})");

    // --- 5. Semua dimensi tidak error & total <tfoot> konsisten ---
    foreach (['period', 'route', 'vehicle', 'driver'] as $dim) {
        $fn = ['period' => 'report_by_period', 'route' => 'report_by_route',
               'vehicle' => 'report_by_vehicle', 'driver' => 'report_by_driver'][$dim];
        $rows = $fn($f_all);
        $t = report_totals($rows);
        $sum = 0;
        foreach ($rows as $r) { $sum += (int) $r['total_bookings']; }
        ok($t['total_bookings'] === $sum, "dimensi $dim: total <tfoot> = jumlah baris ($sum)");
    }

    // --- 6. Booking tanpa assignment driver tetap tampil sebagai '-' (tidak hilang) ---
    $_SESSION['role_name'] = 'Super Admin';
    // Fixture karyawan + booking company 1 (fresh install kosong).
    $c->query("DELETE FROM trip_assignments WHERE reason = 'reports-check'");
    $c->query("DELETE FROM travel_ticket_bookings WHERE document_number = 'TRV-CHKDRV'");
    $c->query("DELETE FROM employees WHERE code = 'CHK-EMP'");
    $c->query("INSERT INTO employees (company_id, code, name, job_position, status, join_date) VALUES (1, 'CHK-EMP', 'Budi Cek Driver', 'Driver', 'aktif', '2026-01-01')");
    $eid = $c->insert_id;
    $c->query("INSERT INTO travel_ticket_bookings (company_id, branch_id, document_number, date, time,
        pickup_point_district_id, delivery_point_district_id, total_price, total_payment, passenger_id, created_user)
        VALUES (1, 1, 'TRV-CHKDRV', '2026-10-15', '10:00:00', 1, 1, 111000, 0, 990, 'reports-check')");
    $b1 = $c->insert_id;
    $c->query("INSERT INTO trip_assignments (company_id, booking_type, booking_id, employee_id, started_at, reason, created_user)
        VALUES (1, 'travel', $b1, $eid, NOW(), 'reports-check', 'uji')");
    $s_all = report_summary($f_all);
    $drv = report_by_driver($f_all);
    $names = array_column($drv, 'driver_name');
    ok(in_array('-', $names, true), "driver tanpa penugasan tampil sebagai '-' (dapat: " . implode('|', $names) . ')');
    ok(in_array('Budi Cek Driver', $names, true), 'driver dengan penugasan tampil pakai nama karyawan');
    $tot_drv = array_sum(array_map(static fn($r) => (int) $r['total_bookings'], $drv));
    ok($tot_drv === (int) $s_all['total_bookings'], "driver: total booking utuh ($tot_drv), tidak ada baris hilang");
    $c->query("DELETE FROM trip_assignments WHERE reason = 'reports-check'");
    $c->query("DELETE FROM travel_ticket_bookings WHERE document_number = 'TRV-CHKDRV'");
    $c->query("DELETE FROM employees WHERE code = 'CHK-EMP'");

    // --- 7. RBAC: reports.view untuk Super Admin (r.id=1) & Admin Perusahaan (r.id=2) ---
    foreach ([[1, 'Super Admin'], [2, 'Admin Perusahaan']] as [$rid, $rname]) {
        $has = (bool) $c->query("SELECT 1 FROM role_permissions rp
            JOIN permissions p ON p.id = rp.permission_id
            WHERE rp.role_id = $rid AND p.name = 'reports.view'")->num_rows;
        ok($has, "$rname (role id=$rid) punya reports.view");
    }

    // --- 8. Penulis XLSX: bangun → baca ulang via ZipArchive → verifikasi CRC ---
    $rows = [
        ['Tanggal', 'Booking', 'Nilai', 'Teks'],
        ['2026-10-16', 2, 1500000.5, 'Tangerang - Jakarta'],
        ['Total "A" & <B>', 3, 1234.56, "kontrol\x07char"],
    ];
    $bin = xlsx_build($rows, 'Laporan Booking');
    $tmp = sys_get_temp_dir() . '/reports_check_' . getmypid() . '.xlsx';
    file_put_contents($tmp, $bin);
    ok(str_starts_with($bin, "PK\x03\x04"), 'XLSX: magic ZIP lokal (PK\\x03\\x04)');
    ok(substr($bin, -22, 4) === "PK\x05\x06", 'XLSX: EOCD ada di akhir arsip');

    $needEntries = ['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml',
                    'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml', 'xl/sharedStrings.xml'];
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive();
        $open = $z->open($tmp);
        ok($open === true, 'XLSX: ZipArchive membuka arsip');
        if ($open === true) {
            $names = [];
            for ($i = 0; $i < $z->numFiles; $i++) { $names[] = $z->getNameIndex($i); }
            foreach ($needEntries as $n) {
                ok(in_array($n, $names, true), "XLSX: entry $n ada");
            }
            ok($z->numFiles === 6, 'XLSX: 6 entry');
            // CRC: bandingkan hash crc32b isi entry dengan yang tercatat di ekstraksi.
            $sheet = $z->getFromName('xl/worksheets/sheet1.xml');
            ok($sheet !== false && str_contains($sheet, '<row r="1">'), 'XLSX: sheet1.xml terbaca & punya baris');
            $ct = $z->getFromName('[Content_Types].xml');
            ok($ct !== false && str_contains($ct, 'spreadsheetml.sheet.main+xml'), 'XLSX: content types benar');
            $sst = $z->getFromName('xl/sharedStrings.xml');
            ok($sst !== false && str_contains($sst, 'Tangerang - Jakarta'), 'XLSX: teks ada di sharedStrings');
            // Angka harus di <v> tanpa t="s"; teks harus t="s".
            ok(str_contains($sheet, '<v>1500000.5</v>'), 'XLSX: angka langsung di <v> (1500000.5)');
            ok(!str_contains($sheet, 't="s"><v>1500000.5'), 'XLSX: angka bukan shared string');
            // Karakter kontrol dibuang, XML di-escape.
            ok(!str_contains($sst, "\x07"), 'XLSX: karakter kontrol dibuang');
            ok(str_contains($sst, '&#039;') || str_contains($sst, 'Total &quot;A&quot; &amp; &lt;B&gt;')
                || str_contains($sst, 'Total "A" &amp; &lt;B&gt;'), 'XLSX: XML di-escape');
            $z->close();
        }
    } else {
        // CLI tanpa ekstensi zip: baca nama entry langsung dari local file headers ZIP murni di PHP.
        $parsedNames = [];
        $offHdr = 0;
        while (($p = strpos($bin, "PK\x03\x04", $offHdr)) !== false) {
            $csize = unpack('V', substr($bin, $p + 18, 4))[1];
            $nlen  = unpack('v', substr($bin, $p + 26, 2))[1];
            $elen  = unpack('v', substr($bin, $p + 28, 2))[1];
            $parsedNames[] = substr($bin, $p + 30, $nlen);
            $offHdr = $p + 30 + $nlen + $elen + $csize;
        }
        $missing = array_diff($needEntries, $parsedNames);
        ok($missing === [], 'XLSX: header ZIP PHP murni memuat 6 entry wajib');
        ok(count($parsedNames) === 6, 'XLSX: jumlah entry ZIP = ' . count($parsedNames));
    }

    // Verifikasi CRC manual (tanpa ZipArchive): bandingkan crc32b isi dengan header lokal.
    $off = 0;
    $crc_ok = true;
    while (($p = strpos($bin, "PK\x03\x04", $off)) !== false) {
        $crc_stored = unpack('V', substr($bin, $p + 14, 4))[1];
        $csize = unpack('V', substr($bin, $p + 18, 4))[1];
        $nlen = unpack('v', substr($bin, $p + 26, 2))[1];
        $elen = unpack('v', substr($bin, $p + 28, 2))[1];
        $data = substr($bin, $p + 30 + $nlen + $elen, $csize);
        $crc_calc = hexdec(hash('crc32b', $data));
        if ($crc_stored !== $crc_calc) { $crc_ok = false; }
        $off = $p + 4;
    }
    ok($crc_ok, 'XLSX: CRC32 setiap entry (yang ditulis) cocok dengan isinya');
    @unlink($tmp);

    // --- 9. Filter Multi-Select Laporan Booking (Jenis, Kategori, Status, Status Bayar) ---
    $_SESSION['role_name'] = 'Admin Perusahaan';
    $_SESSION['company_id'] = 990;
    $c->query("INSERT INTO category_vehicles (id, company_id, code, name, service_type, pricing_unit, is_active, created_user)
               VALUES (9901, 990, 'CHK-C1', 'Kat Cek Travel', 'travel', 'per_seat', 1, 'reports-check'),
                      (9902, 990, 'CHK-C2', 'Kat Cek Rental', 'rental', 'per_day', 1, 'reports-check')");
    $c->query("UPDATE travel_ticket_bookings SET category_vehicle_id = 9901 WHERE id = 99001");
    $c->query("UPDATE rental_car_bookings SET category_vehicle_id = 9902 WHERE id = 99002");
    $c->query("INSERT INTO travel_ticket_bookings
        (id, company_id, branch_id, document_number, date, time, pickup_point_district_id, delivery_point_district_id,
         category_vehicle_id, total_price, total_payment, passenger_id, created_user)
        VALUES (99004, 990, 9901, 'TRV-CHKPRT', '2026-10-21', '11:00:00', 1, 1, 9901, 400000, 100000, 990, 'reports-check')");
    $c->query("INSERT INTO booking_status_history (company_id, booking_type, booking_id, from_status, to_status, reason, changed_by)
        VALUES (990, 'travel', 99004, 'draft', 'done', 'Uji done reports_check', 'reports-check')");

    $f_bt = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'booking_type' => ['travel', 'rental', 'bogus']]);
    ok($f_bt['booking_types'] === ['travel', 'rental'] && $f_bt['booking_type'] === 'all', 'multi booking_type menyaring whitelist travel+rental');
    $btDocs = array_column(report_details($f_bt, null), 'document_number');
    ok(in_array('TRV-CHKB01', $btDocs, true) && in_array('RNT-CHKB02', $btDocs, true) && in_array('TRV-CHKPRT', $btDocs, true), 'multi booking_type menampilkan travel + rental');
    ok(str_contains(report_export_qs($f_bt, 'csv'), 'booking_type%5B0%5D=travel') && str_contains(report_export_qs($f_bt, 'csv'), 'booking_type%5B1%5D=rental'), 'report_export_qs mempertahankan array booking_type');
    ok(str_contains(report_period_subtitle($f_bt), 'Layanan: Travel, Rental'), 'subtitle mencantumkan multi layanan');

    $f_cat = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'category_id' => ['9901', '9902', '0', '-5']]);
    ok($f_cat['category_ids'] === [9901, 9902], 'multi category_id menyimpan [9901, 9902]');
    $catDocs = array_column(report_details($f_cat, null), 'document_number');
    sort($catDocs);
    ok($catDocs === ['RNT-CHKB02', 'TRV-CHKB01', 'TRV-CHKPRT'], 'multi category_id [9901,9902] memfilter kedua kategori aktif');
    ok(str_contains(report_period_subtitle($f_cat), 'CHK-C1') && str_contains(report_period_subtitle($f_cat), 'CHK-C2'), 'subtitle mencantumkan kedua kategori terpilih');

    $f_st = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'status' => ['draft', 'cancelled', 'invalid_st']]);
    ok($f_st['statuses'] === ['draft', 'cancelled'] && $f_st['status'] === 'custom', 'multi status menyaring draft+cancelled');
    $stDocs = array_column(report_details($f_st, null), 'document_number');
    ok(in_array('TRV-CHKB01', $stDocs, true) && in_array('RNT-CHKB02', $stDocs, true) && in_array('TRV-CHKCXL', $stDocs, true) && !in_array('TRV-CHKPRT', $stDocs, true),
        'multi status [draft,cancelled] menyertakan TRV-CHKCXL dan mengecualikan done (TRV-CHKPRT)');

    $f_ps = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'pay_status' => ['paid', 'unpaid', 'x']]);
    ok($f_ps['pay_statuses'] === ['paid', 'unpaid'] && $f_ps['pay_status'] === 'custom', 'multi pay_status menyaring paid+unpaid');
    $psDocs = array_column(report_details($f_ps, null), 'document_number');
    ok(in_array('TRV-CHKB01', $psDocs, true) && in_array('RNT-CHKB02', $psDocs, true) && !in_array('TRV-CHKPRT', $psDocs, true),
        'multi pay_status [paid,unpaid] mengecualikan partial (TRV-CHKPRT)');

    $f_out = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'pay_status' => 'outstanding']);
    ok($f_out['pay_statuses'] === ['partial', 'unpaid'] && $f_out['pay_status'] === 'outstanding', 'legacy pay_status=outstanding terpetakan ke partial+unpaid');
    $outDocs = array_column(report_details($f_out, null), 'document_number');
    ok(in_array('TRV-CHKB01', $outDocs, true) && in_array('TRV-CHKPRT', $outDocs, true) && !in_array('RNT-CHKB02', $outDocs, true),
        'legacy pay_status=outstanding menampilkan belum bayar + sebagian saja');

    // --- 10. Cancelled receivable=0, search q, vehicle/driver filter, rental_days, single-pass parity, & multi-sheet XLSX ---
    $f_cxlCheck = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'status' => 'cancelled']);
    $sumCxl     = report_summary($f_cxlCheck);
    $detCxl     = report_details($f_cxlCheck, null);
    ok(abs((float) ($sumCxl['total_receivable'] ?? -1)) < 0.01 && (int) ($sumCxl['cancelled_count'] ?? 0) >= 1,
        'cancelled booking memiliki total_receivable = 0');
    ok($detCxl && abs((float) $detCxl[0]['outstanding']) < 0.01 && $detCxl[0]['pay_status'] === 'cancelled',
        'detail cancelled booking memiliki outstanding = 0 dan pay_status = cancelled');
    $f_unpAll = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'status' => 'all', 'pay_status' => 'unpaid']);
    $unpDocs  = array_column(report_details($f_unpAll, null), 'document_number');
    ok(!in_array('TRV-CHKCXL', $unpDocs, true), 'filter pay_status=unpaid mengecualikan booking cancelled walau status=all');

    $c->query("INSERT IGNORE INTO brand_vehicles (id, code, name) VALUES (1, 'TYT', 'Toyota')");
    $c->query("INSERT IGNORE INTO model_units (id, brand_id, code, name) VALUES (1, 1, 'HCE', 'Hiace')");
    $brandId = (int) ($c->query('SELECT id FROM brand_vehicles ORDER BY id ASC LIMIT 1')->fetch_column() ?: 1);
    $modelId = (int) ($c->query('SELECT id FROM model_units ORDER BY id ASC LIMIT 1')->fetch_column() ?: 1);
    $c->query("INSERT INTO vehicles (id, company_id, brand_id, model_unit_id, vehicle_category, frame_number, machine_number, seat, production_year, ownership, vehicle_number, vehicle_color, category_vehicle_id, is_active, created_user)
               VALUES (9901, 990, {$brandId}, {$modelId}, 'Mini Bus', 'FRM-CHK990', 'MCH-CHK990', 14, 2024, 'Milik Sendiri', 'B 999 CHK', 'Hitam', 9902, 1, 'reports-check')");
    $c->query("INSERT INTO employees (id, company_id, code, name, job_position, status, join_date)
               VALUES (9901, 990, 'CHK-DRV990', 'Andi Cek990', 'Driver', 'aktif', '2026-01-01')");
    $c->query("UPDATE rental_car_bookings SET vehicle_id = 9901 WHERE id = 99002");
    $c->query("INSERT INTO trip_assignments (company_id, booking_type, booking_id, employee_id, started_at, reason, created_user)
               VALUES (990, 'rental', 99002, 9901, NOW(), 'reports-check', 'uji')");

    $f_q = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'q' => 'RNT-CHKB02']);
    $qRows = report_details($f_q, null);
    ok(count($qRows) === 1 && $qRows[0]['document_number'] === 'RNT-CHKB02' && (int) ($qRows[0]['rental_days'] ?? 0) === 3,
        'pencarian q=RNT-CHKB02 akurat dan rental_days (20..22 Okt) = 3 hari');

    $f_qDrv = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'q' => 'Andi Cek990']);
    $qDrvDocs = array_column(report_details($f_qDrv, null), 'document_number');
    ok($qDrvDocs === ['RNT-CHKB02'], 'pencarian q berdasarkan nama driver menemukan RNT-CHKB02');

    $f_vd = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'vehicle_id' => 9901, 'driver_id' => 9901]);
    $vdDocs = array_column(report_details($f_vd, null), 'document_number');
    ok($vdDocs === ['RNT-CHKB02'], 'filter vehicle_id + driver_id menampilkan tepat booking milik armada & driver terkait');

    $f_par = report_filter(['from' => '2026-10-01', 'to' => '2026-10-31', 'status' => 'all']);
    $all10 = report_all($f_par, 2, 1);
    $sumStandalone = report_summary($f_par);
    ok(
        (int) $all10['summary']['total_bookings'] === (int) $sumStandalone['total_bookings']
        && abs((float) $all10['summary']['total_receivable'] - (float) $sumStandalone['total_receivable']) < 0.01
        && count($all10['details']) === 2
        && (int) $all10['total_details'] >= 4
        && count($all10['period']) === count(report_by_period($f_par))
        && count($all10['category']) === count(report_by_category($f_par))
        && count($all10['route']) === count(report_by_route($f_par))
        && count($all10['vehicle']) === count(report_by_vehicle($f_par))
        && count($all10['driver']) === count(report_by_driver($f_par)),
        'report_all() single-pass identik dengan seluruh query dimensi & pagination slice akurat'
    );

    $usedSh = [];
    ok(xlsx_sheet_name('Per Wilayah / Paket Wisata Lebih Panjang Dari 31 Char', $usedSh) === 'Per Wilayah Paket Wisata Lebih',
        'xlsx_sheet_name membersihkan karakter terlarang & memotong <= 31 karakter');
    $multiXlsx = xlsx_build_sheets([
        ['name' => 'Ringkasan', 'rows' => [['Total', 4]]],
        ['name' => 'Detail Booking', 'rows' => [['Resi', 'Nilai'], ['TRV-1', 150000]]],
    ]);
    $offMs = 0;
    $msNames = [];
    $msCrcOk = true;
    while (($pMs = strpos($multiXlsx, "PK\x03\x04", $offMs)) !== false) {
        $crcS  = unpack('V', substr($multiXlsx, $pMs + 14, 4))[1];
        $csz   = unpack('V', substr($multiXlsx, $pMs + 18, 4))[1];
        $nlenM = unpack('v', substr($multiXlsx, $pMs + 26, 2))[1];
        $elenM = unpack('v', substr($multiXlsx, $pMs + 28, 2))[1];
        $msNames[] = substr($multiXlsx, $pMs + 30, $nlenM);
        $dMs   = substr($multiXlsx, $pMs + 30 + $nlenM + $elenM, $csz);
        if ($crcS !== hexdec(hash('crc32b', $dMs))) {
            $msCrcOk = false;
        }
        $offMs = $pMs + 4;
    }
    ok($msCrcOk && in_array('xl/worksheets/sheet1.xml', $msNames, true) && in_array('xl/worksheets/sheet2.xml', $msNames, true),
        'xlsx_build_sheets menghasilkan workbook multi-sheet valid dengan CRC32 cocok');

    $pg250 = paginate(300, 1, 250);
    ok($pg250['per_page'] === 250 && $pg250['total_pages'] === 2, 'paginate() mendukung 250 baris per halaman');
    $presetHtml = report_preset_pills_html('pages/reports/bookings.php', $f_par, 'period');
    ok(str_contains($presetHtml, 'tab=period'), 'report_preset_pills_html mempertahankan parameter tab aktif');

} finally {
    // Bersihkan fixture (urutan child -> parent agar FK tetap aman).
    $c->query("DELETE FROM booking_status_history WHERE changed_by = 'reports-check'");
    $c->query("DELETE FROM trip_assignments WHERE company_id = 990 OR reason = 'reports-check'");
    $c->query("DELETE FROM rental_car_bookings WHERE company_id = 990 OR document_number LIKE 'RNT-CHK%'");
    $c->query("DELETE FROM travel_ticket_bookings WHERE company_id = 990 OR document_number LIKE 'TRV-CHK%'");
    $c->query("DELETE FROM vehicles WHERE company_id = 990 OR vehicle_number = 'B 999 CHK'");
    $c->query("DELETE FROM employees WHERE company_id = 990 OR code = 'CHK-DRV990'");
    $c->query("DELETE FROM category_vehicles WHERE company_id = 990 OR code IN ('CHK-C1', 'CHK-C2')");
    $c->query("DELETE FROM passengers WHERE code = 'CHK-PAX'");
    $c->query("DELETE FROM branches WHERE code = 'CHK-BR'");
    $c->query("DELETE FROM companies WHERE code = 'CHK-B'");
}

echo $fails ? "\n$fails GAGAL\n" : "\nSEMUA LULUS\n";
exit($fails ? 1 : 0);
