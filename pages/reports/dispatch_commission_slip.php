<?php
/**
 * Cetak / Unduh Slip Komisi Driver / Kru (PDF via Dompdf atau HTML siap cetak).
 * Query params:
 *   employee_id (wajib), from, to, booking_type[], company_id (Super Admin),
 *   cost_ids (opsional, koma-terpisah untuk mencetak rincian pilihan tertentu),
 *   format=pdf|html (&print=1)
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_dispatch_query.php';
require_once __DIR__ . '/../../includes/pdf.php';

$f     = dispatch_ui_filter($_GET);
$empId = max(0, (int) ($_GET['employee_id'] ?? 0));
$fmt   = strtolower(trim((string) ($_GET['format'] ?? 'pdf')));
$fmt   = in_array($fmt, ['pdf', 'html'], true) ? $fmt : 'pdf';
$isPdf = ($fmt === 'pdf');

$rawCostIds = trim((string) ($_GET['cost_ids'] ?? ''));
$reqCostIds = $rawCostIds !== ''
    ? array_values(array_unique(array_filter(array_map('intval', preg_split('/\s*,\s*/', $rawCostIds) ?: []), static fn (int $v): bool => $v > 0)))
    : [];

if ($empId <= 0) {
    http_response_code(400);
    echo 'Parameter employee_id tidak valid.';
    exit;
}

[$ew, $ewt, $ewp] = report_scope('e.company_id', $f);
$empSql = "SELECT e.id, e.company_id, e.code, e.name, e.phone_number, e.job_position, e.job_title,
                  e.employment_type, e.bank_name, e.account_number, e.account_name, e.sim_due
             FROM employees e
            WHERE " . ($ew !== '' ? $ew . ' AND ' : '') . 'e.id = ? LIMIT 1';
$empRows = report_run($empSql, $ewt . 'i', array_merge($ewp, [$empId]));
$emp     = $empRows[0] ?? null;
if (!$emp) {
    http_response_code(404);
    echo 'Data driver/kru tidak ditemukan atau tidak memiliki akses.';
    exit;
}

$compId   = (int) $emp['company_id'];
$compRows = report_run('SELECT * FROM companies WHERE id = ? LIMIT 1', 'i', [$compId]);
$company  = $compRows[0] ?? null;

$lineFilter               = $f;
$lineFilter['driver_id']  = $empId;
if (is_super_admin() && (int) ($f['filter_company_id'] ?? 0) <= 0) {
    $lineFilter['filter_company_id'] = $compId;
}
$lines = dispatch_commission_lines($lineFilter);
if ($reqCostIds) {
    $allowedSet = array_flip($reqCostIds);
    $lines = array_values(array_filter($lines, static fn (array $r): bool => isset($allowedSet[(int) ($r['id'] ?? 0)])));
}

$totAll     = 0.0;
$totPaid    = 0.0;
$totReady   = 0.0;
$totPending = 0.0;
foreach ($lines as $ln) {
    $amt     = (float) ($ln['amount'] ?? 0);
    $totAll += $amt;
    if (!empty($ln['is_paid'])) {
        $totPaid += $amt;
    } elseif (!empty($ln['is_ready'])) {
        $totReady += $amt;
    } else {
        $totPending += $amt;
    }
}
$totUnpaid = round($totReady + $totPending, 2);

$canPdfImg = extension_loaded('gd');
$logoPath  = (string) ($company['logo'] ?? '');
$logoSrc   = $isPdf ? ($canPdfImg ? resolve_asset_data_uri($logoPath) : '') : resolve_asset_url($logoPath);

$compName  = (string) ($company['name'] ?? COMPANY_NAME);
$compAddr  = trim(implode(', ', array_filter([
    trim((string) ($company['address'] ?? COMPANY_ADDRESS)),
    trim((string) ($company['city'] ?? '')),
])));
$compPhone = trim((string) ($company['phone_number'] ?? COMPANY_PHONE));
$empType   = ((string) ($emp['employment_type'] ?? 'Internal')) === 'Eksternal' ? 'Mitra / Eksternal' : 'Internal';
$bankLabel = trim(implode(' · ', array_filter([
    trim((string) ($emp['bank_name'] ?? '')),
    trim((string) ($emp['account_number'] ?? '')),
    !empty($emp['account_name']) ? 'a.n. ' . trim((string) $emp['account_name']) : '',
])));
if ($bankLabel === '') {
    $bankLabel = '-';
}

