<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid       = active_company_id();
$canManage = can('tour.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'delete') {
    require_permission('tour.manage');
    verify_csrf();
    $delId = (int) ($_POST['id'] ?? 0);
    $bk    = $delId > 0 ? booking_find('tour', $delId) : null;
    if (!$bk) {
        flash('error', 'Pemesanan wisata tidak ditemukan.');
        redirect('pages/tour/bookings/index.php');
    }
    assert_company_access((int) $bk['company_id']);
    try {
        $doc = tour_booking_delete($delId, (int) $bk['company_id']);
        audit('booking.tour.delete', "Pemesanan wisata #{$delId} ({$doc})");
        flash('success', "Pemesanan wisata {$doc} berhasil dihapus.");
    } catch (Throwable $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('pages/tour/bookings/index.php');
}

[$wSql, $wTypes, $wParams] = company_scope('tb.company_id');
$where  = [$wSql !== '' ? $wSql : '1=1'];
$types  = $wTypes;
$params = $wParams;

$q        = trim((string) ($_GET['q'] ?? ''));
$tripMode = trim((string) ($_GET['trip_mode'] ?? ''));
$statuses = parse_booking_statuses_filter($_GET['status'] ?? null);
$payStat  = trim((string) ($_GET['pay_status'] ?? ''));

if (in_array($tripMode, ['private', 'open_trip'], true)) {
    $where[]  = 'tb.trip_mode = ?';
    $types   .= 's';
    $params[] = $tripMode;
}
if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = '(tb.document_number LIKE ? OR p.name LIKE ? OR p.phone_number LIKE ? OR tp.name LIKE ?)';
    $types   .= 'ssss';
    array_push($params, $like, $like, $like, $like);
}
$statExpr = "COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type='tour' AND h.booking_id=tb.id ORDER BY h.id DESC LIMIT 1), 'draft')";
if ($statuses) {
    $inPh     = implode(',', array_fill(0, count($statuses), '?'));
    $where[]  = "{$statExpr} IN ({$inPh})";
    $types   .= str_repeat('s', count($statuses));
    array_push($params, ...$statuses);
}
if ($payStat === 'paid') {
    $where[] = "{$statExpr} <> 'cancelled' AND tb.total_payment + 0.01 >= tb.total_price";
} elseif ($payStat === 'partial') {
    $where[] = "{$statExpr} <> 'cancelled' AND tb.total_payment > 0 AND tb.total_payment + 0.01 < tb.total_price";
} elseif ($payStat === 'unpaid') {
    $where[] = "{$statExpr} <> 'cancelled' AND tb.total_payment <= 0 AND tb.total_price > 0";
}

$sql = "SELECT tb.*, tp.name AS package_name, tp.destination, ts.code AS schedule_code,
        p.name AS passenger_name, p.phone_number AS passenger_phone, c.code AS company_code,
        {$statExpr} AS current_status
    FROM tour_bookings tb
    JOIN tour_packages tp ON tp.id = tb.package_id
    JOIN passengers p ON p.id = tb.passenger_id
    JOIN companies c ON c.id = tb.company_id
    LEFT JOIN tour_schedules ts ON ts.id = tb.schedule_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY tb.date DESC, tb.id DESC
    LIMIT 150";

$st = db()->prepare($sql);
if ($types !== '') {
    $st->bind_param($types, ...$params);
}
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

$actions = [];
if ($canManage && $cid !== null) {
    $actions[] = ['label' => 'Buat Pemesanan Wisata', 'href' => 'pages/tour/bookings/detail.php', 'icon' => 'plus-lg', 'class' => 'btn btn-sm btn-primary'];
}

