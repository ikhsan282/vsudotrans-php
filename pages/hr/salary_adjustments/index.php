<?php
/**
 * Daftar & Rekap Upah & Gaji Harian (`salary_adjustments` + `salary_adjustment_employees`).
 * - Tab 1: Daftar Dokumen Harian (dengan preview karyawan & status sinkron Buku Kas).
 * - Tab 2: Rekap per Karyawan pada rentang periode terpilih.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/salary_adjustment_service.php';
require_once __DIR__ . '/../../travel/_helpers.php';
salary_adj_require_view();
salary_adj_ensure_schema();

$db = db();
$compScope     = company_filter_scope('sa.company_id');
$filter_cid    = (int) $compScope['filter_company_id'];
$show_comp_col = is_super_admin() && $filter_cid === 0;
$canManage     = salary_adj_can_manage();
$lockCid       = is_super_admin() ? $filter_cid : (int) (active_company_id() ?? 0);

$allMode   = !empty($_GET['all']);
$defFrom   = date('Y-m-01');
$defTo     = date('Y-m-t');
$fromRaw   = trim((string) ($_GET['from'] ?? ''));
$toRaw     = trim((string) ($_GET['to'] ?? ''));
$from      = $allMode ? '' : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromRaw) ? $fromRaw : $defFrom);
$to        = $allMode ? '' : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $toRaw) ? $toRaw : $defTo);
$q         = trim((string) ($_GET['q'] ?? ''));
$empFilter = max(0, (int) ($_GET['employee_id'] ?? 0));
$compFilter = trim((string) ($_GET['component'] ?? ''));
$activeTab = ($_GET['tab'] ?? '') === 'recap' ? 'recap' : 'docs';

$where = [$compScope['where']];
$types = $compScope['types'];
$params = $compScope['params'];

if ($from !== '') {
    $where[]  = 'sa.date >= ?';
    $types   .= 's';
    $params[] = $from;
}
if ($to !== '') {
    $where[]  = 'sa.date <= ?';
    $types   .= 's';
    $params[] = $to;
}
if ($compFilter !== '') {
    $where[]  = 'sa.component_name = ?';
    $types   .= 's';
    $params[] = $compFilter;
}
if ($empFilter > 0) {
    $where[]  = 'EXISTS (SELECT 1 FROM salary_adjustment_employees sae_f WHERE sae_f.salary_adjustment_id = sa.id AND sae_f.employee_id = ?)';
    $types   .= 'i';
    $params[] = $empFilter;
}
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[]  = "(sa.document_number LIKE ? OR sa.component_name LIKE ? OR COALESCE(sa.note, '') LIKE ? OR EXISTS (SELECT 1 FROM salary_adjustment_employees sae_q JOIN employees eq ON eq.id = sae_q.employee_id WHERE sae_q.salary_adjustment_id = sa.id AND (eq.name LIKE ? OR eq.code LIKE ?)))";
    $types   .= 'sssss';
    array_push($params, $like, $like, $like, $like, $like);
}
$wSql = implode(' AND ', $where);

// KPI totals
$stSum = $db->prepare(
    "SELECT COUNT(*) AS doc_cnt,
            COALESCE(SUM(sa.employee_count), 0) AS line_cnt,
            COALESCE(SUM(sa.total_amount), 0) AS sum_amt
       FROM salary_adjustments sa
      WHERE {$wSql}"
);
if ($types !== '') {
    $stSum->bind_param($types, ...$params);
}
$stSum->execute();
$sumRow = $stSum->get_result()->fetch_assoc() ?: ['doc_cnt' => 0, 'line_cnt' => 0, 'sum_amt' => 0];
$stSum->close();

$totalDocs  = (int) ($sumRow['doc_cnt'] ?? 0);
$totalLines = (int) ($sumRow['line_cnt'] ?? 0);
$totalAmt   = (float) ($sumRow['sum_amt'] ?? 0);

// Check if company has historical rows outside default current month filter
$hasHistoryOutside = false;
if (!$allMode && $totalDocs === 0 && $from === $defFrom && $to === $defTo) {
    $stAny = $db->prepare("SELECT 1 FROM salary_adjustments sa WHERE {$compScope['where']} LIMIT 1");
    if ($compScope['types'] !== '') {
        $stAny->bind_param($compScope['types'], ...$compScope['params']);
    }
    $stAny->execute();
    $hasHistoryOutside = $stAny->get_result()->num_rows > 0;
    $stAny->close();
}

$p = paginate($totalDocs, (int) ($_GET['page'] ?? 1));
$stList = $db->prepare(
    "SELECT sa.*, c.code AS company_code, ct.id AS cash_tx_id
       FROM salary_adjustments sa
       JOIN companies c ON c.id = sa.company_id
       LEFT JOIN cash_transactions ct ON ct.source_type = 'salary_adjustment' AND ct.source_id = sa.id AND ct.company_id = sa.company_id
      WHERE {$wSql}
      ORDER BY sa.date DESC, sa.id DESC
      LIMIT ? OFFSET ?"
);
$lim = (int) $p['per_page'];
$off = (int) $p['offset'];
$listTypes  = $types . 'ii';
$listParams = array_merge($params, [$lim, $off]);
$stList->bind_param($listTypes, ...$listParams);
$stList->execute();
$rows = $stList->get_result()->fetch_all(MYSQLI_ASSOC);
$stList->close();

// Batch load preview employee names per document (anti N+1)
$empPreviewByDoc = [];
if ($rows) {
    $docIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
    $ph = implode(',', array_fill(0, count($docIds), '?'));
    $stPrev = $db->prepare(
        "SELECT sae.salary_adjustment_id, e.name, sae.amount
           FROM salary_adjustment_employees sae
           JOIN employees e ON e.id = sae.employee_id
          WHERE sae.salary_adjustment_id IN ({$ph})
          ORDER BY sae.id ASC"
    );
    $stPrev->bind_param(str_repeat('i', count($docIds)), ...$docIds);
    $stPrev->execute();
    foreach ($stPrev->get_result()->fetch_all(MYSQLI_ASSOC) as $pr) {
        $empPreviewByDoc[(int) $pr['salary_adjustment_id']][] = $pr;
    }
    $stPrev->close();
}

// Rekap per karyawan pada periode/filter terpilih
$recapWhere  = [$compScope['where']];
$recapTypes  = $compScope['types'];
$recapParams = $compScope['params'];
if ($from !== '') {
    $recapWhere[]  = 'sa.date >= ?';
    $recapTypes   .= 's';
    $recapParams[] = $from;
}
if ($to !== '') {
    $recapWhere[]  = 'sa.date <= ?';
    $recapTypes   .= 's';
    $recapParams[] = $to;
}
if ($compFilter !== '') {
    $recapWhere[]  = 'sa.component_name = ?';
    $recapTypes   .= 's';
    $recapParams[] = $compFilter;
}
if ($empFilter > 0) {
    $recapWhere[]  = 'sae.employee_id = ?';
    $recapTypes   .= 'i';
    $recapParams[] = $empFilter;
}
if ($q !== '') {
    $like = '%' . $q . '%';
    $recapWhere[]  = "(e.name LIKE ? OR e.code LIKE ? OR sa.document_number LIKE ?)";
    $recapTypes   .= 'sss';
    array_push($recapParams, $like, $like, $like);
}
$rwSql = implode(' AND ', $recapWhere);
$stRecap = $db->prepare(
    "SELECT sae.employee_id, e.code AS emp_code, e.name AS emp_name,
            COALESCE(NULLIF(e.job_position, ''), e.job_title, '-') AS emp_role,
            c.code AS company_code,
            COUNT(*) AS entry_count,
            COALESCE(SUM(sae.amount), 0) AS total_amount,
            MAX(sa.date) AS last_date
       FROM salary_adjustment_employees sae
       JOIN salary_adjustments sa ON sa.id = sae.salary_adjustment_id
       JOIN employees e ON e.id = sae.employee_id
       JOIN companies c ON c.id = sa.company_id
      WHERE {$rwSql}
      GROUP BY sae.employee_id, e.code, e.name, emp_role, c.code
      ORDER BY total_amount DESC, e.name ASC
      LIMIT 300"
);
if ($recapTypes !== '') {
    $stRecap->bind_param($recapTypes, ...$recapParams);
}
$stRecap->execute();
$recapRows = $stRecap->get_result()->fetch_all(MYSQLI_ASSOC);
$stRecap->close();

$empCidForOpts = $filter_cid > 0 ? $filter_cid : (int) (active_company_id() ?? 0);
$empOpts = $empCidForOpts > 0 ? opts_employees($empCidForOpts, $empFilter > 0 ? [$empFilter] : [], 120) : [];

$compOpts = [];
$stComp = $db->prepare("SELECT DISTINCT component_name FROM salary_adjustments sa WHERE {$compScope['where']} ORDER BY component_name");
if ($compScope['types'] !== '') {
    $stComp->bind_param($compScope['types'], ...$compScope['params']);
}
$stComp->execute();
foreach ($stComp->get_result()->fetch_all(MYSQLI_ASSOC) as $cr) {
    if (!empty($cr['component_name'])) {
        $compOpts[] = (string) $cr['component_name'];
    }
}
$stComp->close();

$baseQsArr = [];
if ($from !== '') $baseQsArr['from'] = $from;
if ($to !== '') $baseQsArr['to'] = $to;
if ($allMode) $baseQsArr['all'] = '1';
if ($q !== '') $baseQsArr['q'] = $q;
if ($empFilter > 0) $baseQsArr['employee_id'] = $empFilter;
if ($compFilter !== '') $baseQsArr['component'] = $compFilter;
if (is_super_admin()) $baseQsArr['company_id'] = $filter_cid;
$pageQs = http_build_query($baseQsArr);

$presetBase = ['tab' => $activeTab];
if (is_super_admin()) $presetBase['company_id'] = $filter_cid;
if ($empFilter > 0) $presetBase['employee_id'] = $empFilter;
if ($compFilter !== '') $presetBase['component'] = $compFilter;
if ($q !== '') $presetBase['q'] = $q;

$isFiltered = $allMode || $from !== $defFrom || $to !== $defTo || $q !== '' || $empFilter > 0 || $compFilter !== '' || (is_super_admin() && $filter_cid !== (active_company_id() ?? 0));

$headerActions = [];
if ($canManage) {
    $headerActions[] = [
        'label' => 'Tambah Upah Harian',
        'icon'  => 'plus-lg',
        'href'  => 'pages/hr/salary_adjustments/form.php',
        'class' => 'btn btn-primary btn-sm',
    ];
}

$active = 'salary_adjustments';
$title  = 'Upah & Gaji Harian';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Upah & Gaji Harian',
        ['Dashboard' => 'pages/dashboard/index.php', 'SDM' => null, 'Upah & Gaji Harian' => null],
        [['text' => number_format($totalDocs, 0, ',', '.') . ' Dokumen', 'class' => 'bg-light text-secondary border']],
        $headerActions
    ) ?>
    <?= finance_lock_banner_html($lockCid) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form class="row g-2 align-items-end erp-filter-bar erp-filter-bar-wide" method="get">
                <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
                <div class="col-12 col-md-3 erp-filter-q">
                    <label class="form-label small mb-1">Cari Dokumen / Karyawan</label>
                    <input type="text" class="form-control form-control-sm" name="q" placeholder="No. dokumen, nama karyawan, catatan..." value="<?= e($q) ?>">
                </div>
                <div class="col-6 col-md-2 erp-filter-item">
                    <label class="form-label small mb-1">Dari Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="from" value="<?= e($from) ?>">
                </div>
                <div class="col-6 col-md-2 erp-filter-item">
                    <label class="form-label small mb-1">Sampai Tanggal</label>
                    <input type="text" class="form-control form-control-sm bg-white flatpickr-date" data-flatpickr-auto placeholder="dd-MMM-yyyy" name="to" value="<?= e($to) ?>">
                </div>
                <div class="col-6 col-md-2 erp-filter-item">
                    <label class="form-label small mb-1">Karyawan</label>
                    <select class="form-select form-select-sm ts-select" name="employee_id"
                        data-ts-url="<?= e(APP_URL) ?>/pages/employees/options.php?company_id=<?= (int) $empCidForOpts ?>&amp;status=all"
                        data-ts-placeholder="Semua Karyawan">
                        <option value="">Semua Karyawan</option>
                        <?php foreach ($empOpts as $eo): ?>
                            <option value="<?= (int) $eo['id'] ?>"<?= $empFilter === (int) $eo['id'] ? ' selected' : '' ?>><?= e((string) $eo['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if (is_super_admin()): ?>
                <div class="col-6 col-md-2 erp-filter-item">
                    <label class="form-label small mb-1">Perusahaan</label>
                    <select class="form-select form-select-sm" name="company_id" onchange="this.form.submit()">
                        <option value="0"<?= $filter_cid === 0 ? ' selected' : '' ?>>Semua Perusahaan</option>
                        <?php foreach ($compScope['companies'] as $co): ?>
                            <option value="<?= (int) $co['id'] ?>"<?= $filter_cid === (int) $co['id'] ? ' selected' : '' ?>>
                                <?= e(($co['code'] ?? '') . ' - ' . ($co['name'] ?? '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <?= ui_filter_actions(APP_URL . '/pages/hr/salary_adjustments/index.php', $isFiltered) ?>
            </form>
            <div class="d-flex flex-wrap align-items-center gap-1 mt-2 pt-2 border-top small">
                <span class="text-muted me-1">Periode cepat:</span>
                <a class="badge text-decoration-none <?= (!$allMode && $from === $defFrom && $to === $defTo) ? 'bg-primary text-white' : 'bg-light text-secondary border' ?>"
                   href="?<?= e(http_build_query($presetBase + ['from' => $defFrom, 'to' => $defTo])) ?>">Bulan Ini</a>
                <a class="badge text-decoration-none <?= (!$allMode && $from === date('Y-m-01', strtotime('-1 month')) && $to === date('Y-m-t', strtotime('-1 month'))) ? 'bg-primary text-white' : 'bg-light text-secondary border' ?>"
                   href="?<?= e(http_build_query($presetBase + ['from' => date('Y-m-01', strtotime('-1 month')), 'to' => date('Y-m-t', strtotime('-1 month'))])) ?>">Bulan Lalu</a>
                <a class="badge text-decoration-none <?= (!$allMode && $from === date('Y-01-01') && $to === date('Y-12-31')) ? 'bg-primary text-white' : 'bg-light text-secondary border' ?>"
                   href="?<?= e(http_build_query($presetBase + ['from' => date('Y-01-01'), 'to' => date('Y-12-31')])) ?>">Tahun Ini</a>
                <a class="badge text-decoration-none <?= $allMode ? 'bg-primary text-white' : 'bg-light text-secondary border' ?>"
                   href="?<?= e(http_build_query($presetBase + ['all' => '1'])) ?>">Semua Periode</a>
            </div>
        </div>
    </div>

    <?php if ($hasHistoryOutside): ?>
        <div class="alert alert-info py-2 px-3 small d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <span><i class="bi bi-info-circle me-1"></i>Belum ada catatan upah pada bulan berjalan (<?= e(tanggal_indo($defFrom)) ?> &ndash; <?= e(tanggal_indo($defTo)) ?>), tetapi perusahaan ini memiliki riwayat upah pada periode sebelumnya.</span>
            <a class="btn btn-sm btn-outline-primary py-0 px-2 text-nowrap" href="?<?= e(http_build_query($presetBase + ['all' => '1'])) ?>">Tampilkan Semua Periode</a>
        </div>
    <?php endif; ?>

    <div class="row g-2 g-md-3 mb-3">
        <div class="col-6 col-md-4">
            <div class="card shadow-sm border-0 h-100 bk-kpi-card">
                <div class="card-body d-flex justify-content-between align-items-center gap-2">
                    <div class="min-w-0 flex-grow-1">
                        <div class="text-muted small">Total Dokumen</div>
                        <div class="fs-5 fw-bold text-primary bk-kpi-value"><?= e(number_format($totalDocs, 0, ',', '.')) ?></div>
                    </div>
                    <i class="bi bi-file-earmark-text fs-3 text-primary opacity-50 d-none d-sm-inline-block flex-shrink-0"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4">
            <div class="card shadow-sm border-0 h-100 bk-kpi-card">
                <div class="card-body d-flex justify-content-between align-items-center gap-2">
                    <div class="min-w-0 flex-grow-1">
                        <div class="text-muted small">Total Rincian Karyawan</div>
                        <div class="fs-5 fw-bold text-info bk-kpi-value"><?= e(number_format($totalLines, 0, ',', '.')) ?></div>
                    </div>
                    <i class="bi bi-people fs-3 text-info opacity-50 d-none d-sm-inline-block flex-shrink-0"></i>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card shadow-sm border-0 h-100 bk-kpi-card">
                <div class="card-body d-flex justify-content-between align-items-center gap-2">
                    <div class="min-w-0 flex-grow-1">
                        <div class="text-muted small">Total Upah Dibayarkan</div>
                        <div class="fs-5 fw-bold text-danger bk-kpi-value"><?= e(rupiah($totalAmt)) ?></div>
                    </div>
                    <i class="bi bi-cash-stack fs-3 text-danger opacity-50 d-none d-sm-inline-block flex-shrink-0"></i>
                </div>
            </div>
        </div>
    </div>

    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'docs' ? ' active' : '' ?>" id="tabDocsBtn" data-bs-toggle="tab" data-bs-target="#tabDocsPane" type="button" role="tab">
                <i class="bi bi-list-ul me-1"></i>Daftar Dokumen (<?= e(number_format($totalDocs, 0, ',', '.')) ?>)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'recap' ? ' active' : '' ?>" id="tabRecapBtn" data-bs-toggle="tab" data-bs-target="#tabRecapPane" type="button" role="tab">
                <i class="bi bi-person-lines-fill me-1"></i>Rekap per Karyawan (<?= count($recapRows) ?>)
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade<?= $activeTab === 'docs' ? ' show active' : '' ?>" id="tabDocsPane" role="tabpanel">
            <div class="card shadow-sm border-0">
                <div class="table-responsive">
                    <table class="table table-hover table-sm mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Tanggal</th>
                                <th>No. Dokumen</th>
                                <?php if ($show_comp_col): ?><th>PT</th><?php endif; ?>
                                <th>Komponen</th>
                                <th>Karyawan Penerima</th>
                                <th class="text-end">Total Upah</th>
                                <th class="text-end">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r):
                            $docId = (int) $r['id'];
                            $prevList = $empPreviewByDoc[$docId] ?? [];
                            $prevNames = array_map(static fn (array $x): string => (string) $x['name'], array_slice($prevList, 0, 3));
                            $moreCnt = max(0, count($prevList) - 3);
                        ?>
                            <tr>
                                <td class="text-nowrap"><?= e(date('d-M-Y', strtotime((string) $r['date']))) ?></td>
                                <td class="text-nowrap">
                                    <a class="fw-semibold text-decoration-none" href="form.php?id=<?= $docId ?>"><?= e((string) $r['document_number']) ?></a>
                                    <?php if (!empty($r['cash_tx_id'])): ?>
                                        <span class="badge bg-success-subtle text-success border ms-1" title="Tersinkron ke Pengeluaran &amp; Buku Kas"><i class="bi bi-check2-circle me-1"></i>Buku Kas</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($show_comp_col): ?><td><span class="badge bg-light text-dark border"><?= e((string) ($r['company_code'] ?? '-')) ?></span></td><?php endif; ?>
                                <td class="text-nowrap"><?= e((string) $r['component_name']) ?></td>
                                <td>
                                    <span class="badge bg-primary-subtle text-primary border me-1"><?= (int) $r['employee_count'] ?> orang</span>
                                    <span class="small text-muted"><?= e(implode(', ', $prevNames)) ?><?= $moreCnt > 0 ? e(" (+{$moreCnt} lainnya)") : '' ?></span>
                                </td>
                                <td class="text-end text-nowrap fw-semibold text-danger"><?= e(rupiah((float) $r['total_amount'])) ?></td>
                                <td class="text-end text-nowrap">
                                    <a class="btn btn-sm btn-outline-primary" href="form.php?id=<?= $docId ?>" title="Detail / Ubah"><i class="bi bi-pencil-square"></i></a>
                                    <?php if ($canManage): ?>
                                        <form method="post" action="delete.php" class="d-inline" onsubmit="return confirm('Hapus dokumen upah ini? Entri pengeluaran terkait di Buku Kas juga akan ikut terhapus.')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="id" value="<?= $docId ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Hapus"><i class="bi bi-trash"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows): ?>
                            <tr><td colspan="<?= $show_comp_col ? 7 : 6 ?>" class="text-center text-muted py-4">Tidak ada dokumen upah pada filter ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($rows): ?>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="<?= $show_comp_col ? 5 : 4 ?>">Total Periode Filter (<?= number_format($totalDocs, 0, ',', '.') ?> dokumen)</td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($totalAmt)) ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
                <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                    <div class="small text-muted">
                        <?php if ($p['total'] > 0): ?>
                            Menampilkan <strong><?= number_format($p['offset'] + 1, 0, ',', '.') ?>&ndash;<?= number_format(min($p['total'], $p['offset'] + count($rows)), 0, ',', '.') ?></strong> dari <strong><?= number_format($p['total'], 0, ',', '.') ?></strong> dokumen
                        <?php else: ?>
                            Total <strong>0</strong> dokumen
                        <?php endif; ?>
                    </div>
                    <?= pagination_html($p, $pageQs) ?>
                </div>
            </div>
        </div>

        <div class="tab-pane fade<?= $activeTab === 'recap' ? ' show active' : '' ?>" id="tabRecapPane" role="tabpanel">
            <div class="card shadow-sm border-0">
                <div class="table-responsive">
                    <table class="table table-hover table-sm mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th style="width:40px;" class="text-center">#</th>
                                <?php if ($show_comp_col): ?><th>PT</th><?php endif; ?>
                                <th>Kode</th>
                                <th>Nama Karyawan</th>
                                <th>Jabatan / Posisi</th>
                                <th class="text-center">Jumlah Hari</th>
                                <th>Terakhir</th>
                                <th class="text-end">Rata-rata / Hari</th>
                                <th class="text-end">Total Diterima</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php
                        $recapGrand = 0.0;
                        $recapEntries = 0;
                        foreach ($recapRows as $idx => $rr):
                            $rTot = (float) $rr['total_amount'];
                            $rCnt = max(1, (int) $rr['entry_count']);
                            $recapGrand += $rTot;
                            $recapEntries += (int) $rr['entry_count'];
                        ?>
                            <tr>
                                <td class="text-center text-muted"><?= $idx + 1 ?></td>
                                <?php if ($show_comp_col): ?><td><span class="badge bg-light text-dark border"><?= e((string) $rr['company_code']) ?></span></td><?php endif; ?>
                                <td class="text-muted small"><?= e((string) $rr['emp_code']) ?></td>
                                <td class="fw-semibold">
                                    <a class="text-decoration-none" href="?<?= e(http_build_query($presetBase + ['employee_id' => (int) $rr['employee_id'], 'from' => $from, 'to' => $to] + ($allMode ? ['all' => '1'] : []))) ?>">
                                        <?= e((string) $rr['emp_name']) ?>
                                    </a>
                                </td>
                                <td class="small text-muted"><?= e((string) $rr['emp_role']) ?></td>
                                <td class="text-center"><span class="badge bg-secondary-subtle text-secondary border"><?= (int) $rr['entry_count'] ?></span></td>
                                <td class="text-nowrap small"><?= !empty($rr['last_date']) ? e(date('d-M-Y', strtotime((string) $rr['last_date']))) : '-' ?></td>
                                <td class="text-end text-nowrap text-muted"><?= e(rupiah($rTot / $rCnt)) ?></td>
                                <td class="text-end text-nowrap fw-semibold text-danger"><?= e(rupiah($rTot)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$recapRows): ?>
                            <tr><td colspan="<?= $show_comp_col ? 9 : 8 ?>" class="text-center text-muted py-4">Tidak ada rincian karyawan pada filter ini.</td></tr>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($recapRows): ?>
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="<?= $show_comp_col ? 5 : 4 ?>">Total Rekap (<?= count($recapRows) ?> karyawan)</td>
                                <td class="text-center"><?= number_format($recapEntries, 0, ',', '.') ?></td>
                                <td colspan="2"></td>
                                <td class="text-end text-nowrap text-danger"><?= e(rupiah($recapGrand)) ?></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
