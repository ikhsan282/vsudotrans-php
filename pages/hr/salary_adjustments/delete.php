<?php
/** Hapus dokumen Upah & Gaji Harian beserta transaksi kas terkait (POST + CSRF + tenant scoped). */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/salary_adjustment_service.php';
salary_adj_require_manage();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('pages/hr/salary_adjustments/index.php');
}
verify_csrf();

$id  = (int) ($_POST['id'] ?? 0);
$row = salary_adj_find($id);
if (!$row) {
    flash('error', 'Dokumen upah harian tidak ditemukan.');
    redirect('pages/hr/salary_adjustments/index.php');
}
assert_company_access((int) $row['company_id']);

try {
    $usr = (string) (current_user()['name'] ?? current_user()['username'] ?? 'admin');
    if (salary_adj_delete($id, (int) $row['company_id'], $usr)) {
        flash('success', 'Dokumen upah harian berhasil dihapus dan pengeluaran Buku Kas telah disesuaikan.');
    } else {
        flash('error', 'Dokumen upah harian tidak ditemukan.');
    }
} catch (Throwable $ex) {
    flash('error', $ex->getMessage() ?: 'Gagal menghapus dokumen upah harian.');
}
redirect('pages/hr/salary_adjustments/index.php');
