<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../includes/payment_gateway.php';
require_once __DIR__ . '/../../../includes/azure_blob.php';

tour_ensure_schema();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$rawBk = $id > 0 ? booking_find('tour', $id) : null;
if (!$rawBk) {
    flash('error', 'Pemesanan wisata tidak ditemukan.');
    redirect('pages/tour/bookings/index.php');
}
assert_company_access((int) $rawBk['company_id']);
$cid       = (int) $rawBk['company_id'];
$canManage = can('tour.manage');
$canFin    = can('tour.finance');
$user      = (string) ($_SESSION['username'] ?? 'admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string) ($_POST['act'] ?? '');
    $tab = trim((string) ($_POST['active_tab'] ?? 'detail'));
    try {
        if ($act === 'delete') {
            require_permission('tour.manage');
            $doc = tour_booking_delete($id, $cid);
            audit('booking.tour.delete', "Pemesanan wisata #{$id} ({$doc})");
            flash('success', "Pemesanan wisata {$doc} berhasil dihapus.");
            redirect('pages/tour/bookings/index.php');
        } elseif ($act === 'status') {
            require_permission('tour.manage');
            $to = (string) ($_POST['to_status'] ?? 'scheduled');
            $rs = trim((string) ($_POST['reason'] ?? '')) ?: 'Perubahan status wisata';
            booking_change_status('tour', $id, $cid, $to, $rs, $user);
            if (!empty($rawBk['schedule_id'])) {
                tour_schedule_refresh_full_status((int) $rawBk['schedule_id']);
            }
            audit('booking.tour.status', "Wisata #{$id} -> {$to}");
            flash('success', 'Status pemesanan wisata diperbarui.');
        } elseif ($act === 'add_participant') {
            require_permission('tour.manage');
            $nm     = trim((string) ($_POST['name'] ?? ''));
            $rawAge = trim((string) ($_POST['age'] ?? ''));
            $age    = ($rawAge !== '' && is_numeric($rawAge)) ? max(0, min(120, (int) $rawAge)) : null;
            $rawGnd = strtoupper(trim((string) ($_POST['gender'] ?? '')));
            $gender = in_array($rawGnd, ['L', 'P'], true) ? $rawGnd : null;
            $ph     = trim((string) ($_POST['phone'] ?? ''));
            $idn    = trim((string) ($_POST['id_number'] ?? ''));
            if ($nm === '') throw new InvalidArgumentException('Nama peserta wajib diisi.');
            $ins = db()->prepare('INSERT INTO tour_booking_participants (booking_id, company_id, name, age, gender, phone, id_number, is_leader) VALUES (?, ?, ?, ?, ?, ?, ?, 0)');
            $ins->bind_param('iisisss', $id, $cid, $nm, $age, $gender, $ph, $idn);
            $ins->execute();
            $ins->close();
            flash('success', "Peserta {$nm} ditambahkan ke manifest.");
            $tab = 'manifest';
        } elseif ($act === 'del_participant') {
            require_permission('tour.manage');
            $ptid = (int) ($_POST['pt_id'] ?? 0);
            db()->query("DELETE FROM tour_booking_participants WHERE id = {$ptid} AND booking_id = {$id} AND company_id = {$cid}");
            flash('success', 'Peserta dihapus dari manifest.');
            $tab = 'manifest';
        } elseif ($act === 'pay_manual') {
            require_permission('tour.manage');
            $amt = parse_rupiah_input($_POST['pay_amount'] ?? 0);
            if ($amt <= 0) throw new InvalidArgumentException('Nominal pembayaran harus > Rp 0.');
            $bCur = tour_booking_find($id, $cid);
            $invId = (int) ($bCur['invoice_id'] ?? 0);
            if ($invId <= 0) {
                $invId = invoice_issue($cid, 'tour', $id, !empty($bCur['branch_id']) ? (int) $bCur['branch_id'] : null, (string) $bCur['document_number'], (float) $bCur['total_price'], $user);
            }
            $methodId = (int) ($_POST['payment_method_id'] ?? 0);
            $payType  = trim((string) ($_POST['pay_type'] ?? 'Pelunasan'));
            $payNote  = trim((string) ($_POST['pay_note'] ?? ''));
            $mName    = 'Transfer';
            if ($methodId > 0) {
                $stPm = db()->prepare('SELECT name FROM payment_methods WHERE id = ? LIMIT 1');
                $stPm->bind_param('i', $methodId);
                $stPm->execute();
                $mName = (string) ($stPm->get_result()->fetch_column() ?: 'Transfer');
                $stPm->close();
            }
            $proofPath = !empty($_FILES['pay_proof']['name'])
                ? azure_blob_handle_upload('pay_proof', $cid, 'finance/payment-proofs', date('Y/m'), 'inv-' . $invId)
                : null;
            invoice_add_payment($invId, $cid, $amt, $methodId > 0 ? $methodId : null, trim($payType . ' | ' . $mName . ($payNote !== '' ? ' - ' . $payNote : '')), $user, false, $proofPath, true);
            flash('success', 'Pembayaran sebesar ' . rupiah($amt) . ' dicatat ke Invoice & Buku Kas.');
            $tab = 'payment';
        } elseif ($act === 'settle_partner') {
            require_permission('tour.finance');
            $amt = parse_rupiah_input($_POST['amount'] ?? 0);
            tour_settlement_create($cid, [
                'partner_id'      => (int) ($_POST['partner_id'] ?? 0),
                'booking_id'      => $id,
                'settlement_date' => trim((string) ($_POST['settlement_date'] ?? date('Y-m-d'))),
                'amount'          => $amt,
                'payment_method'  => trim((string) ($_POST['payment_method'] ?? 'Transfer Bank')),
                'reference_no'    => trim((string) ($_POST['reference_no'] ?? '')),
                'note'            => trim((string) ($_POST['note'] ?? '')),
            ], $user);
            flash('success', 'Pembayaran HPP mitra ' . rupiah($amt) . ' dicatat & masuk Pengeluaran Buku Kas.');
            $tab = 'settlement';
        }
    } catch (Throwable $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('pages/tour/bookings/detail.php?id=' . $id . '&tab=' . $tab . '#tab-' . $tab);
}

$b = tour_booking_find($id, $cid);
$invId = (int) ($b['invoice_id'] ?? 0);
$inv   = $invId > 0 ? invoice_find($invId) : null;
$payments = $invId > 0 ? invoice_payments($invId) : [];
$rem = max(0.0, round((float) ($inv['total'] ?? $b['total_price']) - (float) ($inv['paid_total'] ?? $b['total_payment']), 2));
$hasQris = $rem > 0.01 && ($b['current_status'] !== 'cancelled') && gateway_active_channel($cid) !== null;
$payMethods = finance_active_payment_methods($cid);
$rawTab    = (string) ($_GET['tab'] ?? 'detail');
$activeTab = in_array($rawTab, ['detail', 'manifest', 'payment', 'settlement'], true) ? $rawTab : 'detail';

// Ringkas HPP per mitra pada booking ini
$partnerBreakdown = [];
foreach ($b['items'] as $it) {
    if (empty($it['is_included']) || empty($it['partner_id'])) continue;
    $pid = (int) $it['partner_id'];
    if (!isset($partnerBreakdown[$pid])) {
        $partnerBreakdown[$pid] = [
            'partner_id'   => $pid,
            'partner_name' => (string) ($it['partner_name'] ?: 'Mitra #' . $pid),
            'bank_info'    => trim((string) (($it['bank_name'] ?? '') . ' ' . ($it['bank_account'] ?? '') . ' ' . ($it['bank_holder'] ?? ''))),
            'hpp_total'    => 0.0,
            'settled'      => 0.0,
        ];
    }
    $partnerBreakdown[$pid]['hpp_total'] += (float) $it['subtotal_cost'];
}
foreach ($b['settlements'] as $stRow) {
    $pid = (int) $stRow['partner_id'];
    if (isset($partnerBreakdown[$pid])) {
        $partnerBreakdown[$pid]['settled'] += (float) $stRow['amount'];
    }
}

$active = 'tour_bookings';
$title  = 'Detail Wisata ' . $b['document_number'];
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Detail Wisata ' . $b['document_number'],
        ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Pemesanan Wisata' => 'pages/tour/bookings/index.php', $b['document_number'] => null],
        [],
        [
            ['label' => 'Kembali', 'href' => 'pages/tour/bookings/index.php', 'icon' => 'arrow-left', 'class' => 'btn btn-sm btn-outline-secondary'],
            ['label' => 'Voucher PDF', 'href' => 'tiket.php?no=' . urlencode((string) $b['document_number']) . '&format=pdf', 'icon' => 'file-earmark-pdf', 'class' => 'btn btn-sm btn-danger'],
            ['label' => 'Cetak Voucher', 'href' => 'tiket.php?no=' . urlencode((string) $b['document_number']), 'icon' => 'printer', 'class' => 'btn btn-sm btn-outline-dark'],
        ]
    ) ?>

    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item"><a class="nav-link <?= $activeTab === 'detail' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-detail">Ringkasan &amp; HPP</a></li>
        <li class="nav-item"><a class="nav-link <?= $activeTab === 'manifest' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-manifest">Manifest Peserta (<?= count($b['participants']) ?>)</a></li>
        <li class="nav-item"><a class="nav-link <?= $activeTab === 'payment' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-payment">Pembayaran &amp; Invoice</a></li>
        <li class="nav-item"><a class="nav-link <?= $activeTab === 'settlement' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-settlement">Settlement HPP Mitra</a></li>
    </ul>

    <div class="tab-content">
        <!-- TAB 1: DETAIL & STATUS -->
        <div class="tab-pane fade <?= $activeTab === 'detail' ? 'show active' : '' ?>" id="tab-detail">
            <div class="row g-3">
                <div class="col-12 col-lg-7">
                    <div class="card shadow-sm border-0 mb-3"><div class="card-body small">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <div>
                                <h5 class="fw-bold mb-1"><?= e((string) $b['package_name']) ?></h5>
                                <?= tour_mode_badge((string) $b['trip_mode']) ?> <?= status_badge((string) $b['current_status']) ?>
                            </div>
                            <div class="text-end">
                                <div class="text-muted">Total Tagihan</div>
                                <div class="fs-5 fw-bold text-primary"><?= e(rupiah((float) $b['total_price'])) ?></div>
                            </div>
                        </div>
                        <div class="row g-2 mt-2 border-top pt-2">
                            <div class="col-6"><span class="text-muted d-block">Pemesan / Koordinator</span><strong><?= e((string) $b['passenger_name']) ?></strong> (<?= e((string) ($b['passenger_phone'] ?: '-')) ?>)</div>
                            <div class="col-6"><span class="text-muted d-block">Peserta</span><strong><?= (int) $b['pax_count'] ?> Pax</strong></div>
                            <div class="col-6"><span class="text-muted d-block">Jadwal Trip</span><strong><?= e(tanggal_indo((string) $b['date'])) ?><?= $b['end_date'] !== $b['date'] ? ' s/d ' . e(tanggal_indo((string) $b['end_date'])) : '' ?></strong> · <?= e(substr((string) ($b['time'] ?? '07:00'), 0, 5)) ?> WIB</div>
                            <div class="col-6"><span class="text-muted d-block">Meeting Point</span><strong><?= e((string) ($b['meeting_point'] ?: '-')) ?></strong></div>
                            <div class="col-6"><span class="text-muted d-block">Tour Guide</span><strong><?= e((string) ($b['guide_name'] ?: '-')) ?></strong><?= !empty($b['guide_phone']) ? ' (' . e((string) $b['guide_phone']) . ')' : '' ?></div>
                            <div class="col-6"><span class="text-muted d-block">Kode Paket / Batch</span><strong><?= e((string) ($b['package_code'] ?? '-')) ?></strong><?= !empty($b['schedule_code']) ? ' · Batch ' . e((string) $b['schedule_code']) : '' ?></div>
                        </div>
                    </div></div>

                    <div class="card shadow-sm border-0"><div class="card-header bg-transparent fw-bold">Komponen Biaya (Snapshot Deal)</div>
                    <div class="card-body p-0"><div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead class="table-light"><tr><th>Fasilitas</th><th>Mitra</th><th class="text-center">Qty</th><th class="text-end">HPP</th><th class="text-end">Jual Rincian</th></tr></thead>
                            <tbody>
                            <?php foreach ($b['items'] as $it): ?>
                                <tr>
                                    <td><?= e((string) $it['name']) ?></td>
                                    <td class="text-muted"><?= e((string) ($it['partner_name'] ?: 'Internal')) ?></td>
                                    <td class="text-center"><?= (int) $it['qty'] ?></td>
                                    <td class="text-end text-danger"><?= e(rupiah((float) $it['subtotal_cost'])) ?></td>
                                    <td class="text-end"><?= e(rupiah((float) $it['subtotal_sell'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-light fw-bold">
                                <tr><td colspan="3">Total Deal (HPP <?= e(rupiah((float) $b['total_cost_hpp'])) ?> · Profit <?= e(rupiah((float) $b['estimated_profit'])) ?>)</td><td class="text-end text-danger"><?= e(rupiah((float) $b['total_cost_hpp'])) ?></td><td class="text-end text-primary"><?= e(rupiah((float) $b['total_price'])) ?></td></tr>
                            </tfoot>
                        </table>
                    </div></div></div>
                </div>

                <div class="col-12 col-lg-5">
                    <?php if ($canManage): ?>
                    <div class="card shadow-sm border-0 mb-3"><div class="card-header bg-transparent fw-bold">Ubah Status Pemesanan</div>
                    <div class="card-body">
                        <form method="post" class="row g-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="status">
                            <input type="hidden" name="active_tab" value="detail">
                            <div class="col-7">
                                <select name="to_status" class="form-select form-select-sm">
                                    <?php foreach (booking_status_options() as $sk => $sl): ?>
                                        <option value="<?= e($sk) ?>" <?= $b['current_status'] === $sk ? 'selected' : '' ?>><?= e($sl) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-5"><button type="submit" class="btn btn-sm btn-primary w-100">Simpan Status</button></div>
                        </form>
                        <form method="post" class="mt-3 pt-3 border-top" onsubmit="return confirm('Hapus pemesanan wisata ini beserta invoice & catatan kas terkait?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="delete">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Hapus Pemesanan</button>
                        </form>
                    </div></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- TAB 2: MANIFEST PESERTA -->
        <div class="tab-pane fade <?= $activeTab === 'manifest' ? 'show active' : '' ?>" id="tab-manifest">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <?php if ($canManage): ?>
                    <form method="post" class="row g-2 mb-3 pb-3 border-bottom align-items-center">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="add_participant">
                        <input type="hidden" name="active_tab" value="manifest">
                        <div class="col-12 col-md-3"><input type="text" name="name" class="form-control form-control-sm" placeholder="Nama Peserta *" required></div>
                        <div class="col-6 col-md-2">
                            <select name="gender" class="form-select form-select-sm">
                                <option value="">— L/P —</option>
                                <option value="L">Laki-laki</option>
                                <option value="P">Perempuan</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-1"><input type="number" min="0" max="120" name="age" class="form-control form-control-sm text-center" placeholder="Umur"></div>
                        <div class="col-6 col-md-2"><input type="text" name="phone" class="form-control form-control-sm" placeholder="No. HP"></div>
                        <div class="col-6 col-md-2"><input type="text" name="id_number" class="form-control form-control-sm" placeholder="No. KTP"></div>
                        <div class="col-12 col-md-2"><button type="submit" class="btn btn-sm btn-primary w-100">+ Tambah</button></div>
                    </form>
                    <?php endif; ?>
                    <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead class="table-light"><tr><th>#</th><th>Nama Peserta</th><th>Jenis Kelamin</th><th class="text-center">Umur</th><th>No. HP</th><th>No. KTP</th><th class="text-end">Aksi</th></tr></thead>
                        <tbody>
                        <?php foreach ($b['participants'] as $i => $pt): ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td class="fw-semibold"><?= e((string) $pt['name']) ?> <?= !empty($pt['is_leader']) ? '<span class="badge bg-primary-subtle text-primary-emphasis">Ketua</span>' : '' ?></td>
                                <td><?= e(tour_gender_label($pt['gender'] ?? null)) ?></td>
                                <td class="text-center"><?= $pt['age'] !== null ? ((int) $pt['age'] . ' thn') : '-' ?></td>
                                <td><?= e((string) ($pt['phone'] ?: '-')) ?></td>
                                <td><?= e((string) ($pt['id_number'] ?: '-')) ?></td>
                                <td class="text-end">
                                    <?php if ($canManage): ?>
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="act" value="del_participant">
                                        <input type="hidden" name="active_tab" value="manifest">
                                        <input type="hidden" name="pt_id" value="<?= (int) $pt['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-x"></i></button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 3: PEMBAYARAN & INVOICE -->
        <div class="tab-pane fade <?= $activeTab === 'payment' ? 'show active' : '' ?>" id="tab-payment">
            <div class="row g-3">
                <div class="col-12 col-lg-5">
                    <div class="card shadow-sm border-0"><div class="card-body small">
                        <div class="d-flex justify-content-between mb-1"><span>Invoice</span><strong><?= e((string) ($inv['invoice_no'] ?? '-')) ?></strong></div>
                        <div class="d-flex justify-content-between mb-1"><span>Total Tagihan</span><strong><?= e(rupiah((float) ($inv['total'] ?? $b['total_price']))) ?></strong></div>
                        <div class="d-flex justify-content-between mb-1"><span>Sudah Dibayar</span><strong class="text-success"><?= e(rupiah((float) ($inv['paid_total'] ?? $b['total_payment']))) ?></strong></div>
                        <div class="d-flex justify-content-between border-top pt-2 mb-3"><span class="fw-bold">Sisa Tagihan</span><strong class="fs-5 <?= $rem > 0.01 ? 'text-danger' : 'text-success' ?>"><?= e(rupiah($rem)) ?></strong></div>
                        <?php if ($hasQris): ?>
                            <a href="<?= e(APP_URL . '/pages/finance/invoices/gateway_pay.php?no=' . urlencode((string) $b['document_number'])) ?>" target="_blank" class="btn btn-sm btn-outline-primary w-100 mb-3"><i class="bi bi-qr-code me-1"></i>Bayar via QRIS Dinamis</a>
                        <?php endif; ?>
                        <?php if ($canManage && $rem > 0.01 && $b['current_status'] !== 'cancelled'): ?>
                        <form method="post" enctype="multipart/form-data" class="row g-2 border-top pt-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="pay_manual">
                            <input type="hidden" name="active_tab" value="payment">
                            <div class="col-6"><label class="form-label small mb-1">Nominal (Rp)</label><input type="text" inputmode="numeric" name="pay_amount" class="form-control form-control-sm js-rupiah-input text-end" value="<?= e(format_nominal($rem)) ?>" required></div>
                            <div class="col-6"><label class="form-label small mb-1">Jenis</label><select name="pay_type" class="form-select form-select-sm"><option value="Down Payment (DP)">DP</option><option value="Pelunasan" selected>Pelunasan</option></select></div>
                            <div class="col-12"><label class="form-label small mb-1">Metode Pembayaran</label><select name="payment_method_id" class="form-select form-select-sm"><?php foreach ($payMethods as $pm): ?><option value="<?= (int) $pm['id'] ?>"><?= e((string) $pm['name']) ?></option><?php endforeach; ?></select></div>
                            <div class="col-12"><label class="form-label small mb-1">Catatan</label><input type="text" name="pay_note" class="form-control form-control-sm"></div>
                            <div class="col-12"><label class="form-label small mb-1">Bukti Transfer (Opsional)</label><input type="file" name="pay_proof" class="form-control form-control-sm" accept="image/*,.pdf"></div>
                            <div class="col-12"><button type="submit" class="btn btn-sm btn-success w-100">Catat Pembayaran ke Buku Kas</button></div>
                        </form>
                        <?php endif; ?>
                    </div></div>
                </div>
                <div class="col-12 col-lg-7">
                    <div class="card shadow-sm border-0"><div class="card-header bg-transparent fw-bold">Riwayat Pembayaran (1 Invoice Grup)</div>
                    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm mb-0 small">
                        <thead class="table-light"><tr><th>Tanggal</th><th>Jenis &amp; Metode</th><th class="text-end">Nominal</th><th>Oleh</th></tr></thead>
                        <tbody>
                        <?php if (!$payments): ?>
                            <tr><td colspan="4" class="text-center text-muted py-4">Belum ada pembayaran tercatat.</td></tr>
                        <?php else: foreach ($payments as $p): ?>
                            <tr>
                                <td><?= e(tanggal_indo((string) $p['pay_date'])) ?></td>
                                <td><strong><?= e((string) $p['pay_type']) ?></strong> · <?= e((string) $p['pay_method']) ?></td>
                                <td class="text-end fw-bold text-success"><?= e(rupiah((float) $p['amount'])) ?></td>
                                <td class="text-muted"><?= e((string) ($p['created_user'] ?? '-')) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div></div></div>
                </div>
            </div>
        </div>

        <!-- TAB 4: SETTLEMENT HPP MITRA -->
        <div class="tab-pane fade <?= $activeTab === 'settlement' ? 'show active' : '' ?>" id="tab-settlement">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent fw-bold">Rekap Kewajiban HPP Mitra untuk Booking Ini</div>
                <div class="card-body p-0"><div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead class="table-light"><tr><th>Mitra / Vendor</th><th class="text-end">Total HPP</th><th class="text-end">Dibayar</th><th class="text-end">Sisa</th><th class="text-end">Aksi Bayar ke Buku Kas</th></tr></thead>
                        <tbody>
                        <?php if (!$partnerBreakdown): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">Tidak ada item mitra pada booking ini.</td></tr>
                        <?php else: foreach ($partnerBreakdown as $pb):
                            $sisa = max(0.0, round($pb['hpp_total'] - $pb['settled'], 2)); ?>
                            <tr>
                                <td><strong><?= e($pb['partner_name']) ?></strong><?= $pb['bank_info'] !== '' ? '<div class="text-muted">' . e($pb['bank_info']) . '</div>' : '' ?></td>
                                <td class="text-end"><?= e(rupiah($pb['hpp_total'])) ?></td>
                                <td class="text-end text-success"><?= e(rupiah($pb['settled'])) ?></td>
                                <td class="text-end fw-bold <?= $sisa > 0.01 ? 'text-danger' : 'text-success' ?>"><?= e(rupiah($sisa)) ?></td>
                                <td class="text-end">
                                    <?php if ($canFin && $sisa > 0.01): ?>
                                    <form method="post" class="d-inline-flex gap-1 align-items-center">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="act" value="settle_partner">
                                        <input type="hidden" name="active_tab" value="settlement">
                                        <input type="hidden" name="partner_id" value="<?= $pb['partner_id'] ?>">
                                        <input type="hidden" name="settlement_date" value="<?= e(date('Y-m-d')) ?>">
                                        <input type="text" inputmode="numeric" name="amount" value="<?= e(format_nominal($sisa)) ?>" class="form-control form-control-sm js-rupiah-input text-end" style="width:130px">
                                        <button type="submit" class="btn btn-sm btn-success text-nowrap">Bayar HPP</button>
                                    </form>
                                    <?php elseif ($sisa <= 0.01): ?>
                                        <span class="badge text-bg-success">Lunas</span>
                                    <?php endif; ?>
                                </td>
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
