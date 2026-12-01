<?php
/**
 * Laporan Trip/Booking — SATU sumber query untuk halaman & export.
 *
 * Filter: from, to, company_id, booking_type ('travel'|'rental'|'all').
 * Semua query di-scope company_scope('company_id'); booking_type masuk whitelist
 * (tidak pernah diinterpolasi ke SQL).
 *
 * Catatan dimensi "per Rute": skema TIDAK punya kolom rute_id di tabel booking
 * (travel_ticket_bookings hanya menyimpan pickup/delivery city & district).
 * Kolom yang benar-benar tersedia dan akurat adalah wilayah asal-tujuan
 * (city asal -> city tujuan). Itu yang dipakai; bukan mengarang join ke `rutes`.
 */

require_once __DIR__ . '/../../includes/booking_service.php';
require_once __DIR__ . '/../../includes/transport_helpers.php';

/** Cek ketersediaan tabel Paket Wisata (`tour_bookings`) di skema DB. */
function report_has_tour_table(): bool
{
    static $has = null;
    if ($has === null) {
        $chk = db()->query("SHOW TABLES LIKE 'tour_bookings'");
        $has = ($chk && $chk->num_rows > 0);
        if ($chk) {
            $chk->close();
        }
    }
    return $has;
}

/** Ekspresi SQL status terkini booking dari `booking_status_history` (default 'draft'). */
function report_latest_status_sql(string $typeExpr, string $idExpr): string
{
    return "COALESCE((SELECT bsh.to_status FROM booking_status_history bsh
              WHERE bsh.booking_type = {$typeExpr} AND bsh.booking_id = {$idExpr}
              ORDER BY bsh.id DESC LIMIT 1), 'draft')";
}

/** Ekspresi SQL untuk mengecualikan booking berstatus terakhir 'cancelled'. */
function report_not_cancelled_sql(string $typeExpr, string $idExpr): string
{
    return report_latest_status_sql($typeExpr, $idExpr) . " <> 'cancelled'";
}

/** Normalisasi filter dari $_GET/param. Tanggal ngawur → default bulan berjalan. */
function report_filter(?array $in = null): array
{
    $in = $in ?? $_GET;
    $type = (string) ($in['booking_type'] ?? 'all');
    if (!in_array($type, ['travel', 'rental', 'tour'], true)) {
        $type = 'all'; // ponytail: nilai ngawur → 'all', bukan error 500
    }
    $status = (string) ($in['status'] ?? 'active');
    if (!in_array($status, ['active', 'all', 'draft', 'scheduled', 'on_trip', 'done', 'cancelled'], true)) {
        $status = 'active';
    }
    $payStatus = (string) ($in['pay_status'] ?? 'all');
    if (!in_array($payStatus, ['all', 'paid', 'outstanding', 'partial', 'unpaid'], true)) {
        $payStatus = 'all';
    }
    $d = static fn(string $k, string $def): string =>
        preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in[$k] ?? '')) ? $in[$k] : $def;
    return [
        'from'         => $d('from', date('Y-m-01')),
        'to'           => $d('to', date('Y-m-t')),
        'company_id'   => active_company_id(),
        'booking_type' => $type,
        'category_id'  => max(0, (int) ($in['category_id'] ?? 0)),
        'status'       => $status,
        'pay_status'   => $payStatus,
    ];
}

/**
 * Filter UI laporan: mewarisi report_filter() plus filter_company_id eksplisit
 * untuk dropdown Super Admin (tanpa mengubah kontrak report_filter() untuk test).
 */
function report_ui_filter(?array $in = null): array
{
    $src = $in ?? $_GET;
    $f   = report_filter($src);
    $scope = company_filter_scope('company_id', $src);
    $f['filter_company_id'] = (int) $scope['filter_company_id'];
    return $f;
}

/** Clause scoping tenant laporan (hormati filter_company_id Super Admin jika diset). */
function report_scope(string $column, array $f): array
{
    if (is_super_admin() && isset($f['filter_company_id'])) {
        $fcid = (int) $f['filter_company_id'];
        return $fcid > 0 ? ["{$column} = ?", 'i', [$fcid]] : ['1=1', '', []];
    }
    return company_scope($column);
}

