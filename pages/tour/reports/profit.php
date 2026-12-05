<?php
/**
 * Laporan Profitabilitas Paket Wisata: 3 tab analisis (Performa Paket + grafik Omzet/HPP/Profit,
 * Batch Open Trip + bar okupansi, Detail Pemesanan dengan paginasi), filter responsif mobile.
 */
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../reports/_query.php';

tour_ensure_schema();
$f    = report_ui_filter($_GET);
$from = $f['from'];
$to   = $f['to'];
$mode = trim((string) ($_GET['trip_mode'] ?? ''));
if (!in_array($mode, ['', 'private', 'open_trip'], true)) {
    $mode = '';
}
$activeTab = (string) ($_GET['tab'] ?? 'packages');
if (!in_array($activeTab, ['packages', 'batches', 'bookings'], true)) {
    $activeTab = 'packages';
}
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = (int) ($_GET['per_page'] ?? 50);
if (!in_array($perPage, [25, 50, 100, 250], true)) {
    $perPage = 50;
}

$targetCid = is_super_admin()
    ? (int) ($f['filter_company_id'] ?? 0)
    : (int) (active_company_id() ?? 0);

$rep = ($targetCid > 0 || is_super_admin())
    ? tour_profit_report($targetCid, $from, $to, $mode)
    : [
        'summary'     => ['booking_count' => 0, 'total_pax' => 0, 'revenue' => 0, 'collected' => 0, 'receivable' => 0, 'total_hpp' => 0, 'gross_profit' => 0, 'margin_pct' => 0, 'settled_period' => 0],
        'by_package'  => [],
        'by_schedule' => [],
        'bookings'    => [],
    ];
$sum      = $rep['summary'];
$pkgs     = $rep['by_package'] ?? [];
$scheds   = $rep['by_schedule'] ?? [];
$bookings = $rep['bookings'] ?? [];

$pkgTot = ['bookings' => 0, 'pax' => 0, 'revenue' => 0.0, 'total_hpp' => 0.0, 'profit' => 0.0];
foreach ($pkgs as $pk) {
    $pkgTot['bookings']  += (int) ($pk['bookings'] ?? 0);
    $pkgTot['pax']       += (int) ($pk['pax'] ?? 0);
    $pkgTot['revenue']   += (float) ($pk['revenue'] ?? 0);
    $pkgTot['total_hpp'] += (float) ($pk['total_hpp'] ?? 0);
    $pkgTot['profit']    += (float) ($pk['profit'] ?? 0);
}
$pkgTotMargin = $pkgTot['revenue'] > 0 ? round(($pkgTot['profit'] * 100) / $pkgTot['revenue'], 1) : 0.0;

$schTot = ['booked' => 0, 'quota' => 0, 'revenue' => 0.0, 'total_hpp' => 0.0, 'profit' => 0.0];
foreach ($scheds as $sc) {
    $schTot['booked']    += (int) ($sc['booked_pax'] ?? 0);
    $schTot['quota']     += (int) ($sc['quota_max'] ?? 0);
    $schTot['revenue']   += (float) ($sc['revenue'] ?? 0);
    $schTot['total_hpp'] += (float) ($sc['total_hpp'] ?? 0);
    $schTot['profit']    += (float) ($sc['profit'] ?? 0);
}
$schTotOccPct = $schTot['quota'] > 0 ? round(($schTot['booked'] * 100) / $schTot['quota'], 1) : 0.0;
$schTotMargin = $schTot['revenue'] > 0 ? round(($schTot['profit'] * 100) / $schTot['revenue'], 1) : 0.0;

$bkTot = ['pax' => 0, 'revenue' => 0.0, 'paid' => 0.0, 'hpp' => 0.0, 'profit' => 0.0];
foreach ($bookings as $bk) {
    $bkTot['pax']     += (int) ($bk['pax_count'] ?? 0);
    $bkTot['revenue'] += (float) ($bk['total_price'] ?? 0);
    $bkTot['paid']    += (float) ($bk['total_payment'] ?? 0);
    $bkTot['hpp']     += (float) ($bk['total_cost_hpp'] ?? 0);
    $bkTot['profit']  += (float) ($bk['estimated_profit'] ?? 0);
}

