<?php
/**
 * Katalog cepat Rute Travel, Jadwal Paket Wisata & Armada PO Bus untuk disisipkan ke composer Inbox WA.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

wa_omni_ensure_schema();
$db     = db();
$convId = (int) ($_GET['conv_id'] ?? 0);
$cid    = (int) (active_company_id() ?? 0);

if ($convId > 0) {
    $stC = $db->prepare('SELECT company_id, session_id FROM wa_conversations WHERE id = ? LIMIT 1');
    $stC->bind_param('i', $convId);
    $stC->execute();
    $conv = $stC->get_result()->fetch_assoc();
    $stC->close();
    if ($conv) {
        try {
            wa_omni_assert_session_access((int) $conv['session_id'], false);
            $cid = (int) $conv['company_id'];
        } catch (Throwable $e) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            exit;
        }
    }
}

if ($cid <= 0) {
    $reqCid = (int) ($_GET['company_id'] ?? 0);
    if (is_super_admin() && $reqCid > 0) {
        $cid = $reqCid;
    } else {
        $comps = accessible_companies();
        $cid   = !empty($comps) ? (int) $comps[0]['id'] : 0;
    }
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if ($cid <= 0) {
    echo json_encode(['ok' => true, 'company_id' => 0, 'travel' => [], 'tour' => [], 'fleet' => []]);
    exit;
}

$fmtRp = static function (float $amt): string {
    return $amt > 0 ? ('Rp ' . number_format($amt, 0, ',', '.')) : 'Hubungi Admin';
};

// 1. Travel Rutes + Tariffs + Schedules (top 40 aktif)
$schedulesByRoute = [];
$stSch = $db->prepare('SELECT rute_id, departure_time FROM rute_schedules WHERE company_id = ? ORDER BY rute_id ASC, departure_time ASC');
$stSch->bind_param('i', $cid);
$stSch->execute();
foreach ($stSch->get_result()->fetch_all(MYSQLI_ASSOC) as $sr) {
    $rid = (int) $sr['rute_id'];
    $t   = trim((string) $sr['departure_time']);
    if ($t !== '') {
        $schedulesByRoute[$rid][] = substr($t, 0, 5);
    }
}
$stSch->close();

$tariffsByRoute = [];
$stTar = $db->prepare("SELECT rt.rute_id, COALESCE(cv.name, 'Reguler') AS cat_name, rt.price, rt.seat_capacity
    FROM rute_tariffs rt
    LEFT JOIN category_vehicles cv ON cv.id = rt.category_vehicle_id
    WHERE rt.company_id = ?
    ORDER BY rt.rute_id ASC, rt.sort_order ASC, rt.price ASC");
$stTar->bind_param('i', $cid);
$stTar->execute();
foreach ($stTar->get_result()->fetch_all(MYSQLI_ASSOC) as $tr) {
    $rid = (int) $tr['rute_id'];
    $p   = (float) ($tr['price'] ?? 0);
    if ($p > 0) {
        $tariffsByRoute[$rid][] = [
            'category' => trim((string) $tr['cat_name']),
            'price'    => $p,
            'seat'     => (int) ($tr['seat_capacity'] ?? 0),
        ];
    }
}
$stTar->close();

$stR = $db->prepare('SELECT id, code, name, price FROM rutes WHERE company_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 50');
$stR->bind_param('i', $cid);
$stR->execute();
$rRows = $stR->get_result()->fetch_all(MYSQLI_ASSOC);
$stR->close();

$travelList = [];
foreach ($rRows as $rr) {
    $rid   = (int) $rr['id'];
    $times = array_values(array_unique($schedulesByRoute[$rid] ?? []));
    $tars  = $tariffsByRoute[$rid] ?? [];
    $baseP = (float) ($rr['price'] ?? 0);
    if (!empty($tars)) {
        $baseP = (float) $tars[0]['price'];
    }
    $tarLines = [];
    foreach (array_slice($tars, 0, 4) as $tf) {
        $tarLines[] = "• {$tf['category']}: *" . $fmtRp((float) $tf['price']) . '*' . ($tf['seat'] > 0 ? " ({$tf['seat']} seat)" : '');
    }
    if (!$tarLines && $baseP > 0) {
        $tarLines[] = "• Reguler: *" . $fmtRp($baseP) . '* / seat';
    }
    $jamTxt = $times ? implode(', ', array_slice($times, 0, 8)) . (count($times) > 8 ? ' (+jadwal lain)' : '') : 'Berangkat Setiap Hari (konfirmasi admin)';
    $snippet = "*INFO TRAVEL — {$rr['name']}*\n"
        . ($tarLines ? implode("\n", $tarLines) . "\n" : '')
        . "🕒 Jadwal: {$jamTxt}\n"
        . "✅ Jemput antar alamat (Door to Door) via Tol\n\n"
        . "Mau pesan untuk tanggal berapa & berapa kursi Kak?";
    $travelList[] = [
        'id'       => $rid,
        'title'    => (string) $rr['name'],
        'subtitle' => $fmtRp($baseP) . ' • ' . ($times ? count($times) . ' jadwal/hari' : 'Setiap hari'),
        'snippet'  => $snippet,
    ];
}

// 2. Paket Wisata + Jadwal Open Trip + Opsi Kapal
$monthsId = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Agu',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];
$fmtRange = static function (string $s, string $e) use ($monthsId): string {
    $t1 = strtotime($s);
    if (!$t1) return $s;
    $t2 = $e !== '' ? strtotime($e) : $t1;
    if (!$t2 || $t2 < $t1) $t2 = $t1;
    $d1 = date('d', $t1); $d2 = date('d', $t2);
    $m1 = $monthsId[(int) date('n', $t1)] ?? date('M', $t1);
    $m2 = $monthsId[(int) date('n', $t2)] ?? date('M', $t2);
    $y1 = date('Y', $t1);
    if ($s === $e || $e === '') return "{$d1} {$m1} {$y1}";
    if ($m1 === $m2) return "{$d1}–{$d2} {$m1} {$y1}";
    return "{$d1} {$m1}–{$d2} {$m2} {$y1}";
};

$tourList = [];
$chkTourTbl = $db->query("SHOW TABLES LIKE 'tour_packages'");
$hasTourTbl = $chkTourTbl && $chkTourTbl->num_rows > 0;
if ($chkTourTbl) {
    $chkTourTbl->close();
}
if ($hasTourTbl) {
    $stP = $db->prepare('SELECT id, name, trip_mode, destination, meeting_point, duration_days, duration_nights, open_trip_price
        FROM tour_packages WHERE company_id = ? AND is_active = 1 ORDER BY (trip_mode = \'open_trip\') DESC, id ASC LIMIT 30');
    $stP->bind_param('i', $cid);
    $stP->execute();
    $pkgs = $stP->get_result()->fetch_all(MYSQLI_ASSOC);
    $stP->close();

    $stTSch = $db->prepare("SELECT ts.start_date, ts.end_date, ts.quota_max, ts.price_per_pax_override, ts.status,
            COALESCE((SELECT SUM(GREATEST(1, COALESCE(tb.pax_count, 1))) FROM tour_bookings tb
              WHERE tb.schedule_id = ts.id
                AND COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'tour' AND h.booking_id = tb.id ORDER BY h.changed_at DESC, h.id DESC LIMIT 1), '') <> 'cancelled'), 0) AS booked_pax
        FROM tour_schedules ts
        WHERE ts.company_id = ? AND ts.package_id = ? AND ts.status <> 'cancelled' AND ts.start_date >= CURDATE()
        ORDER BY ts.start_date ASC LIMIT 5");

    foreach ($pkgs as $p) {
        $pid = (int) $p['id'];
        $baseP = (float) ($p['open_trip_price'] ?? 0);
        $stTSch->bind_param('ii', $cid, $pid);
        $stTSch->execute();
        $schRows = $stTSch->get_result()->fetch_all(MYSQLI_ASSOC);
        $schLines = [];
        foreach ($schRows as $sr) {
            $pp = $sr['price_per_pax_override'] !== null ? (float) $sr['price_per_pax_override'] : $baseP;
            $rem = max(0, (int) $sr['quota_max'] - (int) $sr['booked_pax']);
            $note = ($sr['status'] === 'full' || ($sr['quota_max'] > 0 && $rem === 0))
                ? 'Penuh'
                : ($sr['quota_max'] > 0 ? "Sisa {$rem} seat" : 'Tersedia');
            $schLines[] = "• " . $fmtRange((string) $sr['start_date'], (string) ($sr['end_date'] ?? '')) . " — " . $fmtRp($pp) . " ({$note})";
        }
        $durTxt = ((int) $p['duration_nights']) > 0 ? "{$p['duration_days']}H{$p['duration_nights']}M" : "{$p['duration_days']} Hari";
        $snippet = "*" . strtoupper((string) $p['name']) . " ({$durTxt})*\n"
            . ($baseP > 0 ? "💰 Harga Open Trip: *" . $fmtRp($baseP) . " / orang*\n" : '')
            . (!empty($p['meeting_point']) ? "📍 Meeting Point: {$p['meeting_point']}\n" : '')
            . ($schLines ? "\n📅 Jadwal Tersedia:\n" . implode("\n", $schLines) . "\n" : '')
            . "\nMau pilih tanggal berapa & untuk berapa orang Kak?";
        $tourList[] = [
            'id'       => $pid,
            'title'    => (string) $p['name'],
            'subtitle' => ($p['trip_mode'] === 'open_trip' ? 'Open Trip' : 'Private Trip') . ' • ' . ($baseP > 0 ? $fmtRp($baseP) : $durTxt),
            'snippet'  => $snippet,
        ];
    }
    $stTSch->close();
}

// 3. Armada / PO Bus
$fleetList = [];
$stF = $db->prepare("SELECT COALESCE(cv.name, v.vehicle_category) AS cat_name,
        COALESCE(bv.name, '') AS brand_name,
        COALESCE(mu.name, '') AS model_name,
        COUNT(*) AS unit_count,
        MIN(COALESCE(NULLIF(v.seat, 0), 1)) AS min_seat,
        MAX(COALESCE(NULLIF(v.seat, 0), 1)) AS max_seat
    FROM vehicles v
    LEFT JOIN category_vehicles cv ON cv.id = v.category_vehicle_id
    LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
    LEFT JOIN model_units mu ON mu.id = v.model_unit_id
    WHERE v.company_id = ? AND v.is_active = 1
    GROUP BY cat_name, brand_name, model_name
    ORDER BY max_seat DESC, unit_count DESC LIMIT 30");
$stF->bind_param('i', $cid);
$stF->execute();
foreach ($stF->get_result()->fetch_all(MYSQLI_ASSOC) as $idx => $fr) {
    $cat = trim((string) $fr['cat_name']);
    $mdl = trim((string) (($fr['brand_name'] && stripos((string) $fr['model_name'], (string) $fr['brand_name']) === false)
        ? ($fr['brand_name'] . ' ' . $fr['model_name'])
        : ($fr['model_name'] ?: $fr['brand_name'])));
    $title = $mdl !== '' ? "{$cat} — {$mdl}" : $cat;
    $seatTxt = ((int) $fr['min_seat'] === (int) $fr['max_seat'])
        ? "{$fr['max_seat']} Seat"
        : "{$fr['min_seat']}–{$fr['max_seat']} Seat";
    $isBus = stripos($cat, 'bus') !== false;
    $fac = $isBus
        ? 'Full AC • Reclining Seat • TV LED & Karaoke • USB Charger • Bagasi Luas'
        : 'Full AC • Reclining Seat • Charger • Driver Ramah & Berpengalaman';
    $snippet = "*INFO ARMADA — {$title}*\n"
        . "💺 Kapasitas: *{$seatTxt}* ({$fr['unit_count']} unit aktif)\n"
        . "✅ Fasilitas: {$fac}\n\n"
        . "Boleh info tanggal pakai, titik jemput & tujuan untuk cek ketersediaan & harga sewa terbaik ya Kak!";
    $fleetList[] = [
        'id'       => $idx + 1,
        'title'    => $title,
        'subtitle' => "{$seatTxt} • {$fr['unit_count']} Unit Ready",
        'snippet'  => $snippet,
    ];
}
$stF->close();

echo json_encode([
    'ok'         => true,
    'company_id' => $cid,
    'travel'     => $travelList,
    'tour'       => $tourList,
    'fleet'      => $fleetList,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
