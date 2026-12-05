<?php
/**
 * Laporan Penjadwalan Driver:
 * - 4 tab analisis: Beban Kerja & Komisi (+ 2 grafik Chart.js), Detail Penugasan,
 *   Booking Belum Ditugaskan, dan Driver Aktif Idle.
 * - Pemisahan komisi Siap Cair (Trip Selesai) vs Estimasi (Belum Selesai).
 * - Modal Rincian Komisi per Trip (pilih baris cair manual), Cetak Slip Komisi PDF,
 *   dan Kirim Rekap WA langsung ke driver/kru.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_dispatch_query.php';

$f = dispatch_ui_filter($_GET);
$defaultTab = ($f['q'] !== '' || (int) ($f['driver_id'] ?? 0) > 0) ? 'details' : 'workload';
$activeTab  = (string) ($_GET['tab'] ?? $defaultTab);
if (!in_array($activeTab, ['workload', 'details', 'unassigned', 'idle'], true)) {
    $activeTab = $defaultTab;
}
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = (int) ($_GET['per_page'] ?? 50);
if (!in_array($perPage, [25, 50, 100, 250], true)) {
    $perPage = 50;
}

$data           = dispatch_all($f);
$header_actions = report_header_actions('pages/reports/dispatch_export.php', $f);

$sum            = $data['summary'];
$drv            = $data['drivers'];
$detAll         = $data['details'];
$commLinesAll   = $data['commission_lines'] ?? [];
$unassignedAll  = $data['unassigned'] ?? [];
$idleDriversAll = $data['idle_drivers'] ?? [];

$detCount = count($detAll);
$pgDet    = paginate($detCount, $page, $perPage);
$det      = array_slice($detAll, $pgDet['offset'], $pgDet['per_page']);

$drvView = dispatch_filter_drivers_by_q($drv, $detAll, $f['q']);
$dt      = dispatch_totals($drvView, ['tugas', 'selesai', 'berjalan', 'hari', 'komisi', 'komisi_paid', 'komisi_ready', 'komisi_pending', 'komisi_unpaid']);

// Peta rincian komisi per karyawan untuk Modal Rincian Trip, WA Recap, & Slip PDF
$commByEmp = [];
foreach ($commLinesAll as $cl) {
    $eid = (int) ($cl['employee_id'] ?? 0);
    if ($eid > 0) {
        $commByEmp[$eid][] = $cl;
    }
}

$btLabelMap = ['travel' => 'Travel', 'rental' => 'Rental', 'tour' => 'Paket Wisata'];
$btDirMap   = ['travel' => 'travel', 'rental' => 'rental', 'tour' => 'tour'];
$canFin     = can('finance.manage');
$isSuperAll = is_super_admin() && active_company_id() === null;
$periodTxt  = tanggal_indo($f['from']) . ' s/d ' . tanggal_indo($f['to']);

$commPayloadByEmp = [];
foreach ($drvView as $drItem) {
    $eid      = (int) ($drItem['id'] ?? 0);
    $empLines = $commByEmp[$eid] ?? [];
    $rowCid   = (int) ($drItem['company_id'] ?? 0);

    $bankStr = trim(implode(' · ', array_filter([
        trim((string) ($drItem['bank_name'] ?? '')),
        trim((string) ($drItem['account_number'] ?? '')),
        !empty($drItem['account_name']) ? 'a.n. ' . trim((string) $drItem['account_name']) : '',
    ])));

    $slipQs = array_filter([
        'employee_id' => $eid,
        'from'        => $f['from'],
        'to'          => $f['to'],
        'company_id'  => ($isSuperAll && $rowCid > 0) ? $rowCid : ($f['filter_company_id'] ?? null),
    ], static fn ($v): bool => $v !== null && $v !== '' && $v !== 0);
    $slipUrl = APP_URL . '/pages/reports/dispatch_commission_slip.php?' . http_build_query($slipQs);

    $payBaseQs = array_filter([
        'return'      => 'dispatch',
        'category'    => 'Biaya Komisi Karyawan',
        'employee_id' => $eid,
        'from'        => $f['from'],
        'to'          => $f['to'],
        'company_id'  => ($isSuperAll && $rowCid > 0) ? $rowCid : null,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $payBaseUrl = APP_URL . '/pages/finance/expenses/form.php?' . http_build_query($payBaseQs);

    $waLines = [
        'Halo *' . (string) $drItem['name'] . '*, berikut rekap komisi trip periode *' . $periodTxt . '*:',
        '',
    ];
    $mappedRows = [];
    foreach ($empLines as $idx => $ln) {
        $bt    = (string) ($ln['booking_type'] ?? 'travel');
        $bid   = (int) ($ln['booking_id'] ?? 0);
        $doc   = trim((string) ($ln['document_number'] ?? '')) ?: 'Manual';
        $tDate = trim((string) ($ln['trip_date'] ?? ''));
        $tDisp = $tDate !== '' ? date('d/m/Y', strtotime($tDate)) : '-';
        $route = (string) ($ln['route_label'] ?? '-');
        $role  = trim((string) ($ln['cost_type'] ?? '')) ?: 'Komisi';
        $amt   = (float) ($ln['amount'] ?? 0);

        $stCair = !empty($ln['is_paid']) ? 'Lunas' : (!empty($ln['is_ready']) ? 'Siap Cair' : 'Estimasi');
        $waLines[] = ($idx + 1) . '. ' . $tDisp . ' · ' . $doc . ' (' . $route . ') - ' . $role . ': ' . rupiah($amt) . ' [' . $stCair . ']';

        $mappedRows[] = [
            'id'                   => (int) ($ln['id'] ?? 0),
            'trip_date'            => $tDisp,
            'booking_type'         => $bt,
            'booking_label'        => $btLabelMap[$bt] ?? 'Travel',
            'document_number'      => $doc,
            'detail_url'           => ($bid > 0 && empty($ln['is_orphan'])) ? (APP_URL . '/pages/' . ($btDirMap[$bt] ?? 'travel') . '/bookings/detail.php?id=' . $bid) : '',
            'route_label'          => $route,
            'passenger_name'       => (string) ($ln['passenger_name'] ?? ''),
            'cost_type'            => $role,
            'booking_status'       => (string) ($ln['booking_status'] ?? 'draft'),
            'booking_status_label' => (string) ($ln['booking_status_label'] ?? '-'),
            'amount'               => $amt,
            'amount_fmt'           => rupiah($amt),
            'is_paid'              => !empty($ln['is_paid']),
            'is_ready'             => !empty($ln['is_ready']),
            'is_pending'           => !empty($ln['is_pending']),
            'cash_tx_id'           => (int) ($ln['commission_cash_tx_id'] ?? 0),
            'cash_date'            => !empty($ln['cash_date']) ? date('d/m/Y', strtotime((string) $ln['cash_date'])) : '',
        ];
    }
    $waLines[] = '';
    $waLines[] = 'Total Hak Komisi: *' . rupiah((float) ($drItem['komisi'] ?? 0)) . '*';
    $waLines[] = 'Sudah Dibayar: ' . rupiah((float) ($drItem['komisi_paid'] ?? 0));
    $waLines[] = 'Siap Cair (Selesai): *' . rupiah((float) ($drItem['komisi_ready'] ?? 0)) . '*';
    if ((float) ($drItem['komisi_pending'] ?? 0) > 0.01) {
        $waLines[] = 'Estimasi (Belum Selesai): ' . rupiah((float) ($drItem['komisi_pending'] ?? 0));
    }
    if ($bankStr !== '') {
        $waLines[] = 'Rekening: ' . $bankStr;
    }

    $waMsg  = implode("\n", $waLines);
    $phone62 = (string) ($drItem['phone_62'] ?? '');
    $waUrl   = $phone62 !== '' ? ('https://wa.me/' . $phone62 . '?text=' . rawurlencode($waMsg)) : '';

    $commPayloadByEmp[(string) $eid] = [
        'employee_id'     => $eid,
        'name'            => (string) ($drItem['name'] ?? ''),
        'code'            => (string) ($drItem['code'] ?? ''),
        'employment_type' => (string) ($drItem['employment_type'] ?? 'Internal'),
        'phone_number'    => (string) ($drItem['phone_number'] ?? ''),
        'phone_62'        => $phone62,
        'bank_label'      => $bankStr !== '' ? $bankStr : '-',
        'slip_url'        => $slipUrl,
        'pay_base_url'    => $payBaseUrl,
        'can_pay'         => $canFin,
        'wa_url'          => $waUrl,
        'wa_text'         => $waMsg,
        'total_fmt'       => rupiah((float) ($drItem['komisi'] ?? 0)),
        'paid_fmt'        => rupiah((float) ($drItem['komisi_paid'] ?? 0)),
        'ready_fmt'       => rupiah((float) ($drItem['komisi_ready'] ?? 0)),
        'pending_fmt'     => rupiah((float) ($drItem['komisi_pending'] ?? 0)),
        'rows'            => $mappedRows,
    ];
}

// Data Chart.js: Top 10 Beban Kerja (atau fallback Top 10 Trip Komisi jika trip_assignments kosong) & Proporsi Komisi
$chartDrivers = array_values(array_filter($drvView, static fn (array $r): bool => ((int) ($r['tugas'] ?? 0)) > 0));
$chartBarMode = 'assignments';
if ($chartDrivers) {
    usort($chartDrivers, static fn (array $a, array $b): int => ((int) $b['tugas']) <=> ((int) $a['tugas']));
} else {
    $chartDrivers = array_values(array_filter($drvView, static fn (array $r): bool => ((int) ($r['komisi_trip_count'] ?? 0)) > 0));
    if ($chartDrivers) {
        $chartBarMode = 'comm_trips';
        usort($chartDrivers, static fn (array $a, array $b): int => ((int) ($b['komisi_trip_count'] ?? 0)) <=> ((int) ($a['komisi_trip_count'] ?? 0)) ?: (((float) $b['komisi']) <=> ((float) $a['komisi'])));
    }
}
$chartTop10 = array_slice($chartDrivers, 0, 10);
$chartBarPayload = array_map(static fn (array $r): array => [
    'name'       => (string) ($r['name'] ?? '-'),
    'selesai'    => $chartBarMode === 'assignments' ? (int) ($r['selesai'] ?? 0) : (int) ($r['komisi_trip_count'] ?? 0),
    'berjalan'   => $chartBarMode === 'assignments' ? (int) ($r['berjalan'] ?? 0) : 0,
    'komisi'     => round((float) ($r['komisi'] ?? 0), 2),
], $chartTop10);

$readyKom   = (float) ($sum['total_komisi_ready'] ?? 0);
$pendingKom = (float) ($sum['total_komisi_pending'] ?? 0);
$paidKom    = (float) ($sum['total_komisi_paid'] ?? 0);
$unpKom     = (float) ($sum['total_komisi_unpaid'] ?? 0);
$unassCnt   = count($unassignedAll);
$idleCnt    = count($idleDriversAll);

$cards = [
    [
        'Total Penugasan',
        number_format((int) $sum['total'], 0, ',', '.'),
        (int) $sum['selesai'] . ' selesai · ' . (int) $sum['berjalan'] . ' berjalan'
            . ($unassCnt > 0 ? ' · ' . $unassCnt . ' perlu dispatch' : ''),
        'primary',
        'clipboard-check',
    ],
    [
        'Driver & Kru Bertugas',
        number_format((int) $sum['driver'], 0, ',', '.'),
        count($drvView) . ' kru aktif rekap · ' . $idleCnt . ' driver idle',
        'info',
        'person-badge',
    ],
    [
        'Total Hak Komisi',
        rupiah((float) ($sum['total_komisi'] ?? 0)),
        'Terbayar ' . rupiah($paidKom),
        'success',
        'cash-coin',
    ],
    [
        'Komisi Belum Bayar',
        rupiah($unpKom),
        'Siap cair ' . rupiah($readyKom) . ' · Estimasi ' . rupiah($pendingKom),
        $readyKom > 0.01 ? 'danger' : ($pendingKom > 0.01 ? 'warning' : 'success'),
        'hourglass-split',
    ],
];

$activeFilterCount = (
    ($f['from'] !== date('Y-m-01') || $f['to'] !== date('Y-m-t') ? 1 : 0)
    + (!empty($f['booking_types']) ? 1 : 0)
    + (($f['comm_status'] ?? 'all') !== 'all' ? 1 : 0)
    + (($f['emp_type'] ?? 'all') !== 'all' ? 1 : 0)
    + (($f['assign_status'] ?? 'all') !== 'all' ? 1 : 0)
    + ((int) ($f['driver_id'] ?? 0) > 0 ? 1 : 0)
    + ($f['q'] !== '' ? 1 : 0)
    + (is_super_admin() && !empty($f['filter_company_id']) ? 1 : 0)
);
$isFiltered = $activeFilterCount > 0;
$pgQuery    = http_build_query(report_query_params($f, ['from' => $f['from'], 'to' => $f['to'], 'tab' => 'details']));

// Nama driver aktif jika sedang difilter driver_id
$filteredDriverName = '';
if ((int) ($f['driver_id'] ?? 0) > 0) {
    foreach ($drv as $dRow) {
        if ((int) ($dRow['id'] ?? 0) === (int) $f['driver_id']) {
            $filteredDriverName = (string) ($dRow['name'] ?? '');
            break;
        }
    }
    if ($filteredDriverName === '') {
        $dNameRows = report_run('SELECT name FROM employees WHERE id = ? LIMIT 1', 'i', [(int) $f['driver_id']]);
        $filteredDriverName = (string) ($dNameRows[0]['name'] ?? ('ID #' . (int) $f['driver_id']));
    }
}

$clearDriverUrl = APP_URL . '/pages/reports/dispatch.php?' . http_build_query(
    report_query_params(array_merge($f, ['driver_id' => 0]), ['from' => $f['from'], 'to' => $f['to'], 'tab' => $activeTab])
);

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
                <?php if ((int) ($f['driver_id'] ?? 0) > 0): ?>
                    <input type="hidden" name="driver_id" value="<?= (int) $f['driver_id'] ?>">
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
                <div class="col-6 col-sm-4 col-lg-2 bk-filter-half">
                    <label class="form-label small mb-1">Status Komisi</label>
                    <select class="form-select form-select-sm" name="comm_status">
                        <option value="all"<?= ($f['comm_status'] ?? 'all') === 'all' ? ' selected' : '' ?>>Semua Status</option>
                        <option value="ready"<?= ($f['comm_status'] ?? '') === 'ready' ? ' selected' : '' ?>>Siap Cair (Selesai)</option>
                        <option value="unpaid"<?= ($f['comm_status'] ?? '') === 'unpaid' ? ' selected' : '' ?>>Ada Belum Dibayar</option>
                        <option value="paid"<?= ($f['comm_status'] ?? '') === 'paid' ? ' selected' : '' ?>>Sudah Lunas</option>
                        <option value="none"<?= ($f['comm_status'] ?? '') === 'none' ? ' selected' : '' ?>>Tanpa Komisi</option>
                    </select>
                </div>
                <div class="col-6 col-sm-4 col-lg-2 bk-filter-half">
                    <label class="form-label small mb-1">Tipe Kru</label>
                    <select class="form-select form-select-sm" name="emp_type">
                        <option value="all"<?= ($f['emp_type'] ?? 'all') === 'all' ? ' selected' : '' ?>>Semua Tipe</option>
                        <option value="Internal"<?= ($f['emp_type'] ?? '') === 'Internal' ? ' selected' : '' ?>>Internal</option>
                        <option value="Eksternal"<?= ($f['emp_type'] ?? '') === 'Eksternal' ? ' selected' : '' ?>>Mitra / Eksternal</option>
                    </select>
                </div>
                <div class="col-6 col-sm-4 col-lg-2 bk-filter-half">
                    <label class="form-label small mb-1">Status Tugas</label>
                    <select class="form-select form-select-sm" name="assign_status">
                        <option value="all"<?= ($f['assign_status'] ?? 'all') === 'all' ? ' selected' : '' ?>>Semua Tugas</option>
                        <option value="done"<?= ($f['assign_status'] ?? '') === 'done' ? ' selected' : '' ?>>Selesai</option>
                        <option value="active"<?= ($f['assign_status'] ?? '') === 'active' ? ' selected' : '' ?>>Berjalan</option>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1">Cari Penugasan</label>
                    <input type="search" class="form-control form-control-sm" name="q" value="<?= e($f['q']) ?>" placeholder="Driver, nopol, rute, no. dok...">
                </div>
                <?= ui_filter_actions(APP_URL . '/pages/reports/dispatch.php', $isFiltered) ?>
            </form>
            <?php if ($filteredDriverName !== ''): ?>
                <div class="mt-2 d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle py-1 px-2">
                        <i class="bi bi-person-check me-1"></i>Filter Driver: <strong><?= e($filteredDriverName) ?></strong>
                        <a href="<?= e($clearDriverUrl) ?>" class="ms-2 text-decoration-none text-danger fw-bold" title="Hapus filter driver">&times;</a>
                    </span>
                </div>
            <?php endif; ?>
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
                            <div class="text-muted text-truncate" style="font-size:.75rem;" title="<?= e($subLbl) ?>"><?= e($subLbl) ?></div>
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
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'unassigned' ? ' active' : '' ?>" id="dsp-tab-unassigned-btn" data-bs-toggle="tab" data-bs-target="#dsp-tab-unassigned" data-dsp-tab="unassigned" type="button" role="tab">
                <i class="bi bi-exclamation-triangle me-1"></i>Belum Ditugaskan
                <span class="badge <?= $unassCnt > 0 ? 'bg-warning text-dark' : 'bg-light text-secondary border' ?> ms-1"><?= number_format($unassCnt, 0, ',', '.') ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'idle' ? ' active' : '' ?>" id="dsp-tab-idle-btn" data-bs-toggle="tab" data-bs-target="#dsp-tab-idle" data-dsp-tab="idle" type="button" role="tab">
                <i class="bi bi-person-dash me-1"></i>Driver Idle
                <span class="badge bg-light text-secondary border ms-1"><?= number_format($idleCnt, 0, ',', '.') ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="dspReportTabContent">
        <div class="tab-pane fade<?= $activeTab === 'workload' ? ' show active' : '' ?>" id="dsp-tab-workload" role="tabpanel">
            <div class="row g-3 mb-3">
                <div class="col-12 col-lg-7">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white d-flex justify-content-between align-items-center">
                            <span class="fw-semibold"><i class="bi bi-bar-chart-line me-1 text-primary"></i><?= $chartBarMode === 'assignments' ? 'Top 10 Beban Kerja Driver' : 'Top 10 Kru (Trip Komisi)' ?></span>
                            <span class="small text-muted"><?= $chartBarMode === 'assignments' ? 'Selesai vs Berjalan' : 'Jumlah trip tercatat komisi' ?></span>
                        </div>
                        <div class="card-body">
                            <?php if ($chartBarPayload): ?>
                                <div class="vst-chart-stage bk-trend-stage">
                                    <div class="vst-chart-skel" aria-hidden="true">
                                        <div class="vst-chart-skel-bars"><span></span><span></span><span></span><span></span><span></span><span></span></div>
                                    </div>
                                    <canvas id="dspWorkloadChart"></canvas>
                                </div>
                            <?php else: ?>
                                <div class="text-center text-muted py-4 small">Belum ada penugasan pada filter ini untuk digrafikkan.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-lg-5">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white d-flex justify-content-between align-items-center">
                            <span class="fw-semibold"><i class="bi bi-pie-chart me-1 text-success"></i>Status Pencairan Komisi</span>
                            <span class="small text-muted"><?= e(rupiah((float) ($sum['total_komisi'] ?? 0))) ?></span>
                        </div>
                        <div class="card-body">
                            <?php if (($paidKom + $readyKom + $pendingKom) > 0.01): ?>
                                <div class="vst-chart-stage bk-trend-stage">
                                    <div class="vst-chart-skel" aria-hidden="true">
                                        <div class="vst-chart-skel-bars"><span></span><span></span><span></span><span></span></div>
                                    </div>
                                    <canvas id="dspCommDoughnutChart"></canvas>
                                </div>
                            <?php else: ?>
                                <div class="text-center text-muted py-4 small">Belum ada data komisi pada periode &amp; filter ini.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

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
                            Hak: <strong><?= e(rupiah((float) ($dt['komisi'] ?? 0))) ?></strong>
                            · Lunas: <strong class="text-success"><?= e(rupiah((float) ($dt['komisi_paid'] ?? 0))) ?></strong>
                            · Siap Cair: <strong class="text-danger"><?= e(rupiah((float) ($dt['komisi_ready'] ?? 0))) ?></strong>
                            <?php if ((float) ($dt['komisi_pending'] ?? 0) > 0.01): ?>
                                · Estimasi (Belum Selesai): <strong class="text-warning-emphasis"><?= e(rupiah((float) ($dt['komisi_pending'] ?? 0))) ?></strong>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($canFin): ?>
                        <a class="btn btn-outline-danger btn-sm py-0 px-2" href="<?= e(APP_URL) ?>/pages/finance/expenses/form.php?return=dispatch&amp;category=<?= urlencode('Biaya Komisi Karyawan') ?>">
                            <i class="bi bi-cash-coin me-1"></i>Catat Bayar Komisi
                        </a>
                    <?php endif; ?>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Driver / Kru</th>
                            <th class="text-end">Tugas</th>
                            <th class="text-end">Selesai</th>
                            <th class="text-end">Jalan</th>
                            <th class="text-end">Hari</th>
                            <th class="text-end">Hak Komisi</th>
                            <th class="text-end">Sudah Dibayar</th>
                            <th class="text-end">Siap Cair</th>
                            <th class="text-end">Estimasi</th>
                            <th class="text-end">Aksi</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($drvView as $r):
                            $empId    = (int) ($r['id'] ?? 0);
                            $komTot   = (float) ($r['komisi'] ?? 0);
                            $komPaid  = (float) ($r['komisi_paid'] ?? 0);
                            $komReady = (float) ($r['komisi_ready'] ?? 0);
                            $komPend  = (float) ($r['komisi_pending'] ?? 0);
                            $komUnp   = (float) ($r['komisi_unpaid'] ?? 0);
                            $rdyIds   = array_values(array_filter(array_map('intval', $r['ready_cost_ids'] ?? [])));
                            $rowCid   = (int) ($r['company_id'] ?? 0);
                            $empType  = (string) ($r['employment_type'] ?? 'Internal');
                            $simAlert = (string) ($r['sim_alert'] ?? 'none');
                            $simLabel = (string) ($r['sim_label'] ?? '');
                            $kTrips   = (int) ($r['komisi_trip_count'] ?? 0);

                            $payUrl = '';
                            if ($komReady > 0.01 && $rdyIds && $canFin) {
                                $qs = array_filter([
                                    'return'      => 'dispatch',
                                    'category'    => 'Biaya Komisi Karyawan',
                                    'employee_id' => $empId,
                                    'from'        => $f['from'],
                                    'to'          => $f['to'],
                                    'cost_ids'    => implode(',', $rdyIds),
                                    'company_id'  => ($isSuperAll && $rowCid > 0) ? $rowCid : null,
                                ], static fn ($v): bool => $v !== null && $v !== '');
                                $payUrl = APP_URL . '/pages/finance/expenses/form.php?' . http_build_query($qs);
                            }

                            $filterDrvUrl = APP_URL . '/pages/reports/dispatch.php?' . http_build_query(
                                report_query_params(array_merge($f, ['driver_id' => $empId]), ['from' => $f['from'], 'to' => $f['to'], 'tab' => 'details'])
                            );
                            $payloadRow = $commPayloadByEmp[(string) $empId] ?? null;
                        ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center flex-wrap gap-1">
                                        <a href="<?= e($filterDrvUrl) ?>" class="fw-semibold text-decoration-none" title="Filter detail penugasan <?= e((string) $r['name']) ?>">
                                            <?= e((string) $r['name']) ?>
                                        </a>
                                        <?php if ($empType === 'Eksternal'): ?>
                                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle" style="font-size:.68rem;">Mitra</span>
                                        <?php else: ?>
                                            <span class="badge bg-light text-secondary border" style="font-size:.68rem;">Internal</span>
                                        <?php endif; ?>
                                        <?php if ($simAlert === 'expired'): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:.68rem;" title="SIM jatuh tempo <?= e((string) ($r['sim_due'] ?? '')) ?>"><?= e($simLabel) ?></span>
                                        <?php elseif ($simAlert === 'warning'): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size:.68rem;" title="SIM jatuh tempo <?= e((string) ($r['sim_due'] ?? '')) ?>"><?= e($simLabel) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-muted" style="font-size:.73rem;">
                                        <?= e((string) ($r['code'] ?: '-')) ?>
                                        <?php if (!empty($r['job_position'])): ?> · <?= e((string) $r['job_position']) ?><?php endif; ?>
                                    </div>
                                </td>
                                <td class="text-end">
                                    <?php if ((int) $r['tugas'] > 0): ?>
                                        <a href="<?= e($filterDrvUrl) ?>" class="text-decoration-none fw-semibold" title="Lihat detail penugasan"><?= (int) $r['tugas'] ?></a>
                                    <?php else: ?>
                                        <span class="text-muted">0</span>
                                        <?php if ($kTrips > 0): ?>
                                            <div class="text-muted" style="font-size:.68rem;" title="Baris komisi tanpa penugasan driver"><?= $kTrips ?> trip komisi</div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end"><?= (int) $r['selesai'] ?></td>
                                <td class="text-end"><?= (int) $r['berjalan'] ?></td>
                                <td class="text-end"><?= (int) $r['hari'] ?></td>
                                <td class="text-end fw-semibold text-nowrap"><?= e(rupiah($komTot)) ?></td>
                                <td class="text-end text-success text-nowrap"><?= e(rupiah($komPaid)) ?></td>
                                <td class="text-end fw-semibold text-nowrap <?= $komReady > 0.01 ? 'text-danger' : 'text-muted' ?>"><?= e(rupiah($komReady)) ?></td>
                                <td class="text-end text-nowrap <?= $komPend > 0.01 ? 'text-warning-emphasis fw-medium' : 'text-muted' ?>"><?= e(rupiah($komPend)) ?></td>
                                <td class="text-end text-nowrap">
                                    <div class="d-inline-flex align-items-center gap-1 justify-content-end">
                                        <?php if ($komTot > 0): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-primary py-0 px-2"
                                                    data-dsp-detail-emp="<?= $empId ?>"
                                                    title="Lihat rincian trip &amp; pilih baris cair">
                                                <i class="bi bi-list-ul me-1"></i>Rincian
                                            </button>
                                            <?php if ($payloadRow && $payloadRow['slip_url'] !== ''): ?>
                                                <a class="btn btn-sm btn-outline-secondary py-0 px-1"
                                                   href="<?= e($payloadRow['slip_url']) ?>"
                                                   target="_blank"
                                                   title="Unduh Slip Komisi (PDF)">
                                                    <i class="bi bi-file-earmark-pdf text-danger"></i>
                                                </a>
                                            <?php endif; ?>
                                            <?php if ($payloadRow && $payloadRow['wa_url'] !== ''): ?>
                                                <a class="btn btn-sm btn-outline-success py-0 px-1"
                                                   href="<?= e($payloadRow['wa_url']) ?>"
                                                   target="_blank"
                                                   rel="noopener"
                                                   title="Kirim rekap komisi via WhatsApp ke <?= e((string) $r['phone_number']) ?>">
                                                    <i class="bi bi-whatsapp"></i>
                                                </a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($komTot <= 0): ?>
                                            <span class="text-muted small">—</span>
                                        <?php elseif ($komUnp <= 0.01): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-check-circle-fill me-1"></i>Lunas</span>
                                        <?php elseif ($payUrl !== ''): ?>
                                            <a class="btn btn-sm btn-danger py-0 px-2" href="<?= e($payUrl) ?>" title="Cairkan komisi trip yang sudah selesai (<?= count($rdyIds) ?> baris)">
                                                <i class="bi bi-cash-coin me-1"></i>Bayar
                                            </a>
                                        <?php elseif ($komReady <= 0.01 && $komPend > 0.01): ?>
                                            <button type="button"
                                                    class="btn btn-sm btn-warning-subtle text-warning-emphasis border border-warning-subtle py-0 px-2"
                                                    data-dsp-detail-emp="<?= $empId ?>"
                                                    title="Trip belum berstatus Selesai. Klik untuk lihat rincian atau cairkan manual.">
                                                Estimasi
                                            </button>
                                        <?php else: ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Belum Cair</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$drvView): ?>
                            <tr><td colspan="10" class="text-center text-muted py-3">Tidak ada penugasan atau hak komisi yang cocok pada filter ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td>Total (<?= count($drvView) ?> kru)</td>
                                <td class="text-end"><?= (int) $dt['tugas'] ?></td>
                                <td class="text-end"><?= (int) $dt['selesai'] ?></td>
                                <td class="text-end"><?= (int) $dt['berjalan'] ?></td>
                                <td class="text-end"><?= (int) $dt['hari'] ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah((float) ($dt['komisi'] ?? 0))) ?></td>
                                <td class="text-end text-success text-nowrap"><?= e(rupiah((float) ($dt['komisi_paid'] ?? 0))) ?></td>
                                <td class="text-end text-danger text-nowrap"><?= e(rupiah((float) ($dt['komisi_ready'] ?? 0))) ?></td>
                                <td class="text-end text-warning-emphasis text-nowrap"><?= e(rupiah((float) ($dt['komisi_pending'] ?? 0))) ?></td>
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
                            <th>Mulai</th>
                            <th>Driver</th>
                            <th>Armada</th>
                            <th>Jenis</th>
                            <th>No. Dokumen</th>
                            <th>Rute &amp; Pelanggan</th>
                            <th>Status</th>
                            <th class="text-end">Durasi</th>
                            <th class="text-end">Komisi Trip</th>
                            <th>Catatan</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($det as $r):
                            $btRow  = (string) ($r['booking_type'] ?? 'travel');
                            $btLbl  = $btLabelMap[$btRow] ?? 'Travel';
                            $btCls  = match ($btRow) { 'rental' => 'bg-success-subtle text-success border border-success-subtle', 'tour' => 'bg-info-subtle text-info-emphasis border border-info-subtle', default => 'bg-primary-subtle text-primary border border-primary-subtle' };
                            $docDir = $btDirMap[$btRow] ?? 'travel';
                            $docNo  = (string) ($r['document_number'] ?? '-');
                            $bidRow = (int) ($r['booking_id'] ?? 0);
                            $tkTot  = (float) ($r['trip_komisi'] ?? 0);
                            $tkUnp  = (float) ($r['trip_komisi_unpaid'] ?? 0);
                            $tkRdy  = (float) ($r['trip_komisi_ready'] ?? 0);
                            $bm     = trim((string) ($r['brand_model'] ?? ''));
                            $vnum   = trim((string) ($r['vehicle_number'] ?? ''));
                        ?>
                            <tr>
                                <td class="text-nowrap"><?= e(dispatch_when($r['started_at'])) ?></td>
                                <td>
                                    <div class="fw-medium"><?= e((string) ($r['driver_name'] ?? '-')) ?></div>
                                    <?php if (($r['employment_type'] ?? 'Internal') === 'Eksternal'): ?>
                                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle" style="font-size:.65rem;">Mitra</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap">
                                    <?php if ($bm !== ''): ?>
                                        <div class="small fw-medium"><?= e($bm) ?></div>
                                    <?php endif; ?>
                                    <div class="text-muted small"><?= e($vnum !== '' ? $vnum : '-') ?></div>
                                </td>
                                <td><span class="badge <?= e($btCls) ?>"><?= e($btLbl) ?></span></td>
                                <td class="text-nowrap">
                                    <?php if ($bidRow > 0 && $docNo !== '-' && $docNo !== ''): ?>
                                        <a class="fw-semibold text-decoration-none" href="<?= e(APP_URL . '/pages/' . $docDir . '/bookings/detail.php?id=' . $bidRow) ?>"><?= e($docNo) ?></a>
                                    <?php else: ?>
                                        <?= e($docNo !== '' ? $docNo : '-') ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="small fw-medium"><?= e((string) ($r['route_label'] ?? '-')) ?></div>
                                    <?php if (!empty($r['passenger_name'])): ?>
                                        <div class="text-muted" style="font-size:.73rem;"><i class="bi bi-person me-1"></i><?= e((string) $r['passenger_name']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php $done = $r['ended_at'] !== null; ?>
                                    <span class="badge text-bg-<?= $done ? 'success' : 'warning' ?>">
                                        <?= e(dispatch_status_label($r['ended_at'])) ?>
                                    </span>
                                </td>
                                <td class="text-end text-nowrap"><?= e(dispatch_duration_label(dispatch_duration($r['started_at'], $r['ended_at']))) ?></td>
                                <td class="text-end text-nowrap">
                                    <?php if ($tkTot > 0.01): ?>
                                        <div class="fw-semibold small"><?= e(rupiah($tkTot)) ?></div>
                                        <?php if ($tkUnp <= 0.01): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:.66rem;">Lunas</span>
                                        <?php elseif ($tkRdy > 0.01): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:.66rem;">Siap Cair</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size:.66rem;">Estimasi</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted small">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-muted small"><?= e((string) ($r['reason'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$det): ?>
                            <tr><td colspan="10" class="text-center text-muted py-3">Tidak ada penugasan pada periode atau pencarian ini.</td></tr>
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

        <div class="tab-pane fade<?= $activeTab === 'unassigned' ? ' show active' : '' ?>" id="dsp-tab-unassigned" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <span class="fw-semibold">Booking Aktif Belum Ditugaskan / Perlu Dispatch</span>
                        <div class="small text-muted">Menampilkan booking berstatus aktif (bukan selesai/batal) dalam periode yang belum memiliki sopir atau armada.</div>
                    </div>
                    <a class="btn btn-outline-primary btn-sm" href="<?= e(APP_URL) ?>/pages/dispatch/calendar.php">
                        <i class="bi bi-calendar3 me-1"></i>Buka Kalender Operasional
                    </a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Tanggal &amp; Jam</th>
                            <th>Jenis</th>
                            <th>No. Dokumen</th>
                            <th>Rute / Paket</th>
                            <th>Pelanggan</th>
                            <th>Status Booking</th>
                            <th>Kekurangan Dispatch</th>
                            <th class="text-end">Aksi</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($unassignedAll as $ur):
                            $btRow  = (string) ($ur['booking_type'] ?? 'travel');
                            $btLbl  = $btLabelMap[$btRow] ?? 'Travel';
                            $btCls  = match ($btRow) { 'rental' => 'bg-success-subtle text-success border border-success-subtle', 'tour' => 'bg-info-subtle text-info-emphasis border border-info-subtle', default => 'bg-primary-subtle text-primary border border-primary-subtle' };
                            $docDir = $btDirMap[$btRow] ?? 'travel';
                            $bidRow = (int) ($ur['booking_id'] ?? 0);
                            $tDisp  = trim((string) ($ur['trip_date'] ?? ''));
                            $tDate  = $tDisp !== '' ? date('d/m/Y', strtotime($tDisp)) : '-';
                            $tTime  = trim((string) ($ur['trip_time'] ?? '')) !== '' ? substr((string) $ur['trip_time'], 0, 5) : '';
                        ?>
                            <tr>
                                <td class="text-nowrap"><?= e($tDate . ($tTime !== '' ? ' ' . $tTime : '')) ?></td>
                                <td><span class="badge <?= e($btCls) ?>"><?= e($btLbl) ?></span></td>
                                <td class="text-nowrap">
                                    <a class="fw-semibold text-decoration-none" href="<?= e(APP_URL . '/pages/' . $docDir . '/bookings/detail.php?id=' . $bidRow) ?>">
                                        <?= e((string) ($ur['document_number'] ?: ('#' . $bidRow))) ?>
                                    </a>
                                </td>
                                <td><?= e((string) ($ur['route_label'] ?? '-')) ?></td>
                                <td><?= e((string) ($ur['passenger_name'] ?: '-')) ?></td>
                                <td><span class="badge bg-light text-secondary border"><?= e((string) ($ur['booking_status_label'] ?? '-')) ?></span></td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php if (!empty($ur['missing_driver'])): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Belum Ada Sopir</span>
                                        <?php endif; ?>
                                        <?php if (!empty($ur['missing_vehicle']) && $btRow !== 'tour'): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Belum Ada Armada</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="text-end text-nowrap">
                                    <a class="btn btn-sm btn-outline-primary py-0 px-2" href="<?= e(APP_URL . '/pages/' . $docDir . '/bookings/detail.php?id=' . $bidRow) ?>">
                                        <i class="bi bi-box-arrow-up-right me-1"></i>Tugaskan
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$unassignedAll): ?>
                            <tr><td colspan="8" class="text-center text-muted py-3"><i class="bi bi-check-circle text-success me-1"></i>Semua booking aktif pada periode ini sudah memiliki penugasan lengkap.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'idle' ? ' show active' : '' ?>" id="dsp-tab-idle" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <span class="fw-semibold">Driver Aktif Belum Bertugas (Idle)</span>
                        <div class="small text-muted">Karyawan berjabatan Driver/Sopir dengan status <code>aktif</code> yang memiliki 0 penugasan pada periode <?= e(tanggal_indo($f['from'])) ?> – <?= e(tanggal_indo($f['to'])) ?>.</div>
                    </div>
                    <span class="badge bg-light text-secondary border"><?= number_format($idleCnt, 0, ',', '.') ?> driver tersedia</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Driver</th>
                            <th>Kode</th>
                            <th>Tipe Kru</th>
                            <th>No. Telepon / WA</th>
                            <th>Status SIM</th>
                            <th>Tugas Terakhir</th>
                            <th class="text-end">Aksi</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($idleDriversAll as $ir):
                            $simSt  = (string) ($ir['sim_alert'] ?? 'none');
                            $simLbl = (string) ($ir['sim_label'] ?? 'Belum Diisi');
                            $simCls = match ($simSt) {
                                'expired' => 'bg-danger-subtle text-danger border border-danger-subtle',
                                'warning' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                                'ok'      => 'bg-success-subtle text-success border border-success-subtle',
                                default   => 'bg-light text-secondary border',
                            };
                            $lastAt = trim((string) ($ir['last_assigned_at'] ?? ''));
                            $irP62  = (string) ($ir['phone_62'] ?? '');
                        ?>
                            <tr>
                                <td>
                                    <div class="fw-medium"><?= e((string) $ir['name']) ?></div>
                                    <div class="text-muted small"><?= e((string) ($ir['job_position'] ?: ($ir['job_title'] ?: 'Driver'))) ?></div>
                                </td>
                                <td class="text-muted small"><?= e((string) ($ir['code'] ?: '-')) ?></td>
                                <td>
                                    <?php if (($ir['employment_type'] ?? 'Internal') === 'Eksternal'): ?>
                                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Mitra / Eksternal</span>
                                    <?php else: ?>
                                        <span class="badge bg-light text-secondary border">Internal</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap"><?= e((string) ($ir['phone_number'] ?: '-')) ?></td>
                                <td>
                                    <span class="badge <?= e($simCls) ?>"><?= e($simLbl) ?></span>
                                    <?php if (!empty($ir['sim_due']) && $ir['sim_due'] !== '0000-00-00'): ?>
                                        <div class="text-muted" style="font-size:.72rem;">s/d <?= e(date('d/m/Y', strtotime((string) $ir['sim_due']))) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap text-muted small"><?= e($lastAt !== '' ? dispatch_when($lastAt) : 'Belum pernah') ?></td>
                                <td class="text-end text-nowrap">
                                    <div class="d-inline-flex gap-1">
                                        <?php if ($irP62 !== ''): ?>
                                            <a class="btn btn-sm btn-outline-success py-0 px-2" href="https://wa.me/<?= e($irP62) ?>" target="_blank" rel="noopener" title="Hubungi via WhatsApp">
                                                <i class="bi bi-whatsapp me-1"></i>WA
                                            </a>
                                        <?php endif; ?>
                                        <a class="btn btn-sm btn-outline-secondary py-0 px-2" href="<?= e(APP_URL) ?>/pages/employees/detail.php?id=<?= (int) $ir['id'] ?>">
                                            <i class="bi bi-person-lines-fill"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$idleDriversAll): ?>
                            <tr><td colspan="7" class="text-center text-muted py-3">Seluruh driver aktif sudah mendapat penugasan pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>

<!-- Modal Rincian Komisi per Trip & Pilih Baris Cair -->
<div class="modal fade" id="dspCommDetailModal" tabindex="-1" aria-labelledby="dspCommDetailModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-0" id="dspCommDetailModalLabel">Rincian Komisi Trip Driver</h5>
                    <div class="small text-muted" id="dspCommModalSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 p-2 rounded border bg-body-tertiary">
                    <div class="d-flex flex-wrap gap-3 small">
                        <div>Hak Komisi: <strong id="dspCommSumTotal">Rp 0</strong></div>
                        <div>Sudah Dibayar: <strong class="text-success" id="dspCommSumPaid">Rp 0</strong></div>
                        <div>Siap Cair: <strong class="text-danger" id="dspCommSumReady">Rp 0</strong></div>
                        <div>Estimasi: <strong class="text-warning-emphasis" id="dspCommSumPending">Rp 0</strong></div>
                    </div>
                    <div class="d-flex flex-wrap gap-1">
                        <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" id="dspBtnSelectReady">Pilih Siap Cair</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" id="dspBtnSelectAllUnpaid">Pilih Semua Belum Cair</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" id="dspBtnClearSelect">Kosongkan</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width:36px;" class="text-center"><i class="bi bi-check2-square"></i></th>
                                <th>Tanggal</th>
                                <th>No. Dokumen</th>
                                <th>Rute / Paket &amp; Pelanggan</th>
                                <th>Peran</th>
                                <th>Status Trip</th>
                                <th>Status Cair</th>
                                <th class="text-end">Nominal</th>
                            </tr>
                        </thead>
                        <tbody id="dspCommModalBody"></tbody>
                    </table>
                </div>

                <div class="mt-2 pt-2 border-top small text-muted">
                    Rekening Transfer: <strong id="dspCommBankInfo">-</strong>
                </div>
            </div>
            <div class="modal-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-secondary btn-sm" id="dspCommSlipBtn" href="#" target="_blank">
                        <i class="bi bi-file-earmark-pdf text-danger me-1"></i>Cetak Slip PDF
                    </a>
                    <a class="btn btn-outline-success btn-sm" id="dspCommWaBtn" href="#" target="_blank" rel="noopener">
                        <i class="bi bi-whatsapp me-1"></i>Kirim Rekap WA
                    </a>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="dspCommCopyWaBtn">
                        <i class="bi bi-clipboard me-1"></i>Salin Teks WA
                    </button>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
                    <div class="small me-1">
                        Terpilih (<strong id="dspCommSelCount">0</strong> trip):
                        <strong class="text-danger ms-1" id="dspCommSelTotal">Rp 0</strong>
                    </div>
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Tutup</button>
                    <a class="btn btn-danger btn-sm disabled" id="dspCommPaySelectedBtn" href="#">
                        <i class="bi bi-cash-coin me-1"></i>Cairkan Terpilih
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script>
(function () {
  var activeTabInput = document.getElementById('dspActiveTabInput');
  var tabButtons     = document.querySelectorAll('#dspReportTabs [data-dsp-tab]');
  var barPayload     = <?= json_encode($chartBarPayload, JSON_UNESCAPED_UNICODE) ?>;
  var barMode        = <?= json_encode($chartBarMode) ?>;
  var commPieData    = {
    paid:    <?= json_encode(round($paidKom, 2)) ?>,
    ready:   <?= json_encode(round($readyKom, 2)) ?>,
    pending: <?= json_encode(round($pendingKom, 2)) ?>
  };
  var commByEmp      = <?= json_encode($commPayloadByEmp, JSON_UNESCAPED_UNICODE) ?>;
  var cashBaseUrl    = <?= json_encode(APP_URL . '/pages/finance/cash/index.php', JSON_UNESCAPED_UNICODE) ?>;

  var barChart = null;
  var pieChart = null;

  function fmtRupiah(n) {
    return 'Rp ' + Math.round(Number(n || 0)).toLocaleString('id-ID');
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function markChartReady(canvasEl) {
    var st = canvasEl && canvasEl.closest ? canvasEl.closest('.vst-chart-stage') : null;
    if (st) st.classList.add('is-ready');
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
      grid: dark ? 'rgba(255,255,255,0.09)' : 'rgba(0,0,0,0.08)',
      surface: (cs.getPropertyValue('--surface') || '').trim() || (dark ? '#1b222b' : '#ffffff')
    };
  }

  function initCharts() {
    if (typeof Chart === 'undefined') {
      markAllChartsReady();
      return;
    }
    var pal = themePalette();
    Chart.defaults.color = pal.text;
    Chart.defaults.borderColor = pal.grid;

    var barEl = document.getElementById('dspWorkloadChart');
    if (barEl && !barChart && Array.isArray(barPayload) && barPayload.length) {
      barChart = new Chart(barEl, {
        type: 'bar',
        data: {
          labels: barPayload.map(function (r) { return r.name; }),
          datasets: barMode === 'assignments' ? [
            {
              label: 'Selesai',
              data: barPayload.map(function (r) { return Number(r.selesai || 0); }),
              backgroundColor: '#198754',
              borderRadius: 4
            },
            {
              label: 'Berjalan',
              data: barPayload.map(function (r) { return Number(r.berjalan || 0); }),
              backgroundColor: '#fd7e14',
              borderRadius: 4
            }
          ] : [
            {
              label: 'Trip Komisi',
              data: barPayload.map(function (r) { return Number(r.selesai || 0); }),
              backgroundColor: '#0d6efd',
              borderRadius: 4
            }
          ]
        },
        options: {
          indexAxis: 'y',
          responsive: true,
          maintainAspectRatio: false,
          scales: {
            x: { stacked: true, beginAtZero: true, ticks: { precision: 0, color: pal.text }, grid: { color: pal.grid } },
            y: { stacked: true, ticks: { color: pal.text }, grid: { display: false } }
          },
          plugins: {
            legend: { position: 'bottom', labels: { color: pal.text, boxWidth: 12 } }
          }
        }
      });
      markChartReady(barEl);
    }

    var pieEl = document.getElementById('dspCommDoughnutChart');
    var totalPie = (commPieData.paid || 0) + (commPieData.ready || 0) + (commPieData.pending || 0);
    if (pieEl && !pieChart && totalPie > 0) {
      pieChart = new Chart(pieEl, {
        type: 'doughnut',
        data: {
          labels: ['Sudah Dibayar', 'Siap Cair (Selesai)', 'Estimasi (Belum Selesai)'],
          datasets: [{
            data: [commPieData.paid || 0, commPieData.ready || 0, commPieData.pending || 0],
            backgroundColor: ['#198754', '#dc3545', '#ffc107'],
            borderColor: pal.surface,
            borderWidth: 2
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { position: 'bottom', labels: { color: pal.text, boxWidth: 12 } },
            tooltip: {
              callbacks: {
                label: function (ctx) { return ctx.label + ': ' + fmtRupiah(ctx.parsed || 0); }
              }
            }
          }
        }
      });
      markChartReady(pieEl);
    }
    markAllChartsReady();
  }

  function applyChartTheme() {
    var pal = themePalette();
    Chart.defaults.color = pal.text;
    Chart.defaults.borderColor = pal.grid;
    if (barChart) {
      barChart.options.scales.x.ticks.color = pal.text;
      barChart.options.scales.x.grid.color  = pal.grid;
      barChart.options.scales.y.ticks.color = pal.text;
      barChart.options.plugins.legend.labels.color = pal.text;
      barChart.update('none');
    }
    if (pieChart) {
      pieChart.options.plugins.legend.labels.color = pal.text;
      if (pieChart.data.datasets[0]) {
        pieChart.data.datasets[0].borderColor = pal.surface;
      }
      pieChart.update('none');
    }
  }

  tabButtons.forEach(function (btn) {
    btn.addEventListener('shown.bs.tab', function () {
      var t = btn.getAttribute('data-dsp-tab') || 'workload';
      if (activeTabInput) activeTabInput.value = t;
      try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', t);
        window.history.replaceState(null, '', u.toString());
      } catch (e) {}
      if (t === 'workload') {
        if (barChart) barChart.resize();
        if (pieChart) pieChart.resize();
      }
    });
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initCharts);
  } else {
    initCharts();
  }
  new MutationObserver(function () { applyChartTheme(); })
    .observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });

  // Modal Rincian Komisi per Trip
  var modalEl        = document.getElementById('dspCommDetailModal');
  var modalBody      = document.getElementById('dspCommModalBody');
  var modalTitle     = document.getElementById('dspCommDetailModalLabel');
  var modalSub       = document.getElementById('dspCommModalSub');
  var sumTotalEl     = document.getElementById('dspCommSumTotal');
  var sumPaidEl      = document.getElementById('dspCommSumPaid');
  var sumReadyEl     = document.getElementById('dspCommSumReady');
  var sumPendingEl   = document.getElementById('dspCommSumPending');
  var bankInfoEl     = document.getElementById('dspCommBankInfo');
  var selCountEl     = document.getElementById('dspCommSelCount');
  var selTotalEl     = document.getElementById('dspCommSelTotal');
  var slipBtn        = document.getElementById('dspCommSlipBtn');
  var waBtn          = document.getElementById('dspCommWaBtn');
  var copyWaBtn      = document.getElementById('dspCommCopyWaBtn');
  var paySelBtn      = document.getElementById('dspCommPaySelectedBtn');
  var btnSelReady    = document.getElementById('dspBtnSelectReady');
  var btnSelAllUnp   = document.getElementById('dspBtnSelectAllUnpaid');
  var btnClearSel    = document.getElementById('dspBtnClearSelect');
  var currentEmpData = null;

  function syncSelectedSummary() {
    if (!modalBody || !currentEmpData) return;
    var checks = modalBody.querySelectorAll('input.dsp-cost-chk:checked');
    var ids    = [];
    var sum    = 0;
    checks.forEach(function (chk) {
      var id  = Number(chk.value || 0);
      var amt = Number(chk.getAttribute('data-amount') || 0);
      if (id > 0) {
        ids.push(id);
        sum += amt;
      }
    });
    if (selCountEl) selCountEl.textContent = String(ids.length);
    if (selTotalEl) selTotalEl.textContent = fmtRupiah(sum);
    if (paySelBtn) {
      if (currentEmpData.can_pay && ids.length > 0 && currentEmpData.pay_base_url) {
        paySelBtn.classList.remove('disabled');
        paySelBtn.setAttribute('href', currentEmpData.pay_base_url + '&cost_ids=' + encodeURIComponent(ids.join(',')));
      } else {
        paySelBtn.classList.add('disabled');
        paySelBtn.setAttribute('href', '#');
      }
    }
    if (slipBtn && currentEmpData.slip_url) {
      slipBtn.setAttribute('href', currentEmpData.slip_url);
    }
  }

  function openCommModal(empId) {
    var emp = commByEmp && commByEmp[String(empId)] ? commByEmp[String(empId)] : null;
    if (!emp || !modalEl || !modalBody) return;
    currentEmpData = emp;

    if (modalTitle) modalTitle.textContent = 'Rincian Komisi — ' + emp.name;
    if (modalSub) {
      modalSub.textContent = (emp.code || '-') + ' · ' + (emp.employment_type === 'Eksternal' ? 'Mitra / Eksternal' : 'Internal') +
        (emp.phone_number ? ' · ' + emp.phone_number : '');
    }
    if (sumTotalEl) sumTotalEl.textContent     = emp.total_fmt;
    if (sumPaidEl) sumPaidEl.textContent       = emp.paid_fmt;
    if (sumReadyEl) sumReadyEl.textContent     = emp.ready_fmt;
    if (sumPendingEl) sumPendingEl.textContent = emp.pending_fmt;
    if (bankInfoEl) bankInfoEl.textContent     = emp.bank_label || '-';

    if (waBtn) {
      if (emp.wa_url) {
        waBtn.classList.remove('disabled');
        waBtn.setAttribute('href', emp.wa_url);
      } else {
        waBtn.classList.add('disabled');
        waBtn.setAttribute('href', '#');
      }
    }
    if (paySelBtn) {
      paySelBtn.style.display = emp.can_pay ? '' : 'none';
    }

    var html = '';
    if (Array.isArray(emp.rows) && emp.rows.length) {
      emp.rows.forEach(function (rw) {
        var docHtml = rw.detail_url
          ? '<a class="fw-semibold text-decoration-none" href="' + esc(rw.detail_url) + '">' + esc(rw.document_number) + '</a>'
          : '<span class="fw-semibold">' + esc(rw.document_number) + '</span>';

        var cairBadge = '';
        if (rw.is_paid) {
          var cashHref = cashBaseUrl + '?q=' + encodeURIComponent('#' + (rw.cash_tx_id || ''));
          cairBadge = '<span class="badge bg-success-subtle text-success border border-success-subtle">Lunas</span>' +
            (rw.cash_date ? '<div class="text-muted" style="font-size:.7rem;">' + esc(rw.cash_date) + '</div>' : '');
        } else if (rw.is_ready) {
          cairBadge = '<span class="badge bg-danger-subtle text-danger border border-danger-subtle">Siap Cair</span>';
        } else {
          cairBadge = '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Estimasi (Belum Selesai)</span>';
        }

        var chkCell = rw.is_paid
          ? '<i class="bi bi-lock-fill text-success" title="Sudah lunas"></i>'
          : '<input type="checkbox" class="form-check-input dsp-cost-chk" value="' + esc(rw.id) + '" data-amount="' + esc(rw.amount) + '" data-ready="' + (rw.is_ready ? '1' : '0') + '"' + (rw.is_ready ? ' checked' : '') + '>';

        html += '<tr>' +
          '<td class="text-center">' + chkCell + '</td>' +
          '<td class="text-nowrap">' + esc(rw.trip_date) + '</td>' +
          '<td class="text-nowrap">' + docHtml + '<div class="text-muted" style="font-size:.72rem;">' + esc(rw.booking_label) + '</div></td>' +
          '<td><div class="small fw-medium">' + esc(rw.route_label) + '</div>' + (rw.passenger_name ? '<div class="text-muted" style="font-size:.72rem;">' + esc(rw.passenger_name) + '</div>' : '') + '</td>' +
          '<td>' + esc(rw.cost_type) + '</td>' +
          '<td><span class="badge bg-light text-secondary border">' + esc(rw.booking_status_label) + '</span></td>' +
          '<td>' + cairBadge + '</td>' +
          '<td class="text-end fw-semibold text-nowrap">' + esc(rw.amount_fmt) + '</td>' +
          '</tr>';
      });
    } else {
      html = '<tr><td colspan="8" class="text-center text-muted py-3">Tidak ada rincian baris komisi.</td></tr>';
    }
    modalBody.innerHTML = html;
    syncSelectedSummary();

    if (window.bootstrap && window.bootstrap.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
  }

  document.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('[data-dsp-detail-emp]') : null;
    if (btn) {
      openCommModal(btn.getAttribute('data-dsp-detail-emp'));
    }
  });

  if (modalBody) {
    modalBody.addEventListener('change', function (ev) {
      if (ev.target && ev.target.classList && ev.target.classList.contains('dsp-cost-chk')) {
        syncSelectedSummary();
      }
    });
  }
  if (btnSelReady && modalBody) {
    btnSelReady.addEventListener('click', function () {
      modalBody.querySelectorAll('input.dsp-cost-chk').forEach(function (chk) {
        chk.checked = chk.getAttribute('data-ready') === '1';
      });
      syncSelectedSummary();
    });
  }
  if (btnSelAllUnp && modalBody) {
    btnSelAllUnp.addEventListener('click', function () {
      modalBody.querySelectorAll('input.dsp-cost-chk').forEach(function (chk) {
        chk.checked = true;
      });
      syncSelectedSummary();
    });
  }
  if (btnClearSel && modalBody) {
    btnClearSel.addEventListener('click', function () {
      modalBody.querySelectorAll('input.dsp-cost-chk').forEach(function (chk) {
        chk.checked = false;
      });
      syncSelectedSummary();
    });
  }
  if (copyWaBtn) {
    copyWaBtn.addEventListener('click', function () {
      if (!currentEmpData || !currentEmpData.wa_text) return;
      var txt = currentEmpData.wa_text;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(txt).then(function () {
          var orig = copyWaBtn.innerHTML;
          copyWaBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Tersalin';
          setTimeout(function () { copyWaBtn.innerHTML = orig; }, 1600);
        });
      }
    });
  }
})();
</script>
