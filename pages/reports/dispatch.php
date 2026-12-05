<?php
/**
 * Laporan Penjadwalan Driver: 2 tab analisis (Beban Kerja & Komisi Driver,
 * Detail Penugasan dengan pencarian cepat & paginasi), filter multi-select,
 * serta aksi langsung pencairan komisi driver.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_dispatch_query.php';

$f = report_ui_filter($_GET);
$defaultTab = $f['q'] !== '' ? 'details' : 'workload';
$activeTab  = (string) ($_GET['tab'] ?? $defaultTab);
if (!in_array($activeTab, ['workload', 'details'], true)) {
    $activeTab = $defaultTab;
}
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = (int) ($_GET['per_page'] ?? 50);
if (!in_array($perPage, [25, 50, 100, 250], true)) {
    $perPage = 50;
}

$data = dispatch_all($f);
$header_actions = report_header_actions('pages/reports/dispatch_export.php', $f);

$sum      = $data['summary'];
$drv      = $data['drivers'];
$detAll   = $data['details'];
$detCount = count($detAll);
$pgDet    = paginate($detCount, $page, $perPage);
$det      = array_slice($detAll, $pgDet['offset'], $pgDet['per_page']);

$drvView = $drv;
if ($f['q'] !== '') {
    $qNeedle = $f['q'];
    $matchedDrvIds = [];
    foreach ($detAll as $drRow) {
        $did = (int) ($drRow['driver_id'] ?? 0);
        if ($did > 0) {
            $matchedDrvIds[$did] = true;
        }
    }
    $drvView = array_values(array_filter($drv, static function (array $r) use ($qNeedle, $matchedDrvIds): bool {
        $idMatch   = isset($matchedDrvIds[(int) ($r['id'] ?? 0)]);
        $nameMatch = stripos((string) ($r['name'] ?? ''), $qNeedle) !== false;
        $codeMatch = stripos((string) ($r['code'] ?? ''), $qNeedle) !== false;
        return $idMatch || $nameMatch || $codeMatch;
    }));
}
$dt       = dispatch_totals($drvView, ['tugas', 'selesai', 'berjalan', 'hari', 'komisi', 'komisi_paid', 'komisi_unpaid']);

$unpKom = (float) ($sum['total_komisi_unpaid'] ?? 0);
$cards = [
    [
        'Total Penugasan',
        number_format((int) $sum['total'], 0, ',', '.'),
        (int) $sum['selesai'] . ' selesai · ' . (int) $sum['berjalan'] . ' berjalan',
        'primary',
        'clipboard-check',
    ],
    [
        'Driver Aktif',
        number_format((int) $sum['driver'], 0, ',', '.'),
        count($drv) . ' kru di rekap komisi',
        'info',
        'person-badge',
    ],
    [
        'Total Hak Komisi',
        rupiah((float) ($sum['total_komisi'] ?? 0)),
        'Terbayar ' . rupiah((float) ($sum['total_komisi_paid'] ?? 0)),
        'success',
        'cash-coin',
    ],
    [
        'Komisi Belum Bayar',
        rupiah($unpKom),
        $unpKom > 0.01 ? 'Perlu pencairan kas' : 'Semua komisi lunas',
        $unpKom > 0.01 ? 'danger' : 'success',
        'hourglass-split',
    ],
];

$activeFilterCount = (
    ($f['from'] !== date('Y-m-01') || $f['to'] !== date('Y-m-t') ? 1 : 0)
    + (!empty($f['booking_types']) ? 1 : 0)
    + ($f['q'] !== '' ? 1 : 0)
    + (is_super_admin() && !empty($f['filter_company_id']) ? 1 : 0)
);
$isFiltered = $activeFilterCount > 0;
$pgQuery    = http_build_query(report_query_params($f, ['from' => $f['from'], 'to' => $f['to'], 'tab' => 'details']));

$active = 'reports';
$title  = 'Laporan Penjadwalan Driver';
require __DIR__ . '/../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Laporan Penjadwalan Driver',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => null, 'Penjadwalan Driver' => null],
        [['text' => tanggal_indo($f['from']) . ' – ' . tanggal_indo($f['to']), 'class' => 'bg-light text-secondary border']],
        $header_actions
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <button type="button"
                    class="btn btn-outline-secondary btn-sm d-flex d-md-none align-items-center justify-content-between w-100"
                    data-bs-toggle="collapse"
                    data-bs-target="#dspFilterCollapse"
                    aria-expanded="false"
                    aria-controls="dspFilterCollapse">
                <span class="d-inline-flex align-items-center gap-2">
                    <i class="bi bi-funnel"></i>
                    <span>Filter &amp; Pencarian</span>
                    <?php if ($activeFilterCount > 0): ?>
                        <span class="badge bg-primary rounded-pill"><?= $activeFilterCount ?></span>
                    <?php endif; ?>
                </span>
                <i class="bi bi-chevron-down bk-filter-chevron"></i>
            </button>
            <div class="collapse d-md-block pt-2 pt-md-0" id="dspFilterCollapse">
            <form class="row g-2 align-items-end erp-filter-bar erp-filter-bar-multi" method="get" id="dspFilterForm">
                <input type="hidden" name="tab" id="dspActiveTabInput" value="<?= e($activeTab) ?>">
                <input type="hidden" name="page" value="1">
                <?php if ($perPage !== 50): ?>
                    <input type="hidden" name="per_page" value="<?= $perPage ?>">
                <?php endif; ?>
                <?= report_company_filter_col($f) ?>
                <div class="col-6 col-sm-4 col-lg-2 bk-filter-half">
                    <label class="form-label small mb-1">Dari Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="from" value="<?= e($f['from']) ?>">
                </div>
                <div class="col-6 col-sm-4 col-lg-2 bk-filter-half">
                    <label class="form-label small mb-1">Sampai Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="to" value="<?= e($f['to']) ?>">
                </div>
                <div class="col-6 col-sm-4 col-lg-2 erp-filter-item">
                    <label class="form-label small mb-1">Jenis Booking</label>
                    <?= ui_multiselect(
                        $f['booking_types'] ?? [],
                        ['travel' => 'Travel', 'rental' => 'Rental', 'tour' => 'Paket Wisata'],
                        'booking_type[]',
                        'Semua Layanan',
                        [
                            'unit'       => 'Layanan',
                            'dots'       => true,
                            'searchable' => false,
                            'presets'    => [
                                ['key' => 'all', 'label' => 'Semua', 'title' => 'Pilih semua jenis layanan'],
                            ],
                        ]
                    ) ?>
                </div>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1">Cari Penugasan</label>
                    <input type="search" class="form-control form-control-sm" name="q" value="<?= e($f['q']) ?>" placeholder="Driver, nopol, no. dok, catatan...">
                </div>
                <?= ui_filter_actions(APP_URL . '/pages/reports/dispatch.php', $isFiltered) ?>
            </form>
            <?= report_preset_pills_html('pages/reports/dispatch.php', $f, $activeTab) ?>
            </div>
        </div>
    </div>

    <div class="row g-2 g-sm-3 mb-3">
        <?php foreach ($cards as [$lbl, $val, $subLbl, $clr, $icon]): ?>
            <div class="col-6 col-lg-3">
                <div class="card shadow-sm border-0 h-100 bk-kpi-card">
                    <div class="card-body d-flex justify-content-between align-items-center gap-2">
                        <div class="min-w-0">
                            <div class="text-muted small"><?= e($lbl) ?></div>
                            <div class="fs-5 fw-bold text-<?= e($clr) ?> text-truncate bk-kpi-value" title="<?= e($val) ?>"><?= e($val) ?></div>
                            <div class="text-muted text-truncate" style="font-size:.75rem;"><?= e($subLbl) ?></div>
                        </div>
                        <i class="bi bi-<?= e($icon) ?> fs-3 text-<?= e($clr) ?> opacity-50 flex-shrink-0 d-none d-sm-inline-block"></i>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <ul class="nav nav-tabs mb-3 bk-report-tabs" id="dspReportTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'workload' ? ' active' : '' ?>" id="dsp-tab-workload-btn" data-bs-toggle="tab" data-bs-target="#dsp-tab-workload" data-dsp-tab="workload" type="button" role="tab">
                <i class="bi bi-person-badge me-1"></i>Beban Kerja &amp; Komisi
                <span class="badge bg-light text-secondary border ms-1"><?= count($drvView) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'details' ? ' active' : '' ?>" id="dsp-tab-details-btn" data-bs-toggle="tab" data-bs-target="#dsp-tab-details" data-dsp-tab="details" type="button" role="tab">
                <i class="bi bi-list-check me-1"></i>Detail Penugasan
                <span class="badge bg-light text-secondary border ms-1"><?= number_format($detCount, 0, ',', '.') ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="dspReportTabContent">
        <div class="tab-pane fade<?= $activeTab === 'workload' ? ' show active' : '' ?>" id="dsp-tab-workload" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <span class="fw-semibold">Beban Kerja &amp; Pencairan Komisi Driver</span>
                        <?php if ($f['q'] !== ''): ?>
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1">Cari: <?= e($f['q']) ?></span>
                            <button type="button" class="btn btn-link btn-sm py-0 px-1 text-decoration-none" onclick="var b=document.getElementById('dsp-tab-details-btn');if(b&&window.bootstrap){window.bootstrap.Tab.getOrCreateInstance(b).show();}">
                                Lihat Detail (<?= number_format($detCount, 0, ',', '.') ?>) &rarr;
                            </button>
                        <?php endif; ?>
                        <div class="small text-muted mt-1">
                            Hak: <strong><?= e(rupiah((float) ($sum['total_komisi'] ?? 0))) ?></strong>
                            · Sudah Dibayar: <strong class="text-success"><?= e(rupiah((float) ($sum['total_komisi_paid'] ?? 0))) ?></strong>
                            · Belum Dibayar: <strong class="text-danger"><?= e(rupiah((float) ($sum['total_komisi_unpaid'] ?? 0))) ?></strong>
                        </div>
                    </div>
                    <?php if (can('finance.manage')): ?>
                        <a class="btn btn-outline-danger btn-sm py-0 px-2" href="<?= e(APP_URL) ?>/pages/finance/expenses/form.php?return=dispatch&amp;category=<?= urlencode('Biaya Komisi Karyawan') ?>">
                            <i class="bi bi-cash-coin me-1"></i>Catat Bayar Komisi
                        </a>
                    <?php endif; ?>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Driver</th><th>Kode</th>
                            <th class="text-end">Tugas</th><th class="text-end">Selesai</th>
                            <th class="text-end">Berjalan</th><th class="text-end">Hari Bertugas</th>
                            <th class="text-end">Hak Komisi</th>
                            <th class="text-end">Sudah Dibayar</th>
                            <th class="text-end">Belum Dibayar</th>
                            <th class="text-end">Status / Aksi</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($drvView as $r):
                            $komTot  = (float) ($r['komisi'] ?? 0);
                            $komPaid = (float) ($r['komisi_paid'] ?? 0);
                            $komUnp  = (float) ($r['komisi_unpaid'] ?? 0);
                            $unpIds  = array_values(array_filter(array_map('intval', $r['unpaid_cost_ids'] ?? [])));
                            $rowCid  = (int) ($r['company_id'] ?? 0);
                            $payUrl  = '';
                            if ($komUnp > 0 && $unpIds && can('finance.manage')) {
                                $qs = array_filter([
                                    'return'      => 'dispatch',
                                    'category'    => 'Biaya Komisi Karyawan',
                                    'employee_id' => (int) $r['id'],
                                    'from'        => $f['from'],
                                    'to'          => $f['to'],
                                    'cost_ids'    => implode(',', $unpIds),
                                    'company_id'  => (is_super_admin() && active_company_id() === null && $rowCid > 0) ? $rowCid : null,
                                ], static fn($v): bool => $v !== null && $v !== '');
                                $payUrl = APP_URL . '/pages/finance/expenses/form.php?' . http_build_query($qs);
                            }
                        ?>
                            <tr>
                                <td class="fw-medium"><?= e((string) $r['name']) ?></td>
                                <td class="text-muted small"><?= e((string) $r['code']) ?></td>
                                <td class="text-end"><?= (int) $r['tugas'] ?></td>
                                <td class="text-end"><?= (int) $r['selesai'] ?></td>
                                <td class="text-end"><?= (int) $r['berjalan'] ?></td>
                                <td class="text-end"><?= (int) $r['hari'] ?></td>
                                <td class="text-end fw-semibold text-nowrap"><?= e(rupiah($komTot)) ?></td>
                                <td class="text-end text-success text-nowrap"><?= e(rupiah($komPaid)) ?></td>
                                <td class="text-end fw-semibold text-nowrap <?= $komUnp > 0 ? 'text-danger' : 'text-muted' ?>"><?= e(rupiah($komUnp)) ?></td>
                                <td class="text-end text-nowrap">
                                    <?php if ($komTot <= 0): ?>
                                        <span class="text-muted small">—</span>
                                    <?php elseif ($komUnp <= 0.01): ?>
                                        <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-check-circle-fill me-1"></i>Lunas</span>
                                    <?php elseif ($payUrl !== ''): ?>
                                        <a class="btn btn-sm btn-danger py-0 px-2" href="<?= e($payUrl) ?>"><i class="bi bi-cash-coin me-1"></i>Bayar</a>
                                    <?php else: ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Belum Dibayar</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$drvView): ?>
                            <tr><td colspan="10" class="text-center text-muted py-3">Tidak ada penugasan atau hak komisi yang cocok pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="2">Total</td>
                                <td class="text-end"><?= (int) $dt['tugas'] ?></td>
                                <td class="text-end"><?= (int) $dt['selesai'] ?></td>
                                <td class="text-end"><?= (int) $dt['berjalan'] ?></td>
                                <td class="text-end"><?= (int) $dt['hari'] ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah((float) ($dt['komisi'] ?? 0))) ?></td>
                                <td class="text-end text-success text-nowrap"><?= e(rupiah((float) ($dt['komisi_paid'] ?? 0))) ?></td>
                                <td class="text-end text-danger text-nowrap"><?= e(rupiah((float) ($dt['komisi_unpaid'] ?? 0))) ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'details' ? ' show active' : '' ?>" id="dsp-tab-details" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Detail Penugasan <?= e(tanggal_indo($f['from'])) ?> – <?= e(tanggal_indo($f['to'])) ?></span>
                    <div class="d-flex align-items-center gap-2 small text-muted">
                        <?php if ($f['q'] !== ''): ?>
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle">Cari: <?= e($f['q']) ?></span>
                        <?php endif; ?>
                        <span><?= number_format($detCount, 0, ',', '.') ?> penugasan</span>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Mulai</th><th>Driver</th><th>Kendaraan</th><th>Jenis</th>
                            <th>No. Dokumen</th><th>Status</th><th class="text-end">Durasi</th><th>Catatan</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($det as $r):
                            $btRow  = (string) ($r['booking_type'] ?? 'travel');
                            $btLbl  = match ($btRow) { 'rental' => 'Rental', 'tour' => 'Paket Wisata', default => 'Travel' };
                            $btCls  = match ($btRow) { 'rental' => 'bg-success-subtle text-success border border-success-subtle', 'tour' => 'bg-info-subtle text-info-emphasis border border-info-subtle', default => 'bg-primary-subtle text-primary border border-primary-subtle' };
                            $docDir = match ($btRow) { 'rental' => 'rental', 'tour' => 'tour', default => 'travel' };
                            $docNo  = (string) ($r['document_number'] ?? '-');
                            $bidRow = (int) ($r['booking_id'] ?? 0);
                        ?>
                            <tr>
                                <td class="text-nowrap"><?= e(dispatch_when($r['started_at'])) ?></td>
                                <td class="fw-medium"><?= e((string) ($r['driver_name'] ?? '-')) ?></td>
                                <td class="text-nowrap"><?= e((string) ($r['vehicle_number'] ?? '-')) ?></td>
                                <td><span class="badge <?= e($btCls) ?>"><?= e($btLbl) ?></span></td>
                                <td class="text-nowrap">
                                    <?php if ($bidRow > 0 && $docNo !== '-' && $docNo !== ''): ?>
                                        <a class="fw-semibold text-decoration-none" href="<?= e(APP_URL . '/pages/' . $docDir . '/bookings/detail.php?id=' . $bidRow) ?>"><?= e($docNo) ?></a>
                                    <?php else: ?>
                                        <?= e($docNo !== '' ? $docNo : '-') ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php $done = $r['ended_at'] !== null; ?>
                                    <span class="badge text-bg-<?= $done ? 'success' : 'warning' ?>">
                                        <?= e(dispatch_status_label($r['ended_at'])) ?>
                                    </span>
                                </td>
                                <td class="text-end text-nowrap"><?= e(dispatch_duration_label(dispatch_duration($r['started_at'], $r['ended_at']))) ?></td>
                                <td class="text-muted small"><?= e((string) ($r['reason'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$det): ?>
                            <tr><td colspan="8" class="text-center text-muted py-3">Tidak ada penugasan pada periode atau pencarian ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($detCount > 0): ?>
                <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                    <span class="small text-muted">Halaman <?= (int) $pgDet['current'] ?> dari <?= (int) $pgDet['total_pages'] ?> (<?= number_format($detCount, 0, ',', '.') ?> penugasan)</span>
                    <?= pagination_html($pgDet, $pgQuery, ['per_page_options' => [25, 50, 100, 250]]) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
<script>
(function () {
  var activeTabInput = document.getElementById('dspActiveTabInput');
  var tabButtons     = document.querySelectorAll('#dspReportTabs [data-dsp-tab]');
  tabButtons.forEach(function (btn) {
    btn.addEventListener('shown.bs.tab', function () {
      var t = btn.getAttribute('data-dsp-tab') || 'workload';
      if (activeTabInput) activeTabInput.value = t;
      try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', t);
        window.history.replaceState(null, '', u.toString());
      } catch (e) {}
    });
  });
})();
</script>
