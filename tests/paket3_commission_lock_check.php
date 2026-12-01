<?php
/**
 * Integration & Unit Check — Paket 3:
 *   1. Pencairan Komisi Sopir (Alternatif 1: Belum Dibayar / Sudah Dibayar + kunci baris komisi)
 *   2. Tutup Buku Bulanan (Period Lock) pada Buku Kas, Pengeluaran, Pemasukan, Pembayaran & Booking
 *
 * Usage: C:\xampp\php\php.exe tests/paket3_commission_lock_check.php
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/finance_sync.php';
require_once __DIR__ . '/../includes/booking_service.php';
require_once __DIR__ . '/../includes/invoice_service.php';
require_once __DIR__ . '/../pages/reports/_query.php';
require_once __DIR__ . '/../pages/reports/_dispatch_query.php';
require_once __DIR__ . '/../pages/finance/_cash_query.php';

finance_ensure_schema();
$c = db();

$fails = 0;
$passes = 0;
function p3_ok(bool $cond, string $msg): void
{
    global $fails, $passes;
    if ($cond) {
        $passes++;
        echo "  ok    {$msg}\n";
    } else {
        $fails++;
        echo "  FAIL  {$msg}\n";
    }
}

$p3Throws = static function (callable $fn, string $needle = ''): ?string {
    try {
        $fn();
        return null;
    } catch (Throwable $e) {
        if ($needle !== '' && stripos($e->getMessage(), $needle) === false) {
            return '__WRONG_MSG__:' . $e->getMessage();
        }
        return $e->getMessage();
    }
};

$CID = 991;
$cleanup = static function () use ($c, $CID): void {
    $c->query("DELETE FROM cash_transactions WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM booking_cost_lines WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM booking_status_history WHERE company_id = {$CID}");
    $c->query("DELETE FROM trip_assignments WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM invoices WHERE company_id = {$CID}");
    $c->query("DELETE FROM booking_passengers WHERE booking_id IN (SELECT id FROM rental_car_bookings WHERE company_id = {$CID}) OR passenger_id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM payment_gateway_orders WHERE company_id = {$CID}");
    $c->query("DELETE FROM travel_ticket_bookings WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM rental_car_bookings WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM document_sequences WHERE company_id = {$CID}");
    $c->query("DELETE FROM vehicles WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM employees WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM passengers WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM branches WHERE company_id = {$CID} OR id BETWEEN 991000 AND 991999");
    $c->query("DELETE FROM companies WHERE id = {$CID}");
    finance_lock_cache_clear($CID);
};
$cleanup();

try {
    echo "=== 1. Schema v13 Check ===\n";
    $colBcl = $c->query("SHOW COLUMNS FROM booking_cost_lines LIKE 'commission_cash_tx_id'")->fetch_assoc();
    $colCmp = $c->query("SHOW COLUMNS FROM companies LIKE 'finance_lock_date'")->fetch_assoc();
    $idxBcl = $c->query("SHOW INDEX FROM booking_cost_lines WHERE Key_name = 'ix_bcl_comm_tx'")->fetch_assoc();
    p3_ok((bool) $colBcl, 'Kolom booking_cost_lines.commission_cash_tx_id tersedia');
    p3_ok((bool) $colCmp, 'Kolom companies.finance_lock_date tersedia');
    p3_ok((bool) $idxBcl, 'Index ix_bcl_comm_tx tersedia');

    // Setup isolated tenant 991
    $c->query("INSERT INTO companies (id, group_id, code, name, is_active) VALUES ({$CID}, 1, 'P3-CHK', 'Tenant Paket3 Check', 1)");
    $c->query("INSERT INTO branches (id, company_id, code, name) VALUES (991000, {$CID}, 'P3-BR', 'Cabang P3')");
    $c->query("INSERT INTO passengers (id, company_id, code, name, phone_number) VALUES (991000, {$CID}, 'P3-PAX', 'Tamu P3', '62811111111')");
    $c->query("INSERT INTO employees (id, company_id, code, name, job_position, status, join_date)
        VALUES (991000, {$CID}, 'P3-DRV1', 'Sopir P3 Satu', 'Driver', 'aktif', '2026-01-01'),
               (991001, {$CID}, 'P3-DRV2', 'Sopir P3 Dua', 'Driver', 'aktif', '2026-01-01')");

    // Bookings: 2 active (rental + travel) + 1 cancelled
    $c->query("INSERT INTO rental_car_bookings
        (id, company_id, branch_id, document_number, date, start_date, end_date, time,
         pickup_point_district_id, delivery_point_district_id, total_price, total_payment, passenger_id, created_user)
        VALUES (991000, {$CID}, 991000, 'RNT-P3-01', '2027-01-10', '2027-01-10', '2027-01-11', '08:00:00', 1, 1, 800000, 0, 991000, 'p3-test')");
    $inv991000 = invoice_issue($CID, 'rental', 991000, 991000, 'RNT-P3-01', 800000.0, 'p3-test');
    $c->query("INSERT INTO travel_ticket_bookings
        (id, company_id, branch_id, document_number, date, time, pickup_point_district_id, delivery_point_district_id,
         total_price, total_payment, passenger_id, created_user)
        VALUES (991001, {$CID}, 991000, 'TRV-P3-01', '2027-01-11', '09:00:00', 1, 1, 400000, 0, 991000, 'p3-test'),
               (991002, {$CID}, 991000, 'TRV-P3-CANCEL', '2027-01-11', '10:00:00', 1, 1, 300000, 0, 991000, 'p3-test')");

    // Assign commissions via booking_crew_sync, then cancel TRV-P3-CANCEL to verify cancelled booking is excluded
    booking_crew_sync('rental', 991000, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991000, 'amount' => 150000],
    ], null, 'p3-test');
    booking_crew_sync('travel', 991001, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991000, 'amount' => 100000],
    ], null, 'p3-test');
    booking_crew_sync('travel', 991002, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991000, 'amount' => 80000],
    ], null, 'p3-test');
    booking_change_status('travel', 991002, $CID, 'cancelled', 'batal uji', 'p3-test');

    // Simulasikan session perusahaan 991
    $_SESSION['role_name']  = 'Admin Perusahaan';
    $_SESSION['company_id'] = $CID;
    $_SESSION['username']   = 'p3-test';

    $f = [
        'from'              => '2027-01-01',
        'to'                => '2027-01-31',
        'booking_type'      => 'all',
        'company_ids'       => [$CID],
        'filter_company_id' => $CID,
    ];

    echo "=== 2. Komisi Sopir (Alternatif 1) Check ===\n";
    $sum1  = dispatch_summary($f);
    $drv1s = dispatch_driver_load($f);
    $drv1  = null;
    foreach ($drv1s as $dr) {
        if ((int) $dr['id'] === 991000) {
            $drv1 = $dr;
            break;
        }
    }
    p3_ok(abs((float) $sum1['total_komisi'] - 250000.0) < 0.01, "dispatch_summary total_komisi = 250.000 (cancelled 80.000 dikecualikan)");
    p3_ok(abs((float) $sum1['total_komisi_paid']) < 0.01 && abs((float) $sum1['total_komisi_unpaid'] - 250000.0) < 0.01,
        "dispatch_summary sebelum bayar: paid=0, unpaid=250.000");
    p3_ok($drv1 !== null && count($drv1['unpaid_cost_ids']) === 2 && abs((float) $drv1['komisi'] - 250000.0) < 0.01,
        "dispatch_driver_load mendeteksi 2 unpaid_cost_ids (Rp 250.000)");

    // Bayar kedua komisi lewat cash_tx_save + penandaan commission_cash_tx_id
    $unpaidIds = array_map('intval', $drv1['unpaid_cost_ids']);
    $txId = cash_tx_save(0, [
        'date'        => '2027-01-12',
        'direction'   => 'out',
        'amount'      => '250000',
        'category'    => 'Komisi Sopir',
        'description' => 'Pencairan Komisi Sopir: Sopir P3 Satu',
    ], $CID, 'p3-test');
    p3_ok($txId > 0, "Berhasil buat transaksi pengeluaran komisi #{$txId}");

    $ph = implode(',', array_fill(0, count($unpaidIds), '?'));
    $mk = $c->prepare("UPDATE booking_cost_lines SET commission_cash_tx_id = ?, modified_user = 'p3-test', modified_date = NOW() WHERE company_id = ? AND id IN ({$ph})");
    $types = 'ii' . str_repeat('i', count($unpaidIds));
    $params = array_merge([$txId, $CID], $unpaidIds);
    $mk->bind_param($types, ...$params);
    $mk->execute();
    $mk->close();

    $cntMap = finance_cash_tx_commission_counts([$txId]);
    p3_ok(($cntMap[$txId] ?? 0) === 2, 'finance_cash_tx_commission_counts menampilkan 2 baris terhubung');

    $sum2  = dispatch_summary($f);
    $drv2s = dispatch_driver_load($f);
    $drv2  = null;
    foreach ($drv2s as $dr) {
        if ((int) $dr['id'] === 991000) {
            $drv2 = $dr;
            break;
        }
    }
    p3_ok(abs((float) $sum2['total_komisi_paid'] - 250000.0) < 0.01 && abs((float) $sum2['total_komisi_unpaid']) < 0.01,
        'dispatch_summary setelah bayar: paid=250.000, unpaid=0');
    p3_ok($drv2 !== null && empty($drv2['unpaid_cost_ids']) && abs((float) $drv2['komisi_paid'] - 250000.0) < 0.01,
        'dispatch_driver_load: status Lunas (unpaid_cost_ids kosong)');

    // Test lock guards on paid booking_cost_lines
    $errSwap = $p3Throws(static fn() => booking_crew_sync('rental', 991000, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991001, 'amount' => 150000],
    ], null, 'p3-test'), 'terkunci');
    p3_ok($errSwap !== null && !str_starts_with($errSwap, '__WRONG_MSG__'), 'Ganti sopir yang komisinya sudah dibayar ditolak');

    $errAmt = $p3Throws(static fn() => booking_crew_sync('rental', 991000, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991000, 'amount' => 200000],
    ], null, 'p3-test'), 'terkunci');
    p3_ok($errAmt !== null && !str_starts_with($errAmt, '__WRONG_MSG__'), 'Ubah nominal komisi yang sudah dibayar ditolak');

    // Keep paid line intact + add second unpaid crew line -> allowed!
    booking_crew_sync('rental', 991000, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991000, 'amount' => 150000],
        ['type' => 'Kernet', 'employee_id' => 991001, 'amount' => 50000],
    ], null, 'p3-test');
    $crewAfterAdd = booking_crew_list('rental', 991000);
    p3_ok(count($crewAfterAdd) === 2 && (int) $crewAfterAdd[0]['commission_cash_tx_id'] === $txId && (int) ($crewAfterAdd[1]['commission_cash_tx_id'] ?? 0) === 0,
        'Menambah Kernet mempertahankan baris Sopir yang terkunci & id Pengeluarannya');

    $errCancel = $p3Throws(static fn() => booking_change_status('rental', 991000, $CID, 'cancelled', 'uji', 'p3-test'), 'dicairkan');
    p3_ok($errCancel !== null && !str_starts_with($errCancel, '__WRONG_MSG__'), 'Membatalkan booking dengan komisi sudah dibayar ditolak');

    $errDelBk = $p3Throws(static fn() => booking_delete('rental', 991000, $CID), 'sudah dibayar');
    p3_ok($errDelBk !== null && !str_starts_with($errDelBk, '__WRONG_MSG__'), 'Menghapus booking dengan komisi sudah dibayar ditolak');

    // Delete Pengeluaran -> auto-unlocks booking_cost_lines
    $unlocked = finance_unlock_commission_lines($txId, $CID);
    $delTx = $c->prepare('DELETE FROM cash_transactions WHERE id = ? AND company_id = ?');
    $delTx->bind_param('ii', $txId, $CID);
    $delTx->execute();
    $delTx->close();
    p3_ok($unlocked === 2, "Hapus Pengeluaran #{$txId} membuka kunci 2 baris komisi");

    // Now driver swap MUST succeed
    booking_crew_sync('rental', 991000, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991001, 'amount' => 150000],
    ], null, 'p3-test');
    $crewAfterSwap = booking_crew_list('rental', 991000);
    p3_ok(count($crewAfterSwap) === 1 && (int) $crewAfterSwap[0]['employee_id'] === 991001,
        'Setelah Pengeluaran dihapus, penggantian Sopir ke Sopir Dua berhasil');

    echo "=== 3. Tutup Buku Bulanan (Period Lock) Check ===\n";
    finance_set_lock_date($CID, '2027-01-15', 'Tutup buku Jan 2027', 'p3-admin');
    $lInfo = finance_lock_info($CID);
    p3_ok($lInfo['lock_date'] === '2027-01-15' && finance_is_date_locked($CID, '2027-01-15') && !finance_is_date_locked($CID, '2027-01-16'),
        'finance_set_lock_date & boundary 2027-01-15 vs 2027-01-16 tepat');

    // Create a post-lock transaction on 2027-01-20 first (must succeed)
    $openTxId = cash_tx_save(0, [
        'date'        => '2027-01-20',
        'direction'   => 'out',
        'amount'      => '75000',
        'category'    => 'Tol & Parkir',
        'description' => 'Tol tanggal terbuka',
    ], $CID, 'p3-test');
    p3_ok($openTxId > 0, 'Transaksi kas di atas tanggal lock (2027-01-20) diperbolehkan');

    // Block cash_tx_validate / cash_tx_save <= 2027-01-15
    $vErrs = cash_tx_validate([
        'date'      => '2027-01-15',
        'direction' => 'out',
        'amount'    => '50000',
        'category'  => 'BBM',
    ], $CID);
    p3_ok(!empty($vErrs) && stripos(implode(' ', $vErrs), 'Tutup Buku') !== false,
        'cash_tx_validate menolak tanggal <= lock_date');

    $errLockIns = $p3Throws(static fn() => cash_tx_save(0, [
        'date'      => '2027-01-10',
        'direction' => 'in',
        'amount'    => '50000',
        'category'  => 'Pendapatan Lain',
    ], $CID, 'p3-test'), 'Tutup Buku');
    p3_ok($errLockIns !== null && !str_starts_with($errLockIns, '__WRONG_MSG__'),
        'cash_tx_save insert pada tanggal terkunci ditolak');

    $errLockMove = $p3Throws(static fn() => cash_tx_save($openTxId, [
        'date'      => '2027-01-12',
        'direction' => 'out',
        'amount'    => '75000',
        'category'  => 'Tol & Parkir',
    ], $CID, 'p3-test'), 'Tutup Buku');
    p3_ok($errLockMove !== null && !str_starts_with($errLockMove, '__WRONG_MSG__'),
        'Memindahkan tanggal transaksi terbuka ke tanggal terkunci ditolak');

    // Block booking mutations <= 2027-01-15
    $errCrewLock = $p3Throws(static fn() => booking_crew_sync('rental', 991000, $CID, 0.0, [
        ['type' => 'Sopir', 'employee_id' => 991000, 'amount' => 150000],
    ], null, 'p3-test'), 'Tutup Buku');
    p3_ok($errCrewLock !== null && !str_starts_with($errCrewLock, '__WRONG_MSG__'),
        'booking_crew_sync pada booking tanggal terkunci ditolak');

    $errStatusLock = $p3Throws(static fn() => booking_change_status('rental', 991000, $CID, 'done', 'uji lock', 'p3-test'), 'Tutup Buku');
    p3_ok($errStatusLock !== null && !str_starts_with($errStatusLock, '__WRONG_MSG__'),
        'booking_change_status pada booking tanggal terkunci ditolak');

    $errReschedLock = $p3Throws(static fn() => booking_reschedule('rental', 991000, $CID, '2027-01-22', '09:00:00', null, 'p3-test'), 'Tutup Buku');
    p3_ok($errReschedLock !== null && !str_starts_with($errReschedLock, '__WRONG_MSG__'),
        'booking_reschedule pada booking tanggal terkunci ditolak');

    $errDelLock = $p3Throws(static fn() => booking_delete('rental', 991000, $CID), 'Tutup Buku');
    p3_ok($errDelLock !== null && !str_starts_with($errDelLock, '__WRONG_MSG__'),
        'booking_delete pada booking tanggal terkunci ditolak');

    // Test smart payment diff lock on rental 991000
    $errPayOld = $p3Throws(static fn() => booking_payments_sync('rental', 991000, $inv991000, $CID, [
        ['pay_type' => 'Down Payment (DP)', 'pay_method' => 'Tunai', 'amount' => 200000, 'pay_date' => '2027-01-14'],
    ], 'p3-test'), 'Tutup Buku');
    p3_ok($errPayOld !== null && !str_starts_with($errPayOld, '__WRONG_MSG__'),
        'Menambah pembayaran bertanggal <= lock_date ditolak');

    booking_payments_sync('rental', 991000, $inv991000, $CID, [
        ['pay_type' => 'Pelunasan', 'pay_method' => 'Tunai', 'amount' => 200000, 'pay_date' => '2027-01-20'],
    ], 'p3-test');
    p3_ok(true, 'Menambah pembayaran bertanggal > lock_date (2027-01-20) pada booking lama diperbolehkan');

    // Test booking_create blocked <= lock_date and allowed > lock_date
    $errCreateLock = $p3Throws(static fn() => booking_create('rental', [
        'company_id'                 => $CID,
        'branch_id'                  => 991000,
        'date'                       => '2027-01-10',
        'start_date'                 => '2027-01-10',
        'end_date'                   => '2027-01-11',
        'time'                       => '08:00:00',
        'pickup_point_district_id'   => 1,
        'delivery_point_district_id' => 1,
        'total_price'                => 500000,
        'passenger_id'               => 991000,
        'created_user'               => 'p3-test',
    ]), 'Tutup Buku');
    p3_ok($errCreateLock !== null && !str_starts_with($errCreateLock, '__WRONG_MSG__'),
        'booking_create pada tanggal terkunci ditolak');

    $openBkRes = booking_create('rental', [
        'company_id'                 => $CID,
        'branch_id'                  => 991000,
        'date'                       => '2027-01-20',
        'start_date'                 => '2027-01-20',
        'end_date'                   => '2027-01-21',
        'time'                       => '08:00:00',
        'pickup_point_district_id'   => 1,
        'delivery_point_district_id' => 1,
        'total_price'                => 500000,
        'passenger_id'               => 991000,
        'created_user'               => 'p3-test',
    ]);
    $openBkId = (int) ($openBkRes['id'] ?? 0);
    p3_ok($openBkId > 0, 'Membuat booking pada tanggal terbuka (2027-01-20) berhasil');

    // Unlock and re-verify
    finance_set_lock_date($CID, null, 'Buka kunci uji', 'p3-admin');
    p3_ok(!finance_is_date_locked($CID, '2027-01-10'), 'Setelah unlock, tanggal 2027-01-10 terbuka kembali');
    $txUnlocked = cash_tx_save(0, [
        'date'      => '2027-01-10',
        'direction' => 'out',
        'amount'    => '40000',
        'category'  => 'BBM',
    ], $CID, 'p3-test');
    p3_ok($txUnlocked > 0, 'Setelah unlock, input transaksi tanggal 2027-01-10 berhasil');
} finally {
    $cleanup();
}

echo "\nTotal: {$passes} pass, {$fails} fail\n";
exit($fails > 0 ? 1 : 0);