/** Bangun query string export standar laporan + category_id + status + company_id bila diset Super Admin. */
function report_export_qs(array $f, string $format = 'csv'): string
{
    $p = [
        'format'       => $format,
        'from'         => $f['from'],
        'to'           => $f['to'],
        'booking_type' => $f['booking_type'],
    ];
    if (!empty($f['category_id']) && (int) $f['category_id'] > 0) {
        $p['category_id'] = (int) $f['category_id'];
    }
    if (!empty($f['status']) && $f['status'] !== 'active') {
        $p['status'] = (string) $f['status'];
    }
    if (!empty($f['pay_status']) && $f['pay_status'] !== 'all') {
        $p['pay_status'] = (string) $f['pay_status'];
    }
    if (is_super_admin() && isset($f['filter_company_id'])) {
        $p['company_id'] = (int) $f['filter_company_id'];
    }
    return http_build_query($p);
}

/** Tombol aksi header standar export (dropdown Excel/CSV/PDF + Cetak) untuk halaman laporan. */
function report_header_actions(string $export_script, array $f): array
{
    $csv_qs  = report_export_qs($f, 'csv');
    $xlsx_qs = report_export_qs($f, 'xlsx');
    return [
        [
            'label' => 'Export',
            'icon'  => 'download',
            'class' => 'btn btn-outline-secondary btn-sm dropdown-toggle',
            'items' => [
                [
                    'label'      => 'Excel (.xlsx)',
                    'icon'       => 'file-earmark-excel',
                    'icon_class' => 'text-success',
                    'href'       => $export_script . '?' . $xlsx_qs,
                ],
                [
                    'label'      => 'CSV (.csv)',
                    'icon'       => 'filetype-csv',
                    'icon_class' => 'text-success',
                    'href'       => $export_script . '?' . $csv_qs,
                ],
                [
                    'label'      => 'PDF (.pdf)',
                    'icon'       => 'filetype-pdf',
                    'icon_class' => 'text-danger',
                    'href'       => $export_script . '?' . $csv_qs . '&format=pdf',
                ],
            ],
        ],
        [
            'label'  => 'Cetak',
            'icon'   => 'printer',
            'href'   => $export_script . '?' . $csv_qs . '&format=html&print=1',
            'class'  => 'btn btn-outline-secondary btn-sm',
            'target' => '_blank',
        ],
    ];
}

/** Subtitle periode + nama perusahaan + kategori layanan bila difilter. */
function report_period_subtitle(array $f): string
{
    $sub = 'Periode ' . $f['from'] . ' s/d ' . $f['to'];
    if (is_super_admin() && !empty($f['filter_company_id'])) {
        foreach (accessible_companies() as $co) {
            if ((int) ($co['id'] ?? 0) === (int) $f['filter_company_id']) {
                $sub .= ' (' . ($co['code'] ?? '') . ' - ' . ($co['name'] ?? '') . ')';
                break;
            }
        }
    }
    $catId = (int) ($f['category_id'] ?? 0);
    if ($catId > 0) {
        $stCat = db()->prepare('SELECT code, name FROM category_vehicles WHERE id = ? LIMIT 1');
        $stCat->bind_param('i', $catId);
        $stCat->execute();
        $catRow = $stCat->get_result()->fetch_assoc();
        $stCat->close();
        if ($catRow) {
            $lbl = trim(($catRow['code'] ?? '') . ' - ' . ($catRow['name'] ?? ''));
            if ($lbl !== '') {
                $sub .= ' · Kategori: ' . $lbl;
            }
        }
    }
    $stFilter = (string) ($f['status'] ?? 'active');
    if ($stFilter === 'all') {
        $sub .= ' · Status: Semua';
    } elseif ($stFilter !== 'active') {
        $sub .= ' · Status: ' . booking_status_label($stFilter);
    }
    $psFilter = (string) ($f['pay_status'] ?? 'all');
    if ($psFilter !== 'all') {
        $psMap = ['paid' => 'Lunas', 'outstanding' => 'Belum Lunas', 'partial' => 'Sebagian', 'unpaid' => 'Belum Bayar'];
        $sub .= ' · Bayar: ' . ($psMap[$psFilter] ?? $psFilter);
    }
    return $sub;
}