$btLabelMap = ['travel' => 'Travel', 'rental' => 'Rental', 'tour' => 'Paket Wisata'];
$periodText = tanggal_indo($f['from']) . ' s/d ' . tanggal_indo($f['to']);
$empSafe    = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($emp['name'] ?: ('EMP-' . $empId)));
$baseName   = trim('Slip Komisi ' . $empSafe . ' ' . $f['from'] . ' s-d ' . $f['to'], '-');

$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$rowsHtml = '';
if ($lines) {
    $no = 1;
    foreach ($lines as $ln) {
        $bt   = $btLabelMap[(string) ($ln['booking_type'] ?? 'travel')] ?? 'Travel';
        $doc  = trim((string) ($ln['document_number'] ?? '')) ?: 'Manual';
        $role = trim((string) ($ln['cost_type'] ?? '')) ?: 'Komisi';
        $date = trim((string) ($ln['trip_date'] ?? ''));
        $tFmt = $date !== '' ? date('d/m/Y', strtotime($date)) : '-';
        if (!empty($ln['is_paid'])) {
            $cairTxt = 'Lunas' . (!empty($ln['cash_date']) ? ' (' . date('d/m/y', strtotime((string) $ln['cash_date'])) . ')' : '');
            $cairCls = 'badge-ok';
        } elseif (!empty($ln['is_ready'])) {
            $cairTxt = 'Siap Cair';
            $cairCls = 'badge-ready';
        } else {
            $cairTxt = 'Estimasi';
            $cairCls = 'badge-warn';
        }
        $rowsHtml .= '<tr>'
            . '<td class="center">' . ($no++) . '</td>'
            . '<td class="nowrap">' . $h($tFmt) . '</td>'
            . '<td class="nowrap"><strong>' . $h($doc) . '</strong><br><span class="small muted">' . $h($bt) . '</span></td>'
            . '<td>' . $h((string) ($ln['route_label'] ?? '-'))
            . (!empty($ln['passenger_name']) ? '<br><span class="small muted">Plg: ' . $h((string) $ln['passenger_name']) . '</span>' : '') . '</td>'
            . '<td>' . $h($role) . '</td>'
            . '<td>' . $h((string) ($ln['booking_status_label'] ?? '-')) . '</td>'
            . '<td><span class="badge ' . $cairCls . '">' . $h($cairTxt) . '</span></td>'
            . '<td class="right nowrap"><strong>' . $h(rupiah((float) ($ln['amount'] ?? 0))) . '</strong></td>'
            . '</tr>';
    }
} else {
    $rowsHtml = '<tr><td colspan="8" class="center muted" style="padding:14px;">Tidak ada rincian komisi pada periode &amp; filter yang dipilih.</td></tr>';
}

