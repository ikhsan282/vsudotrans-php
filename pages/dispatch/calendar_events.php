<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/transport_helpers.php';
require_once __DIR__ . '/../../includes/invoice_service.php';
require_permission('dispatch.view');
category_service_ensure_schema();

$companyId = active_company_id();
if ($companyId === null && !is_super_admin()) {
    http_response_code(403);
    exit('Pilih perusahaan terlebih dahulu.');
}

$travelAllowed = can('travel.view');
$rentalAllowed = can('rental.view');
$chkTourCal    = db()->query("SHOW TABLES LIKE 'tour_bookings'");
$tourTblOk     = (bool) ($chkTourCal && $chkTourCal->num_rows > 0);
if ($chkTourCal) {
    $chkTourCal->close();
}
$tourAllowed = can('tour.view') && $tourTblOk;
if ($tourAllowed) {
    require_once __DIR__ . '/../../includes/tour_service.php';
    tour_ensure_schema();
}
if (!$travelAllowed && !$rentalAllowed && !$tourAllowed) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Tidak memiliki izin melihat booking.']);
    exit;
}

$fromRaw = trim((string) ($_GET['start'] ?? date('Y-m-01')));
$toRaw = trim((string) ($_GET['end'] ?? date('Y-m-t')));
$parseCalendarDate = static function (string $value): ?string {
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            ? $date->format('Y-m-d') : null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
        return null;
    }
    try {
        $dateTime = new DateTimeImmutable($value);
        return $dateTime->format('Y-m-d\\TH:i:s') === substr($value, 0, 19)
            ? substr($value, 0, 10) : null;
    } catch (Throwable) {
        return null;
    }
};
$from = $parseCalendarDate($fromRaw);
$to = $parseCalendarDate($toRaw);
if ($from === null || $to === null || $from >= $to || (strtotime($to) - strtotime($from)) > 371 * 86400) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Rentang tanggal tidak valid.']);
    exit;
}

$parseMultiTokens = static function ($raw): array {
    $items = is_array($raw) ? $raw : explode(',', (string) $raw);
    $out = [];
    foreach ($items as $it) {
        foreach (explode(',', (string) $it) as $part) {
            $t = strtolower(trim($part));
            if ($t !== '' && !in_array($t, $out, true)) {
                $out[] = $t;
            }
        }
    }
    return $out;
};

$kindFilter = strtolower(trim((string) ($_GET['kind'] ?? 'all')));
if (!in_array($kindFilter, ['all', 'travel', 'rental', 'tour', ''], true)) {
    $kindFilter = 'all';
}

$catTokens = $parseMultiTokens($_GET['category_id'] ?? '');
$categoryIds = [];
$includeTourByCategory = false;
foreach ($catTokens as $ct) {
    if ($ct === 'tour') {
        $includeTourByCategory = true;
    } elseif (ctype_digit($ct) && (int) $ct > 0) {
        $cidVal = (int) $ct;
        if (!in_array($cidVal, $categoryIds, true)) {
            $categoryIds[] = $cidVal;
        }
    }
}
$categoryId = (count($categoryIds) === 1 && !$includeTourByCategory) ? $categoryIds[0] : 0;

$allowedGroups = ['regular', 'package', 'carter', 'rental', 'tour'];
$categoryGroups = array_values(array_filter(
    $parseMultiTokens($_GET['category_group'] ?? ''),
    static fn(string $g): bool => in_array($g, $allowedGroups, true)
));
$categoryGroup = implode(',', $categoryGroups);

$validStatuses = array_keys(booking_status_options());
$statusFilters = array_values(array_filter(
    $parseMultiTokens($_GET['status'] ?? ''),
    static fn(string $s): bool => in_array($s, $validStatuses, true)
));
$statusFilter = implode(',', $statusFilters);
$hideCancelled = ((string) ($_GET['hide_cancelled'] ?? '0')) === '1';
$driverId = max(0, (int) ($_GET['driver_id'] ?? 0));
$vehicleId = max(0, (int) ($_GET['vehicle_id'] ?? 0));
$q = trim((string) ($_GET['q'] ?? ''));
if (mb_strlen($q) > 80) {
    $q = mb_substr($q, 0, 80);
}

/**
 * Bangun klausa filter dinamis & parameter per cabang booking (travel/rental).
 *
 * @return array{sql:string, types:string, params:array<int,int|string>}
 */
