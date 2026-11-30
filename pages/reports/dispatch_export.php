<?php
/**
 * Export Laporan Penjadwalan Driver: ?format=csv | ?format=xlsx + filter yang
 * sama dengan halaman (pola sama dengan operations_export.php).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_dispatch_query.php';

$f   = report_ui_filter($_GET);
$fmt = (string) ($_GET['format'] ?? 'xlsx');
$fmt = in_array($fmt, ['csv', 'xlsx', 'pdf', 'html'], true) ? $fmt : 'xlsx';
$sub = report_period_subtitle($f);
$data = dispatch_all($f);

$sum = $data['summary'];
$drv = $data['drivers'];
$det = $data['details'];
$dt  = dispatch_totals($drv, ['tugas', 'selesai', 'berjalan', 'hari', 'komisi', 'komisi_paid', 'komisi_unpaid']);

$jenis = static fn(string $t): string => match ($t) { 'rental' => 'Rental', 'tour' => 'Paket Wisata', default => 'Travel' };

$table = [];
array_unshift($table, ['Ringkasan', ''], ['Periode', $f['from'] . ' s/d ' . $f['to']],
    ['Jenis Booking', $f['booking_type']], ['Total Penugasan', $sum['total']],
    ['Selesai', $sum['selesai']], ['Sedang Jalan', $sum['berjalan']],
    ['Driver Aktif', $sum['driver']],
    ['Total Hak Komisi', (float) ($sum['total_komisi'] ?? 0)],
    ['Komisi Sudah Dibayar', (float) ($sum['total_komisi_paid'] ?? 0)],
    ['Komisi Belum Dibayar', (float) ($sum['total_komisi_unpaid'] ?? 0)], ['']);

$table[] = ['Beban Kerja & Hak Komisi per Driver', ''];
$table[] = ['Driver', 'Kode', 'Tugas', 'Selesai', 'Berjalan', 'Hari Bertugas', 'Hak Komisi', 'Sudah Dibayar', 'Belum Dibayar'];
foreach ($drv as $r) {
    $table[] = [(string) $r['name'], (string) $r['code'], (int) $r['tugas'],
        (int) $r['selesai'], (int) $r['berjalan'], (int) $r['hari'],
        (float) ($r['komisi'] ?? 0), (float) ($r['komisi_paid'] ?? 0), (float) ($r['komisi_unpaid'] ?? 0)];
}
$table[] = ['TOTAL', '', $dt['tugas'], $dt['selesai'], $dt['berjalan'], $dt['hari'],
    (float) ($dt['komisi'] ?? 0), (float) ($dt['komisi_paid'] ?? 0), (float) ($dt['komisi_unpaid'] ?? 0)];
$table[] = [''];

$table[] = ['Detail Penugasan', ''];
$table[] = ['Mulai', 'Driver', 'Kendaraan', 'Jenis', 'No. Dokumen', 'Status', 'Durasi (menit)', 'Catatan'];
foreach ($det as $r) {
    $table[] = [dispatch_when($r['started_at']), (string) ($r['driver_name'] ?? '-'),
        (string) ($r['vehicle_number'] ?? '-'), $jenis((string) $r['booking_type']),
        (string) ($r['document_number'] ?? '-'), dispatch_status_label($r['ended_at']),
        dispatch_duration($r['started_at'], $r['ended_at']) ?? '', (string) ($r['reason'] ?? '')];
}
$table[] = ['TOTAL PENUGASAN', '', '', '', '', '', count($det), ''];

$base = 'Laporan Penjadwalan Driver ' . $f['from'] . ' s-d ' . $f['to'];

if ($fmt === 'pdf' || $fmt === 'html') {
    require_once __DIR__ . '/_print.php';
    rpt_send($table, 'Penjadwalan Driver', $base, $sub, null, 'portrait', 'reports.dispatch.print');
}

if ($fmt === 'csv') {
    report_send_download_headers($base, 'csv', 'text/csv; charset=UTF-8');
    echo "\xEF\xBB\xBF"; // BOM UTF-8 agar Excel membaca karakter Indonesia dengan benar
    $out = fopen('php://output', 'w');
    foreach ($table as $row) {
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);
    audit('reports.dispatch.print', $base . ' (CSV)');
    exit;
}

require_once __DIR__ . '/../../includes/xlsx.php';
report_send_download_headers($base, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
audit('reports.dispatch.print', $base . ' (XLSX)');
echo xlsx_build($table, 'Penjadwalan Driver');
