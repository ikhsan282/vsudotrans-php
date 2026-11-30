<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid       = active_company_id();
tour_ensure_saturday_open_trips($cid, 12, 50);
$canManage = can('tour.manage');

[$wSql, $wTypes, $wParams] = company_scope('ts.company_id');
$statusF = trim((string) ($_GET['status'] ?? ''));
$q       = trim((string) ($_GET['q'] ?? ''));
$where   = [$wSql !== '' ? $wSql : '1=1'];
$types   = $wTypes;
$params  = $wParams;

if ($statusF !== '' && isset(tour_schedule_statuses()[$statusF])) {
    $where[]  = 'ts.status = ?';
    $types   .= 's';
    $params[] = $statusF;
}
if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = '(ts.code LIKE ? OR tp.name LIKE ? OR tp.destination LIKE ? OR COALESCE(ge.name, ts.guide_name, "") LIKE ?)';
    $types   .= 'ssss';
    array_push($params, $like, $like, $like, $like);
}

$sql = "SELECT ts.*, tp.name AS package_name, tp.destination, tp.open_trip_price,
        v.vehicle_number, e.name AS driver_name, c.code AS company_code,
        COALESCE(NULLIF(ge.name, ''), ts.guide_name, '') AS guide_name_eff,
        COALESCE(NULLIF(ge.phone_number, ''), ts.guide_phone, '') AS guide_phone_eff,
        COALESCE((SELECT SUM(tb.pax_count) FROM tour_bookings tb
                   WHERE tb.schedule_id = ts.id
                     AND COALESCE((SELECT h.to_status FROM booking_status_history h
                                    WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                                    ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'), 0) AS booked_pax,
        COALESCE((SELECT COUNT(*) FROM tour_bookings tb
                   WHERE tb.schedule_id = ts.id
                     AND COALESCE((SELECT h.to_status FROM booking_status_history h
                                    WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                                    ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'), 0) AS booking_cnt
    FROM tour_schedules ts
    JOIN tour_packages tp ON tp.id = ts.package_id
    JOIN companies c ON c.id = ts.company_id
    LEFT JOIN vehicles v ON v.id = ts.vehicle_id
    LEFT JOIN employees e ON e.id = ts.driver_id
    LEFT JOIN employees ge ON ge.id = ts.guide_employee_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY (ts.start_date >= CURDATE()) DESC,
             CASE WHEN ts.start_date >= CURDATE() THEN ts.start_date END ASC,
             ts.start_date DESC, ts.id DESC
    LIMIT 100";

$st = db()->prepare($sql);
if ($types !== '') {
    $st->bind_param($types, ...$params);
}
$st->execute();
$schedules = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

$actions = [];
if ($canManage && $cid !== null) {
    $actions[] = ['label' => 'Buat Jadwal Open Trip', 'href' => 'pages/tour/schedules/form.php', 'icon' => 'plus-lg', 'class' => 'btn btn-sm btn-primary'];
}

$active = 'tour_schedules';
$title  = 'Jadwal Open Trip (Batch)';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Jadwal Open Trip (Batch)',
        ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Jadwal Open Trip' => null],
        [['text' => number_format(count($schedules), 0, ',', '.') . ' Batch', 'class' => 'bg-light text-secondary border']],
        $actions
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form method="get" class="row g-2 align-items-center erp-filter-bar">
                <div class="col-12 col-md-5">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white text-muted"><i class="bi bi-search"></i></span>
                        <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Cari kode batch, paket, destinasi, guide...">
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Semua Status Batch</option>
                        <?php foreach (tour_schedule_statuses() as $k => $v): ?>
                            <option value="<?= e($k) ?>" <?= $statusF === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-4 d-flex gap-2 justify-content-md-end">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Filter</button>
                    <?php if ($statusF !== '' || $q !== ''): ?><a href="index.php" class="btn btn-sm btn-outline-secondary">Reset</a><?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th>Kode Batch</th>
                            <th>Paket &amp; Tanggal</th>
                            <th>Kuota Terisi</th>
                            <th>Tarif / Pax</th>
                            <th>Tour Guide / PIC</th>
                            <th>Status</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$schedules): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted py-5">
                                <i class="bi bi-calendar-week fs-2 d-block mb-2 opacity-50"></i>
                                <div class="fw-semibold">Belum ada jadwal Open Trip.</div>
                                <?php if ($canManage && $cid !== null): ?>
                                    <a href="form.php" class="btn btn-sm btn-primary mt-2"><i class="bi bi-plus-lg me-1"></i>Buat Jadwal Open Trip</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: foreach ($schedules as $s):
                        $qMax  = max(1, (int) $s['quota_max']);
                        $booked = (int) $s['booked_pax'];
                        $pct   = min(100, (int) round(($booked / $qMax) * 100));
                        $price = ($s['price_per_pax_override'] !== null && (float) $s['price_per_pax_override'] > 0)
                            ? (float) $s['price_per_pax_override']
                            : (float) $s['open_trip_price'];
                    ?>
                        <tr>
                            <td><a href="detail.php?id=<?= (int) $s['id'] ?>" class="fw-bold text-decoration-none"><?= e((string) $s['code']) ?></a></td>
                            <td>
                                <div class="fw-semibold"><?= e((string) $s['package_name']) ?></div>
                                <div class="text-muted"><?= e(tanggal_indo((string) $s['start_date'])) ?> s/d <?= e(tanggal_indo((string) $s['end_date'])) ?> · <?= (int) $s['booking_cnt'] ?> booking</div>
                            </td>
                            <td style="min-width:155px">
                                <div class="d-flex justify-content-between mb-1">
                                    <span><strong><?= $booked ?></strong> / <?= $qMax ?> pax</span>
                                    <span class="text-muted">Min <?= (int) $s['min_pax_go'] ?></span>
                                </div>
                                <div class="progress" style="height:6px">
                                    <div class="progress-bar <?= $pct >= 100 ? 'bg-warning' : ($booked >= (int) $s['min_pax_go'] ? 'bg-success' : 'bg-info') ?>" style="width:<?= $pct ?>%"></div>
                                </div>
                            </td>
                            <td class="fw-semibold"><?= e(rupiah($price)) ?></td>
                            <td>
                                <div class="fw-semibold"><?= e((string) (($s['guide_name_eff'] ?? '') ?: 'Belum diset')) ?></div>
                                <?php if (!empty($s['guide_phone_eff'])): ?><div class="text-muted"><?= e((string) $s['guide_phone_eff']) ?></div><?php endif; ?>
                            </td>
                            <td><?= tour_schedule_status_badge((string) $s['status']) ?></td>
                            <td class="text-end text-nowrap">
                                <a href="detail.php?id=<?= (int) $s['id'] ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Manifest &amp; Laba</a>
                                <?php if ($canManage): ?>
                                    <a href="<?= e(APP_URL) ?>/pages/tour/bookings/form.php?package_id=<?= (int) $s['package_id'] ?>&schedule_id=<?= (int) $s['id'] ?>" class="btn btn-sm btn-success py-0 px-2" title="Daftarkan Peserta">+ Peserta</a>
                                    <a href="form.php?id=<?= (int) $s['id'] ?>" class="btn btn-sm btn-outline-secondary py-0 px-2"><i class="bi bi-pencil"></i></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
