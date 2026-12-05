<?php
/**
 * Export Laporan Keuangan: ?format=csv | ?format=xlsx + filter yang sama dengan
 * halaman. File terpisah dari view agar halaman laporan tetap ringkas
 * (pola sama dengan bookings_export.php).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('finance.view'); // laporan keuangan memuat pendapatan/biaya/laba — perlu izin Keuangan
require_once __DIR__ . '/_finance_query.php';

$f = fin_report_filter($_GET);
$fmt = (string) ($_GET['format'] ?? 'xlsx');
$fmt = in_array($fmt, ['csv', 'xlsx', 'pdf', 'html'], true) ? $fmt : 'xlsx';
$sub = report_period_subtitle($f);
// Export memuat SEMUA tagihan belum lunas (tanpa limit tabel HTML).
$data = fin_all($f, null);

$rev     = $data['revenue'];
$costs   = $data['cost_types'];
$ct      = fin_cost_totals($costs);
$expCats = $data['expense_categories'] ?? [];
$expCt   = fin_expense_category_totals($expCats);
$netSum  = $data['net_summary'] ?? [
    'in_other' => 0.0,
    'out_operating' => 0.0,
    'net_profit' => (float) ($data['net_profit'] ?? $data['gross_profit']),
];
$catRows = $data['categories'] ?? [];
$ftCat   = fin_category_totals($catRows);
$unpaid  = $data['unpaid'];
$ut     = fin_unpaid_totals($unpaid);
$daily  = $data['daily'] ?? [];
$dt     = fin_daily_totals($daily);
$cash   = $data['cash'] ?? ['in_total' => 0, 'out_total' => 0, 'net_cash_flow' => 0];

$base = 'Laporan Keuangan ' . $f['from'] . ' s-d ' . $f['to'];

if ($fmt === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx.php';
    $summarySheet = [
        ['Ringkasan Laporan Keuangan', ''],
        ['Keterangan', $sub],
        ['Laba Kotor Trip', (float) $data['gross_profit']],
        ['Pendapatan Booking Total', (float) $rev['total']],
        ['Biaya Operasional Trip Total', (float) $data['cost_total']],
        ['Pemasukan Kas Lain (Non-Booking)', (float) $netSum['in_other']],
        ['Pengeluaran Kas Operasional (Non-Trip Synced)', (float) $netSum['out_operating']],
        ['Laba Bersih Operasional', (float) $netSum['net_profit']],
        ['Margin Bersih (%)', (float) ($netSum['net_margin_pct'] ?? 0)],
        ['Terbayar Booking', (float) $rev['paid']],
        ['Piutang', (float) $rev['receivable']],
        ['Kas Masuk (Buku Kas)', (float) $cash['in_total']],
        ['Kas Keluar (Buku Kas)', (float) $cash['out_total']],
        ['Arus Kas Bersih', (float) $cash['net_cash_flow']],
    ];

    $typeSheet = [
        ['Jenis', 'Pendapatan', 'Terbayar', 'Piutang'],
        ['Travel', (float) ($rev['travel'] ?? 0), (float) ($rev['travel_paid'] ?? 0), (float) ($rev['travel_receivable'] ?? 0)],
        ['Rental', (float) ($rev['rental'] ?? 0), (float) ($rev['rental_paid'] ?? 0), (float) ($rev['rental_receivable'] ?? 0)],
        ['Paket Wisata', (float) ($rev['tour'] ?? 0), (float) ($rev['tour_paid'] ?? 0), (float) ($rev['tour_receivable'] ?? 0)],
        ['TOTAL', (float) $rev['total'], (float) $rev['paid'], (float) $rev['receivable']],
    ];

    $catSheet = [
        ['Kategori Layanan', 'Layanan', 'Booking', 'Pendapatan', 'Terbayar', 'Piutang', 'Biaya Trip', 'Laba Kotor', 'Margin (%)'],
    ];
    foreach ($catRows as $r) {
        $catSheet[] = [
            (string) $r['category_label'],
            (string) $r['service_label'],
            (int) $r['booking_count'],
            (float) $r['revenue'],
            (float) $r['paid'],
            (float) $r['receivable'],
            (float) $r['cost'],
            (float) $r['gross_profit'],
            (float) $r['margin_pct'],
        ];
    }
    $catSheet[] = ['TOTAL', '', (int) $ftCat['booking_count'], (float) $ftCat['revenue'], (float) $ftCat['paid'], (float) $ftCat['receivable'], (float) $ftCat['cost'], (float) $ftCat['gross_profit'], (float) $ftCat['margin_pct']];

    $costSheet = [['Jenis Biaya', 'Baris', 'Jumlah']];
    foreach ($costs as $r) {
        $costSheet[] = [(string) $r['cost_type'], (int) $r['n_lines'], (float) $r['amount']];
    }
    $costSheet[] = ['TOTAL', (int) $ct['n_lines'], (float) $ct['amount']];

    $expSheet = [['Kategori Pengeluaran', 'Transaksi', 'Jumlah', 'Porsi (%)']];
    foreach ($expCats as $ec) {
        $expSheet[] = [(string) $ec['category'], (int) $ec['tx_count'], (float) $ec['amount'], (float) $ec['share_pct']];
    }
    $expSheet[] = ['TOTAL', (int) $expCt['tx_count'], (float) $expCt['amount'], $expCt['amount'] > 0 ? 100.0 : 0.0];

    $dailySheet = [['Tanggal', 'Kas Masuk', 'Kas Keluar', 'Arus Kas Bersih', 'Omzet Booking', 'Biaya Trip', 'Laba Kotor Trip']];
    foreach ($daily as $r) {
        $dailySheet[] = [
            (string) $r['date'],
            (float) $r['in_total'],
            (float) $r['out_total'],
            (float) $r['net_cash_flow'],
            (float) $r['booking_total'],
            (float) $r['trip_cost'],
            (float) $r['gross_profit'],
        ];
    }
    $dailySheet[] = ['TOTAL', (float) $dt['in_total'], (float) $dt['out_total'], (float) $dt['net_cash_flow'], (float) $dt['booking_total'], (float) $dt['trip_cost'], (float) $dt['gross_profit']];

    $unpaidSheet = [['No. Dokumen', 'Tanggal', 'Pemesan', 'No. HP', 'Umur (Hari)', 'Jenis', 'Nilai', 'Terbayar', 'Sisa']];
    foreach ($unpaid as $r) {
        $btLbl = match ($r['booking_type'] ?? 'travel') { 'rental' => 'Rental', 'tour' => 'Paket Wisata', default => 'Travel' };
        $unpaidSheet[] = [
            (string) $r['document_number'],
            (string) $r['date'],
            (string) ($r['passenger_name'] ?? '-'),
            (string) ($r['passenger_phone'] ?? ''),
            (int) ($r['age_days'] ?? 0),
            $btLbl,
            (float) $r['total_price'],
            (float) $r['total_payment'],
            (float) $r['outstanding'],
        ];
    }
    $unpaidSheet[] = ['TOTAL', '', count($unpaid) . ' tagihan', '', '', '', (float) $ut['price'], (float) $ut['paid'], (float) $ut['outstanding']];

    $sheets = [
        ['name' => 'Ringkasan',           'rows' => $summarySheet],
        ['name' => 'Per Jenis',           'rows' => $typeSheet],
        ['name' => 'Per Kategori',        'rows' => $catSheet],
        ['name' => 'Biaya Trip',          'rows' => $costSheet],
        ['name' => 'Pengeluaran Kas',     'rows' => $expSheet],
        ['name' => 'Rekap Harian',        'rows' => $dailySheet],
        ['name' => 'Tagihan Belum Lunas', 'rows' => $unpaidSheet],
    ];
    send_download_headers($base, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    audit('reports.finance.print', $base . ' (XLSX Multi-Sheet)');
    echo xlsx_build_sheets($sheets);
    exit;
}

$table = [];
array_unshift($table, ['Ringkasan', ''],
    ['Laba Kotor Trip', (float) $data['gross_profit']],
    ['Pendapatan Booking Total', (float) $rev['total']],
    ['Biaya Operasional Trip Total', (float) $data['cost_total']],
    ['Pemasukan Kas Lain (Non-Booking)', (float) $netSum['in_other']],
    ['Pengeluaran Kas Operasional (Non-Komisi Trip)', (float) $netSum['out_operating']],
    ['Laba Bersih Operasional', (float) $netSum['net_profit']],
    ['Terbayar Booking', (float) $rev['paid']],
    ['Piutang', (float) $rev['receivable']],
    ['Kas Masuk (Buku Kas)', (float) $cash['in_total']],
    ['Kas Keluar (Buku Kas)', (float) $cash['out_total']],
    ['Arus Kas Bersih', (float) $cash['net_cash_flow']], ['']);

$table[] = ['Pendapatan per Jenis', ''];
$table[] = ['Jenis', 'Pendapatan', 'Terbayar', 'Piutang'];
$table[] = ['Travel', (float) ($rev['travel'] ?? 0), (float) ($rev['travel_paid'] ?? 0), (float) ($rev['travel_receivable'] ?? 0)];
$table[] = ['Rental', (float) ($rev['rental'] ?? 0), (float) ($rev['rental_paid'] ?? 0), (float) ($rev['rental_receivable'] ?? 0)];
$table[] = ['Paket Wisata', (float) ($rev['tour'] ?? 0), (float) ($rev['tour_paid'] ?? 0), (float) ($rev['tour_receivable'] ?? 0)];
$table[] = ['TOTAL', (float) $rev['total'], (float) $rev['paid'], (float) $rev['receivable']];
$table[] = [''];

$table[] = ['', 'Pendapatan & Laba per Kategori Layanan'];
$table[] = ['Kategori Layanan', 'Layanan', 'Booking', 'Pendapatan', 'Terbayar', 'Piutang', 'Biaya Trip', 'Laba Kotor', 'Margin (%)'];
foreach ($catRows as $r) {
    $table[] = [
        (string) $r['category_label'],
        (string) $r['service_label'],
        (int) $r['booking_count'],
        (float) $r['revenue'],
        (float) $r['paid'],
        (float) $r['receivable'],
        (float) $r['cost'],
        (float) $r['gross_profit'],
        (float) $r['margin_pct'],
    ];
}
$table[] = [
    'TOTAL',
    '',
    (int) $ftCat['booking_count'],
    (float) $ftCat['revenue'],
    (float) $ftCat['paid'],
    (float) $ftCat['receivable'],
    (float) $ftCat['cost'],
    (float) $ftCat['gross_profit'],
    (float) $ftCat['margin_pct'],
];
$table[] = [''];

$table[] = ['Biaya Operasional per Jenis', ''];
$table[] = ['Jenis Biaya', 'Baris', 'Jumlah'];
foreach ($costs as $r) {
    $table[] = [(string) $r['cost_type'], (int) $r['n_lines'], (float) $r['amount']];
}
$table[] = ['TOTAL', (int) $ct['n_lines'], (float) $ct['amount']];
$table[] = [''];

$table[] = ['Pengeluaran Kas per Kategori', ''];
$table[] = ['Kategori', 'Transaksi', 'Jumlah', 'Porsi (%)'];
foreach ($expCats as $ec) {
    $table[] = [
        (string) $ec['category'],
        (int) $ec['tx_count'],
        (float) $ec['amount'],
        (float) $ec['share_pct'],
    ];
}
$table[] = ['TOTAL', (int) $expCt['tx_count'], (float) $expCt['amount'], $expCt['amount'] > 0 ? 100.0 : 0.0];
$table[] = [''];

$table[] = ['', 'Rekap Harian (Pemasukan & Pengeluaran)'];
$table[] = ['Tanggal', 'Kas Masuk', 'Kas Keluar', 'Arus Kas Bersih', 'Omzet Booking', 'Biaya Trip', 'Laba Kotor Trip'];
foreach ($daily as $r) {
    $table[] = [
        (string) $r['date'],
        (float) $r['in_total'],
        (float) $r['out_total'],
        (float) $r['net_cash_flow'],
        (float) $r['booking_total'],
        (float) $r['trip_cost'],
        (float) $r['gross_profit'],
    ];
}
$table[] = [
    'TOTAL',
    (float) $dt['in_total'],
    (float) $dt['out_total'],
    (float) $dt['net_cash_flow'],
    (float) $dt['booking_total'],
    (float) $dt['trip_cost'],
    (float) $dt['gross_profit'],
];
$table[] = [''];

$table[] = ['', 'Tagihan Belum Lunas'];
$table[] = ['No. Dokumen', 'Tanggal', 'Pemesan', 'Umur (Hari)', 'Jenis', 'Nilai', 'Terbayar', 'Sisa'];
foreach ($unpaid as $r) {
    $btLbl = match ($r['booking_type'] ?? 'travel') { 'rental' => 'Rental', 'tour' => 'Paket Wisata', default => 'Travel' };
    $table[] = [
        (string) $r['document_number'],
        (string) $r['date'],
        (string) ($r['passenger_name'] ?? '-'),
        (int) ($r['age_days'] ?? 0),
        $btLbl,
        (float) $r['total_price'],
        (float) $r['total_payment'],
        (float) $r['outstanding'],
    ];
}
$table[] = ['TOTAL', '', '', '', '', (float) $ut['price'], (float) $ut['paid'], (float) $ut['outstanding']];

// Header download dual-form: ASCII fallback + filename* UTF-8 (spasi/karakter Indonesia aman).
function send_download_headers(string $base, string $ext, string $mime): void
{
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $base);
    $ascii = str_replace('"', '', $ascii);
    $utf8  = rawurlencode($base . '.' . $ext);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $ascii . '.' . $ext . '"; filename*=UTF-8\'\'' . $utf8);
    header('Cache-Control: no-store');
}

if ($fmt === 'pdf' || $fmt === 'html') {
    require_once __DIR__ . '/_print.php';
    rpt_send($table, 'Laporan Keuangan', $base, $sub, null, 'landscape', 'reports.finance.print');
}

send_download_headers($base, 'csv', 'text/csv; charset=UTF-8');
echo "\xEF\xBB\xBF"; // BOM UTF-8: Excel membaca aksen & karakter Indonesia dengan benar
$out = fopen('php://output', 'w');
foreach ($table as $row) {
    // $escape='' -> PHP 8.4 wajib eksplisit; '' juga lebih benar (tanpa backslash escaping).
    fputcsv($out, $row, ',', '"', '');
}
fclose($out);
audit('reports.finance.print', $base . ' (CSV)');
