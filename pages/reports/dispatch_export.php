<?php
/**
 * Export Laporan Penjadwalan Driver:
 * - ?format=xlsx (6 sheet lengkap sinkron filter UI)
 * - ?format=csv | ?format=pdf | ?format=html
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('reports.view');
require_once __DIR__ . '/_dispatch_query.php';

$f   = dispatch_ui_filter($_GET);
$fmt = (string) ($_GET['format'] ?? 'xlsx');
$fmt = in_array($fmt, ['csv', 'xlsx', 'pdf', 'html'], true) ? $fmt : 'xlsx';
$sub = dispatch_period_subtitle($f);
$data = dispatch_all($f);

$sum        = $data['summary'];
$drvAll     = $data['drivers'];
$det        = $data['details'];
$commAll    = $data['commission_lines'] ?? [];
$unassigned = $data['unassigned'] ?? [];
$idleDrv    = $data['idle_drivers'] ?? [];

$drv = dispatch_filter_drivers_by_q($drvAll, $det, (string) ($f['q'] ?? ''));

// Sinkronkan rincian komisi per trip dengan filter driver (comm_status / q)
$allowedEmpIds = [];
foreach ($drv as $dRow) {
    $allowedEmpIds[(int) ($dRow['id'] ?? 0)] = true;
}
$commLines = $commAll;
if ((string) ($f['comm_status'] ?? 'all') !== 'all' || trim((string) ($f['q'] ?? '')) !== '') {
    $qNeedle = trim((string) ($f['q'] ?? ''));
    $commLines = array_values(array_filter($commAll, static function (array $cl) use ($allowedEmpIds, $qNeedle): bool {
        $eid = (int) ($cl['employee_id'] ?? 0);
        if (isset($allowedEmpIds[$eid])) {
            return true;
        }
        if ($qNeedle !== '') {
            return stripos((string) ($cl['document_number'] ?? ''), $qNeedle) !== false
                || stripos((string) ($cl['route_label'] ?? ''), $qNeedle) !== false
                || stripos((string) ($cl['employee_name'] ?? ''), $qNeedle) !== false
                || stripos((string) ($cl['passenger_name'] ?? ''), $qNeedle) !== false;
        }
        return false;
    }));
}

$dt = dispatch_totals($drv, ['tugas', 'selesai', 'berjalan', 'hari', 'komisi', 'komisi_paid', 'komisi_ready', 'komisi_pending', 'komisi_unpaid']);

$jenis   = static fn (string $t): string => match ($t) { 'rental' => 'Rental', 'tour' => 'Paket Wisata', default => 'Travel' };
$btList  = dispatch_bt_list($f);
$btLabel = $btList ? implode(', ', array_map($jenis, $btList)) : 'Semua';
$base    = 'Laporan Penjadwalan Driver ' . $f['from'] . ' s-d ' . $f['to'];

if ($fmt === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx.php';

    $summarySheet = [
        ['Ringkasan Penjadwalan Driver', ''],
        ['Keterangan', $sub],
        ['Periode', $f['from'] . ' s/d ' . $f['to']],
        ['Jenis Booking', $btLabel],
        ['Total Penugasan', (int) $sum['total']],
        ['Selesai', (int) $sum['selesai']],
        ['Sedang Jalan', (int) $sum['berjalan']],
        ['Driver Bertugas', (int) $sum['driver']],
        ['Booking Belum Ditugaskan', count($unassigned)],
        ['Driver Aktif Idle', count($idleDrv)],
        ['Total Hak Komisi (Sesuai Filter)', (float) ($dt['komisi'] ?? 0)],
        ['Komisi Sudah Dibayar', (float) ($dt['komisi_paid'] ?? 0)],
        ['Komisi Siap Cair (Selesai)', (float) ($dt['komisi_ready'] ?? 0)],
        ['Komisi Estimasi (Belum Selesai)', (float) ($dt['komisi_pending'] ?? 0)],
        ['Total Belum Dibayar', (float) ($dt['komisi_unpaid'] ?? 0)],
    ];

    $drvSheet = [[
        'Driver / Kru', 'Kode', 'Tipe Kru', 'No. HP', 'Status SIM', 'Jatuh Tempo SIM',
        'Tugas', 'Selesai', 'Berjalan', 'Hari Bertugas',
        'Hak Komisi', 'Sudah Dibayar', 'Siap Cair (Selesai)', 'Estimasi (Belum Selesai)', 'Total Belum Dibayar',
    ]];
    foreach ($drv as $r) {
        $drvSheet[] = [
            (string) ($r['name'] ?? '-'),
            (string) ($r['code'] ?? '-'),
            ((string) ($r['employment_type'] ?? 'Internal')) === 'Eksternal' ? 'Mitra / Eksternal' : 'Internal',
            (string) ($r['phone_number'] ?? ''),
            (string) ($r['sim_label'] ?? ''),
            (!empty($r['sim_due']) && $r['sim_due'] !== '0000-00-00') ? (string) $r['sim_due'] : '',
            (int) ($r['tugas'] ?? 0),
            (int) ($r['selesai'] ?? 0),
            (int) ($r['berjalan'] ?? 0),
            (int) ($r['hari'] ?? 0),
            (float) ($r['komisi'] ?? 0),
            (float) ($r['komisi_paid'] ?? 0),
            (float) ($r['komisi_ready'] ?? 0),
            (float) ($r['komisi_pending'] ?? 0),
            (float) ($r['komisi_unpaid'] ?? 0),
        ];
    }
    $drvSheet[] = [
        'TOTAL', '', '', '', '', '',
        (int) $dt['tugas'],
        (int) $dt['selesai'],
        (int) $dt['berjalan'],
        (int) $dt['hari'],
        (float) ($dt['komisi'] ?? 0),
        (float) ($dt['komisi_paid'] ?? 0),
        (float) ($dt['komisi_ready'] ?? 0),
        (float) ($dt['komisi_pending'] ?? 0),
        (float) ($dt['komisi_unpaid'] ?? 0),
    ];

    $commSheet = [[
        'Tanggal Trip', 'No. Dokumen', 'Jenis', 'Rute / Paket', 'Pelanggan',
        'Driver / Kru', 'Kode', 'Peran Kru', 'Status Booking', 'Nominal Komisi',
        'Status Cair', 'No. Kas TX', 'Tanggal Cair',
    ]];
    $commTot = 0.0;
    foreach ($commLines as $cl) {
        $amt      = (float) ($cl['amount'] ?? 0);
        $commTot += $amt;
        $cairLbl  = !empty($cl['is_paid']) ? 'Lunas' : (!empty($cl['is_ready']) ? 'Siap Cair' : 'Estimasi (Belum Selesai)');
        $commSheet[] = [
            (string) ($cl['trip_date'] ?? ''),
            trim((string) ($cl['document_number'] ?? '')) ?: 'Manual',
            $jenis((string) ($cl['booking_type'] ?? 'travel')),
            (string) ($cl['route_label'] ?? '-'),
            (string) ($cl['passenger_name'] ?? ''),
            (string) ($cl['employee_name'] ?? '-'),
            (string) ($cl['employee_code'] ?? ''),
            (string) ($cl['cost_type'] ?? ''),
            (string) ($cl['booking_status_label'] ?? ''),
            $amt,
            $cairLbl,
            !empty($cl['commission_cash_tx_id']) ? (int) $cl['commission_cash_tx_id'] : '',
            (string) ($cl['cash_date'] ?? ''),
        ];
    }
    $commSheet[] = ['TOTAL', '', '', '', '', '', '', '', '', round($commTot, 2), '', '', ''];

    $detSheet = [[
        'Mulai', 'Driver', 'Tipe Kru', 'Armada', 'No. Polisi',
        'Jenis', 'No. Dokumen', 'Rute / Paket', 'Pelanggan',
        'Status Tugas', 'Durasi (menit)', 'Komisi Trip', 'Catatan',
    ]];
    foreach ($det as $r) {
        $detSheet[] = [
            dispatch_when($r['started_at']),
            (string) ($r['driver_name'] ?? '-'),
            ((string) ($r['employment_type'] ?? 'Internal')) === 'Eksternal' ? 'Mitra / Eksternal' : 'Internal',
            (string) ($r['brand_model'] ?? ''),
            (string) ($r['vehicle_number'] ?? '-'),
            $jenis((string) $r['booking_type']),
            (string) ($r['document_number'] ?? '-'),
            (string) ($r['route_label'] ?? '-'),
            (string) ($r['passenger_name'] ?? ''),
            dispatch_status_label($r['ended_at']),
            dispatch_duration($r['started_at'], $r['ended_at']) ?? '',
            (float) ($r['trip_komisi'] ?? 0),
            (string) ($r['reason'] ?? ''),
        ];
    }
    $detSheet[] = ['TOTAL PENUGASAN', '', '', '', '', '', '', '', '', '', count($det), '', ''];

    $unassSheet = [[
        'Tanggal', 'Jam', 'Jenis', 'No. Dokumen', 'Rute / Paket',
        'Pelanggan', 'Status Booking', 'Sopir', 'Armada',
    ]];
    foreach ($unassigned as $ur) {
        $btRow = (string) ($ur['booking_type'] ?? 'travel');
        $unassSheet[] = [
            (string) ($ur['trip_date'] ?? ''),
            trim((string) ($ur['trip_time'] ?? '')) !== '' ? substr((string) $ur['trip_time'], 0, 5) : '',
            $jenis($btRow),
            (string) ($ur['document_number'] ?: ('#' . (int) ($ur['booking_id'] ?? 0))),
            (string) ($ur['route_label'] ?? '-'),
            (string) ($ur['passenger_name'] ?? ''),
            (string) ($ur['booking_status_label'] ?? ''),
            !empty($ur['missing_driver']) ? 'Belum Ada' : 'Sudah Ada',
            (!empty($ur['missing_vehicle']) && $btRow !== 'tour') ? 'Belum Ada' : ($ur['vehicle_number'] ?: 'Tersedia'),
        ];
    }

    $idleSheet = [['Nama Driver', 'Kode', 'Jabatan', 'Tipe Kru', 'No. HP', 'Status SIM', 'Jatuh Tempo SIM', 'Tugas Terakhir']];
    foreach ($idleDrv as $ir) {
        $idleSheet[] = [
            (string) ($ir['name'] ?? '-'),
            (string) ($ir['code'] ?? '-'),
            (string) ($ir['job_position'] ?: ($ir['job_title'] ?: 'Driver')),
            ((string) ($ir['employment_type'] ?? 'Internal')) === 'Eksternal' ? 'Mitra / Eksternal' : 'Internal',
            (string) ($ir['phone_number'] ?? ''),
            (string) ($ir['sim_label'] ?? ''),
            (!empty($ir['sim_due']) && $ir['sim_due'] !== '0000-00-00') ? (string) $ir['sim_due'] : '',
            !empty($ir['last_assigned_at']) ? dispatch_when($ir['last_assigned_at']) : 'Belum pernah',
        ];
    }

    $sheets = [
        ['name' => 'Ringkasan',               'rows' => $summarySheet],
        ['name' => 'Beban Kerja & Komisi',    'rows' => $drvSheet],
        ['name' => 'Rincian Komisi per Trip', 'rows' => $commSheet],
        ['name' => 'Detail Penugasan',        'rows' => $detSheet],
        ['name' => 'Belum Ditugaskan',        'rows' => $unassSheet],
        ['name' => 'Driver Idle',             'rows' => $idleSheet],
    ];
    report_send_download_headers($base, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    audit('reports.dispatch.print', $base . ' (XLSX 6-Sheet)');
    echo xlsx_build_sheets($sheets);
    exit;
}

$table = [
    ['Ringkasan', ''],
    ['Keterangan', $sub],
    ['Periode', $f['from'] . ' s/d ' . $f['to']],
    ['Jenis Booking', $btLabel],
    ['Total Penugasan', (int) $sum['total']],
    ['Selesai', (int) $sum['selesai']],
    ['Sedang Jalan', (int) $sum['berjalan']],
    ['Driver Bertugas', (int) $sum['driver']],
    ['Booking Belum Ditugaskan', count($unassigned)],
    ['Driver Aktif Idle', count($idleDrv)],
    ['Total Hak Komisi', (float) ($dt['komisi'] ?? 0)],
    ['Komisi Sudah Dibayar', (float) ($dt['komisi_paid'] ?? 0)],
    ['Komisi Siap Cair (Selesai)', (float) ($dt['komisi_ready'] ?? 0)],
    ['Komisi Estimasi (Belum Selesai)', (float) ($dt['komisi_pending'] ?? 0)],
    [''],
];

$table[] = ['Beban Kerja & Hak Komisi per Driver', ''];
$table[] = ['Driver', 'Kode', 'Tipe', 'Tugas', 'Selesai', 'Jalan', 'Hari', 'Hak Komisi', 'Lunas', 'Siap Cair', 'Estimasi'];
foreach ($drv as $r) {
    $table[] = [
        (string) ($r['name'] ?? '-'),
        (string) ($r['code'] ?? '-'),
        ((string) ($r['employment_type'] ?? 'Internal')) === 'Eksternal' ? 'Mitra' : 'Internal',
        (int) ($r['tugas'] ?? 0),
        (int) ($r['selesai'] ?? 0),
        (int) ($r['berjalan'] ?? 0),
        (int) ($r['hari'] ?? 0),
        (float) ($r['komisi'] ?? 0),
        (float) ($r['komisi_paid'] ?? 0),
        (float) ($r['komisi_ready'] ?? 0),
        (float) ($r['komisi_pending'] ?? 0),
    ];
}
$table[] = [
    'TOTAL', '', '',
    (int) $dt['tugas'],
    (int) $dt['selesai'],
    (int) $dt['berjalan'],
    (int) $dt['hari'],
    (float) ($dt['komisi'] ?? 0),
    (float) ($dt['komisi_paid'] ?? 0),
    (float) ($dt['komisi_ready'] ?? 0),
    (float) ($dt['komisi_pending'] ?? 0),
];
$table[] = [''];

$table[] = ['Detail Penugasan', ''];
$table[] = ['Mulai', 'Driver', 'Kendaraan', 'Jenis', 'No. Dokumen', 'Rute / Paket', 'Status', 'Durasi (m)', 'Komisi', 'Catatan'];
foreach ($det as $r) {
    $vehLbl = trim(implode(' ', array_filter([(string) ($r['brand_model'] ?? ''), (string) ($r['vehicle_number'] ?? '')]))) ?: '-';
    $table[] = [
        dispatch_when($r['started_at']),
        (string) ($r['driver_name'] ?? '-'),
        $vehLbl,
        $jenis((string) $r['booking_type']),
        (string) ($r['document_number'] ?? '-'),
        (string) ($r['route_label'] ?? '-'),
        dispatch_status_label($r['ended_at']),
        dispatch_duration($r['started_at'], $r['ended_at']) ?? '',
        (float) ($r['trip_komisi'] ?? 0),
        (string) ($r['reason'] ?? ''),
    ];
}
$table[] = ['TOTAL PENUGASAN', '', '', '', '', '', '', count($det), '', ''];

if ($unassigned) {
    $table[] = [''];
    $table[] = ['Booking Belum Ditugaskan', ''];
    $table[] = ['Tanggal', 'Jenis', 'No. Dokumen', 'Rute / Paket', 'Pelanggan', 'Kekurangan'];
    foreach ($unassigned as $ur) {
        $lack = [];
        if (!empty($ur['missing_driver'])) {
            $lack[] = 'Sopir';
        }
        if (!empty($ur['missing_vehicle']) && ($ur['booking_type'] ?? '') !== 'tour') {
            $lack[] = 'Armada';
        }
        $table[] = [
            (string) ($ur['trip_date'] ?? ''),
            $jenis((string) ($ur['booking_type'] ?? 'travel')),
            (string) ($ur['document_number'] ?: ('#' . (int) ($ur['booking_id'] ?? 0))),
            (string) ($ur['route_label'] ?? '-'),
            (string) ($ur['passenger_name'] ?? ''),
            implode(', ', $lack),
        ];
    }
}

if ($fmt === 'pdf' || $fmt === 'html') {
    require_once __DIR__ . '/_print.php';
    rpt_send($table, 'Penjadwalan Driver', $base, $sub, null, 'landscape', 'reports.dispatch.print');
}

report_send_download_headers($base, 'csv', 'text/csv; charset=UTF-8');
echo "\xEF\xBB\xBF"; // BOM UTF-8 agar Excel membaca karakter Indonesia dengan benar
$out = fopen('php://output', 'w');
foreach ($table as $row) {
    fputcsv($out, $row, ',', '"', '');
}
fclose($out);
audit('reports.dispatch.print', $base . ' (CSV)');
