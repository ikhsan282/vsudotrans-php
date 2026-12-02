<?php
/**
 * Endpoint daftar sumber data Travel (rutes, rute_tariffs, rute_schedules)
 * dan Armada / PO Bus (vehicles, category_vehicles, brand_vehicles, model_units)
 * untuk Studio Konten (`content_studio.php`).
 */
require_once __DIR__ . '/../../config/config.php';
require_login();

header('Content-Type: application/json; charset=UTF-8');

$reqCid = (int) ($_GET['company_id'] ?? 0);
if (is_super_admin() && $reqCid > 0) {
    $cid = $reqCid;
} else {
    $cid = (int) (active_company_id() ?? 0);
}
if ($cid > 0) {
    assert_company_access($cid);
}

$type = trim((string) ($_GET['type'] ?? 'all'));
if (!in_array($type, ['all', 'travel', 'fleet'], true)) {
    $type = 'all';
}

if ($cid <= 0) {
    echo json_encode([
        'ok'         => true,
        'company_id' => 0,
        'travel'     => ['origin_cities' => [], 'routes' => []],
        'fleet'      => ['total_units' => 0, 'groups' => [], 'categories' => []],
    ]);
    exit;
}

$db = db();

$cleanCity = static function (?string $name): string {
    $s = trim((string) $name);
    if ($s === '') {
        return '';
    }
    $s = preg_replace('/^(Kota\s+Administrasi|Kota|Kabupaten|Kab\.?)\s+/i', '', $s);
    return trim((string) $s);
};

$fmtPrice = static function (float $amt): string {
    if ($amt <= 0) {
        return 'Hubungi Admin';
    }
    if ($amt >= 1000000) {
        $jt = $amt / 1000000;
        if (abs($jt - round($jt)) < 0.005) {
            return 'Rp ' . number_format($jt, 0, ',', '.') . ' Jt';
        }
        $dec = rtrim(rtrim(number_format($jt, 2, ',', '.'), '0'), ',');
        return 'Rp ' . $dec . ' Jt';
    }
    if ($amt >= 1000 && fmod($amt, 1000) < 0.01) {
        return 'Rp ' . number_format($amt / 1000, 0, ',', '.') . 'K';
    }
    return 'Rp ' . number_format($amt, 0, ',', '.');
};