/** Daftar preset periode cepat standar laporan. */
function report_period_presets(): array
{
    $today = date('Y-m-d');
    $dow   = (int) date('N');
    $mon   = date('Y-m-d', strtotime('-' . ($dow - 1) . ' days'));
    $sun   = date('Y-m-d', strtotime('+' . (7 - $dow) . ' days'));
    return [
        'today'   => ['label' => 'Hari Ini',   'from' => $today, 'to' => $today],
        'week'    => ['label' => 'Minggu Ini', 'from' => $mon,   'to' => $sun],
        'month'   => ['label' => 'Bulan Ini',  'from' => date('Y-m-01'), 'to' => date('Y-m-t')],
        'prev_mo' => [
            'label' => 'Bulan Lalu',
            'from'  => date('Y-m-01', strtotime('first day of last month')),
            'to'    => date('Y-m-t', strtotime('last day of last month')),
        ],
        '90d'     => ['label' => '90 Hari', 'from' => date('Y-m-d', strtotime('-89 days')), 'to' => $today],
    ];
}

/** Render bar preset periode cepat yang mempertahankan filter lain. */
function report_preset_pills_html(string $basePath, array $f): string
{
    $html = '<div class="rpt-preset-bar d-flex flex-wrap align-items-center gap-1 mt-2 pt-2 border-top">';
    $html .= '<span class="small text-muted me-1"><i class="bi bi-calendar-range me-1"></i>Periode Cepat:</span>';
    foreach (report_period_presets() as $key => $p) {
        $isAct = ($f['from'] === $p['from'] && $f['to'] === $p['to']);
        $q = [
            'from'         => $p['from'],
            'to'           => $p['to'],
            'booking_type' => $f['booking_type'] ?? 'all',
        ];
        if (!empty($f['category_id']) && (int) $f['category_id'] > 0) {
            $q['category_id'] = (int) $f['category_id'];
        }
        if (!empty($f['status']) && $f['status'] !== 'active') {
            $q['status'] = (string) $f['status'];
        }
        if (!empty($f['pay_status']) && $f['pay_status'] !== 'all') {
            $q['pay_status'] = (string) $f['pay_status'];
        }
        if (is_super_admin() && isset($f['filter_company_id'])) {
            $q['company_id'] = (int) $f['filter_company_id'];
        }
        $href = APP_URL . '/' . ltrim($basePath, '/') . '?' . http_build_query($q);
        $cls  = 'btn btn-sm rpt-preset-pill ' . ($isAct ? 'btn-primary active' : 'btn-outline-secondary');
        $html .= '<a href="' . e($href) . '" data-preset="' . e($key) . '" class="' . e($cls) . '">' . e($p['label']) . '</a>';
    }
    $html .= '</div>';
    return $html;
}

/** Ambil daftar kategori layanan ter-scope tenant + jenis booking. */
function report_category_options(array $f): array
{
    category_service_ensure_schema();
    [$w, $wt, $wp] = report_scope('cv.company_id', $f);
    $sql = "SELECT cv.id, cv.code, cv.name, cv.service_type, c.code AS comp_code
              FROM category_vehicles cv
              JOIN companies c ON c.id = cv.company_id
             WHERE " . ($w !== '' ? $w . ' AND ' : '') . 'cv.is_active = 1';
    $types  = $wt;
    $params = $wp;
    $bt = (string) ($f['booking_type'] ?? 'all');
    if (in_array($bt, ['travel', 'rental'], true)) {
        $sql .= ' AND cv.service_type = ?';
        $types .= 's';
        $params[] = $bt;
    }
    $sql .= ' ORDER BY c.code ASC, cv.service_type ASC, cv.name ASC';
    return report_run($sql, $types, $params);
}

