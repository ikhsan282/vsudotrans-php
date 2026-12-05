<?php
/**
 * Sumber Query Terpadu: Laporan Pemasukan Harian & Laporan Pengeluaran Harian.
 *
 * Seluruh query di-scope lewat `report_scope('<alias>.company_id', $f)` dan memakai
 * pola batch flat (`IN (...)`) tanpa correlated `EXISTS` dalam `GROUP BY`.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/_query.php';

/**
 * Resolve mode pencatatan komisi & uang jalan trip:
 * - 'h1'       : trip berangkat besok (D+1), uang jalan cair hari ini (umumnya PO Bus / Rental)
 * - 'same_day' : trip berangkat hari ini (D) (umumnya Travel & Carter Harian)
 * - 'cash'     : hanya komisi & BBM yang benar-benar tercatat cair di Buku Kas tanggal D
 */
function daily_resolve_comm_mode(string $requested, array $f): string
{
    if (in_array($requested, ['h1', 'same_day', 'cash'], true)) {
        return $requested;
    }

    [$rw, $rwt, $rwp] = report_scope('company_id', $f);
    $rRow = report_run("SELECT COUNT(*) AS cnt FROM rental_car_bookings WHERE {$rw}", $rwt, $rwp);
    $tRow = report_run("SELECT COUNT(*) AS cnt FROM travel_ticket_bookings WHERE {$rw}", $rwt, $rwp);
    $rentalCnt = (int) ($rRow[0]['cnt'] ?? 0);
    $travelCnt = (int) ($tRow[0]['cnt'] ?? 0);

    return $rentalCnt > $travelCnt ? 'h1' : 'same_day';
}

/** Normalisasi filter URL untuk Laporan Pemasukan & Pengeluaran Harian. */
function daily_cash_filter(?array $in = null): array
{
    $src = $in ?? $_GET;
    $rawDate = trim((string) ($src['date'] ?? date('Y-m-d')));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) ? $rawDate : date('Y-m-d');

    $scope = company_filter_scope('company_id', $src);
    $fcid  = (int) ($scope['filter_company_id'] ?? 0);

    $bt = trim((string) ($src['booking_type'] ?? 'all'));
    if (!in_array($bt, ['all', 'rental', 'travel', 'tour'], true)) {
        $bt = 'all';
    }
    $btList = $bt === 'all' ? [] : [$bt];

    $commMode = trim((string) ($src['comm_mode'] ?? 'auto'));
    if (!in_array($commMode, ['auto', 'h1', 'same_day', 'cash'], true)) {
        $commMode = 'auto';
    }

    $f = [
        'date'              => $date,
        'prev_date'         => date('Y-m-d', strtotime($date . ' -1 day')),
        'next_date'         => date('Y-m-d', strtotime($date . ' +1 day')),
        'company_id'        => active_company_id(),
        'filter_company_id' => $fcid,
        'booking_type'      => $bt,
        'booking_types'     => $btList,
        'comm_mode'         => $commMode,
    ];
    $f['resolved_comm_mode'] = daily_resolve_comm_mode($commMode, $f);

    return $f;
}

/** URL query string untuk halaman / export harian. */
function daily_cash_query_params(array $f, array $extra = []): array
{
    $p = ['date' => $f['date']];
    if (is_super_admin() && (int) ($f['filter_company_id'] ?? 0) > 0) {
        $p['company_id'] = (int) $f['filter_company_id'];
    }
    if (!empty($f['booking_type']) && $f['booking_type'] !== 'all') {
        $p['booking_type'] = $f['booking_type'];
    }
    if (!empty($f['comm_mode']) && $f['comm_mode'] !== 'auto') {
        $p['comm_mode'] = $f['comm_mode'];
    }
    foreach ($extra as $k => $v) {
        if ($v === null || $v === '') {
            unset($p[$k]);
        } else {
            $p[$k] = $v;
        }
    }
    return $p;
}

/** Data perusahaan aktif untuk kop PDF & penamaan berkas (null bila gabungan lintas PT). */
function daily_company_info(array $f): ?array
{
    $cid = is_super_admin() ? (int) ($f['filter_company_id'] ?? 0) : (int) (active_company_id() ?? 0);
    if ($cid <= 0) {
        return null;
    }
    $rows = report_run('SELECT * FROM companies WHERE id = ? LIMIT 1', 'i', [$cid]);
    return $rows[0] ?? null;
}

/** Data URI logo aman untuk Dompdf (memerlukan ekstensi GD). */
function daily_company_logo_uri(?array $company, bool $forPdf = true): string
{
    if (!$company || empty($company['logo'])) {
        return '';
    }
    $path = (string) $company['logo'];
    if (!$forPdf) {
        return resolve_asset_url($path);
    }
    if (!extension_loaded('gd')) {
        return '';
    }
    return resolve_asset_data_uri($path);
}

/** Klasifikasi kanal bayar ('tunai' | 'transfer' | 'qris') dengan dukungan catatan migrasi lama. */
function daily_classify_pay_channel(?int $pmIsCash, ?string $pmCode, ?string $pmName, ?string $note, string $default = 'tunai'): string
{
    $haystack = strtolower(trim(($pmCode ?? '') . ' ' . ($pmName ?? '') . ' ' . ($note ?? '')));
    if (str_contains($haystack, 'qris')) {
        return 'qris';
    }
    if ($pmIsCash === 1) {
        return 'tunai';
    }
    if ($pmIsCash === 0) {
        return 'transfer';
    }
    $noteStr = (string) ($note ?? '');
    if (preg_match('/\b(tunai|cash)\b/i', $noteStr)) {
        return 'tunai';
    }
    if (preg_match('/\b(transfer|tf|bca|mandiri|bri|bni|va|bank|debit|kredit)\b/i', $noteStr)) {
        return 'transfer';
    }
    return in_array($default, ['tunai', 'transfer', 'qris'], true) ? $default : 'tunai';
}

/** Ekstrak nomor polisi (mis. B 7283 BGA) dari teks keterangan sparepart/pengeluaran. */
function daily_extract_plate(string $text): string
{
    if (preg_match('/\b([A-Z]{1,2}\s+\d{1,4}\s+[A-Z]{1,3})\b/', strtoupper($text), $m)) {
        return trim(preg_replace('/\s+/', ' ', $m[1]));
    }
    return '';
}

/** Format rentang tanggal trip ringkas ala PDF sistem (02-Des-2026 / 05-06 Des 2026). */
function daily_format_trip_date(?string $start, ?string $end = null): string
{
    $start = trim((string) $start);
    $end   = trim((string) $end);
    if ($start === '' || $start === '0000-00-00') {
        return '-';
    }
    $ts1 = strtotime($start);
    if ($ts1 === false) {
        return $start;
    }
    $ts2 = ($end !== '' && $end !== '0000-00-00') ? strtotime($end) : false;
    if ($ts2 === false || date('Y-m-d', $ts2) === date('Y-m-d', $ts1)) {
        return date('d-M-Y', $ts1);
    }
    if (date('Y-m', $ts1) === date('Y-m', $ts2)) {
        return date('d', $ts1) . '–' . date('d M Y', $ts2);
    }
    return date('d M Y', $ts1) . '–' . date('d M Y', $ts2);
}

