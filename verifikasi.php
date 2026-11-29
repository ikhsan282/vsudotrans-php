<?php
/**
 * Verifikasi tiket publik: GET /verifikasi.php?no=<document_number>.
 * Hanya menampilkan status keaslian + rute/tanggal/jam. TANPA data pribadi
 * (nama, telepon, alamat) — untuk dibagikan/scan oleh pihak ketiga.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/booking_service.php';

$no = strtoupper(trim((string) ($_GET['no'] ?? '')));
$companyCode = strtoupper(trim((string) ($_GET['company'] ?? '')));
$row = null;
if (booking_doc_valid($no)) {
    $type = booking_resolve_type_by_doc($no, $companyCode);
    if ($type === 'tour') {
        $sql = "SELECT b.document_number, b.date, b.end_date AS end_date, b.time, c.code AS company_code, c.name AS company_name, c.logo AS company_logo,
                i.status AS invoice_status, b.meeting_point AS city_from, tp.destination AS city_to,
                COALESCE((SELECT h.to_status FROM booking_status_history h
                           WHERE h.booking_type = ? AND h.booking_id = b.id
                           ORDER BY h.id DESC LIMIT 1), 'draft') AS booking_status
            FROM tour_bookings b
            JOIN tour_packages tp ON tp.id = b.package_id
            JOIN companies c ON c.id = b.company_id
            LEFT JOIN invoices i ON i.document_number = b.document_number
            WHERE b.document_number = ?";
        if ($companyCode !== '') {
            $sql .= ' AND c.code = ? LIMIT 1';
            $st = db()->prepare($sql);
            $st->bind_param('sss', $type, $no, $companyCode);
        } else {
            $sql .= ' LIMIT 1';
            $st = db()->prepare($sql);
            $st->bind_param('ss', $type, $no);
        }
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
    } else {
    $table = $type === 'rental' ? 'rental_car_bookings' : 'travel_ticket_bookings';
    $extraCols = $type === 'rental' ? 'b.start_date, b.end_date,' : 'NULL AS start_date, NULL AS end_date,';
    $sql = "SELECT b.document_number, b.date, b.time, {$extraCols} c.code AS company_code, c.name AS company_name, c.logo AS company_logo,
            i.status AS invoice_status, cp1.name AS city_from, cp2.name AS city_to,
            COALESCE((SELECT h.to_status FROM booking_status_history h
                       WHERE h.booking_type = ? AND h.booking_id = b.id
                       ORDER BY h.id DESC LIMIT 1), 'draft') AS booking_status
        FROM {$table} b
        JOIN companies c ON c.id = b.company_id
        LEFT JOIN invoices i ON i.document_number = b.document_number
        LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
        LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
        WHERE b.document_number = ?";
    if ($companyCode !== '') {
        $sql .= ' AND c.code = ? LIMIT 1';
        $st = db()->prepare($sql);
        $st->bind_param('sss', $type, $no, $companyCode);
    } else {
        $sql .= ' LIMIT 1';
        $st = db()->prepare($sql);
        $st->bind_param('ss', $type, $no);
    }
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    }
}
?><!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Tiket<?= $row ? ' — ' . e($row['document_number']) : '' ?></title>
    <?php
        $verUrlSelf = rtrim(APP_URL, '/') . '/verifikasi.php' . ($no !== '' ? '?no=' . urlencode($no) : '');
        $ogTitleVer = $row
            ? ('Verifikasi Keaslian Tiket ' . $row['document_number'] . ' — ' . $row['company_name'])
            : ('Verifikasi Keaslian Tiket — ' . APP_NAME);
        $ogDescVer = $row
            ? ('Status tiket ' . $row['company_name'] . ' tanggal ' . tanggal_indo((string) ($type === 'rental' ? ($row['start_date'] ?: $row['date']) : $row['date'])) . ' pukul ' . substr((string) $row['time'], 0, 5) . ' WIB.')
            : ('Cek status keaslian E-Tiket resmi melalui sistem ' . APP_NAME . '.');
    ?>
    <?= vst_brand_head_tags([
        'robots'   => 'noindex, nofollow',
        'og_title' => $ogTitleVer,
        'og_desc'  => $ogDescVer,
        'og_url'   => $verUrlSelf,
    ]) ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<main class="container py-5" style="max-width: 560px;">
    <div class="card shadow-sm border-0"><div class="card-body p-4 text-center">
        <?php if ($row && !empty($row['company_logo'])): ?>
            <div class="mb-2">
                <img src="<?= e(resolve_asset_url((string) $row['company_logo'])) ?>" alt="<?= e($row['company_name']) ?>" style="max-height:46px;max-width:170px;object-fit:contain;background:#fff;padding:4px 8px;border-radius:8px;border:1px solid var(--bs-border-color);" onerror="this.parentElement.style.display='none'">
            </div>
        <?php endif; ?>
        <h5 class="fw-bold mb-3">Verifikasi Tiket</h5>
        <?php if (!$row): ?>
            <div class="alert alert-danger mb-0">Tiket <strong><?= e($no ?: '—') ?></strong> tidak ditemukan / tidak sah.</div>
        <?php else:
            $batal = strtolower((string) ($row['invoice_status'] ?? '')) === 'cancelled'
                || strtolower((string) ($row['booking_status'] ?? '')) === 'cancelled'; ?>
            <div class="alert alert-<?= $batal ? 'warning' : 'success' ?>">
                <strong><?= $batal ? 'Tiket DIBATALKAN' : 'Tiket SAH' ?></strong>
            </div>
            <table class="table table-sm mb-0 text-start">
                <tr><th style="width:40%">Nomor Tiket</th><td class="fw-bold"><?= e($row['document_number']) ?></td></tr>
                <tr><th>Perusahaan</th><td><?= e($row['company_name']) ?></td></tr>
                <?php if ($type === 'rental'): ?>
                    <tr><th>Layanan</th><td>Sewa Kendaraan</td></tr>
                    <tr><th>Periode Sewa</th><td><?= e(tanggal_indo((string) ($row['start_date'] ?: $row['date']))) ?> s/d <?= e(tanggal_indo((string) ($row['end_date'] ?: $row['date']))) ?></td></tr>
                <?php elseif ($type === 'tour'): ?>
                    <tr><th>Layanan</th><td>Paket Wisata</td></tr>
                    <tr><th>Trip / Rute</th><td><?= e(trim(($row['city_from'] ?? '') . ' -> ' . ($row['city_to'] ?? ''), ' ->') ?: '—') ?></td></tr>
                    <tr><th>Jadwal Trip</th><td><?= e(tanggal_indo((string) $row['date'])) ?><?= !empty($row['end_date']) && $row['end_date'] !== $row['date'] ? ' s/d ' . e(tanggal_indo((string) $row['end_date'])) : '' ?></td></tr>
                <?php else: ?>
                    <tr><th>Rute</th><td><?= e(trim(($row['city_from'] ?? '') . ' - ' . ($row['city_to'] ?? ''), ' -') ?: '—') ?></td></tr>
                    <tr><th>Tanggal</th><td><?= e(tanggal_indo((string) $row['date'])) ?></td></tr>
                <?php endif; ?>
                <tr><th>Jam</th><td><?= e(substr((string) $row['time'], 0, 5)) ?> WIB</td></tr>
            </table>
            <p class="text-muted small mt-3 mb-0">Halaman ini hanya menampilkan status &amp; jadwal. Data penumpang tidak ditampilkan demi privasi.</p>
        <?php endif; ?>
    </div></div>
</main>
</body>
</html>
