<?php
/**
 * Export Laporan Profitabilitas Paket Wisata: ?format=csv | xlsx | pdf | html
 */
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../reports/_query.php';

tour_ensure_schema();
$f    = report_ui_filter($_GET);
$from = $f['from'];
$to   = $f['to'];
$mode = trim((string) ($_GET['trip_mode'] ?? ''));
if (!in_array($mode, ['', 'private', 'open_trip'], true)) {
    $mode = '';
}
$targetCid = is_super_admin()
    ? (int) ($f['filter_company_id'] ?? 0)
    : (int) (active_company_id() ?? 0);

$fmt = (string) ($_GET['format'] ?? 'xlsx');
$fmt = in_array($fmt, ['csv', 'xlsx', 'pdf', 'html'], true) ? $fmt : 'xlsx';
$sub = 'Periode ' . $from . ' s/d ' . $to;
if (is_super_admin() && $targetCid > 0) {
    foreach (accessible_companies() as $co) {
        if ((int) ($co['id'] ?? 0) === $targetCid) {
            $sub .= ' (' . ($co['code'] ?? '') . ' - ' . ($co['name'] ?? '') . ')';
            break;
        }
    }
}
if ($mode !== '') {
    $sub .= ' · Jenis: ' . ($mode === 'open_trip' ? 'Open Trip' : 'Private Trip');
}

$rep = ($targetCid > 0 || is_super_admin())
    ? tour_profit_report($targetCid, $from, $to, $mode)
    : [
        'summary'     => ['booking_count' => 0, 'total_pax' => 0, 'revenue' => 0, 'collected' => 0, 'receivable' => 0, 'total_hpp' => 0, 'gross_profit' => 0, 'margin_pct' => 0, 'settled_period' => 0],
        'by_package'  => [],
        'by_schedule' => [],
        'bookings'    => [],
    ];
$sum      = $rep['summary'];
$pkgs     = $rep['by_package'] ?? [];
$scheds   = $rep['by_schedule'] ?? [];
$bookings = $rep['bookings'] ?? [];

$table = [
    ['', 'Ringkasan'],
    ['Total Booking Wisata', (int) ($sum['booking_count'] ?? 0)],
    ['Total Peserta (Pax)', (int) ($sum['total_pax'] ?? 0)],
    ['Omzet Wisata', (float) ($sum['revenue'] ?? 0)],
    ['Uang Masuk / Terbayar', (float) ($sum['collected'] ?? 0)],
    ['Piutang Wisata', (float) ($sum['receivable'] ?? 0)],
    ['Total Modal (HPP)', (float) ($sum['total_hpp'] ?? 0)],
    ['Laba Kotor Wisata', (float) ($sum['gross_profit'] ?? 0)],
    ['Margin (%)', (float) ($sum['margin_pct'] ?? 0)],
    ['Settlement Mitra Periode', (float) ($sum['settled_period'] ?? 0)],
    [''],
    ['', 'Performa per Paket Wisata'],
    ['Paket', 'Jenis Trip', 'Booking', 'Pax', 'Omzet', 'HPP', 'Profit'],
];
$pPax = 0; $pBk = 0; $pRev = 0.0; $pHpp = 0.0; $pProf = 0.0;
foreach ($pkgs as $pk) {
    $pBk   += (int) ($pk['bookings'] ?? 0);
    $pPax  += (int) ($pk['pax'] ?? 0);
    $pRev  += (float) ($pk['revenue'] ?? 0);
    $pHpp  += (float) ($pk['total_hpp'] ?? 0);
    $pProf += (float) ($pk['profit'] ?? 0);
    $table[] = [
        (string) $pk['name'],
        ($pk['trip_mode'] ?? '') === 'open_trip' ? 'Open Trip' : 'Private Trip',
        (int) ($pk['bookings'] ?? 0),
        (int) ($pk['pax'] ?? 0),
        (float) ($pk['revenue'] ?? 0),
        (float) ($pk['total_hpp'] ?? 0),
        (float) ($pk['profit'] ?? 0),
    ];
}
$table[] = ['TOTAL', '', $pBk, $pPax, $pRev, $pHpp, $pProf];
$table[] = [''];

