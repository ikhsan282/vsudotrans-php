<?php
/**
 * Laporan Penjadwalan Driver — SATU sumber query untuk halaman & export.
 *
 * Sumber: `trip_assignments` (penugasan = 1 baris, termasuk driver pengganti),
 * JOIN employees (driver), vehicles, dan booking (travel/rental) untuk nomor
 * dokumen + tanggal. Filter from/to via report_filter() dari _query.php.
 *
 * Semua query di-scope company_scope(): klausa tenant SELALU ditulis di kolom
 * tabel sendiri (`ta.company_id`, bukan kolom hasil JOIN) supaya tenant lain
 * tidak bisa lolos lewat baris kendaraan/driver bersama.
 *
 * Catatan skema: `trip_assignments` tidak punya kolom status/dokumen maupun
 * tanggal akhir trip. Status diturunkan dari `ended_at` (NULL = masih jalan),
 * dokumen & tanggal dari tabel booking-nya (lihat dispatch_doc_expr()).
 */

require_once __DIR__ . '/_query.php';

/** Subquery nomor dokumen dari tabel booking sesuai jenis penugasan. */
function dispatch_doc_expr(string $alias = 'ta'): string
{
    $tourWhen = report_has_tour_table()
        ? "WHEN 'tour' THEN (SELECT b.document_number FROM tour_bookings b
                              WHERE b.id = {$alias}.booking_id AND b.company_id = {$alias}.company_id)"
        : '';
    return "CASE {$alias}.booking_type
        WHEN 'travel' THEN (SELECT b.document_number FROM travel_ticket_bookings b
                             WHERE b.id = {$alias}.booking_id AND b.company_id = {$alias}.company_id)
        {$tourWhen}
        ELSE (SELECT b.document_number FROM rental_car_bookings b
               WHERE b.id = {$alias}.booking_id AND b.company_id = {$alias}.company_id)
    END";
}

/**
 * Daftar filter booking_type terpilih untuk penjadwalan driver (kosong = semua).
 *
 * @return string[]
 */
function dispatch_bt_list(array $f): array
{
    $btList = array_values(array_intersect(
        (array) ($f['booking_types'] ?? []),
        ['travel', 'rental', 'tour']
    ));
    if (!$btList && in_array((string) ($f['booking_type'] ?? 'all'), ['travel', 'rental', 'tour'], true)) {
        $btList = [(string) $f['booking_type']];
    }
    if (count($btList) === 3) {
        return [];
    }
    return $btList;
}

/**
 * Sumber penugasan: scoping tenant + rentang started_at + jenis booking
 * (mengecualikan penugasan milik booking yang berstatus 'cancelled').
 */
function dispatch_assign_source(array $f, string $alias = 'ta'): array
{
    $btList = dispatch_bt_list($f);
    [$w, $wt, $wp] = report_scope("{$alias}.company_id", $f);
    $cond  = $w !== '' ? $w . ' AND ' : '';
    $cond .= "{$alias}.started_at >= ? AND {$alias}.started_at < DATE_ADD(?, INTERVAL 1 DAY)";
    $cond .= ' AND ' . report_not_cancelled_sql("{$alias}.booking_type", "{$alias}.booking_id");
    $types  = $wt . 'ss';
    $params = array_merge($wp, [$f['from'], $f['to']]);
    if ($btList) {
        $ph      = implode(',', array_fill(0, count($btList), '?'));
        $cond   .= " AND {$alias}.booking_type IN ({$ph})";
        $types  .= str_repeat('s', count($btList));
        $params  = array_merge($params, $btList);
    }
    return ['where' => $cond, 'types' => $types, 'params' => $params];
}

