<?php
/**
 * Endpoint JSON Kalkulator Harga Jual & HPP Mitra Paket Wisata (Real-time Booking Form).
 */
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../../../includes/tour_service.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$cid = active_company_id();
if ($cid === null) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Pilih perusahaan aktif terlebih dahulu.']);
    exit;
}

$raw = (string) file_get_contents('php://input');
$in  = json_decode($raw, true);
if (!is_array($in)) {
    $in = $_REQUEST;
}

$pkgId   = (int) ($in['package_id'] ?? 0);
$schedId = (int) ($in['schedule_id'] ?? 0);
$pax     = max(1, (int) ($in['pax_count'] ?? 1));
$disc    = max(0.0, (float) ($in['discount_amount'] ?? 0));

$loaded = $pkgId > 0 ? tour_package_load($pkgId, $cid) : null;
if (!$loaded) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Paket wisata tidak ditemukan.']);
    exit;
}

$schedOverride = null;
$schedInfo     = null;
if ($schedId > 0) {
    $st = db()->prepare('SELECT ts.*, ge.name AS emp_guide_name, ge.phone_number AS emp_guide_phone
        FROM tour_schedules ts
        LEFT JOIN employees ge ON ge.id = ts.guide_employee_id
        WHERE ts.id = ? AND ts.company_id = ? AND ts.package_id = ? LIMIT 1');
    $st->bind_param('iii', $schedId, $cid, $pkgId);
    $st->execute();
    $sch = $st->get_result()->fetch_assoc();
    $st->close();
    if ($sch) {
        if ($sch['price_per_pax_override'] !== null && (float) $sch['price_per_pax_override'] > 0) {
            $schedOverride = (float) $sch['price_per_pax_override'];
        }
        $stats = tour_schedule_quota_stats($schedId);
        $effGName  = trim((string) ($sch['emp_guide_name'] ?? '')) ?: trim((string) ($sch['guide_name'] ?? ''));
        $effGPhone = trim((string) ($sch['emp_guide_phone'] ?? '')) ?: trim((string) ($sch['guide_phone'] ?? ''));
        $schedInfo = [
            'id'                => (int) $sch['id'],
            'code'              => (string) $sch['code'],
            'start_date'        => (string) $sch['start_date'],
            'end_date'          => (string) $sch['end_date'],
            'departure_time'    => substr((string) ($sch['departure_time'] ?? '07:00'), 0, 5),
            'meeting_point'     => (string) ($sch['meeting_point'] ?? ''),
            'vehicle_id'        => $sch['vehicle_id'] ? (int) $sch['vehicle_id'] : null,
            'driver_id'         => $sch['driver_id'] ? (int) $sch['driver_id'] : null,
            'guide_employee_id' => !empty($sch['guide_employee_id']) ? (int) $sch['guide_employee_id'] : null,
            'guide_name'        => $effGName,
            'guide_phone'       => $effGPhone,
            'remaining_pax'     => $stats['remaining_pax'],
            'quota_max'         => $stats['quota_max'],
        ];
    }
}

$opts = [
    'discount'                => $disc,
    'schedule_price_override' => $schedOverride,
];
if (isset($in['included_item_ids']) && is_array($in['included_item_ids'])) {
    $opts['included_item_ids'] = array_map('intval', $in['included_item_ids']);
}
if (isset($in['custom_qty']) && is_array($in['custom_qty'])) {
    $opts['custom_qty'] = $in['custom_qty'];
}
if (isset($in['custom_variant']) && is_array($in['custom_variant'])) {
    $opts['custom_variant'] = $in['custom_variant'];
}

$quote = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], $pax, $opts);
echo json_encode([
    'ok'       => true,
    'package'  => [
        'id'              => (int) $loaded['package']['id'],
        'name'            => (string) $loaded['package']['name'],
        'trip_mode'       => (string) $loaded['package']['trip_mode'],
        'transport_mode'  => (string) $loaded['package']['transport_mode'],
        'destination'     => (string) $loaded['package']['destination'],
        'meeting_point'   => (string) $loaded['package']['meeting_point'],
        'duration_days'   => (int) $loaded['package']['duration_days'],
        'duration_nights' => (int) $loaded['package']['duration_nights'],
    ],
    'schedule' => $schedInfo,
    'quote'    => $quote,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
