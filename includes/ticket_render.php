<?php
/**
 * Renderer bersama E-Tiket resmi (menyatu dengan tata letak `tiket.php?no=...&print=1`).
 * Dipakai oleh WhatsApp Omnichannel (`wa_omni_build_ticket_pdf`) agar PDF yang dikirim via chat
 * identik secara struktur, data, stempel, syarat & ketentuan, dan verifikasi dengan halaman tiket resmi.
 */

/** Bangun konteks E-Tiket terstruktur dari baris hasil query booking + perusahaan + invoice. */
function ticket_build_context_from_row(array $row, string $type): array
{
    require_once __DIR__ . '/booking_service.php';
    require_once __DIR__ . '/invoice_service.php';
    require_once __DIR__ . '/payment_gateway.php';

    $type       = ($type === 'rental') ? 'rental' : 'travel';
    $passengers = booking_passengers_list($type, (int) $row['id'], (int) ($row['passenger_id'] ?? 0));
    $invTotal   = (float) ($row['invoice_total'] ?? $row['total_price']);
    $paid       = !empty($row['invoice_id']) ? invoice_paid_total((int) $row['invoice_id']) : (float) ($row['total_payment'] ?? 0);
    $rem        = max(0.0, round($invTotal - $paid, 2));
    $canPayQris = false;
    if ($rem > 0.01 && ($row['invoice_status'] ?? 'issued') !== 'cancelled') {
        $canPayQris = gateway_active_channel((int) $row['company_id']) !== null;
    }

    $pickupParts = array_filter([
        trim((string) ($row['pickup_address'] ?? '')),
        trim((string) ($row['dist_from'] ?? '')),
        trim((string) ($row['city_from'] ?? '')),
        trim((string) ($row['prov_from'] ?? '')),
    ]);
    $pickupFull = $pickupParts ? implode(', ', $pickupParts) : '—';

    $deliveryParts = array_filter([
        trim((string) ($row['delivery_address'] ?? '')),
        trim((string) ($row['dist_to'] ?? '')),
        trim((string) ($row['city_to'] ?? '')),
        trim((string) ($row['prov_to'] ?? '')),
    ]);
    $deliveryFull = $deliveryParts ? implode(', ', $deliveryParts) : '—';

    $bName = trim((string) ($row['brand_name'] ?? ''));
    $mName = trim((string) ($row['model_name'] ?? ''));
    if ($bName !== '' && $mName !== '') {
        $vUnit = (stripos($mName, $bName) === 0) ? $mName : ($bName . ' ' . $mName);
    } else {
        $vUnit = $bName ?: $mName;
    }
    $vPlat = trim((string) ($row['vehicle_number'] ?? ''));
    $vehicleDisplay = trim($vUnit . ($vPlat !== '' ? ' (' . $vPlat . ')' : ''));

    // Format periode sewa: dd-MMM-yyyy s/d dd-MMM-yyyy (X Hari)
    $sDate = (string) (!empty($row['start_date']) ? $row['start_date'] : $row['date']);
    $eDate = (string) (!empty($row['end_date']) ? $row['end_date'] : $sDate);
    $sTs   = strtotime($sDate);
    $eTs   = strtotime($eDate);
    $days  = ($sTs && $eTs && $eTs >= $sTs) ? (int) round(($eTs - $sTs) / 86400) + 1 : 1;
    $sFmt  = $sTs ? date('d-M-Y', $sTs) : $sDate;
    $eFmt  = $eTs ? date('d-M-Y', $eTs) : $eDate;
    $periodeDisplay = $sFmt . ' s/d ' . $eFmt . ' (' . $days . ' Hari)';

    $categoryLabel = trim((string) ($row['category_name'] ?? ''));
    $serviceLabel  = ($type === 'rental' ? 'Sewa Kendaraan' : 'Tiket Perjalanan')
        . ($categoryLabel !== '' ? ' · ' . $categoryLabel : '');
    $timeShort     = substr(trim((string) ($row['time'] ?? '')), 0, 5);

    $detailRows = [
        ['label' => 'Resi',          'value' => (string) $row['document_number']],
        ['label' => 'Jam Berangkat', 'value' => $timeShort !== '' ? $timeShort . ' WIB' : '—'],
        [
            'label' => $type === 'rental' ? 'Periode Sewa' : 'Tanggal Berangkat',
            'value' => $type === 'rental' ? $periodeDisplay : tanggal_indo((string) $row['date']),
        ],
        ['label' => 'Layanan',       'value' => $serviceLabel],
    ];
    if ($vehicleDisplay !== '' && $vehicleDisplay !== '—') {
        $detailRows[] = ['label' => 'Kendaraan', 'value' => $vehicleDisplay];
    }
    $detailRows[] = [
        'label' => 'Total Harga',
        'value' => rupiah($invTotal),
        'class' => 'tk-price-val',
    ];

    $no         = (string) $row['document_number'];
    $baseAppUrl = rtrim(APP_URL, '/');
    $self_link  = $baseAppUrl . '/tiket.php?no=' . urlencode($no);
    $compWeb    = trim((string) ($row['website'] ?? ''));
    $ver_link   = $compWeb !== ''
        ? (rtrim($compWeb, '/') . '/verifikasi?no=' . urlencode($no))
        : ($baseAppUrl . '/verifikasi.php?no=' . urlencode($no));

    return [
        'type'           => $type,
        'row'            => $row,
        'passengers'     => $passengers,
        'invTotal'       => $invTotal,
        'paid'           => $paid,
        'rem'            => $rem,
        'canPayQris'     => $canPayQris,
        'pickupFull'     => $pickupFull,
        'deliveryFull'   => $deliveryFull,
        'vehicleDisplay' => $vehicleDisplay,
        'periodeDisplay' => $periodeDisplay,
        'timeShort'      => $timeShort,
        'detailRows'     => $detailRows,
        'self_link'      => $self_link,
        'ver_link'       => $ver_link,
    ];
}

