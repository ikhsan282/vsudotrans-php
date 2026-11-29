<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid  = active_company_id();
$from = parse_valid_ymd($_GET['from'] ?? null) ?? date('Y-m-01');
$to   = parse_valid_ymd($_GET['to'] ?? null) ?? date('Y-m-t');
$mode = trim((string) ($_GET['trip_mode'] ?? ''));

$targetCid = $cid ?? (int) ($_GET['company_id'] ?? 0);
$companies = accessible_companies();
if ($targetCid <= 0 && $companies) {
    $targetCid = (int) $companies[0]['id'];
}

$rep = $targetCid > 0 ? tour_profit_report($targetCid, $from, $to, $mode) : [
    'summary' => ['booking_count' => 0, 'total_pax' => 0, 'revenue' => 0, 'collected' => 0, 'receivable' => 0, 'total_hpp' => 0, 'gross_profit' => 0, 'margin_pct' => 0, 'settled_period' => 0],
    'by_package' => [], 'by_schedule' => [],
];
$sum = $rep['summary'];

$active = 'tour_profit';
$title  = 'Laporan Profit Paket Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Laporan Profitabilitas Paket Wisata',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => null, 'Laporan Profit Wisata' => null],
        [['text' => tanggal_indo($from) . ' – ' . tanggal_indo($to), 'class' => 'bg-light text-secondary border']],
        []
    ) ?>

    <div class="card shadow-sm border-0 mb-3"><div class="card-body py-2 px-3">
        <form method="get" class="row g-2 align-items-center erp-filter-bar">
            <?php if ($cid === null && count($companies) > 1): ?>
            <div class="col-12 col-md-3">
                <select name="company_id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($companies as $cp): ?>
                        <option value="<?= (int) $cp['id'] ?>" <?= $targetCid === (int) $cp['id'] ? 'selected' : '' ?>><?= e((string) $cp['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-6 col-md-2"><input type="date" name="from" value="<?= e($from) ?>" class="form-control form-control-sm"></div>
            <div class="col-6 col-md-2"><input type="date" name="to" value="<?= e($to) ?>" class="form-control form-control-sm"></div>
            <div class="col-6 col-md-3">
                <select name="trip_mode" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">Semua Jenis Trip</option>
                    <option value="private" <?= $mode === 'private' ? 'selected' : '' ?>>Private Trip</option>
                    <option value="open_trip" <?= $mode === 'open_trip' ? 'selected' : '' ?>>Open Trip</option>
                </select>
            </div>
            <div class="col-6 col-md-2"><button type="submit" class="btn btn-sm btn-primary w-100"><i class="bi bi-funnel me-1"></i>Tampilkan</button></div>
        </form>
    </div></div>

    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3"><div class="card shadow-sm border-0"><div class="card-body py-2 px-3">
            <div class="text-muted small">Omzet Wisata (<?= (int) $sum['booking_count'] ?> booking · <?= (int) $sum['total_pax'] ?> pax)</div>
            <div class="fs-5 fw-bold text-primary"><?= e(rupiah((float) $sum['revenue'])) ?></div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card shadow-sm border-0"><div class="card-body py-2 px-3">
            <div class="text-muted small">Uang Masuk / Terbayar</div>
            <div class="fs-5 fw-bold"><?= e(rupiah((float) $sum['collected'])) ?></div>
            <div class="small text-danger">Piutang: <?= e(rupiah((float) $sum['receivable'])) ?></div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card shadow-sm border-0"><div class="card-body py-2 px-3">
            <div class="text-muted small">Total Modal Mitra (HPP)</div>
            <div class="fs-5 fw-bold text-danger"><?= e(rupiah((float) $sum['total_hpp'])) ?></div>
            <div class="small text-muted">Settlement Periode: <?= e(rupiah((float) $sum['settled_period'])) ?></div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card shadow-sm border-0"><div class="card-body py-2 px-3">
            <div class="text-muted small">Laba Kotor Wisata</div>
            <div class="fs-5 fw-bold text-success"><?= e(rupiah((float) $sum['gross_profit'])) ?></div>
            <div class="small text-success">Margin: <?= e((string) $sum['margin_pct']) ?>%</div>
        </div></div></div>
    </div>

    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0"><div class="card-header bg-transparent fw-bold">Performa per Paket Wisata</div>
            <div class="card-body p-0"><div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Paket</th><th class="text-center">Pax</th><th class="text-end">Omzet</th><th class="text-end">HPP</th><th class="text-end">Profit</th></tr></thead>
                    <tbody>
                    <?php if (!$rep['by_package']): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">Belum ada transaksi pada periode ini.</td></tr>
                    <?php else: foreach ($rep['by_package'] as $pk): ?>
                        <tr>
                            <td><div class="fw-semibold"><?= e((string) $pk['name']) ?></div><div><?= tour_mode_badge((string) $pk['trip_mode']) ?></div></td>
                            <td class="text-center"><?= (int) $pk['pax'] ?></td>
                            <td class="text-end"><?= e(rupiah((float) $pk['revenue'])) ?></td>
                            <td class="text-end text-danger"><?= e(rupiah((float) $pk['total_hpp'])) ?></td>
                            <td class="text-end fw-bold text-success"><?= e(rupiah((float) $pk['profit'])) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div></div></div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0"><div class="card-header bg-transparent fw-bold">Performa Batch Open Trip</div>
            <div class="card-body p-0"><div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr><th>Batch</th><th class="text-center">Peserta</th><th class="text-end">Omzet</th><th class="text-end">HPP</th><th class="text-end">Profit</th></tr></thead>
                    <tbody>
                    <?php if (!$rep['by_schedule']): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">Belum ada batch Open Trip pada periode ini.</td></tr>
                    <?php else: foreach ($rep['by_schedule'] as $sc): ?>
                        <tr>
                            <td><a href="<?= e(APP_URL) ?>/pages/tour/schedules/detail.php?id=<?= (int) $sc['id'] ?>" class="fw-bold text-decoration-none"><?= e((string) $sc['code']) ?></a><div class="text-muted"><?= e((string) $sc['package_name']) ?></div></td>
                            <td class="text-center"><?= (int) $sc['booked_pax'] ?>/<?= (int) $sc['quota_max'] ?></td>
                            <td class="text-end"><?= e(rupiah((float) $sc['revenue'])) ?></td>
                            <td class="text-end text-danger"><?= e(rupiah((float) $sc['total_hpp'])) ?></td>
                            <td class="text-end fw-bold text-success"><?= e(rupiah((float) $sc['profit'])) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div></div></div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