/** Render kolom filter Kategori Layanan agar seragam di halaman Laporan. */
function report_category_filter_col(array $f): string
{
    $sel       = (int) ($f['category_id'] ?? 0);
    $cats      = report_category_options($f);
    $multiComp = is_super_admin() && empty($f['filter_company_id']);
    $html      = '<div class="col-12 col-sm-6 col-lg-2">'
        . '<label class="form-label small mb-1">Kategori Layanan</label>'
        . '<select class="form-select form-select-sm" name="category_id">'
        . '<option value="0"' . ($sel === 0 ? ' selected' : '') . '>Semua Kategori</option>';
    foreach ($cats as $cv) {
        $cvId  = (int) $cv['id'];
        $srv   = ($cv['service_type'] ?? 'travel') === 'rental' ? 'Rental' : 'Travel';
        $label = trim(($cv['code'] ?? '') . ' - ' . ($cv['name'] ?? '')) . ' (' . $srv . ')';
        if ($multiComp && !empty($cv['comp_code'])) {
            $label = '[' . $cv['comp_code'] . '] ' . $label;
        }
        $html .= '<option value="' . $cvId . '"' . ($sel === $cvId ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $html . '</select></div>';
}

/** Render kolom filter Perusahaan khusus Super Admin agar seragam di semua halaman Laporan. */
function report_company_filter_col(array $f): string
{
    if (!is_super_admin()) {
        return '';
    }
    $sel = (int) ($f['filter_company_id'] ?? 0);
    $html = '<div class="col-12 col-sm-6 col-lg-3">'
        . '<label class="form-label small mb-1">Perusahaan</label>'
        . '<select class="form-select form-select-sm" name="company_id" onchange="this.form.submit()">'
        . '<option value="0"' . ($sel === 0 ? ' selected' : '') . '>Semua Perusahaan</option>';
    foreach (accessible_companies() as $co) {
        $cid = (int) ($co['id'] ?? 0);
        $lbl = trim(($co['code'] ?? '') . ' - ' . ($co['name'] ?? ''));
        $html .= '<option value="' . $cid . '"' . ($sel === $cid ? ' selected' : '') . '>' . e($lbl) . '</option>';
    }
    return $html . '</select></div>';
}

/** Header download dual-form (ASCII fallback + filename* UTF-8). */
function report_send_download_headers(string $base, string $ext, string $mime): void
{
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $base);
    $ascii = str_replace('"', '', (string) $ascii);
    $utf8  = rawurlencode($base . '.' . $ext);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $ascii . '.' . $ext . '"; filename*=UTF-8\'\'' . $utf8);
    header('Cache-Control: no-store');
}

/**
 * Derived table bernama x: UNION per tipe terpilih (kolom seragam) + WHERE filter
 * tanggal & tenant. Dipakai sebagai FROM oleh semua query agregat, jadi struktur
 * UNION-nya hanya ada di satu tempat.
 *
 * @return array{sql:string, types:string, params:array}
 */
