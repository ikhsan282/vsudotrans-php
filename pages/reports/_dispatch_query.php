<?php
/**
 * Laporan Penjadwalan Driver — SATU sumber query untuk halaman & export.
 *
 * Sumber: `trip_assignments` (penugasan = 1 baris, termasuk driver pengganti),
 * `booking_cost_lines` (komisi kru/driver), `employees`, `vehicles`, dan booking
 * (travel/rental/tour) untuk nomor dokumen, rute, pelanggan & status trip.
 *
 * Semua query di-scope company_scope()/report_scope(): klausa tenant SELALU
 * ditulis di kolom tabel sendiri (bukan hasil LEFT JOIN opsional) agar tenant
 * lain tidak pernah lolos.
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
 * Filter UI khusus Laporan Penjadwalan Driver (mewarisi report_ui_filter()).
 */
function dispatch_ui_filter(?array $in = null): array
{
    $src = $in ?? $_GET;
    $f   = report_ui_filter($src);

    $commStatus = trim((string) ($src['comm_status'] ?? 'all'));
    if (!in_array($commStatus, ['all', 'unpaid', 'ready', 'paid', 'none'], true)) {
        $commStatus = 'all';
    }

    $empType = trim((string) ($src['emp_type'] ?? 'all'));
    if (!in_array($empType, ['all', 'Internal', 'Eksternal'], true)) {
        $empType = 'all';
    }

    $assignStatus = trim((string) ($src['assign_status'] ?? 'all'));
    if (!in_array($assignStatus, ['all', 'done', 'active'], true)) {
        $assignStatus = 'all';
    }

    $f['comm_status']   = $commStatus;
    $f['emp_type']      = $empType;
    $f['assign_status'] = $assignStatus;
    return $f;
}

/** Subjudul periode lengkap termasuk filter khusus penjadwalan driver. */
function dispatch_period_subtitle(array $f): string
{
    $sub = report_period_subtitle($f);
    $cs  = (string) ($f['comm_status'] ?? 'all');
    if ($cs !== '' && $cs !== 'all') {
        $csMap = [
            'unpaid' => 'Ada Belum Dibayar',
            'ready'  => 'Ada Siap Cair',
            'paid'   => 'Sudah Lunas',
            'none'   => 'Tanpa Komisi',
        ];
        $sub .= ' · Komisi: ' . ($csMap[$cs] ?? $cs);
    }
    $et = (string) ($f['emp_type'] ?? 'all');
    if ($et === 'Internal' || $et === 'Eksternal') {
        $sub .= ' · Tipe Kru: ' . ($et === 'Eksternal' ? 'Mitra / Eksternal' : 'Internal');
    }
    $as = (string) ($f['assign_status'] ?? 'all');
    if ($as === 'done' || $as === 'active') {
        $sub .= ' · Tugas: ' . ($as === 'done' ? 'Selesai' : 'Berjalan');
    }
    return $sub;
}

/**
 * Hitung status masa berlaku SIM karyawan (`employees.sim_due`).
 *
 * @return array{status:string, days_left:?int, label:string}
 */
function dispatch_sim_status(?string $simDue, ?string $today = null): array
{
    $simDue = trim((string) $simDue);
    if ($simDue === '' || $simDue === '0000-00-00') {
        return ['status' => 'none', 'days_left' => null, 'label' => 'Belum Diisi'];
    }
    $tsDue = strtotime($simDue);
    if ($tsDue === false) {
        return ['status' => 'none', 'days_left' => null, 'label' => 'Belum Diisi'];
    }
    $tsToday  = strtotime($today ?? date('Y-m-d'));
    $daysLeft = (int) round(($tsDue - $tsToday) / 86400);
    if ($daysLeft < 0) {
        return [
            'status'    => 'expired',
            'days_left' => $daysLeft,
            'label'     => 'SIM Expired (' . abs($daysLeft) . 'h lalu)',
        ];
    }
    if ($daysLeft <= 30) {
        return [
            'status'    => 'warning',
            'days_left' => $daysLeft,
            'label'     => $daysLeft === 0 ? 'SIM Habis Hari Ini' : ('SIM H-' . $daysLeft),
        ];
    }
    return [
        'status'    => 'ok',
        'days_left' => $daysLeft,
        'label'     => 'SIM Aktif',
    ];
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
 * + filter opsional driver_id, emp_type, assign_status.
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

    $driverId = max(0, (int) ($f['driver_id'] ?? 0));
    if ($driverId > 0) {
        $cond    .= " AND {$alias}.employee_id = ?";
        $types   .= 'i';
        $params[] = $driverId;
    }

    $assignStatus = (string) ($f['assign_status'] ?? 'all');
    if ($assignStatus === 'done') {
        $cond .= " AND {$alias}.ended_at IS NOT NULL";
    } elseif ($assignStatus === 'active') {
        $cond .= " AND {$alias}.ended_at IS NULL";
    }

    $empType = (string) ($f['emp_type'] ?? 'all');
    if ($empType === 'Internal' || $empType === 'Eksternal') {
        $cond    .= " AND EXISTS (SELECT 1 FROM employees emp_f WHERE emp_f.id = {$alias}.employee_id AND COALESCE(emp_f.employment_type, 'Internal') = ?)";
        $types   .= 's';
        $params[] = $empType;
    }

    return ['where' => $cond, 'types' => $types, 'params' => $params];
}

/**
 * Rincian baris hak komisi per trip/booking (`booking_cost_lines`) dalam periode filter.
 * Satu sumber kebenaran untuk agregasi komisi driver, modal rincian trip, slip PDF,
 * pesan WhatsApp, dan sheet Rincian Komisi pada export XLSX.
 *
 * @return array<int, array<string, mixed>>
 */
