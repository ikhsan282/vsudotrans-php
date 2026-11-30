<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.manage');
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../travel/_helpers.php';

tour_ensure_schema();
$cid = active_company_id();
if ($cid === null) {
    flash('error', 'Pilih perusahaan aktif terlebih dahulu.');
    redirect('pages/tour/schedules/index.php');
}

$id  = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$row = [
    'package_id'             => (int) ($_GET['package_id'] ?? 0),
    'branch_id'              => null,
    'code'                   => 'OT-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3)),
    'start_date'             => date('Y-m-d', strtotime('+7 days')),
    'end_date'               => date('Y-m-d', strtotime('+8 days')),
    'departure_time'         => '06:30',
    'meeting_point'          => '',
    'quota_max'              => 20,
    'min_pax_go'             => 10,
    'price_per_pax_override' => '',
    'vehicle_id'             => 0,
    'driver_id'              => 0,
    'guide_employee_id'      => 0,
    'guide_name'             => '',
    'guide_phone'            => '',
    'status'                 => 'open',
    'note'                   => '',
];
if ($id > 0) {
    $st = db()->prepare('SELECT * FROM tour_schedules WHERE id = ? AND company_id = ? LIMIT 1');
    $st->bind_param('ii', $id, $cid);
    $st->execute();
    $found = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$found) {
        flash('error', 'Jadwal Open Trip tidak ditemukan.');
        redirect('pages/tour/schedules/index.php');
    }
    $row = $found;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $user       = (string) ($_SESSION['username'] ?? 'admin');
    $pkgId      = (int) ($_POST['package_id'] ?? 0);
    $brId       = !empty($_POST['branch_id']) ? (int) $_POST['branch_id'] : null;
    $code       = strtoupper(trim((string) ($_POST['code'] ?? '')));
    $sDate      = trim((string) ($_POST['start_date'] ?? ''));
    $eDate      = trim((string) ($_POST['end_date'] ?? $sDate));
    $depTime    = substr(trim((string) ($_POST['departure_time'] ?? '06:30')), 0, 5) . ':00';
    $meetPt     = trim((string) ($_POST['meeting_point'] ?? ''));
    $qMax       = max(1, (int) ($_POST['quota_max'] ?? 20));
    $minGo      = max(1, (int) ($_POST['min_pax_go'] ?? 1));
    $ovPrice    = trim((string) ($_POST['price_per_pax_override'] ?? '')) !== '' ? parse_rupiah_input($_POST['price_per_pax_override']) : null;
    $vehId      = null;
    $drvId      = null;
    $guideEmpId = !empty($_POST['guide_employee_id']) ? (int) $_POST['guide_employee_id'] : null;
    $guideNm    = '';
    $guidePh    = '';
    $status     = isset(tour_schedule_statuses()[$_POST['status'] ?? '']) ? (string) $_POST['status'] : 'open';
    $note       = trim((string) ($_POST['note'] ?? ''));

    $guideValid = true;
    if ($guideEmpId !== null) {
        $stEmp = db()->prepare('SELECT id, name, phone_number FROM employees WHERE id = ? AND company_id = ? LIMIT 1');
        $stEmp->bind_param('ii', $guideEmpId, $cid);
        $stEmp->execute();
        $empRow = $stEmp->get_result()->fetch_assoc();
        $stEmp->close();
        if ($empRow) {
            $guideNm = trim((string) $empRow['name']);
            $guidePh = trim((string) ($empRow['phone_number'] ?? ''));
        } else {
            $guideValid = false;
            flash('error', 'Tour Guide yang dipilih tidak ditemukan pada Master Karyawan perusahaan ini.');
        }
    }

    if (!$guideValid) {
        $row['guide_employee_id'] = (int) ($guideEmpId ?? 0);
    } elseif ($pkgId <= 0 || $code === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDate)) {
        flash('error', 'Paket, Kode Batch, dan Tanggal Berangkat wajib diisi.');
    } else {
        if ($eDate < $sDate) {
            $eDate = $sDate;
        }
        try {
            if ($id > 0) {
                $st = db()->prepare('UPDATE tour_schedules
                    SET branch_id=?, package_id=?, code=?, start_date=?, end_date=?, departure_time=?, meeting_point=?,
                        quota_max=?, min_pax_go=?, price_per_pax_override=?, vehicle_id=?, driver_id=?,
                        guide_employee_id=?, guide_name=?, guide_phone=?, status=?, note=?, modified_user=?, modified_date=NOW()
                    WHERE id=? AND company_id=?');
                $st->bind_param(
                    'iisssssiidiiisssssii',
                    $brId, $pkgId, $code, $sDate, $eDate, $depTime, $meetPt,
                    $qMax, $minGo, $ovPrice, $vehId, $drvId,
                    $guideEmpId, $guideNm, $guidePh, $status, $note, $user, $id, $cid
                );
                $st->execute();
                $st->close();
                $targetId = $id;
            } else {
                $st = db()->prepare('INSERT INTO tour_schedules
                    (company_id, branch_id, package_id, code, start_date, end_date, departure_time, meeting_point,
                     quota_max, min_pax_go, price_per_pax_override, vehicle_id, driver_id, guide_employee_id, guide_name, guide_phone, status, note, created_user)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $st->bind_param(
                    'iiisssssiidiiisssss',
                    $cid, $brId, $pkgId, $code, $sDate, $eDate, $depTime, $meetPt,
                    $qMax, $minGo, $ovPrice, $vehId, $drvId, $guideEmpId, $guideNm, $guidePh, $status, $note, $user
                );
                $st->execute();
                $targetId = (int) db()->insert_id;
                $st->close();
            }
            flash('success', "Jadwal Open Trip {$code} berhasil disimpan.");
            redirect('pages/tour/schedules/detail.php?id=' . $targetId);
        } catch (Throwable $ex) {
            flash('error', 'Gagal menyimpan jadwal: ' . $ex->getMessage());
        }
    }
}

$packages    = tour_package_options($cid);
$branches    = tour_branch_options($cid);
$selGuideId  = (int) ($row['guide_employee_id'] ?? 0);
$employees   = opts_employees($cid, $selGuideId > 0 ? [$selGuideId] : [], 50);
$empMetaMap  = [];
$empIds      = array_values(array_filter(array_map(static fn ($e): int => (int) ($e['id'] ?? 0), $employees)));
if ($empIds) {
    $ph   = implode(',', array_fill(0, count($empIds), '?'));
    $stEm = db()->prepare("SELECT id, phone_number, COALESCE(employment_type, 'Internal') AS employment_type FROM employees WHERE company_id = ? AND id IN ({$ph})");
    $stEm->bind_param('i' . str_repeat('i', count($empIds)), $cid, ...$empIds);
    $stEm->execute();
    foreach ($stEm->get_result()->fetch_all(MYSQLI_ASSOC) as $emr) {
        $empMetaMap[(int) $emr['id']] = $emr;
    }
    $stEm->close();
}
$selGuidePh = $selGuideId > 0
    ? trim((string) ($empMetaMap[$selGuideId]['phone_number'] ?? ($row['guide_phone'] ?? '')))
    : '';

$active = 'tour_schedules';
$title  = $id > 0 ? ('Edit Batch: ' . $row['code']) : 'Buat Jadwal Open Trip';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1" style="max-width:960px">
    <?= ui_page_header($title, ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Jadwal Open Trip' => 'pages/tour/schedules/index.php', $id > 0 ? 'Edit' : 'Baru' => null]) ?>
    <div class="card shadow-sm border-0"><div class="card-body">
        <form method="post" class="row g-3">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $id ?>">
            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold">Paket Wisata *</label>
                <select name="package_id" class="form-select form-select-sm" required>
                    <option value="">— Pilih Paket Wisata —</option>
                    <?php foreach ($packages as $pk): ?>
                        <option value="<?= (int) $pk['id'] ?>" <?= (int) $row['package_id'] === (int) $pk['id'] ? 'selected' : '' ?>>
                            <?= e('[' . ($pk['trip_mode'] === 'open_trip' ? 'Open' : 'Private') . '] ' . $pk['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">Kode Batch *</label>
                <input type="text" name="code" class="form-control form-control-sm text-uppercase" value="<?= e((string) $row['code']) ?>" required>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold">Status Batch</label>
                <select name="status" class="form-select form-select-sm">
                    <?php foreach (tour_schedule_statuses() as $k => $v): ?>
                        <option value="<?= e($k) ?>" <?= ($row['status'] ?? 'open') === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold">Tanggal Berangkat *</label>
                <input type="date" name="start_date" class="form-control form-control-sm" value="<?= e((string) $row['start_date']) ?>" required>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold">Tanggal Pulang *</label>
                <input type="date" name="end_date" class="form-control form-control-sm" value="<?= e((string) $row['end_date']) ?>" required>
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-semibold">Jam Kumpul</label>
                <input type="time" name="departure_time" class="form-control form-control-sm" value="<?= e(substr((string) ($row['departure_time'] ?? '06:30'), 0, 5)) ?>">
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-semibold">Kuota Maks *</label>
                <input type="number" min="1" name="quota_max" class="form-control form-control-sm" value="<?= (int) $row['quota_max'] ?>">
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-semibold">Min. Jalan</label>
                <input type="number" min="1" name="min_pax_go" class="form-control form-control-sm" value="<?= (int) $row['min_pax_go'] ?>">
            </div>

            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold">Meeting Point</label>
                <input type="text" name="meeting_point" class="form-control form-control-sm" value="<?= e((string) ($row['meeting_point'] ?? '')) ?>" placeholder="Kosongkan untuk ikut default paket">
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">Harga Khusus Batch / Pax (Opsional)</label>
                <input type="text" inputmode="numeric" name="price_per_pax_override" class="form-control form-control-sm js-rupiah-input text-end" data-allow-empty="1" value="<?= ($row['price_per_pax_override'] !== null && (float) $row['price_per_pax_override'] > 0) ? e(format_nominal((float) $row['price_per_pax_override'])) : '' ?>" placeholder="Ikut harga master paket">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold">Cabang</label>
                <select name="branch_id" class="form-select form-select-sm">
                    <option value="">— Pusat —</option>
                    <?php foreach ($branches as $br): ?>
                        <option value="<?= (int) $br['id'] ?>" <?= (int) ($row['branch_id'] ?? 0) === (int) $br['id'] ? 'selected' : '' ?>><?= e((string) $br['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-12 col-md-8">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <label for="tourSchedGuideSelect" class="form-label small fw-semibold mb-0">Tour Guide / TL (Master Karyawan)</label>
                    <a href="<?= e(APP_URL) ?>/pages/employees/form.php" target="_blank" rel="noopener" class="small text-decoration-none">
                        <i class="bi bi-person-plus me-1"></i>Tambah di Master Karyawan
                    </a>
                </div>
                <select name="guide_employee_id" id="tourSchedGuideSelect" class="form-select form-select-sm ts-select"
                        data-ts-url="<?= e(APP_URL) ?>/pages/employees/options.php"
                        data-ts-company="<?= (int) $cid ?>"
                        data-ts-limit="30"
                        data-ts-dropdown-parent="body"
                        data-ts-placeholder="Cari nama, kode, atau nomor HP Tour Guide...">
                    <option value="">— Belum Ditentukan —</option>
                    <?php foreach ($employees as $emp):
                        $eid   = (int) ($emp['id'] ?? 0);
                        $eMeta = $empMetaMap[$eid] ?? [];
                        $ePh   = trim((string) ($eMeta['phone_number'] ?? ''));
                        $eType = (($eMeta['employment_type'] ?? 'Internal') === 'Eksternal') ? 'Mitra' : 'Internal';
                        $ePos  = trim((string) ($emp['job_position'] ?? ''));
                        $lbl   = (string) ($emp['name'] ?? '')
                               . ($ePos !== '' ? ' · ' . $ePos : '')
                               . ' [' . $eType . ']'
                               . ($ePh !== '' ? ' · ' . $ePh : '');
                    ?>
                        <option value="<?= $eid ?>" data-phone="<?= e($ePh) ?>" <?= $selGuideId === $eid ? 'selected' : '' ?>>
                            <?= e($lbl) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($selGuideId <= 0 && !empty($row['guide_name'])): ?>
                    <div class="form-text text-warning-emphasis">
                        Data lama: <strong><?= e((string) $row['guide_name']) ?></strong><?= !empty($row['guide_phone']) ? ' (' . e((string) $row['guide_phone']) . ')' : '' ?> — pilih dari Master Karyawan untuk menyinkronkan.
                    </div>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold">HP Guide (Otomatis)</label>
                <input type="text" id="tourSchedGuidePhonePreview" class="form-control form-control-sm bg-light font-monospace" readonly
                       value="<?= e($selGuidePh !== '' ? $selGuidePh : '—') ?>">
            </div>
            <div class="col-12">
                <label class="form-label small fw-semibold">Catatan Batch</label>
                <textarea name="note" rows="2" class="form-control form-control-sm"><?= e((string) ($row['note'] ?? '')) ?></textarea>
            </div>
            <div class="col-12 d-flex justify-content-end gap-2">
                <a href="index.php" class="btn btn-outline-secondary">Batal</a>
                <button type="submit" class="btn btn-primary">Simpan Jadwal Batch</button>
            </div>
        </form>
    </div></div>
</main>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const sel = document.getElementById('tourSchedGuideSelect');
    const out = document.getElementById('tourSchedGuidePhonePreview');
    if (!sel || !out) return;
    const syncPhone = () => {
        const val = sel.tomselect ? String(sel.tomselect.getValue() || '') : String(sel.value || '');
        if (!val) {
            out.value = '—';
            return;
        }
        let ph = '';
        if (sel.tomselect && sel.tomselect.options && sel.tomselect.options[val]) {
            ph = sel.tomselect.options[val].phone || '';
        }
        if (!ph) {
            const opt = sel.querySelector('option[value="' + val.replace(/"/g, '') + '"]');
            if (opt) ph = opt.dataset.phone || '';
        }
        out.value = ph || 'Belum diisi di Master Karyawan';
    };
    sel.addEventListener('change', syncPhone);
    syncPhone();
});
</script>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