$travelOut = ['origin_cities' => [], 'routes' => []];
if ($type === 'all' || $type === 'travel') {
    $stCities = $db->prepare(
        "SELECT COALESCE(c.id, 0) AS id,
                COALESCE(c.name, 'Umum') AS raw_name,
                COUNT(*) AS route_count
           FROM rutes r
           LEFT JOIN cities c ON c.id = r.pickup_point_city_id
          WHERE r.company_id = ? AND r.is_active = 1
          GROUP BY c.id, c.name
          ORDER BY route_count DESC, raw_name ASC"
    );
    $stCities->bind_param('i', $cid);
    $stCities->execute();
    $cityRows = $stCities->get_result()->fetch_all(MYSQLI_ASSOC);
    $stCities->close();

    $originCities = [];
    foreach ($cityRows as $cr) {
        $label = $cleanCity((string) $cr['raw_name']) ?: 'Semua Kota';
        $originCities[] = [
            'id'          => (int) $cr['id'],
            'name'        => $label,
            'raw_name'    => (string) $cr['raw_name'],
            'route_count' => (int) $cr['route_count'],
        ];
    }

    // Jadwal per rute
    $schedulesByRoute = [];
    $stSch = $db->prepare(
        'SELECT rute_id, departure_time
           FROM rute_schedules
          WHERE company_id = ?
          ORDER BY rute_id ASC, departure_time ASC'
    );
    $stSch->bind_param('i', $cid);
    $stSch->execute();
    $resSch = $stSch->get_result();
    while ($sr = $resSch->fetch_assoc()) {
        $rid = (int) $sr['rute_id'];
        $t   = trim((string) $sr['departure_time']);
        if ($t !== '') {
            $schedulesByRoute[$rid][] = $t;
        }
    }
    $stSch->close();

    // Tarif per rute
    $tariffsByRoute = [];
    $stTar = $db->prepare(
        "SELECT rt.rute_id,
                COALESCE(cv.name, 'Reguler') AS cat_name,
                COALESCE(cv.code, '') AS cat_code,
                rt.price,
                rt.seat_capacity,
                rt.note
           FROM rute_tariffs rt
           LEFT JOIN category_vehicles cv ON cv.id = rt.category_vehicle_id
          WHERE rt.company_id = ?
          ORDER BY rt.rute_id ASC, rt.sort_order ASC, rt.price ASC"
    );
    $stTar->bind_param('i', $cid);
    $stTar->execute();
    $resTar = $stTar->get_result();
    while ($tr = $resTar->fetch_assoc()) {
        $rid   = (int) $tr['rute_id'];
        $price = (float) ($tr['price'] ?? 0);
        if ($price <= 0) {
            continue;
        }
        $tariffsByRoute[$rid][] = [
            'category'      => trim((string) $tr['cat_name']),
            'code'          => trim((string) $tr['cat_code']),
            'price'         => $price,
            'price_text'    => $fmtPrice($price),
            'seat_capacity' => (int) ($tr['seat_capacity'] ?? 0),
            'note'          => trim((string) ($tr['note'] ?? '')),
        ];
    }
    $stTar->close();

    // Rute aktif (batas 300)
    $stRoutes = $db->prepare(
        'SELECT r.id, r.code, r.name, r.price, r.pickup_point_city_id,
                c1.name AS pickup_city, c2.name AS delivery_city
           FROM rutes r
           LEFT JOIN cities c1 ON c1.id = r.pickup_point_city_id
           LEFT JOIN cities c2 ON c2.id = r.delivery_point_city_id
          WHERE r.company_id = ? AND r.is_active = 1
          ORDER BY r.id ASC
          LIMIT 300'
    );
    $stRoutes->bind_param('i', $cid);
    $stRoutes->execute();
    $routeRows = $stRoutes->get_result()->fetch_all(MYSQLI_ASSOC);
    $stRoutes->close();

    $routesOut = [];
    foreach ($routeRows as $rr) {
        $rid         = (int) $rr['id'];
        $times       = array_values(array_unique($schedulesByRoute[$rid] ?? []));
        $tariffs     = $tariffsByRoute[$rid] ?? [];
        $basePrice   = (float) ($rr['price'] ?? 0);
        $pickupClean = $cleanCity($rr['pickup_city'] ?? '');
        $delivClean  = $cleanCity($rr['delivery_city'] ?? '');

        if ($pickupClean === '' || $delivClean === '') {
            $parts = preg_split('/\s*[-–→]+\s*/u', (string) $rr['name'], 2);
            if ($pickupClean === '' && !empty($parts[0])) {
                $pickupClean = trim($parts[0]);
            }
            if ($delivClean === '' && !empty($parts[1])) {
                $delivClean = trim($parts[1]);
            }
        }

        $minRegPrice = $basePrice;
        foreach ($tariffs as $tf) {
            if (stripos($tf['category'], 'Reguler') !== false || strtoupper($tf['code']) === 'REG') {
                $minRegPrice = (float) $tf['price'];
                break;
            }
        }
        if ($minRegPrice <= 0 && !empty($tariffs)) {
            $minRegPrice = (float) $tariffs[0]['price'];
        }

        $timeCount   = count($times);
        $timesPreview = $timeCount > 0
            ? implode(' • ', array_slice($times, 0, 5)) . ($timeCount > 5 ? " (+{$timeCount} jadwal)" : '')
            : 'Fleksibel / Konfirmasi Admin';

        $routesOut[] = [
            'id'             => $rid,
            'code'           => (string) $rr['code'],
            'name'           => (string) $rr['name'],
            'pickup_city_id' => (int) ($rr['pickup_point_city_id'] ?? 0),
            'pickup_city'    => $pickupClean,
            'delivery_city'  => $delivClean,
            'base_price'     => $minRegPrice,
            'price_text'     => $fmtPrice($minRegPrice),
            'times'          => $times,
            'time_count'     => $timeCount,
            'times_preview'  => $timesPreview,
            'times_badge'    => $timeCount > 0 ? "{$timeCount} Jadwal/Hari" : 'Setiap Hari',
            'tariffs'        => $tariffs,
        ];
    }

    $travelOut = [
        'origin_cities' => $originCities,
        'routes'        => $routesOut,
    ];
}

