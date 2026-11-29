<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.manage');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid = active_company_id();
if ($cid === null) {
    flash('error', 'Pilih perusahaan aktif terlebih dahulu.');
    redirect('pages/tour/partners/index.php');
}

$id  = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$row = [
    'code' => '', 'name' => '', 'partner_type' => 'pulau', 'contact_person' => '',
    'phone' => '', 'bank_name' => '', 'bank_account' => '', 'bank_holder' => '',
    'address' => '', 'note' => '', 'is_active' => 1,
];
if ($id > 0) {
    $st = db()->prepare('SELECT * FROM tour_partners WHERE id = ? AND company_id = ? LIMIT 1');
    $st->bind_param('ii', $id, $cid);
    $st->execute();
    $found = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$found) {
        flash('error', 'Mitra tidak ditemukan.');
        redirect('pages/tour/partners/index.php');
    }
    $row = $found;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $user  = (string) ($_SESSION['username'] ?? 'admin');
    $code  = strtoupper(trim((string) ($_POST['code'] ?? '')));
    $name  = trim((string) ($_POST['name'] ?? ''));
    $ptype = trim((string) ($_POST['partner_type'] ?? 'pulau'));
    $cp    = trim((string) ($_POST['contact_person'] ?? ''));
    $ph    = trim((string) ($_POST['phone'] ?? ''));
    $bnk   = trim((string) ($_POST['bank_name'] ?? ''));
    $bacc  = trim((string) ($_POST['bank_account'] ?? ''));
    $bhld  = trim((string) ($_POST['bank_holder'] ?? ''));
    $addr  = trim((string) ($_POST['address'] ?? ''));
    $note  = trim((string) ($_POST['note'] ?? ''));
    $act   = !empty($_POST['is_active']) ? 1 : 0;

    if ($name === '') {
        flash('error', 'Nama mitra wajib diisi.');
    } else {
        if ($code === '') {
            $code = 'MTR-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 6));
        }
        if ($id > 0) {
            $st = db()->prepare('UPDATE tour_partners SET code=?, name=?, partner_type=?, contact_person=?, phone=?, bank_name=?, bank_account=?, bank_holder=?, address=?, note=?, is_active=?, modified_user=?, modified_date=NOW() WHERE id=? AND company_id=?');
            $st->bind_param('ssssssssssisii', $code, $name, $ptype, $cp, $ph, $bnk, $bacc, $bhld, $addr, $note, $act, $user, $id, $cid);
            $st->execute();
            $st->close();
        } else {
            $st = db()->prepare('INSERT INTO tour_partners (company_id, code, name, partner_type, contact_person, phone, bank_name, bank_account, bank_holder, address, note, is_active, created_user) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $st->bind_param('issssssssssis', $cid, $code, $name, $ptype, $cp, $ph, $bnk, $bacc, $bhld, $addr, $note, $act, $user);
            $st->execute();
            $st->close();
        }
        flash('success', "Mitra wisata {$name} berhasil disimpan.");
        redirect('pages/tour/partners/index.php');
    }
}

$active = 'tour_partners';
$title  = $id > 0 ? ('Edit Mitra: ' . $row['name']) : 'Tambah Mitra Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1" style="max-width:900px">
    <?= ui_page_header($title, ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Mitra & HPP Wisata' => 'pages/tour/partners/index.php', $id > 0 ? 'Edit' : 'Baru' => null]) ?>
    <div class="card shadow-sm border-0"><div class="card-body">
        <form method="post" class="row g-3">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $id ?>">
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold">Kode Mitra</label>
                <input type="text" name="code" class="form-control form-control-sm text-uppercase" value="<?= e((string) $row['code']) ?>" placeholder="MTR-PARI">
            </div>
            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold">Nama Mitra / Vendor *</label>
                <input type="text" name="name" class="form-control form-control-sm" value="<?= e((string) $row['name']) ?>" required>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">Jenis Vendor</label>
                <select name="partner_type" class="form-select form-select-sm">
                    <?php foreach (tour_partner_types() as $k => $v): ?>
                        <option value="<?= e($k) ?>" <?= ($row['partner_type'] ?? '') === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">PIC / Kontak</label>
                <input type="text" name="contact_person" class="form-control form-control-sm" value="<?= e((string) ($row['contact_person'] ?? '')) ?>">
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">No. HP / WhatsApp</label>
                <input type="text" name="phone" class="form-control form-control-sm" value="<?= e((string) ($row['phone'] ?? '')) ?>">
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">Bank Pembayaran</label>
                <input type="text" name="bank_name" class="form-control form-control-sm" value="<?= e((string) ($row['bank_name'] ?? '')) ?>" placeholder="BCA / BRI / Mandiri">
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">No. Rekening</label>
                <input type="text" name="bank_account" class="form-control form-control-sm" value="<?= e((string) ($row['bank_account'] ?? '')) ?>">
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label small fw-semibold">Atas Nama Rekening</label>
                <input type="text" name="bank_holder" class="form-control form-control-sm" value="<?= e((string) ($row['bank_holder'] ?? '')) ?>">
            </div>
            <div class="col-12 col-md-4 d-flex align-items-end">
                <div class="form-check form-switch mb-1">
                    <input class="form-check-input" type="checkbox" name="is_active" value="1" id="ptAct" <?= !empty($row['is_active']) ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="ptAct">Mitra Aktif</label>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label small fw-semibold">Catatan / Alamat</label>
                <textarea name="note" rows="3" class="form-control form-control-sm"><?= e((string) ($row['note'] ?? '')) ?></textarea>
            </div>
            <div class="col-12 d-flex justify-content-end gap-2">
                <a href="index.php" class="btn btn-outline-secondary">Batal</a>
                <button type="submit" class="btn btn-primary">Simpan Mitra</button>
            </div>
        </form>
    </div></div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