/** Format tanggal singkat DD-MMM-YY untuk riwayat termin sempit. */
function daily_format_short_date(?string $date): string
{
    $date = trim((string) $date);
    if ($date === '' || $date === '0000-00-00') {
        return '-';
    }
    $ts = strtotime($date);
    return $ts !== false ? date('d-M-Y', $ts) : $date;
}

/** Saldo kas kumulatif sebelum tanggal $date (dari cash_transactions sesuai scope). */
function daily_cash_opening_balance(string $date, array $f): float
{
    [$cw, $cwt, $cwp] = report_scope('ct.company_id', $f);
    $rows = report_run(
        "SELECT COALESCE(SUM(CASE WHEN ct.direction = 'in' THEN ct.amount ELSE -ct.amount END), 0) AS bal
           FROM cash_transactions ct
          WHERE {$cw} AND ct.date < ?",
        $cwt . 's',
        array_merge($cwp, [$date])
    );
    return round((float) ($rows[0]['bal'] ?? 0), 2);
}

/** Batch-load metadata booking untuk daftar pasangan ['booking_type' => ..., 'booking_id' => ...]. */
function daily_load_bookings_meta(array $pairs, array $f): array
{
    if (!$pairs) {
        return [];
    }

    $byType = ['rental' => [], 'travel' => [], 'tour' => []];
    foreach ($pairs as $p) {
        $bt  = (string) ($p['booking_type'] ?? '');
        $bid = (int) ($p['booking_id'] ?? 0);
        if ($bid > 0 && isset($byType[$bt])) {
            $byType[$bt][$bid] = $bid;
        }
    }

    $meta = [];
    [$rw, $rwt, $rwp] = report_scope('b.company_id', $f);

    // 1. Rental
    if ($byType['rental']) {
        $ids = array_values($byType['rental']);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $ty  = $rwt . str_repeat('i', count($ids));
        $sql = "SELECT b.id, b.company_id, b.document_number, b.date, b.start_date, b.end_date, b.trip, b.time,
                       b.pickup_address, b.delivery_address, b.total_price, b.bbm, b.total_operational_cost, b.note,
                       c.code AS company_code, c.name AS company_name,
                       COALESCE(p.name, '') AS passenger_name, COALESCE(p.phone_number, '') AS passenger_phone,
                       COALESCE(v.vehicle_number, '') AS vehicle_number,
                       COALESCE(oc.name, '') AS orig_city, COALESCE(dc.name, '') AS dest_city,
                       COALESCE(cv.code, '') AS category_code, COALESCE(cv.name, '') AS category_name
                  FROM rental_car_bookings b
                  JOIN companies c ON c.id = b.company_id
                  LEFT JOIN passengers p ON p.id = b.passenger_id
                  LEFT JOIN vehicles v ON v.id = b.vehicle_id
                  LEFT JOIN cities oc ON oc.id = b.pickup_point_city_id
                  LEFT JOIN cities dc ON dc.id = b.delivery_point_city_id
                  LEFT JOIN category_vehicles cv ON cv.id = b.category_vehicle_id
                 WHERE {$rw} AND b.id IN ({$ph})";
        foreach (report_run($sql, $ty, array_merge($rwp, $ids)) as $r) {
            $bid = (int) $r['id'];
            $pickup = trim((string) $r['pickup_address']) !== '' ? trim((string) $r['pickup_address']) : trim((string) $r['orig_city']);
            $deliv  = trim((string) $r['delivery_address']) !== '' ? trim((string) $r['delivery_address']) : trim((string) $r['dest_city']);
            $meta["rental:{$bid}"] = [
                'booking_type'    => 'rental',
                'service_label'   => 'Sewa Armada',
                'booking_id'      => $bid,
                'company_id'      => (int) $r['company_id'],
                'company_code'    => (string) $r['company_code'],
                'document_number' => (string) $r['document_number'],
                'passenger_name'  => trim((string) $r['passenger_name']) ?: '-',
                'passenger_phone' => trim((string) $r['passenger_phone']),
                'pickup_label'    => $pickup !== '' ? $pickup : '-',
                'delivery_label'  => $deliv !== '' ? $deliv : '-',
                'pickup_full'     => trim((string) $r['pickup_address']),
                'delivery_full'   => trim((string) $r['delivery_address']),
                'vehicle_number'  => trim((string) $r['vehicle_number']) ?: '-',
                'category_code'   => (string) $r['category_code'],
                'category_name'   => (string) $r['category_name'],
                'time'            => substr((string) ($r['time'] ?? ''), 0, 5),
                'start_date'      => (string) $r['start_date'],
                'end_date'        => (string) $r['end_date'],
                'trip'            => max(1, (int) round((float) ($r['trip'] ?? 1))),
                'total_price'     => round((float) $r['total_price'], 2),
                'bbm'             => round((float) ($r['bbm'] ?? 0), 2),
                'detail_url'      => 'pages/rental/bookings/detail.php?id=' . $bid,
            ];
        }
    }

    // 2. Travel
    if ($byType['travel']) {
        $ids = array_values($byType['travel']);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $hasIq = false;
        $colChk = db()->query("SHOW COLUMNS FROM travel_ticket_bookings LIKE 'item_qty'");
        if ($colChk && $colChk->num_rows > 0) {
            $hasIq = true;
        }
        $iqSql = $hasIq ? 'b.item_qty' : '1 AS item_qty';
        $ty    = $rwt . str_repeat('i', count($ids));
        $sql   = "SELECT b.id, b.company_id, b.document_number, b.date, b.time, b.passenger_id,
                         b.pickup_address, b.delivery_address, b.total_price, b.total_operational_cost,
                         {$iqSql}, b.note,
                         c.code AS company_code, c.name AS company_name,
                         COALESCE(p.name, '') AS passenger_name, COALESCE(p.phone_number, '') AS passenger_phone,
                         COALESCE(v.vehicle_number, '') AS vehicle_number,
                         COALESCE(oc.name, '') AS orig_city, COALESCE(dc.name, '') AS dest_city,
                         COALESCE(cv.code, '') AS category_code, COALESCE(cv.name, '') AS category_name
                    FROM travel_ticket_bookings b
                    JOIN companies c ON c.id = b.company_id
                    LEFT JOIN passengers p ON p.id = b.passenger_id
                    LEFT JOIN vehicles v ON v.id = b.vehicle_id
                    LEFT JOIN cities oc ON oc.id = b.pickup_point_city_id
                    LEFT JOIN cities dc ON dc.id = b.delivery_point_city_id
                    LEFT JOIN category_vehicles cv ON cv.id = b.category_vehicle_id
                   WHERE {$rw} AND b.id IN ({$ph})";

        $trRows = report_run($sql, $ty, array_merge($rwp, $ids));

        // Batch passenger counts
        $paxMap = [];
        $bpSql = "SELECT bp.booking_id, bp.passenger_id
                    FROM booking_passengers bp
                   WHERE bp.booking_type = 'travel' AND bp.booking_id IN ({$ph})";
        foreach (report_run($bpSql, str_repeat('i', count($ids)), $ids) as $bp) {
            $paxMap[(int) $bp['booking_id']][(int) $bp['passenger_id']] = true;
        }

        foreach ($trRows as $r) {
            $bid  = (int) $r['id'];
            $code = strtoupper(trim((string) $r['category_code']));
            $pset = $paxMap[$bid] ?? [];
            if (!empty($r['passenger_id'])) {
                $pset[(int) $r['passenger_id']] = true;
            }
            $paxCnt = max(1, count($pset));
            if ($code === 'PKT' || $code === 'HWN') {
                $qty = max(1, (int) ($r['item_qty'] ?? 1));
            } elseif ($code === 'REG') {
                $noteSeat = 0;
                if (preg_match('/(?:^|\|)\s*([2-9]|\d{2})\s*kursi\/orang\b/i', (string) ($r['note'] ?? ''), $sm)) {
                    $noteSeat = (int) $sm[1];
                }
                $qty = max(1, $paxCnt, $noteSeat);
            } else {
                $qty = 1;
            }

            $orig   = trim((string) $r['orig_city']) !== '' ? trim((string) $r['orig_city']) : trim((string) $r['pickup_address']);
            $dest   = trim((string) $r['dest_city']) !== '' ? trim((string) $r['dest_city']) : trim((string) $r['delivery_address']);
            $meta["travel:{$bid}"] = [
                'booking_type'    => 'travel',
                'service_label'   => $code !== '' ? $code : 'Travel',
                'booking_id'      => $bid,
                'company_id'      => (int) $r['company_id'],
                'company_code'    => (string) $r['company_code'],
                'document_number' => (string) $r['document_number'],
                'passenger_name'  => trim((string) $r['passenger_name']) ?: '-',
                'passenger_phone' => trim((string) $r['passenger_phone']),
                'pickup_label'    => $orig !== '' ? $orig : '-',
                'delivery_label'  => $dest !== '' ? $dest : '-',
                'pickup_full'     => trim((string) $r['pickup_address']),
                'delivery_full'   => trim((string) $r['delivery_address']),
                'vehicle_number'  => trim((string) $r['vehicle_number']) ?: ($code ?: '-'),
                'category_code'   => $code,
                'category_name'   => (string) $r['category_name'],
                'time'            => substr((string) ($r['time'] ?? ''), 0, 5),
                'start_date'      => (string) $r['date'],
                'end_date'        => (string) $r['date'],
                'trip'            => $qty,
                'total_price'     => round((float) $r['total_price'], 2),
                'bbm'             => 0.0,
                'detail_url'      => 'pages/travel/bookings/detail.php?id=' . $bid,
            ];
        }
    }

    // 3. Tour
    if ($byType['tour'] && report_has_tour_table()) {
        $ids = array_values($byType['tour']);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $ty  = $rwt . str_repeat('i', count($ids));
        $sql = "SELECT b.id, b.company_id, b.document_number, b.date, b.end_date, b.time, b.pax_count,
                       b.meeting_point, b.pickup_address, b.total_price,
                       c.code AS company_code,
                       COALESCE(p.name, '') AS passenger_name, COALESCE(p.phone_number, '') AS passenger_phone,
                       COALESCE(v.vehicle_number, '') AS vehicle_number,
                       COALESCE(tp.name, '') AS package_name, COALESCE(tp.destination, '') AS destination
                  FROM tour_bookings b
                  JOIN companies c ON c.id = b.company_id
                  LEFT JOIN passengers p ON p.id = b.passenger_id
                  LEFT JOIN vehicles v ON v.id = b.vehicle_id
                  LEFT JOIN tour_packages tp ON tp.id = b.package_id
                 WHERE {$rw} AND b.id IN ({$ph})";
        foreach (report_run($sql, $ty, array_merge($rwp, $ids)) as $r) {
            $bid    = (int) $r['id'];
            $pickup = trim((string) $r['pickup_address']) !== '' ? trim((string) $r['pickup_address']) : trim((string) $r['meeting_point']);
            $dest   = trim((string) $r['destination']) !== '' ? trim((string) $r['destination']) : trim((string) $r['package_name']);
            $meta["tour:{$bid}"] = [
                'booking_type'    => 'tour',
                'service_label'   => 'Wisata',
                'booking_id'      => $bid,
                'company_id'      => (int) $r['company_id'],
                'company_code'    => (string) $r['company_code'],
                'document_number' => (string) $r['document_number'],
                'passenger_name'  => trim((string) $r['passenger_name']) ?: '-',
                'passenger_phone' => trim((string) $r['passenger_phone']),
                'pickup_label'    => $pickup !== '' ? $pickup : '-',
                'delivery_label'  => $dest !== '' ? $dest : '-',
                'pickup_full'     => trim((string) $r['meeting_point']),
                'delivery_full'   => trim((string) $r['package_name']),
                'vehicle_number'  => trim((string) $r['vehicle_number']) ?: 'Wisata',
                'category_code'   => 'TOUR',
                'category_name'   => trim((string) $r['package_name']) ?: 'Paket Wisata',
                'time'            => substr((string) ($r['time'] ?? ''), 0, 5),
                'start_date'      => (string) $r['date'],
                'end_date'        => (string) ($r['end_date'] ?? $r['date']),
                'trip'            => max(1, (int) ($r['pax_count'] ?? 1)),
                'total_price'     => round((float) $r['total_price'], 2),
                'bbm'             => 0.0,
                'detail_url'      => 'pages/tour/bookings/detail.php?id=' . $bid,
            ];
        }
    }

    // Batch latest booking status history
    foreach ($byType as $bt => $idSet) {
        if (!$idSet) {
            continue;
        }
        $ids = array_values($idSet);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $stRows = report_run(
            "SELECT booking_id, to_status
               FROM booking_status_history
              WHERE booking_type = ? AND booking_id IN ({$ph})
              ORDER BY id DESC",
            's' . str_repeat('i', count($ids)),
            array_merge([$bt], $ids)
        );
        $seen = [];
        foreach ($stRows as $sr) {
            $bid = (int) $sr['booking_id'];
            if (!isset($seen[$bid])) {
                $seen[$bid] = (string) $sr['to_status'];
                if (isset($meta["{$bt}:{$bid}"])) {
                    $meta["{$bt}:{$bid}"]['latest_status'] = $seen[$bid];
                }
            }
        }
    }

    return $meta;
}

