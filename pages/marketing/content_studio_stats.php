<?php
/**
 * Endpoint statistik peserta/pesanan untuk Studio Konten (`content_studio.php`).
 * Mengembalikan jumlah peserta Wisata, Travel, & Rental pada rentang tanggal terpilih
 * untuk perusahaan aktif (tanpa menyentuh pesanan berstatus 'cancelled').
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

// Default rentang: Senin–Minggu minggu lalu
$lastMonTs = strtotime('monday last week');
$defFrom   = date('Y-m-d', $lastMonTs);
$defTo     = date('Y-m-d', strtotime('+6 days', $lastMonTs));

$from = trim((string) ($_GET['from'] ?? ''));
$to   = trim((string) ($_GET['to'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $from = $defFrom;
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $to = $defTo;
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$source = trim((string) ($_GET['source'] ?? 'all'));
if (!in_array($source, ['all', 'tour', 'travel', 'rental'], true)) {
    $source = 'all';
}

$db = db();
$whereCid = $cid > 0 ? 'b.company_id = ?' : '1=1';

$tourCnt = 0;
$tourPax = 0;
if ($source === 'all' || $source === 'tour') {
    $sql = "SELECT COUNT(*) AS cnt,
                   COALESCE(SUM(GREATEST(1, COALESCE(b.pax_count, 1))), 0) AS pax
              FROM tour_bookings b
             WHERE {$whereCid}
               AND b.date BETWEEN ? AND ?
               AND COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'tour' AND h.booking_id = b.id ORDER BY h.changed_at DESC, h.id DESC LIMIT 1), '') != 'cancelled'";
    $st = $db->prepare($sql);
    if ($cid > 0) {
        $st->bind_param('iss', $cid, $from, $to);
    } else {
        $st->bind_param('ss', $from, $to);
    }
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    $tourCnt = (int) ($r['cnt'] ?? 0);
    $tourPax = (int) ($r['pax'] ?? 0);
}

$travelCnt = 0;
$travelPax = 0;
if ($source === 'all' || $source === 'travel') {
    $sql = "SELECT COUNT(*) AS cnt,
                   COALESCE(SUM(GREATEST(1, (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.booking_type = 'travel' AND bp.booking_id = b.id))), 0) AS pax
              FROM travel_ticket_bookings b
             WHERE {$whereCid}
               AND b.date BETWEEN ? AND ?
               AND COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'travel' AND h.booking_id = b.id ORDER BY h.changed_at DESC, h.id DESC LIMIT 1), '') != 'cancelled'";
    $st = $db->prepare($sql);
    if ($cid > 0) {
        $st->bind_param('iss', $cid, $from, $to);
    } else {
        $st->bind_param('ss', $from, $to);
    }
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    $travelCnt = (int) ($r['cnt'] ?? 0);
    $travelPax = (int) ($r['pax'] ?? 0);
}

$rentalCnt = 0;
if ($source === 'all' || $source === 'rental') {
    $sql = "SELECT COUNT(*) AS cnt
              FROM rental_car_bookings b
             WHERE {$whereCid}
               AND COALESCE(b.start_date, b.date) BETWEEN ? AND ?
               AND COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'rental' AND h.booking_id = b.id ORDER BY h.changed_at DESC, h.id DESC LIMIT 1), '') != 'cancelled'";
    $st = $db->prepare($sql);
    if ($cid > 0) {
        $st->bind_param('iss', $cid, $from, $to);
    } else {
        $st->bind_param('ss', $from, $to);
    }
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    $rentalCnt = (int) ($r['cnt'] ?? 0);
}

$totalCount = match ($source) {
    'tour'   => $tourPax,
    'travel' => $travelPax,
    'rental' => $rentalCnt,
    default  => $tourPax + $travelPax + $rentalCnt,
};

if ($totalCount >= 100) {
    $suggested = (floor($totalCount / 10) * 10) . '+';
} elseif ($totalCount >= 10) {
    $suggested = (floor($totalCount / 5) * 5) . '+';
} else {
    $suggested = (string) $totalCount;
}

$suggestedUnit = match ($source) {
    'tour'   => 'Peserta',
    'travel' => 'Penumpang',
    'rental' => 'Trip Bus',
    default  => ($rentalCnt > 0 && $tourPax === 0 && $travelPax === 0)
        ? 'Trip Bus'
        : ($travelPax > $tourPax ? 'Penumpang' : 'Peserta'),
};

echo json_encode([
    'ok'             => true,
    'company_id'     => $cid,
    'from'           => $from,
    'to'             => $to,
    'source'         => $source,
    'tour_cnt'       => $tourCnt,
    'tour_pax'       => $tourPax,
    'travel_cnt'     => $travelCnt,
    'travel_pax'     => $travelPax,
    'rental_cnt'     => $rentalCnt,
    'total_count'    => $totalCount,
    'suggested_plus' => $suggested,
    'suggested_unit' => $suggestedUnit,
]);
