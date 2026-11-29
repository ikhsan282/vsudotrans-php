<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.manage');
require_once __DIR__ . '/../_helpers.php';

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
    $user    = (string) ($_SESSION['username'] ?? 'admin');
    $pkgId   = (int) ($_POST['package_id'] ?? 0);
    $brId    = !empty($_POST['branch_id']) ? (int) $_POST['branch_id'] : null;
    $code    = strtoupper(trim((string) ($_POST['code'] ?? '')));
    $sDate   = trim((string) ($_POST['start_date'] ?? ''));
    $eDate   = trim((string) ($_POST['end_date'] ?? $sDate));
    $depTime = substr(trim((string) ($_POST['departure_time'] ?? '06:30')), 0, 5) . ':00';
    $meetPt  = trim((string) ($_POST['meeting_point'] ?? ''));
    $qMax    = max(1, (int) ($_POST['quota_max'] ?? 20));
    $minGo   = max(1, (int) ($_POST['min_pax_go'] ?? 1));
    $ovPrice = trim((string) ($_POST['price_per_pax_override'] ?? '')) !== '' ? parse_rupiah_input($_POST['price_per_pax_override']) : null;
    $vehId   = !empty($_POST['vehicle_id']) ? (int) $_POST['vehicle_id'] : null;
    $drvId   = !empty($_POST['driver_id']) ? (int) $_POST['driver_id'] : null;
    $guideNm = trim((string) ($_POST['guide_name'] ?? ''));
    $guidePh = trim((string) ($_POST['guide_phone'] ?? ''));
    $status  = isset(tour_schedule_statuses()[$_POST['status'] ?? '']) ? (string) $_POST['status'] : 'open';
    $note    = trim((string) ($_POST['note'] ?? ''));

    if ($pkgId <= 0 || $code === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDate)) {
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
                        guide_name=?, guide_phone=?, status=?, note=?, modified_user=?, modified_date=NOW()
                    WHERE id=? AND company_id=?');
                $st->bind_param(
                    'iisssssiidiisssssii',
                    $brId, $pkgId, $code, $sDate, $eDate, $depTime, $meetPt,
                    $qMax, $minGo, $ovPrice, $vehId, $drvId,
                    $guideNm, $guidePh, $status, $note, $user, $id, $cid
                );
                $st->execute();
                $st->close();
                $targetId = $id;
            } else {
                $st = db()->prepare('INSERT INTO tour_schedules
                    (company_id, branch_id, package_id, code, start_date, end_date, departure_time, meeting_point,
                     quota_max, min_pax_go, price_per_pax_override, vehicle_id, driver_id, guide_name, guide_phone, status, note, created_user)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $st->bind_param(
                    'iiisssssiidiisssss',
                    $cid, $brId, $pkgId, $code, $sDate, $eDate, $depTime, $meetPt,
                    $qMax, $minGo, $ovPrice, $vehId, $drvId, $guideNm, $guidePh, $status, $note, $user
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

$packages = tour_package_options($cid);
$branches = tour_branch_options($cid);
$vehicles = opts_vehicles_detailed($cid, [$cid], null, null, 80);
$drivers  = db()->query("SELECT id, name, phone_number FROM employees WHERE company_id = {$cid} AND status = 'aktif' ORDER BY name ASC LIMIT 100")->fetch_all(MYSQLI_ASSOC);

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

            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold">Armada (Jika Overland / Jemputan)</label>
                <select name="vehicle_id" class="form-select form-select-sm">
                    <option value="">— Tidak Pakai Armada Sendiri —</option>
                    <?php foreach ($vehicles as $v): ?>
                        <option value="<?= (int) $v['id'] ?>" <?= (int) ($row['vehicle_id'] ?? 0) === (int) $v['id'] ? 'selected' : '' ?>><?= e((string) ($v['name'] ?? $v['vehicle_number'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold">Driver Internal</label>
                <select name="driver_id" class="form-select form-select-sm">
                    <option value="">— Opsional —</option>
                    <?php foreach ($drivers as $d): ?>
                        <option value="<?= (int) $d['id'] ?>" <?= (int) ($row['driver_id'] ?? 0) === (int) $d['id'] ? 'selected' : '' ?>><?= e((string) $d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold">Nama Tour Guide / TL</label>
                <input type="text" name="guide_name" class="form-control form-control-sm" value="<?= e((string) ($row['guide_name'] ?? '')) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold">HP Guide</label>
                <input type="text" name="guide_phone" class="form-control form-control-sm" value="<?= e((string) ($row['guide_phone'] ?? '')) ?>">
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
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
