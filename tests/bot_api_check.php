<?php
/**
 * Self-test Tahap 2: Hermes WhatsApp Chatbot API (`/api/bot/*`)
 * Menguji:
 * 1. Autentikasi Simple Secret & HMAC-SHA256 + normalisasi nomor WA (`bot_normalize_phone`).
 * 2. Resolusi perusahaan multi-tenant (`MTM`, `LIZ`) & resolusi aktor (`bot_resolve_actor`).
 * 3. Eksekusi langsung seluruh endpoint `/api/bot/*.php` melalui sub-proses PHP CLI:
 *    - `me.php`
 *    - `routes.php`
 *    - `booking_create.php` (auto-order dari chat WA + auto-create passenger + dynamic QRIS)
 *    - `bookings.php` (cek booking aktif & riwayat berdasarkan nomor WA + isolasi nomor WA lain)
 *    - `qris_create.php` (reuse QRIS aktif & proteksi kepemilikan nomor WA)
 *    - `qris_status.php`
 *    - `staff_summary.php` (proteksi khusus staff/admin)
 *    - `outbox.php` (pull & acknowledge notifikasi WA)
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/bot_auth.php';
require_once __DIR__ . '/../includes/payment_gateway.php';
require_once __DIR__ . '/../includes/tour_service.php';

$pass = 0;
$fail = 0;
function check_bot(bool $cond, string $label, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

/** Jalankan endpoint `/api/bot/<file>` di subproses PHP dengan query & JSON body. */
function call_bot_endpoint(string $file, string $method, array $query = [], ?array $jsonBody = null, array $headers = []): array
{
    $php = PHP_BINARY;
    $target = realpath(__DIR__ . '/../api/bot/' . $file);
    $runner = sys_get_temp_dir() . '/vsudo_bot_runner_' . getmypid() . '.php';
    $bodyStr = $jsonBody !== null ? json_encode($jsonBody) : '';

    $code = '<?php ' . "\n"
          . '$_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . ';' . "\n"
          . '$_SERVER["REMOTE_ADDR"] = "127.0.0.1";' . "\n"
          . '$_GET = ' . var_export($query, true) . ';' . "\n"
          . '$GLOBALS["BOT_RAW_BODY"] = ' . var_export($bodyStr, true) . ';' . "\n";
    foreach ($headers as $k => $v) {
        $code .= '$_SERVER[' . var_export($k, true) . '] = ' . var_export($v, true) . ';' . "\n";
    }
    $code .= 'require ' . var_export($target, true) . ';';
    file_put_contents($runner, $code);

    $cmd = '"' . $php . '" "' . $runner . '" 2>&1';
    $out = (string) shell_exec($cmd);
    @unlink($runner);

    // Strip any PHP warning before JSON if present
    $pos = strpos($out, '{"ok":');
    $jsonPart = $pos !== false ? substr($out, $pos) : $out;
    $decoded = json_decode($jsonPart, true);
    return is_array($decoded) ? $decoded : ['ok' => false, 'raw' => $out];
}

echo "=== Test Tahap 2: Hermes WhatsApp Chatbot API ===\n";

// 1. Phone normalization & HMAC
check_bot(bot_normalize_phone('0812-3456-7890') === '6281234567890', 'bot_normalize_phone converts 0812-3456-7890 to 6281234567890');
check_bot(bot_normalize_phone('6281234567890@s.whatsapp.net') === '6281234567890', 'bot_normalize_phone strips WhatsApp JID suffix');

$db = db();
$secret = (string) ($db->query("SELECT bot_secret FROM companies WHERE code = 'MTM' LIMIT 1")->fetch_column() ?: '');
$lizKey = (string) ($db->query("SELECT bot_secret FROM companies WHERE code = 'LIZ' LIMIT 1")->fetch_column() ?: '');
$adminPhone = (string) ($db->query("SELECT phone_number FROM users WHERE company_id = 1 AND is_active = 1 AND phone_number <> '' ORDER BY role_id ASC, id ASC LIMIT 1")->fetch_column() ?: '');
if ($adminPhone === '') {
    $adminPhone = '6281200000001'; // fallback Super Admin
}
$testPhone = '6281377778888';
$otherPhone = '6281399990000';
$maxLogIdBefore = (int) ($db->query("SELECT COALESCE(MAX(id), 0) FROM bot_request_logs")->fetch_column() ?: 0);