$fleetOut = ['total_units' => 0, 'groups' => [], 'categories' => []];
if ($type === 'all' || $type === 'fleet') {
    $stFleet = $db->prepare(
        "SELECT COALESCE(cv.name, v.vehicle_category) AS cat_name,
                v.vehicle_category,
                COALESCE(bv.name, '') AS brand_name,
                COALESCE(mu.name, '') AS model_name,
                COUNT(*) AS unit_count,
                MIN(COALESCE(NULLIF(v.seat, 0), 1)) AS min_seat,
                MAX(COALESCE(NULLIF(v.seat, 0), 1)) AS max_seat,
                MAX(v.production_year) AS max_year
           FROM vehicles v
           LEFT JOIN category_vehicles cv ON cv.id = v.category_vehicle_id
           LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
           LEFT JOIN model_units mu ON mu.id = v.model_unit_id
          WHERE v.company_id = ? AND v.is_active = 1
          GROUP BY cat_name, v.vehicle_category, brand_name, model_name
          ORDER BY max_seat DESC, unit_count DESC, cat_name ASC"
    );
    $stFleet->bind_param('i', $cid);
    $stFleet->execute();
    $fRows = $stFleet->get_result()->fetch_all(MYSQLI_ASSOC);
    $stFleet->close();

    $suggestFacilities = static function (string $vCat): string {
        $low = strtolower($vCat);
        if (str_contains($low, 'big bus') || str_contains($low, 'medium bus')) {
            return 'Full AC • Reclining Seat • Karaoke & TV LED • USB Charger • Bagasi Luas';
        }
        return 'Full AC • Reclining Seat • Audio/Charger • Driver Ramah • Door to Door';
    };

    $totalUnits = 0;
    $groups     = [];
    $catMap     = [];

    foreach ($fRows as $fr) {
        $catName  = trim((string) ($fr['cat_name'] ?: $fr['vehicle_category']));
        $vCat     = trim((string) ($fr['vehicle_category'] ?: $catName));
        $brand    = trim((string) $fr['brand_name']);
        $model    = trim((string) $fr['model_name']);
        $uCnt     = (int) $fr['unit_count'];
        $minSeat  = (int) $fr['min_seat'];
        $maxSeat  = (int) $fr['max_seat'];
        $maxYear  = (int) ($fr['max_year'] ?? 0);

        $totalUnits += $uCnt;
        $seatLabel = $minSeat === $maxSeat ? "{$maxSeat} Seat" : "{$minSeat}–{$maxSeat} Seat";
        $specTitle = trim(($brand !== '' && $model !== '' && stripos($model, $brand) === false)
            ? "{$brand} {$model}"
            : ($model !== '' ? $model : $brand));

        $groups[] = [
            'key'              => md5("{$catName}|{$vCat}|{$brand}|{$model}"),
            'cat_name'         => $catName,
            'vehicle_category' => $vCat,
            'brand_name'       => $brand,
            'model_name'       => $model,
            'display_name'     => $specTitle !== '' ? "{$catName} — {$specTitle}" : $catName,
            'short_label'      => $specTitle !== '' ? "{$catName} {$specTitle}" : $catName,
            'unit_count'       => $uCnt,
            'min_seat'         => $minSeat,
            'max_seat'         => $maxSeat,
            'seat_label'       => $seatLabel,
            'max_year'         => $maxYear,
            'facilities'       => $suggestFacilities($vCat),
        ];

        if (!isset($catMap[$catName])) {
            $catMap[$catName] = [
                'cat_name'         => $catName,
                'vehicle_category' => $vCat,
                'unit_count'       => 0,
                'min_seat'         => $minSeat,
                'max_seat'         => $maxSeat,
                'facilities'       => $suggestFacilities($vCat),
            ];
        }
        $catMap[$catName]['unit_count'] += $uCnt;
        $catMap[$catName]['min_seat']    = min($catMap[$catName]['min_seat'], $minSeat);
        $catMap[$catName]['max_seat']    = max($catMap[$catName]['max_seat'], $maxSeat);
    }

    $categories = [];
    foreach ($catMap as $cm) {
        $cm['seat_label'] = $cm['min_seat'] === $cm['max_seat']
            ? "{$cm['max_seat']} Seat"
            : "{$cm['min_seat']}–{$cm['max_seat']} Seat";
        $categories[] = $cm;
    }

    $fleetOut = [
        'total_units' => $totalUnits,
        'groups'      => $groups,
        'categories'  => $categories,
    ];
}

echo json_encode([
    'ok'         => true,
    'company_id' => $cid,
    'travel'     => $travelOut,
    'fleet'      => $fleetOut,
]);
