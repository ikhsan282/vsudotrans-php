<?php
/**
 * Integration Check — Hardening Alert Cadangan, Daily Digest, Departing Unpaid, Outstanding Filter & Meta Tags.
 *
 * Usage: C:\xampp\php\php.exe tests/ops_hardening_check.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/wa_omni.php';
require_once __DIR__ . '/../includes/daily_digest_service.php';
require_once __DIR__ . '/../pages/dashboard/_ops.php';
require_once __DIR__ . '/../pages/reports/_query.php';

wa_omni_ensure_schema();
$c = db();

$passes = 0;
$fails  = 0;
function oh_ok(bool $cond, string $msg): void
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

$CID    = 994;
$CID2   = 995;
$today  = date('Y-m-d');
$tmrw   = date('Y-m-d', strtotime($today . ' +1 day'));
$day3   = date('Y-m-d', strtotime($today . ' +3 days'));

$cleanup = static function () use ($c, $CID, $CID2): void {
    $c->query("DELETE FROM booking_status_history WHERE company_id IN ({$CID}, {$CID2}) OR changed_by = 'oh-test'");
    $c->query("DELETE FROM trip_assignments WHERE company_id IN ({$CID}, {$CID2}) OR reason = 'oh-test'");
    $c->query("DELETE FROM cash_transactions WHERE company_id IN ({$CID}, {$CID2}) OR created_user = 'oh-test'");
    $c->query("DELETE FROM invoices WHERE company_id IN ({$CID}, {$CID2})");
    $c->query("DELETE FROM travel_ticket_bookings WHERE company_id IN ({$CID}, {$CID2}) OR id BETWEEN 994000 AND 994999");
    $c->query("DELETE FROM rental_car_bookings WHERE company_id IN ({$CID}, {$CID2}) OR id BETWEEN 994000 AND 994999");
    if (report_has_tour_table()) {
        $c->query("DELETE FROM tour_bookings WHERE company_id IN ({$CID}, {$CID2}) OR id BETWEEN 994000 AND 994999");
        $c->query("DELETE FROM tour_packages WHERE company_id IN ({$CID}, {$CID2}) OR id BETWEEN 994000 AND 994999");
    }
    $c->query("DELETE FROM wa_omni_settings WHERE company_id IN ({$CID}, {$CID2})");
    $c->query("DELETE FROM wa_sessions WHERE company_id IN ({$CID}, {$CID2})");
    $c->query("DELETE FROM employees WHERE company_id IN ({$CID}, {$CID2}) OR id BETWEEN 994000 AND 994999");
    $c->query("DELETE FROM passengers WHERE company_id IN ({$CID}, {$CID2}) OR id BETWEEN 994000 AND 994999");
    $c->query("DELETE FROM branches WHERE company_id IN ({$CID}, {$CID2}) OR id BETWEEN 994000 AND 994999");
    $c->query("DELETE FROM companies WHERE id IN ({$CID}, {$CID2})");
};

$cleanup();

try {
    echo "=== 1. Schema v4 & Settings Save/Mask/Validation ===\n";
    $cols = [];
    if ($r = $c->query('SHOW COLUMNS FROM wa_omni_settings')) {
        while ($row = $r->fetch_assoc()) {
            $cols[] = (string) $row['Field'];
        }
        $r->close();
    }
    foreach ([
        'telegram_bot_token',
        'telegram_chat_id',
        'alert_telegram_enabled',
        'alert_webhook_url',
        'daily_digest_enabled',
        'daily_digest_hour',
        'last_digest_sent_date',
        'last_gateway_alert_at',
        'last_auto_refresh_at',
    ] as $needCol) {
        oh_ok(in_array($needCol, $cols, true), "Kolom wa_omni_settings.{$needCol} tersedia");
    }

    $c->query("INSERT IGNORE INTO countries (id, code, name) VALUES (1, 'ID', 'Indonesia')");
    $c->query("INSERT IGNORE INTO provinces (id, country_id, code, name) VALUES (1, 1, 'BANTEN', 'Banten')");
    $c->query("INSERT IGNORE INTO cities (id, country_id, province_id, code, name) VALUES (1, 1, 1, 'TNG', 'Tangerang')");
    $c->query("INSERT IGNORE INTO districts (id, country_id, province_id, city_id, code, name) VALUES (1, 1, 1, 1, 'CBT', 'Cibodas')");

    $c->query("INSERT IGNORE INTO `groups` (id, code, name) VALUES (1, 'GRP-1', 'Default Group')");
    $c->query("INSERT INTO companies (id, group_id, code, name, is_active) VALUES ({$CID}, 1, 'OH1', 'Test Hardening 1', 1), ({$CID2}, 1, 'OH2', 'Test Hardening 2', 1)");
    $c->query("INSERT INTO branches (id, company_id, code, name) VALUES (994001, {$CID}, 'OH-BR1', 'Cabang OH1'), (994002, {$CID2}, 'OH-BR2', 'Cabang OH2')");
    $c->query("INSERT INTO passengers (id, company_id, code, name, phone_number) VALUES
        (994001, {$CID}, 'OH-PX1', 'Penumpang Satu', '6281110001'),
        (994002, {$CID2}, 'OH-PX2', 'Penumpang Dua', '6281110002')");
    $c->query("INSERT INTO employees (id, company_id, code, name, job_position, status, join_date) VALUES
        (994001, {$CID}, 'OH-DRV1', 'Sopir OH', 'Driver', 'aktif', '2026-01-01')");

    wa_omni_settings_save($CID, [
        'owner_alert_phone'        => '0812-3456-7890',
        'alert_disconnect_enabled' => 1,
        'telegram_bot_token'       => '123456:TOKEN_RAHASIA_9876',
        'telegram_chat_id'         => '-1001234567890',
        'alert_telegram_enabled'   => 1,
        'alert_webhook_url'        => 'https://example.com/hook',
        'daily_digest_enabled'     => 1,
        'daily_digest_hour'        => 99,
    ], 'oh-test');
    $cfg1 = wa_omni_settings_get($CID);
    oh_ok($cfg1['owner_alert_phone'] === '6281234567890', 'owner_alert_phone dinormalisasi ke 628...');
    oh_ok($cfg1['has_telegram_token'] === true && $cfg1['telegram_bot_token_masked'] === '••••9876', 'Token Telegram ter-masking aman');
    oh_ok($cfg1['daily_digest_hour'] === 23, 'daily_digest_hour ter-clamp 0..23');

    // Submit token kosong mempertahankan token lama
    wa_omni_settings_save($CID, [
        'owner_alert_phone'        => '0812-3456-7890',
        'alert_disconnect_enabled' => 1,
        'telegram_bot_token'       => '',
        'telegram_chat_id'         => '-1001234567890',
        'alert_telegram_enabled'   => 1,
        'alert_webhook_url'        => 'https://example.com/hook',
        'daily_digest_enabled'     => 1,
        'daily_digest_hour'        => 19,
    ], 'oh-test');
    $cfg2 = wa_omni_settings_get($CID);
    oh_ok($cfg2['telegram_bot_token'] === '123456:TOKEN_RAHASIA_9876', 'Token Telegram lama tetap terjaga saat input kosong');

    // Clear token
    wa_omni_settings_save($CID, [
        'owner_alert_phone'    => '6281234567890',
        'clear_telegram_token' => 1,
        'alert_webhook_url'    => '',
    ], 'oh-test');
    $cfg3 = wa_omni_settings_get($CID);
    oh_ok($cfg3['has_telegram_token'] === false && $cfg3['telegram_bot_token'] === '', 'clear_telegram_token membersihkan token');

    $badWebhookErr = false;
    try {
        wa_omni_settings_save($CID, ['alert_webhook_url' => 'javascript:alert(1)'], 'oh-test');
    } catch (InvalidArgumentException $e) {
        $badWebhookErr = true;
    }
    oh_ok($badWebhookErr, 'Webhook non-HTTP(S) ditolak dengan InvalidArgumentException');

    echo "=== 2. Departing Unpaid Dashboard + Outstanding Filter ===\n";
    // Travel: 994001 today unpaid 200rb, 994002 today DP 100/300 (sisa 200rb), 994003 today paid 150/150, 994004 tmrw cancelled unpaid, 994005 day+3 unpaid
    $c->query("INSERT INTO travel_ticket_bookings
        (id, company_id, branch_id, document_number, date, time, pickup_point_district_id, delivery_point_district_id, total_price, total_payment, passenger_id, created_user) VALUES
        (994001, {$CID}, 994001, 'TRV-OH-1', '{$today}', '08:00:00', 1, 1, 200000, 0,      994001, 'oh-test'),
        (994002, {$CID}, 994001, 'TRV-OH-2', '{$today}', '09:00:00', 1, 1, 300000, 100000, 994001, 'oh-test'),
        (994003, {$CID}, 994001, 'TRV-OH-3', '{$today}', '10:00:00', 1, 1, 150000, 150000, 994001, 'oh-test'),
        (994004, {$CID}, 994001, 'TRV-OH-4', '{$tmrw}',  '11:00:00', 1, 1, 250000, 0,      994001, 'oh-test'),
        (994005, {$CID}, 994001, 'TRV-OH-5', '{$day3}',  '12:00:00', 1, 1, 400000, 0,      994001, 'oh-test'),
        (994006, {$CID2}, 994002, 'TRV-OH-C2', '{$today}', '08:00:00', 1, 1, 900000, 0,    994002, 'oh-test')");
    $c->query("INSERT INTO booking_status_history (company_id, booking_type, booking_id, from_status, to_status, reason, changed_by) VALUES
        ({$CID}, 'travel', 994001, NULL, 'scheduled', 'oh', 'oh-test'),
        ({$CID}, 'travel', 994004, NULL, 'cancelled', 'oh cancel', 'oh-test')");

    // Rental tomorrow partial: total 500rb, paid 150rb (sisa 350rb), vehicle_id=0 -> unassigned
    $c->query("INSERT INTO rental_car_bookings
        (id, company_id, branch_id, document_number, date, start_date, end_date, time, pickup_point_district_id, delivery_point_district_id, total_price, total_payment, passenger_id, created_user) VALUES
        (994010, {$CID}, 994001, 'RNT-OH-1', '{$tmrw}', '{$tmrw}', '{$day3}', '07:00:00', 1, 1, 500000, 150000, 994001, 'oh-test')");

    $hasTour = report_has_tour_table();
    if ($hasTour) {
        $c->query("INSERT INTO tour_packages (id, company_id, code, name, trip_mode, transport_mode, duration_days, open_trip_price, is_active, created_user) VALUES
            (994001, {$CID}, 'OH-PKT', 'Paket Wisata Uji', 'private', 'partner_only', 1, 1000000, 1, 'oh-test')");
        $c->query("INSERT INTO tour_bookings (id, company_id, branch_id, package_id, passenger_id, document_number, date, end_date, time, pax_count, total_price, total_payment, created_user) VALUES
            (994020, {$CID}, 994001, 994001, 994001, 'TUR-OH-1', '{$tmrw}', '{$tmrw}', '06:00:00', 2, 1000000, 250000, 'oh-test')");
    }

    $_SESSION['user_id']   = 1;
    $_SESSION['role_name'] = 'Admin Perusahaan';
    $_SESSION['company_id'] = $CID;
    $_SESSION['active_company_id'] = $CID;

    $du = dash_departing_unpaid(10, true, true, $hasTour, $today);
    $expectedCnt = $hasTour ? 4 : 3;
    $expectedTot = $hasTour ? 1500000.0 : 750000.0;
    oh_ok($du['count'] === $expectedCnt, "dash_departing_unpaid count={$du['count']} (harapan {$expectedCnt})");
    oh_ok(abs($du['total'] - $expectedTot) < 0.01, "dash_departing_unpaid total={$du['total']} (harapan {$expectedTot})");
    $docsDu = array_column($du['rows'], 'document_number');
    oh_ok(!in_array('TRV-OH-3', $docsDu, true) && !in_array('TRV-OH-4', $docsDu, true) && !in_array('TRV-OH-5', $docsDu, true) && !in_array('TRV-OH-C2', $docsDu, true),
        'dash_departing_unpaid mengecualikan lunas, batal, H+3, dan company lain');

    $fOut = report_filter([
        'from'       => $today,
        'to'         => $tmrw,
        'pay_status' => 'outstanding',
        'company_id' => $CID,
    ]);
    $repOut = report_all($fOut, 50);
    $outDocs = array_column($repOut['details'], 'document_number');
    oh_ok($fOut['pay_status'] === 'outstanding' && count($outDocs) === $expectedCnt && !in_array('TRV-OH-3', $outDocs, true) && !in_array('TRV-OH-4', $outDocs, true),
        'report_filter pay_status=outstanding memfilter belum lunas (DP + belum bayar) tanpa lunas/batal');

    echo "=== 3. Daily Digest & Meta Tag ===\n";
    // Trip assignment untuk travel 994001 agar unassigned tinggal rental/travel lain tanpa vehicle+driver
    $c->query("INSERT INTO cash_transactions (company_id, date, direction, amount, category, description, source_type, created_user) VALUES
        ({$CID}, '{$today}', 'in',  250000, 'booking', 'Masuk uji', 'manual', 'oh-test'),
        ({$CID}, '{$today}', 'out', 50000,  'operasional', 'Keluar uji', 'manual', 'oh-test')");
    $c->query("INSERT INTO wa_sessions (company_id, session_key, label, session_type, phone_number, status, is_active, created_user) VALUES
        ({$CID}, 'cmp994_pusat',   'Pusat OH',  'cs_hq',     '628111000991', 'connected',    1, 'oh-test'),
        ({$CID}, 'cmp994_cabang1', 'Cabang OH', 'cs_branch', '628111000992', 'disconnected', 1, 'oh-test'),
        ({$CID}, 'cmp994_empty',   'Belum Taut','cs_branch', NULL,           'disconnected', 1, 'oh-test')");

    $dg = daily_digest_collect($CID, $today);
    oh_ok($dg['today_count'] === 3 && abs($dg['today_value'] - 650000.0) < 0.01,
        "daily_digest today={$dg['today_count']} / {$dg['today_value']}");
    oh_ok($dg['unpaid_count'] === $expectedCnt && abs($dg['unpaid_total'] - $expectedTot) < 0.01,
        'daily_digest menghitung departing unpaid secara konsisten');
    oh_ok($dg['unassigned_count'] === 4, "daily_digest unassigned={$dg['unassigned_count']} (3 travel aktif + 1 rental aktif)");
    oh_ok(abs($dg['cash_in_today'] - 250000.0) < 0.01 && abs($dg['cash_out_today'] - 50000.0) < 0.01 && abs($dg['cash_balance'] - 200000.0) < 0.01,
        'daily_digest arus kas hari ini & saldo akurat');
    oh_ok($dg['wa_total'] === 2 && $dg['wa_connected'] === 1 && $dg['wa_disconnected_labels'] === ['Cabang OH'],
        'daily_digest memantau hanya perangkat WA tertaut (abaikan yg kosong)');

    $txt = daily_digest_format_text($dg);
    oh_ok(str_contains($txt, 'RINGKASAN HARIAN VSudoTrans') && str_contains($txt, 'Test Hardening 1'),
        'daily_digest_format_text menghasilkan ringkasan terformat rapi');

    $tags = vst_brand_head_tags(['apple_web_app' => true]);
    oh_ok(str_contains($tags, 'name="mobile-web-app-capable"') && !str_contains($tags, 'name="apple-mobile-web-app-capable"'),
        'vst_brand_head_tags memakai mobile-web-app-capable modern tanpa deprecation warning');
} finally {
    $cleanup();
}

echo "\nTotal: {$passes} pass, {$fails} fail\n";
exit($fails > 0 ? 1 : 0);