/**
 * Batch-load riwayat termin pembayaran per booking serta total masuk di $reportDate per kanal.
 */
function daily_load_payments_map(array $pairs, string $reportDate, array $f): array
{
    if (!$pairs) {
        return [];
    }

    $byType = ['rental' => [], 'travel' => [], 'tour' => []];
    foreach ($pairs as $p) {
        $bt  = (string) ($p['booking_type'] ?? '');
        $bid = (int) ($p['booking_id'] ?? 0);
        if ($bid > 0 && isset($byType[$bt])) {
            $byType[$bt][$bid] = $bid;
        }
    }

    $map = [];
    [$lw, $lwt, $lwp] = report_scope('l.company_id', $f);

    foreach ($byType as $bt => $idSet) {
        if (!$idSet) {
            continue;
        }
        $ids = array_values($idSet);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $ty  = $lwt . 's' . str_repeat('i', count($ids));
        $sql = "SELECT l.id, l.booking_id, l.amount, l.note, l.payment_method_id, l.created_date,
                       ct.id AS cash_tx_id, ct.date AS cash_date, ct.amount AS cash_amount,
                       pm.is_cash AS pm_is_cash, pm.code AS pm_code, pm.name AS pm_name
                  FROM booking_cost_lines l
                  LEFT JOIN cash_transactions ct
                         ON ct.company_id = l.company_id
                        AND ct.source_type = 'booking_payment'
                        AND ct.source_id = l.id
                  LEFT JOIN payment_methods pm
                         ON pm.id = l.payment_method_id
                 WHERE {$lw}
                   AND l.booking_type = ?
                   AND l.cost_type = 'payment'
                   AND l.booking_id IN ({$ph})
                 ORDER BY COALESCE(ct.date, DATE(l.created_date)) ASC, l.id ASC";
        $rows = report_run($sql, $ty, array_merge($lwp, [$bt], $ids));

        foreach ($rows as $r) {
            $key = $bt . ':' . (int) $r['booking_id'];
            if (!isset($map[$key])) {
                $map[$key] = [
                    'termins'        => [],
                    'total_paid'     => 0.0,
                    'today_tunai'    => 0.0,
                    'today_transfer' => 0.0,
                    'today_qris'     => 0.0,
                    'today_total'    => 0.0,
                ];
            }
            $payDate = trim((string) ($r['cash_date'] ?? ''));
            if ($payDate === '') {
                $payDate = substr((string) ($r['created_date'] ?? ''), 0, 10);
            }
            $amt     = round((float) ($r['cash_tx_id'] ? $r['cash_amount'] : $r['amount']), 2);
            $pmIsCash = $r['pm_is_cash'] !== null ? (int) $r['pm_is_cash'] : null;
            $channel  = daily_classify_pay_channel($pmIsCash, $r['pm_code'] ?? null, $r['pm_name'] ?? null, $r['note'] ?? null, 'transfer');
            $isToday  = ($payDate === $reportDate);

            $map[$key]['termins'][] = [
                'date'     => $payDate,
                'amount'   => $amt,
                'channel'  => $channel,
                'is_today' => $isToday,
                'note'     => (string) ($r['note'] ?? ''),
            ];
            $map[$key]['total_paid'] = round($map[$key]['total_paid'] + $amt, 2);

            if ($isToday) {
                $map[$key]['today_' . $channel] = round($map[$key]['today_' . $channel] + $amt, 2);
                $map[$key]['today_total']       = round($map[$key]['today_total'] + $amt, 2);
            }
        }
    }

    return $map;
}

