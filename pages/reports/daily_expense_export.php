<?php
/**
 * Export Laporan Pengeluaran Harian: ?format=pdf (A4 Landscape, default) | ?format=html | ?format=xlsx
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('finance.view');
require_once __DIR__ . '/_daily_cash_query.php';
require_once __DIR__ . '/../../includes/pdf.php';

$f       = daily_cash_filter($_GET);
$fmt     = strtolower(trim((string) ($_GET['format'] ?? 'pdf')));
$fmt     = in_array($fmt, ['pdf', 'html', 'xlsx'], true) ? $fmt : 'pdf';
$company = daily_company_info($f);
$data    = daily_expense_data($f);

$comms    = $data['commissions'];
$salaries = $data['salary_items'];
$others   = $data['other_expenses'];
$spares   = $data['sparepart_items'];
$maxTerms = (int) $data['max_termins'];
$crewCols = $data['crew_cols'];
$meta     = $data['meta'];
$sum      = $data['summary'];

$isBus    = !empty($crewCols['is_bus_mode']);
$hasGuide = !empty($crewCols['has_guide']);

$coCode   = $company ? (string) ($company['code'] ?? 'PT') : 'ALL';
$baseName = trim('Laporan Pengeluaran ' . $coCode . ' ' . $f['date']);

$roman = static function (int $idx): string {
    $map = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII'];
    return $map[$idx] ?? (string) $idx;
};

$modeSub = match ($meta['resolved_comm_mode']) {
    'h1'       => 'Basis Komisi: Uang Jalan H-1 (Trip berangkat ' . tanggal_indo($meta['trip_date']) . ')',
    'same_day' => 'Basis Komisi: Berangkat Hari Ini (' . tanggal_indo($meta['trip_date']) . ')',
    default    => 'Basis Komisi: Tanggal Bayar Kas (' . tanggal_indo($f['date']) . ')',
};

if ($fmt === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx.php';

    $summarySheet = [
        ['Laporan Pengeluaran Harian', ''],
        ['Perusahaan', $company ? (string) $company['name'] : 'Semua Perusahaan'],
        ['Tanggal', $f['date']],
        ['Basis Komisi', $modeSub],
        ['Komisi & BBM Trip', (float) $sum['comm_total']],
        ['Penyesuaian Gaji', (float) $sum['salary_total']],
        ['Pengeluaran Lainnya', (float) $sum['other_total']],
        ['Pengeluaran Sparepart', (float) $sum['sparepart_total']],
        ['Subtotal Pengeluaran', (float) $sum['subtotal']],
        ['Komisi Dibayar Kemarin / Sebelumnya', (float) $sum['paid_earlier']],
        ['TOTAL PENGELUARAN', (float) $sum['grand_total']],
        ['Pemasukan Hari Sama', (float) $sum['day_in_total']],
        ['Selisih Bersih Harian', (float) $sum['net_day']],
    ];

    $commHdr = ['No', 'PT', 'No. Dokumen', 'Layanan', 'Status Bayar', 'Penyewa', 'No. HP', 'Penjemputan', 'Pengantaran', 'Armada'];
    for ($ti = 1; $ti <= $maxTerms; $ti++) {
        $commHdr[] = 'Termin ' . $roman($ti);
    }
    $commHdr = array_merge($commHdr, ['Total Bayar', 'Harga Total', 'Sopir', 'Kernet', 'Montir/Ceklist', 'Agen', 'Guide/Lain', 'BBM', 'Jam', 'Tgl Trip', 'Trip', 'Total Komisi+BBM']);
    $commSheet = [$commHdr];

    $joinCrew = static fn (array $items): string => implode(', ', array_map(
        static fn (array $x): string => $x['name'] . ' (' . number_format((float) $x['amount'], 0, ',', '.') . ')',
        $items
    ));
    foreach ($comms as $i => $c) {
        $row = [
            $i + 1,
            (string) $c['company_code'],
            (string) $c['document_number'],
            (string) $c['service_label'],
            $c['is_lunas'] ? 'LUNAS' : 'BELUM LUNAS',
            (string) $c['passenger_name'],
            (string) $c['passenger_phone'],
            (string) $c['pickup_label'],
            (string) $c['delivery_label'],
            (string) $c['vehicle_number'],
        ];
        for ($ti = 0; $ti < $maxTerms; $ti++) {
            $tm = $c['termins'][$ti] ?? null;
            $row[] = $tm ? (daily_format_short_date($tm['date']) . ': ' . number_format((float) $tm['amount'], 0, ',', '.')) : '';
        }
        $row[] = (float) $c['total_paid'];
        $row[] = (float) $c['total_price'];
        $row[] = $joinCrew($c['sopir_items']);
        $row[] = $joinCrew($c['kernet_items']);
        $row[] = $joinCrew($c['montir_items']);
        $row[] = $joinCrew($c['agen_items']);
        $row[] = $joinCrew(array_merge($c['guide_items'], $c['other_crew_items']));
        $row[] = (float) $c['bbm'];
        $row[] = (string) $c['time'];
        $row[] = daily_format_trip_date($c['start_date'], $c['end_date']);
        $row[] = (int) $c['trip'];
        $row[] = (float) $c['row_total'];
        $commSheet[] = $row;
    }

    $salSheet = [['No', 'Tanggal', 'Karyawan', 'Komponen', 'Jumlah']];
    foreach ($salaries as $i => $s) {
        $salSheet[] = [$i + 1, (string) $s['date'], (string) $s['employee_label'], (string) $s['component_name'], (float) $s['amount']];
    }
    $salSheet[] = ['TOTAL', '', '', '', (float) $sum['salary_total']];

    $othSheet = [['No', 'Tanggal', 'Kategori', 'Keterangan', 'No. Polisi', 'Kanal', 'Jumlah']];
    foreach ($others as $i => $o) {
        $othSheet[] = [$i + 1, (string) $o['date'], (string) $o['category'], (string) $o['description'], (string) $o['plate_tag'], daily_channel_label($o['channel']), (float) $o['amount']];
    }
    $othSheet[] = ['TOTAL', '', '', '', '', '', (float) $sum['other_total']];

    $sprSheet = [['No', 'Tanggal', 'Keterangan', 'No. Polisi', 'Kanal', 'Jumlah']];
    foreach ($spares as $i => $sp) {
        $sprSheet[] = [$i + 1, (string) $sp['date'], (string) $sp['description'], (string) $sp['plate_tag'], daily_channel_label($sp['channel']), (float) $sp['amount']];
    }
    $sprSheet[] = ['TOTAL', '', '', '', '', (float) $sum['sparepart_total']];

    $sheets = [
        ['name' => 'Ringkasan',             'rows' => $summarySheet],
        ['name' => 'Komisi Trip',           'rows' => $commSheet],
        ['name' => 'Penyesuaian Gaji',      'rows' => $salSheet],
        ['name' => 'Pengeluaran Lainnya',   'rows' => $othSheet],
        ['name' => 'Pengeluaran Sparepart', 'rows' => $sprSheet],
    ];
    report_send_download_headers($baseName, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    audit('reports.daily_expense.export', $baseName . ' (XLSX)');
    echo xlsx_build_sheets($sheets);
    exit;
}

$h     = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$fmtN  = static fn (float $n): string => number_format($n, 0, ',', '.');
$isPdf = ($fmt === 'pdf');
$showPtCol = is_super_admin() && (int) ($f['filter_company_id'] ?? 0) === 0;

$pdfCrewCell = static function (array $items, float $total) use ($h, $fmtN): string {
    if (!$items && $total <= 0) {
        return '';
    }
    if (!$items) {
        return $fmtN($total);
    }
    $parts = [];
    foreach ($items as $it) {
        $parts[] = $h($it['name']) . '<br><span class="muted">' . $fmtN((float) $it['amount']) . '</span>';
    }
    return implode('<br>', $parts);
};

$commRowsHtml = '';
if (!$comms) {
    $colSpan = ($showPtCol ? 13 : 12) + $maxTerms + ($isBus ? 4 : 2) + ($hasGuide ? 1 : 0);
    $commRowsHtml = '<tr><td colspan="' . $colSpan . '" class="center muted" style="padding:8px;">Tidak ada komisi / uang jalan trip untuk kriteria ini.</td></tr>';
} else {
    foreach ($comms as $idx => $c) {
        $cls = !empty($c['is_unpaid_warning']) ? ' class="warn-row"' : '';
        $commRowsHtml .= '<tr' . $cls . '>'
            . '<td class="center">' . ($idx + 1) . '</td>'
            . ($showPtCol ? '<td class="center">' . $h($c['company_code']) . '</td>' : '')
            . '<td>' . $h($c['passenger_name'])
            . (!empty($c['is_unpaid_warning']) ? '<div style="font-size:6px;color:#b45309;font-weight:bold;">*Belum Lunas</div>' : '')
            . '</td>'
            . '<td class="nowrap">' . $h($c['passenger_phone'] ?: '-') . '</td>'
            . '<td>' . $h($c['pickup_label']) . '</td>'
            . '<td>' . $h($c['delivery_label']) . '</td>'
            . '<td class="nowrap">' . $h($c['vehicle_number']) . '</td>';

        for ($ti = 0; $ti < $maxTerms; $ti++) {
            $tm = $c['termins'][$ti] ?? null;
            if ($tm) {
                $tCls = !empty($tm['is_today']) ? 'term-today' : 'term-old';
                $commRowsHtml .= '<td class="right nowrap ' . $tCls . '">'
                    . '<div style="font-size:6.2px;">' . $h(daily_format_short_date($tm['date'])) . '</div>'
                    . '<div>' . $fmtN((float) $tm['amount']) . '</div></td>';
            } else {
                $commRowsHtml .= '<td></td>';
            }
        }

        $commRowsHtml .= '<td class="right nowrap">' . $fmtN((float) $c['total_paid']) . '</td>'
            . '<td class="right nowrap">' . $fmtN((float) $c['total_price']) . '</td>';

        if ($isBus) {
            $commRowsHtml .= '<td class="center nowrap">' . $pdfCrewCell($c['sopir_items'], (float) $c['sopir_total']) . '</td>'
                . '<td class="center nowrap">' . $pdfCrewCell($c['kernet_items'], (float) $c['kernet_total']) . '</td>'
                . '<td class="right nowrap">' . $fmtN((float) $c['ceklist_total']) . '</td>'
                . ($hasGuide ? '<td class="center nowrap">' . $pdfCrewCell(array_merge($c['guide_items'], $c['other_crew_items']), (float) $c['guide_total'] + (float) $c['other_crew_total']) . '</td>' : '')
                . '<td class="right nowrap">' . $fmtN((float) $c['bbm']) . '</td>';
        } else {
            $commRowsHtml .= '<td class="center nowrap">' . $pdfCrewCell($c['agen_items'], (float) $c['agen_total']) . '</td>'
                . '<td class="center nowrap">' . $pdfCrewCell($c['sopir_items'], (float) $c['sopir_total']) . '</td>'
                . ($hasGuide ? '<td class="center nowrap">' . $pdfCrewCell(array_merge($c['guide_items'], $c['other_crew_items']), (float) $c['guide_total'] + (float) $c['other_crew_total']) . '</td>' : '');
        }

        $commRowsHtml .= '<td class="center nowrap">' . $h($c['time'] ?: '-') . '</td>'
            . '<td class="nowrap">' . $h(daily_format_trip_date($c['start_date'], $c['end_date'])) . '</td>'
            . '<td class="center">' . (int) $c['trip'] . '</td>'
            . '<td class="right nowrap bold">' . $fmtN((float) $c['row_total']) . '</td>'
            . '</tr>';
    }
}

$termFootHtml = '';
for ($ti = 0; $ti < $maxTerms; $ti++) {
    $termFootHtml .= '<td class="right nowrap">' . $fmtN((float) ($sum['termin_sums'][$ti] ?? 0)) . '</td>';
}

// Blok 3 kolom sejajar: SATU tabel datar 12 kolom agar Dompdf pagination multi-halaman tetap presisi
$maxDetailRows = max(1, count($salaries), count($others), count($spares));
$triRowsHtml   = '';
for ($i = 0; $i < $maxDetailRows; $i++) {
    $sRow = $salaries[$i] ?? null;
    $oRow = $others[$i] ?? null;
    $pRow = $spares[$i] ?? null;

    $triRowsHtml .= '<tr>';
    // Blok 1: Penyesuaian Gaji (cols 1-4)
    if ($sRow) {
        $triRowsHtml .= '<td class="center">' . ($i + 1) . '</td>'
            . '<td class="nowrap">' . $h(daily_format_short_date($sRow['date'])) . '</td>'
            . '<td>' . $h($sRow['employee_label']) . '</td>'
            . '<td class="right nowrap sep-r">' . $fmtN((float) $sRow['amount']) . '</td>';
    } else {
        $triRowsHtml .= '<td class="center muted">' . ($i + 1) . '</td><td></td><td></td><td class="sep-r"></td>';
    }

    // Blok 2: Pengeluaran Lainnya (cols 5-8)
    if ($oRow) {
        $oDesc = $oRow['description'];
        $triRowsHtml .= '<td class="center">' . ($i + 1) . '</td>'
            . '<td class="nowrap">' . $h(daily_format_short_date($oRow['date'])) . '</td>'
            . '<td>' . $h($oDesc) . '</td>'
            . '<td class="right nowrap sep-r">' . $fmtN((float) $oRow['amount']) . '</td>';
    } else {
        $triRowsHtml .= '<td class="center muted">' . ($i + 1) . '</td><td></td><td></td><td class="sep-r"></td>';
    }

    // Blok 3: Pengeluaran Sparepart (cols 9-12)
    if ($pRow) {
        $triRowsHtml .= '<td class="center">' . ($i + 1) . '</td>'
            . '<td class="nowrap">' . $h(daily_format_short_date($pRow['date'])) . '</td>'
            . '<td>' . $h($pRow['description']) . '</td>'
            . '<td class="right nowrap">' . $fmtN((float) $pRow['amount']) . '</td>';
    } else {
        $triRowsHtml .= '<td class="center muted">' . ($i + 1) . '</td><td></td><td></td><td></td>';
    }
    $triRowsHtml .= '</tr>';
}

$html = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">'
    . '<title>' . $h($baseName) . '</title>'
    . '<style>
        @page { size: A4 landscape; margin: 7mm 7mm 9mm 7mm; }
        * { box-sizing: border-box; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 7px; color: #111827; margin: 0; padding: ' . ($isPdf ? '0' : '12px') . '; }
        .kop-tbl { width: 100%; border-collapse: collapse; margin-bottom: 4px; border-bottom: 1.5px solid #1e293b; }
        .kop-tbl td { border: 0; padding: 2px 4px 4px; }
        .sec-bar { background: #e2e8f0; border: 1px solid #475569; text-align: center; font-weight: bold; font-size: 7.5px; padding: 2.5px; letter-spacing: 0.4px; margin-top: 4px; }
        table.grid { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        table.grid th, table.grid td { border: 1px solid #475569; padding: 2px 3px; vertical-align: middle; }
        table.grid thead { display: table-header-group; }
        table.grid th { background: #f1f5f9; color: #0f172a; font-weight: bold; font-size: 6.8px; text-align: center; }
        table.grid tfoot td { background: #e2e8f0; font-weight: bold; }
        .sep-r { border-right: 2px solid #0f172a !important; }
        tr.warn-row td { background: #fef9c3; }
        .term-today { font-weight: bold; color: #1d4ed8; background: #eff6ff; }
        .term-old { color: #334155; }
        .bot-wrap { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .bot-wrap td.bot-cell { border: 0; padding: 0; vertical-align: top; }
        .sum-tbl { width: 100%; border-collapse: collapse; }
        .sum-tbl th, .sum-tbl td { border: 1px solid #475569; padding: 2.5px 5px; font-size: 7.5px; }
        .sum-tbl th { background: #e2e8f0; text-align: center; }
        tr.sum-hi td { background: #f1f5f9; }
        tr.sum-total td { background: #fee2e2; color: #991b1b; font-size: 8px; }
        .sign-tbl { width: 100%; border-collapse: collapse; margin-top: 12px; }
        .sign-tbl td { border: 0; text-align: center; font-size: 7.5px; }
        .right { text-align: right; } .center { text-align: center; } .nowrap { white-space: nowrap; }
        .bold { font-weight: bold; } .muted { color: #64748b; }
        .toolbar { margin-bottom: 10px; }
        .btn { font-family: "DejaVu Sans", sans-serif; font-size: 11px; padding: 6px 12px; border: 1px solid #0d3b66; background: #0d3b66; color: #fff; border-radius: 4px; cursor: pointer; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
      </style></head><body>'
    . (isset($_GET['print']) && !$isPdf ? '<div class="toolbar"><button class="btn" onclick="window.print()">Cetak / Simpan PDF</button></div>' : '')
    . daily_pdf_head('PENGELUARAN', $company, $f['date'], $modeSub)
    . '<div class="sec-bar">KOMISI &amp; OPERASIONAL TRIP</div>'
    . '<table class="grid"><thead><tr>'
    . '<th rowspan="2" style="width:16px;">#</th>'
    . ($showPtCol ? '<th rowspan="2" style="width:26px;">PT</th>' : '')
    . '<th colspan="2">Penyewa</th>'
    . '<th rowspan="2">Penjemputan</th>'
    . '<th rowspan="2">Pengantaran</th>'
    . '<th rowspan="2">Kendaraan</th>'
    . '<th colspan="' . $maxTerms . '">Pembayaran</th>'
    . '<th rowspan="2">Total<br>Bayar</th>'
    . '<th rowspan="2">Harga<br>Total</th>'
    . '<th colspan="' . ($isBus ? (3 + ($hasGuide ? 1 : 0)) : (2 + ($hasGuide ? 1 : 0))) . '">Komisi</th>'
    . ($isBus ? '<th rowspan="2">BBM</th>' : '')
    . '<th rowspan="2">Jam</th>'
    . '<th rowspan="2">Tanggal</th>'
    . '<th rowspan="2">Trip</th>'
    . '<th rowspan="2">Jumlah</th>'
    . '</tr><tr><th>Nama</th><th>No. HP</th>';

for ($ti = 1; $ti <= $maxTerms; $ti++) {
    $html .= '<th>' . $roman($ti) . '</th>';
}
if ($isBus) {
    $html .= '<th>Sopir</th><th>Kernet</th><th>Ceklist</th>' . ($hasGuide ? '<th>Guide</th>' : '');
} else {
    $html .= '<th>Agen</th><th>Sopir</th>' . ($hasGuide ? '<th>Guide</th>' : '');
}
$html .= '</tr></thead><tbody>' . $commRowsHtml . '</tbody>'
    . ($comms ? '<tfoot><tr>'
        . '<td colspan="' . ($showPtCol ? 7 : 6) . '" class="right">Total :</td>'
        . $termFootHtml
        . '<td class="right nowrap">' . $fmtN((float) $sum['sum_total_paid']) . '</td>'
        . '<td class="right nowrap">' . $fmtN((float) $sum['sum_total_price']) . '</td>'
        . ($isBus
            ? '<td class="right nowrap">' . $fmtN((float) $sum['sopir_total']) . '</td>'
              . '<td class="right nowrap">' . $fmtN((float) $sum['kernet_total']) . '</td>'
              . '<td class="right nowrap">' . $fmtN((float) $sum['ceklist_total']) . '</td>'
              . ($hasGuide ? '<td class="right nowrap">' . $fmtN((float) $sum['guide_total'] + (float) $sum['other_crew_total']) . '</td>' : '')
              . '<td class="right nowrap">' . $fmtN((float) $sum['bbm_total']) . '</td>'
            : '<td class="right nowrap">' . $fmtN((float) $sum['agen_total']) . '</td>'
              . '<td class="right nowrap">' . $fmtN((float) $sum['sopir_total']) . '</td>'
              . ($hasGuide ? '<td class="right nowrap">' . $fmtN((float) $sum['guide_total'] + (float) $sum['other_crew_total']) . '</td>' : ''))
        . '<td></td><td></td><td class="center">' . (int) $sum['sum_trip'] . '</td>'
        . '<td class="right nowrap">' . $fmtN((float) $sum['comm_total']) . '</td>'
        . '</tr></tfoot>' : '')
    . '</table>'
    . '<table class="grid"><thead>'
    . '<tr>'
    . '<th colspan="4" class="sep-r">PENYESUAIAN GAJI</th>'
    . '<th colspan="4" class="sep-r">PENGELUARAN LAINNYA</th>'
    . '<th colspan="4">PENGELUARAN SPAREPART</th>'
    . '</tr><tr>'
    . '<th style="width:16px;">#</th><th style="width:46px;">Tanggal</th><th>Karyawan</th><th style="width:52px;" class="sep-r">Jumlah</th>'
    . '<th style="width:16px;">#</th><th style="width:46px;">Tanggal</th><th>Keterangan</th><th style="width:52px;" class="sep-r">Jumlah</th>'
    . '<th style="width:16px;">#</th><th style="width:46px;">Tanggal</th><th>Keterangan</th><th style="width:52px;">Jumlah</th>'
    . '</tr></thead><tbody>' . $triRowsHtml . '</tbody>'
    . '<tfoot><tr>'
    . '<td colspan="3" class="right">Subtotal Gaji :</td><td class="right nowrap sep-r">' . $fmtN((float) $sum['salary_total']) . '</td>'
    . '<td colspan="3" class="right">Subtotal Lainnya :</td><td class="right nowrap sep-r">' . $fmtN((float) $sum['other_total']) . '</td>'
    . '<td colspan="3" class="right">Subtotal Sparepart :</td><td class="right nowrap">' . $fmtN((float) $sum['sparepart_total']) . '</td>'
    . '</tr></tfoot></table>'
    . '<table class="bot-wrap"><tr>'
    . '<td class="bot-cell" style="width:62%;padding-right:10px;">'
    . '<table class="sum-tbl"><thead><tr><th colspan="2">POSISI KAS HARIAN (' . $h(tanggal_indo($f['date'])) . ')</th></tr></thead><tbody>'
    . '<tr><td>Pemasukan Hari Ini (Buku Kas)</td><td class="right nowrap bold" style="color:#15803d;">' . $fmtN((float) $sum['day_in_total']) . '</td></tr>'
    . '<tr><td>Total Pengeluaran</td><td class="right nowrap bold" style="color:#b91c1c;">' . $fmtN((float) $sum['grand_total']) . '</td></tr>'
    . '<tr class="sum-hi"><td class="bold">Surplus / Defisit Hari Ini</td><td class="right nowrap bold">' . $fmtN((float) $sum['net_day']) . '</td></tr>'
    . '</tbody></table>'
    . '</td>'
    . '<td class="bot-cell" style="width:38%;">'
    . '<table class="sum-tbl"><thead><tr><th colspan="2">JUMLAH PENGELUARAN</th></tr></thead><tbody>'
    . '<tr><td>Komisi &amp; BBM Trip</td><td class="right nowrap">' . $fmtN((float) $sum['comm_total']) . '</td></tr>'
    . '<tr><td>Penyesuaian Gaji</td><td class="right nowrap">' . $fmtN((float) $sum['salary_total']) . '</td></tr>'
    . '<tr><td>Pengeluaran Lainnya</td><td class="right nowrap">' . $fmtN((float) $sum['other_total']) . '</td></tr>'
    . '<tr><td>Pengeluaran Sparepart</td><td class="right nowrap">' . $fmtN((float) $sum['sparepart_total']) . '</td></tr>'
    . '<tr class="sum-hi"><td class="right bold">Total :</td><td class="right nowrap bold">' . $fmtN((float) $sum['subtotal']) . '</td></tr>'
    . '<tr><td class="right">Komisi Dibayar Kemarin :</td><td class="right nowrap" style="color:#b91c1c;">' . $fmtN((float) $sum['paid_earlier']) . '</td></tr>'
    . '<tr class="sum-total"><td class="right bold">Total Pengeluaran :</td><td class="right nowrap bold">' . $fmtN((float) $sum['grand_total']) . '</td></tr>'
    . '</tbody></table>'
    . '</td>'
    . '</tr></table>'
    . daily_pdf_signbox()
    . pdf_footer($company)
    . '</body></html>';

audit('reports.daily_expense.export', $baseName . ' (' . strtoupper($fmt) . ')');

if ($fmt === 'html') {
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

pdf_send_or_html($html, $baseName, 'A4', 'landscape');
