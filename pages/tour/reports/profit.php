<?php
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

$pkgTot = ['pax' => 0, 'revenue' => 0.0, 'total_hpp' => 0.0, 'profit' => 0.0];
foreach ($pkgs as $pk) {
    $pkgTot['pax']       += (int) ($pk['pax'] ?? 0);
    $pkgTot['revenue']   += (float) ($pk['revenue'] ?? 0);
    $pkgTot['total_hpp'] += (float) ($pk['total_hpp'] ?? 0);
    $pkgTot['profit']    += (float) ($pk['profit'] ?? 0);
}
$schTot = ['booked' => 0, 'quota' => 0, 'revenue' => 0.0, 'total_hpp' => 0.0, 'profit' => 0.0];
foreach ($scheds as $sc) {
    $schTot['booked']    += (int) ($sc['booked_pax'] ?? 0);
    $schTot['quota']     += (int) ($sc['quota_max'] ?? 0);
    $schTot['revenue']   += (float) ($sc['revenue'] ?? 0);
    $schTot['total_hpp'] += (float) ($sc['total_hpp'] ?? 0);
    $schTot['profit']    += (float) ($sc['profit'] ?? 0);
}
$bkTot = ['pax' => 0, 'revenue' => 0.0, 'paid' => 0.0, 'hpp' => 0.0, 'profit' => 0.0];
foreach ($bookings as $bk) {
    $bkTot['pax']     += (int) ($bk['pax_count'] ?? 0);
    $bkTot['revenue'] += (float) ($bk['total_price'] ?? 0);
    $bkTot['paid']    += (float) ($bk['total_payment'] ?? 0);
    $bkTot['hpp']     += (float) ($bk['total_cost_hpp'] ?? 0);
    $bkTot['profit']  += (float) ($bk['estimated_profit'] ?? 0);
}

$exParams = ['from' => $from, 'to' => $to];
if ($mode !== '') {
    $exParams['trip_mode'] = $mode;
}
if (is_super_admin()) {
    $exParams['company_id'] = $targetCid;
}
$exBaseQs = http_build_query($exParams);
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