$buildBranchFilter = static function (string $bookingType) use ($vehicleId, $driverId, $categoryIds, $statusFilters, $hideCancelled, $q): array {
    $sql = '';
    $types = '';
    $params = [];

    if (!empty($categoryIds)) {
        $ph = implode(',', array_fill(0, count($categoryIds), '?'));
        $sql .= " AND b.category_vehicle_id IN ({$ph})";
        $types .= str_repeat('i', count($categoryIds));
        array_push($params, ...$categoryIds);
    }
    if ($vehicleId > 0) {
        $sql .= ' AND b.vehicle_id = ?';
        $types .= 'i';
        $params[] = $vehicleId;
    }
    if ($driverId > 0) {
        $sql .= " AND (ta.employee_id = ? OR EXISTS (SELECT 1 FROM trip_assignments taf WHERE taf.booking_type = '{$bookingType}' AND taf.booking_id = b.id AND taf.employee_id = ?) OR EXISTS (SELECT 1 FROM booking_cost_lines bclf WHERE bclf.booking_type = '{$bookingType}' AND bclf.booking_id = b.id AND bclf.employee_id = ? AND bclf.cost_type <> 'payment' AND (LOWER(bclf.cost_type) LIKE 'sopir%' OR LOWER(bclf.cost_type) LIKE 'driver%')))";
        $types .= 'iii';
        array_push($params, $driverId, $driverId, $driverId);
    }
    $statusSubq = "COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = '{$bookingType}' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), 'draft')";
    if (!empty($statusFilters)) {
        $ph = implode(',', array_fill(0, count($statusFilters), '?'));
        $sql .= " AND {$statusSubq} IN ({$ph})";
        $types .= str_repeat('s', count($statusFilters));
        array_push($params, ...$statusFilters);
    } elseif ($hideCancelled) {
        $sql .= " AND {$statusSubq} <> 'cancelled'";
    }
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $sql .= " AND (b.document_number LIKE ? OR comp.code LIKE ? OR p.name LIKE ? OR p.phone_number LIKE ? OR v.vehicle_number LIKE ? OR v.vehicle_category LIKE ? OR COALESCE(bv.name, '') LIKE ? OR COALESCE(mu.name, '') LIKE ? OR cv.name LIKE ? OR e.name LIKE ? OR oc.name LIKE ? OR dc.name LIKE ? OR EXISTS (SELECT 1 FROM booking_cost_lines bclq JOIN employees eq ON eq.id = bclq.employee_id WHERE bclq.booking_type = '{$bookingType}' AND bclq.booking_id = b.id AND bclq.cost_type <> 'payment' AND eq.name LIKE ?))";
        $types .= str_repeat('s', 13);
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }

    return ['sql' => $sql, 'types' => $types, 'params' => $params];
};

$formatIndoDate = static function (string $ymd): string {
    static $months = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $ts = strtotime($ymd);
    if ($ts === false) {
        return $ymd;
    }
    $m = (int) date('n', $ts);
    return date('d', $ts) . ' ' . ($months[$m] ?? date('M', $ts)) . ' ' . date('Y', $ts);
};

$classifyServiceGroup = static function (string $kind, string $pricingUnit, string $catCode, string $catName): string {
    if ($kind === 'tour') {
        return 'tour';
    }
    if ($kind === 'rental') {
        return 'rental';
    }
    $codeUpper = strtoupper($catCode);
    if ($pricingUnit === 'per_package' || in_array($codeUpper, ['PKT', 'HWN'], true) || stripos($catName, 'paket') !== false) {
        return 'package';
    }
    if ($pricingUnit === 'per_vehicle' || in_array($codeUpper, ['CMB', 'CHC', 'CEL'], true) || stripos($catName, 'carter') !== false) {
        return 'carter';
    }
    return 'regular';
};

$eventStyle = static function (string $kind, string $status, string $serviceGroup = 'regular'): array {
    $isRental = $kind === 'rental';
    if ($kind === 'tour') {
        $palette = [
            'draft'     => ['bg' => '#e04c8a', 'border' => '#9d174d'],
            'scheduled' => ['bg' => '#db2777', 'border' => '#be185d'],
            'on_trip'   => ['bg' => '#be185d', 'border' => '#f59e0b'],
            'done'      => ['bg' => '#9d174d', 'border' => '#831843'],
            'cancelled' => ['bg' => '#6c757d', 'border' => '#495057'],
        ];
    } elseif ($isRental) {
        $palette = [
            'draft'     => ['bg' => '#2e9956', 'border' => '#166534'],
            'scheduled' => ['bg' => '#16a34a', 'border' => '#15803d'],
            'on_trip'   => ['bg' => '#15803d', 'border' => '#f59e0b'],
            'done'      => ['bg' => '#166534', 'border' => '#14532d'],
            'cancelled' => ['bg' => '#6c757d', 'border' => '#495057'],
        ];
    } elseif ($serviceGroup === 'package') {
        $palette = [
            'draft'     => ['bg' => '#9061e0', 'border' => '#5b21b6'],
            'scheduled' => ['bg' => '#7c3aed', 'border' => '#6d28d9'],
            'on_trip'   => ['bg' => '#6d28d9', 'border' => '#f59e0b'],
            'done'      => ['bg' => '#5b21b6', 'border' => '#4c1d95'],
            'cancelled' => ['bg' => '#6c757d', 'border' => '#495057'],
        ];
    } elseif ($serviceGroup === 'carter') {
        $palette = [
            'draft'     => ['bg' => '#e6732e', 'border' => '#9a3412'],
            'scheduled' => ['bg' => '#ea580c', 'border' => '#c2410c'],
            'on_trip'   => ['bg' => '#c2410c', 'border' => '#fbbf24'],
            'done'      => ['bg' => '#9a3412', 'border' => '#7c2d12'],
            'cancelled' => ['bg' => '#6c757d', 'border' => '#495057'],
        ];
    } else {
        $palette = [
            'draft'     => ['bg' => '#4f7fc8', 'border' => '#1e40af'],
            'scheduled' => ['bg' => '#2563eb', 'border' => '#1d4ed8'],
            'on_trip'   => ['bg' => '#1d4ed8', 'border' => '#f59e0b'],
            'done'      => ['bg' => '#1e40af', 'border' => '#1e3a8a'],
            'cancelled' => ['bg' => '#6c757d', 'border' => '#495057'],
        ];
    }
    $c = $palette[$status] ?? $palette['scheduled'];
    return [
        'backgroundColor' => $c['bg'],
        'borderColor'     => $c['border'],
        'textColor'       => '#ffffff',
        'classNames'      => ['fc-vst-event', 'fc-vst-kind-' . $kind, 'fc-vst-group-' . $serviceGroup, 'fc-vst-status-' . $status],
    ];
};