function report_source(array $f): array
{
    [$w, $wt, $wp] = report_scope('b.company_id', $f);
    $catId     = (int) ($f['category_id'] ?? 0);
    $bt        = (string) ($f['booking_type'] ?? 'all');
    $stFilter  = (string) ($f['status'] ?? 'active');
    $payFilter = (string) ($f['pay_status'] ?? 'all');

    $buildCond = static function (string $type, string $dateExpr) use ($w, $wt, $wp, $f, $catId, $stFilter, $payFilter): array {
        $cond   = ($w !== '' ? $w . ' AND ' : '') . "{$dateExpr} BETWEEN ? AND ?";
        $bTypes  = $wt . 'ss';
        $bParams = array_merge($wp, [$f['from'], $f['to']]);

        if ($catId > 0 && $type !== 'tour') {
            $cond     .= ' AND b.category_vehicle_id = ?';
            $bTypes   .= 'i';
            $bParams[] = $catId;
        }
        if ($stFilter === 'active') {
            $cond .= ' AND ' . report_not_cancelled_sql("'{$type}'", 'b.id');
        } elseif (in_array($stFilter, ['draft', 'scheduled', 'on_trip', 'done', 'cancelled'], true)) {
            $cond     .= ' AND ' . report_latest_status_sql("'{$type}'", 'b.id') . ' = ?';
            $bTypes   .= 's';
            $bParams[] = $stFilter;
        }
        if ($payFilter === 'paid') {
            $cond .= ' AND b.total_payment > 0 AND b.total_payment + 0.001 >= b.total_price';
        } elseif ($payFilter === 'outstanding') {
            $cond .= ' AND b.total_price > 0 AND COALESCE(b.total_payment, 0) + 0.001 < b.total_price';
        } elseif ($payFilter === 'partial') {
            $cond .= ' AND b.total_payment > 0 AND b.total_payment + 0.001 < b.total_price';
        } elseif ($payFilter === 'unpaid') {
            $cond .= ' AND b.total_payment <= 0.001 AND b.total_price > 0';
        }
        return [$cond, $bTypes, $bParams];
    };

    $parts  = [];
    $types  = '';
    $params = [];

    if ($bt === 'all' || $bt === 'travel') {
        [$cond, $bTypes, $bParams] = $buildCond('travel', 'b.date');
        $parts[] = "SELECT 'travel' AS booking_type, b.id, b.company_id,
                b.branch_id, b.date, b.time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, b.category_vehicle_id, b.vehicle_id, b.pickup_point_city_id AS origin_city_id,
                b.delivery_point_city_id AS dest_city_id, NULL AS tour_package_id, 1 AS pax_count, '' AS tour_guide_name
            FROM travel_ticket_bookings b
            WHERE {$cond}";
        $types .= $bTypes;
        $params = array_merge($params, $bParams);
    }
    if ($bt === 'all' || $bt === 'rental') {
        [$cond, $bTypes, $bParams] = $buildCond('rental', 'COALESCE(b.start_date, b.date)');
        $parts[] = "SELECT 'rental' AS booking_type, b.id, b.company_id,
                b.branch_id, COALESCE(b.start_date, b.date) AS date, b.time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, b.category_vehicle_id, b.vehicle_id, b.pickup_point_city_id AS origin_city_id,
                b.delivery_point_city_id AS dest_city_id, NULL AS tour_package_id, 1 AS pax_count, '' AS tour_guide_name
            FROM rental_car_bookings b
            WHERE {$cond}";
        $types .= $bTypes;
        $params = array_merge($params, $bParams);
    }
    if (($bt === 'all' || $bt === 'tour') && $catId === 0 && report_has_tour_table()) {
        [$cond, $bTypes, $bParams] = $buildCond('tour', 'b.date');
        $parts[] = "SELECT 'tour' AS booking_type, b.id, b.company_id,
                b.branch_id, b.date, COALESCE(b.time, '00:00:00') AS time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, NULL AS category_vehicle_id, b.vehicle_id, NULL AS origin_city_id,
                NULL AS dest_city_id, b.package_id AS tour_package_id, b.pax_count AS pax_count, COALESCE(b.guide_name, '') AS tour_guide_name
            FROM tour_bookings b
            WHERE {$cond}";
        $types .= $bTypes;
        $params = array_merge($params, $bParams);
    }
    if (!$parts) {
        $parts[] = "SELECT 'travel' AS booking_type, b.id, b.company_id,
                b.branch_id, b.date, b.time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, b.category_vehicle_id, b.vehicle_id, b.pickup_point_city_id AS origin_city_id,
                b.delivery_point_city_id AS dest_city_id, NULL AS tour_package_id, 1 AS pax_count, '' AS tour_guide_name
            FROM travel_ticket_bookings b WHERE 1=0";
    }

    $sql = '(' . implode(' UNION ALL ', $parts) . ') x';
    return ['sql' => $sql, 'types' => $types, 'params' => $params];
}