/**
 * Ambil seluruh data Laporan Pemasukan Harian untuk tanggal `$f['date']`.
 *
 * @return array{
 *   bookings: array<int, array>,
 *   other_incomes: array<int, array>,
 *   max_termins: int,
 *   has_qris: bool,
 *   summary: array
 * }
 */
function daily_income_data(array $f): array
{
    $date     = $f['date'];
    $btFilter = $f['booking_types'] ?? [];

    [$cw, $cwt, $cwp] = report_scope('ct.company_id', $f);

    // 1. Semua kas masuk tanggal $date (satu query datar)
    $inRows = report_run(
        "SELECT ct.id, ct.company_id, ct.date, ct.amount, ct.category, ct.description,
                ct.source_type, ct.source_id, ct.proof_blob_path,
                c.code AS company_code, c.name AS company_name
           FROM cash_transactions ct
           JOIN companies c ON c.id = ct.company_id
          WHERE {$cw} AND ct.direction = 'in' AND ct.date = ?
          ORDER BY ct.id ASC",
        $cwt . 's',
        array_merge($cwp, [$date])
    );

    $bpLineIds = [];
    $otherRaw  = [];
    $bpRowsRaw = [];
    foreach ($inRows as $r) {
        if (($r['source_type'] ?? '') === 'booking_payment' && (int) ($r['source_id'] ?? 0) > 0) {
            $bpLineIds[(int) $r['source_id']] = (int) $r['source_id'];
            $bpRowsRaw[] = $r;
        } else {
            $otherRaw[] = $r;
        }
    }

    // Batch-resolve source_id -> booking_type + booking_id
    $lineMap = [];
    if ($bpLineIds) {
        $ids = array_values($bpLineIds);
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        [$lw, $lwt, $lwp] = report_scope('l.company_id', $f);
        $bclRows = report_run(
            "SELECT l.id, l.booking_type, l.booking_id
               FROM booking_cost_lines l
              WHERE {$lw} AND l.id IN ({$ph})",
            $lwt . str_repeat('i', count($ids)),
            array_merge($lwp, $ids)
        );
        foreach ($bclRows as $lr) {
            $lineMap[(int) $lr['id']] = $lr;
        }
    }

    $pairMap = [];
    foreach ($bpRowsRaw as $r) {
        $sid = (int) $r['source_id'];
        if (!isset($lineMap[$sid])) {
            if (!$btFilter) {
                $otherRaw[] = $r;
            }
            continue;
        }
        $bt  = (string) $lineMap[$sid]['booking_type'];
        $bid = (int) $lineMap[$sid]['booking_id'];
        if ($btFilter && !in_array($bt, $btFilter, true)) {
            continue;
        }
        $pairMap["{$bt}:{$bid}"] = ['booking_type' => $bt, 'booking_id' => $bid];
    }

    $pairs    = array_values($pairMap);
    $metaMap  = daily_load_bookings_meta($pairs, $f);
    $payMap   = daily_load_payments_map($pairs, $date, $f);

    $bookings     = [];
    $maxTermins   = 3;
    $hasQris      = false;
    $bookingRent  = 0.0;
    $bookingTrav  = 0.0;
    $bookingTour  = 0.0;
    $bookingTunai = 0.0;
    $bookingTf    = 0.0;
    $bookingQris  = 0.0;
    $sumTotalPaid = 0.0;
    $sumPrice     = 0.0;
    $sumPiutang   = 0.0;
    $sumTrip      = 0;
    $lunasCnt     = 0;
    $dpCnt        = 0;

    foreach ($pairs as $p) {
        $key = $p['booking_type'] . ':' . $p['booking_id'];
        if (!isset($metaMap[$key])) {
            continue;
        }
        $m  = $metaMap[$key];
        $pm = $payMap[$key] ?? [
            'termins' => [], 'total_paid' => 0.0, 'today_tunai' => 0.0,
            'today_transfer' => 0.0, 'today_qris' => 0.0, 'today_total' => 0.0,
        ];
        if ((float) $pm['today_total'] <= 0) {
            continue;
        }

        $termins     = $pm['termins'];
        $maxTermins  = max($maxTermins, count($termins));
        $totalPaid   = (float) $pm['total_paid'];
        $totalPrice  = (float) $m['total_price'];
        $isLunas     = ($totalPrice > 0 && ($totalPaid + 0.01) >= $totalPrice);
        $piutang     = max(0.0, round($totalPrice - $totalPaid, 2));

        if ((float) $pm['today_qris'] > 0) {
            $hasQris = true;
        }

        $bookings[] = array_merge($m, [
            'termins'        => $termins,
            'total_paid'     => $totalPaid,
            'sisa_piutang'   => $piutang,
            'is_lunas'       => $isLunas,
            'today_tunai'    => (float) $pm['today_tunai'],
            'today_transfer' => (float) $pm['today_transfer'],
            'today_qris'     => (float) $pm['today_qris'],
            'today_total'    => (float) $pm['today_total'],
        ]);

        if ($m['booking_type'] === 'rental') {
            $bookingRent = round($bookingRent + (float) $pm['today_total'], 2);
        } elseif ($m['booking_type'] === 'travel') {
            $bookingTrav = round($bookingTrav + (float) $pm['today_total'], 2);
        } else {
            $bookingTour = round($bookingTour + (float) $pm['today_total'], 2);
        }

        $bookingTunai = round($bookingTunai + (float) $pm['today_tunai'], 2);
        $bookingTf    = round($bookingTf + (float) $pm['today_transfer'], 2);
        $bookingQris  = round($bookingQris + (float) $pm['today_qris'], 2);
        $sumTotalPaid = round($sumTotalPaid + $totalPaid, 2);
        $sumPrice     = round($sumPrice + $totalPrice, 2);
        $sumPiutang   = round($sumPiutang + $piutang, 2);
        $sumTrip     += (int) $m['trip'];
        if ($isLunas) {
            $lunasCnt++;
        } else {
            $dpCnt++;
        }
    }

    usort($bookings, static function (array $a, array $b): int {
        return strcmp($a['start_date'], $b['start_date'])
            ?: strcmp($a['time'], $b['time'])
            ?: ($a['booking_id'] <=> $b['booking_id']);
    });

    $terminSums = array_fill(0, $maxTermins, 0.0);
    foreach ($bookings as $bk) {
        foreach ($bk['termins'] as $idx => $tm) {
            if (isset($terminSums[$idx])) {
                $terminSums[$idx] = round($terminSums[$idx] + (float) $tm['amount'], 2);
            }
        }
    }

    // 2. Pemasukan lainnya (non-booking_payment)
    $otherIncomes = [];
    $otherTotal   = 0.0;
    $otherTunai   = 0.0;
    $otherTf      = 0.0;
    $otherQris    = 0.0;

    if (!$btFilter) {
        foreach ($otherRaw as $r) {
            $amt  = round((float) $r['amount'], 2);
            $desc = trim((string) ($r['description'] ?? ''));
            $chan = daily_classify_pay_channel(null, null, null, $desc, 'tunai');
            if ($chan === 'qris') {
                $hasQris = true;
            }
            $otherIncomes[] = [
                'id'              => (int) $r['id'],
                'company_id'      => (int) $r['company_id'],
                'company_code'    => (string) $r['company_code'],
                'date'            => (string) $r['date'],
                'category'        => (string) ($r['category'] ?? 'Pemasukan Lainnya'),
                'description'     => $desc !== '' ? $desc : (string) ($r['category'] ?? 'Pemasukan Lainnya'),
                'channel'         => $chan,
                'amount'          => $amt,
                'proof_blob_path' => (string) ($r['proof_blob_path'] ?? ''),
            ];
            $otherTotal = round($otherTotal + $amt, 2);
            if ($chan === 'qris') {
                $otherQris = round($otherQris + $amt, 2);
            } elseif ($chan === 'transfer') {
                $otherTf = round($otherTf + $amt, 2);
            } else {
                $otherTunai = round($otherTunai + $amt, 2);
            }
        }
    }

    $bookingTotal = round($bookingRent + $bookingTrav + $bookingTour, 2);
    $grandTunai   = round($bookingTunai + $otherTunai, 2);
    $grandTf      = round($bookingTf + $otherTf, 2);
    $grandQris    = round($bookingQris + $otherQris, 2);
    $grandTotal   = round($bookingTotal + $otherTotal, 2);

    // Total kas keluar pada hari sama untuk kartu Posisi Kas Harian
    [$ow, $owt, $owp] = report_scope('ct.company_id', $f);
    $outDayRow = report_run(
        "SELECT COALESCE(SUM(ct.amount), 0) AS s FROM cash_transactions ct WHERE {$ow} AND ct.direction = 'out' AND ct.date = ?",
        $owt . 's',
        array_merge($owp, [$date])
    );
    $dayCashOut     = round((float) ($outDayRow[0]['s'] ?? 0), 2);
    $openingBalance = daily_cash_opening_balance($date, $f);

    return [
        'bookings'      => $bookings,
        'other_incomes' => $otherIncomes,
        'max_termins'   => $maxTermins,
        'has_qris'      => $hasQris,
        'summary'       => [
            'booking_rental'   => $bookingRent,
            'booking_travel'   => $bookingTrav,
            'booking_tour'     => $bookingTour,
            'booking_total'    => $bookingTotal,
            'other_total'      => $otherTotal,
            'termin_sums'      => $terminSums,
            'sum_total_paid'   => $sumTotalPaid,
            'sum_total_price'  => $sumPrice,
            'sum_sisa_piutang' => $sumPiutang,
            'sum_trip'         => $sumTrip,
            'lunas_count'      => $lunasCnt,
            'dp_count'         => $dpCnt,
            'booking_tunai'    => $bookingTunai,
            'booking_transfer' => $bookingTf,
            'booking_qris'     => $bookingQris,
            'other_tunai'      => $otherTunai,
            'other_transfer'   => $otherTf,
            'other_qris'       => $otherQris,
            'grand_tunai'      => $grandTunai,
            'grand_transfer'   => $grandTf,
            'grand_qris'       => $grandQris,
            'grand_total'      => $grandTotal,
            'day_cash_out'     => $dayCashOut,
            'opening_balance'  => $openingBalance,
            'closing_balance'  => round($openingBalance + $grandTotal - $dayCashOut, 2),
        ],
    ];
}

