<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$id = (int) ($_GET['id'] ?? 0);
[$wSql, $wTypes, $wParams] = company_scope('ts.company_id');
$st = db()->prepare("SELECT ts.*, tp.name AS package_name, tp.code AS package_code, tp.destination, tp.meeting_point AS pkg_meet,
        tp.open_trip_price, v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
        e.name AS driver_name, e.phone_number AS driver_phone,
        COALESCE(NULLIF(ge.name, ''), ts.guide_name, '') AS guide_name_eff,
        COALESCE(NULLIF(ge.phone_number, ''), ts.guide_phone, '') AS guide_phone_eff,
        ge.employment_type AS guide_emp_type
    FROM tour_schedules ts
    JOIN tour_packages tp ON tp.id = ts.package_id
    LEFT JOIN vehicles v ON v.id = ts.vehicle_id
    LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
    LEFT JOIN model_units mu ON mu.id = v.model_unit_id
    LEFT JOIN employees e ON e.id = ts.driver_id
    LEFT JOIN employees ge ON ge.id = ts.guide_employee_id
    WHERE ts.id = ? AND {$wSql} LIMIT 1");
$st->bind_param('i' . $wTypes, $id, ...$wParams);
$st->execute();
$sch = $st->get_result()->fetch_assoc();
$st->close();
if (!$sch) {
    flash('error', 'Jadwal Open Trip tidak ditemukan.');
    redirect('pages/tour/schedules/index.php');
}

$cid = (int) $sch['company_id'];
$stats = tour_schedule_quota_stats($id);
$canManage = can('tour.manage');

$statExpr = "COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type='tour' AND h.booking_id=tb.id ORDER BY h.id DESC LIMIT 1), 'draft')";
$bookings = db()->query("SELECT tb.*, p.name AS passenger_name, p.phone_number AS passenger_phone, {$statExpr} AS current_status
    FROM tour_bookings tb
    JOIN passengers p ON p.id = tb.passenger_id
    WHERE tb.schedule_id = {$id} AND tb.company_id = {$cid}
    ORDER BY tb.id ASC")->fetch_all(MYSQLI_ASSOC);

$participants = db()->query("SELECT tbp.*, tb.document_number
    FROM tour_booking_participants tbp
    JOIN tour_bookings tb ON tb.id = tbp.booking_id
    WHERE tb.schedule_id = {$id} AND tb.company_id = {$cid}
      AND {$statExpr} <> 'cancelled'
    ORDER BY tb.id ASC, tbp.is_leader DESC, tbp.id ASC")->fetch_all(MYSQLI_ASSOC);

$revSum = 0.0; $paidSum = 0.0; $hppSum = 0.0; $profSum = 0.0;
foreach ($bookings as $b) {
    if ($b['current_status'] === 'cancelled') continue;
    $revSum  += (float) $b['total_price'];
    $paidSum += (float) $b['total_payment'];
    $hppSum  += (float) $b['total_cost_hpp'];
    $profSum += (float) $b['estimated_profit'];
}

$actions = [
    ['label' => 'Kembali', 'href' => 'pages/tour/schedules/index.php', 'icon' => 'arrow-left', 'class' => 'btn btn-sm btn-outline-secondary'],
];
if ($canManage) {
    $actions[] = ['label' => 'Daftarkan Peserta', 'href' => 'pages/tour/bookings/form.php?package_id=' . (int) $sch['package_id'] . '&schedule_id=' . $id, 'icon' => 'person-plus', 'class' => 'btn btn-sm btn-success'];
    $actions[] = ['label' => 'Edit Batch', 'href' => 'pages/tour/schedules/form.php?id=' . $id, 'icon' => 'pencil', 'class' => 'btn btn-sm btn-outline-primary'];
}

$active = 'tour_schedules';
$title  = 'Batch Open Trip ' . $sch['code'];
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <div class="no-print">
        <?= ui_page_header(
            'Batch Open Trip: ' . $sch['code'],
            ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Jadwal Open Trip' => 'pages/tour/schedules/index.php', $sch['code'] => null],
            [],
            $actions
        ) ?>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-8">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                        <div>
                            <h5 class="fw-bold mb-1"><?= e((string) $sch['package_name']) ?></h5>
                            <div class="text-muted small">
                                <?= e(tanggal_indo((string) $sch['start_date'])) ?> s/d <?= e(tanggal_indo((string) $sch['end_date'])) ?>
                                · Start <?= e(substr((string) ($sch['departure_time'] ?? '06:30'), 0, 5)) ?> WIB
                                · <?= e((string) ($sch['meeting_point'] ?: $sch['pkg_meet'])) ?>
                            </div>
                        </div>
                        <?= tour_schedule_status_badge((string) $sch['status']) ?>
                    </div>
                    <div class="row g-2 small mt-2">
                        <div class="col-6"><span class="text-muted d-block">Kuota Peserta</span><strong><?= $stats['booked_pax'] ?> / <?= $stats['quota_max'] ?> Pax</strong> (Sisa <?= $stats['remaining_pax'] ?>)</div>
                        <div class="col-6">
                            <span class="text-muted d-block">Tour Guide</span>
                            <strong><?= e((string) (($sch['guide_name_eff'] ?? '') ?: '-')) ?></strong>
                            <?php if (!empty($sch['guide_emp_type'])): ?>
                                <span class="badge bg-body-secondary text-body border fw-normal ms-1"><?= e($sch['guide_emp_type'] === 'Eksternal' ? 'Mitra' : 'Internal') ?></span>
                            <?php endif; ?>
                            <?= !empty($sch['guide_phone_eff']) ? '<div class="text-muted">' . e((string) $sch['guide_phone_eff']) . '</div>' : '' ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body small">
                    <div class="fw-bold mb-2">Rekap Keuangan Batch</div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Omzet Booking</span><strong><?= e(rupiah($revSum)) ?></strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Uang Masuk (DP/Lunas)</span><strong class="text-primary"><?= e(rupiah($paidSum)) ?></strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Total Modal (HPP)</span><strong class="text-danger"><?= e(rupiah($hppSum)) ?></strong></div>
                    <div class="d-flex justify-content-between border-top pt-1 mt-1"><span class="fw-semibold">Estimasi Profit Batch</span><strong class="text-success"><?= e(rupiah($profSum)) ?></strong></div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent fw-bold">Daftar Pemesanan dalam Batch (<?= count($bookings) ?>)</div>
                <div class="card-body p-0"><div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead class="table-light"><tr><th>Resi</th><th>Pemesan</th><th>Pax</th><th class="text-end">Tagihan</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if (!$bookings): ?>
                            <tr><td colspan="5" class="text-center text-muted py-3">Belum ada booking di batch ini.</td></tr>
                        <?php else: foreach ($bookings as $b): ?>
                            <tr>
                                <td><a href="<?= e(APP_URL) ?>/pages/tour/bookings/detail.php?id=<?= (int) $b['id'] ?>" class="fw-bold text-decoration-none"><?= e((string) $b['document_number']) ?></a></td>
                                <td><?= e((string) $b['passenger_name']) ?><div class="text-muted"><?= e((string) ($b['passenger_phone'] ?: '-')) ?></div></td>
                                <td><?= (int) $b['pax_count'] ?></td>
                                <td class="text-end"><?= e(rupiah((float) $b['total_price'])) ?><div class="text-muted">Bayar <?= e(rupiah((float) $b['total_payment'])) ?></div></td>
                                <td><?= status_badge((string) $b['current_status']) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div></div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
                    <span class="fw-bold">Manifest Gabungan Peserta (<?= count($participants) ?>)</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Cetak Manifest</button>
                </div>
                <div class="card-body p-0"><div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead class="table-light"><tr><th>#</th><th>Nama Peserta</th><th>L/P</th><th class="text-center">Umur</th><th>No. HP</th><th>No. ID</th><th>Resi</th></tr></thead>
                        <tbody>
                        <?php if (!$participants): ?>
                            <tr><td colspan="7" class="text-center text-muted py-3">Belum ada peserta tercatat.</td></tr>
                        <?php else: foreach ($participants as $i => $pt): ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td class="fw-semibold"><?= e((string) $pt['name']) ?> <?= !empty($pt['is_leader']) ? '<span class="badge bg-primary-subtle text-primary-emphasis">Ketua</span>' : '' ?></td>
                                <td><?= e(tour_gender_label($pt['gender'] ?? null)) ?></td>
                                <td class="text-center"><?= $pt['age'] !== null ? ((int) $pt['age'] . ' thn') : '-' ?></td>
                                <td><?= e((string) ($pt['phone'] ?: '-')) ?></td>
                                <td><?= e((string) ($pt['id_number'] ?: '-')) ?></td>
                                <td><?= e((string) $pt['document_number']) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div></div>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