$hasCategorySelection = !empty($categoryIds) || $includeTourByCategory;
$hasGroupSelection = !empty($categoryGroups);
$travelByGroup = !$hasGroupSelection || (bool) array_intersect($categoryGroups, ['regular', 'package', 'carter']);
$rentalByGroup = !$hasGroupSelection || in_array('rental', $categoryGroups, true);
$tourByGroup   = !$hasGroupSelection || in_array('tour', $categoryGroups, true);
$travelByCat   = !$hasCategorySelection || !empty($categoryIds);
$rentalByCat   = !$hasCategorySelection || !empty($categoryIds);
$tourByCat     = !$hasCategorySelection || $includeTourByCategory;

$travelVisibility = ($travelAllowed && ($kindFilter === 'all' || $kindFilter === '' || $kindFilter === 'travel') && $travelByGroup && $travelByCat) ? '1=1' : '1=0';
$rentalVisibility = ($rentalAllowed && ($kindFilter === 'all' || $kindFilter === '' || $kindFilter === 'rental') && $rentalByGroup && $rentalByCat) ? '1=1' : '1=0';
$tourVisibility   = ($tourAllowed && ($kindFilter === 'all' || $kindFilter === '' || $kindFilter === 'tour') && $tourByGroup && $tourByCat) ? '1=1' : '1=0';
$companySql = $companyId === null ? '' : ' AND b.company_id = ?';
$companyTypes = $companyId === null ? '' : 'i';
$travelFilter = $buildBranchFilter('travel');
$rentalFilter = $buildBranchFilter('rental');

$tourSql = '';
$tourTypes = '';
$tourParams = [];
if ($tourAllowed) {
    $tCond = '1=1';
    if ($driverId > 0) {
        $tCond .= ' AND b.driver_id = ?';
        $tourTypes .= 'i';
        $tourParams[] = $driverId;
    }
    if ($vehicleId > 0) {
        $tCond .= ' AND b.vehicle_id = ?';
        $tourTypes .= 'i';
        $tourParams[] = $vehicleId;
    }
    $tStatExpr = "COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type='tour' AND h.booking_id=b.id ORDER BY h.id DESC LIMIT 1), 'draft')";
    if (!empty($statusFilters)) {
        $tPh = implode(',', array_fill(0, count($statusFilters), '?'));
        $tCond .= " AND {$tStatExpr} IN ({$tPh})";
        $tourTypes .= str_repeat('s', count($statusFilters));
        array_push($tourParams, ...$statusFilters);
    } elseif ($hideCancelled) {
        $tCond .= " AND {$tStatExpr} <> 'cancelled'";
    }
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $tCond .= " AND (b.document_number LIKE ? OR comp.code LIKE ? OR p.name LIKE ? OR tp.name LIKE ? OR tp.destination LIKE ? OR COALESCE(b.guide_name, ge.name, ts.guide_name, '') LIKE ? OR COALESCE(ts.code, '') LIKE ? OR COALESCE(v.vehicle_number, '') LIKE ? OR COALESCE(bv.name, '') LIKE ? OR COALESCE(mu.name, '') LIKE ?)";
        $tourTypes .= str_repeat('s', 10);
        array_push($tourParams, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }
    $tourSql = " UNION ALL
        SELECT 'tour' AS kind, b.id, b.company_id, comp.code AS company_code, comp.name AS company_name,
               b.document_number, b.date AS starts_on, COALESCE(b.time, '07:00:00') AS starts_at,
               DATE_ADD(b.end_date, INTERVAL 1 DAY) AS ends_on, NULL AS ends_at,
               b.date AS raw_start_date, b.end_date AS raw_end_date, DATEDIFF(b.end_date, b.date) + 1 AS trip_days,
               p.name AS passenger, COALESCE(p.phone_number, '') AS passenger_phone,
               GREATEST(0, b.pax_count - 1) AS extra_pax,
               {$tStatExpr} AS status,
               v.id AS vehicle_id, COALESCE(v.vehicle_number, '') AS vehicle_number,
               tp.name AS vehicle_category,
               COALESCE(bv.name, '') AS brand_name,
               COALESCE(mu.name, '') AS model_name,
               tp.code AS category_code, CONCAT('Wisata ', IF(b.trip_mode='open_trip','Open Trip','Private')) AS category_name, 'per_package' AS pricing_unit,
               0 AS assignment_id, COALESCE(b.driver_id, ts.guide_employee_id, 0) AS driver_id,
               COALESCE(NULLIF(b.guide_name, ''), ge.name, ts.guide_name, e.name, '') AS driver,
               COALESCE(NULLIF(b.guide_phone, ''), ge.phone_number, ts.guide_phone, e.phone_number, '') AS driver_phone,
               COALESCE(NULLIF(b.meeting_point, ''), tp.meeting_point, 'Start') AS orig_city,
               COALESCE(NULLIF(tp.destination, ''), tp.name) AS dest_city,
               '' AS orig_city_short, '' AS dest_city_short,
               COALESCE(b.pickup_address, '') AS pickup_address, '' AS delivery_address,
               COALESCE(b.total_price, 0) AS total_price, COALESCE(b.total_payment, 0) AS total_payment,
               COALESCE(inv.status, '') AS invoice_status, COALESCE(inv.total, b.total_price, 0) AS invoice_total,
               COALESCE(b.note, '') AS note
        FROM tour_bookings b
        JOIN tour_packages tp ON tp.id=b.package_id
        JOIN companies comp ON comp.id=b.company_id
        JOIN passengers p ON p.id=b.passenger_id
        LEFT JOIN tour_schedules ts ON ts.id=b.schedule_id
        LEFT JOIN employees ge ON ge.id=ts.guide_employee_id
        LEFT JOIN vehicles v ON v.id=b.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id=v.brand_id
        LEFT JOIN model_units mu ON mu.id=v.model_unit_id
        LEFT JOIN employees e ON e.id=b.driver_id
        LEFT JOIN invoices inv ON inv.id=(SELECT i2.id FROM invoices i2 WHERE i2.booking_type='tour' AND i2.booking_id=b.id AND i2.company_id=b.company_id ORDER BY i2.id DESC LIMIT 1)
        WHERE {$tourVisibility} AND b.date < ? AND b.end_date >= ?{$companySql} AND {$tCond}";
}

