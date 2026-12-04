<?php
/**
 * Integration & Unit Check — Antrean Follow-Up & Win-Back CS WhatsApp Omnichannel:
 *  - Skema wa_followups idempoten
 *  - Seed 4 Quick Replies win-back (/dp, /reschedule, /winback, /h1) tanpa menimpa edit PT
 *  - Deteksi otomatis antrean unpaid_dp (>= 2 jam), h1_confirm (besok), cancelled (tanpa DP & sudah DP)
 *  - Hook booking_change_status(..., 'cancelled'): auto-insert wa_followups, auto-dismiss unpaid_dp, auto-tag 'Cancel'
 *  - Aksi snooze (+3 hari) -> sembunyi di bucket utama & tampil di tab snoozed, reopen, dismiss
 *  - Hook wa_followup_on_cs_outbound -> status contacted + contact_count++
 *  - Hook booking_create untuk penumpang yang sama -> status recovered + recovered_amount + lepas tag 'Cancel'
 *  - Metrik owner wa_followup_metrics()
 *
 * Usage: C:\xampp\php\php.exe tests/wa_followup_check.php
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/wa_followup_service.php';
require_once __DIR__ . '/../includes/booking_service.php';

wa_omni_ensure_schema();
wa_followup_ensure_schema();
$db = db();

$fails  = 0;
$passes = 0;
function waf_ok(bool $cond, string $msg): void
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

$CID = 991;
$cleanup = static function () use ($db, $CID): void {
    $db->query("DELETE FROM wa_followups WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_quick_replies WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_messages WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_conversations WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_sessions WHERE company_id = {$CID}");
    $db->query("DELETE FROM cash_transactions WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_cost_lines WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_status_history WHERE company_id = {$CID}");
    $db->query("DELETE FROM invoices WHERE company_id = {$CID}");
    $db->query("DELETE FROM document_sequences WHERE company_id = {$CID}");
    $db->query("DELETE FROM travel_ticket_bookings WHERE company_id = {$CID}");
    $db->query("DELETE FROM rental_car_bookings WHERE company_id = {$CID}");
    $db->query("DELETE FROM passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM branches WHERE company_id = {$CID}");
    $db->query("DELETE FROM companies WHERE id = {$CID}");
};
$cleanup();

$_SESSION['user_id']        = 1;
$_SESSION['username']       = 'waf-test';
$_SESSION['role_name']      = 'Super Admin';
$_SESSION['is_super_admin'] = true;
$_SESSION['company_id']     = $CID;

try {
    echo "=== 1. Schema & Seed Quick Replies ===\n";
    $chkTbl = $db->query("SHOW TABLES LIKE 'wa_followups'");
    waf_ok($chkTbl && $chkTbl->num_rows === 1, 'Tabel wa_followups terbuat');
    if ($chkTbl) $chkTbl->close();

    // Seed company, branch, district, passenger, session
    $grpId = (int) ($db->query("SELECT id FROM `groups` ORDER BY id ASC LIMIT 1")->fetch_column() ?: 1);
    $db->query("INSERT INTO companies (id, group_id, code, name, is_active) VALUES ({$CID}, {$grpId}, 'WAF', 'WAF Test Trans', 1)");
    $db->query("INSERT INTO branches (company_id, code, name, is_active) VALUES ({$CID}, 'PST', 'Pusat', 1)");
    $branchId = (int) $db->insert_id;

    // Seed quick replies + verifikasi non-overwrite
    unset($_SESSION['_vst_qr_seeded_v1_' . $CID]);
    wa_followup_seed_quick_replies($CID);
    $stQr = $db->prepare("SELECT shortcut, body FROM wa_quick_replies WHERE company_id = ? AND shortcut IN ('dp','reschedule','winback','h1')");
    $stQr->bind_param('i', $CID);
    $stQr->execute();
    $qrRows = $stQr->get_result()->fetch_all(MYSQLI_ASSOC);
    $stQr->close();
    waf_ok(count($qrRows) === 4, '4 template Quick Reply follow-up di-seed otomatis');

    // Simulasikan PT mengedit /dp lalu seed ulang -> tidak tertimpa
    $db->query("UPDATE wa_quick_replies SET body = 'CUSTOM BODY PT' WHERE company_id = {$CID} AND shortcut = 'dp'");
    unset($_SESSION['_vst_qr_seeded_v1_' . $CID]);
    wa_followup_seed_quick_replies($CID);
    $dpBody = (string) $db->query("SELECT body FROM wa_quick_replies WHERE company_id = {$CID} AND shortcut = 'dp'")->fetch_column();
    waf_ok($dpBody === 'CUSTOM BODY PT', 'Template Quick Reply yang sudah diedit PT tidak tertimpa saat seed ulang');

    echo "=== 2. Setup Penumpang, Session, & Percakapan WA ===\n";
    $db->query("INSERT INTO passengers (company_id, code, name, phone_number) VALUES ({$CID}, 'P001', 'Budi Santoso', '081234567890')");
    $pax1 = (int) $db->insert_id;
    $db->query("INSERT INTO passengers (company_id, code, name, phone_number) VALUES ({$CID}, 'P002', 'Siti Aminah', '081299998888')");
    $pax2 = (int) $db->insert_id;

    $db->query("INSERT INTO wa_sessions (company_id, branch_id, session_key, label, session_type, status, is_active)
        VALUES ({$CID}, {$branchId}, 'waf_test_sess', 'CS Pusat WAF', 'cs_hq', 'connected', 1)");
    $sessId = (int) $db->insert_id;

    $db->query("INSERT INTO wa_conversations (company_id, session_id, remote_jid, is_group, phone, contact_name, passenger_id, status, tags)
        VALUES ({$CID}, {$sessId}, '6281234567890@s.whatsapp.net', 0, '6281234567890', 'Budi Santoso', {$pax1}, 'open', 'Hot Lead')");
    $conv1 = (int) $db->insert_id;

    $distRow = $db->query("SELECT id FROM districts ORDER BY id ASC LIMIT 2")->fetch_all(MYSQLI_ASSOC);
    $d1 = (int) ($distRow[0]['id'] ?? 1);
    $d2 = (int) ($distRow[1]['id'] ?? $d1);

    echo "=== 3. Deteksi Belum DP (>= 2 jam) & Konfirmasi H-1 ===\n";
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $bk1 = booking_create('travel', [
        'company_id'                 => $CID,
        'branch_id'                  => $branchId,
        'date'                       => $tomorrow,
        'time'                       => '08:00:00',
        'pickup_point_district_id'   => $d1,
        'delivery_point_district_id' => $d2,
        'pickup_address'             => 'Jl. Merdeka 1',
        'delivery_address'           => 'Jl. Sudirman 2',
        'total_price'                => 250000,
        'passenger_id'               => $pax1,
        'created_user'               => 'waf-test',
    ]);
    $bid1 = (int) $bk1['id'];
    // Mundurkan created_date menjadi 3 jam lalu agar masuk antrean unpaid_dp (>= 2 jam)
    $db->query("UPDATE travel_ticket_bookings SET created_date = DATE_SUB(NOW(), INTERVAL 3 HOUR) WHERE id = {$bid1}");

    $qUnpaid = wa_followup_get_queue($CID, ['tab' => 'unpaid_dp']);
    $qH1     = wa_followup_get_queue($CID, ['tab' => 'h1_confirm']);
    waf_ok($qUnpaid['counts']['unpaid_dp'] === 1, 'Booking belum DP >= 2 jam terdeteksi di antrean unpaid_dp');
    waf_ok($qH1['counts']['h1_confirm'] === 1, 'Booking keberangkatan besok terdeteksi di antrean h1_confirm');

    echo "=== 4. Cancel Booking -> Auto-Queue, Auto-Dismiss unpaid_dp, Auto-Tag Cancel ===\n";
    booking_change_status('travel', $bid1, $CID, 'cancelled', 'Uji batal', 'waf-test');

    $qAfterCan = wa_followup_get_queue($CID, ['tab' => 'cancelled']);
    waf_ok($qAfterCan['counts']['cancelled'] === 1, 'Booking batal otomatis masuk tab Pasca-Cancel');
    waf_ok($qAfterCan['counts']['unpaid_dp'] === 0, 'Antrean Belum DP otomatis ter-dismiss saat booking dibatalkan');
    waf_ok($qAfterCan['counts']['h1_confirm'] === 0, 'Antrean H-1 otomatis hilang saat booking dibatalkan');

    $tagsNow = (string) $db->query("SELECT tags FROM wa_conversations WHERE id = {$conv1}")->fetch_column();
    waf_ok(str_contains($tagsNow, 'Cancel') && str_contains($tagsNow, 'Hot Lead'), 'Tag Cancel otomatis ditambahkan tanpa menghapus tag lama: ' . $tagsNow);

    // Draft personal cek
    $sum1 = wa_followup_fetch_booking_summary($CID, 'travel', $bid1);
    $draftCan = wa_followup_build_draft($sum1, 'cancelled', 'WAF Test Trans');
    waf_ok(str_contains($draftCan, 'Kak Budi') && str_contains($draftCan, 'WAF Test Trans'), 'Draft personal menyapa nama depan dan menyebut nama perusahaan');

    echo "=== 5. Snooze, Reopen, & Outbound Contacted ===\n";
    $future3d = date('Y-m-d 09:00:00', strtotime('+3 days'));
    $wafId1 = wa_followup_upsert_row($CID, 'travel', $bid1, 'cancelled', 'snoozed', $future3d, 'Minta dikabari 3 hari lagi');
    waf_ok($wafId1 > 0, 'Snooze upsert mengembalikan ID follow-up valid');

    $qSnoozed = wa_followup_get_queue($CID, ['tab' => 'snoozed']);
    waf_ok($qSnoozed['counts']['cancelled'] === 0 && $qSnoozed['counts']['snoozed'] === 1, 'Item di-snooze pindah dari tab cancelled ke tab snoozed');

    wa_followup_upsert_row($CID, 'travel', $bid1, 'cancelled', 'pending', date('Y-m-d H:i:s'));
    wa_followup_on_cs_outbound($CID, $conv1, 1, $wafId1);
    $rowAfterOut = $db->query("SELECT status, contact_count FROM wa_followups WHERE id = {$wafId1}")->fetch_assoc();
    waf_ok(($rowAfterOut['status'] ?? '') === 'contacted' && (int) ($rowAfterOut['contact_count'] ?? 0) === 1, 'Setelah CS kirim pesan, status follow-up menjadi contacted & contact_count = 1');

    // Cek show_contacted filter
    $qHide = wa_followup_get_queue($CID, ['tab' => 'cancelled', 'show_contacted' => false]);
    $qShow = wa_followup_get_queue($CID, ['tab' => 'cancelled', 'show_contacted' => true]);
    waf_ok(count($qHide['items']) === 0 && count($qShow['items']) === 1, 'Filter show_contacted bekerja benar');

    echo "=== 6. Re-Booking Customer -> Auto-Recovered & Auto-Lepas Tag Cancel ===\n";
    $bk2 = booking_create('travel', [
        'company_id'                 => $CID,
        'branch_id'                  => $branchId,
        'date'                       => date('Y-m-d', strtotime('+5 days')),
        'time'                       => '10:00:00',
        'pickup_point_district_id'   => $d1,
        'delivery_point_district_id' => $d2,
        'pickup_address'             => 'Jl. Merdeka 1',
        'delivery_address'           => 'Jl. Sudirman 2',
        'total_price'                => 350000,
        'passenger_id'               => $pax1,
        'created_user'               => 'waf-test',
    ]);
    $bid2 = (int) $bk2['id'];

    $rowRec = $db->query("SELECT status, recovered_booking_type, recovered_booking_id, recovered_amount FROM wa_followups WHERE id = {$wafId1}")->fetch_assoc();
    waf_ok(($rowRec['status'] ?? '') === 'recovered' && (int) ($rowRec['recovered_booking_id'] ?? 0) === $bid2 && abs((float) ($rowRec['recovered_amount'] ?? 0) - 350000) < 0.01,
        'Booking baru penumpang yang sama otomatis menandai follow-up sebagai recovered dengan nominal Rp 350.000');

    $tagsAfterRec = (string) $db->query("SELECT tags FROM wa_conversations WHERE id = {$conv1}")->fetch_column();
    waf_ok(!str_contains($tagsAfterRec, 'Cancel') && str_contains($tagsAfterRec, 'Hot Lead'), 'Tag Cancel otomatis dilepas setelah customer re-booking: ' . $tagsAfterRec);

    echo "=== 7. Metrik Owner ===\n";
    $metrics = wa_followup_metrics($CID, date('Y-m-01'), date('Y-m-d'));
    waf_ok(
        $metrics['cancel_count'] === 1
        && $metrics['cancel_contacted'] === 1
        && $metrics['contacted_pct'] == 100.0
        && $metrics['recovered_count'] === 1
        && abs((float) $metrics['recovered_value'] - 350000) < 0.01,
        'Metrik owner (cancel=1, contacted=100%, recovered=1, omzet=350.000) akurat'
    );
} catch (Throwable $e) {
    $fails++;
    echo '  ERROR ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    $cleanup();
}

echo "\nSummary: {$passes} passed, {$fails} failed.\n";
exit($fails > 0 ? 1 : 0);