// Simpan konfigurasi payment_channels company 1 sebelum dimodifikasi test, agar selalu pulih setelah selesai
$origCh1 = $db->query("SELECT merchant_id, api_key, is_active FROM payment_channels WHERE company_id = 1 AND provider = 'gopay' LIMIT 1")->fetch_assoc() ?: null;

// Setup active QRIS GoPay channel & route for Company 1 (MTM)
gateway_ensure_company_channels(1);
$sampleStatic = qris_build_tlv([
    ['00', '01'],
    ['01', '11'],
    ['26', '0014ID.CO.GOPAY.WWW0118936009143123456789'],
    ['52', '4121'],
    ['53', '360'],
    ['58', 'ID'],
    ['59', 'MAURA TRANS MANDIRI'],
    ['60', 'TANGERANG'],
]);
$stCh = $db->prepare("UPDATE payment_channels SET merchant_id = ?, api_key = '[\"Authorization: Bearer test\"]', is_active = 1 WHERE company_id = 1 AND provider = 'gopay'");
$stCh->bind_param('s', $sampleStatic);
$stCh->execute();
$stCh->close();

$bkId = 0;
$invId = 0;
$partialBkId = 0;
$partialInvId = 0;
$tourBkId = 0;
$tourInvId = 0;
$tourOrderId = '';
$orderId = '';
$eventId = '';
$tempCatId = 0;
$tempRuteId = 0;