$html = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">'
    . '<title>' . $h($baseName) . '</title><style>' . pdf_base_css('#0d3b66') . '
        body { padding: 14px; font-size: 9.5px; }
        .slip-head { border-bottom: 2px solid #0d3b66; padding-bottom: 8px; margin-bottom: 10px; }
        .slip-head table { margin: 0; }
        .slip-head td { border: 0; padding: 0; vertical-align: middle; }
        .logo-img { max-height: 44px; max-width: 110px; margin-right: 10px; }
        .info-grid { width: 100%; border-collapse: collapse; margin: 0 0 10px; }
        .info-grid td { border: 1px solid #dee2e6; padding: 5px 7px; font-size: 9px; }
        .info-lbl { color: #6c757d; width: 18%; background: #f8f9fa; font-weight: bold; }
        .badge { display: inline-block; padding: 2px 6px; border-radius: 3px; font-size: 8px; font-weight: bold; }
        .badge-ok { background: #d1e7dd; color: #0f5132; }
        .badge-ready { background: #f8d7da; color: #842029; }
        .badge-warn { background: #fff3cd; color: #664d03; }
        .nowrap { white-space: nowrap; }
        .summary-box { width: 52%; margin-left: auto; margin-top: 8px; }
        .summary-box td { border: 1px solid #adb5bd; padding: 5px 8px; font-size: 9.5px; }
        .summary-box tr.grand td { background: #eef3f8; font-weight: bold; color: #0d3b66; }
        .toolbar { margin-bottom: 12px; }
        .btn-print { font-family: "DejaVu Sans", sans-serif; font-size: 12px; padding: 7px 14px;
                     border: 1px solid #0d3b66; background: #0d3b66; color: #fff; border-radius: 4px; cursor: pointer; }
        @media print { .toolbar { display: none; } body { padding: 0; } }
    </style></head><body>'
    . (!$isPdf && isset($_GET['print']) ? '<div class="toolbar"><button class="btn-print" onclick="window.print()">Cetak / Simpan PDF</button></div>' : '')
    . '<div class="slip-head"><table class="kv"><tr>'
    . ($logoSrc !== '' ? '<td style="width:1%;"><img class="logo-img" src="' . $h($logoSrc) . '" alt="Logo"></td>' : '')
    . '<td><div style="font-size:13px;font-weight:bold;color:#0d3b66">' . $h($compName) . '</div>'
    . ($compAddr !== '' ? '<div class="small muted">' . $h($compAddr) . '</div>' : '')
    . ($compPhone !== '' ? '<div class="small muted">Telp/WA: ' . $h($compPhone) . '</div>' : '')
    . '</td>'
    . '<td class="doc-title"><div class="t" style="font-size:16px;">SLIP KOMISI KRU</div>'
    . '<div class="small muted">Periode: ' . $h($periodText) . '</div>'
    . '<div class="small muted">Dicetak: ' . $h(date('d/m/Y H:i')) . '</div></td>'
    . '</tr></table></div>'
    . '<table class="info-grid">'
    . '<tr><td class="info-lbl">Nama Kru</td><td><strong>' . $h((string) $emp['name']) . '</strong> (' . $h((string) ($emp['code'] ?: '-')) . ')</td>'
    . '<td class="info-lbl">Tipe / Jabatan</td><td>' . $h($empType . (!empty($emp['job_position']) ? ' · ' . $emp['job_position'] : '')) . '</td></tr>'
    . '<tr><td class="info-lbl">No. Telepon / WA</td><td>' . $h((string) ($emp['phone_number'] ?: '-')) . '</td>'
    . '<td class="info-lbl">Rekening Transfer</td><td>' . $h($bankLabel) . '</td></tr>'
    . '</table>'
    . '<table><thead><tr>'
    . '<th style="width:4%;" class="center">No</th>'
    . '<th style="width:10%;">Tanggal</th>'
    . '<th style="width:16%;">No. Dokumen</th>'
    . '<th>Rute / Paket &amp; Pelanggan</th>'
    . '<th style="width:10%;">Peran</th>'
    . '<th style="width:11%;">Status Trip</th>'
    . '<th style="width:12%;">Status Cair</th>'
    . '<th style="width:14%;" class="right">Nominal</th>'
    . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table>'
    . '<table class="summary-box">'
    . '<tr><td>Total Hak Komisi (' . count($lines) . ' item)</td><td class="right nowrap"><strong>' . $h(rupiah($totAll)) . '</strong></td></tr>'
    . '<tr><td>Sudah Dibayar (Kas)</td><td class="right nowrap" style="color:#0f5132;">' . $h(rupiah($totPaid)) . '</td></tr>'
    . '<tr><td>Siap Cair (Trip Selesai)</td><td class="right nowrap" style="color:#842029;"><strong>' . $h(rupiah($totReady)) . '</strong></td></tr>'
    . '<tr><td>Estimasi (Trip Belum Selesai)</td><td class="right nowrap" style="color:#664d03;">' . $h(rupiah($totPending)) . '</td></tr>'
    . '<tr class="grand"><td>Total Belum Dibayar</td><td class="right nowrap">' . $h(rupiah($totUnpaid)) . '</td></tr>'
    . '</table>'
    . '<table class="signbox"><tr>'
    . '<td style="width:33%;">Dibuat Oleh,<br><br><br><br><u>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Admin Keuangan&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</u></td>'
    . '<td style="width:34%;">Mengetahui / Menyetujui,<br><br><br><br><u>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Manajemen&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</u></td>'
    . '<td style="width:33%;">Diterima Oleh,<br><br><br><br><u>' . $h((string) $emp['name']) . '</u></td>'
    . '</tr></table>'
    . pdf_footer($company)
    . '</body></html>';

audit('reports.dispatch.commission_slip', $baseName . ' (' . strtoupper($fmt) . ')');

if ($fmt === 'html') {
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

pdf_send_or_html($html, $baseName, 'A4', 'portrait');