function dispatch_commission_lines(array $f): array
{
    finance_ensure_schema();
    $btList       = dispatch_bt_list($f);
    $hasBt        = static fn (string $k): bool => !$btList || in_array($k, $btList, true);
    $hasTour      = report_has_tour_table();
    $parts        = [];
    $types        = '';
    $params       = [];
    $latestStatus = static fn (string $typeExpr, string $idExpr): string =>
        report_latest_status_sql($typeExpr, $idExpr);
    $notCancelled = static fn (string $typeExpr, string $idExpr): string =>
        report_not_cancelled_sql($typeExpr, $idExpr);

    if ($hasBt('travel')) {
        [$w, $wt, $wp] = report_scope('tb.company_id', $f);
        $stExpr  = $latestStatus("'travel'", 'tb.id');
        $parts[] = "SELECT bcl.id, bcl.company_id, bcl.booking_type, bcl.booking_id, bcl.employee_id,
                           bcl.cost_type, bcl.description, bcl.note, bcl.amount, bcl.commission_cash_tx_id,
                           tb.document_number, tb.date AS trip_date, COALESCE(tb.time, '') AS trip_time,
                           {$stExpr} AS booking_status,
                           COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(tpc.name, ''), NULLIF(tdc.name, '')), ''), NULLIF(tb.pickup_address, ''), '-') AS route_label,
                           COALESCE(tpax.name, '') AS passenger_name,
                           0 AS is_orphan
                      FROM travel_ticket_bookings tb
                      JOIN booking_cost_lines bcl
                        ON bcl.booking_type = 'travel' AND bcl.booking_id = tb.id AND bcl.company_id = tb.company_id
                      LEFT JOIN cities tpc ON tpc.id = tb.pickup_point_city_id
                      LEFT JOIN cities tdc ON tdc.id = tb.delivery_point_city_id
                      LEFT JOIN passengers tpax ON tpax.id = tb.passenger_id AND tpax.company_id = tb.company_id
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
        $stExpr  = $latestStatus("'rental'", 'rb.id');
        $parts[] = "SELECT bcl.id, bcl.company_id, bcl.booking_type, bcl.booking_id, bcl.employee_id,
                           bcl.cost_type, bcl.description, bcl.note, bcl.amount, bcl.commission_cash_tx_id,
                           rb.document_number, COALESCE(rb.start_date, rb.date) AS trip_date, COALESCE(rb.time, '') AS trip_time,
                           {$stExpr} AS booking_status,
                           COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(rpc.name, ''), NULLIF(rdc.name, '')), ''), NULLIF(rb.trip, ''), NULLIF(rb.pickup_address, ''), '-') AS route_label,
                           COALESCE(rpax.name, '') AS passenger_name,
                           0 AS is_orphan
                      FROM rental_car_bookings rb
                      JOIN booking_cost_lines bcl
                        ON bcl.booking_type = 'rental' AND bcl.booking_id = rb.id AND bcl.company_id = rb.company_id
                      LEFT JOIN cities rpc ON rpc.id = rb.pickup_point_city_id
                      LEFT JOIN cities rdc ON rdc.id = rb.delivery_point_city_id
                      LEFT JOIN passengers rpax ON rpax.id = rb.passenger_id AND rpax.company_id = rb.company_id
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
        $stExpr  = $latestStatus("'tour'", 'trb.id');
        $parts[] = "SELECT bcl.id, bcl.company_id, bcl.booking_type, bcl.booking_id, bcl.employee_id,
                           bcl.cost_type, bcl.description, bcl.note, bcl.amount, bcl.commission_cash_tx_id,
                           trb.document_number, trb.date AS trip_date, COALESCE(trb.time, '') AS trip_time,
                           {$stExpr} AS booking_status,
                           COALESCE(NULLIF(tp.name, ''), NULLIF(tp.destination, ''), 'Paket Wisata') AS route_label,
                           COALESCE(trpax.name, '') AS passenger_name,
                           0 AS is_orphan
                      FROM tour_bookings trb
                      JOIN booking_cost_lines bcl
                        ON bcl.booking_type = 'tour' AND bcl.booking_id = trb.id AND bcl.company_id = trb.company_id
                      LEFT JOIN tour_packages tp ON tp.id = trb.package_id AND tp.company_id = trb.company_id
                      LEFT JOIN passengers trpax ON trpax.id = trb.passenger_id AND trpax.company_id = trb.company_id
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
    $parts[] = "SELECT bcl.id, bcl.company_id, bcl.booking_type, bcl.booking_id, bcl.employee_id,
                       bcl.cost_type, bcl.description, bcl.note, bcl.amount, bcl.commission_cash_tx_id,
                       '' AS document_number, DATE(bcl.created_date) AS trip_date, '' AS trip_time,
                       'done' AS booking_status,
                       COALESCE(NULLIF(bcl.description, ''), '-') AS route_label,
                       '' AS passenger_name,
                       1 AS is_orphan
                  FROM booking_cost_lines bcl
                  LEFT JOIN travel_ticket_bookings tb
                         ON bcl.booking_type = 'travel' AND tb.id = bcl.booking_id AND tb.company_id = bcl.company_id
                  LEFT JOIN rental_car_bookings rb
                         ON bcl.booking_type = 'rental' AND rb.id = bcl.booking_id AND rb.company_id = bcl.company_id{$trbJoin}
                 WHERE {$orpCond}";
    $types  .= $orpTypes;
    $params  = array_merge($params, $orpParams);

    if (!$parts) {
        return [];
    }

    $outerWhere = ['1=1'];
    $driverId   = max(0, (int) ($f['driver_id'] ?? 0));
    if ($driverId > 0) {
        $outerWhere[] = 'c.employee_id = ?';
        $types       .= 'i';
        $params[]     = $driverId;
    }
    $empType = (string) ($f['emp_type'] ?? 'all');
    if ($empType === 'Internal' || $empType === 'Eksternal') {
        $outerWhere[] = "COALESCE(e.employment_type, 'Internal') = ?";
        $types       .= 's';
        $params[]     = $empType;
    }

    $sql = 'SELECT c.id, c.company_id, c.booking_type, c.booking_id, c.employee_id,
                   c.cost_type, c.description, c.note, c.amount, c.commission_cash_tx_id,
                   c.document_number, c.trip_date, c.trip_time, c.booking_status,
                   c.route_label, c.passenger_name, c.is_orphan,
                   COALESCE(e.name, \'\') AS employee_name,
                   COALESCE(e.code, \'\') AS employee_code,
                   COALESCE(e.phone_number, \'\') AS employee_phone,
                   COALESCE(e.employment_type, \'Internal\') AS employment_type,
                   COALESCE(ct.date, \'\') AS cash_date,
                   COALESCE(ct.description, \'\') AS cash_desc
              FROM (' . implode(' UNION ALL ', $parts) . ') c
              LEFT JOIN employees e ON e.id = c.employee_id
              LEFT JOIN cash_transactions ct ON ct.id = c.commission_cash_tx_id AND ct.company_id = c.company_id
             WHERE ' . implode(' AND ', $outerWhere) . '
             ORDER BY c.trip_date ASC, c.id ASC';

    $rows = report_run($sql, $types, $params);
    foreach ($rows as &$r) {
        $r['id']                    = (int) ($r['id'] ?? 0);
        $r['company_id']            = (int) ($r['company_id'] ?? 0);
        $r['booking_id']            = (int) ($r['booking_id'] ?? 0);
        $r['employee_id']           = (int) ($r['employee_id'] ?? 0);
        $r['amount']                = round((float) ($r['amount'] ?? 0), 2);
        $r['commission_cash_tx_id'] = (int) ($r['commission_cash_tx_id'] ?? 0);
        $r['is_orphan']             = (int) ($r['is_orphan'] ?? 0);

        $st      = (string) ($r['booking_status'] ?? 'draft');
        $isPaid  = $r['commission_cash_tx_id'] > 0;
        $isReady = !$isPaid && ($st === 'done' || $r['is_orphan'] === 1);
        $isPend  = !$isPaid && !$isReady;

        $r['is_paid']              = $isPaid;
        $r['is_ready']             = $isReady;
        $r['is_pending']           = $isPend;
        $r['booking_status_label'] = $r['is_orphan'] === 1 ? 'Manual' : booking_status_label($st);
        $r['phone_62']             = normalize_phone_62((string) ($r['employee_phone'] ?? ''));
    }
    unset($r);
    return $rows;
}

/**
 * Agregasi hak komisi per karyawan (`employee_id`) beserta pemisahan:
 * - paid (sudah tertaut commission_cash_tx_id)
 * - ready / Siap Cair (belum bayar & status trip 'done' atau baris manual/orphan)
 * - pending / Estimasi (belum bayar & status trip masih draft/scheduled/on_trip)
 * - unpaid = ready + pending
 *
 * @return array<int, array<string, mixed>>
 */
function dispatch_driver_commission_details(array $f, ?array $preloadedLines = null): array
{
    $rows = $preloadedLines ?? dispatch_commission_lines($f);
    $map  = [];
    $seenTrips = [];

    foreach ($rows as $row) {
        $empId  = (int) ($row['employee_id'] ?? 0);
        $lineId = (int) ($row['id'] ?? 0);
        $amt    = round((float) ($row['amount'] ?? 0), 2);
        $cid    = (int) ($row['company_id'] ?? 0);
        if ($empId <= 0 || $amt <= 0) {
            continue;
        }
        if (!isset($map[$empId])) {
            $map[$empId] = [
                'total'       => 0.0,
                'paid'        => 0.0,
                'unpaid'      => 0.0,
                'ready'       => 0.0,
                'pending'     => 0.0,
                'unpaid_ids'  => [],
                'ready_ids'   => [],
                'pending_ids' => [],
                'trip_count'  => 0,
                'company_id'  => $cid,
            ];
            $seenTrips[$empId] = [];
        }

        $tripKey = ($row['booking_type'] ?? '') . ':' . ($row['booking_id'] ?? 0) . ':' . $lineId;
        $bkKey   = ((int) ($row['booking_id'] ?? 0)) > 0
            ? (($row['booking_type'] ?? '') . ':' . (int) ($row['booking_id'] ?? 0))
            : $tripKey;
        if (!isset($seenTrips[$empId][$bkKey])) {
            $seenTrips[$empId][$bkKey] = true;
            $map[$empId]['trip_count']++;
        }

        $map[$empId]['total'] += $amt;
        if (!empty($row['is_paid'])) {
            $map[$empId]['paid'] += $amt;
        } else {
            $map[$empId]['unpaid'] += $amt;
            if ($lineId > 0) {
                $map[$empId]['unpaid_ids'][] = $lineId;
            }
            if (!empty($row['is_ready'])) {
                $map[$empId]['ready'] += $amt;
                if ($lineId > 0) {
                    $map[$empId]['ready_ids'][] = $lineId;
                }
            } else {
                $map[$empId]['pending'] += $amt;
                if ($lineId > 0) {
                    $map[$empId]['pending_ids'][] = $lineId;
                }
            }
        }
    }

    foreach ($map as &$m) {
        $m['total']   = round($m['total'], 2);
        $m['paid']    = round($m['paid'], 2);
        $m['unpaid']  = round($m['unpaid'], 2);
        $m['ready']   = round($m['ready'], 2);
        $m['pending'] = round($m['pending'], 2);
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
    $map     = [];
    foreach ($details as $empId => $d) {
        $map[(int) $empId] = (float) ($d['total'] ?? 0);
    }
    return $map;
}

/** Kartu ringkasan: total penugasan, selesai, berjalan, driver aktif, dan total hak komisi. */
function dispatch_summary(array $f, ?array $preloadedLines = null): array
{
    $s = dispatch_assign_source($f);
    $r = report_run("SELECT COUNT(*) AS total,
        COALESCE(SUM(ta.ended_at IS NOT NULL), 0) AS selesai,
        COALESCE(SUM(ta.ended_at IS NULL), 0) AS berjalan,
        COUNT(DISTINCT ta.employee_id) AS driver
        FROM trip_assignments ta WHERE {$s['where']}", $s['types'], $s['params']);
    $x = $r[0] ?? [];

    $commDet = dispatch_driver_commission_details($f, $preloadedLines);
    $totKom  = 0.0;
    $totPaid = 0.0;
    $totUnp  = 0.0;
    $totRdy  = 0.0;
    $totPnd  = 0.0;
    foreach ($commDet as $cd) {
        $totKom  += (float) ($cd['total'] ?? 0);
        $totPaid += (float) ($cd['paid'] ?? 0);
        $totUnp  += (float) ($cd['unpaid'] ?? 0);
        $totRdy  += (float) ($cd['ready'] ?? 0);
        $totPnd  += (float) ($cd['pending'] ?? 0);
    }
    return [
        'total'                => (int) ($x['total'] ?? 0),
        'selesai'              => (int) ($x['selesai'] ?? 0),
        'berjalan'             => (int) ($x['berjalan'] ?? 0),
        'driver'               => (int) ($x['driver'] ?? 0),
        'total_komisi'         => round($totKom, 2),
        'total_komisi_paid'    => round($totPaid, 2),
        'total_komisi_unpaid'  => round($totUnp, 2),
        'total_komisi_ready'   => round($totRdy, 2),
        'total_komisi_pending' => round($totPnd, 2),
    ];
}

/** Beban kerja & hak komisi per driver/kru: jumlah tugas, selesai, berjalan, hari bertugas, SIM, dan status komisi. */
function dispatch_driver_load(array $f, ?array $preloadedLines = null): array
{
    $s    = dispatch_assign_source($f);
    $rows = report_run("SELECT e.id, e.company_id, e.name, e.code,
        COALESCE(e.employment_type, 'Internal') AS employment_type,
        COALESCE(e.phone_number, '') AS phone_number,
        e.sim_due,
        COALESCE(e.job_position, '') AS job_position,
        COALESCE(e.bank_name, '') AS bank_name,
        COALESCE(e.account_number, '') AS account_number,
        COALESCE(e.account_name, '') AS account_name,
        COUNT(*) AS tugas,
        COALESCE(SUM(ta.ended_at IS NOT NULL), 0) AS selesai,
        COALESCE(SUM(ta.ended_at IS NULL), 0) AS berjalan,
        COUNT(DISTINCT DATE(ta.started_at)) AS hari
        FROM trip_assignments ta
        JOIN employees e ON e.id = ta.employee_id
        WHERE {$s['where']}
        GROUP BY e.id, e.company_id, e.name, e.code, e.employment_type, e.phone_number,
                 e.sim_due, e.job_position, e.bank_name, e.account_number, e.account_name
        ORDER BY tugas DESC, e.name ASC", $s['types'], $s['params']);

    $commDet = dispatch_driver_commission_details($f, $preloadedLines);
    $seen    = [];
    $enrich  = static function (array $base, array $cd): array {
        $sim = dispatch_sim_status($base['sim_due'] ?? null);
        $base['company_id']        = (int) ($base['company_id'] ?? ($cd['company_id'] ?? 0));
        $base['employment_type']   = (string) ($base['employment_type'] ?? 'Internal');
        $base['phone_number']      = (string) ($base['phone_number'] ?? '');
        $base['phone_62']          = normalize_phone_62($base['phone_number']);
        $base['sim_due']           = $base['sim_due'] ?? null;
        $base['sim_alert']         = $sim['status'];
        $base['sim_days_left']     = $sim['days_left'];
        $base['sim_label']         = $sim['label'];
        $base['tugas']             = (int) ($base['tugas'] ?? 0);
        $base['selesai']           = (int) ($base['selesai'] ?? 0);
        $base['berjalan']          = (int) ($base['berjalan'] ?? 0);
        $base['hari']              = (int) ($base['hari'] ?? 0);
        $base['komisi']            = (float) ($cd['total'] ?? 0);
        $base['komisi_paid']       = (float) ($cd['paid'] ?? 0);
        $base['komisi_unpaid']     = (float) ($cd['unpaid'] ?? 0);
        $base['komisi_ready']      = (float) ($cd['ready'] ?? 0);
        $base['komisi_pending']    = (float) ($cd['pending'] ?? 0);
        $base['unpaid_cost_ids']   = $cd['unpaid_ids'] ?? [];
        $base['ready_cost_ids']    = $cd['ready_ids'] ?? [];
        $base['pending_cost_ids']  = $cd['pending_ids'] ?? [];
        $base['komisi_trip_count'] = (int) ($cd['trip_count'] ?? 0);
        return $base;
    };

    $emptyCd = [
        'total' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'ready' => 0.0, 'pending' => 0.0,
        'unpaid_ids' => [], 'ready_ids' => [], 'pending_ids' => [], 'trip_count' => 0,
    ];

    foreach ($rows as &$r) {
        $empId        = (int) ($r['id'] ?? 0);
        $seen[$empId] = true;
        $r            = $enrich($r, $commDet[$empId] ?? $emptyCd);
    }
    unset($r);

    // Sertakan karyawan/kru (mis. kernet/montir/tour guide tanpa row trip_assignments) yang memiliki komisi > 0.
    $missingIds = [];
    foreach ($commDet as $empId => $cd) {
        if ((float) ($cd['total'] ?? 0) > 0 && empty($seen[$empId])) {
            $missingIds[] = (int) $empId;
        }
    }
    if ($missingIds) {
        $ph   = implode(',', array_fill(0, count($missingIds), '?'));
        $emps = report_run(
            "SELECT id, company_id, name, code,
                    COALESCE(employment_type, 'Internal') AS employment_type,
                    COALESCE(phone_number, '') AS phone_number,
                    sim_due,
                    COALESCE(job_position, '') AS job_position,
                    COALESCE(bank_name, '') AS bank_name,
                    COALESCE(account_number, '') AS account_number,
                    COALESCE(account_name, '') AS account_name
               FROM employees WHERE id IN ({$ph}) ORDER BY name ASC",
            str_repeat('i', count($missingIds)),
            $missingIds
        );
        foreach ($emps as $em) {
            $empId  = (int) $em['id'];
            $em['tugas']    = 0;
            $em['selesai']  = 0;
            $em['berjalan'] = 0;
            $em['hari']     = 0;
            $rows[] = $enrich($em, $commDet[$empId] ?? $emptyCd);
        }
    }

    $commStatus = (string) ($f['comm_status'] ?? 'all');
    if ($commStatus !== '' && $commStatus !== 'all') {
        $rows = array_values(array_filter($rows, static function (array $r) use ($commStatus): bool {
            $tot = (float) ($r['komisi'] ?? 0);
            $unp = (float) ($r['komisi_unpaid'] ?? 0);
            $rdy = (float) ($r['komisi_ready'] ?? 0);
            return match ($commStatus) {
                'unpaid' => $unp > 0.01,
                'ready'  => $rdy > 0.01,
                'paid'   => $tot > 0.01 && $unp <= 0.01,
                'none'   => $tot <= 0.01,
                default  => true,
            };
        }));
    }

    return $rows;
}

/**
 * Filter baris beban kerja driver berdasarkan pencarian `q` (sinkron antar UI & export).
 *
 * @param array<int, array<string, mixed>> $drivers
 * @param array<int, array<string, mixed>> $details
 * @return array<int, array<string, mixed>>
 */
function dispatch_filter_drivers_by_q(array $drivers, array $details, string $q): array
{
    $qNeedle = trim($q);
    if ($qNeedle === '') {
        return $drivers;
    }
    $matchedDrvIds = [];
    foreach ($details as $drRow) {
        $did = (int) ($drRow['driver_id'] ?? 0);
        if ($did > 0) {
            $matchedDrvIds[$did] = true;
        }
    }
    return array_values(array_filter($drivers, static function (array $r) use ($qNeedle, $matchedDrvIds): bool {
        $idMatch    = isset($matchedDrvIds[(int) ($r['id'] ?? 0)]);
        $nameMatch  = stripos((string) ($r['name'] ?? ''), $qNeedle) !== false;
        $codeMatch  = stripos((string) ($r['code'] ?? ''), $qNeedle) !== false;
        $phoneMatch = stripos((string) ($r['phone_number'] ?? ''), $qNeedle) !== false;
        return $idMatch || $nameMatch || $codeMatch || $phoneMatch;
    }));
}

/** Detail penugasan per periode (1 baris = 1 penugasan, diperkaya Rute, Pelanggan, Merk/Model, & Komisi Trip). */
function dispatch_details(array $f, ?array $preloadedLines = null): array
{
    $s  = dispatch_assign_source($f);
    $uk = report_scope('v.company_id', $f); // kendaraan tenant lain tidak pernah ikut ter-JOIN
    // Klausa ON LEFT JOIN berada SEBELUM WHERE -> placeholder-nya juga lebih dulu.
    $on      = $uk[0] !== '' ? ' AND ' . $uk[0] : '';
    $docExpr = dispatch_doc_expr('ta');
    $hasTour = report_has_tour_table();
    $where   = $s['where'];
    $types   = $uk[1] . $s['types'];
    $params  = array_merge($uk[2], $s['params']);

    $tourJoin = $hasTour
        ? " LEFT JOIN tour_bookings trb ON ta.booking_type = 'tour' AND trb.id = ta.booking_id AND trb.company_id = ta.company_id
            LEFT JOIN tour_packages tp ON tp.id = trb.package_id AND tp.company_id = trb.company_id
            LEFT JOIN passengers trpax ON trpax.id = trb.passenger_id AND trpax.company_id = trb.company_id"
        : '';

    $routeExpr = $hasTour
        ? "CASE ta.booking_type
               WHEN 'travel' THEN COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(tpc.name, ''), NULLIF(tdc.name, '')), ''), NULLIF(tb.pickup_address, ''), '-')
               WHEN 'tour'   THEN COALESCE(NULLIF(tp.name, ''), NULLIF(tp.destination, ''), 'Paket Wisata')
               ELSE COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(rpc.name, ''), NULLIF(rdc.name, '')), ''), NULLIF(rb.trip, ''), NULLIF(rb.pickup_address, ''), '-')
           END"
        : "CASE ta.booking_type
               WHEN 'travel' THEN COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(tpc.name, ''), NULLIF(tdc.name, '')), ''), NULLIF(tb.pickup_address, ''), '-')
               ELSE COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(rpc.name, ''), NULLIF(rdc.name, '')), ''), NULLIF(rb.trip, ''), NULLIF(rb.pickup_address, ''), '-')
           END";

    $paxExpr = $hasTour
        ? "CASE ta.booking_type
               WHEN 'travel' THEN COALESCE(tpax.name, '')
               WHEN 'tour'   THEN COALESCE(trpax.name, '')
               ELSE COALESCE(rpax.name, '')
           END"
        : "CASE ta.booking_type
               WHEN 'travel' THEN COALESCE(tpax.name, '')
               ELSE COALESCE(rpax.name, '')
           END";

    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $like    = '%' . $q . '%';
        $where  .= " AND (e.name LIKE ? OR e.code LIKE ? OR v.vehicle_number LIKE ? OR ta.reason LIKE ? OR ({$docExpr}) LIKE ? OR ({$routeExpr}) LIKE ? OR ({$paxExpr}) LIKE ?)";
        $types  .= 'sssssss';
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
    }

    $rows = report_run("SELECT ta.id, ta.company_id, ta.employee_id AS driver_id, ta.booking_type, ta.booking_id,
        ta.started_at, ta.ended_at, ta.reason,
        e.name AS driver_name, e.code AS driver_code,
        COALESCE(e.employment_type, 'Internal') AS employment_type,
        v.vehicle_number, v.vehicle_color,
        TRIM(CONCAT_WS(' ', bv.name, mu.name)) AS brand_model,
        {$docExpr} AS document_number,
        {$routeExpr} AS route_label,
        {$paxExpr} AS passenger_name
        FROM trip_assignments ta
        LEFT JOIN employees e ON e.id = ta.employee_id
        LEFT JOIN vehicles v  ON v.id = ta.vehicle_id{$on}
        LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id AND bv.company_id = v.company_id
        LEFT JOIN model_units mu ON mu.id = v.model_unit_id AND mu.company_id = v.company_id
        LEFT JOIN travel_ticket_bookings tb ON ta.booking_type = 'travel' AND tb.id = ta.booking_id AND tb.company_id = ta.company_id
        LEFT JOIN cities tpc ON tpc.id = tb.pickup_point_city_id
        LEFT JOIN cities tdc ON tdc.id = tb.delivery_point_city_id
        LEFT JOIN passengers tpax ON tpax.id = tb.passenger_id AND tpax.company_id = tb.company_id
        LEFT JOIN rental_car_bookings rb ON ta.booking_type = 'rental' AND rb.id = ta.booking_id AND rb.company_id = ta.company_id
        LEFT JOIN cities rpc ON rpc.id = rb.pickup_point_city_id
        LEFT JOIN cities rdc ON rdc.id = rb.delivery_point_city_id
        LEFT JOIN passengers rpax ON rpax.id = rb.passenger_id AND rpax.company_id = rb.company_id{$tourJoin}
        WHERE {$where}
        ORDER BY ta.started_at ASC, ta.id ASC", $types, $params);

    $commLines = $preloadedLines ?? dispatch_commission_lines($f);
    $komMap    = [];
    foreach ($commLines as $cl) {
        $k = ($cl['booking_type'] ?? '') . ':' . (int) ($cl['booking_id'] ?? 0) . ':' . (int) ($cl['employee_id'] ?? 0);
        if (!isset($komMap[$k])) {
            $komMap[$k] = ['total' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'ready' => 0.0];
        }
        $amt = (float) ($cl['amount'] ?? 0);
        $komMap[$k]['total'] += $amt;
        if (!empty($cl['is_paid'])) {
            $komMap[$k]['paid'] += $amt;
        } else {
            $komMap[$k]['unpaid'] += $amt;
            if (!empty($cl['is_ready'])) {
                $komMap[$k]['ready'] += $amt;
            }
        }
    }

    foreach ($rows as &$r) {
        $k = ($r['booking_type'] ?? '') . ':' . (int) ($r['booking_id'] ?? 0) . ':' . (int) ($r['driver_id'] ?? 0);
        $km = $komMap[$k] ?? ['total' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0, 'ready' => 0.0];
        $r['trip_komisi']        = round($km['total'], 2);
        $r['trip_komisi_paid']   = round($km['paid'], 2);
        $r['trip_komisi_unpaid'] = round($km['unpaid'], 2);
        $r['trip_komisi_ready']  = round($km['ready'], 2);
    }
    unset($r);
    return $rows;
}