/** Ambil data E-Tiket lengkap berdasarkan booking_id & company_id (identik dengan query `tiket.php`). */
function ticket_fetch_by_id(string $type, int $bookingId, int $companyId): ?array
{
    $type  = ($type === 'rental') ? 'rental' : 'travel';
    $table = $type === 'rental' ? 'rental_car_bookings' : 'travel_ticket_bookings';
    $extraCols = $type === 'rental'
        ? 'b.start_date, b.end_date, b.trip,'
        : 'NULL AS start_date, NULL AS end_date, 0 AS trip,';

    $sql = "SELECT b.id, b.company_id, b.document_number, b.date, b.time, b.pickup_address, b.delivery_address,
            b.total_price, b.total_payment, b.created_user, b.passenger_id, {$extraCols}
            c.code AS company_code, c.name AS company_name, c.address, c.phone_number, c.email, c.website, c.logo, c.stamp,
            i.id AS invoice_id, i.status AS invoice_status, i.total AS invoice_total, i.invoice_no,
            cp1.name AS city_from, cp2.name AS city_to,
            dp1.name AS dist_from, dp2.name AS dist_to,
            pp1.name AS prov_from, pp2.name AS prov_to,
            p.name AS passenger_name, p.phone_number AS passenger_phone,
            v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
            CONCAT_WS(' ', bv.name, mu.name) AS vehicle_name,
            COALESCE(NULLIF(v.vehicle_category, ''), cv.name, '') AS category_name
        FROM {$table} b
        JOIN companies c ON c.id = b.company_id
        LEFT JOIN invoices i ON i.document_number = b.document_number
        LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
        LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
        LEFT JOIN districts dp1 ON dp1.id = b.pickup_point_district_id
        LEFT JOIN districts dp2 ON dp2.id = b.delivery_point_district_id
        LEFT JOIN provinces pp1 ON pp1.id = b.pickup_point_province_id
        LEFT JOIN provinces pp2 ON pp2.id = b.delivery_point_province_id
        LEFT JOIN passengers p ON p.id = b.passenger_id
        LEFT JOIN vehicles v ON v.id = b.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
        LEFT JOIN model_units mu ON mu.id = v.model_unit_id
        LEFT JOIN category_vehicles cv ON cv.id = b.category_vehicle_id
        WHERE b.id = ? AND b.company_id = ? LIMIT 1";

    $st = db()->prepare($sql);
    $st->bind_param('ii', $bookingId, $companyId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$row) {
        return null;
    }
    return ticket_build_context_from_row($row, $type);
}

