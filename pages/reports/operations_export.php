<?php
/**
 * Export Laporan Operasional: ?format=csv | ?format=xlsx (multi-sheet) | pdf | html
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_operations_query.php';

$f   = report_ui_filter($_GET);
$fmt = (string) ($_GET['format'] ?? 'xlsx');
$fmt = in_array($fmt, ['csv', 'xlsx', 'pdf', 'html'], true) ? $fmt : 'xlsx';
$sub = report_period_subtitle($f);
$data = ops_all($f);

$comp = $data['completion'];
$veh  = $data['vehicles'];
$drv  = $data['drivers'];
$stts = $data['status'];
$cats = $data['categories'] ?? [];
$vt   = ops_totals($veh, ['tugas', 'selesai', 'berjalan', 'hari']);
$dt   = ops_totals($drv, ['tugas', 'selesai', 'berjalan']);
$st   = ops_totals($stts, ['travel', 'rental', 'tour', 'total']);
$ctOps = ops_totals($cats, ['total', 'berjalan', 'selesai', 'dibatalkan']);
$catActive = max(0, (int) $ctOps['total'] - (int) $ctOps['dibatalkan']);
$catPct    = $catActive > 0 ? round(((int) $ctOps['selesai'] * 100) / $catActive, 1) : 0.0;

$vehTotal  = count($veh);
$vehActive = 0;
foreach ($veh as $vr) {
    if ((int) ($vr['tugas'] ?? 0) > 0) {
        $vehActive++;
    }
}
$vehIdle = max(0, $vehTotal - $vehActive);

$base = 'Laporan Operasional ' . $f['from'] . ' s-d ' . $f['to'];

if ($fmt === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx.php';
    $summarySheet = [
        ['Ringkasan Laporan Operasional', ''],
        ['Keterangan', $sub],
        ['Total Penugasan', (int) $comp['total']],
        ['Tugas Selesai', (int) $comp['selesai']],
        ['Masih Berjalan', (int) $comp['berjalan']],
        ['Tingkat Selesai (%)', (float) $comp['persen']],
        ['Total Armada', $vehTotal],
        ['Armada Aktif', $vehActive],
        ['Armada Menganggur', $vehIdle],
        ['Driver Aktif', count($drv)],
    ];

    $catSheet = [['Kategori Layanan', 'Layanan', 'Booking', 'Berjalan', 'Selesai', 'Batal', 'Tingkat Selesai (%)']];
    foreach ($cats as $r) {
        $catSheet[] = [
            (string) $r['category_label'],
            (string) $r['service_label'],
            (int) $r['total'],
            (int) $r['berjalan'],
            (int) $r['selesai'],
            (int) $r['dibatalkan'],
            (float) $r['persen'],
        ];
    }
    $catSheet[] = ['TOTAL', '', (int) $ctOps['total'], (int) $ctOps['berjalan'], (int) $ctOps['selesai'], (int) $ctOps['dibatalkan'], (float) $catPct];

    $vehSheet = [['No. Kendaraan', 'Warna', 'Status', 'Tugas', 'Hari', 'Selesai', 'Berjalan']];
    foreach ($veh as $r) {
        $isUsed = (int) ($r['tugas'] ?? 0) > 0;
        $vehSheet[] = [
            (string) $r['vehicle_number'],
            (string) $r['vehicle_color'],
            $isUsed ? 'Aktif' : 'Menganggur',
            (int) $r['tugas'],
            (int) $r['hari'],
            (int) $r['selesai'],
            (int) $r['berjalan'],
        ];
    }
    $vehSheet[] = ['TOTAL', '', $vehActive . ' aktif / ' . $vehTotal, (int) $vt['tugas'], (int) $vt['hari'], (int) $vt['selesai'], (int) $vt['berjalan']];

    $drvSheet = [['Karyawan', 'Kode', 'Tugas', 'Selesai', 'Berjalan', 'Tingkat Selesai (%)']];
    foreach ($drv as $r) {
        $dTot = (int) ($r['tugas'] ?? 0);
        $dPct = $dTot > 0 ? round(((int) ($r['selesai'] ?? 0) * 100) / $dTot, 1) : 0.0;
        $drvSheet[] = [
            (string) $r['name'],
            (string) $r['code'],
            $dTot,
            (int) $r['selesai'],
            (int) $r['berjalan'],
            $dPct,
        ];
    }
    $drvSheet[] = [
        'TOTAL',
        '',
        (int) $dt['tugas'],
        (int) $dt['selesai'],
        (int) $dt['berjalan'],
        $dt['tugas'] > 0 ? round(($dt['selesai'] * 100) / $dt['tugas'], 1) : 0.0,
    ];

    $statusSheet = [['Status', 'Travel', 'Rental', 'Paket Wisata', 'Total']];
    foreach ($stts as $r) {
        $statusSheet[] = [
            (string) ($r['status_label'] ?? booking_status_label((string) $r['status'])),
            (int) $r['travel'],
            (int) $r['rental'],
            (int) ($r['tour'] ?? 0),
            (int) $r['total'],
        ];
    }
    $statusSheet[] = ['TOTAL', (int) $st['travel'], (int) $st['rental'], (int) ($st['tour'] ?? 0), (int) $st['total']];

    $sheets = [
        ['name' => 'Ringkasan',           'rows' => $summarySheet],
        ['name' => 'Per Kategori',        'rows' => $catSheet],
        ['name' => 'Utilisasi Kendaraan', 'rows' => $vehSheet],
        ['name' => 'Aktivitas Driver',    'rows' => $drvSheet],
        ['name' => 'Booking per Status',  'rows' => $statusSheet],
    ];
    report_send_download_headers($base, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    audit('reports.operations.print', $base . ' (XLSX Multi-Sheet)');
    echo xlsx_build_sheets($sheets);
    exit;
}

$table = [];
array_unshift($table, ['Ringkasan', ''], ['Total Penugasan', $comp['total']],
    ['Selesai', $comp['selesai']], ['Masih Berjalan', $comp['berjalan']],
    ['Tingkat Selesai (%)', $comp['persen']], ['']);

$table[] = ['Tingkat Penyelesaian Tugas', ''];
$table[] = ['Total Penugasan', 'Selesai', 'Berjalan', 'Tingkat Selesai (%)'];
$table[] = [$comp['total'], $comp['selesai'], $comp['berjalan'], $comp['persen']];
$table[] = [''];

$table[] = ['Utilisasi Kendaraan', ''];
$table[] = ['No. Kendaraan', 'Warna', 'Tugas', 'Hari', 'Selesai', 'Berjalan'];
foreach ($veh as $r) {
    $table[] = [(string) $r['vehicle_number'], (string) $r['vehicle_color'],
        (int) $r['tugas'], (int) $r['hari'], (int) $r['selesai'], (int) $r['berjalan']];
}
$table[] = ['TOTAL', '', $vt['tugas'], $vt['hari'], $vt['selesai'], $vt['berjalan']];
$table[] = [''];

$table[] = ['Aktivitas Driver', ''];
$table[] = ['Karyawan', 'Kode', 'Tugas', 'Selesai', 'Berjalan'];
foreach ($drv as $r) {
    $table[] = [(string) $r['name'], (string) $r['code'],
        (int) $r['tugas'], (int) $r['selesai'], (int) $r['berjalan']];
}
$table[] = ['TOTAL', '', $dt['tugas'], $dt['selesai'], $dt['berjalan']];
$table[] = [''];

$table[] = ['Booking per Status', ''];
$table[] = ['Status', 'Travel', 'Rental', 'Paket Wisata', 'Total'];
foreach ($stts as $r) {
    $table[] = [(string) ($r['status_label'] ?? booking_status_label((string) $r['status'])), (int) $r['travel'], (int) $r['rental'], (int) ($r['tour'] ?? 0), (int) $r['total']];
}
$table[] = ['TOTAL', $st['travel'], $st['rental'], (int) ($st['tour'] ?? 0), $st['total']];
$table[] = [''];

$table[] = ['', 'Operasional per Kategori Layanan'];
$table[] = ['Kategori Layanan', 'Layanan', 'Booking', 'Berjalan', 'Selesai', 'Batal', 'Tingkat Selesai (%)'];
foreach ($cats as $r) {
    $table[] = [
        (string) $r['category_label'],
        (string) $r['service_label'],
        (int) $r['total'],
        (int) $r['berjalan'],
        (int) $r['selesai'],
        (int) $r['dibatalkan'],
        (float) $r['persen'],
    ];
}
$table[] = ['TOTAL', '', (int) $ctOps['total'], (int) $ctOps['berjalan'], (int) $ctOps['selesai'], (int) $ctOps['dibatalkan'], (float) $catPct];

if ($fmt === 'pdf' || $fmt === 'html') {
    require_once __DIR__ . '/_print.php';
    rpt_send($table, 'Laporan Operasional', $base, $sub, null, 'portrait', 'reports.operations.print');
}

report_send_download_headers($base, 'csv', 'text/csv; charset=UTF-8');
echo "\xEF\xBB\xBF"; // BOM UTF-8 agar Excel membaca karakter Indonesia dengan benar
$out = fopen('php://output', 'w');
foreach ($table as $row) {
    fputcsv($out, $row, ',', '"', '');
}
fclose($out);
audit('reports.operations.print', $base . ' (CSV)');
