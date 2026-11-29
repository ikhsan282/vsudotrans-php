<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid       = active_company_id();
$canManage = can('tour.manage');
$canFin    = can('tour.finance');
$partners  = $cid !== null ? tour_partner_balances($cid) : [];

if ($cid === null && is_super_admin()) {
    $res = db()->query("SELECT tp.*, c.code AS company_code FROM tour_partners tp JOIN companies c ON c.id = tp.company_id ORDER BY c.code, tp.name");
    $partners = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

$totalDue     = array_sum(array_map(static fn($r) => (float) ($r['total_hpp_due'] ?? 0), $partners));
$totalSettled = array_sum(array_map(static fn($r) => (float) ($r['total_settled'] ?? 0), $partners));
$totalBalance = round($totalDue - $totalSettled, 2);

$actions = [];
if ($canFin && $cid !== null) {
    $actions[] = ['label' => 'Catat Pembayaran / Settlement Mitra', 'href' => 'pages/tour/partners/settlements.php', 'icon' => 'cash-stack', 'class' => 'btn btn-sm btn-success'];
}
if ($canManage && $cid !== null) {
    $actions[] = ['label' => 'Tambah Mitra Wisata', 'href' => 'pages/tour/partners/form.php', 'icon' => 'plus-lg', 'class' => 'btn btn-sm btn-primary'];
}

$active = 'tour_partners';
$title  = 'Mitra & HPP Paket Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Mitra &amp; HPP Wisata',
        ['Dashboard' => 'pages/dashboard/index.php', 'Mitra Wisata' => null],
        [],
        $actions,
        'Master vendor lokal (pulau, homestay, kapal, guide, PO bus) & rekap kewajiban HPP yang harus dibayarkan.'
    ) ?>

    <?php if ($cid !== null): ?>
    <div class="row g-3 mb-3">
        <div class="col-12 col-md-4">
            <div class="card shadow-sm border-0"><div class="card-body py-2 px-3">
                <div class="text-muted small">Total Kewajiban HPP Mitra</div>
                <div class="fs-5 fw-bold"><?= e(rupiah($totalDue)) ?></div>
            </div></div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card shadow-sm border-0"><div class="card-body py-2 px-3">
                <div class="text-muted small">Sudah Dibayar (Buku Kas)</div>
                <div class="fs-5 fw-bold text-success"><?= e(rupiah($totalSettled)) ?></div>
            </div></div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card shadow-sm border-0"><div class="card-body py-2 px-3">
                <div class="text-muted small">Sisa Tagihan Mitra</div>
                <div class="fs-5 fw-bold <?= $totalBalance > 0.01 ? 'text-danger' : 'text-success' ?>"><?= e(rupiah($totalBalance)) ?></div>
            </div></div>
        </div>
    </div>
    <?php endif; ?>

    <div class="card shadow-sm border-0">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th>Kode</th>
                            <th>Nama Mitra / Vendor</th>
                            <th>Jenis</th>
                            <th>Kontak &amp; Rekening</th>
                            <?php if ($cid !== null): ?>
                                <th class="text-end">Total HPP</th>
                                <th class="text-end">Dibayar</th>
                                <th class="text-end">Sisa Hutang</th>
                            <?php endif; ?>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$partners): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">Belum ada data mitra wisata.</td></tr>
                    <?php else: foreach ($partners as $p):
                        $due = (float) ($p['total_hpp_due'] ?? 0);
                        $set = (float) ($p['total_settled'] ?? 0);
                        $rem = (float) ($p['balance_due'] ?? 0);
                    ?>
                        <tr>
                            <td><span class="badge bg-body-secondary text-body border"><?= e((string) $p['code']) ?></span></td>
                            <td>
                                <div class="fw-semibold"><?= e((string) $p['name']) ?></div>
                                <?php if (empty($p['is_active'])): ?><span class="badge text-bg-secondary">Nonaktif</span><?php endif; ?>
                            </td>
                            <td><?= e(tour_partner_types()[$p['partner_type']] ?? (string) $p['partner_type']) ?></td>
                            <td>
                                <div><?= e((string) ($p['contact_person'] ?: '-')) ?> · <?= e((string) ($p['phone'] ?: '-')) ?></div>
                                <?php if (!empty($p['bank_account'])): ?>
                                    <div class="text-muted"><?= e((string) ($p['bank_name'] . ' ' . $p['bank_account'] . ' a.n ' . $p['bank_holder'])) ?></div>
                                <?php endif; ?>
                            </td>
                            <?php if ($cid !== null): ?>
                                <td class="text-end"><?= e(rupiah($due)) ?></td>
                                <td class="text-end text-success"><?= e(rupiah($set)) ?></td>
                                <td class="text-end fw-bold <?= $rem > 0.01 ? 'text-danger' : 'text-success' ?>"><?= e(rupiah($rem)) ?></td>
                            <?php endif; ?>
                            <td class="text-end text-nowrap">
                                <?php if ($canFin && $cid !== null): ?>
                                    <a href="settlements.php?partner_id=<?= (int) $p['id'] ?>" class="btn btn-sm btn-outline-success py-0 px-2" title="Bayar / Riwayat Settlement"><i class="bi bi-cash-coin me-1"></i>Settlement</a>
                                <?php endif; ?>
                                <?php if ($canManage): ?>
                                    <a href="form.php?id=<?= (int) $p['id'] ?>" class="btn btn-sm btn-outline-secondary py-0 px-2"><i class="bi bi-pencil"></i></a>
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
