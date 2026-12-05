<?php
/**
 * Laporan Operasional: sebaran kategori & status booking (plus grafik),
 * utilisasi armada (aktif vs menganggur), dan aktivitas driver dalam 3 tab responsif.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_operations_query.php';

$f = report_ui_filter($_GET);
$activeTab = (string) ($_GET['tab'] ?? 'overview');
if (!in_array($activeTab, ['overview', 'vehicles', 'drivers'], true)) {
    $activeTab = 'overview';
}

$data = ops_all($f);
$header_actions = report_header_actions('pages/reports/operations_export.php', $f);

$comp   = $data['completion'];
$veh    = $data['vehicles'];
$drv    = $data['drivers'];
$status = $data['status'];
$cats   = $data['categories'] ?? [];
$vt     = ops_totals($veh, ['tugas', 'selesai', 'berjalan', 'hari']);
$dt     = ops_totals($drv, ['tugas', 'selesai', 'berjalan']);
$st     = ops_totals($status, ['travel', 'rental', 'tour', 'total']);
$ctOps  = ops_totals($cats, ['total', 'berjalan', 'selesai', 'dibatalkan']);
$catActive = max(0, (int) $ctOps['total'] - (int) $ctOps['dibatalkan']);
$catPct    = $catActive > 0 ? round(((int) $ctOps['selesai'] * 100) / $catActive, 1) : 0.0;

$vehTotal   = count($veh);
$vehActive  = 0;
foreach ($veh as $vr) {
    if ((int) ($vr['tugas'] ?? 0) > 0) {
        $vehActive++;
    }
}
$vehIdle    = max(0, $vehTotal - $vehActive);
$vehUtilPct = $vehTotal > 0 ? round(($vehActive * 100) / $vehTotal, 1) : 0.0;

$activeFilterCount = (
    ($f['from'] !== date('Y-m-01') || $f['to'] !== date('Y-m-t') ? 1 : 0)
    + (!empty($f['booking_types']) ? 1 : 0)
    + (!empty($f['category_ids']) ? 1 : 0)
    + (is_super_admin() && !empty($f['filter_company_id']) ? 1 : 0)
);
$isFiltered = $activeFilterCount > 0;

$cards = [
    [
        'Total Penugasan',
        number_format((int) $comp['total'], 0, ',', '.'),
        $vehActive . '/' . $vehTotal . ' armada aktif · ' . count($drv) . ' driver',
        'primary',
        'clipboard-check',
    ],
    [
        'Tugas Selesai',
        number_format((int) $comp['selesai'], 0, ',', '.'),
        'Tingkat selesai ' . number_format((float) $comp['persen'], 1, ',', '.') . '%',
        'success',
        'check2-circle',
    ],
    [
        'Masih Berjalan',
        number_format((int) $comp['berjalan'], 0, ',', '.'),
        (int) $comp['berjalan'] > 0 ? 'Penugasan aktif saat ini' : 'Semua tugas selesai',
        'warning',
        'hourglass-split',
    ],
    [
        'Utilisasi Armada',
        number_format($vehUtilPct, 1, ',', '.') . '%',
        $vehIdle > 0 ? ($vehIdle . ' armada menganggur') : ($vehTotal > 0 ? 'Semua armada terpakai' : 'Belum ada armada'),
        'info',
        'truck-front',
    ],
];

$active = 'reports';
$title  = 'Laporan Operasional';
require __DIR__ . '/../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Laporan Operasional',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => null, 'Operasional' => null],
        [['text' => tanggal_indo($f['from']) . ' – ' . tanggal_indo($f['to']), 'class' => 'bg-light text-secondary border']],
        $header_actions
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <button type="button"
                    class="btn btn-outline-secondary btn-sm d-flex d-md-none align-items-center justify-content-between w-100"
                    data-bs-toggle="collapse"
                    data-bs-target="#opsFilterCollapse"
                    aria-expanded="false"
                    aria-controls="opsFilterCollapse">
                <span class="d-inline-flex align-items-center gap-2">
                    <i class="bi bi-funnel"></i>
                    <span>Filter &amp; Periode</span>
                    <?php if ($activeFilterCount > 0): ?>
                        <span class="badge bg-primary rounded-pill"><?= $activeFilterCount ?></span>
                    <?php endif; ?>
                </span>
                <i class="bi bi-chevron-down bk-filter-chevron"></i>
            </button>
            <div class="collapse d-md-block pt-2 pt-md-0" id="opsFilterCollapse">
            <form class="row g-2 align-items-end erp-filter-bar erp-filter-bar-multi" method="get" id="opsFilterForm">
                <input type="hidden" name="tab" id="opsActiveTabInput" value="<?= e($activeTab) ?>">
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
                <?= ui_filter_actions(APP_URL . '/pages/reports/operations.php', $isFiltered) ?>
            </form>
            <?= report_preset_pills_html('pages/reports/operations.php', $f, $activeTab) ?>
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

    <ul class="nav nav-tabs mb-3 bk-report-tabs" id="opsReportTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'overview' ? ' active' : '' ?>" id="ops-tab-overview-btn" data-bs-toggle="tab" data-bs-target="#ops-tab-overview" data-ops-tab="overview" type="button" role="tab">
                <i class="bi bi-pie-chart me-1"></i>Kategori &amp; Status
                <span class="badge bg-light text-secondary border ms-1"><?= number_format((int) $st['total'], 0, ',', '.') ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'vehicles' ? ' active' : '' ?>" id="ops-tab-vehicles-btn" data-bs-toggle="tab" data-bs-target="#ops-tab-vehicles" data-ops-tab="vehicles" type="button" role="tab">
                <i class="bi bi-truck-front me-1"></i>Utilisasi Armada
                <span class="badge bg-light text-secondary border ms-1"><?= $vehActive ?>/<?= $vehTotal ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'drivers' ? ' active' : '' ?>" id="ops-tab-drivers-btn" data-bs-toggle="tab" data-bs-target="#ops-tab-drivers" data-ops-tab="drivers" type="button" role="tab">
                <i class="bi bi-person-badge me-1"></i>Aktivitas Driver
                <span class="badge bg-light text-secondary border ms-1"><?= count($drv) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="opsReportTabContent">
        <div class="tab-pane fade<?= $activeTab === 'overview' ? ' show active' : '' ?>" id="ops-tab-overview" role="tabpanel">
            <div class="row g-3 mb-3">
                <div class="col-12 col-xl-7">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white fw-semibold">Booking per Status</div>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0 align-middle">
                                <thead class="table-light"><tr>
                                    <th>Status</th><th class="text-end">Travel</th><th class="text-end">Rental</th><th class="text-end">Wisata</th><th class="text-end">Total</th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($status as $r): ?>
                                    <tr>
                                        <td><?= status_badge((string) $r['status']) ?></td>
                                        <td class="text-end"><?= (int) $r['travel'] ?></td>
                                        <td class="text-end"><?= (int) $r['rental'] ?></td>
                                        <td class="text-end"><?= (int) ($r['tour'] ?? 0) ?></td>
                                        <td class="text-end fw-semibold"><?= (int) $r['total'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$status): ?>
                                    <tr><td colspan="5" class="text-center text-muted py-3">Tidak ada booking pada periode ini.</td></tr>
                                <?php endif; ?>
                                </tbody>
                                <tfoot class="table-light fw-semibold">
                                    <tr>
                                        <td>Total</td>
                                        <td class="text-end"><?= (int) $st['travel'] ?></td>
                                        <td class="text-end"><?= (int) $st['rental'] ?></td>
                                        <td class="text-end"><?= (int) ($st['tour'] ?? 0) ?></td>
                                        <td class="text-end"><?= (int) $st['total'] ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-xl-5">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white fw-semibold">Distribusi Status Booking</div>
                        <div class="card-body d-flex align-items-center justify-content-center">
                            <?php if (!$status): ?>
                                <div class="text-center text-muted py-4">Tidak ada booking pada periode ini.</div>
                            <?php else: ?>
                                <div class="vst-chart-stage w-100" data-chart-stage="opsStatusChart" style="height:220px;">
                                    <div class="vst-chart-skel" aria-hidden="true">
                                        <div class="vst-chart-skel-donut-wrap"><span class="vst-skel vst-chart-skel-donut"></span></div>
                                    </div>
                                    <canvas id="opsStatusChart"></canvas>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Operasional per Kategori Layanan</span>
                    <span class="small text-muted">Tingkat selesai total: <strong><?= e(number_format($catPct, 1, ',', '.')) ?>%</strong></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Kategori Layanan</th><th>Layanan</th>
                            <th class="text-end">Total Booking</th><th class="text-end">Berjalan</th>
                            <th class="text-end">Selesai</th><th class="text-end">Batal</th>
                            <th class="text-end">Tingkat Selesai</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($cats as $r):
                            $catSrvCls = match ($r['booking_type'] ?? 'travel') {
                                'rental' => 'bg-success-subtle text-success border border-success-subtle',
                                'tour'   => 'bg-info-subtle text-info-emphasis border border-info-subtle',
                                default  => 'bg-primary-subtle text-primary border border-primary-subtle',
                            };
                        ?>
                            <tr>
                                <td><?= e((string) $r['category_label']) ?></td>
                                <td><span class="badge <?= e($catSrvCls) ?>"><?= e((string) $r['service_label']) ?></span></td>
                                <td class="text-end"><?= (int) $r['total'] ?></td>
                                <td class="text-end"><?= (int) $r['berjalan'] ?></td>
                                <td class="text-end"><?= (int) $r['selesai'] ?></td>
                                <td class="text-end"><?= (int) $r['dibatalkan'] ?></td>
                                <td class="text-end fw-semibold"><?= e(number_format((float) $r['persen'], 1, ',', '.')) ?>%</td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$cats): ?>
                            <tr><td colspan="7" class="text-center text-muted py-3">Tidak ada booking pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="2">Total</td>
                                <td class="text-end"><?= (int) $ctOps['total'] ?></td>
                                <td class="text-end"><?= (int) $ctOps['berjalan'] ?></td>
                                <td class="text-end"><?= (int) $ctOps['selesai'] ?></td>
                                <td class="text-end"><?= (int) $ctOps['dibatalkan'] ?></td>
                                <td class="text-end"><?= e(number_format($catPct, 1, ',', '.')) ?>%</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'vehicles' ? ' show active' : '' ?>" id="ops-tab-vehicles" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Utilisasi Kendaraan</span>
                    <div class="d-flex flex-wrap gap-1 small">
                        <span class="badge bg-success-subtle text-success border border-success-subtle"><?= $vehActive ?> Aktif</span>
                        <span class="badge bg-light text-secondary border"><?= $vehIdle ?> Menganggur</span>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>No. Kendaraan</th><th>Warna</th><th>Status</th>
                            <th class="text-end">Tugas</th><th class="text-end">Hari</th>
                            <th class="text-end">Selesai</th><th class="text-end">Berjalan</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($veh as $r):
                            $isUsed = (int) ($r['tugas'] ?? 0) > 0;
                        ?>
                            <tr>
                                <td class="fw-medium"><?= e((string) $r['vehicle_number']) ?></td>
                                <td><?= e((string) $r['vehicle_color']) ?></td>
                                <td>
                                    <span class="badge <?= $isUsed ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-light text-secondary border' ?>">
                                        <?= $isUsed ? 'Aktif' : 'Menganggur' ?>
                                    </span>
                                </td>
                                <td class="text-end"><?= (int) $r['tugas'] ?></td>
                                <td class="text-end"><?= (int) $r['hari'] ?></td>
                                <td class="text-end"><?= (int) $r['selesai'] ?></td>
                                <td class="text-end"><?= (int) $r['berjalan'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$veh): ?>
                            <tr><td colspan="7" class="text-center text-muted py-3">Belum ada kendaraan terdaftar.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="3">Total (<?= $vehActive ?> aktif dari <?= $vehTotal ?> armada)</td>
                                <td class="text-end"><?= (int) $vt['tugas'] ?></td>
                                <td class="text-end"><?= (int) $vt['hari'] ?></td>
                                <td class="text-end"><?= (int) $vt['selesai'] ?></td>
                                <td class="text-end"><?= (int) $vt['berjalan'] ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'drivers' ? ' show active' : '' ?>" id="ops-tab-drivers" role="tabpanel">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="fw-semibold">Aktivitas Driver</span>
                    <span class="small text-muted"><?= count($drv) ?> driver bertugas</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light"><tr>
                            <th>Karyawan</th><th>Kode</th>
                            <th class="text-end">Tugas</th><th class="text-end">Selesai</th><th class="text-end">Berjalan</th><th class="text-end">% Selesai</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($drv as $r):
                            $dTot = (int) ($r['tugas'] ?? 0);
                            $dPct = $dTot > 0 ? round(((int) ($r['selesai'] ?? 0) * 100) / $dTot, 1) : 0.0;
                        ?>
                            <tr>
                                <td class="fw-medium"><?= e((string) $r['name']) ?></td>
                                <td class="text-muted small"><?= e((string) $r['code']) ?></td>
                                <td class="text-end"><?= $dTot ?></td>
                                <td class="text-end"><?= (int) $r['selesai'] ?></td>
                                <td class="text-end"><?= (int) $r['berjalan'] ?></td>
                                <td class="text-end fw-semibold"><?= e(number_format($dPct, 1, ',', '.')) ?>%</td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$drv): ?>
                            <tr><td colspan="6" class="text-center text-muted py-3">Tidak ada penugasan driver pada periode ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="2">Total</td>
                                <td class="text-end"><?= (int) $dt['tugas'] ?></td>
                                <td class="text-end"><?= (int) $dt['selesai'] ?></td>
                                <td class="text-end"><?= (int) $dt['berjalan'] ?></td>
                                <td class="text-end"><?= e(number_format($dt['tugas'] > 0 ? round(($dt['selesai'] * 100) / $dt['tugas'], 1) : 0.0, 1, ',', '.')) ?>%</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script>
(function () {
  var activeTabInput = document.getElementById('opsActiveTabInput');
  var tabButtons     = document.querySelectorAll('#opsReportTabs [data-ops-tab]');
  var statusRows     = <?= json_encode($status, JSON_UNESCAPED_UNICODE) ?>;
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
      grid: dark ? 'rgba(255,255,255,0.09)' : 'rgba(0,0,0,0.08)',
      surface: (cs.getPropertyValue('--surface') || '').trim() || (dark ? '#1b222b' : '#ffffff')
    };
  }

  function statusColor(code) {
    switch (String(code || '')) {
      case 'done':      return '#198754';
      case 'on_trip':   return '#fd7e14';
      case 'scheduled': return '#0d6efd';
      case 'cancelled': return '#dc3545';
      default:          return '#6c757d';
    }
  }

  function initStatusChart() {
    if (typeof Chart === 'undefined') {
      markAllChartsReady();
      return;
    }
    var el = document.getElementById('opsStatusChart');
    if (!el || chart || !Array.isArray(statusRows) || !statusRows.length) {
      markAllChartsReady();
      return;
    }
    var pal = themePalette();
    Chart.defaults.color = pal.text;
    Chart.defaults.borderColor = pal.grid;
    chart = new Chart(el, {
      type: 'doughnut',
      data: {
        labels: statusRows.map(function (r) { return r.status_label || r.status || '-'; }),
        datasets: [{
          data: statusRows.map(function (r) { return Number(r.total || 0); }),
          backgroundColor: statusRows.map(function (r) { return statusColor(r.status); }),
          borderColor: pal.surface,
          borderWidth: 2
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom', labels: { color: pal.text, boxWidth: 12 } }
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
    if (chart.data && chart.data.datasets && chart.data.datasets[0]) {
      chart.data.datasets[0].borderColor = pal.surface;
    }
    chart.update('none');
  }

  if (!activeTabInput || activeTabInput.value === 'overview') {
    initStatusChart();
  }

  tabButtons.forEach(function (btn) {
    btn.addEventListener('shown.bs.tab', function () {
      var t = btn.getAttribute('data-ops-tab') || 'overview';
      if (activeTabInput) activeTabInput.value = t;
      try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', t);
        window.history.replaceState(null, '', u.toString());
      } catch (e) {}
      if (t === 'overview') {
        initStatusChart();
        if (chart && typeof chart.resize === 'function') chart.resize();
      }
    });
  });

  window.addEventListener('vst:themechange', applyChartTheme);
})();
</script>