/**
 * Daftar booking aktif (non-cancelled, non-done) dalam periode yang belum memiliki
 * sopir/guide (trip_assignments kosong) atau belum memiliki unit armada (Travel/Rental).
 *
 * @return array<int, array<string, mixed>>
 */
function dispatch_unassigned_bookings(array $f): array
{
    $btList  = dispatch_bt_list($f);
    $hasBt   = static fn (string $k): bool => !$btList || in_array($k, $btList, true);
    $hasTour = report_has_tour_table();
    $parts   = [];
    $types   = '';
    $params  = [];
    $q       = trim((string) ($f['q'] ?? ''));

    if ($hasBt('travel')) {
        [$w, $wt, $wp] = report_scope('tb.company_id', $f);
        $stExpr  = report_latest_status_sql("'travel'", 'tb.id');
        $taExist = "EXISTS (SELECT 1 FROM trip_assignments ta WHERE ta.booking_type = 'travel' AND ta.booking_id = tb.id AND ta.company_id = tb.company_id)";
        $parts[] = "SELECT 'travel' AS booking_type, tb.id AS booking_id, tb.company_id,
                           tb.document_number, tb.date AS trip_date, COALESCE(tb.time, '') AS trip_time,
                           {$stExpr} AS booking_status,
                           COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(tpc.name, ''), NULLIF(tdc.name, '')), ''), NULLIF(tb.pickup_address, ''), '-') AS route_label,
                           COALESCE(tpax.name, '') AS passenger_name,
                           COALESCE(tv.vehicle_number, '') AS vehicle_number,
                           (CASE WHEN {$taExist} THEN 0 ELSE 1 END) AS missing_driver,
                           (CASE WHEN tb.vehicle_id IS NULL OR tb.vehicle_id = 0 THEN 1 ELSE 0 END) AS missing_vehicle
                      FROM travel_ticket_bookings tb
                      LEFT JOIN cities tpc ON tpc.id = tb.pickup_point_city_id
                      LEFT JOIN cities tdc ON tdc.id = tb.delivery_point_city_id
                      LEFT JOIN passengers tpax ON tpax.id = tb.passenger_id AND tpax.company_id = tb.company_id
                      LEFT JOIN vehicles tv ON tv.id = tb.vehicle_id AND tv.company_id = tb.company_id
                     WHERE " . ($w !== '' ? $w . ' AND ' : '')
            . "tb.date BETWEEN ? AND ?
                       AND {$stExpr} NOT IN ('cancelled', 'done')
                       AND (NOT {$taExist} OR tb.vehicle_id IS NULL OR tb.vehicle_id = 0)";
        $types  .= $wt . 'ss';
        $params  = array_merge($params, $wp, [$f['from'], $f['to']]);
    }

    if ($hasBt('rental')) {
        [$w, $wt, $wp] = report_scope('rb.company_id', $f);
        $stExpr  = report_latest_status_sql("'rental'", 'rb.id');
        $taExist = "EXISTS (SELECT 1 FROM trip_assignments ta WHERE ta.booking_type = 'rental' AND ta.booking_id = rb.id AND ta.company_id = rb.company_id)";
        $parts[] = "SELECT 'rental' AS booking_type, rb.id AS booking_id, rb.company_id,
                           rb.document_number, COALESCE(rb.start_date, rb.date) AS trip_date, COALESCE(rb.time, '') AS trip_time,
                           {$stExpr} AS booking_status,
                           COALESCE(NULLIF(CONCAT_WS(' → ', NULLIF(rpc.name, ''), NULLIF(rdc.name, '')), ''), NULLIF(rb.trip, ''), NULLIF(rb.pickup_address, ''), '-') AS route_label,
                           COALESCE(rpax.name, '') AS passenger_name,
                           COALESCE(rv.vehicle_number, '') AS vehicle_number,
                           (CASE WHEN {$taExist} THEN 0 ELSE 1 END) AS missing_driver,
                           (CASE WHEN rb.vehicle_id IS NULL OR rb.vehicle_id = 0 THEN 1 ELSE 0 END) AS missing_vehicle
                      FROM rental_car_bookings rb
                      LEFT JOIN cities rpc ON rpc.id = rb.pickup_point_city_id
                      LEFT JOIN cities rdc ON rdc.id = rb.delivery_point_city_id
                      LEFT JOIN passengers rpax ON rpax.id = rb.passenger_id AND rpax.company_id = rb.company_id
                      LEFT JOIN vehicles rv ON rv.id = rb.vehicle_id AND rv.company_id = rb.company_id
                     WHERE " . ($w !== '' ? $w . ' AND ' : '')
            . "COALESCE(rb.start_date, rb.date) BETWEEN ? AND ?
                       AND {$stExpr} NOT IN ('cancelled', 'done')
                       AND (NOT {$taExist} OR rb.vehicle_id IS NULL OR rb.vehicle_id = 0)";
        $types  .= $wt . 'ss';
        $params  = array_merge($params, $wp, [$f['from'], $f['to']]);
    }

    if ($hasBt('tour') && $hasTour) {
        [$w, $wt, $wp] = report_scope('trb.company_id', $f);
        $stExpr  = report_latest_status_sql("'tour'", 'trb.id');
        $taExist = "EXISTS (SELECT 1 FROM trip_assignments ta WHERE ta.booking_type = 'tour' AND ta.booking_id = trb.id AND ta.company_id = trb.company_id)";
        $parts[] = "SELECT 'tour' AS booking_type, trb.id AS booking_id, trb.company_id,
                           trb.document_number, trb.date AS trip_date, COALESCE(trb.time, '') AS trip_time,
                           {$stExpr} AS booking_status,
                           COALESCE(NULLIF(tp.name, ''), NULLIF(tp.destination, ''), 'Paket Wisata') AS route_label,
                           COALESCE(trpax.name, '') AS passenger_name,
                           COALESCE(trv.vehicle_number, '') AS vehicle_number,
                           1 AS missing_driver,
                           (CASE WHEN trb.vehicle_id IS NULL OR trb.vehicle_id = 0 THEN 1 ELSE 0 END) AS missing_vehicle
                      FROM tour_bookings trb
                      LEFT JOIN tour_packages tp ON tp.id = trb.package_id AND tp.company_id = trb.company_id
                      LEFT JOIN passengers trpax ON trpax.id = trb.passenger_id AND trpax.company_id = trb.company_id
                      LEFT JOIN vehicles trv ON trv.id = trb.vehicle_id AND trv.company_id = trb.company_id
                     WHERE " . ($w !== '' ? $w . ' AND ' : '')
            . "trb.date BETWEEN ? AND ?
                       AND {$stExpr} NOT IN ('cancelled', 'done')
                       AND (trb.driver_id IS NULL OR trb.driver_id = 0)
                       AND TRIM(COALESCE(trb.guide_name, '')) = ''
                       AND NOT {$taExist}";
        $types  .= $wt . 'ss';
        $params  = array_merge($params, $wp, [$f['from'], $f['to']]);
    }

    if (!$parts) {
        return [];
    }

    $outerWhere = '1=1';
    if ($q !== '') {
        $like        = '%' . $q . '%';
        $outerWhere .= ' AND (u.document_number LIKE ? OR u.route_label LIKE ? OR u.passenger_name LIKE ? OR u.vehicle_number LIKE ?)';
        $types      .= 'ssss';
        array_push($params, $like, $like, $like, $like);
    }

    $sql = 'SELECT u.* FROM (' . implode(' UNION ALL ', $parts) . ") u
             WHERE {$outerWhere}
             ORDER BY u.trip_date ASC, u.trip_time ASC, u.booking_id ASC";

    $rows = report_run($sql, $types, $params);
    foreach ($rows as &$r) {
        $r['booking_id']           = (int) ($r['booking_id'] ?? 0);
        $r['company_id']           = (int) ($r['company_id'] ?? 0);
        $r['missing_driver']       = (int) ($r['missing_driver'] ?? 0);
        $r['missing_vehicle']      = (int) ($r['missing_vehicle'] ?? 0);
        $r['booking_status_label'] = booking_status_label((string) ($r['booking_status'] ?? 'draft'));
    }
    unset($r);
    return $rows;
}

