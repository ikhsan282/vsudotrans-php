<?php
/** Hapus transaksi pengeluaran (POST + CSRF + tenant scoped). */
require_once __DIR__ . '/../../../config/config.php';
require_permission('finance.manage');
require_once __DIR__ . '/../_cash_query.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('pages/finance/expenses/index.php');
}
verify_csrf();

$id  = (int) ($_POST['id'] ?? 0);
$row = cash_tx_find($id);
if (!$row) {
    flash('error', 'Data pengeluaran tidak ditemukan.');
} elseif (($row['direction'] ?? '') !== 'out') {
    flash('error', 'Transaksi pemasukan tidak dapat dihapus melalui menu Pengeluaran.');
} elseif (($row['source_type'] ?? '') === 'booking_bbm') {
    flash('error', 'BBM sewa kendaraan tersinkron otomatis dari pemesanan rental dan hanya dapat diubah melalui detail booking asal.');
} elseif (($row['source_type'] ?? '') === 'salary_adjustment') {
    flash('error', 'Pengeluaran upah harian tersinkron otomatis dan hanya dapat diubah/dihapus melalui menu Upah & Gaji Harian.');
} elseif (!empty($row['source_type'])) {
    flash('error', 'Transaksi sinkronisasi otomatis tidak dapat dihapus manual.');
} elseif (finance_is_date_locked((int) $row['company_id'], (string) ($row['date'] ?? ''))) {
    $lockLbl = tanggal_indo((string) (finance_lock_info((int) $row['company_id'])['lock_date'] ?? ''));
    flash('error', 'Periode s/d ' . $lockLbl . ' sudah Tutup Buku. Transaksi ini tidak dapat dihapus.');
} else {
    $cid = (int) $row['company_id'];
    $st  = db()->prepare("DELETE FROM cash_transactions WHERE id = ? AND company_id = ? AND direction = 'out'");
    $st->bind_param('ii', $id, $cid);
    $st->execute();
    $deleted = $st->affected_rows;
    $st->close();
    if ($deleted > 0) {
        $unlockedLines = finance_unlock_commission_lines($id, $cid);
        if (!empty($row['proof_blob_path'])) {
            azure_blob_delete((string) $row['proof_blob_path']);
        }
        audit('kas.expense.delete', 'Hapus pengeluaran #' . $id . ' ' . ($row['date'] ?? '') . ' [' . ($row['category'] ?? '') . '] ' . rupiah((float) $row['amount']));
        $msg = 'Data pengeluaran berhasil dihapus.';
        if ($unlockedLines > 0) {
            $msg .= ' ' . $unlockedLines . ' baris komisi sopir/kru dikembalikan ke status Belum Dibayar.';
        }
        flash('success', $msg);
    } else {
        flash('error', 'Data pengeluaran tidak ditemukan.');
    }
}
redirect('pages/finance/expenses/index.php');