/** Jalankan prepared query; kembalikan semua baris assoc. */
function report_run(string $sql, string $types, array $params): array
{
    $st = db()->prepare($sql);
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

/** Ekspresi agregat yang sama untuk semua dimensi.
 *  travel_price/rental_price/tour_price dipakai laporan Keuangan & Booking. */
function report_agg(): string
{
    return "COUNT(*) AS total_bookings,
        COALESCE(SUM(x.total_price),0) AS total_price,
        COALESCE(SUM(x.total_payment),0) AS total_payment,
        COALESCE(SUM(x.total_price - x.total_payment),0) AS total_receivable,
        COALESCE(SUM(x.total_price * (x.booking_type = 'travel')),0) AS travel_price,
        COALESCE(SUM(x.total_price * (x.booking_type = 'rental')),0) AS rental_price,
        COALESCE(SUM(x.total_price * (x.booking_type = 'tour')),0) AS tour_price,
        COALESCE(SUM(x.total_payment * (x.booking_type = 'travel')),0) AS travel_paid,
        COALESCE(SUM(x.total_payment * (x.booking_type = 'rental')),0) AS rental_paid,
        COALESCE(SUM(x.total_payment * (x.booking_type = 'tour')),0) AS tour_paid,
        COALESCE(SUM(x.booking_type = 'travel'),0) AS travel_count,
        COALESCE(SUM(x.booking_type = 'rental'),0) AS rental_count,
        COALESCE(SUM(x.booking_type = 'tour'),0) AS tour_count";
}

/** Ringkasan: total booking, nilai, terbayar, sisa piutang. */
function report_summary(array $f): array
{
    $s = report_source($f);
    $rows = report_run('SELECT ' . report_agg() . ' FROM ' . $s['sql'], $s['types'], $s['params']);
    return $rows[0] ?? [];
}

/** Per periode (GROUP BY tanggal). */
function report_by_period(array $f): array
{
    $s = report_source($f);
    return report_run("SELECT DATE_FORMAT(x.date, '%Y-%m-%d') AS period, " . report_agg() . "
        FROM {$s['sql']} GROUP BY period ORDER BY period ASC", $s['types'], $s['params']);
}

/**
 * Derived table siap di-join: `(SELECT * FROM (<union+filter>) y) x`.
 * Join ke tabel dimensi harus di level terluar, jadi sumber dibungkus sekali lagi.
 */
function report_joined(array $f): array
{
    $s = report_source($f);
    return ['sql' => '(SELECT * FROM ' . $s['sql'] . ') x', 'types' => $s['types'], 'params' => $s['params']];
}

/**
 * Per wilayah asal→tujuan atau destinasi paket wisata.
 */
function report_by_route(array $f): array
{
    $j = report_joined($f);
    $hasTour = report_has_tour_table();
    $tpJoin  = $hasTour ? " LEFT JOIN tour_packages tp ON x.booking_type = 'tour' AND tp.id = x.tour_package_id" : '';
    $tpSel   = $hasTour ? ", COALESCE(NULLIF(tp.destination, ''), tp.name, 'Paket Wisata') AS tour_route" : ", '' AS tour_route";
    $tpGrp   = $hasTour ? ', tour_route' : '';
    $sql = "SELECT (x.booking_type = 'tour') AS is_tour, x.origin_city_id, x.dest_city_id,
            COALESCE(oc.name, '-') AS origin_name, COALESCE(dc.name, '-') AS dest_name{$tpSel}, "
        . report_agg() . "
        FROM {$j['sql']}
        LEFT JOIN cities oc ON oc.id = x.origin_city_id
        LEFT JOIN cities dc ON dc.id = x.dest_city_id{$tpJoin}
        GROUP BY is_tour, x.origin_city_id, x.dest_city_id, origin_name, dest_name{$tpGrp}
        ORDER BY total_bookings DESC, origin_name ASC";
    $rows = report_run($sql, $j['types'], $j['params']);
    foreach ($rows as &$r) {
        $r['route_label'] = !empty($r['is_tour'])
            ? ('Wisata: ' . ($r['tour_route'] !== '' ? $r['tour_route'] : 'Paket Wisata'))
            : ($r['origin_name'] . ' - ' . $r['dest_name']);
    }
    unset($r);
    return $rows;
}

/** Per kendaraan (booking tanpa kendaraan → label '-'). */
function report_by_vehicle(array $f): array
{
    $j = report_joined($f);
    return report_run("SELECT COALESCE(v.vehicle_number, '-') AS vehicle_number,
        COALESCE(v.vehicle_color, '-') AS vehicle_color, " . report_agg() . "
        FROM {$j['sql']}
        LEFT JOIN vehicles v ON v.id = x.vehicle_id
        GROUP BY vehicle_number, vehicle_color
        ORDER BY total_bookings DESC, vehicle_number ASC", $j['types'], $j['params']);
}

/** Per driver / tour guide: LEFT JOIN penugasan terbaru + fallback guide wisata; tanpa driver = '-'. */
function report_by_driver(array $f): array
{
    $j = report_joined($f);
    return report_run("SELECT COALESCE(NULLIF(e.name, ''), CASE WHEN x.booking_type = 'tour' THEN NULLIF(TRIM(x.tour_guide_name), '') ELSE NULL END, '-') AS driver_name, " . report_agg() . "
        FROM {$j['sql']}
        LEFT JOIN trip_assignments ta
               ON ta.id = (SELECT MAX(ta2.id) FROM trip_assignments ta2
                            WHERE ta2.booking_type = x.booking_type
                              AND ta2.booking_id = x.id
                              AND ta2.company_id = x.company_id)
        LEFT JOIN employees e ON e.id = ta.employee_id
        GROUP BY driver_name
        ORDER BY total_bookings DESC, driver_name ASC", $j['types'], $j['params']);
}

/** Per kategori layanan / paket wisata. */
function report_by_category(array $f): array
{
    $j = report_joined($f);
    $hasTour = report_has_tour_table();
    $tpJoin  = $hasTour ? " LEFT JOIN tour_packages tp ON x.booking_type = 'tour' AND tp.id = x.tour_package_id" : '';
    $tpSel   = $hasTour ? ", COALESCE(tp.name, '') AS tour_package_name" : ", '' AS tour_package_name";
    $tpGrp   = $hasTour ? ', tour_package_name' : '';
    $rows = report_run(
        "SELECT COALESCE(x.category_vehicle_id, 0) AS category_id,
                x.booking_type,
                COALESCE(cv.code, '') AS category_code,
                COALESCE(cv.name, '') AS category_name{$tpSel}, "
            . report_agg() . "
           FROM {$j['sql']}
           LEFT JOIN category_vehicles cv ON cv.id = x.category_vehicle_id{$tpJoin}
          GROUP BY category_id, x.booking_type, category_code, category_name{$tpGrp}
          ORDER BY total_price DESC, total_bookings DESC, category_name ASC",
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
    }
    unset($r);
    return $rows;
}

/** Detail per booking / resi untuk tabel Detail Booking & export. */
function report_details(array $f, ?int $limit = 300): array
{
    $j = report_joined($f);
    $hasTour = report_has_tour_table();
    $tpJoin  = $hasTour ? " LEFT JOIN tour_packages tp ON x.booking_type = 'tour' AND tp.id = x.tour_package_id" : '';
    $tpSel   = $hasTour ? ", COALESCE(tp.name, '') AS tour_package_name, COALESCE(tp.destination, '') AS tour_dest" : ", '' AS tour_package_name, '' AS tour_dest";

    $sql = "SELECT x.booking_type, x.id, x.company_id, x.document_number, x.date, x.time,
                   x.total_price, x.total_payment, (x.total_price - x.total_payment) AS outstanding,
                   x.pax_count, x.tour_guide_name,
                   COALESCE(p.name, '-') AS passenger_name,
                   COALESCE(p.phone_number, '') AS passenger_phone,
                   COALESCE(cv.code, '') AS category_code,
                   COALESCE(cv.name, '') AS category_name,
                   COALESCE(oc.name, '-') AS origin_name,
                   COALESCE(dc.name, '-') AS dest_name,
                   COALESCE(v.vehicle_number, '-') AS vehicle_number,
                   COALESCE(NULLIF(e.name, ''), CASE WHEN x.booking_type = 'tour' THEN NULLIF(TRIM(x.tour_guide_name), '') ELSE NULL END, '-') AS driver_name,
                   COALESCE(h.to_status, 'draft') AS status{$tpSel}
              FROM {$j['sql']}
              LEFT JOIN passengers p ON p.id = x.passenger_id
              LEFT JOIN category_vehicles cv ON cv.id = x.category_vehicle_id
              LEFT JOIN cities oc ON oc.id = x.origin_city_id
              LEFT JOIN cities dc ON dc.id = x.dest_city_id
              LEFT JOIN vehicles v ON v.id = x.vehicle_id
              LEFT JOIN trip_assignments ta
                     ON ta.id = (SELECT MAX(ta2.id) FROM trip_assignments ta2
                                  WHERE ta2.booking_type = x.booking_type
                                    AND ta2.booking_id = x.id
                                    AND ta2.company_id = x.company_id)
              LEFT JOIN employees e ON e.id = ta.employee_id
              LEFT JOIN booking_status_history h
                     ON h.id = (SELECT MAX(h2.id) FROM booking_status_history h2
                                 WHERE h2.booking_type = x.booking_type
                                   AND h2.booking_id = x.id
                                   AND h2.company_id = x.company_id){$tpJoin}
             ORDER BY x.date DESC, x.time DESC, x.id DESC";
    $types  = $j['types'];
    $params = $j['params'];
    if ($limit !== null) {
        $sql .= ' LIMIT ?';
        $types .= 's';
        $params[] = (string) $limit;
    }
    $rows = report_run($sql, $types, $params);
    foreach ($rows as &$r) {
        $bt = (string) $r['booking_type'];
        $r['service_label'] = match ($bt) {
            'rental' => 'Rental',
            'tour'   => 'Paket Wisata',
            default  => 'Travel',
        };
        if ($bt === 'tour') {
            $r['category_label'] = ($r['tour_package_name'] ?? '') !== '' ? (string) $r['tour_package_name'] : 'Paket Wisata';
            $destTxt             = ($r['tour_dest'] ?? '') !== '' ? (string) $r['tour_dest'] : $r['category_label'];
            $r['route_label']    = $destTxt . ' (' . (int) ($r['pax_count'] ?? 1) . ' pax)';
        } else {
            $lbl                 = trim(($r['category_code'] !== '' ? $r['category_code'] . ' - ' : '') . $r['category_name']);
            $r['category_label'] = $lbl !== '' ? $lbl : 'Tanpa Kategori';
            $r['route_label']    = $r['origin_name'] . ' - ' . $r['dest_name'];
        }
        $st = (string) ($r['status'] ?? 'draft');
        $r['status_label'] = booking_status_label($st);
        $tot  = (float) ($r['total_price'] ?? 0);
        $paid = (float) ($r['total_payment'] ?? 0);
        if ($st === 'cancelled') {
            $r['pay_status']       = 'cancelled';
            $r['pay_status_label'] = 'Dibatalkan';
        } elseif ($paid <= 0.001) {
            $r['pay_status']       = 'unpaid';
            $r['pay_status_label'] = 'Belum Bayar';
        } elseif ($paid + 0.001 >= $tot) {
            $r['pay_status']       = 'paid';
            $r['pay_status_label'] = 'Lunas';
        } else {
            $r['pay_status']       = 'partial';
            $r['pay_status_label'] = 'Sebagian';
        }
        $dir = match ($bt) {
            'rental' => 'rental',
            'tour'   => 'tour',
            default  => 'travel',
        };
        $r['detail_url'] = APP_URL . '/pages/' . $dir . '/bookings/detail.php?id=' . (int) $r['id'];
    }
    unset($r);
    return $rows;
}

/** Semua dimensi + detail booking — dipakai halaman & export agar angka identik. */
function report_all(array $f, ?int $detail_limit = 300): array
{
    return [
        'summary'  => report_summary($f),
        'details'  => report_details($f, $detail_limit),
        'category' => report_by_category($f),
        'period'   => report_by_period($f),
        'route'    => report_by_route($f),
        'vehicle'  => report_by_vehicle($f),
        'driver'   => report_by_driver($f),
    ];
}

/** Total kolom untuk baris <tfoot> (mendukung baris agregat maupun baris detail). */
function report_totals(array $rows): array
{
    $t = ['total_bookings' => 0, 'total_price' => 0.0, 'total_payment' => 0.0, 'total_receivable' => 0.0];
    foreach ($rows as $r) {
        $t['total_bookings']   += (int) ($r['total_bookings'] ?? 1);
        $t['total_price']      += (float) ($r['total_price'] ?? 0);
        $t['total_payment']    += (float) ($r['total_payment'] ?? 0);
        $t['total_receivable'] += (float) ($r['total_receivable'] ?? $r['outstanding'] ?? 0);
    }
    return $t;
}
