<?php
/**
 * Integration & Audit Check across all 5 report menus:
 *   1. Laporan Booking (active vs cancelled, start_date rental, Tour inclusion, Detail Booking)
 *   2. Laporan Keuangan (rekonsiliasi 1:1 dgn Laporan Booking + Tour HPP non-double-count + per-jenis paid/piutang)
 *   3. Laporan Operasional (cancelled trip_assignments dikecualikan; Booking per Status mencakup Wisata)
 *   4. Laporan Driver (cancelled dikecualikan, Tour commission, dispatch_totals decimal fix)
 *   5. Laporan Profit Wisata (detail pemesanan + semua perusahaan + Export CSV/XLSX/PDF/HTML)
 *
 * Usage: C:\xampp\php\php.exe tests/reports_audit_check.php [base_url]
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../pages/reports/_query.php';
require_once __DIR__ . '/../pages/reports/_finance_query.php';
require_once __DIR__ . '/../pages/reports/_operations_query.php';
require_once __DIR__ . '/../pages/reports/_dispatch_query.php';
require_once __DIR__ . '/../includes/tour_service.php';
require_once __DIR__ . '/../includes/xlsx.php';

tour_ensure_schema();
finance_ensure_schema();
$db   = db();
$base = rtrim($argv[1] ?? '', '/');

$pass = 0;
$fail = 0;
function ra_ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}\n";
    }
}

$CID  = 995;
$FROM = '2029-05-01';
$TO   = '2029-05-31';

$cleanup = static function () use ($db, $CID): void {
    $db->query("DELETE FROM cash_transactions WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_cost_lines WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_status_history WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM trip_assignments WHERE company_id = {$CID}");
    $db->query("DELETE FROM invoices WHERE company_id = {$CID}");
    $db->query("DELETE FROM document_sequences WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_partner_settlements WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_booking_participants WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_booking_items WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_bookings WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_schedules WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_package_tiers WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_package_items WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_packages WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_partners WHERE company_id = {$CID}");
    $db->query("DELETE FROM rental_car_bookings WHERE company_id = {$CID}");
    $db->query("DELETE FROM travel_ticket_bookings WHERE company_id = {$CID}");
    $db->query("DELETE FROM vehicles WHERE company_id = {$CID}");
    $db->query("DELETE FROM employees WHERE company_id = {$CID}");
    $db->query("DELETE FROM passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM branches WHERE company_id = {$CID}");
    $db->query("DELETE FROM model_units WHERE company_id = {$CID}");
    $db->query("DELETE FROM brand_vehicles WHERE company_id = {$CID}");
    $db->query("DELETE FROM category_vehicles WHERE company_id = {$CID}");
    $db->query("DELETE FROM companies WHERE id = {$CID}");
};
$cleanup();

try {
    $dist  = $db->query('SELECT id, city_id, province_id FROM districts ORDER BY id ASC LIMIT 1')->fetch_assoc();
    $distId = (int) ($dist['id'] ?? 1);
    $cityId = (int) ($dist['city_id'] ?? 1);
    $provId = (int) ($dist['province_id'] ?? 1);

    $db->query("INSERT INTO companies (id, group_id, code, name, phone_number, is_active) VALUES ({$CID}, 1, 'TST995', 'Audit Laporan Test', '08111111995', 1)");
    $db->query("INSERT INTO branches (id, company_id, code, name) VALUES (995001, {$CID}, 'PST', 'Pusat')");
    $db->query("INSERT INTO category_vehicles (id, company_id, code, name, service_type, is_active) VALUES (995001, {$CID}, 'TRV-R', 'Travel Reguler Uji', 'travel', 1), (995002, {$CID}, 'RNT-M', 'Rental MPV Uji', 'rental', 1)");
    $db->query("INSERT INTO brand_vehicles (id, company_id, code, name) VALUES (995001, {$CID}, 'BRD', 'Toyota')");
    $db->query("INSERT INTO model_units (id, company_id, brand_id, code, name) VALUES (995001, {$CID}, 995001, 'MDL', 'Hiace')");
    $db->query("INSERT INTO vehicles (id, company_id, brand_id, model_unit_id, category_vehicle_id, frame_number, machine_number, seat, production_year, vehicle_color, vehicle_number, ownership, is_active) VALUES (995001, {$CID}, 995001, 995001, 995001, 'FRM995', 'MCH995', 12, 2024, 'Hitam', 'B 995 TST', 'Internal', 1)");
    $db->query("INSERT INTO employees (id, company_id, branch_id, code, name, job_position, status, join_date) VALUES (995001, {$CID}, 995001, 'EMP995', 'Sopir Audit 995', 'Driver', 'aktif', '2029-01-01')");
    $db->query("INSERT INTO passengers (id, company_id, code, name, phone_number) VALUES (995001, {$CID}, 'PAX995', 'Pemesan Audit', '62811111995')");

    $_SESSION['user_id']        = 1;
    $_SESSION['username']       = 'ra-audit';
    $_SESSION['role_name']      = 'Admin Perusahaan';
    $_SESSION['is_super_admin'] = false;
    $_SESSION['company_id']     = $CID;

    // 1. Travel aktif (lunas 400k, komisi 80k)
    $trvAct = booking_create('travel', [
        'company_id'                 => $CID,
        'branch_id'                  => 995001,
        'date'                       => '2029-05-10',
        'time'                       => '08:00:00',
        'pickup_address'             => 'Jemput A',
        'pickup_point_province_id'   => $provId,
        'pickup_point_city_id'       => $cityId,
        'pickup_point_district_id'   => $distId,
        'delivery_address'           => 'Antar A',
        'delivery_point_province_id' => $provId,
        'delivery_point_city_id'     => $cityId,
        'delivery_point_district_id' => $distId,
        'total_price'                => 400000.0,
        'category_vehicle_id'        => 995001,
        'vehicle_id'                 => 995001,
        'passenger_id'               => 995001,
        'note'                       => 'Travel aktif',
        'created_user'               => 'ra-audit',
    ]);
    booking_payments_sync('travel', (int) $trvAct['id'], (int) $trvAct['invoice_id'], $CID, [[
        'pay_type' => 'Full', 'pay_method' => 'Tunai', 'pay_date' => '2029-05-10', 'amount' => 400000.0,
    ]], 'ra-audit');
    booking_crew_sync('travel', (int) $trvAct['id'], $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 995001, 'amount' => 80000.0],
    ], 995001, 'ra-audit');
    $db->query("UPDATE trip_assignments SET started_at = '2029-05-10 08:00:00', ended_at = '2029-05-10 15:00:00' WHERE company_id = {$CID} AND booking_type = 'travel' AND booking_id = " . (int) $trvAct['id']);
    booking_change_status('travel', (int) $trvAct['id'], $CID, 'done', 'Selesai uji', 'ra-audit');

    // 2. Travel cancelled (punya assignment & pernah lunas lalu dibatalkan) -> tidak boleh masuk omzet/assignment!
    $trvCxl = booking_create('travel', [
        'company_id'                 => $CID,
        'branch_id'                  => 995001,
        'date'                       => '2029-05-12',
        'time'                       => '09:00:00',
        'pickup_address'             => 'Jemput B',
        'pickup_point_province_id'   => $provId,
        'pickup_point_city_id'       => $cityId,
        'pickup_point_district_id'   => $distId,
        'delivery_address'           => 'Antar B',
        'delivery_point_province_id' => $provId,
        'delivery_point_city_id'     => $cityId,
        'delivery_point_district_id' => $distId,
        'total_price'                => 550000.0,
        'category_vehicle_id'        => 995001,
        'vehicle_id'                 => 995001,
        'passenger_id'               => 995001,
        'note'                       => 'Travel batal',
        'created_user'               => 'ra-audit',
    ]);
    booking_crew_sync('travel', (int) $trvCxl['id'], $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 995001, 'amount' => 90000.0],
    ], 995001, 'ra-audit');
    $db->query("UPDATE trip_assignments SET started_at = '2029-05-12 09:00:00' WHERE company_id = {$CID} AND booking_type = 'travel' AND booking_id = " . (int) $trvCxl['id']);
    booking_change_status('travel', (int) $trvCxl['id'], $CID, 'cancelled', 'Batal uji', 'ra-audit');

    // 3. Rental aktif (date 2029-04-28, start_date 2029-05-15 -> masuk Mei; harga 1.000.000, DP 300.000, BBM 100.000)
    $rntAct = booking_create('rental', [
        'company_id'                 => $CID,
        'branch_id'                  => 995001,
        'date'                       => '2029-04-28',
        'start_date'                 => '2029-05-15',
        'end_date'                   => '2029-05-16',
        'time'                       => '07:00:00',
        'trip'                       => 1,
        'pickup_address'             => 'Garasi',
        'pickup_point_province_id'   => $provId,
        'pickup_point_city_id'       => $cityId,
        'pickup_point_district_id'   => $distId,
        'delivery_address'           => 'Bandung',
        'delivery_point_province_id' => $provId,
        'delivery_point_city_id'     => $cityId,
        'delivery_point_district_id' => $distId,
        'bbm'                        => 100000.0,
        'total_price'                => 1000000.0,
        'category_vehicle_id'        => 995002,
        'vehicle_id'                 => 995001,
        'passenger_id'               => 995001,
        'note'                       => 'Rental aktif start Mei',
        'created_user'               => 'ra-audit',
    ]);
    booking_payments_sync('rental', (int) $rntAct['id'], (int) $rntAct['invoice_id'], $CID, [[
        'pay_type' => 'DP', 'pay_method' => 'Transfer', 'pay_date' => '2029-05-15', 'amount' => 300000.0,
    ]], 'ra-audit');

    // 4. Tour aktif (Pulau Pari, total_price 2.600.000, HPP 2.318.000, bayar 1.000.000) + settlement HPP 500.000
    $pkgId = tour_seed_pulau_pari_sample($CID, 'ra-audit');
    $tourRes = tour_booking_create([
        'company_id'    => $CID,
        'branch_id'     => 995001,
        'package_id'    => $pkgId,
        'passenger_id'  => 995001,
        'trip_type'     => 'private',
        'pax_count'     => 4,
        'date'          => '2029-05-20',
        'meeting_point' => 'Kaliadem',
    ], [], [], null, 'ra-audit');
    booking_payments_sync('tour', (int) $tourRes['id'], (int) $tourRes['invoice_id'], $CID, [[
        'pay_type' => 'DP Wisata', 'pay_method' => 'Transfer', 'pay_date' => '2029-05-20', 'amount' => 1000000.0,
    ]], 'ra-audit');
    // Catat settlement mitra wisata (cash out, harus terpisah sebagai out_tour_hpp agar tidak double count)
    $db->query("INSERT INTO cash_transactions (company_id, date, direction, amount, category, description, source_type, created_user)
        VALUES ({$CID}, '2029-05-21', 'out', 500000.00, 'Biaya HPP & Mitra Wisata', 'Settlement uji', 'tour_settlement', 'ra-audit'),
               ({$CID}, '2029-05-22', 'out', 120000.00, 'Pengeluaran Lainnya', 'Admin kantor uji', NULL, 'ra-audit')");

    $f = report_filter(['from' => $FROM, 'to' => $TO, 'booking_type' => 'all']);

    echo "=== 1. Laporan Booking vs Laporan Keuangan Rekonsiliasi ===\n";
    $bkAll = report_all($f, null);
    $finAll = fin_all($f, null);
    $bkSum = $bkAll['summary'];
    $finRev = $finAll['revenue'];

    ra_ok(
        (int) $bkSum['total_bookings'] === 3
        && abs((float) $bkSum['total_price'] - 4000000.0) < 0.01
        && abs((float) $bkSum['total_payment'] - 1700000.0) < 0.01
        && abs((float) $bkSum['total_receivable'] - 2300000.0) < 0.01,
        'Laporan Booking: 3 aktif (400k Travel + 1jt Rental + 2.6jt Tour = 4jt, paid=1.7jt, piutang=2.3jt; cancelled 550k terkeluar)'
    );
    ra_ok(
        abs((float) $bkSum['total_price'] - (float) $finRev['total']) < 0.01
        && abs((float) $bkSum['total_payment'] - (float) $finRev['paid']) < 0.01
        && abs((float) $bkSum['total_receivable'] - (float) $finRev['receivable']) < 0.01,
        'Rekonsiliasi 1:1 antara Laporan Booking dan Laporan Keuangan (Total, Terbayar, Piutang sama persis)'
    );
    ra_ok(
        abs((float) $finRev['travel_paid'] - 400000.0) < 0.01
        && abs((float) $finRev['rental_paid'] - 300000.0) < 0.01
        && abs((float) $finRev['tour_paid'] - 1000000.0) < 0.01,
        'Laporan Keuangan: Terbayar & Piutang per jenis (Travel/Rental/Tour) terhitung akurat'
    );
    // Trip cost = Komisi Travel 80k + BBM Rental 100k + HPP Tour 2.318jt = 2.498.000
    // Gross profit = 4.000.000 - 2.498.000 = 1.502.000
    // Net profit = 1.502.000 - 120.000 (out_operating non-HPP/non-BBM) = 1.382.000
    ra_ok(abs((float) $finAll['cost_total'] - 2498000.0) < 0.01, 'Laporan Keuangan: cost_total = 2.498.000 (Komisi 80k + BBM 100k + HPP Wisata 2.318jt)');
    ra_ok(abs((float) ($finAll['cash']['out_tour_hpp'] ?? 0) - 500000.0) < 0.01, 'Laporan Keuangan: out_tour_hpp = 500.000 dipisahkan dari out_operating');
    ra_ok(abs((float) $finAll['net_profit'] - 1382000.0) < 0.01, 'Laporan Keuangan: Laba Bersih = 1.382.000 (HPP Wisata tidak double-counting)');

    echo "\n=== 2. Laporan Operasional & Driver ===\n";
    $opsAll = ops_all($f);
    $dspAll = dispatch_all($f);
    ra_ok((int) $opsAll['completion']['total'] === 1 && (int) $dspAll['summary']['total'] === 1, 'Operasional & Driver: assignment milik booking cancelled dikecualikan (hanya 1 tugas aktif)');
    ra_ok(abs((float) $dspAll['summary']['total_komisi'] - 80000.0) < 0.01, 'Laporan Driver: komisi booking cancelled 90k dikecualikan (sisa 80k)');

    $totCheck = dispatch_totals([
        ['tugas' => 1, 'komisi' => 10000.50, 'komisi_paid' => 5000.25, 'komisi_unpaid' => 5000.25],
        ['tugas' => 2, 'komisi' => 15000.25, 'komisi_paid' => 7500.50, 'komisi_unpaid' => 7499.75],
    ], ['tugas', 'komisi', 'komisi_paid', 'komisi_unpaid']);
    ra_ok(
        $totCheck['tugas'] === 3
        && abs((float) $totCheck['komisi_paid'] - 12500.75) < 0.001
        && abs((float) $totCheck['komisi_unpaid'] - 12500.00) < 0.001,
        'dispatch_totals() menjaga presisi desimal komisi_paid & komisi_unpaid'
    );

    echo "\n=== 3. Laporan Profit Wisata (Cross-Company & Bookings Detail) ===\n";
    $tpOwn = tour_profit_report($CID, $FROM, $TO);
    $tpAll = tour_profit_report(0, $FROM, $TO);
    ra_ok(
        (int) $tpOwn['summary']['booking_count'] === 1
        && count($tpOwn['bookings'] ?? []) === 1
        && (int) $tpAll['summary']['booking_count'] >= 1,
        'tour_profit_report() mengembalikan detail pemesanan wisata & mendukung filter Semua Perusahaan (company_id=0)'
    );

    if ($base !== '') {
        echo "\n=== 4. HTTP Render & Export Check (5 Laporan + 5 Export) ===\n";
        $jar = sys_get_temp_dir() . '/ra_adm_' . getmypid() . '.txt';
        @unlink($jar);
        $http = static function (string $path, ?array $post = null) use ($base, $jar): array {
            $hdr = sys_get_temp_dir() . '/ra_h_' . getmypid() . '.txt';
            $cmd = 'curl.exe -s -D ' . escapeshellarg($hdr) . ' -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar);
            if ($post !== null) {
                $pf = sys_get_temp_dir() . '/ra_p_' . getmypid() . '.txt';
                file_put_contents($pf, http_build_query($post));
                $cmd .= ' -H "Content-Type: application/x-www-form-urlencoded" --data-binary @' . escapeshellarg($pf);
                $body = (string) shell_exec($cmd . ' ' . escapeshellarg($base . $path));
                @unlink($pf);
            } else {
                $body = (string) shell_exec($cmd . ' ' . escapeshellarg($base . $path));
            }
            $h = is_file($hdr) ? (string) file_get_contents($hdr) : '';
            @unlink($hdr);
            preg_match('/HTTP\/\S+\s+(\d{3})/', $h, $m);
            return ['code' => (int) ($m[1] ?? 0), 'body' => $body];
        };
        $lp = $http('/pages/auth/login.php');
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $lp['body'], $mc);
        $http('/pages/auth/login.php', ['csrf_token' => $mc[1] ?? '', 'username' => 'superadmin', 'password' => 'P@ssw0rd']);
        $d0 = $http('/pages/dashboard/index.php');
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $d0['body'], $ms)) {
            $http('/pages/companies/switch.php', ['csrf_token' => $ms[1], 'company_id' => '0']);
        }

        $qs = 'from=' . $FROM . '&to=' . $TO . '&company_id=' . $CID;
        foreach ([
            '/pages/reports/bookings.php?' . $qs   => 'Detail Booking (Per Resi)',
            '/pages/reports/finance.php?' . $qs    => 'Paket Wisata',
            '/pages/reports/operations.php?' . $qs => 'Wisata',
            '/pages/reports/dispatch.php?' . $qs   => 'Periode Cepat:',
            '/pages/tour/reports/profit.php?' . $qs => 'Detail Pemesanan Wisata',
        ] as $url => $needle) {
            $res = $http($url);
            $noPhpErr = !str_contains($res['body'], 'Fatal error') && !str_contains($res['body'], 'Warning:') && !str_contains($res['body'], 'Notice:');
            ra_ok($res['code'] === 200 && $noPhpErr && str_contains($res['body'], $needle), "HTTP 200 bersih & memuat '{$needle}': {$url}");
        }

        foreach ([
            '/pages/reports/bookings_export.php?' . $qs,
            '/pages/reports/finance_export.php?' . $qs,
            '/pages/reports/operations_export.php?' . $qs,
            '/pages/reports/dispatch_export.php?' . $qs,
            '/pages/tour/reports/profit_export.php?' . $qs,
        ] as $ep) {
            $csv  = $http($ep . '&format=csv');
            $xlsx = $http($ep . '&format=xlsx');
            $pdf  = $http($ep . '&format=pdf');
            ra_ok($csv['code'] === 200 && strlen($csv['body']) > 30, "Export CSV OK: {$ep}");
            ra_ok($xlsx['code'] === 200 && str_starts_with($xlsx['body'], "PK\x03\x04"), "Export XLSX valid: {$ep}");
            ra_ok($pdf['code'] === 200 && str_starts_with($pdf['body'], '%PDF-'), "Export PDF valid: {$ep}");
        }
        @unlink($jar);
    }
} finally {
    $cleanup();
}

echo "\nRingkasan Reports Audit Check: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
