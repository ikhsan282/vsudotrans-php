<?php
/**
 * Laporan Trip/Booking: filter periode + jenis, kartu ringkasan,
 * 4 tabel dimensi (periode, wilayah, kendaraan, driver) dengan total di <tfoot>.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_query.php';

$f = report_ui_filter($_GET);
$data = report_all($f, 300);
$header_actions = report_header_actions('pages/reports/bookings_export.php', $f);

$details = $data['details'] ?? [];
$dtTot   = report_totals($details);

// Definisi kolom tiap tabel rekap: [label, key, tipe]
$dims = [
    ['title' => 'Per Kategori Layanan',       'rows' => $data['category'], 'cols' => [
        ['Kategori Layanan', 'category_label', 's'], ['Layanan', 'service_label', 'b']]],
    ['title' => 'Per Periode',                'rows' => $data['period'],   'cols' => [
        ['Tanggal', 'period', 's']]],
    ['title' => 'Per Wilayah / Paket Wisata', 'rows' => $data['route'],    'cols' => [
        ['Wilayah / Paket', 'route_label', 's']]],
    ['title' => 'Per Kendaraan',              'rows' => $data['vehicle'],  'cols' => [
        ['No. Kendaraan', 'vehicle_number', 's'], ['Warna', 'vehicle_color', 's']]],
    ['title' => 'Per Driver / Guide',         'rows' => $data['driver'],   'cols' => [
        ['Driver / Guide', 'driver_name', 's']]],
];

$isFiltered = (
    $f['from'] !== date('Y-m-01')
    || $f['to'] !== date('Y-m-t')
    || !empty($f['booking_types'])
    || !empty($f['category_ids'])
    || !empty($f['statuses'])
    || ($f['status'] ?? 'active') !== 'active'
    || !empty($f['pay_statuses'])
    || (is_super_admin() && !empty($f['filter_company_id']))
);

$active = 'reports';
$title  = 'Laporan Booking';
require __DIR__ . '/../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Laporan Booking',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => null, 'Booking' => null],
        [['text' => tanggal_indo($f['from']) . ' – ' . tanggal_indo($f['to']), 'class' => 'bg-light text-secondary border']],
        $header_actions
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form class="row g-2 align-items-end erp-filter-bar erp-filter-bar-multi" method="get">
                <?= report_company_filter_col($f) ?>
                <div class="col-6 col-sm-4 col-lg-2">
                    <label class="form-label small mb-1">Dari Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="from" value="<?= e($f['from']) ?>">
                </div>
                <div class="col-6 col-sm-4 col-lg-2">
                    <label class="form-label small mb-1">Sampai Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="to" value="<?= e($f['to']) ?>">
                </div>
                <div class="col-12 col-sm-6 col-lg-3 erp-filter-item">
                    <label class="form-label small mb-1">Jenis Booking</label>
                    <select class="form-select form-select-sm ts-select" name="booking_type[]" multiple data-ts-checkbox="1" data-ts-preserve-order="1" placeholder="Semua Layanan">
                        <?php foreach (['travel' => 'Travel', 'rental' => 'Rental', 'tour' => 'Paket Wisata'] as $k => $lbl): ?>
                            <option value="<?= e($k) ?>"<?= in_array($k, $f['booking_types'] ?? [], true) ? ' selected' : '' ?>><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?= report_category_filter_col($f, true) ?>
                <div class="col-12 col-sm-6 col-lg-3 erp-filter-item">
                    <label class="form-label small mb-1">Status Booking</label>
                    <select class="form-select form-select-sm ts-select" name="status[]" multiple data-ts-checkbox="1" data-ts-preserve-order="1" placeholder="Aktif (Tanpa Batal)">
                        <?php
                        $stOpts = [
                            'draft'     => 'Draf',
                            'scheduled' => 'Terjadwal',
                            'on_trip'   => 'Sedang Jalan',
                            'done'      => 'Selesai',
                            'cancelled' => 'Dibatalkan',
                        ];
                        foreach ($stOpts as $sk => $slbl): ?>
                            <option value="<?= e($sk) ?>"<?= in_array($sk, $f['statuses'] ?? [], true) ? ' selected' : '' ?>><?= e($slbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-3 erp-filter-item">
                    <label class="form-label small mb-1">Status Bayar</label>
                    <select class="form-select form-select-sm ts-select" name="pay_status[]" multiple data-ts-checkbox="1" data-ts-preserve-order="1" placeholder="Semua Bayar">
                        <?php foreach (['paid' => 'Lunas', 'partial' => 'Sebagian (DP)', 'unpaid' => 'Belum Bayar'] as $pk => $plbl): ?>
                            <option value="<?= e($pk) ?>"<?= in_array($pk, $f['pay_statuses'] ?? [], true) ? ' selected' : '' ?>><?= e($plbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?= ui_filter_actions(APP_URL . '/pages/reports/bookings.php', $isFiltered) ?>
            </form>
            <?= report_preset_pills_html('pages/reports/bookings.php', $f) ?>
        </div>
    </div>

    <?php
    $s       = $data['summary'];
    $totBk   = (int) ($s['total_bookings'] ?? 0);
    $totVal  = (float) ($s['total_price'] ?? 0);
    $totPay  = (float) ($s['total_payment'] ?? 0);
    $totRec  = (float) ($s['total_receivable'] ?? 0);
    $payPct  = $totVal > 0 ? round(($totPay * 100) / $totVal, 1) : 0.0;
    $subBk   = 'Travel ' . (int) ($s['travel_count'] ?? 0)
        . ' · Rental ' . (int) ($s['rental_count'] ?? 0)
        . ' · Wisata ' . (int) ($s['tour_count'] ?? 0);
    $cards = [
        ['Total Booking', number_format($totBk, 0, ',', '.'), $subBk, 'primary', 'receipt'],
        ['Total Nilai', rupiah($totVal), (($f['status'] ?? 'active') === 'active' && empty($f['statuses'])) ? 'Tidak termasuk Dibatalkan' : 'Sesuai filter status', 'success', 'cash-stack'],
        ['Terbayar', rupiah($totPay), number_format($payPct, 1, ',', '.') . '% dari total nilai', 'info', 'check2-circle'],
        ['Sisa Piutang', rupiah($totRec), $totRec > 0 ? 'Tagihan menunggu pelunasan' : 'Semua terbayar lunas', 'warning', 'hourglass-split'],
    ];
    ?>
    <div class="row g-3 mb-3">
        <?php foreach ($cards as [$lbl, $val, $subLbl, $clr, $icon]): ?>
            <div class="col-6 col-lg-3">
                <div class="card shadow-sm border-0 h-100">
                    <div class="card-body d-flex justify-content-between align-items-center gap-2">
                        <div class="min-w-0">
                            <div class="text-muted small"><?= e($lbl) ?></div>
                            <div class="fs-5 fw-bold text-<?= e($clr) ?> text-truncate"><?= e($val) ?></div>
                            <div class="text-muted" style="font-size:.75rem;"><?= e($subLbl) ?></div>
                        </div>
                        <i class="bi bi-<?= e($icon) ?> fs-3 text-<?= e($clr) ?> opacity-50 flex-shrink-0"></i>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card shadow-sm border-0 mb-3" id="detail-booking">
        <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span class="fw-semibold"><i class="bi bi-list-ul me-1 text-primary"></i>Detail Booking (Per Resi)</span>
            <span class="small text-muted">
                Menampilkan <?= count($details) ?> dari <?= $totBk ?> booking
                <?php if ($totBk > count($details)): ?> · (300 terbaru; Export Excel/CSV/PDF memuat semua)<?php endif; ?>
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light"><tr>
                    <th>Tanggal</th>
                    <th>No. Resi</th>
                    <th>Layanan</th>
                    <th>Pemesan</th>
                    <th>Wilayah / Paket</th>
                    <th>Armada &amp; Kru</th>
                    <th>Status</th>
                    <th>Bayar</th>
                    <th class="text-end">Nilai</th>
                    <th class="text-end">Terbayar</th>
                    <th class="text-end">Sisa</th>
                </tr></thead>
                <tbody>
                <?php
                $payBadgeMap = [
                    'paid'      => ['bg-success-subtle text-success border-success-subtle', 'Lunas'],
                    'partial'   => ['bg-warning-subtle text-warning-emphasis border-warning-subtle', 'Sebagian'],
                    'unpaid'    => ['bg-danger-subtle text-danger border-danger-subtle', 'Belum Bayar'],
                    'cancelled' => ['bg-secondary-subtle text-secondary border-secondary-subtle', 'Dibatalkan'],
                ];
                $srvBadgeMap = [
                    'rental' => 'bg-success-subtle text-success border border-success-subtle',
                    'tour'   => 'bg-info-subtle text-info-emphasis border border-info-subtle',
                    'travel' => 'bg-primary-subtle text-primary border border-primary-subtle',
                ];
                foreach ($details as $r):
                    $pb = $payBadgeMap[$r['pay_status'] ?? 'unpaid'] ?? $payBadgeMap['unpaid'];
                    $sb = $srvBadgeMap[$r['booking_type'] ?? 'travel'] ?? $srvBadgeMap['travel'];
                    $armadaKru = trim(($r['vehicle_number'] !== '-' ? $r['vehicle_number'] : '') . ($r['driver_name'] !== '-' ? (($r['vehicle_number'] !== '-' ? ' · ' : '') . $r['driver_name']) : ''));
                ?>
                    <tr>
                        <td class="text-nowrap">
                            <?= e(tanggal_indo((string) $r['date'])) ?>
                            <?php if (!empty($r['time']) && substr((string) $r['time'], 0, 5) !== '00:00'): ?>
                                <div class="text-muted" style="font-size:.75rem;"><?= e(substr((string) $r['time'], 0, 5)) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <a href="<?= e((string) $r['detail_url']) ?>" class="fw-semibold text-decoration-none"><?= e((string) $r['document_number']) ?></a>
                        </td>
                        <td>
                            <span class="badge <?= e($sb) ?>"><?= e((string) $r['service_label']) ?></span>
                            <div class="small text-muted"><?= e((string) $r['category_label']) ?></div>
                        </td>
                        <td>
                            <div class="fw-medium"><?= e((string) $r['passenger_name']) ?></div>
                            <?php if (!empty($r['passenger_phone'])): ?>
                                <div class="text-muted" style="font-size:.75rem;"><?= e((string) $r['passenger_phone']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= e((string) $r['route_label']) ?></td>
                        <td class="small"><?= e($armadaKru !== '' ? $armadaKru : '-') ?></td>
                        <td class="text-nowrap"><?= status_badge((string) $r['status']) ?></td>
                        <td class="text-nowrap"><span class="badge border <?= e($pb[0]) ?>"><?= e($pb[1]) ?></span></td>
                        <td class="text-end text-nowrap"><?= e(rupiah((float) $r['total_price'])) ?></td>
                        <td class="text-end text-nowrap text-success"><?= e(rupiah((float) $r['total_payment'])) ?></td>
                        <td class="text-end text-nowrap fw-semibold <?= (float) $r['outstanding'] > 0.01 ? 'text-danger' : 'text-muted' ?>"><?= e(rupiah((float) $r['outstanding'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$details): ?>
                    <tr><td colspan="11" class="text-center text-muted py-4">Tidak ada booking yang cocok dengan filter pada periode ini.</td></tr>
                <?php endif; ?>
                </tbody>
                <?php if ($details): ?>
                <tfoot class="table-light fw-semibold">
                    <tr>
                        <td colspan="8">Total <?= $totBk > count($details) ? '(300 baris tampil)' : '(' . count($details) . ' booking)' ?></td>
                        <td class="text-end text-nowrap"><?= e(rupiah($dtTot['total_price'])) ?></td>
                        <td class="text-end text-nowrap text-success"><?= e(rupiah($dtTot['total_payment'])) ?></td>
                        <td class="text-end text-nowrap text-danger"><?= e(rupiah($dtTot['total_receivable'])) ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>

    <?php foreach ($dims as $d): $t = report_totals($d['rows']); ?>
        <div class="card shadow-sm border-0 mb-3">
            <div class="card-header bg-white fw-semibold"><?= e($d['title']) ?></div>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 align-middle">
                    <thead class="table-light"><tr>
                        <?php foreach ($d['cols'] as [$lbl, , ]): ?><th><?= e($lbl) ?></th><?php endforeach; ?>
                        <th class="text-end">Booking</th>
                        <th class="text-end">Nilai</th>
                        <th class="text-end">Terbayar</th>
                        <th class="text-end">Sisa</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($d['rows'] as $r): ?>
                        <tr>
                            <?php foreach ($d['cols'] as [, $key, $colType]): ?>
                                <td>
                                    <?php if ($colType === 'b'):
                                        $sbRow = $srvBadgeMap[$r['booking_type'] ?? 'travel'] ?? $srvBadgeMap['travel'];
                                    ?>
                                        <span class="badge <?= e($sbRow) ?>"><?= e((string) $r[$key]) ?></span>
                                    <?php else: ?>
                                        <?= e((string) $r[$key]) ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <td class="text-end"><?= (int) $r['total_bookings'] ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah((float) $r['total_price'])) ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah((float) $r['total_payment'])) ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah((float) $r['total_receivable'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$d['rows']): ?>
                        <tr><td colspan="<?= count($d['cols']) + 4 ?>" class="text-center text-muted py-3">
                            Tidak ada data pada periode ini.</td></tr>
                    <?php endif; ?>
                    </tbody>
                    <tfoot class="table-light fw-semibold">
                        <tr>
                            <td colspan="<?= count($d['cols']) ?>">Total</td>
                            <td class="text-end"><?= (int) $t['total_bookings'] ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah($t['total_price'])) ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah($t['total_payment'])) ?></td>
                            <td class="text-end text-nowrap"><?= e(rupiah($t['total_receivable'])) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    <?php endforeach; ?>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