/**
 * Render HTML E-Tiket resmi siap-Dompdf (`pdf_render`), mengikuti desain penuh `tiket.php?no=...&print=1`
 * tanpa ketergantungan CSS eksternal & aman di Dompdf (tanpa flexbox untuk footer agar menempel rapi di bawah).
 */
function ticket_render_official_pdf_html(array $ctx): string
{
    $row          = $ctx['row'];
    $type         = (string) $ctx['type'];
    $passengers   = $ctx['passengers'];
    $detailRows   = $ctx['detailRows'];
    $pickupFull   = (string) $ctx['pickupFull'];
    $deliveryFull = (string) $ctx['deliveryFull'];
    $verLink      = (string) $ctx['ver_link'];

    $logoPath = (string) ($row['logo'] ?? '');
    $logoSrc  = $logoPath !== '' ? resolve_asset_data_uri($logoPath) : '';
    $isMtm    = strcasecmp((string) ($row['company_code'] ?? ''), 'MTM') === 0 || str_contains($logoPath, 'mtm');
    if ($logoSrc === '' && $isMtm) {
        $logoSrc = resolve_asset_data_uri('assets/brand/logo-mtm.png');
    }

    $stampPath = (string) ($row['stamp'] ?? '');
    $stampSrc  = $stampPath !== '' ? resolve_asset_data_uri($stampPath) : '';
    if ($stampSrc === '' && ($isMtm || str_contains($stampPath, 'mtm'))) {
        $stampSrc = resolve_asset_data_uri('assets/brand/stamp-mtm.png');
    }

    $detailHtml = '';
    foreach ($detailRows as $dr) {
        $valCls = !empty($dr['class']) ? (' ' . e((string) $dr['class'])) : '';
        $detailHtml .= '<tr>'
            . '<td class="tk-kv-k">' . e((string) $dr['label']) . '</td>'
            . '<td class="tk-kv-v' . $valCls . '">' . e((string) $dr['value']) . '</td>'
            . '</tr>';
    }

    $paxHtml = '';
    if (!$passengers) {
        $paxHtml = '<tr><td class="text-center text-muted">1</td><td>Orang</td><td>—</td><td>—</td></tr>';
    } else {
        foreach ($passengers as $i => $p) {
            $tipe = ((int) ($p['is_primary'] ?? 0) === 1) ? 'Orang (utama)' : 'Orang';
            $telp = trim((string) ($p['phone_number'] ?? ''));
            $paxHtml .= '<tr>'
                . '<td class="text-center text-muted">' . ($i + 1) . '</td>'
                . '<td>' . $tipe . '</td>'
                . '<td>' . e((string) $p['name']) . '</td>'
                . '<td>' . e($telp !== '' ? $telp : '—') . '</td>'
                . '</tr>';
        }
    }

    $termsHtml = '';
    if ($type !== 'rental') {
        $termsHtml = '<div class="tk-terms mt-4">'
            . '<div class="tk-terms-title">Syarat &amp; Ketentuan Perjalanan:</div>'
            . '<ul>'
            . '<li>Penumpang wajib berada di titik penjemputan dan nomor telepon aktif minimal <strong>15–30 menit</strong> sebelum jadwal keberangkatan.</li>'
            . '<li>Kapasitas bagasi cuma-cuma maksimal 1 tas koper standar + 1 tas jinjing per penumpang. Muatan berlebih wajib konfirmasi terlebih dahulu.</li>'
            . '<li><strong>Perubahan Jadwal (Reschedule):</strong> Perubahan jam/tanggal perjalanan dapat dilakukan maksimal <strong>H-1 (24 jam)</strong> sebelum keberangkatan sesuai ketersediaan kursi.</li>'
            . '<li><strong>Pembatalan (Cancel / No-Show):</strong> Pembatalan pada hari keberangkatan atau penumpang tidak dapat dihubungi saat driver tiba di lokasi penjemputan dianggap hangus (non-refundable).</li>'
            . '</ul>'
            . '</div>';
    }

    $logoBlock = $logoSrc !== ''
        ? '<img src="' . $logoSrc . '" alt="' . e((string) $row['company_name']) . '" class="tk-logo">'
        : '<div class="fw-bold" style="font-size:14pt">' . e((string) $row['company_name']) . '</div>';

    $stampBlock = $stampSrc !== ''
        ? '<table class="tk-lay w-100" style="margin-bottom:6pt"><tr><td></td>'
            . '<td class="text-end align-bottom" style="width:170px; vertical-align:bottom !important;">'
            . '<img class="tk-stamp" src="' . $stampSrc . '" alt="Stempel ' . e((string) $row['company_name']) . '" style="vertical-align:bottom;">'
            . '</td></tr></table>'
        : '';

    $createdUser = trim((string) ($row['created_user'] ?? '')) ?: '—';
    $dateCreated = tanggal_indo((string) $row['date']);

    return '<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Tiket ' . e((string) $row['document_number']) . '</title>
<style>
@page { size: A4; margin: 12mm 12mm 12mm 12mm; }
* { box-sizing: border-box; }
body { font-family: "DejaVu Sans", Helvetica, Arial, sans-serif; color: #212529; background: #fff; margin: 0; padding: 0; }
.tk-doc { color: #777; font-size: 7.5pt; letter-spacing: .4px; text-transform: uppercase; white-space: nowrap; }
.tk-v { font-weight: bold; font-size: 9pt; line-height: 14pt; }
.tk-body { font-size: 9pt; line-height: 13pt; }
.tk-sub { font-size: 10.5pt; font-weight: bold; line-height: 15pt; color: #1a1a1a; }
.tk-addr { font-size: 9pt; font-weight: bold; }
.tk-foot { font-size: 9pt; }
.tk-ver { font-size: 7.2pt; color: #777; }
.tk-eti { font-size: 25.5pt; font-weight: bold; white-space: nowrap; text-align: right; color: #111; line-height: 1.05; margin: 0; }
.tk-sect { font-size: 9.8pt; font-weight: bold; }
table.tk-tbl { font-size: 9pt; width: 100%; border-collapse: collapse; table-layout: fixed; }
table.tk-tbl th { background: #f2f2f2; font-size: 8.2pt; font-weight: bold; text-align: left; }
.text-center { text-align: center !important; }
.text-end { text-align: right; }
.text-muted { color: #6c757d; }
.align-bottom { vertical-align: bottom !important; }
.align-top { vertical-align: top !important; }
.fw-bold, strong { font-weight: bold; }
.mt-4 { margin-top: 16pt; }
.mt-2 { margin-top: 6pt; }
.mb-1 { margin-bottom: 3pt; }
.mb-0 { margin-bottom: 0; }
.w-100 { width: 100%; }
.table { width: 100%; border-collapse: collapse; }
.table td, .table th { padding: 5px 8px; vertical-align: top; }
.table-bordered td, .table-bordered th { border: 1px solid #d9d9d9; }
.text-break { word-break: break-all; }
.tk-stamp { width: 152px; }
.tk-terms { background: #fafafa; border: 1px solid #e0e0e0; border-radius: 4px; padding: 8px 12px; font-size: 8pt; line-height: 11.5pt; color: #444; }
.tk-terms-title { font-weight: bold; font-size: 8.5pt; margin-bottom: 4px; color: #222; text-transform: uppercase; letter-spacing: .3px; }
.tk-terms ul { margin: 0; padding-left: 15px; }
.tk-terms li { margin-bottom: 2px; }
.tk-logo { height: 46px; width: auto; max-width: 220px; }
.tk-head { margin-bottom: 4px; }
table.tk-lay { border-collapse: collapse; table-layout: fixed; width: 100%; }
table.tk-lay > tbody > tr > td { border: 0; padding: 0; vertical-align: top; }
table.tk-lay > tbody > tr > td.tk-split-left { width: 38%; padding-right: 12pt; vertical-align: top; }
table.tk-lay > tbody > tr > td.tk-split-right { width: 62%; padding-left: 12pt; vertical-align: top; }
.tk-sect-lbl { color: #888; font-size: 7pt; font-weight: bold; letter-spacing: .6px; text-transform: uppercase; margin-bottom: 4pt; }
.tk-hr { border: 0; border-top: 1px solid #dee2e6; margin: 6pt 0 10pt 0; }
table.tk-kv { width: 100%; border-collapse: collapse; table-layout: fixed; }
table.tk-kv td { padding: 2.5pt 0; vertical-align: middle; border-bottom: 1px dashed #eceff2; }
table.tk-kv tr:last-child td { border-bottom: 0; padding-bottom: 0; }
table.tk-kv tr:first-child td { padding-top: 0; }
table.tk-kv td.tk-kv-k { width: 92pt; color: #6c757d; font-size: 7.2pt; font-weight: bold; letter-spacing: .3px; text-transform: uppercase; white-space: nowrap; }
table.tk-kv td.tk-kv-v { color: #111; font-size: 8.6pt; font-weight: bold; line-height: 12.5pt; }
.tk-price-val { color: #0a58ca !important; font-size: 9.5pt !important; font-weight: bold !important; }
.tk-body-content { padding-bottom: 135pt; }
.tk-footer { position: fixed; bottom: 0; left: 0; right: 0; }
</style>
</head>
<body>
<div class="tk-body-content">
    <table class="tk-lay tk-head w-100"><tr>
        <td class="align-top" style="width:55%">' . $logoBlock . '</td>
        <td class="text-end align-top" style="width:45%"><h1 class="tk-eti">E-TIKET</h1></td>
    </tr></table>
    <hr class="tk-hr">

    <table class="tk-lay w-100"><tr>
        <td class="tk-split-left">
            <div class="tk-sect-lbl">Perusahaan</div>
            <div class="tk-sub mb-1">' . e((string) $row['company_name']) . '</div>
            <div class="tk-body text-muted" style="line-height:13.5pt;">' . e((string) ($row['address'] ?? '')) . '</div>
        </td>
        <td class="tk-split-right">
            <div class="tk-sect-lbl">Detail Pemesanan</div>
            <table class="tk-kv">' . $detailHtml . '</table>
        </td>
    </tr></table>

    <div class="tk-sect mb-1" style="margin-top:12pt;">Detail Penumpang</div>
    <table class="table table-bordered tk-tbl mb-0">
        <thead><tr>
            <th style="width:6%" class="text-center">#</th>
            <th style="width:20%">Tipe</th>
            <th style="width:44%">Nama</th>
            <th style="width:30%">Nomor Telepon</th>
        </tr></thead>
        <tbody>' . $paxHtml . '</tbody>
    </table>

    <table class="tk-lay w-100 mt-4"><tr>
        <td style="width:50%;padding-right:15px;vertical-align:top;">
            <div class="tk-doc">Alamat / Titik Penjemputan</div>
            <div class="tk-addr">' . e($pickupFull) . '</div>
        </td>
        <td style="width:50%;padding-left:15px;vertical-align:top;">
            <div class="tk-doc">Alamat / Titik Pengantaran</div>
            <div class="tk-addr">' . e($deliveryFull) . '</div>
        </td>
    </tr></table>

    ' . $termsHtml . '
</div>

<div class="tk-footer">
    ' . $stampBlock . '
    <div class="tk-ver" style="border-top:1px dashed #c8c8c8;padding-top:8px;">
        <table class="tk-lay w-100"><tr>
            <td class="align-bottom tk-ver" style="width:54%; vertical-align:bottom !important;">
                Cek keaslian melalui: <span class="text-break">' . e($verLink) . '</span>
            </td>
            <td class="text-end align-bottom tk-ver" style="width:46%; vertical-align:bottom !important;">
                Dibuat oleh <strong>' . e($createdUser) . '</strong> pada tanggal <strong>' . e($dateCreated) . '</strong>
            </td>
        </tr></table>
    </div>
</div>
</body>
</html>';
}
