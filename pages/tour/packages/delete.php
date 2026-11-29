<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.manage');
require_once __DIR__ . '/../_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('pages/tour/packages/index.php');
}
verify_csrf();
tour_ensure_schema();
$cid = active_company_id();
$id  = (int) ($_POST['id'] ?? 0);
if ($id <= 0 || $cid === null) {
    flash('error', 'Parameter paket tidak valid.');
    redirect('pages/tour/packages/index.php');
}
$st = db()->prepare('SELECT COUNT(*) FROM tour_bookings WHERE package_id = ? AND company_id = ?');
$st->bind_param('ii', $id, $cid);
$st->execute();
$used = (int) $st->get_result()->fetch_row()[0];
$st->close();

if ($used > 0) {
    $u = db()->prepare('UPDATE tour_packages SET is_active = 0, modified_date = NOW() WHERE id = ? AND company_id = ?');
    $u->bind_param('ii', $id, $cid);
    $u->execute();
    $u->close();
    flash('success', 'Paket sudah dipakai transaksi sehingga dinonaktifkan (diarsipkan).');
} else {
    $d = db()->prepare('DELETE FROM tour_packages WHERE id = ? AND company_id = ?');
    $d->bind_param('ii', $id, $cid);
    $d->execute();
    $d->close();
    flash('success', 'Paket wisata berhasil dihapus.');
}
redirect('pages/tour/packages/index.php');