/** Kartu ringkasan: total penugasan, selesai, berjalan, driver aktif, dan total hak komisi. */
function dispatch_summary(array $f): array
{
    $s = dispatch_assign_source($f);
    $r = report_run("SELECT COUNT(*) AS total,
        COALESCE(SUM(ta.ended_at IS NOT NULL), 0) AS selesai,
        COALESCE(SUM(ta.ended_at IS NULL), 0) AS berjalan,
        COUNT(DISTINCT ta.employee_id) AS driver
        FROM trip_assignments ta WHERE {$s['where']}", $s['types'], $s['params']);
    $x = $r[0] ?? [];
    $commDet = dispatch_driver_commission_details($f);
    $totKom  = 0.0;
    $totPaid = 0.0;
    $totUnp  = 0.0;
    foreach ($commDet as $cd) {
        $totKom  += (float) ($cd['total'] ?? 0);
        $totPaid += (float) ($cd['paid'] ?? 0);
        $totUnp  += (float) ($cd['unpaid'] ?? 0);
    }
    return [
        'total'               => (int) ($x['total'] ?? 0),
        'selesai'             => (int) ($x['selesai'] ?? 0),
        'berjalan'            => (int) ($x['berjalan'] ?? 0),
        'driver'              => (int) ($x['driver'] ?? 0),
        'total_komisi'        => round($totKom, 2),
        'total_komisi_paid'   => round($totPaid, 2),
        'total_komisi_unpaid' => round($totUnp, 2),
    ];
}

/**
 * Rincian hak komisi per karyawan (`employee_id`) beserta status pencairan (Alternatif 1):
 * total, paid (sudah tertaut commission_cash_tx_id), unpaid, dan daftar unpaid_ids.
 *
 * @return array<int, array{total:float, paid:float, unpaid:float, unpaid_ids:int[], company_id:int}>
 */
function dispatch_driver_commission_details(array $f): array
{
    finance_ensure_schema();
    $btList       = dispatch_bt_list($f);
    $hasBt        = static fn (string $k): bool => !$btList || in_array($k, $btList, true);
    $hasTour      = report_has_tour_table();
    $parts        = [];
    $types        = '';
    $params       = [];
    $notCancelled = static fn(string $typeExpr, string $idExpr): string =>
        "COALESCE((SELECT bsh.to_status FROM booking_status_history bsh
                   WHERE bsh.booking_type = {$typeExpr} AND bsh.booking_id = {$idExpr}
                   ORDER BY bsh.id DESC LIMIT 1), 'draft') <> 'cancelled'";

    if ($hasBt('travel')) {
        [$w, $wt, $wp] = report_scope('tb.company_id', $f);
        $parts[] = "SELECT bcl.id, bcl.company_id, bcl.employee_id, bcl.amount, bcl.commission_cash_tx_id
                      FROM travel_ticket_bookings tb
                      JOIN booking_cost_lines bcl
                        ON bcl.booking_type = 'travel' AND bcl.booking_id = tb.id AND bcl.company_id = tb.company_id
                     WHERE " . ($w !== '' ? $w . ' AND ' : '')
            . "tb.date BETWEEN ? AND ?
                       AND bcl.cost_type <> 'payment'
                       AND bcl.employee_id IS NOT NULL AND bcl.employee_id > 0
                       AND bcl.amount > 0
                       AND " . $notCancelled("'travel'", 'tb.id');
        $types  .= $wt . 'ss';
        $params  = array_merge($params, $wp, [$f['from'], $f['to']]);
    }

    if ($hasBt('rental')) {
        [$w, $wt, $wp] = report_scope('rb.company_id', $f);
        $parts[] = "SELECT bcl.id, bcl.company_id, bcl.employee_id, bcl.amount, bcl.commission_cash_tx_id
                      FROM rental_car_bookings rb
                      JOIN booking_cost_lines bcl
                        ON bcl.booking_type = 'rental' AND bcl.booking_id = rb.id AND bcl.company_id = rb.company_id
                     WHERE " . ($w !== '' ? $w . ' AND ' : '')
            . "COALESCE(rb.start_date, rb.date) BETWEEN ? AND ?
                       AND bcl.cost_type <> 'payment'
                       AND bcl.employee_id IS NOT NULL AND bcl.employee_id > 0
                       AND bcl.amount > 0
                       AND " . $notCancelled("'rental'", 'rb.id');
        $types  .= $wt . 'ss';
        $params  = array_merge($params, $wp, [$f['from'], $f['to']]);
    }

    if ($hasBt('tour') && $hasTour) {
        [$w, $wt, $wp] = report_scope('trb.company_id', $f);
        $parts[] = "SELECT bcl.id, bcl.company_id, bcl.employee_id, bcl.amount, bcl.commission_cash_tx_id
                      FROM tour_bookings trb
                      JOIN booking_cost_lines bcl
                        ON bcl.booking_type = 'tour' AND bcl.booking_id = trb.id AND bcl.company_id = trb.company_id
                     WHERE " . ($w !== '' ? $w . ' AND ' : '')
            . "trb.date BETWEEN ? AND ?
                       AND bcl.cost_type <> 'payment'
                       AND bcl.employee_id IS NOT NULL AND bcl.employee_id > 0
                       AND bcl.amount > 0
                       AND " . $notCancelled("'tour'", 'trb.id');
        $types  .= $wt . 'ss';
        $params  = array_merge($params, $wp, [$f['from'], $f['to']]);
    }

    [$w, $wt, $wp] = report_scope('bcl.company_id', $f);
    $trbJoin = $hasTour ? " LEFT JOIN tour_bookings trb ON bcl.booking_type = 'tour' AND trb.id = bcl.booking_id AND trb.company_id = bcl.company_id" : '';
    $trbNull = $hasTour ? ' AND trb.id IS NULL' : '';
    $orpCond = ($w !== '' ? $w . ' AND ' : '')
        . "bcl.created_date >= ? AND bcl.created_date < DATE_ADD(?, INTERVAL 1 DAY)
           AND bcl.cost_type <> 'payment'
           AND bcl.employee_id IS NOT NULL AND bcl.employee_id > 0
           AND bcl.amount > 0
           AND tb.id IS NULL AND rb.id IS NULL{$trbNull}
           AND " . $notCancelled('bcl.booking_type', 'bcl.booking_id');
    $orpTypes  = $wt . 'ss';
    $orpParams = array_merge($wp, [$f['from'], $f['to']]);
    if ($btList) {
        $ph         = implode(',', array_fill(0, count($btList), '?'));
        $orpCond   .= " AND bcl.booking_type IN ({$ph})";
        $orpTypes  .= str_repeat('s', count($btList));
        $orpParams  = array_merge($orpParams, $btList);
    }
    $parts[] = "SELECT bcl.id, bcl.company_id, bcl.employee_id, bcl.amount, bcl.commission_cash_tx_id
                  FROM booking_cost_lines bcl
                  LEFT JOIN travel_ticket_bookings tb
                         ON bcl.booking_type = 'travel' AND tb.id = bcl.booking_id AND tb.company_id = bcl.company_id
                  LEFT JOIN rental_car_bookings rb
                         ON bcl.booking_type = 'rental' AND rb.id = bcl.booking_id AND rb.company_id = bcl.company_id{$trbJoin}
                 WHERE {$orpCond}";
    $types  .= $orpTypes;
    $params  = array_merge($params, $orpParams);

    $sql = 'SELECT c.id, c.company_id, c.employee_id, c.amount, c.commission_cash_tx_id
              FROM (' . implode(' UNION ALL ', $parts) . ') c';

    $rows = report_run($sql, $types, $params);
    $map  = [];
    foreach ($rows as $row) {
        $empId  = (int) ($row['employee_id'] ?? 0);
        $lineId = (int) ($row['id'] ?? 0);
        $amt    = round((float) ($row['amount'] ?? 0), 2);
        $txId   = (int) ($row['commission_cash_tx_id'] ?? 0);
        $cid    = (int) ($row['company_id'] ?? 0);
        if ($empId <= 0 || $amt <= 0) {
            continue;
        }
        if (!isset($map[$empId])) {
            $map[$empId] = ['total' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'unpaid_ids' => [], 'company_id' => $cid];
        }
        $map[$empId]['total'] += $amt;
        if ($txId > 0) {
            $map[$empId]['paid'] += $amt;
        } else {
            $map[$empId]['unpaid'] += $amt;
            if ($lineId > 0) {
                $map[$empId]['unpaid_ids'][] = $lineId;
            }
        }
    }
    foreach ($map as &$m) {
        $m['total']  = round($m['total'], 2);
        $m['paid']   = round($m['paid'], 2);
        $m['unpaid'] = round($m['unpaid'], 2);
    }
    unset($m);
    return $map;
}

