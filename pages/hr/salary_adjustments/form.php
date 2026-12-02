<?php
/**
 * Form Buat / Detail / Ubah Upah & Gaji Harian (`salary_adjustments` + `salary_adjustment_employees`).
 * Setiap simpan otomatis mensinkronkan pengeluaran ke Buku Kas (`Biaya Gaji Karyawan`, source_type='salary_adjustment').
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/salary_adjustment_service.php';
require_once __DIR__ . '/../../travel/_helpers.php';

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$isEdit = $id > 0;
$canManage = salary_adj_can_manage();

if ($isEdit) {
    salary_adj_require_view();
    $doc = salary_adj_find($id);
    if (!$doc) {
        flash('error', 'Dokumen upah harian tidak ditemukan.');
        redirect('pages/hr/salary_adjustments/index.php');
    }
    assert_company_access((int) $doc['company_id']);
    $cid = (int) $doc['company_id'];
} else {
    salary_adj_require_manage();
    $cid = (int) (active_company_id() ?? 0);
    if ($cid <= 0) {
        flash('error', 'Pilih perusahaan aktif terlebih dahulu untuk mencatat upah harian.');
        redirect('pages/hr/salary_adjustments/index.php');
    }
    $doc = null;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        flash('error', 'Anda tidak memiliki izin mengubah data upah harian.');
        redirect('pages/hr/salary_adjustments/index.php');
    }
    verify_csrf();
    $datePost   = trim((string) ($_POST['date'] ?? date('Y-m-d')));
    $compIdPost = max(0, (int) ($_POST['payroll_component_id'] ?? 0));
    $docPost    = trim((string) ($_POST['document_number'] ?? ''));
    $notePost   = trim((string) ($_POST['note'] ?? ''));

    $empIdsIn  = is_array($_POST['emp_id'] ?? null) ? $_POST['emp_id'] : [];
    $amtsIn    = is_array($_POST['line_amount'] ?? null) ? $_POST['line_amount'] : [];
    $notesIn   = is_array($_POST['line_note'] ?? null) ? $_POST['line_note'] : [];
    $linesIn   = [];
    $maxLen = max(count($empIdsIn), count($amtsIn), count($notesIn));
    for ($i = 0; $i < $maxLen; $i++) {
        $amtClean = (float) preg_replace('/[^\d]/', '', (string) ($amtsIn[$i] ?? '0'));
        $linesIn[] = [
            'employee_id' => (int) ($empIdsIn[$i] ?? 0),
            'amount'      => $amtClean,
            'note'        => trim((string) ($notesIn[$i] ?? '')),
        ];
    }

    try {
        $usr = (string) (current_user()['name'] ?? current_user()['username'] ?? 'admin');
        $savedId = salary_adj_save($cid, $isEdit ? $id : null, [
            'date'                 => $datePost,
            'payroll_component_id' => $compIdPost,
            'document_number'      => $docPost,
            'note'                 => $notePost,
        ], $linesIn, $usr);
        flash('success', ($isEdit ? 'Perubahan' : 'Catatan') . ' upah harian berhasil disimpan & disinkronkan ke Buku Kas.');
        redirect('pages/hr/salary_adjustments/form.php?id=' . $savedId);
    } catch (Throwable $ex) {
        $err = $ex->getMessage() ?: 'Gagal menyimpan data upah harian.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formDate   = (string) ($_POST['date'] ?? date('Y-m-d'));
    $formCompId = max(0, (int) ($_POST['payroll_component_id'] ?? 0));
    $formDoc    = (string) ($_POST['document_number'] ?? '');
    $formNote   = (string) ($_POST['note'] ?? '');
    $rows       = [];
    $empIdsIn   = is_array($_POST['emp_id'] ?? null) ? $_POST['emp_id'] : [];
    $amtsIn     = is_array($_POST['line_amount'] ?? null) ? $_POST['line_amount'] : [];
    $notesIn    = is_array($_POST['line_note'] ?? null) ? $_POST['line_note'] : [];
    $maxLen     = max(count($empIdsIn), count($amtsIn), count($notesIn));
    for ($i = 0; $i < $maxLen; $i++) {
        $rows[] = [
            'employee_id' => (int) ($empIdsIn[$i] ?? 0),
            'amount'      => (float) preg_replace('/[^\d]/', '', (string) ($amtsIn[$i] ?? '0')),
            'note'        => (string) ($notesIn[$i] ?? ''),
        ];
    }
} elseif ($isEdit) {
    $formDate   = (string) $doc['date'];
    $formCompId = (int) ($doc['payroll_component_id'] ?? 0);
    $formDoc    = (string) $doc['document_number'];
    $formNote   = (string) ($doc['note'] ?? '');
    $rows       = salary_adj_lines($id, $cid);
} else {
    $formDate   = date('Y-m-d');
    $formCompId = 0;
    $formDoc    = '';
    $formNote   = '';
    $rows       = [['employee_id' => 0, 'amount' => 0, 'note' => '']];
}

$componentOpts = salary_adj_component_options($cid, $formCompId);
if ($formCompId === 0 && !empty($componentOpts)) {
    if ($isEdit && !empty($doc['component_name'])) {
        $docCompLower = mb_strtolower(trim((string) $doc['component_name']), 'UTF-8');
        foreach ($componentOpts as $co) {
            if (mb_strtolower(trim($co['name']), 'UTF-8') === $docCompLower) {
                $formCompId = (int) $co['id'];
                break;
            }
        }
    } else {
        $formCompId = (int) $componentOpts[0]['id'];
    }
}

$includeEmpIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['employee_id'] ?? 0), $rows))));
$lastTemplate  = !$isEdit ? salary_adj_last_template($cid) : [];
foreach ($lastTemplate as $lt) {
    $lid = (int) ($lt['employee_id'] ?? 0);
    if ($lid > 0 && !in_array($lid, $includeEmpIds, true)) {
        $includeEmpIds[] = $lid;
    }
}
$employees = opts_employees($cid, $includeEmpIds, 200);
$empMetaMap = [];
foreach ($employees as $em) {
    $empMetaMap[(int) $em['id']] = $em;
}

$sumInit = 0.0;
foreach ($rows as $r) {
    $sumInit += (float) ($r['amount'] ?? 0);
}

$active = 'salary_adjustments';
$title  = $isEdit ? ('Upah & Gaji Harian - ' . $doc['document_number']) : 'Catat Upah & Gaji Harian Baru';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-2 p-md-3 w-100 flex-grow-1 min-w-0">
    <!-- Top Action Toolbar -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if ($isEdit): ?>
                <?php if (!empty($doc['cash_tx_id'])): ?>
                    <span class="badge bg-success-subtle text-success border"><i class="bi bi-check2-circle me-1"></i>Tersinkron Buku Kas</span>
                <?php endif; ?>
                <span class="badge bg-info-subtle text-info-emphasis border" id="saHeaderCountBadge"><?= count($rows) ?> Karyawan</span>
            <?php else: ?>
                <span class="badge bg-secondary-subtle text-secondary border">Draft Baru</span>
            <?php endif; ?>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(APP_URL) ?>/pages/hr/salary_adjustments/index.php">
                <i class="bi bi-arrow-left me-1"></i><?= $isEdit ? 'Kembali' : 'Batal' ?>
            </a>
            <?php if ($canManage): ?>
                <button type="submit" form="salaryAdjForm" class="btn btn-primary btn-sm px-3">
                    <i class="bi bi-check2-circle me-1"></i><?= $isEdit ? 'Simpan Perubahan' : 'Simpan Upah Harian' ?>
                </button>
            <?php endif; ?>
            <?php if ($isEdit && $canManage): ?>
                <button type="submit" form="saDeleteForm" class="btn btn-outline-danger btn-sm" onclick="return confirm('Hapus dokumen upah ini beserta entri pengeluarannya di Buku Kas?');">
                    <i class="bi bi-trash me-1"></i>Hapus
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?= finance_lock_banner_html($cid) ?>

    <?php if ($err !== ''): ?>
        <div class="alert alert-danger py-2 px-3 small mb-2"><i class="bi bi-exclamation-triangle me-1"></i><?= e($err) ?></div>
    <?php endif; ?>

    <form id="salaryAdjForm" method="post" action="form.php<?= $isEdit ? ('?id=' . $id) : '' ?>">
        <?= csrf_field() ?>
        <?php if ($isEdit): ?>
            <input type="hidden" name="id" value="<?= $id ?>">
        <?php endif; ?>

        <div class="rnt-panel">
            <div class="rnt-panel-header">
                <span>Informasi Dokumen Upah</span>
            </div>
            <div class="rnt-panel-body">
                <div class="row g-3">
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold mb-1">Tanggal <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-sm bg-white flatpickr-date" name="date" value="<?= e($formDate) ?>" placeholder="dd-MMM-yyyy" required <?= $canManage ? '' : 'disabled' ?>>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label small fw-semibold mb-0">Komponen Upah <span class="text-danger">*</span></label>
                            <?php if (can('hr.view')): ?>
                                <a href="../payroll_components/index.php" class="small text-decoration-none" title="Kelola Master Komponen Gaji">Kelola Master</a>
                            <?php endif; ?>
                        </div>
                        <select class="form-select form-select-sm" name="payroll_component_id" required <?= $canManage ? '' : 'disabled' ?>>
                            <?php if (!$componentOpts): ?>
                                <option value="0" selected>Upah Dasar Harian</option>
                            <?php endif; ?>
                            <?php foreach ($componentOpts as $co):
                                $optId = (int) $co['id'];
                                $lbl   = ($co['code'] !== '' ? ($co['code'] . ' - ') : '') . $co['name'] . ((int) $co['is_active'] === 0 ? ' (Nonaktif)' : '');
                            ?>
                                <option value="<?= $optId ?>" <?= $optId === $formCompId ? 'selected' : '' ?>><?= e($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold mb-1">No. Dokumen</label>
                        <input type="text" class="form-control form-control-sm" name="document_number" value="<?= e($formDoc) ?>" maxlength="40" placeholder="Otomatis jika dikosongkan" <?= $canManage ? '' : 'readonly' ?>>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold mb-1">Catatan Umum</label>
                        <input type="text" class="form-control form-control-sm" name="note" value="<?= e($formNote) ?>" maxlength="2000" placeholder="Opsional — ikut tercatat di deskripsi pengeluaran Buku Kas" <?= $canManage ? '' : 'readonly' ?>>
                    </div>
                </div>
            </div>
        </div>

        <div class="rnt-panel mb-0">
            <div class="rnt-panel-header">
                <span>Rincian Upah per Karyawan</span>
                <?php if ($canManage): ?>
                    <div class="d-flex flex-wrap align-items-center gap-3">
                        <?php if (!$isEdit && !empty($lastTemplate)): ?>
                            <button type="button" class="rnt-header-action" id="btnCopyLastSa" title="Isi daftar karyawan &amp; nominal sesuai dokumen upah terakhir">
                                <i class="bi bi-copy me-1"></i>Salin dari Tanggal Terakhir (<?= count($lastTemplate) ?>)
                            </button>
                        <?php endif; ?>
                        <button type="button" class="rnt-header-action" id="btnAddSaRow">
                            <i class="bi bi-plus-lg me-1"></i>Tambah Baris
                        </button>
                    </div>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered mb-0 align-middle" id="saTable" style="font-size:.84rem;">
                    <thead class="table-light">
                        <tr>
                            <th style="width:36px;" class="text-center">#</th>
                            <th style="min-width:240px;">Karyawan</th>
                            <th style="width:200px;">Jabatan / Posisi</th>
                            <th style="width:180px;" class="text-end">Nominal (Rp)</th>
                            <th style="min-width:160px;">Catatan Baris</th>
                            <?php if ($canManage): ?><th style="width:42px;" class="text-center">Aksi</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="saTableBody">
                        <?php foreach ($rows as $idx => $ln):
                            $eid = (int) ($ln['employee_id'] ?? 0);
                            $amt = (float) ($ln['amount'] ?? 0);
                            $meta = $eid > 0 ? ($empMetaMap[$eid] ?? null) : null;
                            $roleTxt = $meta ? trim(implode(' · ', array_filter([(string) ($meta['job_title'] ?? ''), (string) ($meta['job_position'] ?? '')]))) : '';
                            if ($roleTxt === '' && (!empty($ln['job_title']) || !empty($ln['job_position']))) {
                                $roleTxt = trim(implode(' · ', array_filter([(string) ($ln['job_title'] ?? ''), (string) ($ln['job_position'] ?? '')])));
                            }
                        ?>
                        <tr class="sa-row">
                            <td class="text-center text-muted sa-row-num"><?= $idx + 1 ?></td>
                            <td>
                                <select class="form-select form-select-sm ts-select sa-emp-select" name="emp_id[]"
                                    data-ts-url="<?= e(APP_URL) ?>/pages/employees/options.php?company_id=<?= $cid ?>&amp;status=all"
                                    data-ts-placeholder="-- Pilih Karyawan --"
                                    <?= $canManage ? '' : 'disabled' ?>>
                                    <option value="">-- Pilih Karyawan --</option>
                                    <?php foreach ($employees as $emp):
                                        $sel = ((int) $emp['id'] === $eid) ? ' selected' : '';
                                        $empRole = trim(implode(' · ', array_filter([(string) ($emp['job_title'] ?? ''), (string) ($emp['job_position'] ?? '')])));
                                    ?>
                                        <option value="<?= (int) $emp['id'] ?>" data-role="<?= e($empRole) ?>"<?= $sel ?>><?= e((string) $emp['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input type="text" class="form-control form-control-sm bg-light sa-role-input" value="<?= e($roleTxt) ?>" readonly placeholder="-">
                            </td>
                            <td>
                                <input type="text" inputmode="numeric" class="form-control form-control-sm text-end fw-semibold sa-amt-display" value="<?= e(format_nominal($amt)) ?>" placeholder="0" <?= $canManage ? '' : 'readonly' ?>>
                                <input type="hidden" name="line_amount[]" class="sa-amt-value" value="<?= (int) round($amt) ?>">
                            </td>
                            <td>
                                <input type="text" class="form-control form-control-sm" name="line_note[]" value="<?= e((string) ($ln['note'] ?? '')) ?>" maxlength="500" placeholder="-" <?= $canManage ? '' : 'readonly' ?>>
                            </td>
                            <?php if ($canManage): ?>
                            <td class="text-center">
                                <button type="button" class="btn btn-sm btn-link text-danger p-0 btn-remove-sa" title="Hapus baris"><i class="bi bi-x-lg"></i></button>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <td colspan="2" class="py-2">
                                <span class="small text-muted" id="saRowCount"><?= count($rows) ?> baris</span>
                            </td>
                            <td class="py-2 text-end small fw-semibold text-muted">Total Upah</td>
                            <td class="py-2 text-end fw-bold">
                                <span id="saTotalDisplay">Rp <?= e(format_nominal($sumInit)) ?></span>
                            </td>
                            <td colspan="<?= $canManage ? 2 : 1 ?>"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </form>

    <?php if ($isEdit && $canManage): ?>
        <form id="saDeleteForm" method="post" action="delete.php" class="d-none">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $id ?>">
        </form>
    <?php endif; ?>
</main>

<template id="saEmpOptionsTpl">
    <option value="">-- Pilih Karyawan --</option>
    <?php foreach ($employees as $emp):
        $empRole = trim(implode(' · ', array_filter([(string) ($emp['job_title'] ?? ''), (string) ($emp['job_position'] ?? '')])));
    ?>
        <option value="<?= (int) $emp['id'] ?>" data-role="<?= e($empRole) ?>"><?= e((string) $emp['name']) ?></option>
    <?php endforeach; ?>
</template>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var tbody = document.getElementById('saTableBody');
    var totalEl = document.getElementById('saTotalDisplay');
    var countEl = document.getElementById('saRowCount');
    var badgeEl = document.getElementById('saHeaderCountBadge');
    var tplEl = document.getElementById('saEmpOptionsTpl');
    var tsUrl = <?= json_encode(APP_URL . '/pages/employees/options.php?company_id=' . $cid . '&status=all') ?>;
    var lastTpl = <?= json_encode(array_map(static fn (array $r): array => [
        'employee_id' => (int) $r['employee_id'],
        'amount'      => (int) round((float) $r['amount']),
        'note'        => (string) ($r['note'] ?? ''),
    ], $lastTemplate)) ?>;

    function fmtRp(n) {
        var v = Math.round(Number(n) || 0);
        return v.toLocaleString('id-ID');
    }
    function parseRp(s) {
        var clean = String(s || '').replace(/[^\d]/g, '');
        return clean ? parseInt(clean, 10) : 0;
    }
    function recalc() {
        if (!tbody) return;
        var rows = tbody.querySelectorAll('tr.sa-row');
        var sum = 0;
        rows.forEach(function (tr, i) {
            var num = tr.querySelector('.sa-row-num');
            if (num) num.textContent = String(i + 1);
            var hid = tr.querySelector('.sa-amt-value');
            sum += hid ? parseRp(hid.value) : 0;
        });
        if (totalEl) totalEl.textContent = 'Rp ' + fmtRp(sum);
        if (countEl) countEl.textContent = rows.length + ' baris';
        if (badgeEl) badgeEl.textContent = rows.length + ' Karyawan';
    }
    function syncRole(tr) {
        var sel = tr.querySelector('.sa-emp-select');
        var inp = tr.querySelector('.sa-role-input');
        if (!sel || !inp) return;
        var v = sel.tomselect ? String(sel.tomselect.getValue() || '') : String(sel.value || '');
        var role = '';
        if (v && sel.tomselect && sel.tomselect.options && sel.tomselect.options[v]) {
            var m = sel.tomselect.options[v];
            role = [m.job_title || '', m.job_position || ''].filter(Boolean).join(' · ');
        }
        if (!role && sel.selectedIndex >= 0) {
            var opt = sel.options[sel.selectedIndex];
            if (opt) role = opt.getAttribute('data-role') || '';
        }
        inp.value = role;
    }
    function bindRow(tr) {
        if (!tr || tr.dataset.saBound === '1') return;
        tr.dataset.saBound = '1';
        var sel = tr.querySelector('.sa-emp-select');
        if (sel) {
            if (typeof window.initTomSelect === 'function' && !sel.tomselect) {
                window.initTomSelect(sel);
            }
            if (sel.tomselect) {
                sel.tomselect.on('change', function () { syncRole(tr); });
            } else {
                sel.addEventListener('change', function () { syncRole(tr); });
            }
        }
        var disp = tr.querySelector('.sa-amt-display');
        var hid = tr.querySelector('.sa-amt-value');
        if (disp && hid && !disp.readOnly) {
            disp.addEventListener('input', function () {
                var num = parseRp(disp.value);
                hid.value = String(num);
                disp.value = num ? fmtRp(num) : '';
                recalc();
            });
            disp.addEventListener('blur', function () {
                var num = parseRp(disp.value);
                hid.value = String(num);
                disp.value = fmtRp(num);
                recalc();
            });
        }
        var rm = tr.querySelector('.btn-remove-sa');
        if (rm) {
            rm.addEventListener('click', function () {
                if (sel && sel.tomselect) {
                    try { sel.tomselect.destroy(); } catch (e) {}
                }
                tr.remove();
                recalc();
            });
        }
    }
    function addRow(empId, amt, note) {
        if (!tbody) return;
        var tr = document.createElement('tr');
        tr.className = 'sa-row';
        var optsHtml = tplEl ? tplEl.innerHTML : '<option value="">-- Pilih Karyawan --</option>';
        var amtNum = parseRp(amt || 0);
        tr.innerHTML =
            '<td class="text-center text-muted sa-row-num">1</td>' +
            '<td><select class="form-select form-select-sm ts-select sa-emp-select" name="emp_id[]" data-ts-url="' + tsUrl + '" data-ts-placeholder="-- Pilih Karyawan --">' + optsHtml + '</select></td>' +
            '<td><input type="text" class="form-control form-control-sm bg-light sa-role-input" value="" readonly placeholder="-"></td>' +
            '<td><input type="text" inputmode="numeric" class="form-control form-control-sm text-end fw-semibold sa-amt-display" value="' + fmtRp(amtNum) + '" placeholder="0"><input type="hidden" name="line_amount[]" class="sa-amt-value" value="' + amtNum + '"></td>' +
            '<td><input type="text" class="form-control form-control-sm" name="line_note[]" value="' + (note ? String(note).replace(/"/g, '&quot;') : '') + '" maxlength="500" placeholder="-"></td>' +
            '<td class="text-center"><button type="button" class="btn btn-sm btn-link text-danger p-0 btn-remove-sa" title="Hapus baris"><i class="bi bi-x-lg"></i></button></td>';
        tbody.appendChild(tr);
        var sel = tr.querySelector('.sa-emp-select');
        if (sel && empId) sel.value = String(empId);
        bindRow(tr);
        if (sel && empId && sel.tomselect) sel.tomselect.setValue(String(empId), true);
        syncRole(tr);
        recalc();
    }

    if (tbody) tbody.querySelectorAll('tr.sa-row').forEach(bindRow);
    recalc();

    var btnAdd = document.getElementById('btnAddSaRow');
    if (btnAdd) btnAdd.addEventListener('click', function () { addRow(0, 0, ''); });

    var btnCopy = document.getElementById('btnCopyLastSa');
    if (btnCopy && lastTpl.length) {
        btnCopy.addEventListener('click', function () {
            if (!tbody) return;
            tbody.querySelectorAll('tr.sa-row').forEach(function (tr) {
                var sel = tr.querySelector('.sa-emp-select');
                if (sel && sel.tomselect) { try { sel.tomselect.destroy(); } catch (e) {} }
                tr.remove();
            });
            lastTpl.forEach(function (item) {
                addRow(item.employee_id, item.amount, item.note || '');
            });
        });
    }
});
</script>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