$sql = "SELECT 'travel' AS kind, b.id, b.company_id, comp.code AS company_code, comp.name AS company_name,
               b.document_number, b.date AS starts_on, b.time AS starts_at,
               NULL AS ends_on, NULL AS ends_at,
               b.date AS raw_start_date, b.date AS raw_end_date, 0 AS trip_days,
               p.name AS passenger, COALESCE(p.phone_number, '') AS passenger_phone,
               0 AS extra_pax,
               COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type='travel' AND h.booking_id=b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS status,
               v.id AS vehicle_id, COALESCE(v.vehicle_number, '') AS vehicle_number,
               COALESCE(v.vehicle_category, '') AS vehicle_category,
               COALESCE(bv.name, '') AS brand_name,
               COALESCE(mu.name, '') AS model_name,
               COALESCE(cv.code, '') AS category_code, COALESCE(cv.name, '') AS category_name, COALESCE(cv.pricing_unit, '') AS pricing_unit,
               ta.id AS assignment_id, COALESCE(ta.employee_id, 0) AS driver_id,
               COALESCE(e.name, '') AS driver, COALESCE(e.phone_number, '') AS driver_phone,
               COALESCE(oc.name, '') AS orig_city, COALESCE(dc.name, '') AS dest_city,
               COALESCE(oc.short_name, '') AS orig_city_short, COALESCE(dc.short_name, '') AS dest_city_short,
               COALESCE(b.pickup_address, '') AS pickup_address, COALESCE(b.delivery_address, '') AS delivery_address,
               COALESCE(b.total_price, 0) AS total_price, COALESCE(b.total_payment, 0) AS total_payment,
               COALESCE(inv.status, '') AS invoice_status, COALESCE(inv.total, b.total_price, 0) AS invoice_total,
               COALESCE(b.note, '') AS note
        FROM travel_ticket_bookings b
        JOIN companies comp ON comp.id=b.company_id
        JOIN passengers p ON p.id=b.passenger_id
        LEFT JOIN vehicles v ON v.id=b.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id=v.brand_id
        LEFT JOIN model_units mu ON mu.id=v.model_unit_id
        LEFT JOIN category_vehicles cv ON cv.id=b.category_vehicle_id
        LEFT JOIN cities oc ON oc.id=b.pickup_point_city_id
        LEFT JOIN cities dc ON dc.id=b.delivery_point_city_id
        LEFT JOIN trip_assignments ta ON ta.id=(SELECT t2.id FROM trip_assignments t2 WHERE t2.booking_type='travel' AND t2.booking_id=b.id ORDER BY (t2.ended_at IS NULL) DESC, t2.id DESC LIMIT 1)
        LEFT JOIN employees e ON e.id=ta.employee_id
        LEFT JOIN invoices inv ON inv.id=(SELECT i2.id FROM invoices i2 WHERE i2.booking_type='travel' AND i2.booking_id=b.id AND i2.company_id=b.company_id ORDER BY i2.id DESC LIMIT 1)
        WHERE {$travelVisibility} AND b.date >= ? AND b.date < ?{$companySql}{$travelFilter['sql']}
        UNION ALL
        SELECT 'rental' AS kind, b.id, b.company_id, comp.code AS company_code, comp.name AS company_name,
               b.document_number, b.start_date AS starts_on, b.time AS starts_at,
               DATE_ADD(b.end_date, INTERVAL 1 DAY) AS ends_on, NULL AS ends_at,
               b.start_date AS raw_start_date, b.end_date AS raw_end_date, COALESCE(b.trip, 0) AS trip_days,
               p.name AS passenger, COALESCE(p.phone_number, '') AS passenger_phone,
               0 AS extra_pax,
               COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type='rental' AND h.booking_id=b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS status,
               v.id AS vehicle_id, COALESCE(v.vehicle_number, '') AS vehicle_number,
               COALESCE(v.vehicle_category, '') AS vehicle_category,
               COALESCE(bv.name, '') AS brand_name,
               COALESCE(mu.name, '') AS model_name,
               COALESCE(cv.code, '') AS category_code, COALESCE(cv.name, '') AS category_name, COALESCE(cv.pricing_unit, '') AS pricing_unit,
               ta.id AS assignment_id, COALESCE(ta.employee_id, 0) AS driver_id,
               COALESCE(e.name, '') AS driver, COALESCE(e.phone_number, '') AS driver_phone,
               COALESCE(oc.name, '') AS orig_city, COALESCE(dc.name, '') AS dest_city,
               COALESCE(oc.short_name, '') AS orig_city_short, COALESCE(dc.short_name, '') AS dest_city_short,
               COALESCE(b.pickup_address, '') AS pickup_address, COALESCE(b.delivery_address, '') AS delivery_address,
               COALESCE(b.total_price, 0) AS total_price, COALESCE(b.total_payment, 0) AS total_payment,
               COALESCE(inv.status, '') AS invoice_status, COALESCE(inv.total, b.total_price, 0) AS invoice_total,
               COALESCE(b.note, '') AS note
        FROM rental_car_bookings b
        JOIN companies comp ON comp.id=b.company_id
        JOIN passengers p ON p.id=b.passenger_id
        LEFT JOIN vehicles v ON v.id=b.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id=v.brand_id
        LEFT JOIN model_units mu ON mu.id=v.model_unit_id
        LEFT JOIN category_vehicles cv ON cv.id=b.category_vehicle_id
        LEFT JOIN cities oc ON oc.id=b.pickup_point_city_id
        LEFT JOIN cities dc ON dc.id=b.delivery_point_city_id
        LEFT JOIN trip_assignments ta ON ta.id=(SELECT t2.id FROM trip_assignments t2 WHERE t2.booking_type='rental' AND t2.booking_id=b.id ORDER BY (t2.ended_at IS NULL) DESC, t2.id DESC LIMIT 1)
        LEFT JOIN employees e ON e.id=ta.employee_id
        LEFT JOIN invoices inv ON inv.id=(SELECT i2.id FROM invoices i2 WHERE i2.booking_type='rental' AND i2.booking_id=b.id AND i2.company_id=b.company_id ORDER BY i2.id DESC LIMIT 1)
        WHERE {$rentalVisibility} AND b.start_date < ? AND b.end_date >= ?{$companySql}{$rentalFilter['sql']}{$tourSql}
        ORDER BY starts_on, starts_at";

