<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../includes/invoice_service.php';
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
$cid           = (int) $rawBk['company_id'];
$canManage     = can('tour.manage');
$canFin        = can('tour.finance');
$user          = (string) ($_SESSION['username'] ?? 'admin');
$tourCrewRoles = ['Tour Guide', 'Tour Guide 1', 'Tour Guide 2', 'Tour Leader', 'Dokumentasi', 'Koordinator', 'Agen'];

$stComp = db()->prepare("SELECT id, CONCAT(code, ' - ', name) AS label FROM companies WHERE id = ? LIMIT 1");
$stComp->bind_param('i', $cid);
$stComp->execute();
$curCompany = $stComp->get_result()->fetch_assoc() ?: ['id' => $cid, 'label' => active_company_name()];
$stComp->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string) ($_POST['act'] ?? '');
    $tab = trim((string) ($_POST['active_tab'] ?? 'detail'));
    $allowedTabs = ['detail', 'crew', 'payment', 'manifest', 'note', 'audit'];
    if (!in_array($tab, $allowedTabs, true)) {
        $tab = 'detail';
    }
    try {
        if ($act === 'delete') {
            require_permission('tour.manage');
            $paidCommTxId = booking_paid_commission_tx_id('tour', $id, $cid);
            if ($paidCommTxId > 0) {
                throw new RuntimeException(
                    'Pemesanan ini memiliki komisi Tour Guide yang sudah dibayar lewat Pengeluaran #' . $paidCommTxId
                    . '. Hapus data Pengeluaran tersebut terlebih dahulu sebelum menghapus pemesanan.'
                );
            }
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
            $delPt = db()->prepare('DELETE FROM tour_booking_participants WHERE id = ? AND booking_id = ? AND company_id = ?');
            $delPt->bind_param('iii', $ptid, $id, $cid);
            $delPt->execute();
            $delPt->close();
            flash('success', 'Peserta dihapus dari manifest.');
            $tab = 'manifest';
        } elseif ($act === 'update_erp') {
            require_permission('tour.manage');
            $db  = db();
            $bCur = tour_booking_find($id, $cid);
            if (!$bCur) {
                throw new RuntimeException('Pemesanan wisata tidak ditemukan.');
            }
            $crewSyncPresent = !empty($_POST['crew_sync_present']);
            $paySyncPresent  = !empty($_POST['pay_sync_present']);
            $crewRows        = $crewSyncPresent ? booking_parse_crew_post($_POST) : [];
            foreach ($crewRows as &$cr) {
                if ($cr['type'] === 'Sopir') {
                    $cr['type'] = 'Tour Guide';
                }
            }
            unset($cr);
            $payRows = $paySyncPresent ? booking_parse_payments_post($_POST) : [];

            $db->begin_transaction();
            try {
                if (array_key_exists('note', $_POST)) {
                    $noteIn = trim((string) ($_POST['note'] ?? ''));
                    $upNote = $db->prepare('UPDATE tour_bookings SET note = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
                    $upNote->bind_param('ssii', $noteIn, $user, $id, $cid);
                    $upNote->execute();
                    $upNote->close();
                }

                $invIdCur = (int) ($bCur['invoice_id'] ?? 0);
                if ($invIdCur <= 0) {
                    $stI = $db->prepare("SELECT id FROM invoices WHERE booking_type = 'tour' AND booking_id = ? AND company_id = ? LIMIT 1");
                    $stI->bind_param('ii', $id, $cid);
                    $stI->execute();
                    $invIdCur = (int) ($stI->get_result()->fetch_column() ?: 0);
                    $stI->close();
                }

                if ($paySyncPresent) {
                    if ($invIdCur <= 0) {
                        $invIdCur = invoice_issue(
                            $cid,
                            'tour',
                            $id,
                            !empty($bCur['branch_id']) ? (int) $bCur['branch_id'] : null,
                            (string) $bCur['document_number'],
                            (float) $bCur['total_price'],
                            $user
                        );
                    }
                    if ($invIdCur > 0 && array_key_exists('invoice_note', $_POST)) {
                        $invNoteIn = trim((string) ($_POST['invoice_note'] ?? ''));
                        $invNoteDb = $invNoteIn === '' ? null : mb_substr($invNoteIn, 0, 2000);
                        $upIn = $db->prepare('UPDATE invoices SET note = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
                        $upIn->bind_param('ssii', $invNoteDb, $user, $invIdCur, $cid);
                        $upIn->execute();
                        $upIn->close();
                    }
                    if ($invIdCur > 0) {
                        booking_upload_payment_proofs($payRows, $cid, $invIdCur);
                        booking_payments_sync('tour', $id, $invIdCur, $cid, $payRows, $user);
                    }
                } elseif ($invIdCur > 0 && array_key_exists('invoice_note', $_POST)) {
                    $invNoteIn = trim((string) ($_POST['invoice_note'] ?? ''));
                    $invNoteDb = $invNoteIn === '' ? null : mb_substr($invNoteIn, 0, 2000);
                    $upIn = $db->prepare('UPDATE invoices SET note = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
                    $upIn->bind_param('ssii', $invNoteDb, $user, $invIdCur, $cid);
                    $upIn->execute();
                    $upIn->close();
                }

                if ($crewSyncPresent) {
                    booking_crew_sync('tour', $id, $cid, 0.0, $crewRows, null, $user);
                }

                $db->commit();
            } catch (Throwable $txEx) {
                $db->rollback();
                throw $txEx;
            }
            audit('booking.tour.update_erp', "Pemesanan wisata #{$id} ({$bCur['document_number']}) diperbarui");
            flash('success', 'Perubahan data Tour Guide, pembayaran & catatan berhasil disimpan.');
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
        }
    } catch (Throwable $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('pages/tour/bookings/detail.php?id=' . $id . '&tab=' . $tab . '#tab-' . $tab);
}

$b = tour_booking_find($id, $cid);
$db = db();
$status = (string) ($b['current_status'] ?? 'draft');
$invId = (int) ($b['invoice_id'] ?? 0);
if ($invId <= 0) {
    $stInvLk = $db->prepare("SELECT id FROM invoices WHERE booking_type = 'tour' AND booking_id = ? AND company_id = ? LIMIT 1");
    $stInvLk->bind_param('ii', $id, $cid);
    $stInvLk->execute();
    $invId = (int) ($stInvLk->get_result()->fetch_column() ?: 0);
    $stInvLk->close();
}
$inv       = $invId > 0 ? invoice_find($invId) : null;
$payments  = $invId > 0 ? invoice_payments($invId) : [];
$invTotal      = $inv ? max(0.0, (float) $inv['total']) : max(0.0, (float) $b['total_price']);
$paidTotal     = $inv ? max(0.0, (float) ($inv['paid_total'] ?? 0)) : max(0.0, (float) $b['total_payment']);
$rem           = max(0.0, round($invTotal - $paidTotal, 2));
$qrisRemaining = $rem;
$payStatusNow = $inv ? (string) ($inv['pay_status'] ?? 'unpaid') : 'unpaid';
$payBadgeHtml = invoice_pay_badge($payStatusNow);

$crewExt   = booking_crew_extract('tour', $id, $b);
$crew_rows = $crewExt['crew_rows'];
if (!$crew_rows) {
    $crew_rows = [['type' => 'Tour Guide', 'employee_id' => 0, 'amount' => 0]];
}
$crewEmpIds = array_values(array_unique(array_filter(array_map('intval', array_column($crew_rows, 'employee_id')))));
$employees  = opts_employees($cid, $crewEmpIds, 50);

$qrisChannels   = gateway_active_channels($cid);
$hasPendingQris = false;
if ($invId > 0) {
    $stQChk = $db->prepare("SELECT 1 FROM payment_gateway_orders WHERE invoice_id = ? AND status = 'PENDING' AND (expired_at IS NULL OR expired_at > NOW()) LIMIT 1");
    $stQChk->bind_param('i', $invId);
    $stQChk->execute();
    $hasPendingQris = (bool) $stQChk->get_result()->fetch_row();
    $stQChk->close();
}

$stH = $db->prepare("SELECT from_status, to_status, reason, changed_by, changed_at
    FROM booking_status_history WHERE booking_type = 'tour' AND booking_id = ? ORDER BY id DESC LIMIT 30");
$stH->bind_param('i', $id);
$stH->execute();
$hist = $stH->get_result()->fetch_all(MYSQLI_ASSOC);
$stH->close();

$rawTab    = (string) ($_GET['tab'] ?? 'detail');
$activeTab = in_array($rawTab, ['detail', 'crew', 'payment', 'manifest', 'note', 'audit'], true) ? $rawTab : 'detail';
$openQrisNow = !empty($_GET['open_qris']) && $canManage && $status !== 'cancelled' && $rem > 0 && !empty($qrisChannels);
if ($openQrisNow) {
    $activeTab = 'payment';
}

$active = 'tour_bookings';
$title  = 'Detail Wisata ' . $b['document_number'];
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-2 p-md-3 w-100 flex-grow-1">
    <!-- Top Action Toolbar -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge bg-primary text-white"><i class="bi bi-compass me-1"></i>Pemesanan Paket Wisata</span>
            <strong class="fs-6"><?= e($b['document_number']) ?></strong>
            <?= tour_mode_badge((string) $b['trip_mode']) ?>
            <span id="bookingStatusBadgeWrap"><?= status_badge($status) ?></span>
            <span id="qrisLiveSyncBadge" class="badge bg-info-subtle text-info-emphasis border d-none"><span class="vst-live-dot vst-live-dot--info me-1" role="status" aria-hidden="true"></span>QRIS Live</span>
            <span class="small text-muted d-none d-md-inline">Akses: <strong><?= e($curCompany['label']) ?></strong></span>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(APP_URL) ?>/pages/tour/bookings/index.php">
                <i class="bi bi-arrow-left me-1"></i>Kembali
            </a>
            <?php if ($canManage): ?>
                <button type="submit" form="tourDetailForm" class="btn btn-primary btn-sm px-3">
                    <i class="bi bi-check2-circle me-1"></i>Simpan Perubahan
                </button>
                <a class="btn btn-outline-primary btn-sm" href="<?= e(APP_URL) ?>/pages/tour/bookings/form.php?id=<?= (int) $id ?>">
                    <i class="bi bi-pencil-square me-1"></i>Edit Paket &amp; Item
                </a>
            <?php endif; ?>
            <a class="btn btn-danger btn-sm" target="_blank" href="<?= e(APP_URL) ?>/tiket.php?no=<?= urlencode((string) $b['document_number']) ?>&amp;format=pdf">
                <i class="bi bi-file-earmark-pdf me-1"></i>Voucher PDF
            </a>
            <a class="btn btn-outline-dark btn-sm" target="_blank" href="<?= e(APP_URL) ?>/tiket.php?no=<?= urlencode((string) $b['document_number']) ?>">
                <i class="bi bi-printer me-1"></i>Cetak Voucher
            </a>
        </div>
    </div>

    <!-- ERP Window Container -->
    <div class="erp-window-card">
        <ul class="nav nav-tabs erp-sub-tabs" id="tourDetailTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $activeTab === 'detail' ? ' active' : '' ?>" id="tab-detail-btn" data-bs-toggle="tab" data-bs-target="#tab-detail" type="button" role="tab">Detail</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $activeTab === 'crew' ? ' active' : '' ?>" id="tab-crew-btn" data-bs-toggle="tab" data-bs-target="#tab-crew" type="button" role="tab">Tour Guide</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $activeTab === 'payment' ? ' active' : '' ?>" id="tab-payment-btn" data-bs-toggle="tab" data-bs-target="#tab-payment" type="button" role="tab">Pembayaran Trip</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $activeTab === 'manifest' ? ' active' : '' ?>" id="tab-manifest-btn" data-bs-toggle="tab" data-bs-target="#tab-manifest" type="button" role="tab">
                    Manifest Peserta <span class="badge bg-secondary-subtle text-dark border ms-1"><?= count($b['participants']) ?></span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $activeTab === 'note' ? ' active' : '' ?>" id="tab-note-btn" data-bs-toggle="tab" data-bs-target="#tab-note" type="button" role="tab">Keterangan</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $activeTab === 'audit' ? ' active' : '' ?>" id="tab-audit-btn" data-bs-toggle="tab" data-bs-target="#tab-audit" type="button" role="tab">Audit Trail</button>
            </li>
        </ul>

        <div class="erp-content-body">
            <!-- Form Shell untuk Tab Tour Guide, Pembayaran Trip, Invoice Note & Keterangan (hindari nested form) -->
            <form method="post" id="tourDetailForm" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $id ?>">
                <input type="hidden" name="act" value="update_erp">
                <input type="hidden" name="active_tab" id="activeTabInput" value="<?= e($activeTab) ?>">
            </form>

            <div class="tab-content" id="tourDetailTabContent">
                <!-- ================= TAB 1: DETAIL ================= -->
                <div class="tab-pane fade<?= $activeTab === 'detail' ? ' show active' : '' ?>" id="tab-detail" role="tabpanel" aria-labelledby="tab-detail-btn">
                    <div class="row g-3">
                        <div class="col-12 col-lg-7">
                            <div class="card shadow-sm border-0 mb-3"><div class="card-body small">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div>
                                        <h5 class="fw-bold mb-1"><?= e((string) $b['package_name']) ?></h5>
                                        <?= tour_mode_badge((string) $b['trip_mode']) ?> <?= status_badge($status) ?>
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
                                    <div class="col-6"><span class="text-muted d-block">Honor / Biaya Tour Guide</span><strong class="text-danger"><?= e(rupiah((float) ($b['total_operational_cost'] ?? 0))) ?></strong></div>
                                    <div class="col-6"><span class="text-muted d-block">Kode Paket / Batch</span><strong><?= e((string) ($b['package_code'] ?? '-')) ?></strong><?= !empty($b['schedule_code']) ? ' · Batch ' . e((string) $b['schedule_code']) : '' ?></div>
                                    <div class="col-6"><span class="text-muted d-block">Status Pembayaran</span><?= $payBadgeHtml ?> <span class="ms-1"><?= e(rupiah($paidTotal)) ?> / <?= e(rupiah($invTotal)) ?></span></div>
                                </div>
                            </div></div>

                            <div class="card shadow-sm border-0"><div class="card-header bg-transparent fw-bold">Komponen Biaya (Snapshot Deal)</div>
                            <div class="card-body p-0"><div class="table-responsive">
                                <table class="table table-sm align-middle mb-0 small">
                                    <thead class="table-light"><tr><th>Fasilitas</th><th class="text-center">Qty</th><th class="text-end">HPP</th><th class="text-end">Jual Rincian</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($b['items'] as $it): ?>
                                        <tr>
                                            <td><?= e((string) $it['name']) ?></td>
                                            <td class="text-center"><?= (int) $it['qty'] ?></td>
                                            <td class="text-end text-danger"><?= e(rupiah((float) $it['subtotal_cost'])) ?></td>
                                            <td class="text-end"><?= e(rupiah((float) $it['subtotal_sell'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                    <tfoot class="table-light fw-bold">
                                        <tr><td colspan="2">Total Deal (HPP <?= e(rupiah((float) $b['total_cost_hpp'])) ?> · Profit <?= e(rupiah((float) $b['estimated_profit'])) ?>)</td><td class="text-end text-danger"><?= e(rupiah((float) $b['total_cost_hpp'])) ?></td><td class="text-end text-primary"><?= e(rupiah((float) $b['total_price'])) ?></td></tr>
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
                                                <option value="<?= e($sk) ?>" <?= $status === $sk ? 'selected' : '' ?>><?= e($sl) ?></option>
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

                <!-- ================= TAB 2: TOUR GUIDE (KARYAWAN) ================= -->
                <?php
                $origCanManage      = $canManage;
                $formId             = 'tourDetailForm';
                $companyId          = $cid;
                $canManage          = $origCanManage;
                $showBbm            = false;
                $showAutoRegulation = false;
                $crewPanelTitle     = 'Karyawan (Tour Guide)';
                $crewRolesList      = $tourCrewRoles;
                $defaultCrewRole    = 'Tour Guide';
                $bbm                = 0.0;
                $assignments        = [];
                $dispatchUrl        = '';
                require __DIR__ . '/../../../includes/booking_crew_tab.php';
                $canManage = $origCanManage;
                ?>

                <!-- ================= TAB 3: PEMBAYARAN TRIP ================= -->
                <?php
                $formId        = 'tourDetailForm';
                $companyId     = $cid;
                $canManage     = $origCanManage && $status !== 'cancelled';
                $totalPrice    = (float) $b['total_price'];
                $isDetailMode  = true;
                $invoice       = $inv;
                $invoiceTotal  = $invTotal;
                $paidTotal     = $paidTotal;
                $bookingStatus = $status;
                $tabTitle      = 'Pembayaran Trip';
                require __DIR__ . '/../../../includes/booking_payment_tab.php';
                $canManage = $origCanManage;
                ?>

                <!-- ================= TAB 4: MANIFEST PESERTA ================= -->
                <div class="tab-pane fade<?= $activeTab === 'manifest' ? ' show active' : '' ?>" id="tab-manifest" role="tabpanel" aria-labelledby="tab-manifest-btn">
                    <div class="rnt-panel mb-0">
                        <div class="rnt-panel-header"><span>Manifest Peserta Wisata (<?= count($b['participants']) ?> orang)</span></div>
                        <div class="rnt-panel-body">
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

                <!-- ================= TAB 5: KETERANGAN ================= -->
                <div class="tab-pane fade<?= $activeTab === 'note' ? ' show active' : '' ?>" id="tab-note" role="tabpanel" aria-labelledby="tab-note-btn">
                    <div class="rnt-panel mb-0">
                        <div class="rnt-panel-header"><span>Keterangan / Catatan Tambahan</span></div>
                        <div class="rnt-panel-body">
                            <div class="rnt-row align-items-start">
                                <label class="rnt-label pt-1">Catatan</label>
                                <div class="rnt-field">
                                    <textarea class="form-control form-control-sm" name="note" id="noteInput" form="tourDetailForm" rows="6" maxlength="2000" <?= $canManage ? '' : 'readonly' ?>><?= e($b['note'] ?? '') ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ================= TAB 6: AUDIT TRAIL ================= -->
                <div class="tab-pane fade<?= $activeTab === 'audit' ? ' show active' : '' ?>" id="tab-audit" role="tabpanel" aria-labelledby="tab-audit-btn">
                    <div class="rnt-panel">
                        <div class="rnt-panel-header"><span>Audit Trail Dokumen</span></div>
                        <div class="rnt-panel-body">
                            <div class="rnt-row">
                                <label class="rnt-label">Dibuat Oleh</label>
                                <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= e($b['created_user'] ?? '-') ?>" readonly></div>
                            </div>
                            <div class="rnt-row">
                                <label class="rnt-label">Dibuat Tanggal</label>
                                <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= !empty($b['created_date']) ? e(date('d-M-Y H:i', strtotime((string) $b['created_date']))) : '-' ?>" readonly></div>
                            </div>
                            <div class="rnt-row">
                                <label class="rnt-label">Diubah Oleh</label>
                                <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= e($b['modified_user'] ?? '-') ?>" readonly></div>
                            </div>
                            <div class="rnt-row">
                                <label class="rnt-label">Diubah Tanggal</label>
                                <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= !empty($b['modified_date']) ? e(date('d-M-Y H:i', strtotime((string) $b['modified_date']))) : '-' ?>" readonly></div>
                            </div>
                        </div>
                    </div>
                    <div class="rnt-panel mb-0">
                        <div class="rnt-panel-header"><span>Riwayat Perubahan Status</span></div>
                        <div class="table-responsive">
                            <table class="erp-grid-table">
                                <thead>
                                    <tr>
                                        <th style="width:160px;">Waktu</th>
                                        <th style="width:130px;">Dari</th>
                                        <th style="width:130px;">Menjadi</th>
                                        <th>Alasan / Catatan</th>
                                        <th style="width:140px;">Oleh</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($hist): foreach ($hist as $h): ?>
                                        <tr>
                                            <td><?= !empty($h['changed_at']) ? e(date('d-M-Y H:i', strtotime((string) $h['changed_at']))) : '-' ?></td>
                                            <td><?= !empty($h['from_status']) ? status_badge((string) $h['from_status']) : '<span class="text-muted">-</span>' ?></td>
                                            <td><?= status_badge((string) ($h['to_status'] ?? 'draft')) ?></td>
                                            <td><?= e($h['reason'] ?? '-') ?></td>
                                            <td><?= e($h['changed_by'] ?? '-') ?></td>
                                        </tr>
                                    <?php endforeach; else: ?>
                                        <tr><td colspan="5" class="text-center text-muted py-3">Belum ada riwayat status.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../../includes/qris_modal.php'; ?>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
<script src="<?= e(APP_URL) ?>/assets/js/booking_erp.js?v=<?= @filemtime(__DIR__ . '/../../../assets/js/booking_erp.js') ?: time() ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const appUrl    = <?= json_encode(APP_URL) ?>;
    const bookingCid = <?= (int) $cid ?>;
    const csrfToken = <?= json_encode(csrf_token()) ?>;
    const canEdit   = <?= json_encode($canManage) ?>;
    const billTotal = <?= (int) round((float) $b['total_price']) ?>;

    let qrisCtrl = null;
    BookingErp.initTabs({
        tabNavId: 'tourDetailTabs',
        activeTabInputId: 'activeTabInput',
        defaultTab: <?= json_encode($activeTab) ?>,
        onTabShown: function () {
            if (qrisCtrl) qrisCtrl.refreshBgPoller();
        }
    });

    BookingErp.initCrewTab({
        formId: 'tourDetailForm',
        appUrl: appUrl,
        companyId: bookingCid,
        canManage: canEdit,
        showBbm: false,
        crewRoles: <?= json_encode($tourCrewRoles, JSON_UNESCAPED_UNICODE) ?>,
        defaultRole: 'Tour Guide'
    });

    const payCtrl = BookingErp.initPaymentTab({
        formId: 'tourDetailForm',
        canManage: canEdit && <?= json_encode($status !== 'cancelled') ?>,
        isDetailMode: true,
        invoiceTotal: <?= (float) $invTotal ?>,
        origBookingPrice: <?= (float) $b['total_price'] ?>,
        taxPercent: <?= (float) ($inv['tax_percent'] ?? 0) ?>,
        remainingDisplayEl: document.getElementById('qrisRemainingDisplay'),
        todayIso: <?= json_encode(date('Y-m-d')) ?>,
        getBillTotal: function () {
            return billTotal;
        }
    });

    qrisCtrl = BookingErp.initQrisController({
        bookingId: <?= (int) $id ?>,
        bookingType: 'tour',
        appUrl: appUrl,
        csrfToken: csrfToken,
        canManage: canEdit,
        invoiceTotal: <?= (float) $invTotal ?>,
        paidTotal: <?= (float) $paidTotal ?>,
        bookingStatus: <?= json_encode($status) ?>,
        hasPending: <?= json_encode($hasPendingQris) ?>,
        todayIso: <?= json_encode(date('Y-m-d')) ?>,
        paymentCtrl: payCtrl,
        getLivePrice: function () {
            return <?= (float) $invTotal ?>;
        },
        onStatusBadge: function (badgeHtml) {
            const wrap = document.getElementById('bookingStatusBadgeWrap');
            if (wrap) wrap.innerHTML = badgeHtml;
        }
    });

    BookingErp.initFormTabValidation({
        formId: 'tourDetailForm',
        paymentCtrl: payCtrl,
        getBillTotal: function () {
            return <?= (int) round($invTotal) ?>;
        }
    });

    <?php if ($openQrisNow): ?>
    setTimeout(function () {
        const btnQ = document.getElementById('btnPayQrisAuto');
        if (btnQ && !btnQ.disabled) btnQ.click();
    }, 250);
    <?php endif; ?>
});
</script>
