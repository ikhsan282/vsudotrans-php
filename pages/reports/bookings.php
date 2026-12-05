<?php
/**
 * Laporan Trip/Booking: filter multi-select + pencarian + armada/driver, kartu ringkasan KPI,
 * 4 tab analisis (Detail paginated, Kategori & Wilayah, Periode & Tren Chart.js, Armada & Driver).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_query.php';

$f              = report_ui_filter($_GET);
$page           = max(1, (int) ($_GET['page'] ?? 1));
$perPage        = (int) ($_GET['per_page'] ?? 50);
if (!in_array($perPage, [25, 50, 100, 250], true)) {
    $perPage = 50;
}
$activeTab = (string) ($_GET['tab'] ?? 'detail');
if (!in_array($activeTab, ['detail', 'category', 'period', 'fleet'], true)) {
    $activeTab = 'detail';
}

$data           = report_all($f, null);
$allDetails     = $data['details'] ?? [];
$allCount       = (int) ($data['total_details'] ?? count($allDetails));
$pg             = paginate($allCount, $page, $perPage);
$details        = array_slice($allDetails, $pg['offset'], $pg['per_page']);
$pageTot        = report_totals($details);
$header_actions = report_header_actions('pages/reports/bookings_export.php', $f);

$vehicleOpts = report_vehicle_options($f);
$driverOpts  = report_driver_options($f);
$multiComp   = is_super_admin() && empty($f['filter_company_id']);

$isFiltered = (
    $f['from'] !== date('Y-m-01')
    || $f['to'] !== date('Y-m-t')
    || !empty($f['booking_types'])
    || !empty($f['category_ids'])
    || !empty($f['statuses'])
    || ($f['status'] ?? 'active') !== 'active'
    || !empty($f['pay_statuses'])
    || $f['q'] !== ''
    || !empty($f['vehicle_id'])
    || !empty($f['driver_id'])
    || (is_super_admin() && !empty($f['filter_company_id']))
);

// Shortcut URL 1-klik: Sertakan Batal <-> Aktif Saja (pertahankan filter lain)
$includeCancelled = ($f['status'] ?? 'active') === 'all' || in_array('cancelled', $f['statuses'] ?? [], true);
$toggleStF = $f;
if ($includeCancelled) {
    $toggleStF['status']   = 'active';
    $toggleStF['statuses'] = [];
} else {
    $toggleStF['status']   = 'all';
    $toggleStF['statuses'] = ['draft', 'scheduled', 'on_trip', 'done', 'cancelled'];
}
$toggleStUrl = APP_URL . '/pages/reports/bookings.php?' . http_build_query(
    report_query_params($toggleStF, ['from' => $f['from'], 'to' => $f['to'], 'tab' => $activeTab])
);

$pgParams = report_query_params($f, ['from' => $f['from'], 'to' => $f['to'], 'tab' => $activeTab]);
$pgQuery  = http_build_query($pgParams);

$srvBadgeMap = [
    'rental' => 'bg-success-subtle text-success border border-success-subtle',
    'tour'   => 'bg-info-subtle text-info-emphasis border border-info-subtle',
    'travel' => 'bg-primary-subtle text-primary border border-primary-subtle',
];
$payBadgeMap = [
    'paid'      => ['bg-success-subtle text-success border-success-subtle', 'Lunas'],
    'partial'   => ['bg-warning-subtle text-warning-emphasis border-warning-subtle', 'Sebagian'],
    'unpaid'    => ['bg-danger-subtle text-danger border-danger-subtle', 'Belum Bayar'],
    'cancelled' => ['bg-secondary-subtle text-secondary border-secondary-subtle', 'Dibatalkan'],
];

$renderDimCard = static function (array $d, array $srvBadgeMap): void {
    $t = report_totals($d['rows']); ?>
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
            <span><?= e($d['title']) ?></span>
            <span class="badge bg-light text-secondary border"><?= count($d['rows']) ?> baris</span>
        </div>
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
                                <?php elseif ($colType === 'd'): ?>
                                    <?= e(tanggal_indo((string) $r[$key])) ?>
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
    <?php
};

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
            <form class="row g-2 align-items-end erp-filter-bar erp-filter-bar-multi" method="get" id="bkFilterForm">
                <input type="hidden" name="tab" id="bkActiveTabInput" value="<?= e($activeTab) ?>">
                <input type="hidden" name="page" value="1">
                <?php if ($perPage !== 50): ?>
                    <input type="hidden" name="per_page" value="<?= $perPage ?>">
                <?php endif; ?>
                <?= report_company_filter_col($f) ?>
                <div class="col-6 col-sm-4 col-lg-2">
                    <label class="form-label small mb-1">Dari Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="from" value="<?= e($f['from']) ?>">
                </div>
                <div class="col-6 col-sm-4 col-lg-2">
                    <label class="form-label small mb-1">Sampai Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="to" value="<?= e($f['to']) ?>">
                </div>
                <div class="col-12 col-sm-6 col-lg-3 erp-filter-q">
                    <label class="form-label small mb-1">Cari Cepat</label>
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= e($f['q']) ?>" placeholder="No. resi / pemesan / HP / plat...">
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
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small mb-0">Status Booking</label>
                        <a href="<?= e($toggleStUrl) ?>" class="small text-decoration-none" title="Toggle tampilkan atau sembunyikan booking yang dibatalkan">
                            <?= $includeCancelled ? 'Aktif saja' : '+ Sertakan Batal' ?>
                        </a>
                    </div>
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
                <div class="col-12 col-sm-6 col-lg-2 erp-filter-item">
                    <label class="form-label small mb-1">Armada</label>
                    <select class="form-select form-select-sm ts-select" name="vehicle_id" data-ts-preserve-order="1" placeholder="Semua Armada">
                        <option value="0">Semua Armada</option>
                        <?php foreach ($vehicleOpts as $vo):
                            $vid = (int) $vo['id'];
                            $vlbl = trim(($vo['vehicle_number'] ?? '') . (!empty($vo['vehicle_color']) && $vo['vehicle_color'] !== '-' ? ' (' . $vo['vehicle_color'] . ')' : ''));
                            if ($multiComp && !empty($vo['comp_code'])) {
                                $vlbl = '[' . $vo['comp_code'] . '] ' . $vlbl;
                            }
                        ?>
                            <option value="<?= $vid ?>"<?= (int) ($f['vehicle_id'] ?? 0) === $vid ? ' selected' : '' ?>><?= e($vlbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-2 erp-filter-item">
                    <label class="form-label small mb-1">Driver</label>
                    <select class="form-select form-select-sm ts-select" name="driver_id" data-ts-preserve-order="1" placeholder="Semua Driver">
                        <option value="0">Semua Driver</option>
                        <?php foreach ($driverOpts as $do):
                            $did = (int) $do['id'];
                            $dlbl = (string) ($do['name'] ?? '');
                            if ($multiComp && !empty($do['comp_code'])) {
                                $dlbl = '[' . $do['comp_code'] . '] ' . $dlbl;
                            }
                        ?>
                            <option value="<?= $did ?>"<?= (int) ($f['driver_id'] ?? 0) === $did ? ' selected' : '' ?>><?= e($dlbl) ?></option>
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
    $cxlCnt  = (int) ($s['cancelled_count'] ?? 0);
    $totVal  = (float) ($s['total_price'] ?? 0);
    $totPay  = (float) ($s['total_payment'] ?? 0);
    $totRec  = (float) ($s['total_receivable'] ?? 0);
    $payPct  = $totVal > 0 ? round(($totPay * 100) / $totVal, 1) : 0.0;
    $avgVal  = $totBk > 0 ? ($totVal / $totBk) : 0.0;
    $subBk   = 'Travel ' . (int) ($s['travel_count'] ?? 0)
        . ' · Rental ' . (int) ($s['rental_count'] ?? 0)
        . ' · Wisata ' . (int) ($s['tour_count'] ?? 0)
        . ($cxlCnt > 0 ? ' · ' . $cxlCnt . ' Batal' : '');
    $cards = [
        ['Total Booking', number_format($totBk, 0, ',', '.'), $subBk, 'primary', 'receipt'],
        ['Total Nilai', rupiah($totVal), 'Rata-rata ' . rupiah($avgVal) . '/booking', 'success', 'cash-stack'],
        ['Terbayar', rupiah($totPay), number_format($payPct, 1, ',', '.') . '% dari total nilai', 'info', 'check2-circle'],
        ['Sisa Piutang', rupiah($totRec), $cxlCnt > 0 ? 'Batal dikecualikan dari piutang' : ($totRec > 0 ? 'Tagihan menunggu pelunasan' : 'Semua terbayar lunas'), 'warning', 'hourglass-split'],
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
                            <div class="text-muted text-truncate" style="font-size:.75rem;"><?= e($subLbl) ?></div>
                        </div>
                        <i class="bi bi-<?= e($icon) ?> fs-3 text-<?= e($clr) ?> opacity-50 flex-shrink-0"></i>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <ul class="nav nav-tabs mb-3" id="bkReportTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'detail' ? ' active' : '' ?>" id="bk-tab-detail-btn" data-bs-toggle="tab" data-bs-target="#bk-tab-detail" data-bk-tab="detail" type="button" role="tab">
                <i class="bi bi-list-ul me-1"></i>Detail Booking
                <span class="badge bg-primary-subtle text-primary border ms-1"><?= number_format($allCount, 0, ',', '.') ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'category' ? ' active' : '' ?>" id="bk-tab-category-btn" data-bs-toggle="tab" data-bs-target="#bk-tab-category" data-bk-tab="category" type="button" role="tab">
                <i class="bi bi-tags me-1"></i>Kategori &amp; Wilayah
                <span class="badge bg-light text-secondary border ms-1"><?= count($data['category']) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'period' ? ' active' : '' ?>" id="bk-tab-period-btn" data-bs-toggle="tab" data-bs-target="#bk-tab-period" data-bk-tab="period" type="button" role="tab">
                <i class="bi bi-graph-up me-1"></i>Periode &amp; Tren
                <span class="badge bg-light text-secondary border ms-1"><?= count($data['period']) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'fleet' ? ' active' : '' ?>" id="bk-tab-fleet-btn" data-bs-toggle="tab" data-bs-target="#bk-tab-fleet" data-bk-tab="fleet" type="button" role="tab">
                <i class="bi bi-truck me-1"></i>Armada &amp; Driver
                <span class="badge bg-light text-secondary border ms-1"><?= count($data['vehicle']) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="bkReportTabContent">
        <div class="tab-pane fade<?= $activeTab === 'detail' ? ' show active' : '' ?>" id="bk-tab-detail" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3" id="detail-booking">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-list-ul me-1 text-primary"></i>Detail Booking (Per Resi)</span>
                    <span class="small text-muted">
                        Menampilkan <?= $pg['from'] ?>–<?= $pg['to'] ?> dari <?= number_format($allCount, 0, ',', '.') ?> booking
                    </span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Tanggal / Durasi</th>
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
                        <?php foreach ($details as $r):
                            $pb        = $payBadgeMap[$r['pay_status'] ?? 'unpaid'] ?? $payBadgeMap['unpaid'];
                            $sb        = $srvBadgeMap[$r['booking_type'] ?? 'travel'] ?? $srvBadgeMap['travel'];
                            $armadaKru = trim(($r['vehicle_number'] !== '-' ? $r['vehicle_number'] : '') . ($r['driver_name'] !== '-' ? (($r['vehicle_number'] !== '-' ? ' · ' : '') . $r['driver_name']) : ''));
                            $isCxlRow  = ($r['status'] ?? 'draft') === 'cancelled';
                        ?>
                            <tr<?= $isCxlRow ? ' class="table-secondary bg-opacity-25"' : '' ?>>
                                <td class="text-nowrap">
                                    <?= e(tanggal_indo((string) $r['date'])) ?>
                                    <?php if (($r['booking_type'] ?? '') === 'rental' && !empty($r['end_date'])): ?>
                                        <div class="text-muted" style="font-size:.75rem;">
                                            s/d <?= e(tanggal_indo((string) $r['end_date'])) ?>
                                            <?php if (!empty($r['rental_days'])): ?>
                                                <span class="badge bg-light text-secondary border ms-1"><?= (int) $r['rental_days'] ?> hr</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif (!empty($r['time']) && substr((string) $r['time'], 0, 5) !== '00:00'): ?>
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
                                <td class="text-end text-nowrap fw-semibold <?= !$isCxlRow && (float) $r['outstanding'] > 0.01 ? 'text-danger' : 'text-muted' ?>">
                                    <?= e(rupiah($isCxlRow ? 0.0 : (float) $r['outstanding'])) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$details): ?>
                            <tr><td colspan="11" class="text-center text-muted py-4">Tidak ada booking yang cocok dengan filter pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($details): ?>
                        <tfoot class="table-light fw-semibold">
                            <?php if ($pg['total_pages'] > 1): ?>
                            <tr class="text-muted small">
                                <td colspan="8">Subtotal Halaman Ini (<?= count($details) ?> booking)</td>
                                <td class="text-end text-nowrap"><?= e(rupiah($pageTot['total_price'])) ?></td>
                                <td class="text-end text-nowrap text-success"><?= e(rupiah($pageTot['total_payment'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($pageTot['total_receivable'])) ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="8">Total Semua Data Terfilter (<?= number_format($totBk, 0, ',', '.') ?> booking)</td>
                                <td class="text-end text-nowrap"><?= e(rupiah($totVal)) ?></td>
                                <td class="text-end text-nowrap text-success"><?= e(rupiah($totPay)) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($totRec)) ?></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
                <?php if ($allCount > 0): ?>
                <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                    <span class="small text-muted">Halaman <?= (int) $pg['current'] ?> dari <?= (int) $pg['total_pages'] ?> (<?= number_format($allCount, 0, ',', '.') ?> booking)</span>
                    <?= pagination_html($pg, $pgQuery, ['per_page_options' => [25, 50, 100, 250]]) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'category' ? ' show active' : '' ?>" id="bk-tab-category" role="tabpanel">
            <?php
            $renderDimCard(['title' => 'Per Kategori Layanan', 'rows' => $data['category'], 'cols' => [
                ['Kategori Layanan', 'category_label', 's'], ['Layanan', 'service_label', 'b'],
            ]], $srvBadgeMap);
            $renderDimCard(['title' => 'Per Wilayah / Paket Wisata', 'rows' => $data['route'], 'cols' => [
                ['Wilayah / Paket', 'route_label', 's'],
            ]], $srvBadgeMap);
            ?>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'period' ? ' show active' : '' ?>" id="bk-tab-period" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-graph-up me-1 text-primary"></i>Tren Nilai &amp; Jumlah Booking Harian</span>
                    <span class="small text-muted"><?= count($data['period']) ?> hari aktif</span>
                </div>
                <div class="card-body">
                    <?php if ($data['period']): ?>
                        <div style="height:260px;"><canvas id="bkTrendChart"></canvas></div>
                    <?php else: ?>
                        <div class="text-center text-muted py-4 small">Belum ada data pada periode ini untuk ditampilkan di grafik.</div>
                    <?php endif; ?>
                </div>
            </div>
            <?php
            $renderDimCard(['title' => 'Per Periode', 'rows' => $data['period'], 'cols' => [
                ['Tanggal', 'period', 'd'],
            ]], $srvBadgeMap);
            ?>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'fleet' ? ' show active' : '' ?>" id="bk-tab-fleet" role="tabpanel">
            <?php
            $renderDimCard(['title' => 'Per Kendaraan', 'rows' => $data['vehicle'], 'cols' => [
                ['No. Kendaraan', 'vehicle_number', 's'], ['Warna', 'vehicle_color', 's'],
            ]], $srvBadgeMap);
            $renderDimCard(['title' => 'Per Driver / Guide', 'rows' => $data['driver'], 'cols' => [
                ['Driver / Guide', 'driver_name', 's'],
            ]], $srvBadgeMap);
            ?>
        </div>
    </div>
</main>
<?php
$trendData = [
    'labels'  => array_map(static fn (array $r): string => tanggal_indo((string) $r['period']), $data['period']),
    'price'   => array_map(static fn (array $r): float => (float) $r['total_price'], $data['period']),
    'paid'    => array_map(static fn (array $r): float => (float) $r['total_payment'], $data['period']),
    'count'   => array_map(static fn (array $r): int => (int) $r['total_bookings'], $data['period']),
];
require __DIR__ . '/../../includes/footer.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script>
(function () {
  var activeTabInput = document.getElementById('bkActiveTabInput');
  var tabButtons = document.querySelectorAll('#bkReportTabs [data-bk-tab]');
  var trendData = <?= json_encode($trendData, JSON_UNESCAPED_UNICODE) ?>;
  var trendChart = null;

  function themePalette() {
    var cs = getComputedStyle(document.documentElement);
    var dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    return {
      text: (cs.getPropertyValue('--text-color') || '').trim() || (dark ? '#e3e8ee' : '#212529'),
      grid: dark ? 'rgba(255,255,255,0.09)' : 'rgba(0,0,0,0.08)'
    };
  }

  function renderTrendChart() {
    var canvas = document.getElementById('bkTrendChart');
    if (!canvas || typeof Chart === 'undefined' || !trendData.labels.length) return;
    if (trendChart) {
      trendChart.resize();
      return;
    }
    var pal = themePalette();
    trendChart = new Chart(canvas, {
      data: {
        labels: trendData.labels,
        datasets: [
          { type: 'bar', label: 'Nilai Booking', data: trendData.price, backgroundColor: 'rgba(13,110,253,.55)', borderColor: '#0d6efd', borderWidth: 1, yAxisID: 'y' },
          { type: 'bar', label: 'Terbayar', data: trendData.paid, backgroundColor: 'rgba(25,135,84,.55)', borderColor: '#198754', borderWidth: 1, yAxisID: 'y' },
          { type: 'line', label: 'Jumlah Booking', data: trendData.count, borderColor: '#fd7e14', backgroundColor: '#fd7e14', tension: 0.25, yAxisID: 'yCount' }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom', labels: { color: pal.text } },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var val = ctx.parsed.y || 0;
                if (ctx.dataset.yAxisID === 'yCount') return ctx.dataset.label + ': ' + val + ' booking';
                return ctx.dataset.label + ': Rp ' + Number(val).toLocaleString('id-ID');
              }
            }
          }
        },
        scales: {
          x: { ticks: { color: pal.text }, grid: { color: pal.grid } },
          y: {
            position: 'left',
            ticks: { color: pal.text, callback: function (v) { return 'Rp ' + (v / 1000000).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' jt'; } },
            grid: { color: pal.grid }
          },
          yCount: {
            position: 'right',
            beginAtZero: true,
            ticks: { precision: 0, color: pal.text },
            grid: { drawOnChartArea: false }
          }
        }
      }
    });
  }

  if (activeTabInput && activeTabInput.value === 'period') {
    renderTrendChart();
  }

  tabButtons.forEach(function (btn) {
    btn.addEventListener('shown.bs.tab', function () {
      var t = btn.getAttribute('data-bk-tab') || 'detail';
      if (activeTabInput) activeTabInput.value = t;
      try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', t);
        window.history.replaceState(null, '', u.toString());
      } catch (e) {}
      if (t === 'period') renderTrendChart();
    });
  });

  new MutationObserver(function () {
    if (!trendChart) return;
    var pal = themePalette();
    if (trendChart.options.plugins && trendChart.options.plugins.legend) {
      trendChart.options.plugins.legend.labels.color = pal.text;
    }
    Object.values(trendChart.options.scales || {}).forEach(function (sc) {
      if (sc.ticks) sc.ticks.color = pal.text;
      if (sc.grid && sc.grid.drawOnChartArea !== false) sc.grid.color = pal.grid;
    });
    trendChart.update('none');
  }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
})();
</script>
