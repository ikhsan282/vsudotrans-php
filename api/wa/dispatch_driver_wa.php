<?php
/**
 * B5: 1-Klik "Kirim Info Jemputan ke Sopir" -> buka chat 1-on-1 WA sopir di Inbox dengan draft terisi (tanpa auto-send).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.reply');
require_once __DIR__ . '/../../includes/wa_omni.php';
require_once __DIR__ . '/../../includes/invoice_service.php';
require_once __DIR__ . '/../../includes/driver_wa_btn.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

wa_omni_ensure_schema();
$ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ct, 'application/json')) {
    $data = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $_POST = array_merge($_POST, is_array($data) ? $data : []);
}
verify_csrf();

$bookingType = trim((string) ($_POST['booking_type'] ?? ''));
$bookingId   = (int) ($_POST['booking_id'] ?? 0);
$reqSid      = (int) ($_POST['session_id'] ?? 0);
$uid         = (int) ($_SESSION['user_id'] ?? 0);

if (!in_array($bookingType, ['travel', 'rental', 'tour'], true) || $bookingId <= 0) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Parameter pemesanan tidak valid.']);
    exit;
}

$db = db();
$row = null;

if ($bookingType === 'travel') {
    $st = $db->prepare("SELECT b.id, b.company_id, b.document_number, b.date, NULL AS end_date, b.time,
            b.pickup_address, b.delivery_address, b.total_price, b.total_payment, b.note,
            p.name AS passenger_name, p.phone_number AS passenger_phone,
            cp1.name AS pk_city, d1.name AS pk_dist, cp2.name AS dl_city, d2.name AS dl_dist,
            v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
            c.name AS company_name,
            (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_type = 'travel' AND bp.booking_id = b.id) AS pax_count
        FROM travel_ticket_bookings b
        JOIN companies c ON c.id = b.company_id
        LEFT JOIN passengers p ON p.id = b.passenger_id
        LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
        LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
        LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
        LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
        LEFT JOIN vehicles v ON v.id = b.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
        LEFT JOIN model_units mu ON mu.id = v.model_unit_id
        WHERE b.id = ? LIMIT 1");
    $st->bind_param('i', $bookingId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
} elseif ($bookingType === 'rental') {
    $st = $db->prepare("SELECT b.id, b.company_id, b.document_number, b.start_date AS date, b.end_date, b.time,
            b.pickup_address, b.delivery_address, b.total_price, b.total_payment, b.note,
            p.name AS passenger_name, p.phone_number AS passenger_phone,
            cp1.name AS pk_city, d1.name AS pk_dist, cp2.name AS dl_city, d2.name AS dl_dist,
            v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
            c.name AS company_name,
            (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_type = 'rental' AND bp.booking_id = b.id) AS pax_count
        FROM rental_car_bookings b
        JOIN companies c ON c.id = b.company_id
        LEFT JOIN passengers p ON p.id = b.passenger_id
        LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
        LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
        LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
        LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
        LEFT JOIN vehicles v ON v.id = b.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
        LEFT JOIN model_units mu ON mu.id = v.model_unit_id
        WHERE b.id = ? LIMIT 1");
    $st->bind_param('i', $bookingId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
} else {
    $st = $db->prepare("SELECT b.id, b.company_id, b.document_number, b.date, b.end_date, b.time,
            COALESCE(NULLIF(b.meeting_point, ''), b.pickup_address, '-') AS pickup_address,
            tp.name AS package_name, COALESCE(NULLIF(tp.destination, ''), tp.name) AS delivery_address,
            b.total_price, b.total_payment, b.note, b.pax_count,
            b.guide_name, b.guide_phone,
            p.name AS passenger_name, p.phone_number AS passenger_phone,
            '' AS pk_city, '' AS pk_dist, '' AS dl_city, '' AS dl_dist,
            v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
            e.name AS emp_driver_name, e.phone_number AS emp_driver_phone,
            c.name AS company_name
        FROM tour_bookings b
        JOIN companies c ON c.id = b.company_id
        JOIN tour_packages tp ON tp.id = b.package_id
        LEFT JOIN passengers p ON p.id = b.passenger_id
        LEFT JOIN vehicles v ON v.id = b.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
        LEFT JOIN model_units mu ON mu.id = v.model_unit_id
        LEFT JOIN employees e ON e.id = b.driver_id
        WHERE b.id = ? LIMIT 1");
    $st->bind_param('i', $bookingId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
}

if (!$row) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Data pemesanan tidak ditemukan.']);
    exit;
}

$cid = (int) $row['company_id'];
try {
    assert_company_access($cid);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

// Cari sopir/guide & armada aktif terbaru
$driverName  = '';
$driverPhone = '';
$vehParts    = [];

if ($bookingType === 'tour') {
    $driverName  = trim((string) ($row['guide_name'] ?: ($row['emp_driver_name'] ?? '')));
    $driverPhone = trim((string) ($row['guide_phone'] ?: ($row['emp_driver_phone'] ?? '')));
} else {
    $stTa = $db->prepare('SELECT e.name AS drv_name, e.phone_number AS drv_phone,
            v.vehicle_number AS ta_nopol, bv.name AS ta_brand, mu.name AS ta_model
        FROM trip_assignments t
        LEFT JOIN employees e ON e.id = t.employee_id
        LEFT JOIN vehicles v ON v.id = t.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
        LEFT JOIN model_units mu ON mu.id = v.model_unit_id
        WHERE t.booking_type = ? AND t.booking_id = ? AND t.ended_at IS NULL
        ORDER BY t.id DESC LIMIT 1');
    $stTa->bind_param('si', $bookingType, $bookingId);
    $stTa->execute();
    $ta = $stTa->get_result()->fetch_assoc();
    $stTa->close();
    if ($ta) {
        $driverName  = trim((string) ($ta['drv_name'] ?? ''));
        $driverPhone = trim((string) ($ta['drv_phone'] ?? ''));
        if (!empty($ta['ta_nopol'])) {
            $vehParts = array_filter([$ta['ta_nopol'], trim(($ta['ta_brand'] ?? '') . ' ' . ($ta['ta_model'] ?? ''))]);
        }
    }
}

if (!$vehParts && !empty($row['vehicle_number'])) {
    $vehParts = array_filter([$row['vehicle_number'], trim(($row['brand_name'] ?? '') . ' ' . ($row['model_name'] ?? ''))]);
}

$driverPhone62 = normalize_phone_62($driverPhone) ?? (string) preg_replace('/\D+/', '', $driverPhone);
if ($driverPhone62 === '' || strlen($driverPhone62) < 9) {
    http_response_code(422);
    echo json_encode([
        'ok'    => false,
        'error' => $driverName !== ''
            ? "Nomor WhatsApp sopir/guide ({$driverName}) belum diisi atau tidak valid."
            : 'Sopir / Tour Guide belum ditugaskan pada pemesanan ini.',
    ]);
    exit;
}

// Ambil status invoice & nominal dibayar terbaru
$invRow = invoice_by_booking($bookingType, $bookingId, $cid);
$totalPrice = $invRow ? max(0.0, (float) $invRow['total']) : max(0.0, (float) ($row['total_price'] ?? 0));
$paidAmount = $invRow ? invoice_paid_total((int) $invRow['id']) : max(0.0, (float) ($row['total_payment'] ?? 0));
$payStatus  = $invRow ? invoice_pay_status(array_merge($invRow, ['paid_total' => $paidAmount])) : ($paidAmount >= $totalPrice && $totalPrice > 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid'));

$fmtAddr = static function (string $addr, string $dist, string $city): string {
    $parts = [];
    if (trim($addr) !== '') $parts[] = trim($addr);
    $area = implode(', ', array_filter([trim($dist), trim($city)]));
    if ($area !== '' && ($addr === '' || !str_contains(strtolower($addr), strtolower(trim($dist ?: $city))))) {
        $parts[] = $area;
    }
    return implode(' · ', $parts) ?: '-';
};

$pickupFull   = $bookingType === 'tour'
    ? trim((string) ($row['pickup_address'] ?? '-'))
    : $fmtAddr((string) ($row['pickup_address'] ?? ''), (string) ($row['pk_dist'] ?? ''), (string) ($row['pk_city'] ?? ''));
$deliveryFull = $bookingType === 'tour'
    ? trim((string) ($row['delivery_address'] ?? '-'))
    : $fmtAddr((string) ($row['delivery_address'] ?? ''), (string) ($row['dl_dist'] ?? ''), (string) ($row['dl_city'] ?? ''));

$draft = wa_build_driver_dispatch_draft([
    'booking_type'    => $bookingType,
    'document_number' => $row['document_number'] ?? '',
    'company_name'    => $row['company_name'] ?? '',
    'driver_name'     => $driverName,
    'date'            => $row['date'] ?? '',
    'end_date'        => $row['end_date'] ?? '',
    'time'            => $row['time'] ?? '',
    'passenger_name'  => $row['passenger_name'] ?? '',
    'passenger_phone' => $row['passenger_phone'] ?? '',
    'pax_count'       => max(1, (int) ($row['pax_count'] ?? 1)),
    'package_name'    => $row['package_name'] ?? '',
    'pickup_full'     => $pickupFull,
    'delivery_full'   => $deliveryFull,
    'vehicle_label'   => implode(' · ', $vehParts),
    'total_price'     => $totalPrice,
    'paid_amount'     => $paidAmount,
    'pay_status'      => $payStatus,
    'note'            => $row['note'] ?? '',
]);

// Pilih perangkat WA pengirim yang writable untuk user di perusahaan ini
$sessions = wa_omni_user_sessions($uid, $cid, true);
$writable = array_values(array_filter($sessions, static fn ($s) => (int) ($s['access_can_reply'] ?? 0) === 1));
if (!$writable) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Akun Anda belum memiliki akses balas pada perangkat WhatsApp aktif perusahaan ini.']);
    exit;
}

$chosen = null;
if ($reqSid > 0) {
    foreach ($writable as $ws) {
        if ((int) $ws['id'] === $reqSid) {
            $chosen = $ws;
            break;
        }
    }
}
if ($chosen === null) {
    usort($writable, static function ($a, $b) {
        $aConn = (($a['status'] ?? '') === 'connected') ? 0 : 1;
        $bConn = (($b['status'] ?? '') === 'connected') ? 0 : 1;
        if ($aConn !== $bConn) return $aConn <=> $bConn;
        $aCs = (($a['session_type'] ?? '') !== 'bot_hermes') ? 0 : 1;
        $bCs = (($b['session_type'] ?? '') !== 'bot_hermes') ? 0 : 1;
        return $aCs <=> $bCs ?: ((int) $a['id'] <=> (int) $b['id']);
    });
    $chosen = $writable[0];
}

$chosenSid = (int) $chosen['id'];
try {
    wa_omni_assert_session_access($chosenSid, true);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$scRes = wa_omni_start_chat($chosenSid, $driverPhone62, $uid, $driverName, '');
if (empty($scRes['ok']) || empty($scRes['conv_id'])) {
    http_response_code(422);
    echo json_encode([
        'ok'    => false,
        'error' => (string) ($scRes['error'] ?? 'Gagal membuka ruang chat WA sopir.'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

echo json_encode([
    'ok'            => true,
    'conv_id'       => (int) $scRes['conv_id'],
    'driver_name'   => $driverName,
    'driver_phone'  => $driverPhone62,
    'session_label' => (string) ($chosen['label'] ?? ''),
    'draft'         => $draft,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