/**
 * Daftar driver/sopir aktif (`status='aktif'`) yang belum mendapat penugasan
 * dalam periode [from, to]. Tidak dicampur ke dispatch_driver_load() demi kompatibilitas test.
 *
 * @return array<int, array<string, mixed>>
 */
function dispatch_idle_drivers(array $f): array
{
    [$w, $wt, $wp] = report_scope('e.company_id', $f);
    $notCancelled  = report_not_cancelled_sql('ta.booking_type', 'ta.booking_id');
    $where         = ($w !== '' ? $w . ' AND ' : '')
        . "e.status = 'aktif'
           AND (LOWER(COALESCE(e.job_position, '')) LIKE '%driver%'
             OR LOWER(COALESCE(e.job_position, '')) LIKE '%sopir%'
             OR LOWER(COALESCE(e.job_position, '')) LIKE '%supir%'
             OR LOWER(COALESCE(e.job_title, '')) LIKE '%driver%'
             OR LOWER(COALESCE(e.job_title, '')) LIKE '%sopir%'
             OR LOWER(COALESCE(e.job_title, '')) LIKE '%supir%')
           AND NOT EXISTS (
               SELECT 1 FROM trip_assignments ta
                WHERE ta.employee_id = e.id AND ta.company_id = e.company_id
                  AND ta.started_at >= ? AND ta.started_at < DATE_ADD(?, INTERVAL 1 DAY)
                  AND {$notCancelled}
           )";
    $types  = $wt . 'ss';
    $params = array_merge($wp, [$f['from'], $f['to']]);

    $empType = (string) ($f['emp_type'] ?? 'all');
    if ($empType === 'Internal' || $empType === 'Eksternal') {
        $where   .= " AND COALESCE(e.employment_type, 'Internal') = ?";
        $types   .= 's';
        $params[] = $empType;
    }

    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $like    = '%' . $q . '%';
        $where  .= ' AND (e.name LIKE ? OR e.code LIKE ? OR e.phone_number LIKE ?)';
        $types  .= 'sss';
        array_push($params, $like, $like, $like);
    }

    $rows = report_run("SELECT e.id, e.company_id, e.code, e.name,
        COALESCE(e.employment_type, 'Internal') AS employment_type,
        COALESCE(e.phone_number, '') AS phone_number,
        COALESCE(e.job_position, '') AS job_position,
        COALESCE(e.job_title, '') AS job_title,
        e.sim_due,
        (SELECT MAX(ta2.started_at) FROM trip_assignments ta2
          WHERE ta2.employee_id = e.id AND ta2.company_id = e.company_id) AS last_assigned_at
        FROM employees e
        WHERE {$where}
        ORDER BY e.name ASC", $types, $params);

    foreach ($rows as &$r) {
        $sim                = dispatch_sim_status($r['sim_due'] ?? null);
        $r['id']            = (int) ($r['id'] ?? 0);
        $r['company_id']    = (int) ($r['company_id'] ?? 0);
        $r['phone_62']      = normalize_phone_62((string) ($r['phone_number'] ?? ''));
        $r['sim_alert']     = $sim['status'];
        $r['sim_days_left'] = $sim['days_left'];
        $r['sim_label']     = $sim['label'];
    }
    unset($r);
    return $rows;
}

/** Semua angka penjadwalan sekaligus — halaman & export identik. */
function dispatch_all(array $f): array
{
    $commLines  = dispatch_commission_lines($f);
    $summary    = dispatch_summary($f, $commLines);
    $drivers    = dispatch_driver_load($f, $commLines);
    $details    = dispatch_details($f, $commLines);
    $unassigned = dispatch_unassigned_bookings($f);
    $idle       = dispatch_idle_drivers($f);

    $summary['unassigned_count'] = count($unassigned);
    $summary['idle_count']       = count($idle);

    return [
        'summary'          => $summary,
        'drivers'          => $drivers,
        'details'          => $details,
        'commission_lines' => $commLines,
        'unassigned'       => $unassigned,
        'idle_drivers'     => $idle,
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
    $floatKeys = ['komisi', 'komisi_paid', 'komisi_unpaid', 'komisi_ready', 'komisi_pending'];
    foreach ($rows as $r) {
        foreach ($keys as $k) {
            if (in_array($k, $floatKeys, true)) {
                $t[$k] = (float) $t[$k] + (float) ($r[$k] ?? 0);
            } else {
                $t[$k] += (int) ($r[$k] ?? 0);
            }
        }
    }
    return $t;
}
