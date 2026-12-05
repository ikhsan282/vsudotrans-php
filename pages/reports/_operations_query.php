<?php
/**
 * Laporan Operasional — SATU sumber query untuk halaman & export.
 *
 * Filter memakai report_filter() dari _query.php (from, to, booking_type).
 *
 * Definisi yang dipakai (semua di-scope company_id perusahaan aktif):
 *  - Utilisasi kendaraan : penugasan pada `trip_assignments` yang `started_at`
 *    jatuh di rentang. Dihitung PER TUGAS (bukan per booking) — sesuai definisi
 *    "jumlah penugasan". Dedup `MAX(id)` TIDAK dipakai di sini karena driver
 *    pengganti = tugas nyata yang juga memakai kendaraan; kalau didedup, hari
 *    kerja kendaraan hilang dari laporan.
 *  - Aktivitas driver   : per karyawan pada `trip_assignments`, selesai
 *    (`ended_at IS NOT NULL`) vs berjalan.
 *  - Tingkat penyelesaian: 3 angka total/selesai/berjalan dari sumber yang sama.
 *  - Booking per status : status diturunkan dari `booking_status_history`
 *    (to_status baris terakhir per booking) — skema TIDAK punya kolom status di
 *    tabel booking, persis pola `pages/travel/bookings/index.php`.
 */

require_once __DIR__ . '/_query.php';

/**
 * Ambil daftar filter booking_types & category_ids (mendukung multi-select
 * maupun pemanggil lama yang mengirim scalar booking_type / category_id).
 *
 * @return array{0:string[], 1:int[]}
 */
function ops_filter_lists(array $f): array
{
    $btList = array_values(array_intersect(
        (array) ($f['booking_types'] ?? []),
        ['travel', 'rental', 'tour']
    ));
    if (!$btList && in_array((string) ($f['booking_type'] ?? 'all'), ['travel', 'rental', 'tour'], true)) {
        $btList = [(string) $f['booking_type']];
    }
    if (count($btList) === 3) {
        $btList = [];
    }

    $catIds = array_values(array_filter(
        array_map('intval', (array) ($f['category_ids'] ?? [])),
        static fn (int $id): bool => $id > 0
    ));
    if (!$catIds && !empty($f['category_id']) && (int) $f['category_id'] > 0) {
        $catIds = [(int) $f['category_id']];
    }

    return [$btList, $catIds];
}

/**
 * Sumber penugasan: filter tenant + rentang started_at + jenis booking + kategori.
 * Mengembalikan juga versi "ON" (tanpa ON, dipakai sebagai WHERE) supaya
 * pemanggil bisa memilih: subquery WHERE atau klausa ON untuk LEFT JOIN.
 */
function ops_assign_source(array $f, string $alias = 'ta'): array
{
    [$btList, $catIds] = ops_filter_lists($f);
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
    if ($catIds) {
        $ph     = implode(',', array_fill(0, count($catIds), '?'));
        $catTyp = str_repeat('i', count($catIds));
        $cond  .= " AND (({$alias}.booking_type = 'travel' AND EXISTS (SELECT 1 FROM travel_ticket_bookings tb WHERE tb.id = {$alias}.booking_id AND tb.company_id = {$alias}.company_id AND tb.category_vehicle_id IN ({$ph})))"
               . " OR ({$alias}.booking_type = 'rental' AND EXISTS (SELECT 1 FROM rental_car_bookings rb WHERE rb.id = {$alias}.booking_id AND rb.company_id = {$alias}.company_id AND rb.category_vehicle_id IN ({$ph}))))";
        $types .= $catTyp . $catTyp;
        $params = array_merge($params, $catIds, $catIds);
    }
    return ['where' => $cond, 'types' => $types, 'params' => $params];
}

/**
 * Utilisasi kendaraan: penugasan per kendaraan + total hari kalender unik.
 * Kendaraan tanpa penugasan tetap tampil (LEFT JOIN) dengan angka 0 — supaya
 * armada menganggur kelihatan, bukan menghilang.
 */
