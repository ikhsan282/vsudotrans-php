<?php
/**
 * Export Laporan Booking: ?format=csv | ?format=xlsx + filter yang sama dengan halaman.
 * File terpisah dari view agar halaman laporan tetap ringkas.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_query.php';

$f = report_ui_filter($_GET);
$fmt = (string) ($_GET['format'] ?? 'xlsx');
$fmt = in_array($fmt, ['csv', 'xlsx', 'pdf', 'html'], true) ? $fmt : 'xlsx';
$sub = report_period_subtitle($f);
$data = report_all($f, null);

$details = $data['details'] ?? [];
$dtTot   = report_totals($details);

$dims = [
    ['title' => 'Per Kategori Layanan',       'rows' => $data['category'], 'cols' => [['Kategori Layanan', 'category_label'], ['Layanan', 'service_label']]],
    ['title' => 'Per Periode',                'rows' => $data['period'],   'cols' => [['Tanggal', 'period']]],
    ['title' => 'Per Wilayah / Paket Wisata', 'rows' => $data['route'],    'cols' => [['Wilayah / Paket', 'route_label']]],
    ['title' => 'Per Kendaraan',              'rows' => $data['vehicle'],  'cols' => [['No. Kendaraan', 'vehicle_number'], ['Warna', 'vehicle_color']]],
    ['title' => 'Per Driver / Guide',         'rows' => $data['driver'],   'cols' => [['Driver / Guide', 'driver_name']]],
];

$s = $data['summary'];
$base = 'Laporan Booking ' . $f['from'] . ' s-d ' . $f['to'];

if ($fmt === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx.php';
    $summarySheet = [
        ['Ringkasan Laporan Booking', ''],
        ['Keterangan', $sub],
        ['Total Booking', (int) ($s['total_bookings'] ?? 0)],
        ['Travel / Rental / Wisata', (int) ($s['travel_count'] ?? 0) . ' / ' . (int) ($s['rental_count'] ?? 0) . ' / ' . (int) ($s['tour_count'] ?? 0)],
        ['Booking Dibatalkan', (int) ($s['cancelled_count'] ?? 0)],
        ['Total Nilai', (float) ($s['total_price'] ?? 0)],
        ['Terbayar', (float) ($s['total_payment'] ?? 0)],
        ['Sisa Piutang (Non-Batal)', (float) ($s['total_receivable'] ?? 0)],
    ];

    $detailSheet = [
        ['Tanggal', 'Tgl Selesai', 'Jam', 'No. Resi', 'Layanan', 'Kategori / Paket', 'Pemesan', 'No. HP', 'Wilayah / Tujuan', 'Armada', 'Driver / Guide', 'Status', 'Bayar', 'Nilai', 'Terbayar', 'Sisa'],
    ];
    foreach ($details as $r) {
        $endYmd = ($r['booking_type'] ?? '') === 'rental' && !empty($r['end_date']) ? (string) $r['end_date'] : '';
        $detailSheet[] = [
            (string) $r['date'],
            $endYmd,
            substr((string) ($r['time'] ?? ''), 0, 5),
            (string) $r['document_number'],
            (string) $r['service_label'],
            (string) $r['category_label'],
            (string) $r['passenger_name'],
            (string) ($r['passenger_phone'] ?? ''),
            (string) $r['route_label'],
            (string) $r['vehicle_number'],
            (string) $r['driver_name'],
            (string) $r['status_label'],
            (string) $r['pay_status_label'],
            (float) $r['total_price'],
            (float) $r['total_payment'],
            (float) $r['outstanding'],
        ];
    }
    $detailSheet[] = ['TOTAL', '', '', count($details) . ' booking', '', '', '', '', '', '', '', '', '', (float) $dtTot['total_price'], (float) $dtTot['total_payment'], (float) $dtTot['total_receivable']];

    $sheets = [
        ['name' => 'Ringkasan', 'rows' => $summarySheet],
        ['name' => 'Detail Booking', 'rows' => $detailSheet],
    ];
    $sheetNames = [
        'Per Kategori Layanan'       => 'Per Kategori',
        'Per Periode'                => 'Per Periode',
        'Per Wilayah / Paket Wisata' => 'Per Wilayah',
        'Per Kendaraan'              => 'Per Kendaraan',
        'Per Driver / Guide'         => 'Per Driver',
    ];
    foreach ($dims as $d) {
        $rows = [array_merge(array_column($d['cols'], 0), ['Jumlah Booking', 'Total Nilai', 'Total Terbayar', 'Sisa Piutang'])];
        foreach ($d['rows'] as $r) {
            $row = [];
            foreach ($d['cols'] as [, $key]) {
                $row[] = (string) $r[$key];
            }
            $rows[] = array_merge($row, [
                (int) $r['total_bookings'],
                (float) $r['total_price'],
                (float) $r['total_payment'],
                (float) $r['total_receivable'],
            ]);
        }
        $t = report_totals($d['rows']);
        $rows[] = array_merge(['TOTAL'], array_fill(0, max(0, count($d['cols']) - 1), ''), [
            (int) $t['total_bookings'],
            $t['total_price'],
            $t['total_payment'],
            $t['total_receivable'],
        ]);
        $sheets[] = ['name' => $sheetNames[$d['title']] ?? $d['title'], 'rows' => $rows];
    }

    report_send_download_headers($base, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    audit('reports.bookings.print', $base . ' (XLSX Multi-Sheet)');
    echo xlsx_build_sheets($sheets);
    exit;
}

$table = [
    ['', 'Ringkasan'],
    ['Total Booking', (int) ($s['total_bookings'] ?? 0)],
    ['Travel / Rental / Wisata', (int) ($s['travel_count'] ?? 0) . ' / ' . (int) ($s['rental_count'] ?? 0) . ' / ' . (int) ($s['tour_count'] ?? 0)],
    ['Total Nilai', (float) ($s['total_price'] ?? 0)],
    ['Terbayar', (float) ($s['total_payment'] ?? 0)],
    ['Sisa Piutang', (float) ($s['total_receivable'] ?? 0)],
    [''],
    ['', 'Detail Booking'],
    ['Tanggal', 'Tgl Selesai', 'Jam', 'No. Resi', 'Layanan', 'Kategori / Paket', 'Pemesan', 'Wilayah / Tujuan', 'Armada', 'Driver / Guide', 'Status', 'Bayar', 'Nilai', 'Terbayar', 'Sisa'],
];

foreach ($details as $r) {
    $endYmd = ($r['booking_type'] ?? '') === 'rental' && !empty($r['end_date']) ? (string) $r['end_date'] : '';
    $table[] = [
        (string) $r['date'],
        $endYmd,
        substr((string) ($r['time'] ?? ''), 0, 5),
        (string) $r['document_number'],
        (string) $r['service_label'],
        (string) $r['category_label'],
        (string) $r['passenger_name'],
        (string) $r['route_label'],
        (string) $r['vehicle_number'],
        (string) $r['driver_name'],
        (string) $r['status_label'],
        (string) $r['pay_status_label'],
        (float) $r['total_price'],
        (float) $r['total_payment'],
        (float) $r['outstanding'],
    ];
}
$table[] = ['TOTAL', '', '', count($details) . ' booking', '', '', '', '', '', '', '', '', (float) $dtTot['total_price'], (float) $dtTot['total_payment'], (float) $dtTot['total_receivable']];
$table[] = [''];

// Baris siap-tulis untuk tiap dimensi rekap
foreach ($dims as $d) {
    $table[] = ['', $d['title']];
    $table[] = array_merge(
        ['Tanggal', 'Jenis'],
        array_column($d['cols'], 0),
        ['Jumlah Booking', 'Total Nilai', 'Total Terbayar', 'Sisa Piutang']
    );
    $btLabel = !empty($f['booking_types']) ? implode(', ', $f['booking_types']) : 'all';
    foreach ($d['rows'] as $r) {
        $row = [$f['from'] . ' s/d ' . $f['to'], $btLabel];
        foreach ($d['cols'] as [, $key]) {
            $row[] = (string) $r[$key];
        }
        $table[] = array_merge($row, [
            (int) $r['total_bookings'],
            (float) $r['total_price'],
            (float) $r['total_payment'],
            (float) $r['total_receivable'],
        ]);
    }
    $t = report_totals($d['rows']);
    $table[] = array_merge(['', 'TOTAL'], array_fill(0, count($d['cols']), ''), [
        (int) $t['total_bookings'], $t['total_price'], $t['total_payment'], $t['total_receivable'],
    ]);
    $table[] = [''];
}

if ($fmt === 'pdf' || $fmt === 'html') {
    require_once __DIR__ . '/_print.php';
    rpt_send($table, 'Laporan Booking', $base, $sub, null, 'landscape', 'reports.bookings.print');
}

report_send_download_headers($base, 'csv', 'text/csv; charset=UTF-8');
echo "\xEF\xBB\xBF"; // BOM UTF-8: Excel membaca aksen & karakter Indonesia dengan benar
$out = fopen('php://output', 'w');
foreach ($table as $row) {
    // $escape='' → PHP 8.4 wajib eksplisit; '' juga lebih benar (tanpa backslash escaping).
    fputcsv($out, $row, ',', '"', '');
}
fclose($out);
audit('reports.bookings.print', $base . ' (CSV)');
