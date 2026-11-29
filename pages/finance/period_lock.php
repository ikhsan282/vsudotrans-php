<?php
/**
 * Tutup Buku Bulanan (Period Lock) per perusahaan (POST + CSRF + finance.manage).
 * action = 'lock' (set finance_lock_date) | 'unlock' (reset NULL).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('finance.manage');
require_once __DIR__ . '/../../includes/finance_sync.php';

$returnTo = trim((string) ($_POST['return_to'] ?? $_GET['return_to'] ?? 'pages/reports/finance.php'));
if ($returnTo === '' || str_starts_with($returnTo, 'http') || str_starts_with($returnTo, '//') || !str_starts_with($returnTo, 'pages/')) {
    $returnTo = 'pages/reports/finance.php';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($returnTo);
}
verify_csrf();

$cid = (int) ($_POST['company_id'] ?? active_company_id() ?? 0);
if ($cid <= 0) {
    flash('error', 'Pilih perusahaan terlebih dahulu untuk mengelola Tutup Buku.');
    redirect($returnTo);
}
assert_company_access($cid);

$action   = (string) ($_POST['action'] ?? 'lock');
$lockDate = trim((string) ($_POST['lock_date'] ?? ''));
$lockNote = trim((string) ($_POST['lock_note'] ?? ''));
$user     = $_SESSION['username'] ?? null;

try {
    if ($action === 'unlock') {
        finance_set_lock_date($cid, null, $lockNote, $user);
        flash('success', 'Kunci Tutup Buku berhasil dibuka.');
    } else {
        if ($lockDate === '') {
            throw new InvalidArgumentException('Tanggal Tutup Buku wajib diisi.');
        }
        finance_set_lock_date($cid, $lockDate, $lockNote, $user);
        flash('success', 'Tutup Buku berhasil dikunci s/d ' . tanggal_indo($lockDate) . '.');
    }
} catch (Throwable $e) {
    flash('error', $e->getMessage());
}

redirect($returnTo);