$isFiltered = (
    $from !== date('Y-m-01')
    || $to !== date('Y-m-t')
    || $mode !== ''
    || (is_super_admin() && !empty($f['filter_company_id']))
);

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

    <div class="card shadow-sm border-0 mb-3"><div class="card-body py-2 px-3">
        <form method="get" class="row g-2 align-items-end erp-filter-bar">
            <?= report_company_filter_col($f) ?>
            <div class="col-6 col-sm-4 col-lg-2">
                <label class="form-label small mb-1">Dari Tanggal</label>
                <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="from" value="<?= e($from) ?>">
            </div>
            <div class="col-6 col-sm-4 col-lg-2">
                <label class="form-label small mb-1">Sampai Tanggal</label>
                <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="to" value="<?= e($to) ?>">
            </div>
            <div class="col-6 col-sm-4 col-lg-2">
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
                $pq = ['from' => $p['from'], 'to' => $p['to']];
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
    </div></div>

    <?php
    $cards = [
        ['Omzet Wisata', rupiah((float) $sum['revenue']), (int) $sum['booking_count'] . ' booking · ' . (int) $sum['total_pax'] . ' pax', 'primary', 'compass'],
        ['Uang Masuk / Terbayar', rupiah((float) $sum['collected']), 'Piutang: ' . rupiah((float) $sum['receivable']), 'info', 'check2-circle'],
        ['Total Modal (HPP)', rupiah((float) $sum['total_hpp']), 'Settlement periode: ' . rupiah((float) ($sum['settled_period'] ?? 0)), 'danger', 'receipt-cutoff'],
        ['Laba Kotor Wisata', rupiah((float) $sum['gross_profit']), 'Margin: ' . number_format((float) $sum['margin_pct'], 1, ',', '.') . '%', (float) $sum['gross_profit'] >= 0 ? 'success' : 'danger', 'graph-up-arrow'],
    ];
    ?>
    <div class="row g-3 mb-3">
        <?php foreach ($cards as [$lbl, $val, $subTxt, $clr, $icon]): ?>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body d-flex justify-content-between align-items-center gap-2">
                    <div class="min-w-0">
                        <div class="text-muted small"><?= e($lbl) ?></div>
                        <div class="fs-5 fw-bold text-<?= e($clr) ?> text-truncate"><?= e($val) ?></div>
                        <div class="text-muted" style="font-size:.75rem;"><?= e($subTxt) ?></div>
                    </div>
                    <i class="bi bi-<?= e($icon) ?> fs-3 text-<?= e($clr) ?> opacity-50 flex-shrink-0"></i>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0 h-100"><div class="card-header bg-white fw-semibold">Performa per Paket Wisata</div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Paket</th><th class="text-center">Pax</th><th class="text-end">Omzet</th><th class="text-end">HPP</th><th class="text-end">Profit</th></tr></thead>
                    <tbody>
                    <?php if (!$pkgs): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">Belum ada transaksi pada periode ini.</td></tr>
                    <?php else: foreach ($pkgs as $pk): ?>
                        <tr>
                            <td><div class="fw-semibold"><?= e((string) $pk['name']) ?></div><div><?= tour_mode_badge((string) $pk['trip_mode']) ?></div></td>
                            <td class="text-center"><?= (int) $pk['pax'] ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah((float) $pk['revenue'])) ?></td>
                            <td class="text-end text-nowrap text-danger"><?= e(rupiah((float) $pk['total_hpp'])) ?></td>
                            <td class="text-end text-nowrap fw-bold text-success"><?= e(rupiah((float) $pk['profit'])) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                    <?php if ($pkgs): ?>
                    <tfoot class="table-light fw-semibold">
                        <tr>
                            <td>Total</td>
                            <td class="text-center"><?= (int) $pkgTot['pax'] ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah($pkgTot['revenue'])) ?></td>
                            <td class="text-end text-nowrap text-danger"><?= e(rupiah($pkgTot['total_hpp'])) ?></td>
                            <td class="text-end text-nowrap text-success"><?= e(rupiah($pkgTot['profit'])) ?></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div></div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0 h-100"><div class="card-header bg-white fw-semibold">Performa Batch Open Trip</div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Batch</th><th class="text-center">Peserta</th><th class="text-end">Omzet</th><th class="text-end">HPP</th><th class="text-end">Profit</th></tr></thead>
                    <tbody>
                    <?php if (!$scheds): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">Belum ada batch Open Trip pada periode ini.</td></tr>
                    <?php else: foreach ($scheds as $sc): ?>
                        <tr>
                            <td>
                                <a href="<?= e(APP_URL) ?>/pages/tour/schedules/detail.php?id=<?= (int) $sc['id'] ?>" class="fw-bold text-decoration-none"><?= e((string) $sc['code']) ?></a>
                                <div class="text-muted"><?= e((string) $sc['package_name']) ?> · <?= e(tanggal_indo((string) $sc['start_date'])) ?></div>
                            </td>
                            <td class="text-center"><?= (int) $sc['booked_pax'] ?>/<?= (int) $sc['quota_max'] ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah((float) $sc['revenue'])) ?></td>
                            <td class="text-end text-nowrap text-danger"><?= e(rupiah((float) $sc['total_hpp'])) ?></td>
                            <td class="text-end text-nowrap fw-bold text-success"><?= e(rupiah((float) $sc['profit'])) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                    <?php if ($scheds): ?>
                    <tfoot class="table-light fw-semibold">
                        <tr>
                            <td>Total (<?= count($scheds) ?> batch)</td>
                            <td class="text-center"><?= (int) $schTot['booked'] ?>/<?= (int) $schTot['quota'] ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah($schTot['revenue'])) ?></td>
                            <td class="text-end text-nowrap text-danger"><?= e(rupiah($schTot['total_hpp'])) ?></td>
                            <td class="text-end text-nowrap text-success"><?= e(rupiah($schTot['profit'])) ?></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div></div>
        </div>
    </div>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span class="fw-semibold"><i class="bi bi-list-ul me-1 text-primary"></i>Detail Pemesanan Wisata</span>
            <span class="small text-muted"><?= count($bookings) ?> pemesanan aktif</span>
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
                <?php if (!$bookings): ?>
                    <tr><td colspan="11" class="text-center text-muted py-4">Belum ada pemesanan wisata pada periode ini.</td></tr>
                <?php else: foreach ($bookings as $bk): ?>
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
                <?php if ($bookings): ?>
                <tfoot class="table-light fw-semibold">
                    <tr>
                        <td colspan="5">Total (<?= count($bookings) ?> booking)</td>
                        <td class="text-center"><?= (int) $bkTot['pax'] ?></td>
                        <td class="text-end text-nowrap"><?= e(rupiah($bkTot['revenue'])) ?></td>
                        <td class="text-end text-nowrap text-success"><?= e(rupiah($bkTot['paid'])) ?></td>
                        <td class="text-end text-nowrap text-danger"><?= e(rupiah($bkTot['hpp'])) ?></td>
                        <td class="text-end text-nowrap text-success"><?= e(rupiah($bkTot['profit'])) ?></td>
                        <td></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
