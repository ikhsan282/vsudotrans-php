<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.finance');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid = active_company_id();
if ($cid === null) {
    flash('error', 'Pilih perusahaan aktif terlebih dahulu.');
    redirect('pages/tour/partners/index.php');
}

$partnerFilter = (int) ($_GET['partner_id'] ?? $_POST['partner_id'] ?? 0);
$bookingPre    = (int) ($_GET['booking_id'] ?? 0);
$amountPre     = (float) ($_GET['amount'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act  = (string) ($_POST['act'] ?? 'pay');
    $user = (string) ($_SESSION['username'] ?? 'admin');
    try {
        if ($act === 'delete') {
            $sid = (int) ($_POST['settlement_id'] ?? 0);
            tour_settlement_delete($sid, $cid);
            audit('tour.settlement.delete', "Hapus settlement #{$sid}");
            flash('success', 'Settlement mitra & pengeluaran Buku Kas terkait berhasil dihapus.');
        } else {
            $amt = parse_rupiah_input($_POST['amount'] ?? 0);
            $res = tour_settlement_create($cid, [
                'partner_id'      => (int) ($_POST['partner_id'] ?? 0),
                'booking_id'      => !empty($_POST['booking_id']) ? (int) $_POST['booking_id'] : null,
                'settlement_date' => trim((string) ($_POST['settlement_date'] ?? date('Y-m-d'))),
                'amount'          => $amt,
                'payment_method'  => trim((string) ($_POST['payment_method'] ?? 'Transfer Bank')),
                'reference_no'    => trim((string) ($_POST['reference_no'] ?? '')),
                'note'            => trim((string) ($_POST['note'] ?? '')),
            ], $user);
            audit('tour.settlement.create', "Settlement #{$res['id']} kas #{$res['cash_tx_id']} nominal {$amt}");
            flash('success', 'Settlement HPP sebesar ' . rupiah($amt) . ' tercatat dan masuk ke Pengeluaran Buku Kas.');
        }
    } catch (Throwable $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('pages/tour/partners/settlements.php' . ($partnerFilter > 0 ? '?partner_id=' . $partnerFilter : ''));
}

$partners = tour_partner_balances($cid);
$bookings = db()->query("SELECT tb.id, tb.document_number, tp.name AS package_name, tb.date
    FROM tour_bookings tb JOIN tour_packages tp ON tp.id = tb.package_id
    WHERE tb.company_id = {$cid} ORDER BY tb.date DESC, tb.id DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC);

$whereS = $partnerFilter > 0 ? ' AND tps.partner_id = ' . $partnerFilter : '';
$hist = db()->query("SELECT tps.*, tp.name AS partner_name, tb.document_number
    FROM tour_partner_settlements tps
    JOIN tour_partners tp ON tp.id = tps.partner_id
    LEFT JOIN tour_bookings tb ON tb.id = tps.booking_id
    WHERE tps.company_id = {$cid} {$whereS}
    ORDER BY tps.settlement_date DESC, tps.id DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC);

$active = 'tour_partners';
$title  = 'Settlement HPP Mitra Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Settlement HPP Mitra Wisata',
        ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Mitra & HPP Wisata' => 'pages/tour/partners/index.php', 'Settlement' => null],
        [['text' => number_format(count($hist), 0, ',', '.') . ' Settlement', 'class' => 'bg-light text-secondary border']],
        [['label' => 'Kembali ke Mitra', 'href' => 'pages/tour/partners/index.php', 'icon' => 'arrow-left', 'class' => 'btn btn-sm btn-outline-secondary']]
    ) ?>

    <div class="row g-3">
        <div class="col-12 col-lg-5">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent fw-bold"><i class="bi bi-cash-coin me-1 text-success"></i>Catat Pembayaran ke Mitra</div>
                <div class="card-body">
                    <form method="post" class="row g-2">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="pay">
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Mitra Wisata *</label>
                            <select name="partner_id" class="form-select form-select-sm" required>
                                <option value="">— Pilih Mitra —</option>
                                <?php foreach ($partners as $p): ?>
                                    <option value="<?= (int) $p['id'] ?>" <?= $partnerFilter === (int) $p['id'] ? 'selected' : '' ?>>
                                        <?= e($p['name'] . ($p['balance_due'] > 0 ? ' (Sisa ' . rupiah($p['balance_due']) . ')' : '')) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Tautkan ke Booking Wisata (Opsional)</label>
                            <select name="booking_id" class="form-select form-select-sm">
                                <option value="">— Pembayaran Gabungan / Umum —</option>
                                <?php foreach ($bookings as $bk): ?>
                                    <option value="<?= (int) $bk['id'] ?>" <?= $bookingPre === (int) $bk['id'] ? 'selected' : '' ?>>
                                        <?= e($bk['document_number'] . ' · ' . $bk['package_name'] . ' (' . $bk['date'] . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Tanggal Bayar *</label>
                            <input type="date" name="settlement_date" class="form-control form-control-sm" value="<?= e(date('Y-m-d')) ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Nominal (Rp) *</label>
                            <input type="text" inputmode="numeric" name="amount" class="form-control form-control-sm js-rupiah-input text-end" data-allow-empty="1" value="<?= $amountPre > 0 ? e(format_nominal($amountPre)) : '' ?>" placeholder="0" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Metode Bayar</label>
                            <select name="payment_method" class="form-select form-select-sm">
                                <option value="Transfer Bank">Transfer Bank</option>
                                <option value="Tunai / Cash">Tunai / Cash</option>
                                <option value="QRIS">QRIS</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">No. Referensi</label>
                            <input type="text" name="reference_no" class="form-control form-control-sm" placeholder="No. Bukti Transfer">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Catatan</label>
                            <input type="text" name="note" class="form-control form-control-sm" placeholder="Pelunasan HPP kapal & homestay">
                        </div>
                        <div class="col-12 pt-2">
                            <button type="submit" class="btn btn-success btn-sm w-100"><i class="bi bi-check-lg me-1"></i>Simpan &amp; Catat ke Buku Kas</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-7">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent fw-bold">Riwayat Settlement Mitra</div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr><th>Tanggal</th><th>Mitra &amp; Referensi</th><th class="text-end">Nominal</th><th class="text-end">Aksi</th></tr>
                            </thead>
                            <tbody>
                            <?php if (!$hist): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">Belum ada riwayat settlement.</td></tr>
                            <?php else: foreach ($hist as $h): ?>
                                <tr>
                                    <td class="text-nowrap"><?= e(tanggal_indo((string) $h['settlement_date'])) ?></td>
                                    <td>
                                        <div class="fw-semibold"><?= e((string) $h['partner_name']) ?></div>
                                        <div class="text-muted">
                                            <?= e((string) $h['payment_method']) ?>
                                            <?= !empty($h['document_number']) ? ' · Resi ' . e((string) $h['document_number']) : '' ?>
                                            <?= !empty($h['reference_no']) ? ' · Ref ' . e((string) $h['reference_no']) : '' ?>
                                        </div>
                                        <?php if (!empty($h['note'])): ?><div class="text-muted"><?= e((string) $h['note']) ?></div><?php endif; ?>
                                    </td>
                                    <td class="text-end fw-bold text-danger"><?= e(rupiah((float) $h['amount'])) ?></td>
                                    <td class="text-end">
                                        <form method="post" onsubmit="return confirm('Hapus catatan settlement ini beserta pengeluaran Buku Kas terkait?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="act" value="delete">
                                            <input type="hidden" name="settlement_id" value="<?= (int) $h['id'] ?>">
                                            <input type="hidden" name="partner_id" value="<?= (int) $partnerFilter ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>