$st = db()->prepare($sql);
$types = 'ss' . $companyTypes . $travelFilter['types'] . 'ss' . $companyTypes . $rentalFilter['types']
    . ($tourAllowed ? ('ss' . $companyTypes . $tourTypes) : '');
$params = array_merge(
    [$from, $to],
    $companyId === null ? [] : [$companyId],
    $travelFilter['params'],
    [$to, $from],
    $companyId === null ? [] : [$companyId],
    $rentalFilter['params'],
    $tourAllowed ? array_merge([$to, $from], $companyId === null ? [] : [$companyId], $tourParams) : []
);
$st->bind_param($types, ...$params);
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

// Fallback kru sopir dari biaya booking & jumlah penumpang tambahan (batch)
$missingDrivers = ['travel' => [], 'rental' => [], 'tour' => []];
$byKindIds = ['travel' => [], 'rental' => [], 'tour' => []];
foreach ($rows as $row) {
    $bid = (int) $row['id'];
    $byKindIds[$row['kind']][] = $bid;
    if ((int) ($row['driver_id'] ?? 0) === 0) {
        $missingDrivers[$row['kind']][] = $bid;
    }
}
$driverFallbacks = [
    'travel' => $missingDrivers['travel'] ? booking_driver_summaries('travel', $missingDrivers['travel']) : [],
    'rental' => $missingDrivers['rental'] ? booking_driver_summaries('rental', $missingDrivers['rental']) : [],
    'tour'   => [],
];
$extraPaxMap = [
    'travel' => $byKindIds['travel'] ? booking_extra_passenger_counts('travel', $byKindIds['travel']) : [],
    'rental' => $byKindIds['rental'] ? booking_extra_passenger_counts('rental', $byKindIds['rental']) : [],
    'tour'   => [],
];

// Batch metadata Paket Wisata (nama paket, pax, jadwal Open Trip, varian kapal/addon, manifest)
$tourMetaMap = [];
if ($tourAllowed && !empty($byKindIds['tour'])) {
    $tIds = array_values(array_unique(array_map('intval', $byKindIds['tour'])));
    $tIn  = implode(',', $tIds);
    $resTm = db()->query(
        "SELECT b.id, b.package_id, tp.code AS package_code, tp.name AS package_name,
                b.trip_mode, tp.transport_mode, b.pax_count,
                COALESCE(NULLIF(b.meeting_point, ''), tp.meeting_point, '') AS meeting_point,
                COALESCE(tp.destination, '') AS destination,
                b.schedule_id, COALESCE(ts.code, '') AS schedule_code, COALESCE(ts.quota_max, 0) AS schedule_quota_max,
                COALESCE(ts.guide_employee_id, 0) AS schedule_guide_emp_id,
                COALESCE(NULLIF(b.guide_name, ''), ge.name, ts.guide_name, '') AS eff_guide_name,
                COALESCE((SELECT em.id FROM employees em WHERE em.company_id = b.company_id AND em.name = NULLIF(b.guide_name, '') AND em.status = 'aktif' ORDER BY em.id ASC LIMIT 1), 0) AS matched_guide_emp_id,
                COALESCE((SELECT bcl.employee_id FROM booking_cost_lines bcl WHERE bcl.booking_type = 'tour' AND bcl.booking_id = b.id AND bcl.employee_id > 0 ORDER BY bcl.id DESC LIMIT 1), 0) AS crew_emp_id
           FROM tour_bookings b
           JOIN tour_packages tp ON tp.id = b.package_id
           LEFT JOIN tour_schedules ts ON ts.id = b.schedule_id
           LEFT JOIN employees ge ON ge.id = ts.guide_employee_id
          WHERE b.id IN ({$tIn})"
    );
    $schStatsCache = [];
    if ($resTm) {
        foreach ($resTm->fetch_all(MYSQLI_ASSOC) as $tm) {
            $tBid = (int) $tm['id'];
            $sid  = (int) ($tm['schedule_id'] ?? 0);
            if ($sid > 0 && !isset($schStatsCache[$sid])) {
                $schStatsCache[$sid] = tour_schedule_quota_stats($sid);
            }
            $sStat = $sid > 0 ? $schStatsCache[$sid] : ['booked_pax' => 0, 'quota_max' => 0];
            $gEmpId = (int) ($tm['matched_guide_emp_id'] ?: ($tm['schedule_guide_emp_id'] ?: $tm['crew_emp_id']));
            $tourMetaMap[$tBid] = [
                'package_id'        => (int) $tm['package_id'],
                'package_code'      => (string) $tm['package_code'],
                'package_name'      => (string) $tm['package_name'],
                'trip_mode'         => (string) ($tm['trip_mode'] ?? 'private'),
                'transport_mode'    => (string) ($tm['transport_mode'] ?? 'partner_only'),
                'pax_count'         => max(1, (int) ($tm['pax_count'] ?? 1)),
                'meeting_point'     => (string) ($tm['meeting_point'] ?? ''),
                'destination'       => (string) ($tm['destination'] ?? ''),
                'schedule_id'       => $sid,
                'schedule_code'     => (string) ($tm['schedule_code'] ?? ''),
                'schedule_booked'   => (int) ($sStat['booked_pax'] ?? 0),
                'schedule_quota'    => (int) ($tm['schedule_quota_max'] ?: ($sStat['quota_max'] ?? 0)),
                'guide_employee_id' => $gEmpId,
                'highlights'        => [],
                'included_count'    => 0,
                'manifest_count'    => 0,
            ];
        }
        $resTm->close();
    }

    $resTi = db()->query(
        "SELECT booking_id, name, variant_label, category, qty
           FROM tour_booking_items
          WHERE booking_id IN ({$tIn}) AND is_included = 1
          ORDER BY id ASC"
    );
    if ($resTi) {
        foreach ($resTi->fetch_all(MYSQLI_ASSOC) as $ti) {
            $tBid = (int) $ti['booking_id'];
            if (!isset($tourMetaMap[$tBid])) {
                continue;
            }
            $tourMetaMap[$tBid]['included_count']++;
            $vLbl = trim((string) ($ti['variant_label'] ?? ''));
            $nm   = trim((string) $ti['name']);
            $cat  = (string) ($ti['category'] ?? 'wajib');
            if ($vLbl !== '') {
                $shortNm = preg_replace('/^Transportasi\s+/i', '', $nm);
                $tourMetaMap[$tBid]['highlights'][] = $shortNm . ': ' . $vLbl;
            } elseif ($cat === 'addon') {
                $qtyInt = (int) ($ti['qty'] ?? 1);
                $tourMetaMap[$tBid]['highlights'][] = $nm . ($qtyInt > 1 ? ' ×' . $qtyInt : '');
            }
        }
        $resTi->close();
    }

    $resTp = db()->query(
        "SELECT booking_id, COUNT(*) AS cnt
           FROM tour_booking_participants
          WHERE booking_id IN ({$tIn})
          GROUP BY booking_id"
    );
    if ($resTp) {
        foreach ($resTp->fetch_all(MYSQLI_ASSOC) as $tp) {
            $tBid = (int) $tp['booking_id'];
            if (isset($tourMetaMap[$tBid])) {
                $tourMetaMap[$tBid]['manifest_count'] = (int) $tp['cnt'];
            }
        }
        $resTp->close();
    }
}

