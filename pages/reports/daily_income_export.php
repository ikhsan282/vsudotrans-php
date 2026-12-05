<?php
/**
 * Export Laporan Pemasukan Harian: ?format=pdf (A4 Landscape, default) | ?format=html | ?format=xlsx
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('finance.view');
require_once __DIR__ . '/_daily_cash_query.php';
require_once __DIR__ . '/../../includes/pdf.php';

$f       = daily_cash_filter($_GET);
$fmt     = strtolower(trim((string) ($_GET['format'] ?? 'pdf')));
$fmt     = in_array($fmt, ['pdf', 'html', 'xlsx'], true) ? $fmt : 'pdf';
$company = daily_company_info($f);
$data    = daily_income_data($f);

$bookings = $data['bookings'];
$others   = $data['other_incomes'];
$maxTerms = (int) $data['max_termins'];
$hasQris  = (bool) $data['has_qris'];
$sum      = $data['summary'];

$coCode   = $company ? (string) ($company['code'] ?? 'PT') : 'ALL';
$baseName = trim('Laporan Pemasukan ' . $coCode . ' ' . $f['date']);

$roman = static function (int $idx): string {
    $map = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII'];
    return $map[$idx] ?? (string) $idx;
};

if ($fmt === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx.php';

    $summarySheet = [
        ['Laporan Pemasukan Harian', ''],
        ['Perusahaan', $company ? (string) $company['name'] : 'Semua Perusahaan'],
        ['Tanggal', $f['date']],
        ['Sewa Kendaraan', (float) $sum['booking_rental']],
        ['Travel & Paket', (float) $sum['booking_travel']],
        ['Paket Wisata', (float) $sum['booking_tour']],
        ['Total Pembayaran Booking', (float) $sum['booking_total']],
        ['Pemasukan Lainnya', (float) $sum['other_total']],
        ['Total Uang Tunai', (float) $sum['grand_tunai']],
        ['Total Transfer', (float) $sum['grand_transfer']],
        ['Total QRIS', (float) $sum['grand_qris']],
        ['TOTAL PEMASUKAN', (float) $sum['grand_total']],
    ];

    $bookHdr = ['No', 'PT', 'No. Dokumen', 'Layanan', 'Status', 'Penyewa', 'No. HP', 'Penjemputan', 'Pengantaran', 'Armada'];
    for ($ti = 1; $ti <= $maxTerms; $ti++) {
        $bookHdr[] = 'Termin ' . $roman($ti);
    }
    $bookHdr = array_merge($bookHdr, ['Akumulasi Terbayar', 'Harga Total', 'Tunai Hari Ini', 'Transfer Hari Ini', 'QRIS Hari Ini', 'Jam', 'Tgl Trip', 'Trip', 'Jumlah Hari Ini']);
    $bookSheet = [$bookHdr];
    foreach ($bookings as $i => $b) {
        $row = [
            $i + 1,
            (string) $b['company_code'],
            (string) $b['document_number'],
            (string) $b['service_label'],
            $b['is_lunas'] ? 'LUNAS' : 'DP',
            (string) $b['passenger_name'],
            (string) $b['passenger_phone'],
            (string) $b['pickup_label'],
            (string) $b['delivery_label'],
            (string) $b['vehicle_number'],
        ];
        for ($ti = 0; $ti < $maxTerms; $ti++) {
            $tm = $b['termins'][$ti] ?? null;
            $row[] = $tm ? (daily_format_short_date($tm['date']) . ': ' . number_format((float) $tm['amount'], 0, ',', '.')) : '';
        }
        $row[] = (float) $b['total_paid'];
        $row[] = (float) $b['total_price'];
        $row[] = (float) $b['today_tunai'];
        $row[] = (float) $b['today_transfer'];
        $row[] = (float) $b['today_qris'];
        $row[] = (string) $b['time'];
        $row[] = daily_format_trip_date($b['start_date'], $b['end_date']);
        $row[] = (int) $b['trip'];
        $row[] = (float) $b['today_total'];
        $bookSheet[] = $row;
    }

    $otherSheet = [['No', 'Tanggal', 'PT', 'Kategori', 'Keterangan', 'Kanal', 'Jumlah']];
    foreach ($others as $i => $oi) {
        $otherSheet[] = [
            $i + 1,
            (string) $oi['date'],
            (string) $oi['company_code'],
            (string) $oi['category'],
            (string) $oi['description'],
            daily_channel_label($oi['channel']),
            (float) $oi['amount'],
        ];
    }
    $otherSheet[] = ['TOTAL', '', '', '', '', '', (float) $sum['other_total']];

    $sheets = [
        ['name' => 'Ringkasan',           'rows' => $summarySheet],
        ['name' => 'Pembayaran Booking',  'rows' => $bookSheet],
        ['name' => 'Pemasukan Lainnya',   'rows' => $otherSheet],
    ];
    report_send_download_headers($baseName, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    audit('reports.daily_income.export', $baseName . ' (XLSX)');
    echo xlsx_build_sheets($sheets);
    exit;
}

$h   = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$fmtN = static fn (float $n): string => number_format($n, 0, ',', '.');
$isPdf = ($fmt === 'pdf');

$showPtCol = is_super_admin() && (int) ($f['filter_company_id'] ?? 0) === 0;
$bookRowsHtml = '';
if (!$bookings) {
    $colSpan = ($showPtCol ? 15 : 14) + $maxTerms + ($hasQris ? 1 : 0);
    $bookRowsHtml = '<tr><td colspan="' . $colSpan . '" class="center muted" style="padding:10px;">Tidak ada pembayaran booking masuk pada tanggal ini.</td></tr>';
} else {
    foreach ($bookings as $idx => $b) {
        $cls = $b['is_lunas'] ? ' class="lunas"' : '';
        $bookRowsHtml .= '<tr' . $cls . '>'
            . '<td class="center">' . ($idx + 1) . '</td>'
            . ($showPtCol ? '<td class="center">' . $h($b['company_code']) . '</td>' : '')
            . '<td>' . $h($b['passenger_name']) . '</td>'
            . '<td class="nowrap">' . $h($b['passenger_phone'] ?: '-') . '</td>'
            . '<td>' . $h($b['pickup_label']) . '</td>'
            . '<td>' . $h($b['delivery_label']) . '</td>'
            . '<td class="nowrap">' . $h($b['vehicle_number']) . '</td>';

        for ($ti = 0; $ti < $maxTerms; $ti++) {
            $tm = $b['termins'][$ti] ?? null;
            if ($tm) {
                $tCls = !empty($tm['is_today']) ? 'term-today' : 'term-old';
                $bookRowsHtml .= '<td class="right nowrap ' . $tCls . '">'
                    . '<div style="font-size:6.5px;">' . $h(daily_format_short_date($tm['date'])) . '</div>'
                    . '<div>' . $fmtN((float) $tm['amount']) . '</div>'
                    . '</td>';
            } else {
                $bookRowsHtml .= '<td class="right"></td>';
            }
        }

        $bookRowsHtml .= '<td class="right nowrap">' . $fmtN((float) $b['total_paid']) . '</td>'
            . '<td class="right nowrap">' . $fmtN((float) $b['total_price']) . '</td>'
            . '<td class="right nowrap">' . $fmtN((float) $b['today_tunai']) . '</td>'
            . '<td class="right nowrap">' . $fmtN((float) $b['today_transfer']) . '</td>'
            . ($hasQris ? '<td class="right nowrap">' . $fmtN((float) $b['today_qris']) . '</td>' : '')
            . '<td class="center nowrap">' . $h($b['time'] ?: '-') . '</td>'
            . '<td class="nowrap">' . $h(daily_format_trip_date($b['start_date'], $b['end_date'])) . '</td>'
            . '<td class="center">' . (int) $b['trip'] . '</td>'
            . '<td class="right nowrap bold">' . $fmtN((float) $b['today_total']) . '</td>'
            . '</tr>';
    }
}

$termFootHtml = '';
for ($ti = 0; $ti < $maxTerms; $ti++) {
    $termFootHtml .= '<td class="right nowrap">' . $fmtN((float) ($sum['termin_sums'][$ti] ?? 0)) . '</td>';
}

$otherRowsHtml = '';
if (!$others) {
    $otherRowsHtml = '<tr><td colspan="5" class="center muted" style="padding:8px;">Tidak ada pemasukan lainnya.</td></tr>';
} else {
    foreach ($others as $i => $oi) {
        $otherRowsHtml .= '<tr>'
            . '<td class="center">' . ($i + 1) . '</td>'
            . '<td class="nowrap">' . $h(daily_format_short_date($oi['date'])) . '</td>'
            . '<td>' . $h($oi['description']) . '</td>'
            . '<td class="center">' . $h(daily_channel_label($oi['channel'])) . '</td>'
            . '<td class="right nowrap">' . $fmtN((float) $oi['amount']) . '</td>'
            . '</tr>';
    }
}

$sumRowsHtml = '';
if ((float) $sum['booking_rental'] > 0 || ($sum['booking_travel'] == 0 && $sum['booking_tour'] == 0)) {
    $sumRowsHtml .= '<tr><td>Sewa Kendaraan</td><td class="right nowrap">' . $fmtN((float) $sum['booking_rental']) . '</td></tr>';
}
if ((float) $sum['booking_travel'] > 0) {
    $sumRowsHtml .= '<tr><td>Travel &amp; Paket</td><td class="right nowrap">' . $fmtN((float) $sum['booking_travel']) . '</td></tr>';
}
if ((float) $sum['booking_tour'] > 0) {
    $sumRowsHtml .= '<tr><td>Paket Wisata</td><td class="right nowrap">' . $fmtN((float) $sum['booking_tour']) . '</td></tr>';
}
$sumRowsHtml .= '<tr><td>Pemasukan Lainnya</td><td class="right nowrap">' . $fmtN((float) $sum['other_total']) . '</td></tr>'
    . '<tr class="sum-hi"><td class="right bold">Total Uang Tunai :</td><td class="right nowrap bold">' . $fmtN((float) $sum['grand_tunai']) . '</td></tr>'
    . '<tr class="sum-hi"><td class="right bold">Total Transfer :</td><td class="right nowrap bold">' . $fmtN((float) $sum['grand_transfer']) . '</td></tr>';
if ((float) $sum['grand_qris'] > 0) {
    $sumRowsHtml .= '<tr class="sum-hi"><td class="right bold">Total QRIS :</td><td class="right nowrap bold">' . $fmtN((float) $sum['grand_qris']) . '</td></tr>';
}
$sumRowsHtml .= '<tr class="sum-total"><td class="right bold">Total :</td><td class="right nowrap bold">' . $fmtN((float) $sum['grand_total']) . '</td></tr>';

$html = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">'
    . '<title>' . $h($baseName) . '</title>'
    . '<style>
        @page { size: A4 landscape; margin: 7mm 7mm 9mm 7mm; }
        * { box-sizing: border-box; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 7.5px; color: #111827; margin: 0; padding: ' . ($isPdf ? '0' : '12px') . '; }
        .kop-tbl { width: 100%; border-collapse: collapse; margin-bottom: 5px; border-bottom: 1.5px solid #1e293b; }
        .kop-tbl td { border: 0; padding: 2px 4px 4px; }
        .sec-bar { background: #e2e8f0; border: 1px solid #475569; text-align: center; font-weight: bold; font-size: 8px; padding: 3px; letter-spacing: 0.4px; margin-top: 5px; }
        table.grid { width: 100%; border-collapse: collapse; margin-bottom: 5px; }
        table.grid th, table.grid td { border: 1px solid #475569; padding: 2.5px 3.5px; vertical-align: middle; }
        table.grid thead { display: table-header-group; }
        table.grid th { background: #f1f5f9; color: #0f172a; font-weight: bold; font-size: 7px; text-align: center; }
        table.grid tfoot td { background: #e2e8f0; font-weight: bold; }
        tr.lunas td { background: #dcfce7; }
        .term-today { font-weight: bold; color: #1d4ed8; background: #eff6ff; }
        .term-old { color: #334155; }
        .sum-tbl { width: 34%; margin-left: auto; border-collapse: collapse; margin-top: 2px; }
        .sum-tbl th, .sum-tbl td { border: 1px solid #475569; padding: 3px 6px; font-size: 8px; }
        .sum-tbl th { background: #e2e8f0; text-align: center; }
        tr.sum-hi td { background: #f1f5f9; }
        tr.sum-total td { background: #dbeafe; font-size: 8.5px; }
        .sign-tbl { width: 100%; border-collapse: collapse; margin-top: 14px; }
        .sign-tbl td { border: 0; text-align: center; font-size: 8px; }
        .right { text-align: right; } .center { text-align: center; } .nowrap { white-space: nowrap; }
        .bold { font-weight: bold; } .muted { color: #64748b; }
        .note-line { font-size: 6.8px; color: #475569; margin: 2px 0 4px; }
        .toolbar { margin-bottom: 10px; }
        .btn { font-family: "DejaVu Sans", sans-serif; font-size: 11px; padding: 6px 12px; border: 1px solid #0d3b66; background: #0d3b66; color: #fff; border-radius: 4px; cursor: pointer; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
      </style></head><body>'
    . (isset($_GET['print']) && !$isPdf ? '<div class="toolbar"><button class="btn" onclick="window.print()">Cetak / Simpan PDF</button></div>' : '')
    . daily_pdf_head('PEMASUKAN', $company, $f['date'], 'Kas Masuk Harian · Pembayaran Booking & Lainnya')
    . '<div class="sec-bar">PEMBAYARAN BOOKING</div>'
    . '<table class="grid"><thead>'
    . '<tr>'
    . '<th rowspan="2" style="width:18px;">#</th>'
    . ($showPtCol ? '<th rowspan="2" style="width:28px;">PT</th>' : '')
    . '<th colspan="2">Penyewa</th>'
    . '<th rowspan="2">Penjemputan</th>'
    . '<th rowspan="2">Pengantaran</th>'
    . '<th rowspan="2">Kendaraan</th>'
    . '<th colspan="' . $maxTerms . '">Pembayaran (Termin)</th>'
    . '<th rowspan="2">Akumulasi<br>Terbayar</th>'
    . '<th rowspan="2">Harga<br>Total</th>'
    . '<th colspan="' . ($hasQris ? 3 : 2) . '">Masuk Hari Ini</th>'
    . '<th rowspan="2">Jam</th>'
    . '<th rowspan="2">Tanggal Trip</th>'
    . '<th rowspan="2">Trip</th>'
    . '<th rowspan="2">Jumlah<br>Hari Ini</th>'
    . '</tr><tr>'
    . '<th>Nama</th><th>No. HP</th>';

for ($ti = 1; $ti <= $maxTerms; $ti++) {
    $html .= '<th>' . $roman($ti) . '</th>';
}
$html .= '<th>Tunai</th><th>Transfer</th>' . ($hasQris ? '<th>QRIS</th>' : '') . '</tr></thead>'
    . '<tbody>' . $bookRowsHtml . '</tbody>'
    . ($bookings ? '<tfoot><tr>'
        . '<td colspan="' . ($showPtCol ? 7 : 6) . '" class="right">Total :</td>'
        . $termFootHtml
        . '<td class="right nowrap">' . $fmtN((float) $sum['sum_total_paid']) . '</td>'
        . '<td class="right nowrap">' . $fmtN((float) $sum['sum_total_price']) . '</td>'
        . '<td class="right nowrap">' . $fmtN((float) $sum['booking_tunai']) . '</td>'
        . '<td class="right nowrap">' . $fmtN((float) $sum['booking_transfer']) . '</td>'
        . ($hasQris ? '<td class="right nowrap">' . $fmtN((float) $sum['booking_qris']) . '</td>' : '')
        . '<td></td><td></td><td class="center">' . (int) $sum['sum_trip'] . '</td>'
        . '<td class="right nowrap">' . $fmtN((float) $sum['booking_total']) . '</td>'
        . '</tr></tfoot>' : '')
    . '</table>'
    . '<div class="note-line">* Hijau = Lunas · Biru = Termin masuk pada ' . $h(tanggal_indo($f['date'])) . ' · Akumulasi Terbayar = total I..' . $roman($maxTerms) . ' sepanjang waktu, sedangkan Jumlah Hari Ini = kas masuk tanggal laporan.</div>'
    . '<div class="sec-bar">PEMASUKAN LAINNYA</div>'
    . '<table class="grid"><thead><tr>'
    . '<th style="width:24px;">#</th><th style="width:72px;">Tanggal</th><th>Keterangan</th><th style="width:65px;">Kanal</th><th style="width:90px;">Jumlah</th>'
    . '</tr></thead><tbody>' . $otherRowsHtml . '</tbody>'
    . ($others ? '<tfoot><tr><td colspan="4" class="right">Total :</td><td class="right nowrap">' . $fmtN((float) $sum['other_total']) . '</td></tr></tfoot>' : '')
    . '</table>'
    . '<table class="sum-tbl"><thead><tr><th colspan="2">JUMLAH PEMASUKAN</th></tr></thead><tbody>' . $sumRowsHtml . '</tbody></table>'
    . daily_pdf_signbox()
    . pdf_footer($company)
    . '</body></html>';

audit('reports.daily_income.export', $baseName . ' (' . strtoupper($fmt) . ')');

if ($fmt === 'html') {
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

pdf_send_or_html($html, $baseName, 'A4', 'landscape');
