<?php
/**
 * Pengeluaran: form Tambah / Ubah transaksi keluar menggunakan Master Kategori Kas.
 * Tersimpan ke `cash_transactions` (direction = 'out') agar otomatis sinkron dengan Buku Kas,
 * Laporan Keuangan, dan Dashboard.
 */
require_once __DIR__ . '/../../../config/config.php';
require_permission('finance.manage');
require_once __DIR__ . '/../_cash_query.php';

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$returnKey = (string) ($_GET['return'] ?? $_POST['return'] ?? 'expenses');
$returnMap = [
    'expenses'  => 'pages/finance/expenses/index.php',
    'cash'      => 'pages/finance/cash/index.php',
    'dashboard' => 'pages/dashboard/index.php',
    'dispatch'  => 'pages/reports/dispatch.php',
];
if (!isset($returnMap[$returnKey])) {
    $returnKey = 'expenses';
}
$returnPath = $returnMap[$returnKey];

$row = null;
if ($id > 0) {
    $row = cash_tx_find($id);
    if (!$row) {
        flash('error', 'Data pengeluaran tidak ditemukan.');
        redirect('pages/finance/expenses/index.php');
    }
    if (($row['direction'] ?? '') !== 'out') {
        flash('error', 'Transaksi pemasukan tidak dapat diubah melalui form Pengeluaran. Gunakan Buku Kas.');
        redirect('pages/finance/cash/form.php?id=' . $id);
    }
    if (!empty($row['source_type'])) {
        flash('error', 'Transaksi sinkronisasi otomatis tidak dapat diubah manual.');
        redirect('pages/finance/expenses/index.php');
    }
    $cid = (int) $row['company_id'];
} else {
    $activeCid = active_company_id();
    if ($activeCid !== null) {
        $cid = (int) $activeCid;
    } elseif (is_super_admin()) {
        $cid = (int) ($_POST['company_id'] ?? $_GET['company_id'] ?? 0);
        if ($cid <= 0) {
            $comps = accessible_companies();
            $cid = (int) ($comps[0]['id'] ?? 0);
        }
        if ($cid <= 0) {
            $cid = require_active_company();
        }
    } else {
        $cid = require_active_company();
    }
}

$masterCats    = cash_master_categories('out', $cid, true);
$validCatNames = array_column($masterCats, 'name');
$existingCat   = trim((string) ($row['category'] ?? ''));

$rawCostIdsStr = $row === null ? trim((string) ($_POST['commission_cost_ids'] ?? $_GET['cost_ids'] ?? '')) : '';
$reqCostIds    = array_values(array_unique(array_filter(array_map('intval', preg_split('/\s*,\s*/', $rawCostIdsStr) ?: []), static fn(int $v): bool => $v > 0)));
$linkedCostRows = [];
$linkedCostIds  = [];
$linkedCostSum  = 0.0;
$linkedEmpName  = '';