$table[] = ['', 'Performa Batch Open Trip'];
$table[] = ['Kode Batch', 'Paket', 'Tanggal Mulai', 'Peserta', 'Kuota', 'Omzet', 'HPP', 'Profit'];
$sBooked = 0; $sQuota = 0; $sRev = 0.0; $sHpp = 0.0; $sProf = 0.0;
foreach ($scheds as $sc) {
    $sBooked += (int) ($sc['booked_pax'] ?? 0);
    $sQuota  += (int) ($sc['quota_max'] ?? 0);
    $sRev    += (float) ($sc['revenue'] ?? 0);
    $sHpp    += (float) ($sc['total_hpp'] ?? 0);
    $sProf   += (float) ($sc['profit'] ?? 0);
    $table[] = [
        (string) $sc['code'],
        (string) $sc['package_name'],
        (string) $sc['start_date'],
        (int) ($sc['booked_pax'] ?? 0),
        (int) ($sc['quota_max'] ?? 0),
        (float) ($sc['revenue'] ?? 0),
        (float) ($sc['total_hpp'] ?? 0),
        (float) ($sc['profit'] ?? 0),
    ];
}
$table[] = ['TOTAL', '', '', $sBooked, $sQuota, $sRev, $sHpp, $sProf];
$table[] = [''];

$table[] = ['', 'Detail Pemesanan Wisata'];
$table[] = ['Tanggal', 'No. Resi', 'Jenis Trip', 'Paket', 'Pemesan', 'Pax', 'Omzet', 'Terbayar', 'HPP', 'Profit', 'Status'];
$bPax = 0; $bRev = 0.0; $bPaid = 0.0; $bHpp = 0.0; $bProf = 0.0;
foreach ($bookings as $bk) {
    $bPax  += (int) ($bk['pax_count'] ?? 0);
    $bRev  += (float) ($bk['total_price'] ?? 0);
    $bPaid += (float) ($bk['total_payment'] ?? 0);
    $bHpp  += (float) ($bk['total_cost_hpp'] ?? 0);
    $bProf += (float) ($bk['estimated_profit'] ?? 0);
    $table[] = [
        (string) $bk['date'],
        (string) $bk['document_number'],
        ($bk['trip_mode'] ?? '') === 'open_trip' ? 'Open Trip' : 'Private Trip',
        (string) $bk['package_name'],
        (string) $bk['passenger_name'],
        (int) ($bk['pax_count'] ?? 0),
        (float) ($bk['total_price'] ?? 0),
        (float) ($bk['total_payment'] ?? 0),
        (float) ($bk['total_cost_hpp'] ?? 0),
        (float) ($bk['estimated_profit'] ?? 0),
        booking_status_label((string) ($bk['status'] ?? 'draft')),
    ];
}
$table[] = ['TOTAL', count($bookings) . ' booking', '', '', '', $bPax, $bRev, $bPaid, $bHpp, $bProf, ''];

$base = 'Laporan Profit Wisata ' . $from . ' s-d ' . $to;

if ($fmt === 'pdf' || $fmt === 'html') {
    require_once __DIR__ . '/../../reports/_print.php';
    rpt_send($table, 'Laporan Profitabilitas Paket Wisata', $base, $sub, null, 'landscape', 'reports.tour_profit.print');
}

if ($fmt === 'csv') {
    report_send_download_headers($base, 'csv', 'text/csv; charset=UTF-8');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    foreach ($table as $row) {
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);
    audit('reports.tour_profit.print', $base . ' (CSV)');
    exit;
}

require_once __DIR__ . '/../../../includes/xlsx.php';
report_send_download_headers($base, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
audit('reports.tour_profit.print', $base . ' (XLSX)');
echo xlsx_build($table, 'Laporan Profit Wisata');