/**
 * Rekap total hak komisi per karyawan (`employee_id`) untuk kompatibilitas pemanggil lama.
 *
 * @return array<int, float>
 */
function dispatch_driver_commissions(array $f): array
{
    $details = dispatch_driver_commission_details($f);
    $map = [];
    foreach ($details as $empId => $d) {
        $map[(int) $empId] = (float) ($d['total'] ?? 0);
    }
    return $map;
}

/** Beban kerja & hak komisi per driver/kru: jumlah tugas, selesai, berjalan, hari bertugas, dan status komisi. */
function dispatch_driver_load(array $f): array
{
    $s = dispatch_assign_source($f);
    $rows = report_run("SELECT e.id, e.company_id, e.name, e.code,
        COUNT(*) AS tugas,
        COALESCE(SUM(ta.ended_at IS NOT NULL), 0) AS selesai,
        COALESCE(SUM(ta.ended_at IS NULL), 0) AS berjalan,
        COUNT(DISTINCT DATE(ta.started_at)) AS hari
        FROM trip_assignments ta
        JOIN employees e ON e.id = ta.employee_id
        WHERE {$s['where']}
        GROUP BY e.id, e.company_id, e.name, e.code
        ORDER BY tugas DESC, e.name ASC", $s['types'], $s['params']);

    $commDet = dispatch_driver_commission_details($f);
    $seen    = [];
    foreach ($rows as &$r) {
        $empId = (int) ($r['id'] ?? 0);
        $seen[$empId]       = true;
        $cd                 = $commDet[$empId] ?? ['total' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'unpaid_ids' => []];
        $r['company_id']    = (int) ($r['company_id'] ?? ($cd['company_id'] ?? 0));
        $r['komisi']        = (float) $cd['total'];
        $r['komisi_paid']   = (float) $cd['paid'];
        $r['komisi_unpaid'] = (float) $cd['unpaid'];
        $r['unpaid_cost_ids'] = $cd['unpaid_ids'];
    }
    unset($r);

    // Sertakan karyawan/kru (mis. kernet/montir atau driver dengan komisi tanpa row trip_assignments) yang memiliki komisi > 0.
    $missingIds = [];
    foreach ($commDet as $empId => $cd) {
        if ((float) ($cd['total'] ?? 0) > 0 && empty($seen[$empId])) {
            $missingIds[] = (int) $empId;
        }
    }
    if ($missingIds) {
        $ph   = implode(',', array_fill(0, count($missingIds), '?'));
        $emps = report_run(
            "SELECT id, company_id, name, code FROM employees WHERE id IN ({$ph}) ORDER BY name ASC",
            str_repeat('i', count($missingIds)),
            $missingIds
        );
        foreach ($emps as $em) {
            $empId  = (int) $em['id'];
            $cd     = $commDet[$empId] ?? ['total' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'unpaid_ids' => []];
            $rows[] = [
                'id'              => $empId,
                'company_id'      => (int) ($em['company_id'] ?? ($cd['company_id'] ?? 0)),
                'name'            => (string) ($em['name'] ?? ''),
                'code'            => (string) ($em['code'] ?? ''),
                'tugas'           => 0,
                'selesai'         => 0,
                'berjalan'        => 0,
                'hari'            => 0,
                'komisi'          => (float) $cd['total'],
                'komisi_paid'     => (float) $cd['paid'],
                'komisi_unpaid'   => (float) $cd['unpaid'],
                'unpaid_cost_ids' => $cd['unpaid_ids'],
            ];
        }
    }
    return $rows;
}

/** Detail penugasan per periode (1 baris = 1 penugasan, mendukung filter pencarian q). */
function dispatch_details(array $f): array
{
    $s  = dispatch_assign_source($f);
    $uk = report_scope('v.company_id', $f); // kendaraan tenant lain tidak pernah ikut ter-JOIN
    // Klausa ON LEFT JOIN berada SEBELUM WHERE → placeholder-nya juga lebih dulu.
    $on      = $uk[0] !== '' ? ' AND ' . $uk[0] : '';
    $docExpr = dispatch_doc_expr('ta');
    $where   = $s['where'];
    $types   = $uk[1] . $s['types'];
    $params  = array_merge($uk[2], $s['params']);

    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $like    = '%' . $q . '%';
        $where  .= " AND (e.name LIKE ? OR e.code LIKE ? OR v.vehicle_number LIKE ? OR ta.reason LIKE ? OR ({$docExpr}) LIKE ?)";
        $types  .= 'sssss';
        array_push($params, $like, $like, $like, $like, $like);
    }

    return report_run("SELECT ta.id, ta.employee_id AS driver_id, ta.booking_type, ta.booking_id, ta.started_at, ta.ended_at, ta.reason,
        e.name AS driver_name, e.code AS driver_code,
        v.vehicle_number, v.vehicle_color,
        {$docExpr} AS document_number
        FROM trip_assignments ta
        LEFT JOIN employees e ON e.id = ta.employee_id
        LEFT JOIN vehicles v  ON v.id = ta.vehicle_id{$on}
        WHERE {$where}
        ORDER BY ta.started_at ASC, ta.id ASC", $types, $params);
}

/** Semua angka penjadwalan sekaligus — halaman & export identik. */
function dispatch_all(array $f): array
{
    return [
        'summary' => dispatch_summary($f),
        'drivers' => dispatch_driver_load($f),
        'details' => dispatch_details($f),
    ];
}

/** Label status satu baris detail. */
function dispatch_status_label(?string $ended_at): string
{
    return $ended_at === null ? 'Berjalan' : 'Selesai';
}

/** Tanggal & jam ringkas untuk kolom tabel (tanpa detik). */
function dispatch_when(?string $dt): string
{
    return $dt === null || $dt === '' ? '-' : substr($dt, 0, 16);
}

/**
 * Durasi trip dalam menit; nullable kalau started_at tidak bisa diparse.
 * Tugas yang masih berjalan dihitung sampai `$now` — walau started_at berada di
 * masa depan relatif jam server (fixture/selisih tz), hasilnya dibulatkan 0,
 * bukan null: durasi negatif bukan sinyal galat di sini.
 * ponytail: presisi menit cukup untuk rekap; ganti ke TIMESTAMPDIFF di SQL kalau
 * perlu akumulasi lintas zona waktu.
 */
function dispatch_duration(?string $started_at, ?string $ended_at, ?int $now = null): ?int
{
    if ($started_at === null || $started_at === '') {
        return null;
    }
    $a = strtotime($started_at);
    if ($a === false) {
        return null;
    }
    $b = $ended_at === null || $ended_at === '' ? ($now ?? time()) : strtotime($ended_at);
    if ($b === false) {
        return null;
    }
    return max(0, intdiv($b - $a, 60));
}

/** Menit → "3j 15m" (null = '-'). */
function dispatch_duration_label(?int $min): string
{
    if ($min === null) {
        return '-';
    }
    return intdiv($min, 60) . 'j ' . ($min % 60) . 'm';
}

/** Total kolom <tfoot> untuk tabel beban kerja driver. */
function dispatch_totals(array $rows, array $keys): array
{
    $t = array_fill_keys($keys, 0);
    foreach ($rows as $r) {
        foreach ($keys as $k) {
            if (in_array($k, ['komisi', 'komisi_paid', 'komisi_unpaid'], true)) {
                $t[$k] = (float) $t[$k] + (float) ($r[$k] ?? 0);
            } else {
                $t[$k] += (int) ($r[$k] ?? 0);
            }
        }
    }
    return $t;
}