if ($row === null && $reqCostIds) {
    $ph   = implode(',', array_fill(0, count($reqCostIds), '?'));
    $typ  = 'i' . str_repeat('i', count($reqCostIds));
    $stCl = db()->prepare("SELECT bcl.id, bcl.booking_type, bcl.booking_id, bcl.cost_type, bcl.amount,
                                  COALESCE(e.name, '') AS emp_name,
                                  COALESCE(tb.document_number, rb.document_number, trb.document_number, '') AS doc_no,
                                  COALESCE(tb.date, rb.start_date, rb.date, trb.date, DATE(bcl.created_date)) AS trip_date
                             FROM booking_cost_lines bcl
                             LEFT JOIN employees e ON e.id = bcl.employee_id
                             LEFT JOIN travel_ticket_bookings tb ON bcl.booking_type = 'travel' AND tb.id = bcl.booking_id AND tb.company_id = bcl.company_id
                             LEFT JOIN rental_car_bookings rb ON bcl.booking_type = 'rental' AND rb.id = bcl.booking_id AND rb.company_id = bcl.company_id
                             LEFT JOIN tour_bookings trb ON bcl.booking_type = 'tour' AND trb.id = bcl.booking_id AND trb.company_id = bcl.company_id
                            WHERE bcl.company_id = ?
                              AND bcl.id IN ({$ph})
                              AND bcl.cost_type <> 'payment'
                              AND bcl.commission_cash_tx_id IS NULL
                              AND COALESCE((SELECT bsh.to_status FROM booking_status_history bsh WHERE bsh.booking_type = bcl.booking_type AND bsh.booking_id = bcl.booking_id ORDER BY bsh.id DESC LIMIT 1), 'draft') <> 'cancelled'
                            ORDER BY trip_date ASC, bcl.id ASC");
    $stCl->bind_param($typ, $cid, ...$reqCostIds);
    $stCl->execute();
    $linkedCostRows = $stCl->get_result()->fetch_all(MYSQLI_ASSOC);
    $stCl->close();
    foreach ($linkedCostRows as $lcr) {
        $linkedCostIds[] = (int) $lcr['id'];
        $linkedCostSum  += round((float) ($lcr['amount'] ?? 0), 2);
        if ($linkedEmpName === '' && !empty($lcr['emp_name'])) {
            $linkedEmpName = (string) $lcr['emp_name'];
        }
    }
    $linkedCostSum = round($linkedCostSum, 2);
}

$prefillCat = $row === null ? trim((string) ($_GET['category'] ?? '')) : '';
if ($prefillCat !== '' && !in_array($prefillCat, $validCatNames, true)) {
    $prefillCat = '';
}
$prefillDesc   = $row === null ? trim((string) ($_GET['description'] ?? '')) : '';
$prefillAmount = '';
if ($row === null && $linkedCostIds) {
    if ($prefillCat === '' && in_array('Biaya Komisi Karyawan', $validCatNames, true)) {
        $prefillCat = 'Biaya Komisi Karyawan';
    }
    $prefillAmount = number_format($linkedCostSum, 0, ',', '.');
    if ($prefillDesc === '') {
        $fromLbl = trim((string) ($_GET['from'] ?? ''));
        $toLbl   = trim((string) ($_GET['to'] ?? ''));
        $perLbl  = ($fromLbl !== '' && $toLbl !== '') ? " ({$fromLbl} s/d {$toLbl})" : '';
        $whoLbl  = $linkedEmpName !== '' ? (' ' . $linkedEmpName) : '';
        $docList = array_values(array_unique(array_filter(array_column($linkedCostRows, 'doc_no'))));
        $docHint = $docList ? (' · ' . implode(', ', array_slice($docList, 0, 5)) . (count($docList) > 5 ? '…' : '')) : '';
        $prefillDesc = 'Pembayaran komisi' . $whoLbl . $perLbl . $docHint;
    }
}

$form = [
    'date'            => (string) ($row['date'] ?? date('Y-m-d')),
    'amount_raw'      => $row !== null ? number_format((float) $row['amount'], 0, ',', '.') : $prefillAmount,
    'category_preset' => $row !== null ? $existingCat : $prefillCat,
    'description'     => (string) ($row['description'] ?? $prefillDesc),
];
$existingProof     = (string) ($row['proof_blob_path'] ?? '');
$editCommLineCount = ($id > 0) ? (int) (finance_cash_tx_commission_counts([$id])[$id] ?? 0) : 0;

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $form['date']            = trim((string) ($_POST['date'] ?? ''));
    $form['amount_raw']      = trim((string) ($_POST['amount'] ?? ''));
    $form['category_preset'] = trim((string) ($_POST['category_preset'] ?? $_POST['category'] ?? ''));
    $form['description']     = trim((string) ($_POST['description'] ?? ''));

    $chosenCategory = $form['category_preset'];
    $parsedAmount   = cash_parse_amount($form['amount_raw']);
    $isAllowedCat   = $chosenCategory !== ''
        && (in_array($chosenCategory, $validCatNames, true) || ($row !== null && $chosenCategory === $existingCat));

    if ($chosenCategory === '') {
        $errors[] = 'Kategori pengeluaran wajib dipilih.';
    } elseif (!$isAllowedCat) {
        $errors[] = 'Kategori wajib dipilih dari Master Kategori Kas.';
    }

    $savePayload = [
        'date'            => $form['date'],
        'direction'       => 'out',
        'amount'          => (string) $parsedAmount,
        'category'        => $chosenCategory,
        'description'     => $form['description'],
        'proof_blob_path' => $existingProof,
    ];
    $errors = array_merge($errors, cash_tx_validate($savePayload, $cid, $row['date'] ?? null));

    if (!$errors) {
        $proofRes = cash_handle_proof_upload($cid, 'expenses', $existingProof, !empty($_POST['remove_proof']));
        if (!empty($proofRes['error'])) {
            $errors[] = $proofRes['error'];
        } else {
            $savePayload['proof_blob_path'] = $proofRes['path'];
        }
    }

    if (!$errors) {
        $db = db();
        $db->begin_transaction();
        try {
            $savedId = cash_tx_save($id, $savePayload, $cid, $_SESSION['username'] ?? null);
            $markedLines = 0;
            if ($id === 0 && $linkedCostIds && strcasecmp($chosenCategory, 'Biaya Komisi Karyawan') === 0) {
                $phMark  = implode(',', array_fill(0, count($linkedCostIds), '?'));
                $typMark = 'ii' . str_repeat('i', count($linkedCostIds));
                $stMark  = $db->prepare("UPDATE booking_cost_lines SET commission_cash_tx_id = ? WHERE company_id = ? AND commission_cash_tx_id IS NULL AND id IN ({$phMark})");
                $stMark->bind_param($typMark, $savedId, $cid, ...$linkedCostIds);
                $stMark->execute();
                $markedLines = max(0, $stMark->affected_rows);
                $stMark->close();
            }
            $db->commit();

            audit('kas.expense.' . ($id > 0 ? 'update' : 'create'), 'Pengeluaran #' . $savedId . ' [' . $chosenCategory . '] ' . rupiah($parsedAmount) . ($markedLines > 0 ? " (tandai {$markedLines} baris komisi)" : ''));
            $okMsg = 'Pengeluaran (' . $chosenCategory . ' — ' . rupiah($parsedAmount) . ') berhasil ' . ($id > 0 ? 'diperbarui' : 'dicatat') . '.';
            if ($markedLines > 0) {
                $okMsg .= ' ' . $markedLines . ' baris komisi sopir/kru ditandai Sudah Dibayar.';
            }
            flash('success', $okMsg);
            if ($id === 0 && (string) ($_POST['save_and_new'] ?? '') === '1') {
                $nextQs = array_filter([
                    'return'     => $returnKey !== 'expenses' ? $returnKey : null,
                    'company_id' => (is_super_admin() && active_company_id() === null) ? $cid : null,
                ], static fn($v): bool => $v !== null);
                redirect('pages/finance/expenses/form.php' . ($nextQs ? '?' . http_build_query($nextQs) : ''));
            }
            redirect($returnPath);
        } catch (Throwable $e) {
            $db->rollback();
            $errors[] = $e->getMessage();
        }
    }
}