$bkCount = count($bookings);
$pgBk    = paginate($bkCount, $page, $perPage);
$bkPage  = array_slice($bookings, $pgBk['offset'], $pgBk['per_page']);
$bkPageTot = ['pax' => 0, 'revenue' => 0.0, 'paid' => 0.0, 'hpp' => 0.0, 'profit' => 0.0];
foreach ($bkPage as $bk) {
    $bkPageTot['pax']     += (int) ($bk['pax_count'] ?? 0);
    $bkPageTot['revenue'] += (float) ($bk['total_price'] ?? 0);
    $bkPageTot['paid']    += (float) ($bk['total_payment'] ?? 0);
    $bkPageTot['hpp']     += (float) ($bk['total_cost_hpp'] ?? 0);
    $bkPageTot['profit']  += (float) ($bk['estimated_profit'] ?? 0);
}

$exParams = ['from' => $from, 'to' => $to];
if ($mode !== '') {
    $exParams['trip_mode'] = $mode;
}
if (is_super_admin()) {
    $exParams['company_id'] = $targetCid;
}
$exBaseQs = http_build_query($exParams);
$pgParams = array_merge($exParams, ['tab' => 'bookings']);
$pgQuery  = http_build_query($pgParams);

$header_actions = [
    [
        'label' => 'Export',
        'icon'  => 'download',
        'class' => 'btn btn-outline-secondary btn-sm dropdown-toggle',
        'items' => [
            ['label' => 'Excel (.xlsx)', 'icon' => 'file-earmark-excel', 'icon_class' => 'text-success', 'href' => 'pages/tour/reports/profit_export.php?format=xlsx&' . $exBaseQs],
            ['label' => 'CSV (.csv)',   'icon' => 'filetype-csv',       'icon_class' => 'text-success', 'href' => 'pages/tour/reports/profit_export.php?format=csv&' . $exBaseQs],
            ['label' => 'PDF (.pdf)',   'icon' => 'filetype-pdf',       'icon_class' => 'text-danger',  'href' => 'pages/tour/reports/profit_export.php?format=pdf&' . $exBaseQs],
        ],
    ],
    [
        'label'  => 'Cetak',
        'icon'   => 'printer',
        'href'   => 'pages/tour/reports/profit_export.php?format=html&print=1&' . $exBaseQs,
        'class'  => 'btn btn-outline-secondary btn-sm',
        'target' => '_blank',
    ],
];

$activeFilterCount = (
    ($from !== date('Y-m-01') || $to !== date('Y-m-t') ? 1 : 0)
    + ($mode !== '' ? 1 : 0)
    + (is_super_admin() && !empty($f['filter_company_id']) ? 1 : 0)
);
$isFiltered = $activeFilterCount > 0;

$chartPkgs = array_slice($pkgs, 0, 10);
$chartCfg  = [
    'labels'  => array_map(static fn (array $r): string => (string) ($r['name'] ?? '-'), $chartPkgs),
    'revenue' => array_map(static fn (array $r): float => (float) ($r['revenue'] ?? 0), $chartPkgs),
    'hpp'     => array_map(static fn (array $r): float => (float) ($r['total_hpp'] ?? 0), $chartPkgs),
    'profit'  => array_map(static fn (array $r): float => (float) ($r['profit'] ?? 0), $chartPkgs),
];

