<?php
/**
 * Self-check Modul Upah & Gaji Harian (`SalaryAdjustment`):
 * - Lazy schema + auto-number dokumen
 * - Simpan dokumen baru + rincian per karyawan + auto-sync ke Buku Kas (`Biaya Gaji Karyawan`)
 * - Ubah dokumen + replace rincian + update Buku Kas idempoten (tanpa duplikasi)
 * - Proteksi Tutup Buku (`finance_assert_unlocked`) pada ubah & hapus
 * - Hapus dokumen -> cascade rincian & unsync Buku Kas
 *
 * Usage: C:\xampp\php\php.exe tests/salary_adjustment_check.php
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/salary_adjustment_service.php';

$db = db();
$pass = 0;
$fail = 0;

function sa_ok(bool $cond, string $label): void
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

$_SESSION['user_id']        = 1;
$_SESSION['username']       = 'superadmin';
$_SESSION['role_name']      = 'Super Admin';
$_SESSION['is_super_admin'] = true;

salary_adj_ensure_schema();

// Cari company dengan minimal 2 karyawan aktif agar aman dan ter-scope tenant.
$compRow = $db->query(
    "SELECT c.id, COUNT(e.id) AS emp_cnt
       FROM companies c
       JOIN employees e ON e.company_id = c.id AND e.status = 'aktif'
      GROUP BY c.id
     HAVING emp_cnt >= 2
      ORDER BY c.id DESC
      LIMIT 1"
)->fetch_assoc();

if (!$compRow) {
    fwrite(STDERR, "[ABORT] Tidak ada company dengan >= 2 karyawan aktif untuk pengujian.\n");
    exit(1);
}

$cid = (int) $compRow['id'];
$empRows = $db->query(
    "SELECT id, name FROM employees WHERE company_id = {$cid} AND status = 'aktif' ORDER BY id ASC LIMIT 2"
)->fetch_all(MYSQLI_ASSOC);
$emp1 = (int) $empRows[0]['id'];
$emp2 = (int) $empRows[1]['id'];

$prevLock = finance_lock_info($cid);
$prevLockDate = $prevLock['lock_date'] ?? null;
$prevLockNote = (string) ($prevLock['note'] ?? '');

$createdId = 0;
$testDate  = '2099-12-15';
$testDoc   = 'TEST-GAJI-' . getmypid();

try {
    echo "1. Verifikasi schema, master Komponen Gaji & penomoran dokumen...\n";
    $nextDoc = salary_adj_next_doc_number($cid, $testDate);
    sa_ok(str_starts_with($nextDoc, 'GAJI-20991215-'), "salary_adj_next_doc_number menghasilkan prefix GAJI-YYYYMMDD-: {$nextDoc}");

    $compOpts = salary_adj_component_options($cid);
    $nullCompCount = (int) $db->query('SELECT COUNT(*) FROM payroll_components WHERE company_id IS NULL')->fetch_column();
    sa_ok($nullCompCount === 0, 'Tidak ada payroll_components dengan company_id NULL');
    $allOwnedByCid = count($compOpts) > 0 && count(array_filter($compOpts, static fn (array $o): bool => (int) $o['company_id'] !== $cid)) === 0;
    sa_ok($allOwnedByCid, 'Semua opsi komponen gaji dimiliki langsung oleh company_id aktif');
    $optNames = array_map(static fn (array $o): string => strtolower(trim($o['name'])), $compOpts);
    sa_ok(
        count($compOpts) >= 4
        && count($optNames) === count(array_unique($optNames))
        && in_array('upah dasar harian', $optNames, true)
        && in_array('lembur', $optNames, true),
        'Master Komponen Gaji menyediakan minimal 4 komponen aktif terdeduplikasi'
    );

    $firstCompId   = (int) $compOpts[0]['id'];
    $firstCompName = (string) $compOpts[0]['name'];
    $secondCompId  = (int) $compOpts[1]['id'];
    $secondCompName = (string) $compOpts[1]['name'];

    // Tolak ID komponen yang tidak ada / lintas tenant
    $rejectedComp = false;
    try {
        salary_adj_resolve_component($cid, 999999999);
    } catch (InvalidArgumentException $e) {
        $rejectedComp = str_contains(strtolower($e->getMessage()), 'komponen gaji');
    }
    sa_ok($rejectedComp, 'salary_adj_resolve_component menolak ID komponen tidak valid');

    echo "2. Verifikasi create + payroll_component_id + rincian karyawan + auto-sync Buku Kas...\n";
    $createdId = salary_adj_save($cid, null, [
        'date'                 => $testDate,
        'payroll_component_id' => $firstCompId,
        'document_number'      => $testDoc,
        'note'                 => 'Uji CLI create',
    ], [
        ['employee_id' => $emp1, 'amount' => 150000, 'note' => 'Shift A'],
        ['employee_id' => $emp2, 'amount' => 225000, 'note' => 'Shift B'],
    ], 'sa-test');
    sa_ok($createdId > 0, "salary_adj_save (create) menghasilkan id #{$createdId}");

    $found = salary_adj_find($createdId, $cid);
    $lines = salary_adj_lines($createdId, $cid);
    sa_ok(
        $found !== null
        && $found['document_number'] === $testDoc
        && (int) ($found['payroll_component_id'] ?? 0) === $firstCompId
        && (string) $found['component_name'] === $firstCompName
        && (int) $found['employee_count'] === 2
        && abs((float) $found['total_amount'] - 375000.0) < 0.01
        && count($lines) === 2,
        "Header (payroll_component_id=#{$firstCompId} '{$firstCompName}', Rp 375.000, 2 karyawan) & 2 rincian tersimpan akurat"
    );

    $cashRows = $db->query(
        "SELECT id, date, direction, amount, category, source_type, source_id
           FROM cash_transactions
          WHERE company_id = {$cid} AND source_type = 'salary_adjustment' AND source_id = {$createdId}"
    )->fetch_all(MYSQLI_ASSOC);
    sa_ok(
        count($cashRows) === 1
        && $cashRows[0]['date'] === $testDate
        && $cashRows[0]['direction'] === 'out'
        && $cashRows[0]['category'] === 'Biaya Gaji Karyawan'
        && abs((float) $cashRows[0]['amount'] - 375000.0) < 0.01,
        'Auto-sync Buku Kas membuat tepat 1 baris out Biaya Gaji Karyawan Rp 375.000'
    );

    echo "3. Verifikasi edit dokumen (ganti master komponen) + update idempoten Buku Kas...\n";
    $editedId = salary_adj_save($cid, $createdId, [
        'date'                 => $testDate,
        'payroll_component_id' => $secondCompId,
        'document_number'      => $testDoc,
        'note'                 => 'Uji CLI update',
    ], [
        ['employee_id' => $emp1, 'amount' => 180000, 'note' => 'Revisi A'],
        ['employee_id' => $emp2, 'amount' => 270000, 'note' => 'Revisi B'],
    ], 'sa-test');
    sa_ok($editedId === $createdId, 'salary_adj_save (update) mempertahankan ID yang sama');

    $found2 = salary_adj_find($createdId, $cid);
    $lines2 = salary_adj_lines($createdId, $cid);
    $cashRows2 = $db->query(
        "SELECT id, amount, category FROM cash_transactions
          WHERE company_id = {$cid} AND source_type = 'salary_adjustment' AND source_id = {$createdId}"
    )->fetch_all(MYSQLI_ASSOC);
    sa_ok(
        $found2 !== null
        && (int) ($found2['payroll_component_id'] ?? 0) === $secondCompId
        && $found2['component_name'] === $secondCompName
        && abs((float) $found2['total_amount'] - 450000.0) < 0.01
        && count($lines2) === 2
        && count($cashRows2) === 1
        && (int) $cashRows2[0]['id'] === (int) $cashRows[0]['id']
        && abs((float) $cashRows2[0]['amount'] - 450000.0) < 0.01,
        "Edit meng-update komponen ke '{$secondCompName}', total Rp 450.000 & baris cash yang sama tanpa duplikasi"
    );

    echo "4. Verifikasi proteksi Tutup Buku...\n";
    finance_set_lock_date($cid, '2099-12-31', 'Test lock salary adj', 'sa-test');
    $blockedEdit = false;
    try {
        salary_adj_save($cid, $createdId, [
            'date'           => $testDate,
            'component_name' => 'Upah Dasar Harian',
        ], [
            ['employee_id' => $emp1, 'amount' => 100000],
        ], 'sa-test');
    } catch (RuntimeException $e) {
        $blockedEdit = str_contains(strtolower($e->getMessage()), 'tutup buku');
    }
    sa_ok($blockedEdit, 'Edit pada tanggal terkunci ditolak oleh finance_assert_unlocked');

    $blockedDel = false;
    try {
        salary_adj_delete($createdId, $cid, 'sa-test');
    } catch (RuntimeException $e) {
        $blockedDel = str_contains(strtolower($e->getMessage()), 'tutup buku');
    }
    sa_ok($blockedDel, 'Hapus pada tanggal terkunci ditolak oleh finance_assert_unlocked');

    // Buka lock sementara sebelum test hapus
    finance_set_lock_date($cid, $prevLockDate, $prevLockNote, 'sa-test');

    echo "5. Verifikasi delete + cascade rincian + unsync Buku Kas...\n";
    $deleted = salary_adj_delete($createdId, $cid, 'sa-test');
    sa_ok($deleted === true, 'salary_adj_delete mengembalikan true');
    $createdId = 0;

    $afterHeader = $db->query("SELECT COUNT(*) FROM salary_adjustments WHERE company_id = {$cid} AND document_number = '" . $db->real_escape_string($testDoc) . "'")->fetch_column();
    $afterCash   = $db->query("SELECT COUNT(*) FROM cash_transactions WHERE company_id = {$cid} AND source_type = 'salary_adjustment' AND source_id = {$editedId}")->fetch_column();
    $afterLines  = $db->query("SELECT COUNT(*) FROM salary_adjustment_employees WHERE company_id = {$cid} AND salary_adjustment_id = {$editedId}")->fetch_column();
    sa_ok((int) $afterHeader === 0 && (int) $afterLines === 0 && (int) $afterCash === 0, 'Header, rincian karyawan, dan baris kas terhapus bersih');
} finally {
    // Kembalikan lock date & bersihkan sisa data uji bila sempat gagal di tengah jalan
    try {
        finance_set_lock_date($cid, $prevLockDate, $prevLockNote, 'sa-test-cleanup');
    } catch (Throwable $e) {
        // ignore
    }
    if ($createdId > 0) {
        $db->query("DELETE FROM cash_transactions WHERE company_id = {$cid} AND source_type = 'salary_adjustment' AND source_id = {$createdId}");
        $db->query("DELETE FROM salary_adjustments WHERE id = {$createdId} AND company_id = {$cid}");
    }
}

echo "\nSummary: PASS={$pass}, FAIL={$fail}\n";
exit($fail > 0 ? 1 : 0);