/**
 * Ambil seluruh data Laporan Pengeluaran Harian untuk tanggal `$f['date']`.
 */
function daily_expense_data(array $f): array
{
    $date     = $f['date'];
    $mode     = $f['resolved_comm_mode'];
    $btFilter = $f['booking_types'] ?? [];
    $tripDate = $mode === 'h1' ? date('Y-m-d', strtotime($date . ' +1 day')) : $date;

    [$bw, $bwt, $bwp] = report_scope('b.company_id', $f);

    // 1. Kumpulkan kandidat booking komisi & BBM sesuai basis komisi
    $pairMap     = [];
    $cashBbmMap  = [];
    $cashLineIds = [];

    if ($mode === 'h1' || $mode === 'same_day') {
        $wantTypes = $btFilter ?: ['rental', 'travel', 'tour'];

        if (in_array('rental', $wantTypes, true)) {
            $notCan = report_not_cancelled_sql("'rental'", 'b.id');
            $rRows = report_run(
                "SELECT b.id
                   FROM rental_car_bookings b
                  WHERE {$bw} AND b.start_date = ? AND {$notCan}
                    AND (b.bbm > 0 OR b.total_operational_cost > 0)",
                $bwt . 's',
                array_merge($bwp, [$tripDate])
            );
            foreach ($rRows as $r) {
                $id = (int) $r['id'];
                $pairMap["rental:{$id}"] = ['booking_type' => 'rental', 'booking_id' => $id];
            }
        }

        if (in_array('travel', $wantTypes, true)) {
            $notCan = report_not_cancelled_sql("'travel'", 'b.id');
            $tRows = report_run(
                "SELECT b.id
                   FROM travel_ticket_bookings b
                  WHERE {$bw} AND b.date = ? AND {$notCan}
                    AND b.total_operational_cost > 0",
                $bwt . 's',
                array_merge($bwp, [$tripDate])
            );
            foreach ($tRows as $r) {
                $id = (int) $r['id'];
                $pairMap["travel:{$id}"] = ['booking_type' => 'travel', 'booking_id' => $id];
            }
        }

        if (in_array('tour', $wantTypes, true) && report_has_tour_table()) {
            $notCan = report_not_cancelled_sql("'tour'", 'b.id');
            $wRows = report_run(
                "SELECT b.id
                   FROM tour_bookings b
                  WHERE {$bw} AND b.date = ? AND {$notCan}
                    AND b.total_operational_cost > 0",
                $bwt . 's',
                array_merge($bwp, [$tripDate])
            );
            foreach ($wRows as $r) {
                $id = (int) $r['id'];
                $pairMap["tour:{$id}"] = ['booking_type' => 'tour', 'booking_id' => $id];
            }
        }
    } else {
        // Basis kas cair tanggal $date
        [$cw, $cwt, $cwp] = report_scope('ct.company_id', $f);
        $cRows = report_run(
            "SELECT l.id AS line_id, l.booking_type, l.booking_id
               FROM cash_transactions ct
               JOIN booking_cost_lines l
                 ON l.company_id = ct.company_id
                AND l.commission_cash_tx_id = ct.id
                AND l.cost_type <> 'payment'
              WHERE {$cw} AND ct.direction = 'out' AND ct.date = ?",
            $cwt . 's',
            array_merge($cwp, [$date])
        );
        foreach ($cRows as $cr) {
            $bt = (string) $cr['booking_type'];
            if ($btFilter && !in_array($bt, $btFilter, true)) {
                continue;
            }
            $bid = (int) $cr['booking_id'];
            $pairMap["{$bt}:{$bid}"] = ['booking_type' => $bt, 'booking_id' => $bid];
            $cashLineIds[(int) $cr['line_id']] = true;
        }

        if (!$btFilter || in_array('rental', $btFilter, true)) {
            $bbmRows = report_run(
                "SELECT ct.source_id AS booking_id, SUM(ct.amount) AS s
                   FROM cash_transactions ct
                  WHERE {$cw} AND ct.direction = 'out' AND ct.date = ?
                    AND ct.source_type = 'booking_bbm' AND ct.source_id > 0
                  GROUP BY ct.source_id",
                $cwt . 's',
                array_merge($cwp, [$date])
            );
            foreach ($bbmRows as $br) {
                $bid = (int) $br['booking_id'];
                $pairMap["rental:{$bid}"] = ['booking_type' => 'rental', 'booking_id' => $bid];
                $cashBbmMap[$bid] = round((float) $br['s'], 2);
            }
        }
    }

    $pairs   = array_values($pairMap);
    $metaMap = daily_load_bookings_meta($pairs, $f);
    $payMap  = daily_load_payments_map($pairs, $date, $f);

    // Batch-load semua baris kru untuk pasangan terpilih
    $crewByBooking = [];
    if ($pairs) {
        $byType = ['rental' => [], 'travel' => [], 'tour' => []];
        foreach ($pairs as $p) {
            $byType[$p['booking_type']][] = (int) $p['booking_id'];
        }
        [$lw, $lwt, $lwp] = report_scope('l.company_id', $f);
        foreach ($byType as $bt => $ids) {
            if (!$ids) {
                continue;
            }
            $ph  = implode(',', array_fill(0, count($ids), '?'));
            $ty  = $lwt . 's' . str_repeat('i', count($ids));
            $sql = "SELECT l.id, l.booking_id, l.cost_type, l.description, l.amount,
                           l.employee_id, l.commission_cash_tx_id,
                           COALESCE(e.name, '') AS employee_name,
                           ct.date AS cash_date
                      FROM booking_cost_lines l
                      LEFT JOIN employees e ON e.id = l.employee_id AND e.company_id = l.company_id
                      LEFT JOIN cash_transactions ct ON ct.id = l.commission_cash_tx_id AND ct.company_id = l.company_id
                     WHERE {$lw}
                       AND l.booking_type = ?
                       AND l.cost_type <> 'payment'
                       AND l.booking_id IN ({$ph})
                     ORDER BY l.id ASC";
            foreach (report_run($sql, $ty, array_merge($lwp, [$bt], $ids)) as $cr) {
                if ($mode === 'cash' && !isset($cashLineIds[(int) $cr['id']])) {
                    continue;
                }
                $crewByBooking[$bt . ':' . (int) $cr['booking_id']][] = $cr;
            }
        }
    }

    $commissions     = [];
    $maxTermins      = 3;
    $sumSopir        = 0.0;
    $sumKernet       = 0.0;
    $sumMontir       = 0.0;
    $sumAgen         = 0.0;
    $sumCeklist      = 0.0;
    $sumGuide        = 0.0;
    $sumOtherCrew    = 0.0;
    $sumBbm          = 0.0;
    $sumCommTotal    = 0.0;
    $paidEarlier     = 0.0;
    $sumPaid         = 0.0;
    $sumPrice        = 0.0;
    $sumTrip         = 0;
    $unpaidWarnCount = 0;
    $isBusMode       = false;
    $hasAgenCol      = false;
    $hasGuideCol     = false;
    $shownCommTxIds  = [];

    foreach ($pairs as $p) {
        $key = $p['booking_type'] . ':' . $p['booking_id'];
        if (!isset($metaMap[$key])) {
            continue;
        }
        $m = $metaMap[$key];
        if (strtolower((string) ($m['latest_status'] ?? '')) === 'cancelled') {
            continue;
        }
        $pm = $payMap[$key] ?? ['termins' => [], 'total_paid' => 0.0];
        $maxTermins = max($maxTermins, count($pm['termins']));

        $crewLines = $crewByBooking[$key] ?? [];
        $bbmAmt    = ($mode === 'cash')
            ? (float) ($cashBbmMap[(int) $m['booking_id']] ?? 0.0)
            : (float) ($m['bbm'] ?? 0.0);

        $sopirItems   = []; $sopirAmt   = 0.0;
        $kernetItems  = []; $kernetAmt  = 0.0;
        $montirItems  = []; $montirAmt  = 0.0;
        $agenItems    = []; $agenAmt    = 0.0;
        $guideItems   = []; $guideAmt   = 0.0;
        $otherItems   = []; $otherAmt   = 0.0;
        $rowPaidEarly = 0.0;

        foreach ($crewLines as $cl) {
            $amt   = round((float) $cl['amount'], 2);
            $ct    = trim((string) ($cl['cost_type'] ?? ''));
            $ename = trim((string) ($cl['employee_name'] ?? '')) ?: '-';
            $item  = ['name' => $ename, 'amount' => $amt, 'role' => $ct];

            if (preg_match('/^(sopir|driver)/i', $ct)) {
                $sopirItems[] = $item;
                $sopirAmt     = round($sopirAmt + $amt, 2);
            } elseif (preg_match('/^kernet/i', $ct)) {
                $kernetItems[] = $item;
                $kernetAmt     = round($kernetAmt + $amt, 2);
            } elseif (preg_match('/^(montir|mekanik|ceklist|checklist)/i', $ct)) {
                $montirItems[] = $item;
                $montirAmt     = round($montirAmt + $amt, 2);
            } elseif (preg_match('/^agen/i', $ct)) {
                $agenItems[] = $item;
                $agenAmt     = round($agenAmt + $amt, 2);
            } elseif (preg_match('/^(tour\s*guide|tour\s*leader|guide)/i', $ct)) {
                $guideItems[] = $item;
                $guideAmt     = round($guideAmt + $amt, 2);
            } else {
                $otherItems[] = $item;
                $otherAmt     = round($otherAmt + $amt, 2);
            }

            if (!empty($cl['commission_cash_tx_id'])) {
                $shownCommTxIds[(int) $cl['commission_cash_tx_id']] = true;
            }
            if ($mode !== 'cash' && !empty($cl['commission_cash_tx_id']) && !empty($cl['cash_date']) && $cl['cash_date'] < $date) {
                $rowPaidEarly = round($rowPaidEarly + $amt, 2);
            }
        }

        $ceklistAmt = round($montirAmt + $agenAmt, 2);
        $rowTotal   = round($sopirAmt + $kernetAmt + $montirAmt + $agenAmt + $guideAmt + $otherAmt + $bbmAmt, 2);
        if ($rowTotal <= 0) {
            continue;
        }

        if ($kernetAmt > 0 || $montirAmt > 0 || $bbmAmt > 0) {
            $isBusMode = true;
        }
        if ($agenAmt > 0) {
            $hasAgenCol = true;
        }
        if ($guideAmt > 0 || $otherAmt > 0) {
            $hasGuideCol = true;
        }

        $totalPaid  = (float) $pm['total_paid'];
        $totalPrice = (float) $m['total_price'];
        $isLunas    = ($totalPrice > 0 && ($totalPaid + 0.01) >= $totalPrice);
        if (!$isLunas) {
            $unpaidWarnCount++;
        }

        $commissions[] = array_merge($m, [
            'termins'           => $pm['termins'],
            'total_paid'        => $totalPaid,
            'is_lunas'          => $isLunas,
            'is_unpaid_warning' => !$isLunas,
            'sopir_items'       => $sopirItems,
            'sopir_total'       => $sopirAmt,
            'kernet_items'      => $kernetItems,
            'kernet_total'      => $kernetAmt,
            'montir_items'      => $montirItems,
            'montir_total'      => $montirAmt,
            'agen_items'        => $agenItems,
            'agen_total'        => $agenAmt,
            'ceklist_items'     => array_merge($montirItems, $agenItems),
            'ceklist_total'     => $ceklistAmt,
            'guide_items'       => $guideItems,
            'guide_total'       => $guideAmt,
            'other_crew_items'  => $otherItems,
            'other_crew_total'  => $otherAmt,
            'bbm'               => $bbmAmt,
            'row_total'         => $rowTotal,
            'paid_earlier'      => $rowPaidEarly,
        ]);

        $sumSopir     = round($sumSopir + $sopirAmt, 2);
        $sumKernet    = round($sumKernet + $kernetAmt, 2);
        $sumMontir    = round($sumMontir + $montirAmt, 2);
        $sumAgen      = round($sumAgen + $agenAmt, 2);
        $sumCeklist   = round($sumCeklist + $ceklistAmt, 2);
        $sumGuide     = round($sumGuide + $guideAmt, 2);
        $sumOtherCrew = round($sumOtherCrew + $otherAmt, 2);
        $sumBbm       = round($sumBbm + $bbmAmt, 2);
        $sumCommTotal = round($sumCommTotal + $rowTotal, 2);
        $paidEarlier  = round($paidEarlier + $rowPaidEarly, 2);
        $sumPaid      = round($sumPaid + $totalPaid, 2);
        $sumPrice     = round($sumPrice + $totalPrice, 2);
        $sumTrip     += (int) $m['trip'];
    }

    usort($commissions, static function (array $a, array $b): int {
        return strcmp($a['start_date'], $b['start_date'])
            ?: strcmp($a['time'], $b['time'])
            ?: ($a['booking_id'] <=> $b['booking_id']);
    });

    $terminSums = array_fill(0, $maxTermins, 0.0);
    foreach ($commissions as $cm) {
        foreach ($cm['termins'] as $idx => $tm) {
            if (isset($terminSums[$idx])) {
                $terminSums[$idx] = round($terminSums[$idx] + (float) $tm['amount'], 2);
            }
        }
    }

    // 2. Penyesuaian Gaji (salary_adjustment_employees pada $date + manual Biaya Gaji)
    $salaryItems = [];
    $salaryTotal = 0.0;
    if (!$btFilter) {
        [$sw, $swt, $swp] = report_scope('sa.company_id', $f);
        $sRows = report_run(
            "SELECT sae.id, sa.date, sa.component_name, sae.amount, sae.note,
                    COALESCE(e.code, '') AS emp_code, COALESCE(e.name, '') AS emp_name,
                    c.code AS company_code
               FROM salary_adjustment_employees sae
               JOIN salary_adjustments sa ON sa.id = sae.salary_adjustment_id AND sa.company_id = sae.company_id
               JOIN companies c ON c.id = sa.company_id
               LEFT JOIN employees e ON e.id = sae.employee_id AND e.company_id = sae.company_id
              WHERE {$sw} AND sa.date = ?
              ORDER BY e.code ASC, sae.id ASC",
            $swt . 's',
            array_merge($swp, [$date])
        );
        foreach ($sRows as $sr) {
            $amt = round((float) $sr['amount'], 2);
            $lbl = trim(($sr['emp_code'] ? $sr['emp_code'] . ' - ' : '') . ($sr['emp_name'] ?: '-'));
            $salaryItems[] = [
                'date'           => (string) $sr['date'],
                'employee_label' => $lbl,
                'component_name' => (string) ($sr['component_name'] ?? ''),
                'company_code'   => (string) $sr['company_code'],
                'channel'        => 'tunai',
                'amount'         => $amt,
            ];
            $salaryTotal = round($salaryTotal + $amt, 2);
        }
    }

    // 3. Pengeluaran kas (Sparepart + Lainnya + manual Gaji jika ada)
    $sparepartItems = [];
    $sparepartTotal = 0.0;
    $otherExpenses  = [];
    $otherTotal     = 0.0;
    $byChannel      = ['tunai' => 0.0, 'transfer' => 0.0, 'qris' => 0.0];

    if (!$btFilter) {
        [$cw, $cwt, $cwp] = report_scope('ct.company_id', $f);

        $outRows = report_run(
            "SELECT ct.id, ct.company_id, ct.date, ct.amount, ct.category, ct.description,
                    ct.source_type, ct.source_id, ct.proof_blob_path,
                    c.code AS company_code
               FROM cash_transactions ct
               JOIN companies c ON c.id = ct.company_id
              WHERE {$cw} AND ct.direction = 'out' AND ct.date = ?
              ORDER BY ct.id ASC",
            $cwt . 's',
            array_merge($cwp, [$date])
        );

        foreach ($outRows as $or) {
            $id   = (int) $or['id'];
            $st   = (string) ($or['source_type'] ?? '');
            $cat  = trim((string) ($or['category'] ?? ''));
            $amt  = round((float) $or['amount'], 2);
            $desc = trim((string) ($or['description'] ?? ''));

            if (in_array($st, ['salary_adjustment', 'booking_bbm'], true) || isset($shownCommTxIds[$id])) {
                continue;
            }
            if ($cat === 'Biaya Gaji Karyawan' || strcasecmp($cat, 'GJKRY') === 0) {
                $salaryItems[] = [
                    'date'           => (string) $or['date'],
                    'employee_label' => $desc !== '' ? $desc : 'Gaji Karyawan',
                    'component_name' => $cat,
                    'company_code'   => (string) $or['company_code'],
                    'channel'        => daily_classify_pay_channel(null, null, null, $desc, 'tunai'),
                    'amount'         => $amt,
                ];
                $salaryTotal = round($salaryTotal + $amt, 2);
                continue;
            }

            $chan  = daily_classify_pay_channel(null, null, null, $desc, 'tunai');
            $plate = daily_extract_plate($desc);
            $item  = [
                'id'              => $id,
                'company_code'    => (string) $or['company_code'],
                'date'            => (string) $or['date'],
                'category'        => $cat !== '' ? $cat : 'Pengeluaran Lainnya',
                'description'     => $desc !== '' ? $desc : ($cat !== '' ? $cat : 'Pengeluaran'),
                'plate_tag'       => $plate,
                'channel'         => $chan,
                'amount'          => $amt,
                'proof_blob_path' => (string) ($or['proof_blob_path'] ?? ''),
            ];
            if ($cat === 'Pengeluaran Sparepart' || strcasecmp($cat, 'PGSP') === 0) {
                $sparepartItems[] = $item;
                $sparepartTotal   = round($sparepartTotal + $amt, 2);
            } else {
                $otherExpenses[] = $item;
                $otherTotal      = round($otherTotal + $amt, 2);
            }
            $byChannel[$chan] = round($byChannel[$chan] + $amt, 2);
        }
    }

    // Saldo gaji & komisi trip neto masuk ringkasan kanal (default tunai untuk pencairan harian)
    $netComm = max(0.0, round($sumCommTotal - $paidEarlier, 2));
    $byChannel['tunai'] = round($byChannel['tunai'] + $salaryTotal + $netComm, 2);

    $subtotal   = round($sumCommTotal + $salaryTotal + $otherTotal + $sparepartTotal, 2);
    $grandTotal = round($subtotal - $paidEarlier, 2);

    // Total kas masuk hari sama untuk Surplus / Defisit
    [$iw, $iwt, $iwp] = report_scope('ct.company_id', $f);
    $inDayRow = report_run(
        "SELECT COALESCE(SUM(ct.amount), 0) AS s FROM cash_transactions ct WHERE {$iw} AND ct.direction = 'in' AND ct.date = ?",
        $iwt . 's',
        array_merge($iwp, [$date])
    );
    $dayInTotal = round((float) ($inDayRow[0]['s'] ?? 0), 2);

    return [
        'commissions'     => $commissions,
        'salary_items'    => $salaryItems,
        'other_expenses'  => $otherExpenses,
        'sparepart_items' => $sparepartItems,
        'max_termins'     => $maxTermins,
        'crew_cols'       => [
            'is_bus_mode' => $isBusMode,
            'has_agen'    => $hasAgenCol,
            'has_guide'   => $hasGuideCol,
        ],
        'meta' => [
            'resolved_comm_mode' => $mode,
            'trip_date'          => $tripDate,
        ],
        'summary' => [
            'comm_total'        => $sumCommTotal,
            'sopir_total'       => $sumSopir,
            'kernet_total'      => $sumKernet,
            'montir_total'      => $sumMontir,
            'agen_total'        => $sumAgen,
            'ceklist_total'     => $sumCeklist,
            'guide_total'       => $sumGuide,
            'other_crew_total'  => $sumOtherCrew,
            'bbm_total'         => $sumBbm,
            'termin_sums'       => $terminSums,
            'sum_total_paid'    => $sumPaid,
            'sum_total_price'   => $sumPrice,
            'sum_trip'          => $sumTrip,
            'unpaid_warn_count' => $unpaidWarnCount,
            'salary_total'      => $salaryTotal,
            'other_total'       => $otherTotal,
            'sparepart_total'   => $sparepartTotal,
            'subtotal'          => $subtotal,
            'paid_earlier'      => $paidEarlier,
            'grand_total'       => $grandTotal,
            'by_channel'        => $byChannel,
            'day_in_total'      => $dayInTotal,
            'net_day'           => round($dayInTotal - $grandTotal, 2),
            'opening_balance'   => daily_cash_opening_balance($date, $f),
        ],
    ];
}