$multiCompany = $companyId === null;
$travelCanManage   = can('travel.manage');
$rentalCanManage   = can('rental.manage');
$tourCanManage     = can('tour.manage');
$dispatchCanManage = can('dispatch.manage');
$payLabels = ['unpaid' => 'Belum Bayar', 'partial' => 'Sebagian / DP', 'paid' => 'Lunas', 'cancelled' => 'Dibatalkan'];
$serviceGroupLabels = ['regular' => 'Reguler', 'package' => 'Paket', 'carter' => 'Carter', 'rental' => 'Rental', 'tour' => 'Wisata'];
$events = [];

foreach ($rows as $row) {
    $kind = (string) $row['kind'];
    $id = (int) $row['id'];
    $status = (string) ($row['status'] ?: 'draft');

    if (!empty($statusFilters)) {
        if (!in_array($status, $statusFilters, true)) {
            continue;
        }
    } elseif ($hideCancelled && $status === 'cancelled') {
        continue;
    }

    $categoryCode = trim((string) ($row['category_code'] ?? ''));
    $categoryName = trim((string) ($row['category_name'] ?? ''));
    $pricingUnit = trim((string) ($row['pricing_unit'] ?? ''));
    $serviceGroup = $classifyServiceGroup($kind, $pricingUnit, $categoryCode, $categoryName);
    if (!empty($categoryGroups) && !in_array($serviceGroup, $categoryGroups, true)) {
        continue;
    }

    if ((int) ($row['driver_id'] ?? 0) === 0 && !empty($driverFallbacks[$kind][$id]['primary'])) {
        $pDrv = $driverFallbacks[$kind][$id]['primary'];
        $row['driver_id'] = (int) ($pDrv['id'] ?? 0);
        $row['driver'] = (string) ($pDrv['name'] ?? '');
        $row['driver_phone'] = (string) ($pDrv['phone'] ?? '');
    }

    $rawTime = trim((string) ($row['starts_at'] ?? '00:00:00'));
    if (preg_match('/^\d{2}:\d{2}$/', $rawTime)) {
        $timeFull = $rawTime . ':00';
    } elseif (preg_match('/^\d{2}:\d{2}:\d{2}$/', $rawTime)) {
        $timeFull = $rawTime;
    } else {
        $timeFull = '00:00:00';
    }
    $timeShort = substr($timeFull, 0, 5);

    $origCity = trim((string) ($row['orig_city'] ?? ''));
    $destCity = trim((string) ($row['dest_city'] ?? ''));
    $origCityShort = trim((string) ($row['orig_city_short'] ?? ''));
    $destCityShort = trim((string) ($row['dest_city_short'] ?? ''));
    $routeLabel = ($origCity !== '' && $destCity !== '')
        ? ($origCity . ' → ' . $destCity)
        : ($origCity !== '' ? $origCity : ($destCity !== '' ? $destCity : '—'));

    $rawStart = (string) ($row['raw_start_date'] ?: $row['starts_on']);
    $rawEnd = (string) ($row['raw_end_date'] ?: $row['starts_on']);
    if ($kind === 'rental' || $kind === 'tour') {
        $daysCalc = max(1, (int) ((strtotime($rawEnd) - strtotime($rawStart)) / 86400) + 1);
        $tripDays = max($daysCalc, (int) ($row['trip_days'] ?? 0));
        $periodLabel = $rawStart === $rawEnd
            ? ($formatIndoDate($rawStart) . ' (' . $tripDays . ' hari) · ' . $timeShort)
            : ($formatIndoDate($rawStart) . ' – ' . $formatIndoDate($rawEnd) . ' (' . $tripDays . ' hari) · ' . $timeShort);
    } else {
        $tripDays = 0;
        $periodLabel = $formatIndoDate($rawStart) . ' · ' . $timeShort;
    }

    $invTotal = (float) ($row['invoice_total'] ?? $row['total_price'] ?? 0);
    $paidTotal = (float) ($row['total_payment'] ?? 0);
    $balanceAmount = $status === 'cancelled' ? 0.0 : max(0.0, $invTotal - $paidTotal);
    $payStatus = ($status === 'cancelled' || ($row['invoice_status'] ?? '') === 'cancelled')
        ? 'cancelled'
        : invoice_pay_status(['total' => $invTotal, 'paid_total' => $paidTotal, 'status' => ($row['invoice_status'] ?: 'issued')]);

    $statusLabel = booking_status_label($status);
    $kindLabel = match ($kind) {
        'rental' => 'Rental',
        'tour'   => 'Wisata',
        default  => 'Travel',
    };
    $compCode = trim((string) ($row['company_code'] ?? ''));
    $plate = trim((string) ($row['vehicle_number'] ?? ''));
    $vehCategory = trim((string) ($row['vehicle_category'] ?? ''));
    $brandName = trim((string) ($row['brand_name'] ?? ''));
    $modelName = trim((string) ($row['model_name'] ?? ''));
    if ($brandName !== '' && $modelName !== '') {
        $brandModel = stripos($modelName, $brandName) === 0 ? $modelName : ($brandName . ' ' . $modelName);
    } else {
        $brandModel = $brandName !== '' ? $brandName : $modelName;
    }
    $driverName = trim((string) ($row['driver'] ?? ''));
    $passengerName = trim((string) $row['passenger']);
    $extraPax = (int) ($extraPaxMap[$kind][$id] ?? $row['extra_pax'] ?? 0);
    $hasVehicle = $plate !== '' || (int) ($row['vehicle_id'] ?? 0) > 0;
    $hasDriver = $driverName !== '';
    $needsDispatch = $kind !== 'tour' && $status !== 'cancelled' && $status !== 'done' && (!$hasVehicle || !$hasDriver);
    $isUnpaid = $status !== 'cancelled' && $balanceAmount > 0.001;

    if ($kind === 'rental' && $plate !== '') {
        $titleParts = [$kindLabel . ' · ' . $plate, $passengerName];
    } else {
        $titleParts = [$kindLabel . ' · ' . $passengerName];
        if ($kind !== 'tour' && $plate !== '') {
            $titleParts[] = $plate;
        }
    }
    $title = ($multiCompany && $compCode !== '' ? '[' . $compCode . '] ' : '') . implode(' · ', $titleParts);

    $details = array_filter([
        'No. ' . $row['document_number'],
        'Status: ' . $statusLabel,
        $kind === 'tour' && !empty($tourMetaMap[$id]['package_name']) ? 'Paket: ' . $tourMetaMap[$id]['package_name'] : null,
        $kind === 'tour' && !empty($tourMetaMap[$id]['pax_count']) ? $tourMetaMap[$id]['pax_count'] . ' pax' : null,
        $routeLabel !== '—' ? 'Rute: ' . $routeLabel : null,
        $categoryName !== '' ? 'Layanan: ' . $categoryName : null,
        ($kind !== 'tour' && $vehCategory !== '' && strcasecmp($vehCategory, $categoryName) !== 0) ? 'Tipe Armada: ' . $vehCategory : null,
        $kind !== 'tour' && $brandModel !== '' ? 'Unit: ' . $brandModel : null,
        $kind !== 'tour' && $plate !== '' ? 'Armada: ' . $plate : null,
        $driverName !== '' ? (($kind === 'tour' ? 'Guide: ' : 'Sopir: ') . $driverName) : null,
    ]);

    $tMeta = $kind === 'tour' ? ($tourMetaMap[$id] ?? []) : [];
    $tourSchedId = (int) ($tMeta['schedule_id'] ?? 0);
    $tourSchedUrl = $tourSchedId > 0 ? (APP_URL . '/pages/tour/schedules/detail.php?id=' . $tourSchedId) : null;
    $voucherUrl = $kind === 'tour'
        ? (APP_URL . '/tiket.php?no=' . rawurlencode((string) $row['document_number']) . '&company=' . rawurlencode($compCode))
        : null;
    if ($kind === 'tour' && (int) ($row['driver_id'] ?? 0) === 0 && !empty($tMeta['guide_employee_id'])) {
        $row['driver_id'] = (int) $tMeta['guide_employee_id'];
    }

    $style = $eventStyle($kind, $status, $serviceGroup);
    $detailUrl = APP_URL . '/pages/' . $kind . '/bookings/detail.php?id=' . $id;
    $assignmentId = (int) ($row['assignment_id'] ?? 0);
    $manifestUrl = ($status !== 'cancelled' && $kind !== 'tour')
        ? ($assignmentId > 0
            ? APP_URL . '/pages/dispatch/manifest.php?id=' . $assignmentId
            : APP_URL . '/pages/dispatch/manifest.php?type=' . $kind . '&booking_id=' . $id)
        : null;
    $vehIdInt = (int) ($row['vehicle_id'] ?? 0);
    $rowCanManage = match ($kind) {
        'rental' => $rentalCanManage,
        'tour'   => $tourCanManage,
        default  => $travelCanManage,
    };

    $events[] = [
        'id'               => $kind . '-' . $id,
        'title'            => $title,
        'start'            => ($kind === 'rental' || ($kind === 'tour' && $rawEnd > $rawStart)) ? $row['starts_on'] : ($row['starts_on'] . 'T' . $timeFull),
        'end'              => ($kind === 'rental' || ($kind === 'tour' && $rawEnd > $rawStart)) ? $row['ends_on'] : null,
        'allDay'           => ($kind === 'rental' || ($kind === 'tour' && $rawEnd > $rawStart)),
        'startEditable'    => $kind !== 'tour' && $rowCanManage && !in_array($status, ['done', 'cancelled'], true),
        'durationEditable' => false,
        'display'          => 'block',
        'url'              => $detailUrl,
        'backgroundColor'  => $style['backgroundColor'],
        'borderColor'      => $style['borderColor'],
        'textColor'        => $style['textColor'],
        'classNames'       => $style['classNames'],
        'extendedProps'    => [
            'booking_id'             => $id,
            'company_id'             => (int) $row['company_id'],
            'kind'                   => $kind,
            'kind_label'             => $kindLabel,
            'service_group'          => $serviceGroup,
            'service_group_label'    => $serviceGroupLabels[$serviceGroup] ?? 'Travel',
            'pricing_unit'           => $pricingUnit,
            'document_number'        => (string) $row['document_number'],
            'status'                 => $status,
            'status_label'           => $statusLabel,
            'payment_status'         => $payStatus,
            'payment_label'          => $payLabels[$payStatus] ?? 'Belum Bayar',
            'company_code'           => $compCode,
            'company_name'           => (string) ($row['company_name'] ?? ''),
            'multi_company'          => $multiCompany,
            'passenger'              => $passengerName,
            'passenger_phone'        => trim((string) ($row['passenger_phone'] ?? '')),
            'passenger_phone_62'     => normalize_phone_62((string) ($row['passenger_phone'] ?? '')) ?? '',
            'extra_pax'              => $extraPax,
            'vehicle_id'             => $vehIdInt,
            'vehicle_number'         => $plate,
            'vehicle_category'       => $vehCategory,
            'brand_name'             => $brandName,
            'model_name'             => $modelName,
            'category_code'          => $categoryCode,
            'category_name'          => $categoryName,
            'assignment_id'          => $assignmentId,
            'driver_id'              => (int) ($row['driver_id'] ?? 0),
            'driver'                 => $driverName,
            'driver_phone'           => trim((string) ($row['driver_phone'] ?? '')),
            'driver_phone_62'        => normalize_phone_62((string) ($row['driver_phone'] ?? '')) ?? '',
            'has_vehicle'            => $hasVehicle,
            'has_driver'             => $hasDriver,
            'needs_dispatch'         => $needsDispatch,
            'is_unpaid'              => $isUnpaid,
            'can_manage'             => $rowCanManage || $dispatchCanManage,
            'orig_city'              => $origCity,
            'dest_city'              => $destCity,
            'orig_city_short'        => $origCityShort,
            'dest_city_short'        => $destCityShort,
            'route_label'            => $routeLabel,
            'pickup_address'         => trim((string) ($row['pickup_address'] ?? '')),
            'delivery_address'       => trim((string) ($row['delivery_address'] ?? '')),
            'starts_on'              => $rawStart,
            'ends_on_inclusive'      => $rawEnd,
            'starts_at'              => $timeShort,
            'trip_days'              => $tripDays,
            'period_label'           => $periodLabel,
            'total_price'            => $invTotal,
            'total_payment'          => $paidTotal,
            'balance_amount'         => $balanceAmount,
            'total_price_fmt'        => rupiah($invTotal),
            'total_payment_fmt'      => rupiah($paidTotal),
            'balance_fmt'            => rupiah($balanceAmount),
            'note'                   => trim((string) ($row['note'] ?? '')),
            'detail_url'             => $detailUrl,
            'manifest_url'           => $manifestUrl,
            'voucher_url'            => $voucherUrl,
            'tour_package_name'      => (string) ($tMeta['package_name'] ?? $vehCategory),
            'tour_package_code'      => (string) ($tMeta['package_code'] ?? $categoryCode),
            'tour_trip_mode'         => (string) ($tMeta['trip_mode'] ?? 'private'),
            'tour_transport_mode'    => (string) ($tMeta['transport_mode'] ?? 'partner_only'),
            'tour_pax_count'         => (int) ($tMeta['pax_count'] ?? ($extraPax + 1)),
            'tour_meeting_point'     => (string) ($tMeta['meeting_point'] ?? $origCity),
            'tour_destination'       => (string) ($tMeta['destination'] ?? $destCity),
            'tour_schedule_id'       => $tourSchedId,
            'tour_schedule_code'     => (string) ($tMeta['schedule_code'] ?? ''),
            'tour_schedule_booked'   => (int) ($tMeta['schedule_booked'] ?? 0),
            'tour_schedule_quota'    => (int) ($tMeta['schedule_quota'] ?? 0),
            'tour_schedule_url'      => $tourSchedUrl,
            'tour_highlights'        => array_values(array_slice((array) ($tMeta['highlights'] ?? []), 0, 8)),
            'tour_included_count'    => (int) ($tMeta['included_count'] ?? 0),
            'tour_manifest_count'    => (int) ($tMeta['manifest_count'] ?? 0),
            'tour_guide_employee_id' => (int) ($tMeta['guide_employee_id'] ?? 0),
            'details'                => implode(' · ', $details),
        ],
    ];
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($events, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
