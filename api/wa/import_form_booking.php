<?php
/**
 * B4: 1-Klik "Simpan ke Booking Travel" langsung dari pesan Form Pemesanan di Inbox WA (termasuk grup operasional).
 * Mendukung `action=preview` (parse + geo resolve + cek duplikat) dan `action=commit` (simpan via booking_create).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('travel.manage');
require_once __DIR__ . '/../../includes/wa_omni.php';
require_once __DIR__ . '/../../includes/bot_auth.php';
require_once __DIR__ . '/../../includes/bot_staff_booking.php';
require_once __DIR__ . '/../../includes/booking_service.php';
require_once __DIR__ . '/../../includes/ai.php';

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

$action = trim((string) ($_POST['action'] ?? 'preview'));
$convId = (int) ($_POST['conv_id'] ?? 0);
$msgId  = (int) ($_POST['msg_id'] ?? 0);
if (!in_array($action, ['preview', 'resolve_geo', 'search_district', 'commit'], true) || $convId <= 0 || $msgId <= 0) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Parameter percakapan / pesan tidak valid.']);
    exit;
}

$db = db();
$stM = $db->prepare('SELECT wm.id, wm.conversation_id, wm.company_id, wm.session_id, wm.body, wm.msg_type, wm.wa_timestamp,
        wc.contact_name, wc.phone AS conv_phone, wc.is_group
    FROM wa_messages wm
    JOIN wa_conversations wc ON wc.id = wm.conversation_id
    WHERE wm.id = ? AND wm.conversation_id = ? LIMIT 1');
$stM->bind_param('ii', $msgId, $convId);
$stM->execute();
$msg = $stM->get_result()->fetch_assoc();
$stM->close();

if (!$msg || ($msg['msg_type'] ?? '') === 'deleted' || trim((string) ($msg['body'] ?? '')) === '') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Pesan teks tidak ditemukan pada percakapan ini.']);
    exit;
}

try {
    wa_omni_assert_session_access((int) $msg['session_id'], false);
    $cid = (int) $msg['company_id'];
    assert_company_access($cid);
} catch (Throwable $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

if (session_status() === PHP_SESSION_ACTIVE) {
    $auditUser = (string) ($_SESSION['username'] ?? 'cs-wa');
    session_write_close();
} else {
    $auditUser = (string) ($_SESSION['username'] ?? 'cs-wa');
}

$msgDate = !empty($msg['wa_timestamp']) ? date('Y-m-d', strtotime((string) $msg['wa_timestamp'])) : date('Y-m-d');
$fallbackUrl = APP_URL . '/pages/travel/bookings/form.php';

/** Helper lookup kategori layanan armada di perusahaan target. */
$resolveCategory = static function (mysqli $db, int $cid, string $codeHint): ?array {
    $cleanCode = strtoupper(trim($codeHint)) ?: 'REG';
    $st = $db->prepare("SELECT id, code, name FROM category_vehicles
        WHERE company_id = ? AND is_active = 1
        ORDER BY (CASE WHEN UPPER(code) = ? THEN 0 WHEN UPPER(code) = 'REG' THEN 1 ELSE 2 END), id ASC
        LIMIT 1");
    $st->bind_param('is', $cid, $cleanCode);
    $st->execute();
    $cat = $st->get_result()->fetch_assoc();
    $st->close();
    return $cat ?: null;
};

/** Helper lookup detail lengkap kecamatan -> kota -> provinsi berdasarkan district_id. */
$loadDistrictFull = static function (mysqli $db, int $distId): ?array {
    if ($distId <= 0) {
        return null;
    }
    $st = $db->prepare('SELECT d.id AS district_id, d.name AS district_name,
            d.city_id, c.name AS city_name, COALESCE(d.province_id, c.province_id, 0) AS province_id
        FROM districts d
        JOIN cities c ON c.id = d.city_id
        WHERE d.id = ? LIMIT 1');
    $st->bind_param('i', $distId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return null;
    }
    return [
        'district_id'   => (int) $row['district_id'],
        'city_id'       => (int) $row['city_id'],
        'province_id'   => (int) $row['province_id'],
        'district_name' => (string) $row['district_name'],
        'city_name'     => (string) $row['city_name'],
    ];
};

if ($action === 'search_district') {
    $q = trim((string) (preg_replace('/\s+/', ' ', (string) ($_POST['q'] ?? '')) ?? ''));
    if (mb_strlen($q, 'UTF-8') < 2) {
        echo json_encode(['ok' => true, 'items' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $tokens = array_values(array_filter(
        array_slice(preg_split('/[\s,]+/u', $q) ?: [], 0, 4),
        static fn(string $t): bool => $t !== ''
    ));
    if (!$tokens) {
        echo json_encode(['ok' => true, 'items' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $whereParts = [];
    $types      = '';
    $params     = [];
    foreach ($tokens as $tok) {
        $whereParts[] = "CONCAT_WS(' ', d.name, c.name, COALESCE(p.name, '')) LIKE ?";
        $types       .= 's';
        $params[]     = '%' . $tok . '%';
    }
    $likePrefix = $q . '%';
    $types     .= 'is';
    $params[]   = $cid;
    $params[]   = $likePrefix;

    $sql = "SELECT d.id, d.name AS district_name, c.name AS city_name, COALESCE(p.name, '') AS province_name,
                EXISTS(SELECT 1 FROM rutes r WHERE r.company_id = ? AND r.is_active = 1
                       AND (r.pickup_point_city_id = c.id OR r.delivery_point_city_id = c.id)) AS in_rute
            FROM districts d
            JOIN cities c ON c.id = d.city_id
            LEFT JOIN provinces p ON p.id = COALESCE(d.province_id, c.province_id)
            WHERE " . implode(' AND ', $whereParts) . "
            ORDER BY in_rute DESC, (d.name LIKE ?) DESC, d.name ASC
            LIMIT 15";

    // Urutan parameter placeholder: in_rute ($cid) di SELECT dulu -> WHERE tokens -> ORDER BY prefix
    $typesOrdered  = 'i' . str_repeat('s', count($tokens)) . 's';
    $paramsOrdered = [$cid];
    foreach ($tokens as $tok) {
        $paramsOrdered[] = '%' . $tok . '%';
    }
    $paramsOrdered[] = $likePrefix;

    $st = $db->prepare($sql);
    $st->bind_param($typesOrdered, ...$paramsOrdered);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $items = [];
    foreach ($rows as $row) {
        $dist = trim((string) ($row['district_name'] ?? ''));
        $city = trim((string) ($row['city_name'] ?? ''));
        $prov = trim((string) ($row['province_name'] ?? ''));
        $items[] = [
            'id'            => (int) $row['id'],
            'district_name' => $dist,
            'city_name'     => $city,
            'province_name' => $prov,
            'label'         => implode(', ', array_filter([$dist, $city])),
        ];
    }

    echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'resolve_geo') {
    $pkAddr = trim((string) ($_POST['pickup_address'] ?? ''));
    $dlAddr = trim((string) ($_POST['delivery_address'] ?? ''));
    $pkGeo  = $pkAddr !== '' ? bot_staff_resolve_address_geo($db, $pkAddr, $cid) : ['district_id' => 0, 'city_id' => 0, 'province_id' => 0, 'district_name' => '', 'city_name' => ''];
    $dlGeo  = $dlAddr !== '' ? bot_staff_resolve_address_geo($db, $dlAddr, $cid) : ['district_id' => 0, 'city_id' => 0, 'province_id' => 0, 'district_name' => '', 'city_name' => ''];
    $missing = [];
    if (empty($pkGeo['district_id'])) $missing[] = 'Kecamatan titik jemput (tambahkan nama kecamatan/kota)';
    if (empty($dlGeo['district_id'])) $missing[] = 'Kecamatan titik tujuan (tambahkan nama kecamatan/kota)';
    $pkLabel = implode(', ', array_filter([(string) ($pkGeo['district_name'] ?? ''), (string) ($pkGeo['city_name'] ?? '')]));
    $dlLabel = implode(', ', array_filter([(string) ($dlGeo['district_name'] ?? ''), (string) ($dlGeo['city_name'] ?? '')]));
    echo json_encode([
        'ok'                 => true,
        'pickup_dist_id'     => (int) ($pkGeo['district_id'] ?? 0),
        'pickup_geo_label'   => $pkLabel,
        'delivery_dist_id'   => (int) ($dlGeo['district_id'] ?? 0),
        'delivery_geo_label' => $dlLabel,
        'missing'            => $missing,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'preview') {
    $parsed = bot_staff_parse_form_text($db, $cid, (string) $msg['body'], 'travel', true, $msgDate);
    if (($parsed['date'] ?? '') === '') {
        $parsed['date'] = $msgDate;
    }
    if (($parsed['time'] ?? '') === '') {
        $parsed['time'] = '08:00:00';
    }
    // Fallback identitas kontak 1-on-1 bila form tidak mencantumkan nama / HP lengkap
    $isGrp = !empty($msg['is_group']);
    if (!$isGrp) {
        if (trim((string) ($parsed['passenger_phone'] ?? '')) === '' && trim((string) ($msg['conv_phone'] ?? '')) !== '') {
            $parsed['passenger_phone'] = (string) $msg['conv_phone'];
        }
        $cName = trim((string) ($msg['contact_name'] ?? ''));
        if (trim((string) ($parsed['passenger_name'] ?? '')) === '' && $cName !== '' && !preg_match('/^\+?\d{8,}$/', $cName)) {
            $parsed['passenger_name'] = $cName;
        }
    }
    $pkAddr = trim((string) ($parsed['pickup_address'] ?? ''));
    $dlAddr = trim((string) ($parsed['delivery_address'] ?? ''));
    $pkGeo  = $pkAddr !== '' ? bot_staff_resolve_address_geo($db, $pkAddr, $cid) : ['district_id' => 0, 'city_id' => 0, 'province_id' => 0, 'district_name' => '', 'city_name' => ''];
    $dlGeo  = $dlAddr !== '' ? bot_staff_resolve_address_geo($db, $dlAddr, $cid) : ['district_id' => 0, 'city_id' => 0, 'province_id' => 0, 'district_name' => '', 'city_name' => ''];

    $catRow = $resolveCategory($db, $cid, (string) ($parsed['service_category_hint'] ?? 'REG'));
    $catId  = $catRow ? (int) $catRow['id'] : null;
    $catCode = $catRow ? (string) $catRow['code'] : (string) ($parsed['service_category_hint'] ?? 'REG');

    $price = (float) ($parsed['total_price'] ?? 0);
    if ($price <= 0 && !empty($pkGeo['city_id']) && !empty($dlGeo['city_id'])) {
        $route = bot_staff_match_route($db, $cid, (int) $pkGeo['city_id'], (int) $dlGeo['city_id'], $catId);
        if ($route && (float) ($route['base_fare'] ?? 0) > 0) {
            $seats = max(1, (int) ($parsed['seats'] ?? 1));
            $price = (float) $route['base_fare'] * ($catCode === 'REG' ? $seats : 1);
        }
    }

    // Cek kandidat duplikasi bila passenger & tanggal sudah terbaca
    $dupInfo = null;
    $paxPhone = trim((string) ($parsed['passenger_phone'] ?? ''));
    $paxName  = trim((string) ($parsed['passenger_name'] ?? ''));
    if ($paxPhone !== '' || $paxName !== '') {
        $pNorm = $paxPhone !== '' ? (bot_normalize_phone($paxPhone) ?? '') : '';
        $foundPaxId = 0;
        if ($pNorm !== '') {
            $stP = $db->prepare('SELECT id FROM passengers WHERE company_id = ? AND phone_number = ? LIMIT 1');
            $stP->bind_param('is', $cid, $pNorm);
            $stP->execute();
            $foundPaxId = (int) ($stP->get_result()->fetch_column() ?: 0);
            $stP->close();
        }
        if ($foundPaxId <= 0 && $paxName !== '') {
            $stP = $db->prepare('SELECT id FROM passengers WHERE company_id = ? AND LOWER(name) = LOWER(?) LIMIT 1');
            $stP->bind_param('is', $cid, $paxName);
            $stP->execute();
            $foundPaxId = (int) ($stP->get_result()->fetch_column() ?: 0);
            $stP->close();
        }
        if ($foundPaxId > 0) {
            $dupRow = bot_staff_check_duplicate($db, $cid, 'travel', $foundPaxId, (string) $parsed['date'], (string) $parsed['time']);
            if ($dupRow) {
                $dupInfo = [
                    'id'              => (int) $dupRow['id'],
                    'document_number' => (string) $dupRow['document_number'],
                    'date'            => (string) $dupRow['date'],
                    'time'            => substr((string) $dupRow['time'], 0, 5),
                    'status'          => (string) $dupRow['booking_status'],
                    'detail_url'      => APP_URL . '/pages/travel/bookings/detail.php?id=' . (int) $dupRow['id'],
                ];
            }
        }
    }

    $missing = [];
    if ($paxName === '' && $paxPhone === '') $missing[] = 'Nama atau No. HP penumpang';
    if (empty($pkGeo['district_id'])) $missing[] = 'Kecamatan titik jemput (lengkapi alamat dengan nama kecamatan/kota)';
    if (empty($dlGeo['district_id'])) $missing[] = 'Kecamatan titik tujuan (lengkapi alamat dengan nama kecamatan/kota)';

    $pkLabel = implode(', ', array_filter([(string) ($pkGeo['district_name'] ?? ''), (string) ($pkGeo['city_name'] ?? '')]));
    $dlLabel = implode(', ', array_filter([(string) ($dlGeo['district_name'] ?? ''), (string) ($dlGeo['city_name'] ?? '')]));

    $baggageTxt = trim((string) ($parsed['baggage'] ?? ''));
    $noteTxt    = trim((string) ($parsed['note'] ?? ''));
    $noteMerged = implode(' | ', array_filter([
        $baggageTxt !== '' ? ('Barang bawaan: ' . $baggageTxt) : '',
        $noteTxt,
    ]));

    echo json_encode([
        'ok' => true,
        'parsed' => [
            'passenger_name'     => $paxName,
            'passenger_phone'    => $paxPhone,
            'date'               => (string) $parsed['date'],
            'time'               => substr((string) $parsed['time'], 0, 5),
            'seats'              => max(1, (int) ($parsed['seats'] ?? 1)),
            'category_code'      => $catCode,
            'pickup_address'     => $pkAddr,
            'delivery_address'   => $dlAddr,
            'pickup_dist_id'     => (int) ($pkGeo['district_id'] ?? 0),
            'pickup_geo_label'   => $pkLabel,
            'delivery_dist_id'   => (int) ($dlGeo['district_id'] ?? 0),
            'delivery_geo_label' => $dlLabel,
            'total_price'        => round($price, 0),
            'baggage'            => $baggageTxt,
            'note'               => $noteMerged,
        ],
        'raw_body'          => trim((string) $msg['body']),
        'duplicate'         => $dupInfo,
        'missing'           => $missing,
        'fallback_form_url' => $fallbackUrl,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// --- action === 'commit' ---
$paxName  = trim((string) ($_POST['passenger_name'] ?? ''));
$paxPhone = trim((string) ($_POST['passenger_phone'] ?? ''));
$date     = trim((string) ($_POST['date'] ?? ''));
$timeRaw  = trim((string) ($_POST['time'] ?? '08:00'));
$seats    = max(1, min(20, (int) ($_POST['seats'] ?? 1)));
$catCode  = strtoupper(trim((string) ($_POST['category_code'] ?? 'REG'))) ?: 'REG';
$pkAddr    = trim((string) ($_POST['pickup_address'] ?? ''));
$dlAddr    = trim((string) ($_POST['delivery_address'] ?? ''));
$pkDistIn  = (int) ($_POST['pickup_district_id'] ?? 0);
$dlDistIn  = (int) ($_POST['delivery_district_id'] ?? 0);
$price     = max(0.0, (float) ($_POST['total_price'] ?? 0));
$note      = trim((string) ($_POST['note'] ?? ''));
$forceDup  = !empty($_POST['force_duplicate']);

if ($paxName === '' && $paxPhone === '') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Nama atau No. HP penumpang wajib diisi.', 'fallback_form_url' => $fallbackUrl]);
    exit;
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Tanggal berangkat harus berformat YYYY-MM-DD.', 'fallback_form_url' => $fallbackUrl]);
    exit;
}
$time = preg_match('/^\d{1,2}:\d{2}/', $timeRaw, $tm)
    ? sprintf('%02d:%02d:00', min(23, (int) explode(':', $tm[0])[0]), min(59, (int) explode(':', $tm[0])[1]))
    : '08:00:00';

$pkGeo = $pkDistIn > 0 ? $loadDistrictFull($db, $pkDistIn) : null;
if ($pkGeo === null) {
    $pkGeo = $pkAddr !== '' ? bot_staff_resolve_address_geo($db, $pkAddr, $cid) : ['district_id' => 0, 'city_id' => 0, 'province_id' => 0];
}
$dlGeo = $dlDistIn > 0 ? $loadDistrictFull($db, $dlDistIn) : null;
if ($dlGeo === null) {
    $dlGeo = $dlAddr !== '' ? bot_staff_resolve_address_geo($db, $dlAddr, $cid) : ['district_id' => 0, 'city_id' => 0, 'province_id' => 0];
}

if (empty($pkGeo['district_id']) || empty($dlGeo['district_id'])) {
    http_response_code(422);
    $miss = [];
    if (empty($pkGeo['district_id'])) $miss[] = 'Alamat Jemput (tambahkan nama kecamatan/kota)';
    if (empty($dlGeo['district_id'])) $miss[] = 'Alamat Tujuan (tambahkan nama kecamatan/kota)';
    echo json_encode([
        'ok'                => false,
        'error'             => 'Wilayah kecamatan belum terdeteksi untuk: ' . implode(' & ', $miss) . '.',
        'fallback_form_url' => $fallbackUrl,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $pax = bot_staff_ensure_passenger_flexible($db, $cid, $paxPhone !== '' ? $paxPhone : null, $paxName, $auditUser);
    $paxId = (int) $pax['id'];

    if (!$forceDup) {
        $dupRow = bot_staff_check_duplicate($db, $cid, 'travel', $paxId, $date, $time);
        if ($dupRow) {
            http_response_code(409);
            echo json_encode([
                'ok'        => false,
                'duplicate' => [
                    'id'              => (int) $dupRow['id'],
                    'document_number' => (string) $dupRow['document_number'],
                    'date'            => (string) $dupRow['date'],
                    'time'            => substr((string) $dupRow['time'], 0, 5),
                    'status'          => (string) $dupRow['booking_status'],
                    'detail_url'      => APP_URL . '/pages/travel/bookings/detail.php?id=' . (int) $dupRow['id'],
                ],
                'error'     => 'Ditemukan pemesanan aktif yang mirip pada tanggal & jam tersebut (#' . $dupRow['document_number'] . '). Centang "Tetap simpan walau mirip" jika memang pesanan berbeda.',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }

    $stBr = $db->prepare('SELECT id FROM branches WHERE company_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1');
    $stBr->bind_param('i', $cid);
    $stBr->execute();
    $branchId = (int) ($stBr->get_result()->fetch_column() ?: 0);
    $stBr->close();
    if ($branchId <= 0) {
        $stBr2 = $db->prepare('SELECT id FROM branches WHERE company_id = ? ORDER BY id ASC LIMIT 1');
        $stBr2->bind_param('i', $cid);
        $stBr2->execute();
        $branchId = (int) ($stBr2->get_result()->fetch_column() ?: 0);
        $stBr2->close();
    }
    if ($branchId <= 0) {
        throw new RuntimeException('Perusahaan belum memiliki cabang operasional aktif.');
    }

    $catRow = $resolveCategory($db, $cid, $catCode);
    $catId  = $catRow ? (int) $catRow['id'] : null;

    $noteFull = trim($note . ($seats > 1 ? ($note !== '' ? ' | ' : '') . "Kursi: {$seats}" : '') . ' [Import Chat WA]');
    $created = booking_create('travel', [
        'company_id'                 => $cid,
        'branch_id'                  => $branchId,
        'date'                       => $date,
        'time'                       => $time,
        'pickup_address'             => $pkAddr,
        'pickup_point_province_id'   => (int) ($pkGeo['province_id'] ?? 0) ?: null,
        'pickup_point_city_id'       => (int) ($pkGeo['city_id'] ?? 0) ?: null,
        'pickup_point_district_id'   => (int) $pkGeo['district_id'],
        'delivery_address'           => $dlAddr,
        'delivery_point_province_id' => (int) ($dlGeo['province_id'] ?? 0) ?: null,
        'delivery_point_city_id'     => (int) ($dlGeo['city_id'] ?? 0) ?: null,
        'delivery_point_district_id' => (int) $dlGeo['district_id'],
        'total_price'                => $price,
        'category_vehicle_id'        => $catId,
        'vehicle_id'                 => null,
        'passenger_id'               => $paxId,
        'passenger_ids'              => [$paxId],
        'note'                       => $noteFull,
        'created_user'               => $auditUser,
    ]);

    $newId  = (int) $created['id'];
    $newDoc = (string) $created['document_number'];
    if ($price > 0) {
        booking_change_status('travel', $newId, $cid, 'scheduled', 'Diimpor langsung dari Form WA Inbox', $auditUser);
    }

    audit('booking.travel.import_wa', "Import form WA msg #{$msgId} -> Travel #{$newDoc}");

    echo json_encode([
        'ok'              => true,
        'booking_id'      => $newId,
        'document_number' => $newDoc,
        'detail_url'      => APP_URL . '/pages/travel/bookings/detail.php?id=' . $newId,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(422);
    echo json_encode([
        'ok'                => false,
        'error'             => $e->getMessage(),
        'fallback_form_url' => $fallbackUrl,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