/** Header unduhan PDF/XLSX standar dengan ASCII fallback + UTF-8 filename*. */
function daily_cash_send_headers(string $base, string $ext, string $mime): void
{
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $base);
    $ascii = str_replace('"', '', (string) $ascii);
    $utf8  = rawurlencode($base . '.' . $ext);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $ascii . '.' . $ext . '"; filename*=UTF-8\'\'' . $utf8);
    header('Cache-Control: no-store');
}

/** Label kanal bayar yang rapi untuk UI & export. */
function daily_channel_label(string $chan): string
{
    return match ($chan) {
        'qris'     => 'QRIS',
        'transfer' => 'Transfer',
        default    => 'Tunai',
    };
}

/** Kop dokumen A4 Landscape bersama untuk PDF Pemasukan & Pengeluaran. */
function daily_pdf_head(string $docTitle, ?array $company, string $reportDate, string $subtitle = ''): string
{
    $h        = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $compName = $company ? (string) ($company['name'] ?? '') : 'Semua Perusahaan';
    $compAddr = $company ? trim((string) ($company['address'] ?? '')) : '';
    $logoUri  = daily_company_logo_uri($company, true);
    $logoHtml = $logoUri !== ''
        ? '<img src="' . $h($logoUri) . '" style="max-height:36px;max-width:90px;margin-right:8px;vertical-align:middle;" alt="">'
        : '';

    $printedAt = date('d F Y H:i:s');
    $tglIndo   = tanggal_indo($reportDate);

    return '
    <table class="kop-tbl">
      <tr>
        <td style="width:40%;vertical-align:middle;">
          ' . $logoHtml . '<span style="font-size:12px;font-weight:bold;color:#0f172a;">' . $h($compName) . '</span>'
          . ($compAddr !== '' ? '<div class="muted" style="font-size:7.5px;margin-top:2px;">' . $h($compAddr) . '</div>' : '') . '
        </td>
        <td style="width:28%;text-align:center;vertical-align:middle;">
          <div style="font-size:13px;font-weight:bold;letter-spacing:1px;color:#0f172a;">' . $h($docTitle) . '</div>'
          . ($subtitle !== '' ? '<div class="muted" style="font-size:8px;margin-top:2px;">' . $h($subtitle) . '</div>' : '') . '
        </td>
        <td style="width:32%;text-align:right;vertical-align:middle;font-size:8.5px;">
          <div><strong>TANGGAL :</strong> ' . $h($tglIndo) . '</div>
          <div class="muted" style="margin-top:2px;">TANGGAL CETAK : ' . $h($printedAt) . '</div>
        </td>
      </tr>
    </table>';
}

/** Blok 3 kolom tanda tangan standar PDF harian. */
function daily_pdf_signbox(): string
{
    return '
    <table class="sign-tbl">
      <tr>
        <td style="width:33%;">Kasir / Dibuat Oleh,<br><br><br><br><u>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</u></td>
        <td style="width:34%;">Admin / Diperiksa,<br><br><br><br><u>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</u></td>
        <td style="width:33%;">Owner / Disetujui,<br><br><br><br><u>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</u></td>
      </tr>
    </table>';
}