$active = 'expenses';
$title  = ($id > 0 ? 'Ubah' : 'Tambah') . ' Pengeluaran';
$hasLegacyCat = $row !== null && $existingCat !== '' && !in_array($existingCat, $validCatNames, true);
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-2 p-md-3">
    <?= finance_lock_banner_html($cid) ?>
    <?= ui_erp_toolbar(
        'Pengeluaran',
        'receipt-cutoff',
        $title,
        $id > 0 ? ['ID #' . $id, 'Kas Keluar'] : ['Kas Keluar'],
        [
            ['label' => 'Batal', 'icon' => 'arrow-left', 'href' => APP_URL . '/' . $returnPath, 'class' => 'btn-outline-secondary'],
            ['label' => 'Simpan', 'icon' => 'check2', 'type' => 'submit', 'form' => 'formExpense', 'class' => 'btn-danger'],
        ]
    ) ?>
    <?php if ($errors): ?>
        <div class="alert alert-danger py-2 mb-2"><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div>
    <?php endif; ?>
    <?php if ($row === null && $linkedCostRows): ?>
        <div class="alert alert-info py-2 px-3 small mb-2">
            <div class="fw-semibold mb-1"><i class="bi bi-check2-square me-1"></i>Melunasi <?= count($linkedCostRows) ?> baris komisi <?= $linkedEmpName !== '' ? 'untuk <strong>' . e($linkedEmpName) . '</strong>' : '' ?> (total <?= e(rupiah($linkedCostSum)) ?>):</div>
            <div class="text-muted">
                <?php foreach (array_slice($linkedCostRows, 0, 6) as $idx => $lcr): ?>
                    <?= $idx > 0 ? ' · ' : '' ?><?= e(($lcr['doc_no'] ?: ('#' . $lcr['booking_id'])) . ' (' . $lcr['cost_type'] . ': ' . rupiah((float) $lcr['amount']) . ')') ?>
                <?php endforeach; ?>
                <?php if (count($linkedCostRows) > 6): ?> · dan <?= count($linkedCostRows) - 6 ?> baris lainnya<?php endif; ?>
            </div>
        </div>
    <?php elseif ($editCommLineCount > 0): ?>
        <div class="alert alert-success py-2 px-3 small mb-2">
            <i class="bi bi-link-45deg me-1"></i>Transaksi pengeluaran ini melunasi <strong><?= $editCommLineCount ?> baris komisi sopir/kru</strong>. Menghapus transaksi ini akan membuka kembali status komisi tersebut menjadi <em>Belum Dibayar</em>.
        </div>
    <?php endif; ?>
    <form method="post" action="form.php<?= $id > 0 ? '?id=' . $id : '' ?>" id="formExpense" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="return" value="<?= e($returnKey) ?>">
        <?php if ($id === 0 && $linkedCostIds): ?>
            <input type="hidden" name="commission_cost_ids" value="<?= e(implode(',', $linkedCostIds)) ?>">
        <?php endif; ?>
        <?php if (is_super_admin() && $id === 0 && active_company_id() === null): ?>
            <input type="hidden" name="company_id" value="<?= $cid ?>">
        <?php endif; ?>
        <div class="erp-window-card">
            <ul class="nav nav-tabs erp-sub-tabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="tab-exp-detail" data-bs-toggle="tab" data-bs-target="#pane-exp-detail" type="button" role="tab">Detail</button>
                </li>
                <?php if ($id > 0): ?>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="tab-exp-audit" data-bs-toggle="tab" data-bs-target="#pane-exp-audit" type="button" role="tab">Audit Trail</button>
                    </li>
                <?php endif; ?>
            </ul>
            <div class="erp-content-body tab-content">
                <div class="tab-pane fade show active" id="pane-exp-detail" role="tabpanel">
                    <div class="row g-3">
                        <div class="col-lg-6">
                            <div class="rnt-panel h-100 mb-0">
                                <div class="rnt-panel-header"><i class="bi bi-cash-stack text-danger"></i> Rincian Pengeluaran</div>
                                <div class="rnt-panel-body">
                                    <?php if (is_super_admin() && $id === 0 && active_company_id() === null): ?>
                                    <div class="rnt-row">
                                        <div class="rnt-label">Perusahaan <span class="text-danger">*</span></div>
                                        <div class="rnt-field">
                                            <select class="form-select form-select-sm" name="company_id" onchange="window.location='form.php?return=<?= e(urlencode($returnKey)) ?>&company_id=' + encodeURIComponent(this.value)">
                                                <?php foreach (accessible_companies() as $co): ?>
                                                    <option value="<?= (int) $co['id'] ?>"<?= $cid === (int) $co['id'] ? ' selected' : '' ?>>
                                                        <?= e(($co['code'] ?? '') . ' - ' . ($co['name'] ?? '')) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                    <div class="rnt-row">
                                        <div class="rnt-label">Tanggal <span class="text-danger">*</span></div>
                                        <div class="rnt-field">
                                            <input class="form-control form-control-sm bg-white flatpickr-date" type="text" id="date" name="date" data-flatpickr-auto placeholder="dd-MMM-yyyy" value="<?= e($form['date']) ?>" required>
                                        </div>
                                    </div>
                                    <div class="rnt-row">
                                        <div class="rnt-label">Nominal (Rp) <span class="text-danger">*</span></div>
                                        <div class="rnt-field">
                                            <input class="form-control form-control-sm font-monospace" type="text" inputmode="numeric" id="amount" name="amount"
                                                   placeholder="mis. 250.000" value="<?= e($form['amount_raw']) ?>" required>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-6">
                            <div class="rnt-panel h-100 mb-0">
                                <div class="rnt-panel-header"><i class="bi bi-tags"></i> Kategori, Keterangan &amp; Bukti</div>
                                <div class="rnt-panel-body">
                                    <div class="rnt-row">
                                        <div class="rnt-label">Kategori <span class="text-danger">*</span></div>
                                        <div class="rnt-field">
                                            <select class="form-select form-select-sm" id="category_preset" name="category_preset" required>
                                                <option value="">— Pilih Kategori —</option>
                                                <?php if ($hasLegacyCat): ?>
                                                    <option value="<?= e($existingCat) ?>"<?= $form['category_preset'] === $existingCat ? ' selected' : '' ?>>
                                                        <?= e($existingCat) ?> (kategori lama)
                                                    </option>
                                                <?php endif; ?>
                                                <?php foreach ($masterCats as $mc): ?>
                                                    <option value="<?= e((string) $mc['name']) ?>"<?= $form['category_preset'] === $mc['name'] ? ' selected' : '' ?>>
                                                        <?= e('[' . $mc['code'] . '] ' . $mc['name']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <div class="form-text small text-muted mt-1">
                                                <a href="../cash_categories/index.php" class="text-decoration-none"><i class="bi bi-gear me-1"></i>Kelola Master Kategori Kas</a>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="rnt-row rnt-row-top">
                                        <div class="rnt-label">Keterangan</div>
                                        <div class="rnt-field">
                                            <textarea class="form-control form-control-sm rnt-ta-compact" id="description" name="description" rows="2" maxlength="1000"
                                                      placeholder="mis. Isi solar Hiace B 1234 XY di SPBU KM 57"><?= e($form['description']) ?></textarea>
                                            <div class="form-text small text-muted mt-1">
                                                <i class="bi bi-info-circle me-1"></i>Tercatat otomatis sebagai Kas Keluar di Buku Kas &amp; Laporan Keuangan.
                                            </div>
                                        </div>
                                    </div>
                                    <?= cash_render_proof_row($existingProof) ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php if ($id > 0): ?>
                    <div class="tab-pane fade" id="pane-exp-audit" role="tabpanel">
                        <?= ui_erp_audit_panel($row) ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="border-top bg-light px-3 py-2 d-flex flex-wrap justify-content-end gap-2">
                <a href="<?= e(APP_URL . '/' . $returnPath) ?>" class="btn btn-sm btn-outline-secondary">Batal</a>
                <?php if ($id === 0): ?>
                    <button type="submit" name="save_and_new" value="1" class="btn btn-sm btn-outline-danger">
                        <i class="bi bi-plus-circle me-1"></i>Simpan &amp; Tambah Lagi
                    </button>
                <?php endif; ?>
                <button type="submit" class="btn btn-sm btn-danger px-3">
                    <i class="bi bi-check2-circle me-1"></i><?= $id > 0 ? 'Perbarui Pengeluaran' : 'Simpan Pengeluaran' ?>
                </button>
            </div>
        </div>
    </form>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
