<?php
/**
 * Laporan Pengeluaran Harian — Komisi & BBM Trip + Penyesuaian Gaji + Pengeluaran Lainnya + Sparepart.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('finance.view');
require_once __DIR__ . '/_daily_cash_query.php';

$f       = daily_cash_filter($_GET);
$company = daily_company_info($f);
$data    = daily_expense_data($f);

$comms     = $data['commissions'];
$salaries  = $data['salary_items'];
$others    = $data['other_expenses'];
$spares    = $data['sparepart_items'];
$maxTerms  = (int) $data['max_termins'];
$crewCols  = $data['crew_cols'];
$meta      = $data['meta'];
$sum       = $data['summary'];
$showPtCol = is_super_admin() && (int) ($f['filter_company_id'] ?? 0) === 0;

$isBus    = !empty($crewCols['is_bus_mode']);
$hasGuide = !empty($crewCols['has_guide']);

$roman = static function (int $idx): string {
    $map = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII'];
    return $map[$idx] ?? (string) $idx;
};

$modeLabel = match ($meta['resolved_comm_mode']) {
    'h1'       => 'Uang Jalan H-1 (Trip berangkat ' . tanggal_indo($meta['trip_date']) . ')',
    'same_day' => 'Trip Berangkat Hari Ini (' . tanggal_indo($meta['trip_date']) . ')',
    default    => 'Tanggal Bayar Kas (' . tanggal_indo($f['date']) . ')',
};

$renderCrewCell = static function (array $items, float $total): string {
    if (!$items && $total <= 0) {
        return '<span class="text-muted">—</span>';
    }
    if (!$items) {
        return e(number_format($total, 0, ',', '.'));
    }
    $lines = [];
    foreach ($items as $it) {
        $lines[] = '<div class="text-nowrap">' . e($it['name']) . ' <span class="text-muted">' . e(number_format((float) $it['amount'], 0, ',', '.')) . '</span></div>';
    }
    if (count($items) > 1) {
        $lines[] = '<div class="border-top mt-1 pt-1 fw-semibold text-nowrap">' . e(number_format($total, 0, ',', '.')) . '</div>';
    }
    return implode('', $lines);
};

$expBase   = APP_URL . '/pages/reports/daily_expense_export.php?' . http_build_query(daily_cash_query_params($f));
$prevUrl   = APP_URL . '/pages/reports/daily_expense.php?' . http_build_query(daily_cash_query_params($f, ['date' => $f['prev_date']]));
$nextUrl   = APP_URL . '/pages/reports/daily_expense.php?' . http_build_query(daily_cash_query_params($f, ['date' => $f['next_date']]));
$todayUrl  = APP_URL . '/pages/reports/daily_expense.php?' . http_build_query(daily_cash_query_params($f, ['date' => date('Y-m-d')]));
$incPageUrl = APP_URL . '/pages/reports/daily_income.php?' . http_build_query(daily_cash_query_params($f));

$active = 'reports';
$title  = 'Laporan Pengeluaran Harian';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dc-term-cell { min-width: 92px; font-size: 0.78rem; line-height: 1.25; }
.dc-term-today { background: rgba(13, 110, 253, 0.10); border: 1px solid rgba(13, 110, 253, 0.35); border-radius: 4px; padding: 2px 4px; font-weight: 600; color: #0d6efd; display: inline-block; }
[data-bs-theme="dark"] .dc-term-today { background: rgba(59, 130, 246, 0.22); color: #93c5fd; }
.dc-row-warn td { background-color: rgba(255, 193, 7, 0.09) !important; }
</style>

<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Laporan Pengeluaran',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => 'pages/reports/finance.php', 'Laporan Pengeluaran' => null],
        [['text' => tanggal_indo($f['date']), 'class' => 'bg-light text-secondary border']],
        [
            ['label' => 'Laporan Pemasukan', 'href' => $incPageUrl, 'icon' => 'arrow-down-left-square', 'class' => 'btn-outline-success'],
            ['label' => 'PDF',   'href' => $expBase . '&format=pdf',          'icon' => 'filetype-pdf',  'class' => 'btn-outline-danger',  'target' => '_blank'],
            ['label' => 'Cetak', 'href' => $expBase . '&format=html&print=1', 'icon' => 'printer',       'class' => 'btn-outline-primary', 'target' => '_blank'],
            ['label' => 'Excel', 'href' => $expBase . '&format=xlsx',         'icon' => 'file-earmark-spreadsheet', 'class' => 'btn-outline-success'],
        ]
    ) ?>

    <!-- Filter Bar -->
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form method="get" class="row g-2 align-items-end">
                <?= report_company_filter_col($f) ?>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1">Tanggal Pengeluaran</label>
                    <div class="input-group input-group-sm">
                        <a class="btn btn-outline-secondary" href="<?= e($prevUrl) ?>" title="Hari Sebelumnya"><i class="bi bi-chevron-left"></i></a>
                        <input type="date" name="date" class="form-control" value="<?= e($f['date']) ?>">
                        <a class="btn btn-outline-secondary" href="<?= e($nextUrl) ?>" title="Hari Berikutnya"><i class="bi bi-chevron-right"></i></a>
                        <a class="btn btn-outline-primary" href="<?= e($todayUrl) ?>">Hari Ini</a>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-lg-2">
                    <label class="form-label small mb-1">Jenis Layanan</label>
                    <select name="booking_type" class="form-select form-select-sm">
                        <option value="all"<?= $f['booking_type'] === 'all' ? ' selected' : '' ?>>Semua Layanan</option>
                        <option value="rental"<?= $f['booking_type'] === 'rental' ? ' selected' : '' ?>>Sewa / Rental</option>
                        <option value="travel"<?= $f['booking_type'] === 'travel' ? ' selected' : '' ?>>Travel / Paket</option>
                        <option value="tour"<?= $f['booking_type'] === 'tour' ? ' selected' : '' ?>>Paket Wisata</option>
                    </select>
                </div>
                <div class="col-6 col-sm-4 col-lg-3">
                    <label class="form-label small mb-1">Basis Komisi Trip</label>
                    <select name="comm_mode" class="form-select form-select-sm">
                        <option value="auto"<?= $f['comm_mode'] === 'auto' ? ' selected' : '' ?>>Otomatis (Sesuai Profil PT)</option>
                        <option value="h1"<?= $f['comm_mode'] === 'h1' ? ' selected' : '' ?>>Berangkat Besok (H+1 / Uang Jalan H-1)</option>
                        <option value="same_day"<?= $f['comm_mode'] === 'same_day' ? ' selected' : '' ?>>Berangkat Hari Ini (H)</option>
                        <option value="cash"<?= $f['comm_mode'] === 'cash' ? ' selected' : '' ?>>Tanggal Bayar Kas (Buku Kas)</option>
                    </select>
                </div>
                <div class="col-12 col-sm-4 col-lg-1 d-grid">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search"></i></button>
                </div>
            </form>
        </div>
    </div>

    <!-- KPI Cards -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100 border-start border-4 border-danger">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Total Pengeluaran</div>
                    <div class="fs-5 fw-bold text-danger"><?= e(rupiah((float) $sum['grand_total'])) ?></div>
                    <div class="small text-muted"><?= e(tanggal_indo($f['date'])) ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Komisi &amp; BBM Trip</div>
                    <div class="fs-5 fw-bold"><?= e(rupiah((float) $sum['comm_total'])) ?></div>
                    <div class="small text-muted">
                        <?= count($comms) ?> trip
                        <?php if ((int) $sum['unpaid_warn_count'] > 0): ?>
                            · <span class="text-warning fw-semibold"><i class="bi bi-exclamation-triangle-fill"></i> <?= (int) $sum['unpaid_warn_count'] ?> belum lunas</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Penyesuaian Gaji</div>
                    <div class="fs-5 fw-bold"><?= e(rupiah((float) $sum['salary_total'])) ?></div>
                    <div class="small text-muted"><?= count($salaries) ?> karyawan</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Lainnya &amp; Sparepart</div>
                    <div class="fs-5 fw-bold"><?= e(rupiah((float) $sum['other_total'] + (float) $sum['sparepart_total'])) ?></div>
                    <div class="small text-muted">Lain <?= e(rupiah((float) $sum['other_total'])) ?> · Sparepart <?= e(rupiah((float) $sum['sparepart_total'])) ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Tabel Komisi & Operasional Trip -->
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
            <div>
                <span class="fw-semibold"><i class="bi bi-people me-1 text-primary"></i>Komisi &amp; Operasional Trip</span>
                <span class="badge bg-info-subtle text-info-emphasis border ms-2"><?= e($modeLabel) ?></span>
            </div>
            <span class="badge bg-light text-secondary border"><?= count($comms) ?> trip · <?= (int) $sum['sum_trip'] ?> trip/qty</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th rowspan="2" class="text-center align-middle" style="width:36px;">#</th>
                        <?php if ($showPtCol): ?><th rowspan="2" class="align-middle">PT</th><?php endif; ?>
                        <th colspan="2" class="text-center">Penyewa / Pemesan</th>
                        <th rowspan="2" class="align-middle">Penjemputan</th>
                        <th rowspan="2" class="align-middle">Pengantaran</th>
                        <th rowspan="2" class="align-middle">Armada / Resi</th>
                        <th colspan="<?= $maxTerms ?>" class="text-center">Pembayaran</th>
                        <th rowspan="2" class="text-end align-middle">Total<br>Bayar</th>
                        <th rowspan="2" class="text-end align-middle">Harga<br>Total</th>
                        <?php if ($isBus): ?>
                            <th colspan="<?= 3 + ($hasGuide ? 1 : 0) ?>" class="text-center">Komisi</th>
                            <th rowspan="2" class="text-end align-middle">BBM</th>
                        <?php else: ?>
                            <th colspan="<?= 2 + ($hasGuide ? 1 : 0) ?>" class="text-center">Pembagian Komisi</th>
                        <?php endif; ?>
                        <th rowspan="2" class="text-center align-middle">Jam</th>
                        <th rowspan="2" class="text-nowrap align-middle">Tgl Trip</th>
                        <th rowspan="2" class="text-center align-middle">Trip</th>
                        <th rowspan="2" class="text-end align-middle">Jumlah</th>
                    </tr>
                    <tr>
                        <th>Nama</th>
                        <th>No. HP</th>
                        <?php for ($ti = 1; $ti <= $maxTerms; $ti++): ?>
                            <th class="text-end"><?= $roman($ti) ?></th>
                        <?php endfor; ?>
                        <?php if ($isBus): ?>
                            <th>Sopir</th>
                            <th>Kernet</th>
                            <th>Ceklist <span class="fw-normal text-muted small">(Montir+Agen)</span></th>
                            <?php if ($hasGuide): ?><th>Guide / Lain</th><?php endif; ?>
                        <?php else: ?>
                            <th>Agen</th>
                            <th>Sopir</th>
                            <?php if ($hasGuide): ?><th>Guide / Lain</th><?php endif; ?>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$comms): ?>
                    <?php $colSpan = ($showPtCol ? 13 : 12) + $maxTerms + ($isBus ? 4 : 2) + ($hasGuide ? 1 : 0); ?>
                    <tr><td colspan="<?= $colSpan ?>" class="text-center text-muted py-4">Tidak ada komisi / uang jalan trip untuk kriteria ini.</td></tr>
                <?php endif; ?>
                <?php foreach ($comms as $idx => $c): ?>
                    <tr class="<?= !empty($c['is_unpaid_warning']) ? 'dc-row-warn' : '' ?>">
                        <td class="text-center"><?= $idx + 1 ?></td>
                        <?php if ($showPtCol): ?><td><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= e($c['company_code']) ?></span></td><?php endif; ?>
                        <td>
                            <div class="fw-semibold"><?= e($c['passenger_name']) ?></div>
                            <?php if (!empty($c['is_unpaid_warning'])): ?>
                                <span class="badge bg-warning text-dark" style="font-size:0.65rem;" title="Booking belum lunas saat komisi keluar"><i class="bi bi-exclamation-triangle me-1"></i>Belum Lunas</span>
                            <?php else: ?>
                                <span class="badge bg-success-subtle text-success-emphasis" style="font-size:0.65rem;">Lunas</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap small"><?= e($c['passenger_phone'] ?: '-') ?></td>
                        <td class="small"><?= e($c['pickup_label']) ?></td>
                        <td class="small"><?= e($c['delivery_label']) ?></td>
                        <td class="text-nowrap small">
                            <div class="fw-semibold"><?= e($c['vehicle_number']) ?></div>
                            <a href="<?= e(APP_URL . '/' . $c['detail_url']) ?>" class="text-decoration-none text-muted" target="_blank">#<?= e($c['document_number']) ?></a>
                        </td>
                        <?php for ($ti = 0; $ti < $maxTerms; $ti++):
                            $tm = $c['termins'][$ti] ?? null;
                        ?>
                            <td class="text-end dc-term-cell text-nowrap">
                                <?php if ($tm): ?>
                                    <span class="<?= !empty($tm['is_today']) ? 'dc-term-today' : '' ?>">
                                        <span class="d-block" style="font-size:0.70rem;"><?= e(daily_format_short_date($tm['date'])) ?></span>
                                        <span><?= e(number_format((float) $tm['amount'], 0, ',', '.')) ?></span>
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endfor; ?>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $c['total_paid'], 0, ',', '.')) ?></td>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $c['total_price'], 0, ',', '.')) ?></td>
                        <?php if ($isBus): ?>
                            <td class="small"><?= $renderCrewCell($c['sopir_items'], (float) $c['sopir_total']) ?></td>
                            <td class="small"><?= $renderCrewCell($c['kernet_items'], (float) $c['kernet_total']) ?></td>
                            <td class="small" title="<?= e(implode(', ', array_map(static fn ($x) => $x['role'] . ' ' . $x['name'] . ' ' . number_format($x['amount'], 0, ',', '.'), $c['ceklist_items']))) ?>">
                                <?= (float) $c['ceklist_total'] > 0 ? '<span class="fw-semibold">' . e(number_format((float) $c['ceklist_total'], 0, ',', '.')) . '</span>' : '<span class="text-muted">—</span>' ?>
                                <?php if ($c['ceklist_items']): ?>
                                    <div class="text-muted" style="font-size:0.68rem;">
                                        <?= e(implode(' · ', array_map(static fn ($x) => $x['name'] . ' ' . number_format((float) $x['amount'] / 1000, 0, ',', '.') . 'rb', $c['ceklist_items']))) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <?php if ($hasGuide): ?>
                                <td class="small"><?= $renderCrewCell(array_merge($c['guide_items'], $c['other_crew_items']), (float) $c['guide_total'] + (float) $c['other_crew_total']) ?></td>
                            <?php endif; ?>
                            <td class="text-end text-nowrap"><?= (float) $c['bbm'] > 0 ? e(number_format((float) $c['bbm'], 0, ',', '.')) : '0' ?></td>
                        <?php else: ?>
                            <td class="small"><?= $renderCrewCell($c['agen_items'], (float) $c['agen_total']) ?></td>
                            <td class="small"><?= $renderCrewCell($c['sopir_items'], (float) $c['sopir_total']) ?></td>
                            <?php if ($hasGuide): ?>
                                <td class="small"><?= $renderCrewCell(array_merge($c['guide_items'], $c['other_crew_items']), (float) $c['guide_total'] + (float) $c['other_crew_total']) ?></td>
                            <?php endif; ?>
                        <?php endif; ?>
                        <td class="text-center text-nowrap small"><?= e($c['time'] ?: '-') ?></td>
                        <td class="text-nowrap small"><?= e(daily_format_trip_date($c['start_date'], $c['end_date'])) ?></td>
                        <td class="text-center"><?= (int) $c['trip'] ?></td>
                        <td class="text-end fw-bold text-nowrap text-danger"><?= e(number_format((float) $c['row_total'], 0, ',', '.')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($comms): ?>
                <tfoot class="table-light fw-bold">
                    <tr>
                        <td colspan="<?= $showPtCol ? 7 : 6 ?>" class="text-end">Total :</td>
                        <?php for ($ti = 0; $ti < $maxTerms; $ti++): ?>
                            <td class="text-end text-nowrap"><?= e(number_format((float) ($sum['termin_sums'][$ti] ?? 0), 0, ',', '.')) ?></td>
                        <?php endfor; ?>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $sum['sum_total_paid'], 0, ',', '.')) ?></td>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $sum['sum_total_price'], 0, ',', '.')) ?></td>
                        <?php if ($isBus): ?>
                            <td class="text-end text-nowrap"><?= e(number_format((float) $sum['sopir_total'], 0, ',', '.')) ?></td>
                            <td class="text-end text-nowrap"><?= e(number_format((float) $sum['kernet_total'], 0, ',', '.')) ?></td>
                            <td class="text-end text-nowrap"><?= e(number_format((float) $sum['ceklist_total'], 0, ',', '.')) ?></td>
                            <?php if ($hasGuide): ?><td class="text-end text-nowrap"><?= e(number_format((float) $sum['guide_total'] + (float) $sum['other_crew_total'], 0, ',', '.')) ?></td><?php endif; ?>
                            <td class="text-end text-nowrap"><?= e(number_format((float) $sum['bbm_total'], 0, ',', '.')) ?></td>
                        <?php else: ?>
                            <td class="text-end text-nowrap"><?= e(number_format((float) $sum['agen_total'], 0, ',', '.')) ?></td>
                            <td class="text-end text-nowrap"><?= e(number_format((float) $sum['sopir_total'], 0, ',', '.')) ?></td>
                            <?php if ($hasGuide): ?><td class="text-end text-nowrap"><?= e(number_format((float) $sum['guide_total'] + (float) $sum['other_crew_total'], 0, ',', '.')) ?></td><?php endif; ?>
                        <?php endif; ?>
                        <td></td>
                        <td></td>
                        <td class="text-center"><?= (int) $sum['sum_trip'] ?></td>
                        <td class="text-end text-nowrap text-danger"><?= e(number_format((float) $sum['comm_total'], 0, ',', '.')) ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>

    <!-- Grid 3 Kolom: Penyesuaian Gaji | Pengeluaran Lainnya | Pengeluaran Sparepart -->
    <div class="row g-3 mb-3">
        <!-- 1. Penyesuaian Gaji -->
        <div class="col-12 col-lg-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold small">PENYESUAIAN GAJI</span>
                    <span class="badge bg-light text-secondary border"><?= count($salaries) ?> org · <?= e(rupiah((float) $sum['salary_total'])) ?></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr><th class="text-center" style="width:28px;">#</th><th>Tanggal</th><th>Karyawan</th><th class="text-end">Jumlah</th></tr>
                        </thead>
                        <tbody>
                        <?php if (!$salaries): ?>
                            <tr><td colspan="4" class="text-center text-muted py-3">Tidak ada penyesuaian gaji.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($salaries as $i => $si): ?>
                            <tr>
                                <td class="text-center"><?= $i + 1 ?></td>
                                <td class="text-nowrap"><?= e(daily_format_short_date($si['date'])) ?></td>
                                <td><?= e($si['employee_label']) ?></td>
                                <td class="text-end text-nowrap fw-semibold"><?= e(number_format((float) $si['amount'], 0, ',', '.')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <?php if ($salaries): ?>
                        <tfoot class="table-light fw-bold">
                            <tr><td colspan="3" class="text-end">Total :</td><td class="text-end text-nowrap"><?= e(number_format((float) $sum['salary_total'], 0, ',', '.')) ?></td></tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <!-- 2. Pengeluaran Lainnya -->
        <div class="col-12 col-lg-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold small">PENGELUARAN LAINNYA</span>
                    <span class="badge bg-light text-secondary border"><?= count($others) ?> item · <?= e(rupiah((float) $sum['other_total'])) ?></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr><th class="text-center" style="width:28px;">#</th><th>Tanggal</th><th>Keterangan</th><th class="text-end">Jumlah</th></tr>
                        </thead>
                        <tbody>
                        <?php if (!$others): ?>
                            <tr><td colspan="4" class="text-center text-muted py-3">Tidak ada pengeluaran lainnya.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($others as $i => $oi): ?>
                            <tr>
                                <td class="text-center"><?= $i + 1 ?></td>
                                <td class="text-nowrap"><?= e(daily_format_short_date($oi['date'])) ?></td>
                                <td>
                                    <?= e($oi['description']) ?>
                                    <?php if ($oi['plate_tag'] !== ''): ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= e($oi['plate_tag']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($oi['proof_blob_path'] !== ''): ?>
                                        <a href="<?= e(resolve_asset_url($oi['proof_blob_path'])) ?>" target="_blank" class="ms-1 text-decoration-none"><i class="bi bi-image"></i></a>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap fw-semibold"><?= e(number_format((float) $oi['amount'], 0, ',', '.')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <?php if ($others): ?>
                        <tfoot class="table-light fw-bold">
                            <tr><td colspan="3" class="text-end">Total :</td><td class="text-end text-nowrap"><?= e(number_format((float) $sum['other_total'], 0, ',', '.')) ?></td></tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <!-- 3. Pengeluaran Sparepart -->
        <div class="col-12 col-lg-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold small">PENGELUARAN SPAREPART <span class="text-muted">(PGSP)</span></span>
                    <span class="badge bg-light text-secondary border"><?= count($spares) ?> item · <?= e(rupiah((float) $sum['sparepart_total'])) ?></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr><th class="text-center" style="width:28px;">#</th><th>Tanggal</th><th>Keterangan</th><th class="text-end">Jumlah</th></tr>
                        </thead>
                        <tbody>
                        <?php if (!$spares): ?>
                            <tr><td colspan="4" class="text-center text-muted py-3">Tidak ada pengeluaran sparepart pada tanggal ini.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($spares as $i => $sp): ?>
                            <tr>
                                <td class="text-center"><?= $i + 1 ?></td>
                                <td class="text-nowrap"><?= e(daily_format_short_date($sp['date'])) ?></td>
                                <td>
                                    <?= e($sp['description']) ?>
                                    <?php if ($sp['plate_tag'] !== ''): ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= e($sp['plate_tag']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($sp['proof_blob_path'] !== ''): ?>
                                        <a href="<?= e(resolve_asset_url($sp['proof_blob_path'])) ?>" target="_blank" class="ms-1 text-decoration-none"><i class="bi bi-image"></i></a>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap fw-semibold"><?= e(number_format((float) $sp['amount'], 0, ',', '.')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <?php if ($spares): ?>
                        <tfoot class="table-light fw-bold">
                            <tr><td colspan="3" class="text-end">Total :</td><td class="text-end text-nowrap"><?= e(number_format((float) $sum['sparepart_total'], 0, ',', '.')) ?></td></tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Kotak Jumlah Pengeluaran & Surplus/Defisit Harian -->
    <div class="row g-3 justify-content-end">
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold small"><i class="bi bi-arrow-left-right me-1"></i>Surplus / Defisit Harian (Pemasukan vs Pengeluaran)</span>
                    <a href="<?= e($incPageUrl) ?>" class="btn btn-xs btn-outline-success py-0 px-2 small">Buka Pemasukan →</a>
                </div>
                <div class="card-body py-2 px-3 small">
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span class="text-muted">Pemasukan Kas Tanggal <?= e(tanggal_indo($f['date'])) ?></span>
                        <span class="fw-semibold text-success"><?= e(rupiah((float) $sum['day_in_total'])) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span class="text-muted">Total Pengeluaran</span>
                        <span class="fw-semibold text-danger"><?= e(rupiah((float) $sum['grand_total'])) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-1 border-bottom fw-bold">
                        <span>Selisih Bersih Hari Ini</span>
                        <span class="<?= (float) $sum['net_day'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah((float) $sum['net_day'])) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-1 text-muted">
                        <span>Rincian Kanal Pengeluaran (Estimasi Tunai vs Non-Tunai)</span>
                        <span>Tunai <?= e(rupiah((float) $sum['by_channel']['tunai'])) ?> · Transfer <?= e(rupiah((float) $sum['by_channel']['transfer'])) ?><?= (float) $sum['by_channel']['qris'] > 0 ? (' · QRIS ' . e(rupiah((float) $sum['by_channel']['qris']))) : '' ?></span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent fw-semibold py-2"><i class="bi bi-calculator me-1 text-danger"></i>JUMLAH PENGELUARAN</div>
                <table class="table table-sm table-bordered mb-0">
                    <tbody>
                        <tr><td>Komisi &amp; BBM Trip</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['comm_total'], 0, ',', '.')) ?></td></tr>
                        <tr><td>Penyesuaian Gaji</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['salary_total'], 0, ',', '.')) ?></td></tr>
                        <tr><td>Pengeluaran Lainnya</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['other_total'], 0, ',', '.')) ?></td></tr>
                        <tr><td>Pengeluaran Sparepart</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['sparepart_total'], 0, ',', '.')) ?></td></tr>
                        <tr class="table-light"><th class="text-end">Total :</th><th class="text-end text-nowrap"><?= e(number_format((float) $sum['subtotal'], 0, ',', '.')) ?></th></tr>
                        <tr><td>Komisi Trip Dibayar Kemarin / Sebelumnya :</td><td class="text-end fw-semibold text-nowrap text-muted"><?= e(number_format((float) $sum['paid_earlier'], 0, ',', '.')) ?></td></tr>
                        <tr class="table-danger"><th class="text-end fs-6">Total Pengeluaran :</th><th class="text-end fs-6 text-nowrap text-danger"><?= e(rupiah((float) $sum['grand_total'])) ?></th></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