$active = 'tour_profit';
$title  = 'Laporan Profit Paket Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Laporan Profitabilitas Paket Wisata',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => null, 'Laporan Profit Wisata' => null],
        [['text' => tanggal_indo($from) . ' – ' . tanggal_indo($to), 'class' => 'bg-light text-secondary border']],
        $header_actions
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <button type="button"
                    class="btn btn-outline-secondary btn-sm d-flex d-md-none align-items-center justify-content-between w-100"
                    data-bs-toggle="collapse"
                    data-bs-target="#tourFilterCollapse"
                    aria-expanded="false"
                    aria-controls="tourFilterCollapse">
                <span class="d-inline-flex align-items-center gap-2">
                    <i class="bi bi-funnel"></i>
                    <span>Filter &amp; Periode</span>
                    <?php if ($activeFilterCount > 0): ?>
                        <span class="badge bg-primary rounded-pill"><?= $activeFilterCount ?></span>
                    <?php endif; ?>
                </span>
                <i class="bi bi-chevron-down bk-filter-chevron"></i>
            </button>
            <div class="collapse d-md-block pt-2 pt-md-0" id="tourFilterCollapse">
                <form method="get" class="row g-2 align-items-end erp-filter-bar erp-filter-bar-multi" id="tourFilterForm">
                    <input type="hidden" name="tab" id="tourActiveTabInput" value="<?= e($activeTab) ?>">
                    <input type="hidden" name="page" value="1">
                    <?php if ($perPage !== 50): ?>
                        <input type="hidden" name="per_page" value="<?= $perPage ?>">
                    <?php endif; ?>
                    <?= report_company_filter_col($f) ?>
                    <div class="col-6 col-sm-4 col-lg-2 bk-filter-half">
                        <label class="form-label small mb-1">Dari Tanggal</label>
                        <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="from" value="<?= e($from) ?>">
                    </div>
                    <div class="col-6 col-sm-4 col-lg-2 bk-filter-half">
                        <label class="form-label small mb-1">Sampai Tanggal</label>
                        <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="to" value="<?= e($to) ?>">
                    </div>
                    <div class="col-12 col-sm-4 col-lg-2">
                        <label class="form-label small mb-1">Jenis Trip</label>
                        <select name="trip_mode" class="form-select form-select-sm">
                            <option value="">Semua Jenis Trip</option>
                            <option value="private" <?= $mode === 'private' ? 'selected' : '' ?>>Private Trip</option>
                            <option value="open_trip" <?= $mode === 'open_trip' ? 'selected' : '' ?>>Open Trip</option>
                        </select>
                    </div>
                    <?= ui_filter_actions(APP_URL . '/pages/tour/reports/profit.php', $isFiltered) ?>
                </form>
                <div class="rpt-preset-bar d-flex flex-wrap align-items-center gap-1 mt-2 pt-2 border-top">
                    <span class="small text-muted me-1"><i class="bi bi-calendar-range me-1"></i>Periode Cepat:</span>
                    <?php foreach (report_period_presets() as $key => $p):
                        $isAct = ($from === $p['from'] && $to === $p['to']);
                        $pq = ['from' => $p['from'], 'to' => $p['to'], 'tab' => $activeTab];
                        if ($mode !== '') {
                            $pq['trip_mode'] = $mode;
                        }
                        if (is_super_admin()) {
                            $pq['company_id'] = $targetCid;
                        }
                        $pHref = APP_URL . '/pages/tour/reports/profit.php?' . http_build_query($pq);
                    ?>
                        <a href="<?= e($pHref) ?>" data-preset="<?= e($key) ?>" class="btn btn-sm rpt-preset-pill <?= $isAct ? 'btn-primary active' : 'btn-outline-secondary' ?>"><?= e($p['label']) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <?php
    $cards = [
        ['Omzet Wisata', rupiah((float) $sum['revenue']), (int) $sum['booking_count'] . ' booking · ' . (int) $sum['total_pax'] . ' pax', 'primary', 'compass'],
        ['Uang Masuk / Terbayar', rupiah((float) $sum['collected']), 'Piutang: ' . rupiah((float) $sum['receivable']), 'info', 'check2-circle'],
        ['Total Modal (HPP)', rupiah((float) $sum['total_hpp']), 'Settlement periode: ' . rupiah((float) ($sum['settled_period'] ?? 0)), 'danger', 'receipt-cutoff'],
        ['Laba Kotor Wisata', rupiah((float) $sum['gross_profit']), 'Margin: ' . number_format((float) $sum['margin_pct'], 1, ',', '.') . '%', (float) $sum['gross_profit'] >= 0 ? 'success' : 'danger', 'graph-up-arrow'],
    ];
    ?>
    <div class="row g-2 g-sm-3 mb-3">
        <?php foreach ($cards as [$lbl, $val, $subTxt, $clr, $icon]): ?>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100 bk-kpi-card">
                <div class="card-body d-flex justify-content-between align-items-center gap-2">
                    <div class="min-w-0">
                        <div class="text-muted small"><?= e($lbl) ?></div>
                        <div class="fs-5 fw-bold text-<?= e($clr) ?> text-truncate bk-kpi-value" title="<?= e($val) ?>"><?= e($val) ?></div>
                        <div class="text-muted text-truncate" style="font-size:.75rem;"><?= e($subTxt) ?></div>
                    </div>
                    <i class="bi bi-<?= e($icon) ?> fs-3 text-<?= e($clr) ?> opacity-50 flex-shrink-0 d-none d-sm-inline-block"></i>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <ul class="nav nav-tabs mb-3 bk-report-tabs" id="tourReportTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'packages' ? ' active' : '' ?>" id="tour-tab-packages-btn" data-bs-toggle="tab" data-bs-target="#tour-tab-packages" data-tour-tab="packages" type="button" role="tab">
                <i class="bi bi-compass me-1"></i>Performa Paket
                <span class="badge bg-light text-secondary border ms-1"><?= count($pkgs) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'batches' ? ' active' : '' ?>" id="tour-tab-batches-btn" data-bs-toggle="tab" data-bs-target="#tour-tab-batches" data-tour-tab="batches" type="button" role="tab">
                <i class="bi bi-people me-1"></i>Batch Open Trip
                <span class="badge bg-light text-secondary border ms-1"><?= count($scheds) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'bookings' ? ' active' : '' ?>" id="tour-tab-bookings-btn" data-bs-toggle="tab" data-bs-target="#tour-tab-bookings" data-tour-tab="bookings" type="button" role="tab">
                <i class="bi bi-list-ul me-1"></i>Detail Pemesanan
                <span class="badge bg-light text-secondary border ms-1"><?= number_format($bkCount, 0, ',', '.') ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="tourReportTabContent">
        <div class="tab-pane fade<?= $activeTab === 'packages' ? ' show active' : '' ?>" id="tour-tab-packages" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-bar-chart me-1 text-primary"></i>Perbandingan Omzet, HPP &amp; Profit Paket</span>
                    <span class="small text-muted"><?= count($chartPkgs) > 0 ? 'Top ' . count($chartPkgs) . ' paket' : 'Periode ' . e(tanggal_indo($from)) ?></span>
                </div>
                <div class="card-body">
                    <?php if (!$pkgs): ?>
                        <div class="text-center text-muted py-4">Belum ada transaksi paket wisata pada periode ini.</div>
                    <?php else: ?>
                        <div class="vst-chart-stage bk-trend-stage" data-chart-stage="tourPkgChart">
                            <div class="vst-chart-skel" aria-hidden="true">
                                <div class="vst-chart-skel-bars">
                                    <span class="vst-skel" style="height:48%"></span>
                                    <span class="vst-skel" style="height:76%"></span>
                                    <span class="vst-skel" style="height:60%"></span>
                                    <span class="vst-skel" style="height:88%"></span>
                                    <span class="vst-skel" style="height:70%"></span>
                                </div>
                            </div>
                            <canvas id="tourPkgChart"></canvas>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Performa per Paket Wisata</span>
                    <span class="small text-muted">Margin rata-rata: <strong><?= e(number_format($pkgTotMargin, 1, ',', '.')) ?>%</strong></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light"><tr><th>Paket</th><th class="text-center">Booking</th><th class="text-center">Pax</th><th class="text-end">Omzet</th><th class="text-end">HPP</th><th class="text-end">Profit</th><th class="text-end">Margin</th></tr></thead>
                        <tbody>
                        <?php if (!$pkgs): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">Belum ada transaksi pada periode ini.</td></tr>
                        <?php else: foreach ($pkgs as $pk):
                            $pkRev  = (float) ($pk['revenue'] ?? 0);
                            $pkProf = (float) ($pk['profit'] ?? 0);
                            $pkMgn  = $pkRev > 0 ? round(($pkProf * 100) / $pkRev, 1) : 0.0;
                        ?>
                            <tr>
                                <td><div class="fw-semibold"><?= e((string) $pk['name']) ?></div><div><?= tour_mode_badge((string) $pk['trip_mode']) ?></div></td>
                                <td class="text-center"><?= (int) ($pk['bookings'] ?? 0) ?></td>
                                <td class="text-center"><?= (int) $pk['pax'] ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah($pkRev)) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah((float) $pk['total_hpp'])) ?></td>
                                <td class="text-end text-nowrap fw-bold <?= $pkProf >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($pkProf)) ?></td>
                                <td class="text-end text-nowrap"><?= e(number_format($pkMgn, 1, ',', '.')) ?>%</td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                        <?php if ($pkgs): ?>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td>Total</td>
                                <td class="text-center"><?= (int) $pkgTot['bookings'] ?></td>
                                <td class="text-center"><?= (int) $pkgTot['pax'] ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah($pkgTot['revenue'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($pkgTot['total_hpp'])) ?></td>
                                <td class="text-end text-nowrap <?= $pkgTot['profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($pkgTot['profit'])) ?></td>
                                <td class="text-end text-nowrap"><?= e(number_format($pkgTotMargin, 1, ',', '.')) ?>%</td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'batches' ? ' show active' : '' ?>" id="tour-tab-batches" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Performa Batch Open Trip</span>
                    <span class="small text-muted"><?= count($scheds) ?> batch · Okupansi total <strong><?= e(number_format($schTotOccPct, 1, ',', '.')) ?>%</strong></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light"><tr><th>Batch</th><th style="min-width:130px;">Okupansi</th><th class="text-end">Omzet</th><th class="text-end">HPP</th><th class="text-end">Profit</th><th class="text-end">Margin</th></tr></thead>
                        <tbody>
                        <?php if (!$scheds): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">Belum ada batch Open Trip pada periode ini.</td></tr>
                        <?php else: foreach ($scheds as $sc):
                            $booked  = (int) ($sc['booked_pax'] ?? 0);
                            $quota   = max(0, (int) ($sc['quota_max'] ?? 0));
                            $occPct  = $quota > 0 ? min(100, round(($booked * 100) / $quota, 1)) : 0.0;
                            $barCls  = $occPct >= 85 ? 'bg-success' : ($occPct >= 50 ? 'bg-info' : 'bg-warning');
                            $scRev   = (float) ($sc['revenue'] ?? 0);
                            $scProf  = (float) ($sc['profit'] ?? 0);
                            $scMgn   = $scRev > 0 ? round(($scProf * 100) / $scRev, 1) : 0.0;
                        ?>
                            <tr>
                                <td>
                                    <a href="<?= e(APP_URL) ?>/pages/tour/schedules/detail.php?id=<?= (int) $sc['id'] ?>" class="fw-bold text-decoration-none"><?= e((string) $sc['code']) ?></a>
                                    <div class="text-muted"><?= e((string) $sc['package_name']) ?> · <?= e(tanggal_indo((string) $sc['start_date'])) ?></div>
                                </td>
                                <td>
                                    <div class="d-flex justify-content-between align-items-center mb-1" style="font-size:.75rem;">
                                        <span class="fw-semibold"><?= $booked ?>/<?= $quota ?> pax</span>
                                        <span class="text-muted"><?= e(number_format($occPct, 0, ',', '.')) ?>%</span>
                                    </div>
                                    <div class="progress" style="height:6px;">
                                        <div class="progress-bar <?= e($barCls) ?>" role="progressbar" style="width: <?= e((string) $occPct) ?>%;" aria-valuenow="<?= e((string) $occPct) ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                    </div>
                                </td>
                                <td class="text-end text-nowrap"><?= e(rupiah($scRev)) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah((float) $sc['total_hpp'])) ?></td>
                                <td class="text-end text-nowrap fw-bold <?= $scProf >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($scProf)) ?></td>
                                <td class="text-end text-nowrap"><?= e(number_format($scMgn, 1, ',', '.')) ?>%</td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                        <?php if ($scheds): ?>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td>Total (<?= count($scheds) ?> batch)</td>
                                <td><?= (int) $schTot['booked'] ?>/<?= (int) $schTot['quota'] ?> pax (<?= e(number_format($schTotOccPct, 1, ',', '.')) ?>%)</td>
                                <td class="text-end text-nowrap"><?= e(rupiah($schTot['revenue'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($schTot['total_hpp'])) ?></td>
                                <td class="text-end text-nowrap <?= $schTot['profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($schTot['profit'])) ?></td>
                                <td class="text-end text-nowrap"><?= e(number_format($schTotMargin, 1, ',', '.')) ?>%</td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'bookings' ? ' show active' : '' ?>" id="tour-tab-bookings" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-list-ul me-1 text-primary"></i>Detail Pemesanan Wisata</span>
                    <span class="small text-muted"><?= number_format($bkCount, 0, ',', '.') ?> pemesanan aktif</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light"><tr>
                            <th>Tanggal</th>
                            <th>No. Resi</th>
                            <th>Jenis Trip</th>
                            <th>Paket</th>
                            <th>Pemesan</th>
                            <th class="text-center">Pax</th>
                            <th class="text-end">Omzet</th>
                            <th class="text-end">Terbayar</th>
                            <th class="text-end">HPP</th>
                            <th class="text-end">Profit</th>
                            <th>Status</th>
                        </tr></thead>
                        <tbody>
                        <?php if (!$bkPage): ?>
                            <tr><td colspan="11" class="text-center text-muted py-4">Belum ada pemesanan wisata pada periode ini.</td></tr>
                        <?php else: foreach ($bkPage as $bk): ?>
                            <tr>
                                <td class="text-nowrap"><?= e(tanggal_indo((string) $bk['date'])) ?></td>
                                <td class="text-nowrap"><a class="fw-semibold text-decoration-none" href="<?= e(APP_URL) ?>/pages/tour/bookings/detail.php?id=<?= (int) $bk['id'] ?>"><?= e((string) $bk['document_number']) ?></a></td>
                                <td><?= tour_mode_badge((string) $bk['trip_mode']) ?></td>
                                <td><?= e((string) $bk['package_name']) ?></td>
                                <td><?= e((string) $bk['passenger_name']) ?></td>
                                <td class="text-center"><?= (int) $bk['pax_count'] ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah((float) $bk['total_price'])) ?></td>
                                <td class="text-end text-nowrap text-success"><?= e(rupiah((float) $bk['total_payment'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah((float) $bk['total_cost_hpp'])) ?></td>
                                <td class="text-end text-nowrap fw-semibold <?= (float) $bk['estimated_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah((float) $bk['estimated_profit'])) ?></td>
                                <td class="text-nowrap"><?= status_badge((string) $bk['status']) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                        <?php if ($bkPage): ?>
                        <tfoot class="table-light fw-semibold">
                            <?php if ($pgBk['total_pages'] > 1): ?>
                            <tr class="text-muted small">
                                <td colspan="5">Subtotal Halaman Ini (<?= count($bkPage) ?> booking)</td>
                                <td class="text-center"><?= (int) $bkPageTot['pax'] ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah($bkPageTot['revenue'])) ?></td>
                                <td class="text-end text-nowrap text-success"><?= e(rupiah($bkPageTot['paid'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($bkPageTot['hpp'])) ?></td>
                                <td class="text-end text-nowrap <?= $bkPageTot['profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($bkPageTot['profit'])) ?></td>
                                <td></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="5">Total Semua Pemesanan (<?= number_format($bkCount, 0, ',', '.') ?> booking)</td>
                                <td class="text-center"><?= (int) $bkTot['pax'] ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah($bkTot['revenue'])) ?></td>
                                <td class="text-end text-nowrap text-success"><?= e(rupiah($bkTot['paid'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($bkTot['hpp'])) ?></td>
                                <td class="text-end text-nowrap <?= $bkTot['profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($bkTot['profit'])) ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
                <?php if ($bkCount > 0): ?>
                <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                    <span class="small text-muted">Halaman <?= (int) $pgBk['current'] ?> dari <?= (int) $pgBk['total_pages'] ?> (<?= number_format($bkCount, 0, ',', '.') ?> pemesanan)</span>
                    <?= pagination_html($pgBk, $pgQuery, ['per_page_options' => [25, 50, 100, 250]]) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script>
(function () {
  var activeTabInput = document.getElementById('tourActiveTabInput');
  var tabButtons     = document.querySelectorAll('#tourReportTabs [data-tour-tab]');
  var chartCfg       = <?= json_encode($chartCfg, JSON_UNESCAPED_UNICODE) ?>;
  var chart          = null;

  function markChartReady(canvasEl) {
    var stage = canvasEl && canvasEl.closest ? canvasEl.closest('.vst-chart-stage') : null;
    if (stage) stage.classList.add('is-ready');
  }
  function markAllChartsReady() {
    document.querySelectorAll('.vst-chart-stage').forEach(function (st) {
      st.classList.add('is-ready');
    });
  }

  function themePalette() {
    var cs = getComputedStyle(document.documentElement);
    var dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    return {
      text: (cs.getPropertyValue('--text-color') || '').trim() || (dark ? '#e3e8ee' : '#212529'),
      grid: dark ? 'rgba(255,255,255,0.09)' : 'rgba(0,0,0,0.08)'
    };
  }

  var fmt = function (v) { return 'Rp ' + Number(v).toLocaleString('id-ID'); };
  var jt  = function (v) { return 'Rp ' + (v / 1000000).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' jt'; };

  function initPkgChart() {
    if (typeof Chart === 'undefined') {
      markAllChartsReady();
      return;
    }
    var el = document.getElementById('tourPkgChart');
    if (!el || chart || !Array.isArray(chartCfg.labels) || !chartCfg.labels.length) {
      markAllChartsReady();
      return;
    }
    var pal = themePalette();
    Chart.defaults.color = pal.text;
    Chart.defaults.borderColor = pal.grid;
    chart = new Chart(el, {
      type: 'bar',
      data: {
        labels: chartCfg.labels,
        datasets: [
          { label: 'Omzet', data: chartCfg.revenue, backgroundColor: 'rgba(13,110,253,.78)', borderRadius: 4 },
          { label: 'HPP',   data: chartCfg.hpp,     backgroundColor: 'rgba(220,53,69,.75)',  borderRadius: 4 },
          { label: 'Profit',data: chartCfg.profit,  backgroundColor: 'rgba(25,135,84,.82)',  borderRadius: 4 }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom', labels: { color: pal.text } },
          tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + fmt(c.parsed.y); } } }
        },
        scales: {
          x: { ticks: { color: pal.text, autoSkip: true, maxRotation: 25 }, grid: { color: pal.grid } },
          y: { ticks: { color: pal.text, callback: jt }, grid: { color: pal.grid } }
        }
      }
    });
    markChartReady(el);
  }

  function applyChartTheme() {
    if (!chart) return;
    var pal = themePalette();
    Chart.defaults.color = pal.text;
    Chart.defaults.borderColor = pal.grid;
    if (chart.options.plugins && chart.options.plugins.legend && chart.options.plugins.legend.labels) {
      chart.options.plugins.legend.labels.color = pal.text;
    }
    if (chart.options.scales) {
      Object.values(chart.options.scales).forEach(function (sc) {
        if (sc.ticks) sc.ticks.color = pal.text;
        if (sc.grid) sc.grid.color = pal.grid;
      });
    }
    chart.update('none');
  }

  if (!activeTabInput || activeTabInput.value === 'packages') {
    initPkgChart();
  }

  tabButtons.forEach(function (btn) {
    btn.addEventListener('shown.bs.tab', function () {
      var t = btn.getAttribute('data-tour-tab') || 'packages';
      if (activeTabInput) activeTabInput.value = t;
      try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', t);
        window.history.replaceState(null, '', u.toString());
      } catch (e) {}
      if (t === 'packages') {
        initPkgChart();
        if (chart && typeof chart.resize === 'function') chart.resize();
      }
    });
  });

  window.addEventListener('vst:themechange', applyChartTheme);
})();
</script>