try {

// Gunakan rute & kategori Travel eksisting Perusahaan 1; hanya buat baris uji sementara bila kosong
$rute1Row = $db->query(
    "SELECT r.id, r.price
       FROM rutes r
       LEFT JOIN category_vehicles cv ON cv.id = r.category_vehicle_id
      WHERE r.company_id = 1 AND r.is_active = 1
      ORDER BY (CASE WHEN COALESCE(cv.pricing_unit, 'per_seat') = 'per_seat' THEN 0 ELSE 1 END), r.id ASC
      LIMIT 1"
)->fetch_assoc();
if (!$rute1Row) {
    $catTmpRow = $db->query("SELECT id FROM category_vehicles WHERE company_id = 1 AND service_type = 'travel' AND is_active = 1 ORDER BY id ASC LIMIT 1")->fetch_assoc();
    if ($catTmpRow) {
        $useCatId = (int) $catTmpRow['id'];
    } else {
        $db->query("INSERT INTO category_vehicles (company_id, code, name, service_type, pricing_unit, is_active, created_user) VALUES (1, 'BOT-TMP', 'Travel Test Bot', 'travel', 'per_seat', 1, 'bot_api_check')");
        $tempCatId = (int) $db->insert_id;
        $useCatId  = $tempCatId;
    }
    $cityRows = $db->query("SELECT id FROM cities ORDER BY id ASC LIMIT 2")->fetch_all(MYSQLI_ASSOC);
    if (count($cityRows) < 2) {
        $db->query("INSERT IGNORE INTO countries (id, code, name) VALUES (1, 'ID', 'Indonesia')");
        $db->query("INSERT IGNORE INTO provinces (id, country_id, code, name) VALUES (1, 1, 'BT', 'Banten')");
        $db->query("INSERT IGNORE INTO cities (id, country_id, province_id, code, name) VALUES (1, 1, 1, 'TNG', 'Tangerang'), (2, 1, 1, 'BDG', 'Bandung')");
        $db->query("INSERT IGNORE INTO districts (id, country_id, province_id, city_id, code, name) VALUES (1, 1, 1, 1, 'CPT', 'Cipondoh'), (2, 1, 1, 2, 'DGO', 'Dago')");
        $cityRows = [['id' => 1], ['id' => 2]];
    }
    $c1Id = (int) $cityRows[0]['id'];
    $c2Id = (int) $cityRows[1]['id'];
    $stTmpR = $db->prepare("INSERT INTO rutes (company_id, code, name, pickup_point_city_id, delivery_point_city_id, category_vehicle_id, min_price, price, max_price, start_capacity_seat, end_capacity_seat, is_active, created_user) VALUES (1, 'BOT-RT', 'Rute Test Bot', ?, ?, ?, 150000, 175000, 200000, 1, 10, 1, 'bot_api_check')");
    $stTmpR->bind_param('iii', $c1Id, $c2Id, $useCatId);
    $stTmpR->execute();
    $tempRuteId = (int) $db->insert_id;
    $stTmpR->close();
    $rute1Row = ['id' => $tempRuteId, 'price' => 175000];
}
$testRuteId     = (int) $rute1Row['id'];
$rute1UnitPrice = (int) round((float) ($rute1Row['price'] ?? 175000));

// 2. Test GET /api/bot/me.php
$expectedPmCodes = array_column(bot_payment_methods(1), 'code');
$meRes = call_bot_endpoint('me.php', 'GET', ['secret' => $secret, 'phone' => $testPhone, 'company' => 'MTM']);
$mePmCodes = array_column($meRes['data']['payment_methods'] ?? [], 'code');
check_bot(($meRes['ok'] ?? false) === true && ($meRes['data']['company']['code'] ?? '') === 'MTM', 'GET /api/bot/me.php returns MTM profile', json_encode($meRes));
check_bot(
    isset($meRes['data']['company']['dynamic_qris_enabled'])
    && count($mePmCodes) >= 1
    && $mePmCodes === $expectedPmCodes
    && (in_array('CASH', $mePmCodes, true) || in_array('QRIS-AUTO', $mePmCodes, true)),
    'GET /api/bot/me.php exposes dynamic_qris_enabled & active payment_methods',
    json_encode($mePmCodes)
);

// 3. Test GET /api/bot/routes.php (+ simulasi harga ?quote=1)
$rtRes = call_bot_endpoint('routes.php', 'GET', ['secret' => $secret, 'phone' => $testPhone, 'company' => 'MTM', 'quote' => 1, 'rute_id' => $testRuteId, 'seats' => 2]);
$rtPmCodes = array_column($rtRes['data']['payment_methods'] ?? [], 'code');
check_bot(($rtRes['ok'] ?? false) === true && count($rtRes['data']['routes'] ?? []) >= 1, 'GET /api/bot/routes.php returns active routes for MTM');
check_bot(
    isset($rtRes['data']['dynamic_qris_available']) && count($rtPmCodes) >= 1 && $rtPmCodes === $expectedPmCodes,
    'GET /api/bot/routes.php exposes dynamic_qris_available & active payment_methods',
    json_encode($rtPmCodes)
);
check_bot(($rtRes['data']['quote']['rute_id'] ?? 0) === $testRuteId && ($rtRes['data']['quote']['total']['raw'] ?? 0) >= ($rute1UnitPrice * 2), 'GET /api/bot/routes.php?quote=1 returns exact travel price quote');

// 4. Test POST /api/bot/booking_create.php (Auto-Order + Auto Dynamic QRIS)
$bkRes = call_bot_endpoint('booking_create.php', 'POST', [
    'secret'  => $secret,
    'phone'   => $testPhone,
    'company' => 'MTM',
], [
    'booking_type'     => 'travel',
    'passenger_name'   => 'Ikhsan Test Bot',
    'rute_id'          => $testRuteId,
    'date'             => date('Y-m-d', strtotime('+1 day')),
    'time'             => '09:00',
    'seats'            => 2,
    'pickup_address'   => 'Jl. Jemput Bot No. 1',
    'delivery_address' => 'Jl. Antar Bot No. 2',
    'create_qris'      => true,
]);
check_bot(($bkRes['ok'] ?? false) === true && !empty($bkRes['data']['document_number']), 'POST /api/bot/booking_create.php creates travel booking from WA chat');
$docNo   = (string) ($bkRes['data']['document_number'] ?? '');
$invId   = (int) ($bkRes['data']['invoice_id'] ?? 0);
$bkId    = (int) ($bkRes['data']['booking_id'] ?? 0);
$orderId = (string) ($bkRes['data']['qris']['order_id'] ?? '');
$expectedTotal = ($rute1UnitPrice * 2) + (int) ($bkRes['data']['radius_extra']['raw'] ?? 0);
check_bot(($bkRes['data']['total']['raw'] ?? 0) === $expectedTotal, "Booking total for 2 seats @ {$rute1UnitPrice} + radius matches {$expectedTotal}");
check_bot($orderId !== '' && ($bkRes['data']['qris']['total']['raw'] ?? 0) > $expectedTotal, 'Booking auto-generates Dynamic QRIS with unique code');
check_bot(!empty($bkRes['data']['payment_methods']) && !empty($bkRes['data']['pay_web_url']), 'POST /api/bot/booking_create.php includes payment_methods & pay_web_url');

// 5. Test GET /api/bot/bookings.php (history & active bookings by phone)
$listRes = call_bot_endpoint('bookings.php', 'GET', ['secret' => $secret, 'phone' => $testPhone, 'company' => 'MTM']);
check_bot(($listRes['ok'] ?? false) === true && ($listRes['data']['active_count'] ?? 0) >= 1, 'GET /api/bot/bookings.php lists caller active booking & pending QRIS');

// Verify phone isolation: another WA number cannot see $testPhone's bookings
$otherList = call_bot_endpoint('bookings.php', 'GET', ['secret' => $secret, 'phone' => $otherPhone, 'company' => 'MTM']);
check_bot(($otherList['ok'] ?? false) === true && ($otherList['data']['active_count'] ?? -1) === 0, 'GET /api/bot/bookings.php isolates bookings strictly by caller WA number');

// 6. Test POST /api/bot/qris_create.php (reuses active QRIS & blocks other phone)
$qReuse = call_bot_endpoint('qris_create.php', 'POST', [
    'secret'  => $secret,
    'phone'   => $testPhone,
    'company' => 'MTM',
], ['document_number' => $docNo]);
check_bot(($qReuse['ok'] ?? false) === true && ($qReuse['data']['reused'] ?? false) === true && ($qReuse['data']['order_id'] ?? '') === $orderId, 'POST /api/bot/qris_create.php reuses existing unexpired QRIS order');

$qForbidden = call_bot_endpoint('qris_create.php', 'POST', [
    'secret'  => $secret,
    'phone'   => $otherPhone,
    'company' => 'MTM',
], ['document_number' => $docNo]);
check_bot(($qForbidden['ok'] ?? true) === false && ($qForbidden['error']['code'] ?? '') === 'FORBIDDEN_INVOICE', 'POST /api/bot/qris_create.php rejects non-owner WA phone');

// 7. Simulate payment finalized & check GET /api/bot/qris_status.php + GET /api/bot/outbox.php
gateway_finalize($orderId);
$qStat = call_bot_endpoint('qris_status.php', 'GET', [
    'secret'          => $secret,
    'phone'           => $testPhone,
    'company'         => 'MTM',
    'document_number' => $docNo,
]);
check_bot(($qStat['ok'] ?? false) === true && ($qStat['data']['status'] ?? '') === 'PAID' && ($qStat['data']['payment_status'] ?? '') === 'paid' && ($qStat['data']['booking_status'] ?? '') === 'draft', 'GET /api/bot/qris_status.php returns PAID & keeps draft booking status');

// 8. Test GET & POST /api/bot/outbox.php
$outGet = call_bot_endpoint('outbox.php', 'GET', ['secret' => $secret, 'phone' => $adminPhone, 'company' => 'MTM']);
$eventId = 'pay-' . $orderId;
$foundEvent = false;
foreach ($outGet['data']['items'] ?? [] as $it) {
    if (($it['event_id'] ?? '') === $eventId) {
        $foundEvent = true;
        break;
    }
}
check_bot($foundEvent === true, 'GET /api/bot/outbox.php returns queued payment.verified WA notification');

$outAck = call_bot_endpoint('outbox.php', 'POST', ['secret' => $secret, 'phone' => $adminPhone, 'company' => 'MTM'], [
    'event_id' => $eventId,
    'status'   => 'sent',
]);
check_bot(($outAck['ok'] ?? false) === true && ($outAck['data']['status'] ?? '') === 'sent', 'POST /api/bot/outbox.php marks WA notification as sent');

// 9. Test GET /api/bot/staff_summary.php (rejected for customer, allowed for staff + partial invoice & kas/bank check)
$staffDeny = call_bot_endpoint('staff_summary.php', 'GET', ['secret' => $secret, 'phone' => $testPhone, 'company' => 'MTM']);
check_bot(($staffDeny['ok'] ?? true) === false && ($staffDeny['error']['code'] ?? '') === 'STAFF_ONLY', 'GET /api/bot/staff_summary.php blocks non-staff phone');

$staffBefore = call_bot_endpoint('staff_summary.php', 'GET', ['secret' => $secret, 'phone' => $adminPhone, 'company' => 'MTM']);
check_bot(($staffBefore['ok'] ?? false) === true && isset($staffBefore['data']['today_bookings_amount']), 'GET /api/bot/staff_summary.php succeeds for staff phone');
check_bot(isset($staffBefore['data']['cash_book_balance']) && isset($staffBefore['data']['today_cash_flow']) && !array_key_exists('cash_accounts', $staffBefore['data']), 'staff_summary exposes cash_book_balance & today_cash_flow without per-account cash_accounts');

// Buat booking sementara dengan DP (status invoice = 'partial') & pastikan ikut dihitung sebagai unpaid invoice di staff_summary
$beforeUnpaidCnt = (int) ($staffBefore['data']['unpaid_invoices_count'] ?? 0);
$beforeUnpaidAmt = (int) ($staffBefore['data']['unpaid_invoices_amount']['raw'] ?? 0);
$pBkRes = call_bot_endpoint('booking_create.php', 'POST', [
    'secret'  => $secret,
    'phone'   => $testPhone,
    'company' => 'MTM',
], [
    'booking_type'     => 'travel',
    'passenger_name'   => 'Partial Invoice Bot Test',
    'rute_id'          => $testRuteId,
    'date'             => date('Y-m-d'),
    'time'             => '10:00',
    'seats'            => 1,
    'total_price'      => 300000,
    'create_qris'      => false,
]);
$partialBkId  = (int) ($pBkRes['data']['booking_id'] ?? 0);
$partialInvId = (int) ($pBkRes['data']['invoice_id'] ?? 0);
if ($partialInvId > 0) {
    invoice_add_payment($partialInvId, 1, 100000.0, null, 'DP | Transfer Bank', 'hermes-test');
    $db->query("UPDATE invoices SET status = 'partial' WHERE id = {$partialInvId}");
}
$staffAfter = call_bot_endpoint('staff_summary.php', 'GET', ['secret' => $secret, 'phone' => $adminPhone, 'company' => 'MTM']);
check_bot(
    ($staffAfter['data']['unpaid_invoices_count'] ?? 0) === ($beforeUnpaidCnt + 1)
    && ($staffAfter['data']['unpaid_invoices_amount']['raw'] ?? 0) === ($beforeUnpaidAmt + 200000),
    'staff_summary includes partial-status invoices in unpaid_invoices_count & remaining amount'
);

// 10. Test 1-Bot-Per-Company Dedicated Secret Key (auto-lock company & block cross-company)
$mtmAuto = call_bot_endpoint('me.php', 'GET', ['secret' => $secret, 'phone' => $testPhone]);
check_bot(
    ($mtmAuto['ok'] ?? false) === true && ($mtmAuto['data']['company']['code'] ?? '') === 'MTM',
    'Dedicated MTM bot_secret auto-resolves to MTM without passing ?company=',
    json_encode($mtmAuto)
);

if ($lizKey !== '') {
    $lizAuto = call_bot_endpoint('me.php', 'GET', ['secret' => $lizKey, 'phone' => $testPhone]);
    check_bot(
        ($lizAuto['ok'] ?? false) === true && ($lizAuto['data']['company']['code'] ?? '') === 'LIZ',
        'Dedicated LIZ bot_secret auto-resolves to LIZ without passing ?company=',
        json_encode($lizAuto)
    );
}

$crossMismatch = call_bot_endpoint('me.php', 'GET', ['secret' => $secret, 'phone' => $testPhone, 'company' => 'LIZ']);
check_bot(
    ($crossMismatch['ok'] ?? true) === false && ($crossMismatch['error']['code'] ?? '') === 'FORBIDDEN_COMPANY_MISMATCH',
    'Dedicated MTM bot_secret rejects ?company=LIZ with 403 FORBIDDEN_COMPANY_MISMATCH',
    json_encode($crossMismatch)
);

// 11. Test Paket Wisata (Tour): tours.php, booking_create (tour), bookings.php, staff_summary, staff_rekap
$pariPkgId    = (int) ($db->query("SELECT id FROM tour_packages WHERE company_id = 1 AND code = 'PARI-2H1M-PRV' AND is_active = 1 LIMIT 1")->fetch_column() ?: 0);
$pariLoaded   = $pariPkgId > 0 ? tour_package_load($pariPkgId, 1) : null;
$pariExpected = $pariLoaded ? (int) round((float) tour_calculate_quote($pariLoaded['package'], $pariLoaded['items'], $pariLoaded['tiers'], 4)['total_price']) : 0;

$toursRes = call_bot_endpoint('tours.php', 'GET', [
    'secret'           => $secret,
    'phone'            => $testPhone,
    'quote'            => 1,
    'package_code'     => 'PARI-2H1M-PRV',
    'pax'              => 4,
    'include_brochure' => 1,
]);
$toursPkgs  = $toursRes['data']['packages'] ?? [];
$toursQuote = $toursRes['data']['quote'] ?? [];
$hasPari    = in_array('PARI-2H1M-PRV', array_column($toursPkgs, 'code'), true);
$firstPkgItem = $toursPkgs[0]['items'][0] ?? [];
check_bot(
    ($toursRes['ok'] ?? false) === true && $hasPari && !array_key_exists('cost_price', $firstPkgItem),
    'GET /api/bot/tours.php returns PARI-2H1M-PRV without exposing internal cost_price',
    json_encode($toursRes['error'] ?? null)
);
check_bot(
    $pariExpected > 0
    && ($toursQuote['package_code'] ?? '') === 'PARI-2H1M-PRV'
    && (int) ($toursQuote['total']['raw'] ?? 0) === $pariExpected
    && !array_key_exists('total_cost_hpp', $toursQuote)
    && !array_key_exists('estimated_profit', $toursQuote),
    "GET /api/bot/tours.php?quote=1 returns public quote Rp {$pariExpected} without HPP/profit",
    json_encode($toursQuote)
);

$tourCreateRes = call_bot_endpoint('booking_create.php', 'POST', [
    'secret' => $secret,
    'phone'  => $testPhone,
], [
    'booking_type'   => 'tour',
    'passenger_name' => 'Ikhsan Tour Bot Test',
    'package_code'   => 'PARI-2H1M-PRV',
    'pax_count'      => 4,
    'date'           => date('Y-m-d'),
    'create_qris'    => true,
]);
$tourBkId    = (int) ($tourCreateRes['data']['booking_id'] ?? 0);
$tourInvId   = (int) ($tourCreateRes['data']['invoice_id'] ?? 0);
$tourDocNo   = (string) ($tourCreateRes['data']['document_number'] ?? '');
$tourOrderId = (string) ($tourCreateRes['data']['qris']['order_id'] ?? '');
check_bot(
    ($tourCreateRes['ok'] ?? false) === true
    && ($tourCreateRes['data']['booking_type'] ?? '') === 'tour'
    && $tourBkId > 0
    && $tourInvId > 0
    && $tourDocNo !== ''
    && (int) ($tourCreateRes['data']['total']['raw'] ?? 0) === $pariExpected
    && $tourOrderId !== '',
    'POST /api/bot/booking_create.php creates tour booking + invoice + Dynamic QRIS',
    json_encode($tourCreateRes)
);

$tourListRes = call_bot_endpoint('bookings.php', 'GET', ['secret' => $secret, 'phone' => $testPhone]);
$foundTourInBookings = false;
foreach ($tourListRes['data']['active'] ?? [] as $ab) {
    if (($ab['booking_type'] ?? '') === 'tour' && ($ab['document_number'] ?? '') === $tourDocNo && ($ab['package_code'] ?? '') === 'PARI-2H1M-PRV') {
        $foundTourInBookings = true;
        break;
    }
}
check_bot($foundTourInBookings, 'GET /api/bot/bookings.php includes created tour booking with package_code');

$staffTourSum = call_bot_endpoint('staff_summary.php', 'GET', ['secret' => $secret, 'phone' => $adminPhone]);
check_bot(
    ($staffTourSum['ok'] ?? false) === true && (int) ($staffTourSum['data']['today_tour_bookings'] ?? 0) >= 1,
    'GET /api/bot/staff_summary.php counts today_tour_bookings >= 1',
    json_encode($staffTourSum)
);

$staffTourRekap = call_bot_endpoint('staff_rekap.php', 'GET', [
    'secret'       => $secret,
    'phone'        => $adminPhone,
    'booking_type' => 'tour',
    'date'         => date('Y-m-d'),
]);
$rekapDocs = array_column($staffTourRekap['data']['items'] ?? [], 'document_number');
check_bot(
    ($staffTourRekap['ok'] ?? false) === true
    && in_array($tourDocNo, $rekapDocs, true)
    && str_contains((string) ($staffTourRekap['data']['wa_text'] ?? ''), '[WISATA]'),
    'GET /api/bot/staff_rekap.php?booking_type=tour returns tour booking & [WISATA] wa_text',
    json_encode($staffTourRekap['error'] ?? null)
);
} finally {
    // Cleanup test rows & restore live GoPay channel configuration
    if ($eventId !== '') {
        $evEsc = $db->real_escape_string($eventId);
        $db->query("DELETE FROM wa_outbox WHERE event_id = '{$evEsc}'");
    }
    foreach (array_filter([$orderId, $tourOrderId]) as $delOrd) {
        $ordEsc = $db->real_escape_string($delOrd);
        $db->query("DELETE FROM payment_gateway_orders WHERE order_id = '{$ordEsc}'");
    }
    foreach (array_filter([$bkId, $partialBkId]) as $delBkId) {
        $db->query("DELETE ct FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type = 'booking_payment' AND ct.source_id = bcl.id WHERE bcl.booking_type = 'travel' AND bcl.booking_id = {$delBkId}");
        $db->query("DELETE FROM booking_cost_lines WHERE booking_type = 'travel' AND booking_id = {$delBkId}");
        $db->query("DELETE FROM booking_status_history WHERE booking_type = 'travel' AND booking_id = {$delBkId}");
        $db->query("DELETE FROM booking_passengers WHERE booking_type = 'travel' AND booking_id = {$delBkId}");
    }
    if ($tourBkId > 0) {
        $db->query("DELETE ct FROM cash_transactions ct JOIN booking_cost_lines bcl ON ct.source_type = 'booking_payment' AND ct.source_id = bcl.id WHERE bcl.booking_type = 'tour' AND bcl.booking_id = {$tourBkId}");
        $db->query("DELETE FROM booking_cost_lines WHERE booking_type = 'tour' AND booking_id = {$tourBkId}");
        $db->query("DELETE FROM booking_status_history WHERE booking_type = 'tour' AND booking_id = {$tourBkId}");
        $db->query("DELETE FROM booking_passengers WHERE booking_type = 'tour' AND booking_id = {$tourBkId}");
        $db->query("DELETE FROM tour_booking_items WHERE booking_id = {$tourBkId}");
        $db->query("DELETE FROM tour_booking_participants WHERE booking_id = {$tourBkId}");
    }
    foreach (array_filter([$invId, $partialInvId, $tourInvId]) as $delInvId) {
        $db->query("DELETE FROM invoices WHERE id = {$delInvId}");
    }
    foreach (array_filter([$bkId, $partialBkId]) as $delBkId) {
        $db->query("DELETE FROM travel_ticket_bookings WHERE id = {$delBkId}");
    }
    if ($tourBkId > 0) {
        $db->query("DELETE FROM tour_bookings WHERE id = {$tourBkId}");
    }
    $db->query("DELETE FROM passengers WHERE phone_number IN ('6281377778888', '081377778888')");
    $db->query("DELETE FROM bot_request_logs WHERE id > {$maxLogIdBefore}");
    if ($tempRuteId > 0) {
        $db->query("DELETE FROM rutes WHERE id = {$tempRuteId}");
    }
    if ($tempCatId > 0) {
        $db->query("DELETE FROM category_vehicles WHERE id = {$tempCatId}");
    }
    if ($origCh1 !== null) {
        $stRestore = $db->prepare("UPDATE payment_channels SET merchant_id = ?, api_key = ?, is_active = ? WHERE company_id = 1 AND provider = 'gopay'");
        $origAct = (int) $origCh1['is_active'];
        $stRestore->bind_param('ssi', $origCh1['merchant_id'], $origCh1['api_key'], $origAct);
        $stRestore->execute();
        $stRestore->close();
    }
}

echo "\nSummary: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
