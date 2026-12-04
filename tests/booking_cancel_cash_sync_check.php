<?php
/**
 * Regression Check: Pembatalan booking (Travel, Rental, Tour) wajib membatalkan invoice
 * (termasuk invoice berstatus 'paid' / 'partial') dan otomatis menghapus entri
 * cash_transactions hasil auto-sync ('booking_payment', 'booking_bbm', 'crew_commission'),
 * serta memulihkannya kembali jika status booking diaktifkan lagi dari 'cancelled'.
 *
 * Usage: C:\xampp\php\php.exe tests/booking_cancel_cash_sync_check.php
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/booking_service.php';
require_once __DIR__ . '/../includes/invoice_service.php';
require_once __DIR__ . '/../includes/tour_service.php';

tour_ensure_schema();
finance_ensure_schema();
$db = db();

$fails  = 0;
$passes = 0;
function bccs_ok(bool $cond, string $msg): void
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

$CID = 994;
$cleanup = static function () use ($db, $CID): void {
    $db->query("DELETE FROM wa_followups WHERE company_id = {$CID}");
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
    $db->query("DELETE FROM passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM branches WHERE company_id = {$CID}");
    $db->query("DELETE FROM companies WHERE id = {$CID}");
};
$cleanup();

$_SESSION['user_id']        = 1;
$_SESSION['username']       = 'bccs-test';
$_SESSION['role_name']      = 'Super Admin';
$_SESSION['is_super_admin'] = true;
$_SESSION['company_id']     = $CID;

try {
    $today = date('Y-m-d');
    $dist  = $db->query('SELECT id, city_id, province_id FROM districts ORDER BY id ASC LIMIT 1')->fetch_assoc();
    $distId = (int) ($dist['id'] ?? 1);
    $cityId = (int) ($dist['city_id'] ?? 1);
    $provId = (int) ($dist['province_id'] ?? 1);

    $db->query("INSERT INTO companies (id, group_id, code, name, phone_number, is_active) VALUES ({$CID}, 1, 'TST994', 'Uji Cancel Sync', '08111111994', 1)");
    $db->query("INSERT INTO branches (id, company_id, code, name) VALUES (994001, {$CID}, 'PST', 'Pusat Uji')");
    $db->query("INSERT INTO passengers (id, company_id, code, name, phone_number) VALUES (994001, {$CID}, 'PAX-994', 'Penumpang Uji Cancel', '62811111994')");

    echo "=== 1. Travel Paid Booking -> Cancel -> Guard -> Restore ===\n";
    $trv = booking_create('travel', [
        'company_id'                 => $CID,
        'branch_id'                  => 994001,
        'date'                       => $today,
        'time'                       => '08:00:00',
        'pickup_address'             => 'Jemput Uji',
        'pickup_point_province_id'   => $provId,
        'pickup_point_city_id'       => $cityId,
        'pickup_point_district_id'   => $distId,
        'delivery_address'           => 'Antar Uji',
        'delivery_point_province_id' => $provId,
        'delivery_point_city_id'     => $cityId,
        'delivery_point_district_id' => $distId,
        'total_price'                => 450000.0,
        'category_vehicle_id'        => null,
        'vehicle_id'                 => null,
        'passenger_id'               => 994001,
        'note'                       => 'Uji cancel paid travel',
        'created_user'               => 'bccs-test',
    ]);
    $trvId    = (int) $trv['id'];
    $trvInvId = (int) $trv['invoice_id'];
    booking_payments_sync('travel', $trvId, $trvInvId, $CID, [[
        'pay_type'   => 'Pembayaran Penuh (Full)',
        'pay_method' => 'Tunai',
        'pay_date'   => $today,
        'amount'     => 450000.0,
    ]], 'bccs-test');

    $stTrvPaid = (string) $db->query("SELECT status FROM invoices WHERE id = {$trvInvId}")->fetch_column();
    $cashTrvPaid = (int) $db->query("SELECT COUNT(*) FROM cash_transactions WHERE company_id = {$CID} AND source_type = 'booking_payment'")->fetch_row()[0];
    bccs_ok($stTrvPaid === 'paid' && $cashTrvPaid === 1, 'Travel lunas: invoice=paid dan 1 transaksi kas terbentuk');

    booking_change_status('travel', $trvId, $CID, 'cancelled', 'Uji batalkan travel lunas', 'bccs-test');
    $stTrvCancel   = (string) $db->query("SELECT status FROM invoices WHERE id = {$trvInvId}")->fetch_column();
    $cashTrvCancel = (int) $db->query("SELECT COUNT(*) FROM cash_transactions WHERE company_id = {$CID} AND source_type = 'booking_payment'")->fetch_row()[0];
    bccs_ok($stTrvCancel === 'cancelled' && $cashTrvCancel === 0, 'Setelah Travel cancelled: invoice=cancelled dan kas booking_payment terhapus otomatis');

    finance_sync_invoice_payments_to_cash($CID, $trvInvId, 'INV-TEST', 'travel', $trv['document_number']);
    $cashTrvGuard = (int) $db->query("SELECT COUNT(*) FROM cash_transactions WHERE company_id = {$CID} AND source_type = 'booking_payment'")->fetch_row()[0];
    bccs_ok($cashTrvGuard === 0, 'Guard: finance_sync_invoice_payments_to_cash tidak memasukkan ulang kas jika invoice/booking cancelled');

    booking_change_status('travel', $trvId, $CID, 'scheduled', 'Aktifkan kembali travel', 'bccs-test');
    $stTrvRestore   = (string) $db->query("SELECT status FROM invoices WHERE id = {$trvInvId}")->fetch_column();
    $cashTrvRestore = $db->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS tot FROM cash_transactions WHERE company_id = {$CID} AND source_type = 'booking_payment'")->fetch_assoc();
    bccs_ok(
        $stTrvRestore === 'paid' && (int) $cashTrvRestore['cnt'] === 1 && abs((float) $cashTrvRestore['tot'] - 450000.0) < 0.01,
        'Saat Travel dipulihkan dari cancelled: invoice kembali paid & kas Rp 450.000 dipulihkan otomatis'
    );

    echo "\n=== 2. Rental Paid + BBM -> Cancel -> Restore ===\n";
    $rnt = booking_create('rental', [
        'company_id'                 => $CID,
        'branch_id'                  => 994001,
        'date'                       => $today,
        'time'                       => '09:00:00',
        'start_date'                 => $today,
        'end_date'                   => $today,
        'trip'                       => 1,
        'pickup_address'             => 'Garasi Uji',
        'pickup_point_province_id'   => $provId,
        'pickup_point_city_id'       => $cityId,
        'pickup_point_district_id'   => $distId,
        'delivery_address'           => 'Tujuan Uji',
        'delivery_point_province_id' => $provId,
        'delivery_point_city_id'     => $cityId,
        'delivery_point_district_id' => $distId,
        'bbm'                        => 150000.0,
        'total_price'                => 1000000.0,
        'category_vehicle_id'        => null,
        'vehicle_id'                 => null,
        'passenger_id'               => 994001,
        'note'                       => 'Uji cancel paid rental',
        'created_user'               => 'bccs-test',
    ]);
    $rntId    = (int) $rnt['id'];
    $rntInvId = (int) $rnt['invoice_id'];
    booking_payments_sync('rental', $rntId, $rntInvId, $CID, [[
        'pay_type'   => 'Down Payment (DP)',
        'pay_method' => 'Transfer Bank',
        'pay_date'   => $today,
        'amount'     => 400000.0,
    ]], 'bccs-test');

    $rntPayCntBefore = (int) $db->query("SELECT COUNT(*) FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type='booking_payment' AND ct.source_id=bcl.id WHERE bcl.booking_type='rental' AND bcl.booking_id={$rntId}")->fetch_row()[0];
    $rntBbmCntBefore = (int) $db->query("SELECT COUNT(*) FROM cash_transactions WHERE company_id={$CID} AND source_type='booking_bbm' AND source_id={$rntId}")->fetch_row()[0];
    $rntInvBefore    = (string) $db->query("SELECT status FROM invoices WHERE id={$rntInvId}")->fetch_column();
    bccs_ok($rntInvBefore === 'partial' && $rntPayCntBefore === 1 && $rntBbmCntBefore === 1, 'Rental DP + BBM: invoice=partial, 1 kas payment, 1 kas BBM');

    booking_change_status('rental', $rntId, $CID, 'cancelled', 'Uji batalkan rental', 'bccs-test');
    $rntPayCntCancel = (int) $db->query("SELECT COUNT(*) FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type='booking_payment' AND ct.source_id=bcl.id WHERE bcl.booking_type='rental' AND bcl.booking_id={$rntId}")->fetch_row()[0];
    $rntBbmCntCancel = (int) $db->query("SELECT COUNT(*) FROM cash_transactions WHERE company_id={$CID} AND source_type='booking_bbm' AND source_id={$rntId}")->fetch_row()[0];
    $rntInvCancel    = (string) $db->query("SELECT status FROM invoices WHERE id={$rntInvId}")->fetch_column();
    bccs_ok($rntInvCancel === 'cancelled' && $rntPayCntCancel === 0 && $rntBbmCntCancel === 0, 'Setelah Rental cancelled: invoice=cancelled, kas payment=0, kas BBM=0');

    booking_change_status('rental', $rntId, $CID, 'scheduled', 'Aktifkan kembali rental', 'bccs-test');
    $rntPaySumRestore = (float) $db->query("SELECT COALESCE(SUM(ct.amount),0) FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type='booking_payment' AND ct.source_id=bcl.id WHERE bcl.booking_type='rental' AND bcl.booking_id={$rntId}")->fetch_column();
    $rntBbmSumRestore = (float) $db->query("SELECT COALESCE(SUM(amount),0) FROM cash_transactions WHERE company_id={$CID} AND source_type='booking_bbm' AND source_id={$rntId}")->fetch_column();
    $rntInvRestore    = (string) $db->query("SELECT status FROM invoices WHERE id={$rntInvId}")->fetch_column();
    bccs_ok(
        $rntInvRestore === 'partial' && abs($rntPaySumRestore - 400000.0) < 0.01 && abs($rntBbmSumRestore - 150000.0) < 0.01,
        'Saat Rental dipulihkan: invoice=partial, kas DP (400rb) & kas BBM (150rb) terpulihkan'
    );

    echo "\n=== 3. Tour Paid Booking -> Cancel -> Restore ===\n";
    $pkgId = tour_seed_pulau_pari_sample($CID, 'bccs-test');
    $pkgLd = tour_package_load($pkgId, $CID);
    $tourRes = tour_booking_create([
        'company_id'    => $CID,
        'branch_id'     => 994001,
        'package_id'    => $pkgId,
        'passenger_id'  => 994001,
        'trip_type'     => 'private',
        'pax_count'     => 4,
        'date'          => $today,
        'meeting_point' => 'Kaliadem',
    ], [], [], null, 'bccs-test');
    $tourId    = (int) $tourRes['id'];
    $tourInvId = (int) $tourRes['invoice_id'];
    $tourTot   = (float) $tourRes['total_price'];

    booking_payments_sync('tour', $tourId, $tourInvId, $CID, [[
        'pay_type'   => 'Pelunasan',
        'pay_method' => 'Transfer',
        'pay_date'   => $today,
        'amount'     => $tourTot,
    ]], 'bccs-test');
    $tourInvBefore = (string) $db->query("SELECT status FROM invoices WHERE id={$tourInvId}")->fetch_column();
    $tourCashBefore = (int) $db->query("SELECT COUNT(*) FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type='booking_payment' AND ct.source_id=bcl.id WHERE bcl.booking_type='tour' AND bcl.booking_id={$tourId}")->fetch_row()[0];
    bccs_ok($tourInvBefore === 'paid' && $tourCashBefore === 1, 'Tour lunas: invoice=paid dan 1 transaksi kas terbentuk');

    booking_change_status('tour', $tourId, $CID, 'cancelled', 'Uji batalkan wisata lunas', 'bccs-test');
    $tourInvCancel  = (string) $db->query("SELECT status FROM invoices WHERE id={$tourInvId}")->fetch_column();
    $tourCashCancel = (int) $db->query("SELECT COUNT(*) FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type='booking_payment' AND ct.source_id=bcl.id WHERE bcl.booking_type='tour' AND bcl.booking_id={$tourId}")->fetch_row()[0];
    bccs_ok($tourInvCancel === 'cancelled' && $tourCashCancel === 0, 'Setelah Tour cancelled: invoice=cancelled dan kas booking_payment terhapus otomatis');

    booking_change_status('tour', $tourId, $CID, 'scheduled', 'Aktifkan kembali wisata', 'bccs-test');
    $tourInvRestore  = (string) $db->query("SELECT status FROM invoices WHERE id={$tourInvId}")->fetch_column();
    $tourCashRestore = (float) $db->query("SELECT COALESCE(SUM(ct.amount),0) FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type='booking_payment' AND ct.source_id=bcl.id WHERE bcl.booking_type='tour' AND bcl.booking_id={$tourId}")->fetch_column();
    bccs_ok(
        $tourInvRestore === 'paid' && abs($tourCashRestore - $tourTot) < 0.01,
        'Saat Tour dipulihkan: invoice kembali paid & kas wisata dipulihkan otomatis'
    );
} finally {
    $cleanup();
}

echo "\nRingkasan Booking Cancel Cash Sync Check: {$passes} passed, {$fails} failed.\n";
exit($fails === 0 ? 0 : 1);