$active = 'tour_bookings';
$title  = 'Pemesanan Paket Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Pemesanan Paket Wisata',
        ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Pemesanan Wisata' => null],
        [['text' => number_format(count($rows), 0, ',', '.') . ' Pemesanan', 'class' => 'bg-light text-secondary border']],
        $actions
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form method="get" class="row g-2 align-items-center erp-filter-bar erp-filter-bar-wide">
                <div class="col-12 col-md-4 col-xl-3">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white text-muted"><i class="bi bi-search"></i></span>
                        <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Cari resi, pemesan, no. HP, nama paket...">
                    </div>
                </div>
                <div class="col-6 col-md-2 col-xl-auto">
                    <select name="trip_mode" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Semua Jenis Trip</option>
                        <option value="private" <?= $tripMode === 'private' ? 'selected' : '' ?>>Private Trip</option>
                        <option value="open_trip" <?= $tripMode === 'open_trip' ? 'selected' : '' ?>>Open Trip</option>
                    </select>
                </div>
                <div class="col-6 col-md-2 col-xl-auto">
                    <?= ui_status_multiselect($statuses) ?>
                </div>
                <div class="col-6 col-md-2 col-xl-auto">
                    <select name="pay_status" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Semua Pembayaran</option>
                        <option value="unpaid" <?= $payStat === 'unpaid' ? 'selected' : '' ?>>Belum Bayar</option>
                        <option value="partial" <?= $payStat === 'partial' ? 'selected' : '' ?>>Sudah DP / Sebagian</option>
                        <option value="paid" <?= $payStat === 'paid' ? 'selected' : '' ?>>Lunas</option>
                    </select>
                </div>
                <?= ui_filter_actions(APP_URL . '/pages/tour/bookings/index.php', ($q !== '' || $tripMode !== '' || !empty($statuses) || $payStat !== '')) ?>
            </form>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th>Resi &amp; Tanggal</th>
                            <th>Paket Wisata</th>
                            <th>Pemesan / Grup</th>
                            <th class="text-end">Total Jual &amp; HPP</th>
                            <th class="text-end">Pembayaran</th>
                            <th>Status</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$rows): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted py-5">
                                <i class="bi bi-calendar2-x fs-2 d-block mb-2 opacity-50"></i>
                                <div class="fw-semibold">Belum ada pemesanan wisata.</div>
                                <?php if ($canManage && $cid !== null): ?>
                                    <a href="<?= e(APP_URL) ?>/pages/tour/bookings/detail.php" class="btn btn-sm btn-primary mt-2"><i class="bi bi-plus-lg me-1"></i>Buat Pemesanan Wisata</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: foreach ($rows as $r):
                        $rem = max(0.0, (float) $r['total_price'] - (float) $r['total_payment']);
                    ?>
                        <tr>
                            <td>
                                <a href="detail.php?id=<?= (int) $r['id'] ?>" class="fw-bold text-decoration-none"><?= e((string) $r['document_number']) ?></a>
                                <div class="text-muted"><?= e(tanggal_indo((string) $r['date'])) ?><?= $r['end_date'] !== $r['date'] ? ' – ' . e(tanggal_indo((string) $r['end_date'])) : '' ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e((string) $r['package_name']) ?></div>
                                <div><?= tour_mode_badge((string) $r['trip_mode']) ?> <?= !empty($r['schedule_code']) ? '<span class="badge bg-body-secondary text-body border">' . e((string) $r['schedule_code']) . '</span>' : '' ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e((string) $r['passenger_name']) ?></div>
                                <div class="text-muted"><?= (int) $r['pax_count'] ?> Pax · <?= e((string) ($r['passenger_phone'] ?: '-')) ?></div>
                            </td>
                            <td class="text-end">
                                <div class="fw-bold"><?= e(rupiah((float) $r['total_price'])) ?></div>
                                <div class="text-muted">HPP: <?= e(rupiah((float) $r['total_cost_hpp'])) ?> · Laba <?= e(rupiah((float) $r['estimated_profit'])) ?></div>
                            </td>
                            <td class="text-end">
                                <div><?= e(rupiah((float) $r['total_payment'])) ?></div>
                                <?php if ($rem > 0.01 && $r['current_status'] !== 'cancelled'): ?>
                                    <div class="text-danger fw-semibold">Sisa <?= e(rupiah($rem)) ?></div>
                                <?php elseif ($r['current_status'] !== 'cancelled'): ?>
                                    <div class="text-success fw-semibold">Lunas</div>
                                <?php endif; ?>
                            </td>
                            <td><?= status_badge((string) $r['current_status']) ?></td>
                            <td class="text-end text-nowrap">
                                <a href="detail.php?id=<?= (int) $r['id'] ?>" class="btn btn-sm btn-outline-primary py-0 px-2" title="Detail / Ubah Pemesanan">
                                    <i class="bi <?= $canManage ? 'bi-pencil-square' : 'bi-eye' ?> me-1"></i><?= $canManage ? 'Detail / Edit' : 'Detail' ?>
                                </a>
                                <a href="<?= e(APP_URL) ?>/tiket.php?no=<?= urlencode((string) $r['document_number']) ?>" target="_blank" class="btn btn-sm btn-outline-danger py-0 px-2" title="Voucher PDF"><i class="bi bi-file-earmark-pdf"></i></a>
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
