<?php
/**
 * Laporan Keuangan: 4 tab analisis (Ringkasan & Laba Rugi, Biaya & Pengeluaran,
 * Rekap Harian, Piutang & Tagihan), filter multi-select, aging piutang + paginasi,
 * serta Lock Periode (Tutup Buku Bulanan).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('finance.view'); // laporan keuangan memuat pendapatan/biaya/laba — perlu izin Keuangan
require_once __DIR__ . '/_finance_query.php';

$f = fin_report_filter($_GET);
$activeTab = (string) ($_GET['tab'] ?? 'summary');
if (!in_array($activeTab, ['summary', 'expenses', 'daily', 'receivables'], true)) {
    $activeTab = 'summary';
}
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = (int) ($_GET['per_page'] ?? 50);
if (!in_array($perPage, [25, 50, 100, 250], true)) {
    $perPage = 50;
}

$data    = fin_all($f, null);
$rev     = $data['revenue'];
$costs   = $data['cost_types'];
$ct      = fin_cost_totals($costs);
$expCats = $data['expense_categories'] ?? [];
$expCt   = fin_expense_category_totals($expCats);
$netSum  = $data['net_summary'] ?? [
    'revenue_total'   => (float) $rev['total'],
    'trip_cost'       => (float) $data['cost_total'],
    'gross_profit'    => (float) $data['gross_profit'],
    'in_other'        => 0.0,
    'out_operating'   => 0.0,
    'out_commission'  => 0.0,
    'net_profit'      => (float) ($data['net_profit'] ?? $data['gross_profit']),
    'net_margin_pct'  => 0.0,
];
$allUnpaid = $data['unpaid'] ?? [];
$ut        = fin_unpaid_totals($allUnpaid);
$aging     = fin_unpaid_aging($allUnpaid);
$pgUnpaid  = paginate(count($allUnpaid), $page, $perPage);
$unpaid    = array_slice($allUnpaid, $pgUnpaid['offset'], $pgUnpaid['per_page']);
$pageUt    = fin_unpaid_totals($unpaid);

$mo    = $data['monthly'];
$daily = $data['daily'] ?? [];
$dt    = fin_daily_totals($daily);
$cash  = $data['cash'] ?? ['in_total' => 0, 'in_booking' => 0, 'in_other' => 0, 'out_total' => 0, 'out_payroll' => 0, 'out_commission' => 0, 'out_operating' => 0, 'out_other' => 0, 'net_cash_flow' => 0];

$revTotal = (float) ($rev['total'] ?? 0);
$revPaid  = (float) ($rev['paid'] ?? 0);
$payPct   = $revTotal > 0 ? round(($revPaid * 100) / $revTotal, 1) : 0.0;
$unpCnt   = count($allUnpaid);

$cards = [
    [
        'Laba Bersih Ops',
        rupiah((float) $netSum['net_profit']),
        'Margin bersih ' . number_format((float) $netSum['net_margin_pct'], 1, ',', '.') . '%',
        $netSum['net_profit'] >= 0 ? 'success' : 'danger',
        'award',
    ],
    [
        'Pendapatan Booking',
        rupiah($revTotal),
        'Terbayar ' . number_format($payPct, 1, ',', '.') . '% · Laba kotor ' . rupiah((float) $data['gross_profit']),
        'primary',
        'cash-stack',
    ],
    [
        'Arus Kas Bersih',
        rupiah((float) $cash['net_cash_flow']),
        'Masuk ' . rupiah((float) $cash['in_total']) . ' · Keluar ' . rupiah((float) $cash['out_total']),
        $cash['net_cash_flow'] >= 0 ? 'info' : 'danger',
        'wallet2',
    ],
    [
        'Sisa Piutang',
        rupiah((float) $ut['outstanding']),
        $unpCnt > 0 ? ($unpCnt . ' tagihan belum lunas') : 'Semua terbayar lunas',
        $ut['outstanding'] > 0 ? 'warning' : 'success',
        'hourglass-split',
    ],
];

$activeFilterCount = (
    ($f['from'] !== date('Y-m-01') || $f['to'] !== date('Y-m-t') ? 1 : 0)
    + (!empty($f['booking_types']) ? 1 : 0)
    + (!empty($f['category_ids']) ? 1 : 0)
    + (is_super_admin() && !empty($f['filter_company_id']) ? 1 : 0)
);
$isFiltered = $activeFilterCount > 0;

$pgParams = report_query_params($f, ['from' => $f['from'], 'to' => $f['to'], 'tab' => $activeTab]);
$pgQuery  = http_build_query($pgParams);

$header_actions = report_header_actions('pages/reports/finance_export.php', $f);
require_once __DIR__ . '/../../includes/finance_sync.php';
$lockCid = is_super_admin()
    ? ((int) ($f['filter_company_id'] ?? 0) ?: (int) (active_company_id() ?? 0))
    : (int) (active_company_id() ?? 0);
if ($lockCid <= 0 && !empty($f['company_ids'])) {
    $lockCid = (int) $f['company_ids'][0];
}
$lockInfo       = $lockCid > 0 ? finance_lock_info($lockCid) : ['lock_date' => '', 'lock_note' => '', 'lock_by' => '', 'lock_at' => ''];
$isPeriodLocked = ($lockInfo['lock_date'] ?? '') !== '';
$lastMonthEnd   = date('Y-m-t', strtotime('first day of last month'));
$defaultLockDt  = $isPeriodLocked ? (string) $lockInfo['lock_date'] : $lastMonthEnd;
$returnFinUrl   = 'pages/reports/finance.php?' . http_build_query($pgParams);

// Grafik tren utama: bulanan jika >= 2 bulan, otomatis ke harian untuk periode 1 bulan
$useDailyTrend = count($mo['labels']) < 2 && count($daily) > 0;
if ($useDailyTrend) {
    $trendCfg = [
        'mode'    => 'daily',
        'type'    => 'bar',
        'labels'  => array_map(static fn (array $r): string => tanggal_indo((string) $r['date']), $daily),
        's1Label' => 'Omzet Booking',
        's1Data'  => array_map(static fn (array $r): float => (float) ($r['booking_total'] ?? 0), $daily),
        's2Label' => 'Kas Masuk',
        's2Data'  => array_map(static fn (array $r): float => (float) ($r['in_total'] ?? 0), $daily),
        's3Label' => 'Kas Keluar',
        's3Data'  => array_map(static fn (array $r): float => (float) ($r['out_total'] ?? 0), $daily),
    ];
} else {
    $trendCfg = [
        'mode'    => 'monthly',
        'type'    => 'line',
        'labels'  => $mo['labels'],
        's1Label' => 'Pendapatan',
        's1Data'  => $mo['revenue'],
        's2Label' => 'Terbayar',
        's2Data'  => $mo['paid'],
        's3Label' => 'Biaya Trip',
        's3Data'  => $mo['cost'],
    ];
}

$active = 'reports';
$title  = 'Laporan Keuangan';
require __DIR__ . '/../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Laporan Keuangan',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => null, 'Keuangan' => null],
        [['text' => tanggal_indo($f['from']) . ' – ' . tanggal_indo($f['to']), 'class' => 'bg-light text-secondary border']],
        $header_actions
    ) ?>

    <?php if ($lockCid > 0 && (can('finance.manage') || $isPeriodLocked)): ?>
    <div class="alert <?= $isPeriodLocked ? 'alert-warning' : 'alert-light border' ?> d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 px-3 mb-3 small">
        <div class="d-flex align-items-center gap-2">
            <i class="bi <?= $isPeriodLocked ? 'bi-lock-fill text-warning' : 'bi-unlock text-secondary' ?> fs-6"></i>
            <div>
                <?php if ($isPeriodLocked): ?>
                    <strong>Tutup Buku Bulanan Aktif:</strong> Transaksi kas, pengeluaran/pemasukan, dan booking dengan tanggal efektif &le; <strong><?= e(tanggal_indo($lockInfo['lock_date'])) ?></strong> terkunci (hanya baca/export).
                    <?php if (!empty($lockInfo['lock_note'])): ?>
                        <span class="text-muted ms-1">(<?= e($lockInfo['lock_note']) ?>)</span>
                    <?php endif; ?>
                <?php else: ?>
                    <strong>Tutup Buku Bulanan:</strong> Periode belum dikunci — seluruh tanggal transaksi masih terbuka untuk edit/hapus.
                <?php endif; ?>
            </div>
        </div>
        <?php if (can('finance.manage')): ?>
            <button type="button" id="btnPeriodLock"
                    class="btn btn-sm <?= $isPeriodLocked ? 'btn-warning' : 'btn-outline-secondary' ?> text-nowrap"
                    data-bs-toggle="modal" data-bs-target="#modalPeriodLock">
                <i class="bi <?= $isPeriodLocked ? 'bi-sliders' : 'bi-lock' ?> me-1"></i><?= $isPeriodLocked ? 'Kelola Tutup Buku' : 'Tutup Buku' ?>
            </button>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <button type="button"
                    class="btn btn-outline-secondary btn-sm d-flex d-md-none align-items-center justify-content-between w-100"
                    data-bs-toggle="collapse"
                    data-bs-target="#finFilterCollapse"
                    aria-expanded="false"
                    aria-controls="finFilterCollapse">
                <span class="d-inline-flex align-items-center gap-2">
                    <i class="bi bi-funnel"></i>
                    <span>Filter &amp; Periode</span>
                    <?php if ($activeFilterCount > 0): ?>
                        <span class="badge bg-primary rounded-pill"><?= $activeFilterCount ?></span>
                    <?php endif; ?>
                </span>
                <i class="bi bi-chevron-down bk-filter-chevron"></i>
            </button>
            <div class="collapse d-md-block pt-2 pt-md-0" id="finFilterCollapse">
            <form class="row g-2 align-items-end erp-filter-bar erp-filter-bar-multi" method="get" id="finFilterForm">
                <input type="hidden" name="tab" id="finActiveTabInput" value="<?= e($activeTab) ?>">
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
                <?= report_category_filter_col($f, true) ?>
                <?= ui_filter_actions(APP_URL . '/pages/reports/finance.php', $isFiltered) ?>
            </form>
            <?= report_preset_pills_html('pages/reports/finance.php', $f, $activeTab) ?>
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

    <ul class="nav nav-tabs mb-3 bk-report-tabs" id="finReportTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'summary' ? ' active' : '' ?>" id="fin-tab-summary-btn" data-bs-toggle="tab" data-bs-target="#fin-tab-summary" data-fin-tab="summary" type="button" role="tab">
                <i class="bi bi-calculator me-1"></i>Ringkasan &amp; Laba Rugi
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'expenses' ? ' active' : '' ?>" id="fin-tab-expenses-btn" data-bs-toggle="tab" data-bs-target="#fin-tab-expenses" data-fin-tab="expenses" type="button" role="tab">
                <i class="bi bi-tags me-1"></i>Biaya &amp; Pengeluaran
                <span class="badge bg-light text-secondary border ms-1"><?= count($expCats) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'daily' ? ' active' : '' ?>" id="fin-tab-daily-btn" data-bs-toggle="tab" data-bs-target="#fin-tab-daily" data-fin-tab="daily" type="button" role="tab">
                <i class="bi bi-calendar3 me-1"></i>Rekap Harian
                <span class="badge bg-light text-secondary border ms-1"><?= count($daily) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'receivables' ? ' active' : '' ?>" id="fin-tab-receivables-btn" data-bs-toggle="tab" data-bs-target="#fin-tab-receivables" data-fin-tab="receivables" type="button" role="tab">
                <i class="bi bi-hourglass-split me-1"></i>Piutang &amp; Tagihan
                <span class="badge <?= $unpCnt > 0 ? 'bg-warning-subtle text-warning-emphasis border' : 'bg-light text-secondary border' ?> ms-1"><?= number_format($unpCnt, 0, ',', '.') ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="finReportTabContent">
        <div class="tab-pane fade<?= $activeTab === 'summary' ? ' show active' : '' ?>" id="fin-tab-summary" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3" id="laba-bersih-operasional">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-calculator me-1 text-primary"></i>Ringkasan Laba Bersih Operasional</span>
                    <span class="badge <?= $netSum['net_profit'] >= 0 ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">
                        Margin Bersih <?= e(number_format((float) $netSum['net_margin_pct'], 1, ',', '.')) ?>%
                    </span>
                </div>
                <div class="card-body py-2">
                    <div class="row g-2 align-items-center text-center text-md-start">
                        <div class="col-6 col-lg-2">
                            <div class="small text-muted">Pendapatan Booking</div>
                            <div class="fw-semibold text-primary"><?= e(rupiah((float) $netSum['revenue_total'])) ?></div>
                        </div>
                        <div class="col-6 col-lg-2">
                            <div class="small text-muted">− Biaya Trip</div>
                            <div class="fw-semibold text-warning-emphasis"><?= e(rupiah((float) $netSum['trip_cost'])) ?></div>
                        </div>
                        <div class="col-6 col-lg-2">
                            <div class="small text-muted">= Laba Kotor Trip</div>
                            <div class="fw-semibold"><?= e(rupiah((float) $netSum['gross_profit'])) ?></div>
                        </div>
                        <div class="col-6 col-lg-2">
                            <div class="small text-muted">+ Pemasukan Kas Lain</div>
                            <div class="fw-semibold text-success"><?= e(rupiah((float) $netSum['in_other'])) ?></div>
                        </div>
                        <div class="col-6 col-lg-2">
                            <div class="small text-muted">− Pengeluaran Kas Ops</div>
                            <div class="fw-semibold text-danger"><?= e(rupiah((float) $netSum['out_operating'])) ?></div>
                        </div>
                        <div class="col-6 col-lg-2">
                            <div class="small text-muted">= Laba Bersih Ops</div>
                            <div class="fs-6 fw-bold text-<?= $netSum['net_profit'] >= 0 ? 'success' : 'danger' ?>"><?= e(rupiah((float) $netSum['net_profit'])) ?></div>
                        </div>
                    </div>
                    <?php
                    $tripSyncedAmt = (float) ($netSum['out_trip_synced'] ?? ($netSum['out_commission'] ?? 0));
                    if ($tripSyncedAmt > 0):
                        $syncedParts = [];
                        if ((float) ($netSum['out_commission'] ?? 0) > 0) {
                            $syncedParts[] = 'Komisi Kru ' . rupiah((float) $netSum['out_commission']);
                        }
                        if ((float) ($netSum['out_bbm'] ?? 0) > 0) {
                            $syncedParts[] = 'BBM Trip ' . rupiah((float) $netSum['out_bbm']);
                        }
                        if ((float) ($netSum['out_tour_hpp'] ?? 0) > 0) {
                            $syncedParts[] = 'HPP Wisata ' . rupiah((float) $netSum['out_tour_hpp']);
                        }
                    ?>
                    <div class="text-muted mt-2 pt-2 border-top" style="font-size:.78rem;">
                        <i class="bi bi-info-circle me-1"></i>Pengeluaran kas terkait biaya trip sebesar <strong><?= e(rupiah($tripSyncedAmt)) ?></strong><?= $syncedParts ? ' (' . e(implode(' · ', $syncedParts)) . ')' : '' ?> sudah tercermin di Biaya Trip sehingga tidak dikurangkan dua kali pada Laba Bersih Operasional.
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-wallet2 me-1 text-success"></i>Arus Kas Nyata (Buku Kas)</span>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-outline-success btn-sm py-0 px-2" href="<?= e(APP_URL) ?>/pages/finance/incomes/index.php?from=<?= e($f['from']) ?>&to=<?= e($f['to']) ?><?= is_super_admin() ? '&company_id=' . (int) ($f['filter_company_id'] ?? 0) : '' ?>">
                            Pemasukan <i class="bi bi-arrow-right-short"></i>
                        </a>
                        <a class="btn btn-outline-danger btn-sm py-0 px-2" href="<?= e(APP_URL) ?>/pages/finance/expenses/index.php?from=<?= e($f['from']) ?>&to=<?= e($f['to']) ?><?= is_super_admin() ? '&company_id=' . (int) ($f['filter_company_id'] ?? 0) : '' ?>">
                            Pengeluaran <i class="bi bi-arrow-right-short"></i>
                        </a>
                        <a class="btn btn-outline-primary btn-sm py-0 px-2" href="<?= e(APP_URL) ?>/pages/finance/cash/index.php?from=<?= e($f['from']) ?>&to=<?= e($f['to']) ?><?= is_super_admin() ? '&company_id=' . (int) ($f['filter_company_id'] ?? 0) : '' ?>">
                            Buka Buku Kas <i class="bi bi-arrow-right-short"></i>
                        </a>
                    </div>
                </div>
                <div class="card-body py-2">
                    <div class="row g-3 text-center text-md-start align-items-center">
                        <div class="col-6 col-md-3">
                            <div class="small text-muted">Kas Masuk (Periode)</div>
                            <div class="fw-bold text-success"><?= e(rupiah((float) $cash['in_total'])) ?></div>
                            <div class="text-muted" style="font-size:.75rem;">Booking: <?= e(rupiah((float) $cash['in_booking'])) ?> · Lain: <?= e(rupiah((float) $cash['in_other'])) ?></div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="small text-muted">Kas Keluar (Periode)</div>
                            <div class="fw-bold text-danger"><?= e(rupiah((float) $cash['out_total'])) ?></div>
                            <div class="text-muted" style="font-size:.75rem;">
                                Operasional: <?= e(rupiah((float) ($cash['out_operating'] ?? $cash['out_other']))) ?>
                                <?php if ((float) ($cash['out_commission'] ?? 0) > 0): ?> · Komisi Kru: <?= e(rupiah((float) $cash['out_commission'])) ?><?php endif; ?>
                                <?php if ((float) ($cash['out_bbm'] ?? 0) > 0): ?> · BBM Trip: <?= e(rupiah((float) $cash['out_bbm'])) ?><?php endif; ?>
                                <?php if ((float) ($cash['out_tour_hpp'] ?? 0) > 0): ?> · HPP Wisata: <?= e(rupiah((float) $cash['out_tour_hpp'])) ?><?php endif; ?>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="small text-muted">Arus Kas Bersih</div>
                            <div class="fw-bold text-<?= $cash['net_cash_flow'] >= 0 ? 'primary' : 'danger' ?>"><?= e(rupiah((float) $cash['net_cash_flow'])) ?></div>
                            <div class="text-muted" style="font-size:.75rem;">Kas Masuk − Kas Keluar</div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="small text-muted">Piutang / Terbayar Booking</div>
                            <div class="fw-bold text-info-emphasis"><?= e(rupiah((float) $rev['receivable'])) ?></div>
                            <div class="text-muted" style="font-size:.75rem;">Terbayar <?= e(rupiah($rev['paid'])) ?> dari <?= e(rupiah($rev['total'])) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">
                        <i class="bi bi-bar-chart-line me-1 text-primary"></i>
                        <?= $useDailyTrend ? 'Tren Harian Pendapatan & Kas' : 'Tren Bulanan Pendapatan vs Biaya' ?>
                    </span>
                    <span class="small text-muted"><?= e(tanggal_indo($f['from'])) ?> – <?= e(tanggal_indo($f['to'])) ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($trendCfg['labels'])): ?>
                        <div class="text-center text-muted py-4">Belum ada transaksi pendapatan maupun biaya pada periode ini.</div>
                    <?php else: ?>
                        <div class="vst-chart-stage bk-trend-stage" data-chart-stage="finTrend">
                            <div class="vst-chart-skel" aria-hidden="true">
                                <div class="vst-chart-skel-bars">
                                    <span class="vst-skel" style="height:45%"></span>
                                    <span class="vst-skel" style="height:68%"></span>
                                    <span class="vst-skel" style="height:56%"></span>
                                    <span class="vst-skel" style="height:82%"></span>
                                    <span class="vst-skel" style="height:74%"></span>
                                    <span class="vst-skel" style="height:92%"></span>
                                </div>
                            </div>
                            <canvas id="finTrend"></canvas>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-12 col-xl-6">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white fw-semibold">Pendapatan per Jenis Booking</div>
                        <div class="card-body">
                            <?php $hasRevByType = ((float) ($rev['travel'] ?? 0) + (float) ($rev['rental'] ?? 0) + (float) ($rev['tour'] ?? 0)) > 0; ?>
                            <?php if (!$hasRevByType): ?>
                                <div class="text-center text-muted py-4">Belum ada pendapatan pada periode ini.</div>
                            <?php else: ?>
                                <div class="vst-chart-stage" data-chart-stage="finByType">
                                    <div class="vst-chart-skel" aria-hidden="true">
                                        <div class="vst-chart-skel-donut-wrap"><span class="vst-skel vst-chart-skel-donut"></span></div>
                                    </div>
                                    <canvas id="finByType" height="220"></canvas>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-xl-6">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white fw-semibold">Biaya Operasional per Jenis</div>
                        <div class="card-body">
                            <?php if (!$costs): ?>
                                <div class="text-center text-muted py-4">Tidak ada biaya pada periode ini.</div>
                            <?php else: ?>
                                <div class="vst-chart-stage" data-chart-stage="finCost">
                                    <div class="vst-chart-skel" aria-hidden="true">
                                        <div class="d-flex flex-column gap-3 my-auto">
                                            <span class="vst-skel vst-skel-line mb-0" style="width:86%;height:18px"></span>
                                            <span class="vst-skel vst-skel-line mb-0" style="width:64%;height:18px"></span>
                                            <span class="vst-skel vst-skel-line mb-0" style="width:48%;height:18px"></span>
                                        </div>
                                    </div>
                                    <canvas id="finCost" height="220"></canvas>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white fw-semibold">Pendapatan per Jenis Booking</div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead class="table-light"><tr><th>Jenis</th><th class="text-end">Pendapatan</th><th class="text-end">Terbayar</th><th class="text-end">Piutang</th></tr></thead>
                        <tbody>
                            <tr>
                                <td>Travel</td>
                                <td class="text-end"><?= e(rupiah((float) ($rev['travel'] ?? 0))) ?></td>
                                <td class="text-end text-success"><?= e(rupiah((float) ($rev['travel_paid'] ?? 0))) ?></td>
                                <td class="text-end <?= (float) ($rev['travel_receivable'] ?? 0) > 0.01 ? 'text-danger' : 'text-muted' ?>"><?= e(rupiah((float) ($rev['travel_receivable'] ?? 0))) ?></td>
                            </tr>
                            <tr>
                                <td>Rental</td>
                                <td class="text-end"><?= e(rupiah((float) ($rev['rental'] ?? 0))) ?></td>
                                <td class="text-end text-success"><?= e(rupiah((float) ($rev['rental_paid'] ?? 0))) ?></td>
                                <td class="text-end <?= (float) ($rev['rental_receivable'] ?? 0) > 0.01 ? 'text-danger' : 'text-muted' ?>"><?= e(rupiah((float) ($rev['rental_receivable'] ?? 0))) ?></td>
                            </tr>
                            <tr>
                                <td>Paket Wisata</td>
                                <td class="text-end"><?= e(rupiah((float) ($rev['tour'] ?? 0))) ?></td>
                                <td class="text-end text-success"><?= e(rupiah((float) ($rev['tour_paid'] ?? 0))) ?></td>
                                <td class="text-end <?= (float) ($rev['tour_receivable'] ?? 0) > 0.01 ? 'text-danger' : 'text-muted' ?>"><?= e(rupiah((float) ($rev['tour_receivable'] ?? 0))) ?></td>
                            </tr>
                        </tbody>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td>Total</td>
                                <td class="text-end"><?= e(rupiah((float) $rev['total'])) ?></td>
                                <td class="text-end text-success"><?= e(rupiah((float) $rev['paid'])) ?></td>
                                <td class="text-end text-danger"><?= e(rupiah((float) $rev['receivable'])) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <?php
            $catRows = $data['categories'] ?? [];
            $ftCat   = fin_category_totals($catRows);
            ?>
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Pendapatan &amp; Laba per Kategori Layanan</span>
                    <span class="small text-muted">Margin Total <?= e(number_format((float) $ftCat['margin_pct'], 1, ',', '.')) ?>%</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Kategori Layanan</th>
                            <th>Layanan</th>
                            <th class="text-end">Booking</th>
                            <th class="text-end">Pendapatan</th>
                            <th class="text-end">Terbayar</th>
                            <th class="text-end">Piutang</th>
                            <th class="text-end">Biaya Trip</th>
                            <th class="text-end">Laba Kotor</th>
                            <th class="text-end">Margin</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($catRows as $r):
                            $gpCat = (float) ($r['gross_profit'] ?? 0);
                            $catSrvCls = match ($r['booking_type'] ?? 'travel') {
                                'rental' => 'bg-success-subtle text-success border border-success-subtle',
                                'tour'   => 'bg-info-subtle text-info-emphasis border border-info-subtle',
                                default  => 'bg-primary-subtle text-primary border border-primary-subtle',
                            };
                        ?>
                            <tr>
                                <td><?= e((string) $r['category_label']) ?></td>
                                <td><span class="badge <?= e($catSrvCls) ?>"><?= e((string) $r['service_label']) ?></span></td>
                                <td class="text-end"><?= (int) $r['booking_count'] ?></td>
                                <td class="text-end"><?= e(rupiah((float) $r['revenue'])) ?></td>
                                <td class="text-end"><?= e(rupiah((float) $r['paid'])) ?></td>
                                <td class="text-end"><?= e(rupiah((float) $r['receivable'])) ?></td>
                                <td class="text-end"><?= e(rupiah((float) $r['cost'])) ?></td>
                                <td class="text-end fw-semibold <?= $gpCat >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($gpCat)) ?></td>
                                <td class="text-end"><?= e(number_format((float) $r['margin_pct'], 1, ',', '.')) ?>%</td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$catRows): ?>
                            <tr><td colspan="9" class="text-center text-muted py-3">Belum ada transaksi per kategori pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($catRows): ?>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="2">Total</td>
                                <td class="text-end"><?= (int) $ftCat['booking_count'] ?></td>
                                <td class="text-end"><?= e(rupiah((float) $ftCat['revenue'])) ?></td>
                                <td class="text-end"><?= e(rupiah((float) $ftCat['paid'])) ?></td>
                                <td class="text-end"><?= e(rupiah((float) $ftCat['receivable'])) ?></td>
                                <td class="text-end"><?= e(rupiah((float) $ftCat['cost'])) ?></td>
                                <td class="text-end <?= $ftCat['gross_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah((float) $ftCat['gross_profit'])) ?></td>
                                <td class="text-end"><?= e(number_format((float) $ftCat['margin_pct'], 1, ',', '.')) ?>%</td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'expenses' ? ' show active' : '' ?>" id="fin-tab-expenses" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center">
                    <span class="fw-semibold">Biaya Operasional Trip per Jenis</span>
                    <span class="small text-muted">Total <?= e(rupiah($ct['amount'])) ?></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr><th>Jenis Biaya</th><th class="text-end">Baris</th><th class="text-end">Jumlah</th></tr></thead>
                        <tbody>
                        <?php foreach ($costs as $r): ?>
                            <tr>
                                <td><?= e((string) $r['cost_type']) ?></td>
                                <td class="text-end"><?= (int) $r['n_lines'] ?></td>
                                <td class="text-end"><?= e(rupiah((float) $r['amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$costs): ?>
                            <tr><td colspan="3" class="text-center text-muted py-3">Tidak ada biaya pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td>Total</td>
                                <td class="text-end"><?= (int) $ct['n_lines'] ?></td>
                                <td class="text-end"><?= e(rupiah($ct['amount'])) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="row g-3 mb-3" id="pengeluaran-kas-kategori">
                <div class="col-12 col-xl-6">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <span class="fw-semibold"><i class="bi bi-tags me-1 text-danger"></i>Pengeluaran Kas per Kategori</span>
                            <span class="small text-muted">Total <?= e(rupiah($expCt['amount'])) ?> (<?= (int) $expCt['tx_count'] ?> transaksi)</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0 align-middle">
                                <thead class="table-light"><tr>
                                    <th>Kategori Pengeluaran</th>
                                    <th class="text-end">Transaksi</th>
                                    <th class="text-end">Jumlah</th>
                                    <th class="text-end">Porsi</th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($expCats as $ec):
                                    $ecCat  = (string) $ec['category'];
                                    $ecHref = APP_URL . '/pages/finance/expenses/index.php?from=' . urlencode($f['from'])
                                        . '&to=' . urlencode($f['to'])
                                        . '&category=' . urlencode($ecCat)
                                        . (is_super_admin() ? '&company_id=' . (int) ($f['filter_company_id'] ?? 0) : '');
                                ?>
                                    <tr>
                                        <td><a href="<?= e($ecHref) ?>" class="text-decoration-none fw-medium"><?= e($ecCat) ?></a></td>
                                        <td class="text-end"><?= (int) $ec['tx_count'] ?></td>
                                        <td class="text-end text-danger fw-semibold"><?= e(rupiah((float) $ec['amount'])) ?></td>
                                        <td class="text-end"><?= e(number_format((float) $ec['share_pct'], 1, ',', '.')) ?>%</td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$expCats): ?>
                                    <tr><td colspan="4" class="text-center text-muted py-3">Belum ada pengeluaran tercatat pada Buku Kas pada periode ini.</td></tr>
                                <?php endif; ?>
                                </tbody>
                                <?php if ($expCats): ?>
                                <tfoot class="table-light fw-semibold">
                                    <tr>
                                        <td>Total</td>
                                        <td class="text-end"><?= (int) $expCt['tx_count'] ?></td>
                                        <td class="text-end text-danger"><?= e(rupiah($expCt['amount'])) ?></td>
                                        <td class="text-end">100,0%</td>
                                    </tr>
                                </tfoot>
                                <?php endif; ?>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-xl-6">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white fw-semibold"><i class="bi bi-bar-chart me-1 text-danger"></i>Distribusi Pengeluaran Kas</div>
                        <div class="card-body">
                            <?php if (!$expCats): ?>
                                <div class="text-center text-muted py-4">Tidak ada pengeluaran kas pada periode ini.</div>
                            <?php else: ?>
                                <div class="vst-chart-stage" data-chart-stage="finCashExpCat">
                                    <div class="vst-chart-skel" aria-hidden="true">
                                        <div class="d-flex flex-column gap-3 my-auto">
                                            <span class="vst-skel vst-skel-line mb-0" style="width:82%;height:18px"></span>
                                            <span class="vst-skel vst-skel-line mb-0" style="width:60%;height:18px"></span>
                                            <span class="vst-skel vst-skel-line mb-0" style="width:42%;height:18px"></span>
                                        </div>
                                    </div>
                                    <canvas id="finCashExpCat" height="220"></canvas>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'daily' ? ' show active' : '' ?>" id="fin-tab-daily" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3" id="rekap-harian">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Rekap Harian (Pemasukan &amp; Pengeluaran)</span>
                    <span class="small text-muted">
                        <?= count($daily) ?> hari aktif
                        <?php if ($daily): ?>
                            · Arus Kas Bersih <strong class="<?= $dt['net_cash_flow'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($dt['net_cash_flow'])) ?></strong>
                        <?php endif; ?>
                    </span>
                </div>
                <?php if (!empty($f['booking_types']) || !empty($f['category_ids'])): ?>
                <div class="px-3 py-2 border-bottom small text-muted">
                    Catatan: Kas Masuk &amp; Kas Keluar mengikuti Buku Kas perusahaan (semua transaksi), sedangkan Omzet Booking &amp; Biaya Trip mengikuti filter jenis/kategori.
                </div>
                <?php endif; ?>
                <?php if ($daily): ?>
                <div class="p-3 border-bottom vst-chart-stage" data-chart-stage="finDailyChart" style="position:relative; height:210px;">
                    <div class="vst-chart-skel" aria-hidden="true">
                        <div class="vst-chart-skel-bars">
                            <span class="vst-skel" style="height:40%"></span>
                            <span class="vst-skel" style="height:75%"></span>
                            <span class="vst-skel" style="height:55%"></span>
                            <span class="vst-skel" style="height:88%"></span>
                            <span class="vst-skel" style="height:64%"></span>
                            <span class="vst-skel" style="height:72%"></span>
                        </div>
                    </div>
                    <canvas id="finDailyChart"></canvas>
                </div>
                <?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Tanggal</th>
                            <th class="text-end">Kas Masuk</th>
                            <th class="text-end">Kas Keluar</th>
                            <th class="text-end">Arus Kas Bersih</th>
                            <th class="text-end">Omzet Booking</th>
                            <th class="text-end">Biaya Trip</th>
                            <th class="text-end">Laba Kotor Trip</th>
                            <th class="text-end">Lembar</th>
                        </tr></thead>
                        <tbody>
                        <?php
                        $fcidQs = (is_super_admin() && (int) ($f['filter_company_id'] ?? 0) > 0)
                            ? ('&company_id=' . (int) $f['filter_company_id'])
                            : '';
                        foreach ($daily as $r):
                            $netCash = (float) $r['net_cash_flow'];
                            $gp      = (float) $r['gross_profit'];
                            $rDate   = (string) $r['date'];
                        ?>
                            <tr>
                                <td class="text-nowrap"><?= e(tanggal_indo($rDate)) ?></td>
                                <td class="text-end text-nowrap">
                                    <span class="fw-semibold text-success"><?= e(rupiah((float) $r['in_total'])) ?></span>
                                    <?php if ((float) $r['in_other'] > 0): ?>
                                        <div class="small text-muted">Booking <?= e(rupiah((float) $r['in_booking'])) ?> · Lain <?= e(rupiah((float) $r['in_other'])) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <span class="fw-semibold text-danger"><?= e(rupiah((float) $r['out_total'])) ?></span>
                                    <?php if ((float) $r['out_payroll'] > 0): ?>
                                        <div class="small text-muted">Gaji <?= e(rupiah((float) $r['out_payroll'])) ?> · Lain <?= e(rupiah((float) $r['out_other'])) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap fw-semibold <?= $netCash >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($netCash)) ?></td>
                                <td class="text-end text-nowrap">
                                    <?= e(rupiah((float) $r['booking_total'])) ?>
                                    <?php if ((int) $r['booking_count'] > 0): ?>
                                        <div class="small text-muted"><?= (int) $r['booking_count'] ?> booking</div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap"><?= e(rupiah((float) $r['trip_cost'])) ?></td>
                                <td class="text-end text-nowrap fw-semibold <?= $gp >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($gp)) ?></td>
                                <td class="text-end text-nowrap">
                                    <a href="<?= e(APP_URL . '/pages/reports/daily_income.php?date=' . urlencode($rDate) . $fcidQs) ?>"
                                       class="btn btn-outline-success py-0 px-1" style="font-size:0.72rem;" title="Buka Laporan Pemasukan <?= e(tanggal_indo($rDate)) ?>">In</a>
                                    <a href="<?= e(APP_URL . '/pages/reports/daily_expense.php?date=' . urlencode($rDate) . $fcidQs) ?>"
                                       class="btn btn-outline-danger py-0 px-1" style="font-size:0.72rem;" title="Buka Laporan Pengeluaran <?= e(tanggal_indo($rDate)) ?>">Out</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$daily): ?>
                            <tr><td colspan="8" class="text-center text-muted py-3">Belum ada transaksi kas, booking, maupun biaya pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($daily): ?>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td>Total (<?= count($daily) ?> hari)</td>
                                <td class="text-end text-success"><?= e(rupiah($dt['in_total'])) ?></td>
                                <td class="text-end text-danger"><?= e(rupiah($dt['out_total'])) ?></td>
                                <td class="text-end <?= $dt['net_cash_flow'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($dt['net_cash_flow'])) ?></td>
                                <td class="text-end"><?= e(rupiah($dt['booking_total'])) ?></td>
                                <td class="text-end"><?= e(rupiah($dt['trip_cost'])) ?></td>
                                <td class="text-end <?= $dt['gross_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= e(rupiah($dt['gross_profit'])) ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'receivables' ? ' show active' : '' ?>" id="fin-tab-receivables" role="tabpanel">
            <div class="row g-2 g-sm-3 mb-3" id="fin-aging-summary">
                <?php foreach ($aging as $b):
                    $agTextCls = in_array($b['cls'], ['warning', 'info'], true) ? ($b['cls'] . '-emphasis') : $b['cls'];
                ?>
                    <div class="col-6 col-lg-3">
                        <div class="card shadow-sm border-0 h-100 bk-kpi-card">
                            <div class="card-body py-2 px-3">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="small text-muted"><?= e($b['label']) ?></span>
                                    <span class="badge bg-<?= e($b['cls']) ?>-subtle text-<?= e($agTextCls) ?> border"><?= (int) $b['count'] ?></span>
                                </div>
                                <div class="fw-bold text-<?= e($agTextCls) ?> text-truncate"><?= e(rupiah((float) $b['amount'])) ?></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="card shadow-sm border-0 mb-3" id="tagihan-belum-lunas">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold"><i class="bi bi-hourglass-split me-1 text-warning"></i>Tagihan Belum Lunas</span>
                    <span class="small text-muted">
                        Menampilkan <?= $pgUnpaid['from'] ?>–<?= $pgUnpaid['to'] ?> dari <?= number_format($unpCnt, 0, ',', '.') ?> tagihan · Total sisa <?= e(rupiah($ut['outstanding'])) ?>
                    </span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>No. Dokumen</th>
                            <th>Tanggal &amp; Umur</th>
                            <th>Pemesan</th>
                            <th>Jenis</th>
                            <th class="text-end">Nilai</th>
                            <th class="text-end">Terbayar</th>
                            <th class="text-end">Sisa</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($unpaid as $r):
                            $unpDir  = match ($r['booking_type'] ?? 'travel') { 'rental' => 'rental', 'tour' => 'tour', default => 'travel' };
                            $unpLbl  = match ($r['booking_type'] ?? 'travel') { 'rental' => 'Rental', 'tour' => 'Paket Wisata', default => 'Travel' };
                            $unpHref = APP_URL . '/pages/' . $unpDir . '/bookings/detail.php?id=' . (int) $r['id'] . '&tab=payment#tab-payment';
                            $agCls   = match ($r['aging_bucket'] ?? '0_7') {
                                'gt_30'    => 'bg-danger-subtle text-danger border-danger-subtle',
                                '8_30'     => 'bg-warning-subtle text-warning-emphasis border-warning-subtle',
                                'upcoming' => 'bg-info-subtle text-info-emphasis border-info-subtle',
                                default    => 'bg-light text-secondary border',
                            };
                        ?>
                            <tr>
                                <td class="text-nowrap"><a class="text-decoration-none fw-medium" href="<?= e($unpHref) ?>"><?= e((string) $r['document_number']) ?></a></td>
                                <td class="text-nowrap">
                                    <?= e(tanggal_indo((string) $r['date'])) ?>
                                    <div><span class="badge border <?= e($agCls) ?>" style="font-size:.7rem;"><?= e((string) ($r['aging_label'] ?? 'Hari Ini')) ?></span></div>
                                </td>
                                <td>
                                    <div class="fw-medium"><?= e((string) ($r['passenger_name'] ?? '-')) ?></div>
                                    <?php if (!empty($r['passenger_phone'])): ?>
                                        <div class="text-muted" style="font-size:.75rem;"><?= e((string) $r['passenger_phone']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($unpLbl) ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah((float) $r['total_price'])) ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah((float) $r['total_payment'])) ?></td>
                                <td class="text-end text-nowrap fw-semibold text-danger"><?= e(rupiah((float) $r['outstanding'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$unpaid): ?>
                            <tr><td colspan="7" class="text-center text-muted py-3">Semua tagihan lunas pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($unpaid): ?>
                        <tfoot class="table-light fw-semibold">
                            <?php if ($pgUnpaid['total_pages'] > 1): ?>
                            <tr class="text-muted small">
                                <td colspan="4">Subtotal Halaman Ini (<?= count($unpaid) ?> tagihan)</td>
                                <td class="text-end text-nowrap"><?= e(rupiah($pageUt['price'])) ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah($pageUt['paid'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($pageUt['outstanding'])) ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="4">Total Semua Tagihan (<?= number_format($unpCnt, 0, ',', '.') ?> tagihan)</td>
                                <td class="text-end text-nowrap"><?= e(rupiah($ut['price'])) ?></td>
                                <td class="text-end text-nowrap"><?= e(rupiah($ut['paid'])) ?></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($ut['outstanding'])) ?></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
                <?php if ($unpCnt > 0): ?>
                <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                    <span class="small text-muted">Halaman <?= (int) $pgUnpaid['current'] ?> dari <?= (int) $pgUnpaid['total_pages'] ?> (<?= number_format($unpCnt, 0, ',', '.') ?> tagihan)</span>
                    <?= pagination_html($pgUnpaid, $pgQuery, ['per_page_options' => [25, 50, 100, 250]]) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (can('finance.manage') && $lockCid > 0): ?>
    <div class="modal fade" id="modalPeriodLock" tabindex="-1" aria-labelledby="modalPeriodLockLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="<?= APP_URL ?>/pages/finance/period_lock.php" id="formPeriodLock">
                    <?= csrf_field() ?>
                    <input type="hidden" name="company_id" value="<?= $lockCid ?>">
                    <input type="hidden" name="return_to" value="<?= e($returnFinUrl) ?>">
                    <div class="modal-header">
                        <h5 class="modal-title fs-6 fw-semibold" id="modalPeriodLockLabel">
                            <i class="bi bi-lock-fill text-warning me-2"></i>Tutup Buku Bulanan (Period Lock)
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted mb-3">
                            Mengunci transaksi Buku Kas, Pengeluaran, Pemasukan, Pembayaran, dan perubahan/pembatalan Booking pada atau sebelum tanggal tutup buku. Laporan, cetak PDF, dan export Excel/CSV tetap dapat dibuka.
                        </p>
                        <?php if ($isPeriodLocked): ?>
                            <div class="alert alert-warning py-2 px-3 small mb-3">
                                Saat ini terkunci s/d <strong><?= e(tanggal_indo($lockInfo['lock_date'])) ?></strong>
                                <?php if (!empty($lockInfo['lock_by'])): ?> oleh <strong><?= e($lockInfo['lock_by']) ?></strong><?php endif; ?>.
                            </div>
                        <?php endif; ?>
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-semibold mb-0" for="periodLockDate">Kunci Transaksi s/d Tanggal</label>
                                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="btnLastMonthEnd" data-last-month="<?= e($lastMonthEnd) ?>">
                                    Pakai Akhir Bulan Lalu (<?= e(tanggal_indo($lastMonthEnd)) ?>)
                                </button>
                            </div>
                            <input type="date" class="form-control form-control-sm" id="periodLockDate" name="lock_date" value="<?= e($defaultLockDt) ?>" required>
                        </div>
                        <div class="mb-0">
                            <label class="form-label small fw-semibold" for="periodLockNote">Catatan / Alasan</label>
                            <input type="text" class="form-control form-control-sm" id="periodLockNote" name="lock_note"
                                   value="<?= e((string) ($lockInfo['lock_note'] ?? '')) ?>"
                                   placeholder="Mis. Tutup buku bulan lalu / Koreksi admin" maxlength="255">
                        </div>
                    </div>
                    <div class="modal-footer justify-content-between">
                        <?php if ($isPeriodLocked): ?>
                            <button type="submit" name="action" value="unlock" class="btn btn-sm btn-outline-danger" formnovalidate>
                                <i class="bi bi-unlock me-1"></i>Buka Kunci Periode
                            </button>
                        <?php else: ?>
                            <span></span>
                        <?php endif; ?>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                            <button type="submit" name="action" value="lock" class="btn btn-sm btn-warning fw-semibold">
                                <i class="bi bi-lock-fill me-1"></i>Simpan Kunci Periode
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>
    (function () {
      var btnLast = document.getElementById('btnLastMonthEnd');
      var inpDate = document.getElementById('periodLockDate');
      if (btnLast && inpDate) {
        btnLast.addEventListener('click', function () {
          var v = btnLast.getAttribute('data-last-month');
          if (v) inpDate.value = v;
        });
      }
    })();
    </script>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script>
(function () {
  var activeTabInput = document.getElementById('finActiveTabInput');
  var tabButtons     = document.querySelectorAll('#finReportTabs [data-fin-tab]');

  function markChartReady(canvasEl) {
    var stage = canvasEl && canvasEl.closest ? canvasEl.closest('.vst-chart-stage') : null;
    if (stage) stage.classList.add('is-ready');
  }
  function markAllChartsReady() {
    document.querySelectorAll('.vst-chart-stage').forEach(function (st) {
      st.classList.add('is-ready');
    });
  }
  if (typeof Chart === 'undefined') {
    markAllChartsReady();
    return;
  }

  var fmt      = function (v) { return 'Rp ' + Number(v).toLocaleString('id-ID'); };
  var jt       = function (v) { return 'Rp ' + (v / 1000000).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' jt'; };
  var trendCfg = <?= json_encode($trendCfg, JSON_UNESCAPED_UNICODE) ?>;
  var dailyRows = <?= json_encode($daily, JSON_UNESCAPED_UNICODE) ?>;
  var costLabels = <?= json_encode(array_column($costs, 'cost_type'), JSON_UNESCAPED_UNICODE) ?>;
  var costData   = <?= json_encode(array_map('floatval', array_column($costs, 'amount'))) ?>;
  var expLabels  = <?= json_encode(array_column($expCats, 'category'), JSON_UNESCAPED_UNICODE) ?>;
  var expData    = <?= json_encode(array_map('floatval', array_column($expCats, 'amount'))) ?>;
  var revSlices  = [<?= (float) $rev['travel'] ?>, <?= (float) $rev['rental'] ?>, <?= (float) ($rev['tour'] ?? 0) ?>];
  var charts     = {};
  var renderedTabs = {};

  function themePalette() {
    var cs = getComputedStyle(document.documentElement);
    var dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
    return {
      text: (cs.getPropertyValue('--text-color') || '').trim() || (dark ? '#e3e8ee' : '#212529'),
      grid: dark ? 'rgba(255,255,255,0.09)' : 'rgba(0,0,0,0.08)',
      surface: (cs.getPropertyValue('--surface') || '').trim() || (dark ? '#1b222b' : '#ffffff')
    };
  }

  function applyChartTheme() {
    var pal = themePalette();
    Chart.defaults.color = pal.text;
    Chart.defaults.borderColor = pal.grid;
    Object.values(charts).forEach(function (ch) {
      if (!ch || !ch.options) return;
      if (ch.options.plugins && ch.options.plugins.legend && ch.options.plugins.legend.labels) {
        ch.options.plugins.legend.labels.color = pal.text;
      }
      if (ch.options.scales) {
        Object.values(ch.options.scales).forEach(function (sc) {
          if (sc.ticks) sc.ticks.color = pal.text;
          if (sc.grid) sc.grid.color = pal.grid;
        });
      }
      if (ch.config && ch.config.type === 'doughnut' && ch.data && ch.data.datasets && ch.data.datasets[0]) {
        ch.data.datasets[0].borderColor = pal.surface;
      }
      ch.update('none');
    });
  }

  function initSummaryCharts() {
    var pal = themePalette();
    var elTrend = document.getElementById('finTrend');
    if (elTrend && !charts.finTrend && Array.isArray(trendCfg.labels) && trendCfg.labels.length) {
      var isLine = trendCfg.type === 'line';
      charts.finTrend = new Chart(elTrend, {
        type: isLine ? 'line' : 'bar',
        data: {
          labels: trendCfg.labels,
          datasets: [
            { label: trendCfg.s1Label, data: trendCfg.s1Data, borderColor: '#0d6efd', backgroundColor: isLine ? 'rgba(13,110,253,.14)' : 'rgba(13,110,253,.72)', fill: isLine, tension: .3, borderRadius: isLine ? 0 : 3 },
            { label: trendCfg.s2Label, data: trendCfg.s2Data, borderColor: '#198754', backgroundColor: isLine ? 'rgba(25,135,84,.14)' : 'rgba(25,135,84,.72)', fill: isLine, tension: .3, borderRadius: isLine ? 0 : 3 },
            { label: trendCfg.s3Label, data: trendCfg.s3Data, borderColor: '#dc3545', backgroundColor: isLine ? 'rgba(220,53,69,.14)' : 'rgba(220,53,69,.72)', fill: isLine, tension: .3, borderRadius: isLine ? 0 : 3 }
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
            x: { ticks: { color: pal.text, autoSkip: true, maxTicksLimit: 12 }, grid: { color: pal.grid } },
            y: { ticks: { color: pal.text, callback: jt }, grid: { color: pal.grid } }
          }
        }
      });
      markChartReady(elTrend);
    }

    var elType = document.getElementById('finByType');
    if (elType && !charts.finByType) {
      charts.finByType = new Chart(elType, {
        type: 'doughnut',
        data: {
          labels: ['Travel', 'Rental', 'Paket Wisata'],
          datasets: [{
            data: revSlices,
            backgroundColor: ['#0d6efd', '#fd7e14', '#198754'],
            borderColor: pal.surface,
            borderWidth: 2
          }]
        },
        options: {
          plugins: {
            legend: { position: 'bottom', labels: { color: pal.text } },
            tooltip: { callbacks: { label: function (c) { return c.label + ': ' + fmt(c.parsed); } } }
          }
        }
      });
      markChartReady(elType);
    }

    var elCost = document.getElementById('finCost');
    if (elCost && !charts.finCost) {
      charts.finCost = new Chart(elCost, {
        type: 'bar',
        data: {
          labels: costLabels,
          datasets: [{ label: 'Biaya', data: costData, backgroundColor: 'rgba(220,53,69,.78)', borderRadius: 4 }]
        },
        options: {
          indexAxis: 'y',
          plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: function (c) { return fmt(c.parsed.x); } } }
          },
          scales: {
            x: { ticks: { color: pal.text, callback: jt }, grid: { color: pal.grid } },
            y: { ticks: { color: pal.text }, grid: { color: pal.grid } }
          }
        }
      });
      markChartReady(elCost);
    }
  }

  function initExpensesCharts() {
    var pal = themePalette();
    var elExp = document.getElementById('finCashExpCat');
    if (elExp && !charts.finCashExpCat) {
      charts.finCashExpCat = new Chart(elExp, {
        type: 'bar',
        data: {
          labels: expLabels,
          datasets: [{ label: 'Pengeluaran Kas', data: expData, backgroundColor: 'rgba(220,53,69,.78)', borderRadius: 4 }]
        },
        options: {
          indexAxis: 'y',
          plugins: {
            legend: { display: false },
            tooltip: { callbacks: { label: function (c) { return fmt(c.parsed.x); } } }
          },
          scales: {
            x: { ticks: { color: pal.text, callback: jt }, grid: { color: pal.grid } },
            y: { ticks: { color: pal.text }, grid: { color: pal.grid } }
          }
        }
      });
      markChartReady(elExp);
    }
  }

  function initDailyCharts() {
    var pal = themePalette();
    var elDaily = document.getElementById('finDailyChart');
    if (elDaily && !charts.finDailyChart && Array.isArray(dailyRows) && dailyRows.length > 0) {
      var dailyLabels = dailyRows.map(function (r) {
        var p = String(r.date || '').split('-');
        return p.length === 3 ? (p[2] + '/' + p[1]) : String(r.date || '');
      });
      charts.finDailyChart = new Chart(elDaily, {
        type: 'bar',
        data: {
          labels: dailyLabels,
          datasets: [
            { label: 'Kas Masuk', data: dailyRows.map(function (r) { return Number(r.in_total || 0); }), backgroundColor: 'rgba(25,135,84,.78)', borderRadius: 3 },
            { label: 'Kas Keluar', data: dailyRows.map(function (r) { return Number(r.out_total || 0); }), backgroundColor: 'rgba(220,53,69,.78)', borderRadius: 3 },
            { type: 'line', label: 'Omzet Booking', data: dailyRows.map(function (r) { return Number(r.booking_total || 0); }), borderColor: '#0d6efd', backgroundColor: 'rgba(13,110,253,.12)', tension: 0.25, pointRadius: dailyRows.length > 31 ? 0 : 2.5 }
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
            x: { ticks: { color: pal.text, autoSkip: true, maxTicksLimit: 15 }, grid: { color: pal.grid } },
            y: { ticks: { color: pal.text, callback: jt }, grid: { color: pal.grid } }
          }
        }
      });
      markChartReady(elDaily);
    }
  }

  function activateTabCharts(tabName) {
    var pal = themePalette();
    Chart.defaults.color = pal.text;
    Chart.defaults.borderColor = pal.grid;
    try {
      if (tabName === 'summary') initSummaryCharts();
      if (tabName === 'expenses') initExpensesCharts();
      if (tabName === 'daily') initDailyCharts();
    } finally {
      markAllChartsReady();
    }
    renderedTabs[tabName] = true;
    Object.values(charts).forEach(function (ch) {
      if (ch && typeof ch.resize === 'function') ch.resize();
    });
  }

  activateTabCharts(activeTabInput ? activeTabInput.value : 'summary');

  tabButtons.forEach(function (btn) {
    btn.addEventListener('shown.bs.tab', function () {
      var t = btn.getAttribute('data-fin-tab') || 'summary';
      if (activeTabInput) activeTabInput.value = t;
      try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', t);
        window.history.replaceState(null, '', u.toString());
      } catch (e) {}
      activateTabCharts(t);
    });
  });

  window.addEventListener('vst:themechange', applyChartTheme);
})();
</script>