function ops_vehicle_usage(array $f): array
{
    // Kondisi filter harus di klausa ON agar LEFT JOIN tetap mempertahankan
    // kendaraan tanpa penugasan (di WHERE, LEFT JOIN jadi INNER JOIN).
    $s = ops_assign_source($f);
    [, $catIds] = ops_filter_lists($f);
    [$vw, $vt, $vp] = report_scope('v.company_id', $f);
    $having = '';
    $types  = $s['types'] . $vt;
    $params = array_merge($s['params'], $vp);
    if ($catIds) {
        $ph     = implode(',', array_fill(0, count($catIds), '?'));
        $having = " HAVING tugas > 0 OR v.category_vehicle_id IN ({$ph})";
        $types .= str_repeat('i', count($catIds));
        $params = array_merge($params, $catIds);
    }
    return report_run("SELECT v.id, v.vehicle_number, v.vehicle_color, v.category_vehicle_id,
        COUNT(DISTINCT ta.id) AS tugas,
        COALESCE(SUM(ta.ended_at IS NOT NULL), 0) AS selesai,
        COALESCE(SUM(ta.ended_at IS NULL), 0) AS berjalan,
        COALESCE(COUNT(DISTINCT DATE(ta.started_at)), 0) AS hari
        FROM vehicles v
        LEFT JOIN trip_assignments ta ON ta.vehicle_id = v.id AND {$s['where']}
        WHERE {$vw}
        GROUP BY v.id, v.vehicle_number, v.vehicle_color, v.category_vehicle_id{$having}
        ORDER BY tugas DESC, v.vehicle_number ASC", $types, $params);
}

/** Aktivitas driver: hanya karyawan yang benar-benar pernah ditugaskan. */
function ops_driver_activity(array $f): array
{
    $s = ops_assign_source($f);
    return report_run("SELECT e.id, e.name, e.code,
        COUNT(*) AS tugas,
        COALESCE(SUM(ta.ended_at IS NOT NULL), 0) AS selesai,
        COALESCE(SUM(ta.ended_at IS NULL), 0) AS berjalan
        FROM trip_assignments ta
        JOIN employees e ON e.id = ta.employee_id
        WHERE {$s['where']}
        GROUP BY e.id, e.name, e.code
        ORDER BY tugas DESC, e.name ASC", $s['types'], $s['params']);
}

/** Tingkat penyelesaian: 3 angka total/selesai/berjalan. */
function ops_completion(array $f): array
{
    $s = ops_assign_source($f);
    $r = report_run("SELECT COUNT(*) AS total,
        COALESCE(SUM(ta.ended_at IS NOT NULL), 0) AS selesai,
        COALESCE(SUM(ta.ended_at IS NULL), 0) AS berjalan
        FROM trip_assignments ta WHERE {$s['where']}", $s['types'], $s['params']);
    $x = $r[0] ?? ['total' => 0, 'selesai' => 0, 'berjalan' => 0];
    $total = (int) $x['total'];
    return [
        'total'    => $total,
        'selesai'  => (int) $x['selesai'],
        'berjalan' => (int) $x['berjalan'],
        'persen'   => $total > 0 ? round((int) $x['selesai'] * 100 / $total, 1) : 0.0,
    ];
}

/**
 * Booking per status: status = to_status terakhir di booking_status_history.
 * Booking tanpa baris history → 'draft' (default aplikasi, lihat
 * booking_current_status()).
 */
function ops_booking_status(array $f): array
{
    // Sertakan semua status (termasuk cancelled) agar tabel status mencerminkan sebaran penuh.
    $j = report_joined(array_merge($f, ['status' => 'all', 'statuses' => [], 'pay_status' => 'all', 'pay_statuses' => []]));
    $rows = report_run("SELECT COALESCE(h.to_status, 'draft') AS status,
        SUM(x.booking_type = 'travel') AS travel,
        SUM(x.booking_type = 'rental') AS rental,
        SUM(x.booking_type = 'tour') AS tour,
        COUNT(*) AS total
        FROM {$j['sql']}
        LEFT JOIN booking_status_history h
               ON h.id = (SELECT MAX(h2.id) FROM booking_status_history h2
                           WHERE h2.booking_type = x.booking_type
                             AND h2.booking_id = x.id
                             AND h2.company_id = x.company_id)
        GROUP BY status ORDER BY total DESC, status ASC", $j['types'], $j['params']);
    foreach ($rows as &$r) {
        $r['status_label'] = booking_status_label((string) $r['status']);
    }
    unset($r);
    return $rows;
}

/** Operasional booking per kategori layanan (aktif/berjalan, selesai, batal, tingkat selesai %). */
function ops_by_category(array $f): array
{
    $j = report_joined(array_merge($f, ['status' => 'all', 'statuses' => [], 'pay_status' => 'all', 'pay_statuses' => []]));
    $hasTour = report_has_tour_table();
    $tpJoin  = $hasTour ? " LEFT JOIN tour_packages tp ON x.booking_type = 'tour' AND tp.id = x.tour_package_id" : '';
    $tpSel   = $hasTour ? ", COALESCE(tp.name, '') AS tour_package_name" : ", '' AS tour_package_name";
    $tpGrp   = $hasTour ? ', tour_package_name' : '';
    $rows = report_run(
        "SELECT COALESCE(x.category_vehicle_id, 0) AS category_id,
                x.booking_type,
                COALESCE(cv.code, '') AS category_code,
                COALESCE(cv.name, '') AS category_name{$tpSel},
                COUNT(*) AS total,
                COALESCE(SUM(COALESCE(h.to_status, 'draft') NOT IN ('done', 'cancelled')), 0) AS berjalan,
                COALESCE(SUM(COALESCE(h.to_status, 'draft') = 'done'), 0) AS selesai,
                COALESCE(SUM(COALESCE(h.to_status, 'draft') = 'cancelled'), 0) AS dibatalkan
           FROM {$j['sql']}
           LEFT JOIN category_vehicles cv ON cv.id = x.category_vehicle_id{$tpJoin}
           LEFT JOIN booking_status_history h
                  ON h.id = (SELECT MAX(h2.id) FROM booking_status_history h2
                              WHERE h2.booking_type = x.booking_type
                                AND h2.booking_id = x.id
                                AND h2.company_id = x.company_id)
          GROUP BY category_id, x.booking_type, category_code, category_name{$tpGrp}
          ORDER BY total DESC, category_name ASC",
        $j['types'],
        $j['params']
    );
    foreach ($rows as &$r) {
        if ($r['booking_type'] === 'tour') {
            $r['category_label'] = ($r['tour_package_name'] ?? '') !== '' ? (string) $r['tour_package_name'] : 'Paket Wisata';
            $r['service_label']  = 'Paket Wisata';
        } else {
            $lbl = trim(($r['category_code'] !== '' ? $r['category_code'] . ' - ' : '') . $r['category_name']);
            $r['category_label'] = $lbl !== '' ? $lbl : 'Tanpa Kategori';
            $r['service_label']  = $r['booking_type'] === 'rental' ? 'Rental' : 'Travel';
        }
        $activeCnt = max(0, (int) $r['total'] - (int) $r['dibatalkan']);
        $r['persen'] = $activeCnt > 0 ? round(((int) $r['selesai'] * 100) / $activeCnt, 1) : 0.0;
    }
    unset($r);
    return $rows;
}

/** Semua angka operasional sekaligus — halaman & export identik. */
function ops_all(array $f): array
{
    return [
        'vehicles'   => ops_vehicle_usage($f),
        'drivers'    => ops_driver_activity($f),
        'completion' => ops_completion($f),
        'status'     => ops_booking_status($f),
        'categories' => ops_by_category($f),
    ];
}

/** Total kolom <tfoot> untuk tabel utilisesi kendaraan / aktivitas driver. */
function ops_totals(array $rows, array $keys): array
{
    $t = array_fill_keys($keys, 0);
    foreach ($rows as $r) {
        foreach ($keys as $k) {
            $t[$k] += (int) $r[$k];
        }
    }
    return $t;
}
