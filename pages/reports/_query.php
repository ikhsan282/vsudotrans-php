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

/** Ubah input scalar/array filter menjadi array string rapi tanpa item kosong. */
function report_normalize_list($raw): array
{
    if (is_array($raw)) {
        $out = [];
        foreach ($raw as $v) {
            if (is_scalar($v)) {
                $s = trim((string) $v);
                if ($s !== '') {
                    $out[] = $s;
                }
            }
        }
        return $out;
    }
    if (is_scalar($raw)) {
        $s = trim((string) $raw);
        return $s === '' ? [] : [$s];
    }
    return [];
}

/** Normalisasi filter dari $_GET/param (mendukung skalar maupun array multi-select). */
function report_filter(?array $in = null): array
{
    $in = $in ?? $_GET;

    $rawBt = report_normalize_list($in['booking_type'] ?? 'all');
    $validBt = ['travel', 'rental', 'tour'];
    $btList = [];
    if (!in_array('all', $rawBt, true)) {
        foreach ($validBt as $k) {
            if (in_array($k, $rawBt, true)) {
                $btList[] = $k;
            }
        }
    }
    if (count($btList) === count($validBt)) {
        $btList = [];
    }
    $type = count($btList) === 1 ? $btList[0] : 'all';

    $rawCats = report_normalize_list($in['category_id'] ?? []);
    $catSet = [];
    foreach ($rawCats as $cv) {
        $cid = (int) $cv;
        if ($cid > 0) {
            $catSet[$cid] = true;
        }
    }
    $catIds = array_keys($catSet);
    sort($catIds, SORT_NUMERIC);
    $catId = count($catIds) === 1 ? $catIds[0] : 0;

    $rawSt = report_normalize_list($in['status'] ?? 'active');
    $validSt = ['draft', 'scheduled', 'on_trip', 'done', 'cancelled'];
    $stList = [];
    if (in_array('all', $rawSt, true)) {
        $status = 'all';
        $stList = $validSt;
    } else {
        foreach ($validSt as $sk) {
            if (in_array($sk, $rawSt, true)) {
                $stList[] = $sk;
            }
        }
        if (count($stList) === count($validSt)) {
            $status = 'all';
        } elseif ($stList) {
            $status = count($stList) === 1 ? $stList[0] : 'custom';
        } else {
            $status = 'active';
        }
    }

    $rawPs = report_normalize_list($in['pay_status'] ?? 'all');
    $validPs = ['paid', 'partial', 'unpaid'];
    $psSet = [];
    if (!in_array('all', $rawPs, true)) {
        foreach ($rawPs as $pk) {
            if ($pk === 'outstanding') {
                $psSet['partial'] = true;
                $psSet['unpaid']  = true;
            } elseif (in_array($pk, $validPs, true)) {
                $psSet[$pk] = true;
            }
        }
    }
    $psList = [];
    foreach ($validPs as $pk) {
        if (isset($psSet[$pk])) {
            $psList[] = $pk;
        }
    }
    if (count($psList) === count($validPs)) {
        $psList = [];
    }
    if (!$psList) {
        $payStatus = 'all';
    } elseif ($psList === ['partial', 'unpaid']) {
        $payStatus = 'outstanding';
    } else {
        $payStatus = count($psList) === 1 ? $psList[0] : 'custom';
    }

    $d = static fn(string $k, string $def): string =>
        preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in[$k] ?? '')) ? $in[$k] : $def;
    return [
        'from'          => $d('from', date('Y-m-01')),
        'to'            => $d('to', date('Y-m-t')),
        'company_id'    => active_company_id(),
        'booking_type'  => $type,
        'booking_types' => $btList,
        'category_id'   => $catId,
        'category_ids'  => $catIds,
        'status'        => $status,
        'statuses'      => $stList,
        'pay_status'    => $payStatus,
        'pay_statuses'  => $psList,
        'q'             => mb_substr(trim((string) ($in['q'] ?? '')), 0, 100, 'UTF-8'),
        'vehicle_id'    => max(0, (int) ($in['vehicle_id'] ?? 0)),
        'driver_id'     => max(0, (int) ($in['driver_id'] ?? 0)),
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

/** Susun parameter query string standar laporan (mendukung multi-select). */
function report_query_params(array $f, array $base = []): array
{
    $p   = $base;
    $bts = array_values((array) ($f['booking_types'] ?? []));
    $p['booking_type'] = count($bts) > 1 ? $bts : (string) ($f['booking_type'] ?? ($bts[0] ?? 'all'));

    $catIds = array_values(array_filter(array_map('intval', (array) ($f['category_ids'] ?? [])), static fn (int $id): bool => $id > 0));
    if (!$catIds && !empty($f['category_id']) && (int) $f['category_id'] > 0) {
        $catIds = [(int) $f['category_id']];
    }
    if (count($catIds) > 1) {
        $p['category_id'] = $catIds;
    } elseif ($catIds) {
        $p['category_id'] = $catIds[0];
    }

    $stMode = (string) ($f['status'] ?? 'active');
    $stList = array_values((array) ($f['statuses'] ?? []));
    if ($stMode === 'all') {
        $p['status'] = 'all';
    } elseif (count($stList) > 1) {
        $p['status'] = $stList;
    } elseif (count($stList) === 1) {
        $p['status'] = $stList[0];
    } elseif ($stMode !== 'active') {
        $p['status'] = $stMode;
    }

    $psMode = (string) ($f['pay_status'] ?? 'all');
    $psList = array_values((array) ($f['pay_statuses'] ?? []));
    if ($psMode === 'outstanding') {
        $p['pay_status'] = 'outstanding';
    } elseif (count($psList) > 1) {
        $p['pay_status'] = $psList;
    } elseif (count($psList) === 1) {
        $p['pay_status'] = $psList[0];
    } elseif ($psMode !== 'all') {
        $p['pay_status'] = $psMode;
    }

    if (!empty($f['q'])) {
        $p['q'] = (string) $f['q'];
    }
    if (!empty($f['vehicle_id']) && (int) $f['vehicle_id'] > 0) {
        $p['vehicle_id'] = (int) $f['vehicle_id'];
    }
    if (!empty($f['driver_id']) && (int) $f['driver_id'] > 0) {
        $p['driver_id'] = (int) $f['driver_id'];
    }
    foreach (['comm_status', 'emp_type', 'assign_status'] as $dk) {
        $dv = (string) ($f[$dk] ?? '');
        if ($dv !== '' && $dv !== 'all') {
            $p[$dk] = $dv;
        }
    }
    if (is_super_admin() && isset($f['filter_company_id'])) {
        $p['company_id'] = (int) $f['filter_company_id'];
    }
    return $p;
}

/** Bangun query string export standar laporan (mendukung filter multi-select). */
function report_export_qs(array $f, string $format = 'csv'): string
{
    $p = report_query_params($f, [
        'format' => $format,
        'from'   => $f['from'],
        'to'     => $f['to'],
    ]);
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

/** Subtitle periode + nama perusahaan + filter layanan/kategori/status bila disaring. */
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

    $btList = array_values((array) ($f['booking_types'] ?? []));
    if (!$btList && in_array((string) ($f['booking_type'] ?? 'all'), ['travel', 'rental', 'tour'], true)) {
        $btList = [(string) $f['booking_type']];
    }
    if ($btList && count($btList) < 3) {
        $btMap = ['travel' => 'Travel', 'rental' => 'Rental', 'tour' => 'Paket Wisata'];
        $sub .= ' · Layanan: ' . implode(', ', array_map(static fn (string $k): string => $btMap[$k] ?? $k, $btList));
    }

    $catIds = array_values(array_filter(array_map('intval', (array) ($f['category_ids'] ?? [])), static fn (int $id): bool => $id > 0));
    if (!$catIds && !empty($f['category_id']) && (int) $f['category_id'] > 0) {
        $catIds = [(int) $f['category_id']];
    }
    if ($catIds) {
        $ph = implode(',', array_fill(0, count($catIds), '?'));
        $catRows = report_run("SELECT code, name FROM category_vehicles WHERE id IN ({$ph}) ORDER BY code ASC, name ASC", str_repeat('i', count($catIds)), $catIds);
        $catLabels = [];
        foreach ($catRows as $catRow) {
            $lbl = trim(($catRow['code'] ?? '') . ' - ' . ($catRow['name'] ?? ''));
            if ($lbl !== '') {
                $catLabels[] = $lbl;
            }
        }
        if ($catLabels) {
            $sub .= ' · Kategori: ' . implode(', ', $catLabels);
        }
    }

    $stFilter = (string) ($f['status'] ?? 'active');
    $stList   = array_values((array) ($f['statuses'] ?? []));
    if ($stFilter === 'all') {
        $sub .= ' · Status: Semua';
    } elseif ($stList) {
        $sub .= ' · Status: ' . implode(', ', array_map('booking_status_label', $stList));
    } elseif ($stFilter !== 'active') {
        $sub .= ' · Status: ' . booking_status_label($stFilter);
    }

    $psFilter = (string) ($f['pay_status'] ?? 'all');
    $psList   = array_values((array) ($f['pay_statuses'] ?? []));
    $psMap    = ['paid' => 'Lunas', 'outstanding' => 'Belum Lunas', 'partial' => 'Sebagian', 'unpaid' => 'Belum Bayar'];
    if ($psList && $psFilter !== 'all') {
        $sub .= ' · Bayar: ' . implode(', ', array_map(static fn (string $k): string => $psMap[$k] ?? $k, $psList));
    } elseif ($psFilter !== 'all') {
        $sub .= ' · Bayar: ' . ($psMap[$psFilter] ?? $psFilter);
    }
    if (!empty($f['q'])) {
        $sub .= ' · Cari: "' . $f['q'] . '"';
    }
    $vehId = (int) ($f['vehicle_id'] ?? 0);
    if ($vehId > 0) {
        $vRows = report_run('SELECT vehicle_number FROM vehicles WHERE id = ? LIMIT 1', 'i', [$vehId]);
        if ($vRows && !empty($vRows[0]['vehicle_number'])) {
            $sub .= ' · Armada: ' . $vRows[0]['vehicle_number'];
        }
    }
    $drvId = (int) ($f['driver_id'] ?? 0);
    if ($drvId > 0) {
        $dRows = report_run('SELECT name FROM employees WHERE id = ? LIMIT 1', 'i', [$drvId]);
        if ($dRows && !empty($dRows[0]['name'])) {
            $sub .= ' · Driver: ' . $dRows[0]['name'];
        }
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

/** Render bar preset periode cepat yang mempertahankan filter lain & tab aktif. */
function report_preset_pills_html(string $basePath, array $f, string $tab = ''): string
{
    $html = '<div class="rpt-preset-bar d-flex flex-wrap align-items-center gap-1 mt-2 pt-2 border-top">';
    $html .= '<span class="small text-muted me-1"><i class="bi bi-calendar-range me-1"></i>Periode Cepat:</span>';
    foreach (report_period_presets() as $key => $p) {
        $isAct = ($f['from'] === $p['from'] && $f['to'] === $p['to']);
        $base  = ['from' => $p['from'], 'to' => $p['to']];
        if ($tab !== '') {
            $base['tab'] = $tab;
        }
        $q    = report_query_params($f, $base);
        $href = APP_URL . '/' . ltrim($basePath, '/') . '?' . http_build_query($q);
        $cls  = 'btn btn-sm rpt-preset-pill ' . ($isAct ? 'btn-primary active' : 'btn-outline-secondary');
        $html .= '<a href="' . e($href) . '" data-preset="' . e($key) . '" class="' . e($cls) . '">' . e($p['label']) . '</a>';
    }
    $html .= '</div>';
    return $html;
}

/** Ambil daftar kategori layanan ter-scope tenant + jenis booking. */
function report_category_options(array $f, bool $ignoreBookingType = false): array
{
    category_service_ensure_schema();
    [$w, $wt, $wp] = report_scope('cv.company_id', $f);
    $sql = "SELECT cv.id, cv.code, cv.name, cv.service_type, c.code AS comp_code
              FROM category_vehicles cv
              JOIN companies c ON c.id = cv.company_id
             WHERE " . ($w !== '' ? $w . ' AND ' : '') . 'cv.is_active = 1';
    $types  = $wt;
    $params = $wp;
    if (!$ignoreBookingType) {
        $btList = array_values((array) ($f['booking_types'] ?? []));
        if (!$btList && in_array((string) ($f['booking_type'] ?? 'all'), ['travel', 'rental'], true)) {
            $btList = [(string) $f['booking_type']];
        }
        $srvList = array_values(array_intersect($btList, ['travel', 'rental']));
        if (count($srvList) === 1 && count($btList) === 1) {
            $sql .= ' AND cv.service_type = ?';
            $types .= 's';
            $params[] = $srvList[0];
        }
    }
    $sql .= ' ORDER BY c.code ASC, cv.service_type ASC, cv.name ASC';
    return report_run($sql, $types, $params);
}

/** Render kolom filter Kategori Layanan agar seragam di halaman Laporan. */
function report_category_filter_col(array $f, bool $multiple = false): string
{
    $cats      = report_category_options($f, $multiple);
    $multiComp = is_super_admin() && empty($f['filter_company_id']);
    if ($multiple) {
        $selIds = array_map('intval', (array) ($f['category_ids'] ?? []));
        if (!$selIds && !empty($f['category_id'])) {
            $selIds = [(int) $f['category_id']];
        }
        $catOptions = [];
        foreach ($cats as $cv) {
            $cvId  = (int) $cv['id'];
            $srv   = ($cv['service_type'] ?? 'travel') === 'rental' ? 'Rental' : 'Travel';
            $label = trim(($cv['code'] ?? '') . ' - ' . ($cv['name'] ?? '')) . ' (' . $srv . ')';
            if ($multiComp && !empty($cv['comp_code'])) {
                $label = '[' . $cv['comp_code'] . '] ' . $label;
            }
            $catOptions[(string) $cvId] = $label;
        }
        $widget = ui_multiselect(
            array_map('strval', $selIds),
            $catOptions,
            'category_id[]',
            'Semua Kategori',
            [
                'unit'       => 'Kategori',
                'searchable' => count($catOptions) > 5,
                'presets'    => [
                    ['key' => 'all', 'label' => 'Semua', 'title' => 'Pilih semua kategori layanan'],
                ],
            ]
        );
        return '<div class="col-6 col-sm-4 col-lg-2 erp-filter-item">'
            . '<label class="form-label small mb-1">Kategori Layanan</label>'
            . $widget
            . '</div>';
    }

    $sel  = (int) ($f['category_id'] ?? 0);
    $html = '<div class="col-12 col-sm-6 col-lg-2">'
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

/** Ambil daftar armada aktif ter-scope tenant untuk filter laporan. */
function report_vehicle_options(array $f): array
{
    [$w, $wt, $wp] = report_scope('v.company_id', $f);
    $sql = "SELECT v.id, v.vehicle_number, v.vehicle_color, c.code AS comp_code
              FROM vehicles v
              JOIN companies c ON c.id = v.company_id
             WHERE " . ($w !== '' ? $w . ' AND ' : '') . 'v.is_active = 1
             ORDER BY c.code ASC, v.vehicle_number ASC';
    return report_run($sql, $wt, $wp);
}

/** Ambil daftar driver/karyawan aktif ter-scope tenant untuk filter laporan. */
function report_driver_options(array $f): array
{
    [$w, $wt, $wp] = report_scope('e.company_id', $f);
    $sql = "SELECT e.id, e.name, e.job_position, c.code AS comp_code
              FROM employees e
              JOIN companies c ON c.id = e.company_id
             WHERE " . ($w !== '' ? $w . ' AND ' : '') . "e.status = 'aktif'
             ORDER BY c.code ASC, e.name ASC";
    return report_run($sql, $wt, $wp);
}

/** Render kolom filter Perusahaan khusus Super Admin (reset filter spesifik tenant saat ganti PT). */
function report_company_filter_col(array $f): string
{
    if (!is_super_admin()) {
        return '';
    }
    $sel = (int) ($f['filter_company_id'] ?? 0);
    $onChange = "var fm=this.form;if(fm){fm.querySelectorAll('input[name=\"category_id[]\"]').forEach(function(cb){cb.checked=false;});['category_id','vehicle_id','driver_id'].forEach(function(n){var el=fm.elements[n];if(!el)return;if(el.tomselect){el.tomselect.clear(true);}else if(el.tagName==='SELECT'){Array.from(el.options).forEach(function(o){o.selected=(o.value==='0'||o.value==='');});}});var pg=fm.elements['page'];if(pg)pg.value='1';fm.submit();}";
    $html = '<div class="col-12 col-sm-6 col-lg-3">'
        . '<label class="form-label small mb-1">Perusahaan</label>'
        . '<select class="form-select form-select-sm" name="company_id" onchange="' . e($onChange) . '">'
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

    $btList = array_values(array_intersect(
        (array) ($f['booking_types'] ?? []),
        ['travel', 'rental', 'tour']
    ));
    if (!$btList && in_array((string) ($f['booking_type'] ?? 'all'), ['travel', 'rental', 'tour'], true)) {
        $btList = [(string) $f['booking_type']];
    }

    $catIds = array_values(array_filter(array_map('intval', (array) ($f['category_ids'] ?? [])), static fn (int $id): bool => $id > 0));
    if (!$catIds && !empty($f['category_id']) && (int) $f['category_id'] > 0) {
        $catIds = [(int) $f['category_id']];
    }

    $stFilter = (string) ($f['status'] ?? 'active');
    $stList   = array_values(array_intersect(
        (array) ($f['statuses'] ?? []),
        ['draft', 'scheduled', 'on_trip', 'done', 'cancelled']
    ));

    $psList = array_values(array_intersect(
        (array) ($f['pay_statuses'] ?? []),
        ['paid', 'partial', 'unpaid']
    ));
    if (!$psList) {
        $payFallback = (string) ($f['pay_status'] ?? 'all');
        if ($payFallback === 'outstanding') {
            $psList = ['partial', 'unpaid'];
        } elseif (in_array($payFallback, ['paid', 'partial', 'unpaid'], true)) {
            $psList = [$payFallback];
        }
    }

    $q     = trim((string) ($f['q'] ?? ''));
    $vehId = (int) ($f['vehicle_id'] ?? 0);
    $drvId = (int) ($f['driver_id'] ?? 0);

    $buildCond = static function (string $type, string $dateExpr) use ($w, $wt, $wp, $f, $catIds, $stFilter, $stList, $psList, $q, $vehId, $drvId): array {
        $cond   = ($w !== '' ? $w . ' AND ' : '') . "{$dateExpr} BETWEEN ? AND ?";
        $bTypes  = $wt . 'ss';
        $bParams = array_merge($wp, [$f['from'], $f['to']]);

        if ($catIds && $type !== 'tour') {
            $ph       = implode(',', array_fill(0, count($catIds), '?'));
            $cond    .= " AND b.category_vehicle_id IN ({$ph})";
            $bTypes  .= str_repeat('i', count($catIds));
            $bParams  = array_merge($bParams, $catIds);
        }

        if ($vehId > 0) {
            $cond     .= ' AND b.vehicle_id = ?';
            $bTypes   .= 'i';
            $bParams[] = $vehId;
        }

        if ($drvId > 0) {
            $cond .= " AND (SELECT ta.employee_id FROM trip_assignments ta
                             WHERE ta.booking_type = '{$type}'
                               AND ta.booking_id = b.id
                               AND ta.company_id = b.company_id
                             ORDER BY ta.id DESC LIMIT 1) = ?";
            $bTypes   .= 'i';
            $bParams[] = $drvId;
        }

        if ($q !== '') {
            $like = '%' . $q . '%';
            $tourGuideCond = $type === 'tour' ? ' OR b.guide_name LIKE ?' : '';
            $cond .= " AND (b.document_number LIKE ?
                OR EXISTS (SELECT 1 FROM passengers pq WHERE pq.id = b.passenger_id AND (pq.name LIKE ? OR pq.phone_number LIKE ?))
                OR EXISTS (SELECT 1 FROM vehicles vq WHERE vq.id = b.vehicle_id AND vq.vehicle_number LIKE ?)
                OR EXISTS (SELECT 1 FROM trip_assignments taq JOIN employees eq ON eq.id = taq.employee_id
                            WHERE taq.booking_type = '{$type}' AND taq.booking_id = b.id AND taq.company_id = b.company_id AND eq.name LIKE ?){$tourGuideCond})";
            $bTypes .= $type === 'tour' ? 'ssssss' : 'sssss';
            array_push($bParams, $like, $like, $like, $like, $like);
            if ($type === 'tour') {
                $bParams[] = $like;
            }
        }

        if ($stFilter !== 'all' && count($stList) < 5) {
            if ($stList) {
                $ph       = implode(',', array_fill(0, count($stList), '?'));
                $cond    .= ' AND ' . report_latest_status_sql("'{$type}'", 'b.id') . " IN ({$ph})";
                $bTypes  .= str_repeat('s', count($stList));
                $bParams  = array_merge($bParams, $stList);
            } elseif ($stFilter === 'active') {
                $cond .= ' AND ' . report_not_cancelled_sql("'{$type}'", 'b.id');
            } elseif (in_array($stFilter, ['draft', 'scheduled', 'on_trip', 'done', 'cancelled'], true)) {
                $cond     .= ' AND ' . report_latest_status_sql("'{$type}'", 'b.id') . ' = ?';
                $bTypes   .= 's';
                $bParams[] = $stFilter;
            }
        }

        if ($psList && count($psList) < 3) {
            $psSqlMap = [
                'paid'    => '(b.total_payment > 0 AND b.total_payment + 0.001 >= b.total_price)',
                'partial' => '(b.total_payment > 0 AND b.total_payment + 0.001 < b.total_price)',
                'unpaid'  => '(COALESCE(b.total_payment, 0) <= 0.001 AND b.total_price > 0)',
            ];
            $psConds = [];
            foreach ($psList as $pk) {
                if (isset($psSqlMap[$pk])) {
                    $psConds[] = $psSqlMap[$pk];
                }
            }
            if ($psConds) {
                $cond .= ' AND ' . report_not_cancelled_sql("'{$type}'", 'b.id') . ' AND (' . implode(' OR ', $psConds) . ')';
            }
        }
        return [$cond, $bTypes, $bParams];
    };

    $hasBt  = static fn (string $k): bool => !$btList || in_array($k, $btList, true);
    $parts  = [];
    $types  = '';
    $params = [];

    if ($hasBt('travel')) {
        [$cond, $bTypes, $bParams] = $buildCond('travel', 'b.date');
        $stExpr = report_latest_status_sql("'travel'", 'b.id');
        $parts[] = "SELECT 'travel' AS booking_type, b.id, b.company_id,
                b.branch_id, b.date, NULL AS end_date, b.time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, b.category_vehicle_id, b.vehicle_id, b.pickup_point_city_id AS origin_city_id,
                b.delivery_point_city_id AS dest_city_id, NULL AS tour_package_id, 1 AS pax_count, '' AS tour_guide_name,
                {$stExpr} AS latest_status
            FROM travel_ticket_bookings b
            WHERE {$cond}";
        $types .= $bTypes;
        $params = array_merge($params, $bParams);
    }
    if ($hasBt('rental')) {
        [$cond, $bTypes, $bParams] = $buildCond('rental', 'COALESCE(b.start_date, b.date)');
        $stExpr = report_latest_status_sql("'rental'", 'b.id');
        $parts[] = "SELECT 'rental' AS booking_type, b.id, b.company_id,
                b.branch_id, COALESCE(b.start_date, b.date) AS date, b.end_date AS end_date, b.time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, b.category_vehicle_id, b.vehicle_id, b.pickup_point_city_id AS origin_city_id,
                b.delivery_point_city_id AS dest_city_id, NULL AS tour_package_id, 1 AS pax_count, '' AS tour_guide_name,
                {$stExpr} AS latest_status
            FROM rental_car_bookings b
            WHERE {$cond}";
        $types .= $bTypes;
        $params = array_merge($params, $bParams);
    }
    if ($hasBt('tour') && !$catIds && report_has_tour_table()) {
        [$cond, $bTypes, $bParams] = $buildCond('tour', 'b.date');
        $stExpr = report_latest_status_sql("'tour'", 'b.id');
        $parts[] = "SELECT 'tour' AS booking_type, b.id, b.company_id,
                b.branch_id, b.date, NULL AS end_date, COALESCE(b.time, '00:00:00') AS time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, NULL AS category_vehicle_id, b.vehicle_id, NULL AS origin_city_id,
                NULL AS dest_city_id, b.package_id AS tour_package_id, b.pax_count AS pax_count, COALESCE(b.guide_name, '') AS tour_guide_name,
                {$stExpr} AS latest_status
            FROM tour_bookings b
            WHERE {$cond}";
        $types .= $bTypes;
        $params = array_merge($params, $bParams);
    }
    if (!$parts) {
        $parts[] = "SELECT 'travel' AS booking_type, b.id, b.company_id,
                b.branch_id, b.date, NULL AS end_date, b.time, b.total_price, b.total_payment, b.document_number,
                b.passenger_id, b.category_vehicle_id, b.vehicle_id, b.pickup_point_city_id AS origin_city_id,
                b.delivery_point_city_id AS dest_city_id, NULL AS tour_package_id, 1 AS pax_count, '' AS tour_guide_name,
                'draft' AS latest_status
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
function report_agg(bool $withStatus = false): string
{
    $recExpr = $withStatus
        ? "COALESCE(SUM(CASE WHEN x.latest_status = 'cancelled' THEN 0 ELSE (x.total_price - x.total_payment) END),0)"
        : "COALESCE(SUM(x.total_price - x.total_payment),0)";
    $extra   = $withStatus ? ",\n        COALESCE(SUM(x.latest_status = 'cancelled'),0) AS cancelled_count" : '';
    return "COUNT(*) AS total_bookings,
        COALESCE(SUM(x.total_price),0) AS total_price,
        COALESCE(SUM(x.total_payment),0) AS total_payment,
        {$recExpr} AS total_receivable,
        COALESCE(SUM(x.total_price * (x.booking_type = 'travel')),0) AS travel_price,
        COALESCE(SUM(x.total_price * (x.booking_type = 'rental')),0) AS rental_price,
        COALESCE(SUM(x.total_price * (x.booking_type = 'tour')),0) AS tour_price,
        COALESCE(SUM(x.total_payment * (x.booking_type = 'travel')),0) AS travel_paid,
        COALESCE(SUM(x.total_payment * (x.booking_type = 'rental')),0) AS rental_paid,
        COALESCE(SUM(x.total_payment * (x.booking_type = 'tour')),0) AS tour_paid,
        COALESCE(SUM(x.booking_type = 'travel'),0) AS travel_count,
        COALESCE(SUM(x.booking_type = 'rental'),0) AS rental_count,
        COALESCE(SUM(x.booking_type = 'tour'),0) AS tour_count{$extra}";
}

/** Ringkasan: total booking, nilai, terbayar, sisa piutang. */
function report_summary(array $f): array
{
    $s = report_source($f);
    $rows = report_run('SELECT ' . report_agg(true) . ' FROM ' . $s['sql'], $s['types'], $s['params']);
    return $rows[0] ?? [];
}

/** Per periode (GROUP BY tanggal). */
function report_by_period(array $f): array
{
    $s = report_source($f);
    return report_run("SELECT DATE_FORMAT(x.date, '%Y-%m-%d') AS period, " . report_agg(true) . "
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
        . report_agg(true) . "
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
        COALESCE(v.vehicle_color, '-') AS vehicle_color, " . report_agg(true) . "
        FROM {$j['sql']}
        LEFT JOIN vehicles v ON v.id = x.vehicle_id
        GROUP BY vehicle_number, vehicle_color
        ORDER BY total_bookings DESC, vehicle_number ASC", $j['types'], $j['params']);
}

/** Per driver / tour guide: LEFT JOIN penugasan terbaru + fallback guide wisata; tanpa driver = '-'. */
function report_by_driver(array $f): array
{
    $j = report_joined($f);
    return report_run("SELECT COALESCE(NULLIF(e.name, ''), CASE WHEN x.booking_type = 'tour' THEN NULLIF(TRIM(x.tour_guide_name), '') ELSE NULL END, '-') AS driver_name, " . report_agg(true) . "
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
            . report_agg(true) . "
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

/** Detail per booking / resi untuk tabel Detail Booking & export (mendukung pagination). */
function report_details(array $f, ?int $limit = 300, int $offset = 0): array
{
    $j = report_joined($f);
    $hasTour = report_has_tour_table();
    $tpJoin  = $hasTour ? " LEFT JOIN tour_packages tp ON x.booking_type = 'tour' AND tp.id = x.tour_package_id" : '';
    $tpSel   = $hasTour ? ", COALESCE(tp.name, '') AS tour_package_name, COALESCE(tp.destination, '') AS tour_dest" : ", '' AS tour_package_name, '' AS tour_dest";

    $sql = "SELECT x.booking_type, x.id, x.company_id, x.document_number, x.date, x.end_date, x.time,
                   x.total_price, x.total_payment,
                   CASE WHEN x.latest_status = 'cancelled' THEN 0 ELSE (x.total_price - x.total_payment) END AS outstanding,
                   COALESCE(x.category_vehicle_id, 0) AS category_id,
                   x.pax_count, x.tour_guide_name,
                   COALESCE(p.name, '-') AS passenger_name,
                   COALESCE(p.phone_number, '') AS passenger_phone,
                   COALESCE(cv.code, '') AS category_code,
                   COALESCE(cv.name, '') AS category_name,
                   COALESCE(oc.name, '-') AS origin_name,
                   COALESCE(dc.name, '-') AS dest_name,
                   COALESCE(v.vehicle_number, '-') AS vehicle_number,
                   COALESCE(v.vehicle_color, '-') AS vehicle_color,
                   COALESCE(NULLIF(e.name, ''), CASE WHEN x.booking_type = 'tour' THEN NULLIF(TRIM(x.tour_guide_name), '') ELSE NULL END, '-') AS driver_name,
                   x.latest_status AS status{$tpSel}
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
              LEFT JOIN employees e ON e.id = ta.employee_id{$tpJoin}
             ORDER BY x.date DESC, x.time DESC, x.id DESC";
    $types  = $j['types'];
    $params = $j['params'];
    if ($limit !== null) {
        $sql .= ' LIMIT ?';
        $types .= 's';
        $params[] = (string) max(1, $limit);
        if ($offset > 0) {
            $sql .= ' OFFSET ?';
            $types .= 's';
            $params[] = (string) $offset;
        }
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
            $r['category_label']    = ($r['tour_package_name'] ?? '') !== '' ? (string) $r['tour_package_name'] : 'Paket Wisata';
            $destTxt                = ($r['tour_dest'] ?? '') !== '' ? (string) $r['tour_dest'] : $r['category_label'];
            $r['route_label']       = $destTxt . ' (' . (int) ($r['pax_count'] ?? 1) . ' pax)';
            $r['route_group_label'] = 'Wisata: ' . ($destTxt !== '' ? $destTxt : 'Paket Wisata');
        } else {
            $lbl                    = trim(($r['category_code'] !== '' ? $r['category_code'] . ' - ' : '') . $r['category_name']);
            $r['category_label']    = $lbl !== '' ? $lbl : 'Tanpa Kategori';
            $r['route_label']       = $r['origin_name'] . ' - ' . $r['dest_name'];
            $r['route_group_label'] = $r['route_label'];
        }
        $r['rental_days'] = null;
        if ($bt === 'rental' && !empty($r['end_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['end_date'])) {
            $t1 = strtotime((string) $r['date']);
            $t2 = strtotime((string) $r['end_date']);
            if ($t1 !== false && $t2 !== false && $t2 >= $t1) {
                $r['rental_days'] = (int) round(($t2 - $t1) / 86400) + 1;
            }
        }
        $st = (string) ($r['status'] ?? 'draft');
        $r['status_label'] = booking_status_label($st);
        $tot  = (float) ($r['total_price'] ?? 0);
        $paid = (float) ($r['total_payment'] ?? 0);
        if ($st === 'cancelled') {
            $r['outstanding']      = 0.0;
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

/** Hitung ringkasan & 5 dimensi rekap dari baris detail dalam satu pass PHP (hindari 7x UNION SQL). */
function report_aggregate_rows(array $rows): array
{
    $init = static fn (): array => [
        'total_bookings'   => 0,
        'total_price'      => 0.0,
        'total_payment'    => 0.0,
        'total_receivable' => 0.0,
        'travel_price'     => 0.0,
        'rental_price'     => 0.0,
        'tour_price'       => 0.0,
        'travel_paid'      => 0.0,
        'rental_paid'      => 0.0,
        'tour_paid'        => 0.0,
        'travel_count'     => 0,
        'rental_count'     => 0,
        'tour_count'       => 0,
        'cancelled_count'  => 0,
    ];
    $acc = static function (array &$agg, array $r): void {
        $bt    = (string) ($r['booking_type'] ?? 'travel');
        $st    = (string) ($r['status'] ?? 'draft');
        $price = (float) ($r['total_price'] ?? 0);
        $paid  = (float) ($r['total_payment'] ?? 0);
        $rec   = $st === 'cancelled' ? 0.0 : ($price - $paid);
        $agg['total_bookings']++;
        $agg['total_price']      += $price;
        $agg['total_payment']    += $paid;
        $agg['total_receivable'] += $rec;
        if ($st === 'cancelled') {
            $agg['cancelled_count']++;
        }
        if ($bt === 'rental') {
            $agg['rental_price'] += $price;
            $agg['rental_paid']  += $paid;
            $agg['rental_count']++;
        } elseif ($bt === 'tour') {
            $agg['tour_price'] += $price;
            $agg['tour_paid']  += $paid;
            $agg['tour_count']++;
        } else {
            $agg['travel_price'] += $price;
            $agg['travel_paid']  += $paid;
            $agg['travel_count']++;
        }
    };

    $summary  = $init();
    $byCat    = [];
    $byPeriod = [];
    $byRoute  = [];
    $byVeh    = [];
    $byDrv    = [];

    foreach ($rows as $r) {
        $acc($summary, $r);

        $bt     = (string) ($r['booking_type'] ?? 'travel');
        $catId  = (int) ($r['category_id'] ?? 0);
        $catLbl = (string) ($r['category_label'] ?? 'Tanpa Kategori');
        $srvLbl = (string) ($r['service_label'] ?? 'Travel');
        $catKey = $bt . '|' . $catId . '|' . $catLbl;
        if (!isset($byCat[$catKey])) {
            $byCat[$catKey] = $init() + [
                'category_id'    => $catId,
                'booking_type'   => $bt,
                'category_code'  => (string) ($r['category_code'] ?? ''),
                'category_name'  => (string) ($r['category_name'] ?? ''),
                'category_label' => $catLbl,
                'service_label'  => $srvLbl,
            ];
        }
        $acc($byCat[$catKey], $r);

        $per = substr((string) ($r['date'] ?? ''), 0, 10);
        if (!isset($byPeriod[$per])) {
            $byPeriod[$per] = $init() + ['period' => $per];
        }
        $acc($byPeriod[$per], $r);

        $routeLbl = (string) ($r['route_group_label'] ?? $r['route_label'] ?? '-');
        $origName = (string) ($r['origin_name'] ?? '-');
        $destName = (string) ($r['dest_name'] ?? '-');
        $rtKey    = ($bt === 'tour' ? '1' : '0') . '|' . $routeLbl;
        if (!isset($byRoute[$rtKey])) {
            $byRoute[$rtKey] = $init() + [
                'is_tour'     => $bt === 'tour' ? 1 : 0,
                'origin_name' => $origName,
                'dest_name'   => $destName,
                'route_label' => $routeLbl,
            ];
        }
        $acc($byRoute[$rtKey], $r);

        $vehNum = (string) ($r['vehicle_number'] ?? '-');
        $vehCol = (string) ($r['vehicle_color'] ?? '-');
        $vehKey = $vehNum . '|' . $vehCol;
        if (!isset($byVeh[$vehKey])) {
            $byVeh[$vehKey] = $init() + [
                'vehicle_number' => $vehNum,
                'vehicle_color'  => $vehCol,
            ];
        }
        $acc($byVeh[$vehKey], $r);

        $drvName = (string) ($r['driver_name'] ?? '-');
        if (!isset($byDrv[$drvName])) {
            $byDrv[$drvName] = $init() + ['driver_name' => $drvName];
        }
        $acc($byDrv[$drvName], $r);
    }

    $catList = array_values($byCat);
    usort($catList, static fn (array $a, array $b): int =>
        ($b['total_price'] <=> $a['total_price'])
            ?: ($b['total_bookings'] <=> $a['total_bookings'])
            ?: strcmp($a['category_label'], $b['category_label'])
    );

    ksort($byPeriod, SORT_STRING);
    $perList = array_values($byPeriod);

    $rtList = array_values($byRoute);
    usort($rtList, static fn (array $a, array $b): int =>
        ($b['total_bookings'] <=> $a['total_bookings']) ?: strcmp($a['route_label'], $b['route_label'])
    );

    $vehList = array_values($byVeh);
    usort($vehList, static fn (array $a, array $b): int =>
        ($b['total_bookings'] <=> $a['total_bookings']) ?: strcmp($a['vehicle_number'], $b['vehicle_number'])
    );

    $drvList = array_values($byDrv);
    usort($drvList, static fn (array $a, array $b): int =>
        ($b['total_bookings'] <=> $a['total_bookings']) ?: strcmp($a['driver_name'], $b['driver_name'])
    );

    return [
        'summary'  => $summary,
        'category' => $catList,
        'period'   => $perList,
        'route'    => $rtList,
        'vehicle'  => $vehList,
        'driver'   => $drvList,
    ];
}

/** Semua dimensi + detail booking — 1x fetch lalu agregasi agar super cepat & angka 100% konsisten. */
function report_all(array $f, ?int $detail_limit = 300, int $detail_offset = 0): array
{
    $allDetails = report_details($f, null);
    $agg        = report_aggregate_rows($allDetails);
    $details    = $detail_limit === null
        ? $allDetails
        : array_slice($allDetails, max(0, $detail_offset), max(1, $detail_limit));
    return [
        'summary'       => $agg['summary'],
        'details'       => $details,
        'total_details' => count($allDetails),
        'category'      => $agg['category'],
        'period'        => $agg['period'],
        'route'         => $agg['route'],
        'vehicle'       => $agg['vehicle'],
        'driver'        => $agg['driver'],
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
