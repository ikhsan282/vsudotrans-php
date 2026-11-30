<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.manage');
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../includes/invoice_service.php';
require_once __DIR__ . '/../../../includes/payment_gateway.php';
require_once __DIR__ . '/../../../includes/azure_blob.php';

tour_ensure_schema();
$editId   = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$existing = null;
if ($editId > 0) {
    $rawBk = booking_find('tour', $editId);
    if (!$rawBk) {
        flash('error', 'Pemesanan wisata tidak ditemukan.');
        redirect('pages/tour/bookings/index.php');
    }
    assert_company_access((int) $rawBk['company_id']);
    $cid = (int) $rawBk['company_id'];
    $existing = tour_booking_find($editId, $cid);
    if (!$existing) {
        flash('error', 'Pemesanan wisata tidak ditemukan.');
        redirect('pages/tour/bookings/index.php');
    }
} else {
    $cid = active_company_id();
    if ($cid === null) {
        flash('error', 'Pilih perusahaan aktif terlebih dahulu sebelum membuat pemesanan wisata.');
        redirect('pages/tour/bookings/index.php');
    }
}
$isEdit = $existing !== null;

$stComp = db()->prepare("SELECT id, CONCAT(code, ' - ', name) AS label FROM companies WHERE id = ? LIMIT 1");
$stComp->bind_param('i', $cid);
$stComp->execute();
$curCompany = $stComp->get_result()->fetch_assoc() ?: ['id' => $cid, 'label' => active_company_name()];
$stComp->close();

$packages   = tour_package_options($cid);
if ($isEdit && !in_array((int) $existing['package_id'], array_map('intval', array_column($packages, 'id')), true)) {
    $stExtraPkg = db()->prepare('SELECT id, code, name, trip_mode, transport_mode, destination, meeting_point, duration_days, duration_nights, open_trip_price, min_pax, max_pax FROM tour_packages WHERE id = ? AND company_id = ? LIMIT 1');
    $stExtraPkg->bind_param('ii', $existing['package_id'], $cid);
    $stExtraPkg->execute();
    if ($ep = $stExtraPkg->get_result()->fetch_assoc()) {
        array_unshift($packages, $ep);
    }
    $stExtraPkg->close();
}

$branches   = tour_branch_options($cid);
$passengers = db()->query("SELECT id, code, name, phone_number FROM passengers WHERE company_id = {$cid} ORDER BY id DESC LIMIT 200")->fetch_all(MYSQLI_ASSOC);
if ($isEdit && (int) $existing['passenger_id'] > 0 && !in_array((int) $existing['passenger_id'], array_map('intval', array_column($passengers, 'id')), true)) {
    $stExPx = db()->prepare('SELECT id, code, name, phone_number FROM passengers WHERE id = ? AND company_id = ? LIMIT 1');
    $stExPx->bind_param('ii', $existing['passenger_id'], $cid);
    $stExPx->execute();
    if ($exPx = $stExPx->get_result()->fetch_assoc()) {
        array_unshift($passengers, $exPx);
    }
    $stExPx->close();
}

$exSchedSql = ($isEdit && !empty($existing['schedule_id'])) ? (' OR ts.id = ' . (int) $existing['schedule_id']) : '';
$exBookSql  = $isEdit ? (' AND tb.id <> ' . (int) $editId) : '';
$schedSql = "SELECT ts.id, ts.package_id, ts.code, ts.start_date, ts.end_date, ts.quota_max,
        COALESCE((SELECT SUM(tb.pax_count) FROM tour_bookings tb WHERE tb.schedule_id = ts.id{$exBookSql}
                   AND COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type='tour' AND h.booking_id=tb.id ORDER BY h.id DESC LIMIT 1),'draft') <> 'cancelled'), 0) AS booked_pax
    FROM tour_schedules ts
    WHERE ts.company_id = {$cid} AND (ts.status IN ('open','confirmed'){$exSchedSql})
    ORDER BY ts.start_date ASC";
$schedules = db()->query($schedSql)->fetch_all(MYSQLI_ASSOC);

$prePkg   = $isEdit ? (int) $existing['package_id'] : (int) ($_GET['package_id'] ?? ($packages[0]['id'] ?? 0));
$preSched = $isEdit ? (int) ($existing['schedule_id'] ?? 0) : (int) ($_GET['schedule_id'] ?? 0);

$tourCrewRoles = ['Tour Guide', 'Tour Guide 1', 'Tour Guide 2', 'Tour Leader', 'Dokumentasi', 'Koordinator', 'Agen'];

$invId = $isEdit ? (int) ($existing['invoice_id'] ?? 0) : 0;
if ($isEdit && $invId <= 0) {
    $stInvLookup = db()->prepare("SELECT id FROM invoices WHERE booking_type = 'tour' AND booking_id = ? AND company_id = ? LIMIT 1");
    $stInvLookup->bind_param('ii', $editId, $cid);
    $stInvLookup->execute();
    $invId = (int) ($stInvLookup->get_result()->fetch_column() ?: 0);
    $stInvLookup->close();
}
$inv = ($isEdit && $invId > 0) ? invoice_find($invId) : null;

$in_crew = [['type' => 'Tour Guide', 'employee_id' => 0, 'amount' => 0]];
$in_payments = [
    ['id' => 0, 'pay_type' => 'Down Payment (DP)', 'pay_method' => 'Transfer', 'pay_date' => date('Y-m-d'), 'amount' => 0, 'proof_blob_path' => '', 'is_auto_qris' => false],
];
if ($isEdit) {
    $crewExt = booking_crew_extract('tour', $editId, $existing);
    if (!empty($crewExt['crew_rows'])) {
        $in_crew = $crewExt['crew_rows'];
    }
    $in_payments = $invId > 0 ? invoice_payments($invId) : [];
}

$reqTab    = (string) ($_POST['active_tab'] ?? $_GET['tab'] ?? 'detail');
$activeTab = in_array($reqTab, ['detail', 'crew', 'payment', 'note', 'audit'], true) ? $reqTab : 'detail';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $user = (string) ($_SESSION['username'] ?? 'admin');

    $crewSyncPresent = !empty($_POST['crew_sync_present']);
    $paySyncPresent  = !empty($_POST['pay_sync_present']);
    $parsedCrew      = $crewSyncPresent ? booking_parse_crew_post($_POST) : [];
    foreach ($parsedCrew as &$pc) {
        if ($pc['type'] === 'Sopir') {
            $pc['type'] = 'Tour Guide';
        }
    }
    unset($pc);
    if ($parsedCrew) {
        $in_crew = $parsedCrew;
    }

    $payParseErr    = '';
    $parsedPayments = [];
    if ($paySyncPresent) {
        try {
            $parsedPayments = booking_parse_payments_post($_POST);
        } catch (InvalidArgumentException $ex) {
            $payParseErr = $ex->getMessage();
        }
        if ($parsedPayments) {
            $in_payments = $parsedPayments;
        }
    }

    try {
        if ($payParseErr !== '') {
            throw new InvalidArgumentException($payParseErr);
        }

        $paxId = (int) ($_POST['passenger_id'] ?? 0);
        if ($paxId <= 0 && trim((string) ($_POST['new_pax_name'] ?? '')) !== '') {
            $newNm = trim((string) $_POST['new_pax_name']);
            $newPh = normalize_phone_62((string) ($_POST['new_pax_phone'] ?? '')) ?: trim((string) ($_POST['new_pax_phone'] ?? ''));
            $pCode = 'PAX-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            $insPx = db()->prepare('INSERT INTO passengers (company_id, code, name, phone_number) VALUES (?, ?, ?, ?)');
            $insPx->bind_param('isss', $cid, $pCode, $newNm, $newPh);
            $insPx->execute();
            $paxId = (int) db()->insert_id;
            $insPx->close();
        }

        $pNames   = (array) ($_POST['pt_name'] ?? []);
        $pGenders = (array) ($_POST['pt_gender'] ?? []);
        $pAges    = (array) ($_POST['pt_age'] ?? []);
        $pPhs     = (array) ($_POST['pt_phone'] ?? []);
        $pIds     = (array) ($_POST['pt_idnum'] ?? []);
        $parts    = [];
        foreach ($pNames as $i => $nm) {
            $nm = trim((string) $nm);
            if ($nm === '') continue;
            $rawAge = trim((string) ($pAges[$i] ?? ''));
            $rawGnd = strtoupper(trim((string) ($pGenders[$i] ?? '')));
            $parts[] = [
                'passenger_id' => $i === 0 ? $paxId : null,
                'name'         => $nm,
                'age'          => $rawAge !== '' && is_numeric($rawAge) ? max(0, min(120, (int) $rawAge)) : null,
                'gender'       => in_array($rawGnd, ['L', 'P'], true) ? $rawGnd : null,
                'phone'        => trim((string) ($pPhs[$i] ?? '')),
                'id_number'    => trim((string) ($pIds[$i] ?? '')),
                'is_leader'    => $i === 0 ? 1 : 0,
            ];
        }

        $ovTotal = trim((string) ($_POST['total_price_override'] ?? '')) !== ''
            ? parse_rupiah_input($_POST['total_price_override'])
            : null;

        $bookingData = [
            'company_id'           => $cid,
            'branch_id'            => !empty($_POST['branch_id']) ? (int) $_POST['branch_id'] : null,
            'package_id'           => (int) ($_POST['package_id'] ?? 0),
            'schedule_id'          => !empty($_POST['schedule_id']) ? (int) $_POST['schedule_id'] : null,
            'passenger_id'         => $paxId,
            'date'                 => trim((string) ($_POST['date'] ?? date('Y-m-d'))),
            'end_date'             => trim((string) ($_POST['end_date'] ?? '')),
            'time'                 => trim((string) ($_POST['time'] ?? '07:00')),
            'pax_count'            => max(1, (int) ($_POST['pax_count'] ?? 1)),
            'meeting_point'        => trim((string) ($_POST['meeting_point'] ?? '')),
            'pickup_address'       => '',
            'vehicle_id'           => null,
            'driver_id'            => null,
            'guide_name'           => trim((string) ($_POST['guide_name'] ?? '')),
            'guide_phone'          => trim((string) ($_POST['guide_phone'] ?? '')),
            'discount_amount'      => parse_rupiah_input($_POST['discount_amount'] ?? 0),
            'total_price_override' => $ovTotal,
            'note'                 => trim((string) ($_POST['note'] ?? '')),
        ];
        $itemSelData = [
            'included_item_ids' => isset($_POST['inc_item']) ? array_map('intval', (array) $_POST['inc_item']) : null,
            'custom_qty'        => (array) ($_POST['item_qty'] ?? []),
        ];

        $goQris = !empty($_POST['redirect_qris']);

        if ($isEdit) {
            $res = tour_booking_update($editId, $cid, $bookingData, $itemSelData, $parts, $user);
            $targetInvId = $invId;
            if ($targetInvId <= 0) {
                $targetInvId = invoice_issue(
                    $cid,
                    'tour',
                    $editId,
                    $bookingData['branch_id'],
                    (string) $res['document_number'],
                    (float) $res['total_price'],
                    $user
                );
            }
            if ($targetInvId > 0 && array_key_exists('invoice_note', $_POST)) {
                $invNoteIn = trim((string) ($_POST['invoice_note'] ?? ''));
                $invNoteDb = $invNoteIn === '' ? null : mb_substr($invNoteIn, 0, 2000);
                $stUpIn = db()->prepare('UPDATE invoices SET note = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
                $stUpIn->bind_param('ssii', $invNoteDb, $user, $targetInvId, $cid);
                $stUpIn->execute();
                $stUpIn->close();
            }
            if ($crewSyncPresent) {
                booking_crew_sync('tour', $editId, $cid, 0.0, $parsedCrew, null, $user);
            }
            if ($paySyncPresent && $targetInvId > 0) {
                booking_upload_payment_proofs($parsedPayments, $cid, $targetInvId);
                booking_payments_sync('tour', $editId, $targetInvId, $cid, $parsedPayments, $user);
            }
            audit('booking.tour.update', "Pemesanan wisata #{$editId} ({$res['document_number']}) diperbarui");
            flash('success', "Perubahan pemesanan wisata {$res['document_number']} berhasil disimpan.");
            redirect('pages/tour/bookings/detail.php?id=' . $editId . ($goQris ? '&open_qris=1#tab-payment' : ''));
        }

        // Validasi total pembayaran manual sebelum membuat booking baru agar tidak tercipta booking orphan bila overpay
        if ($paySyncPresent && $parsedPayments) {
            if ($ovTotal !== null && $ovTotal > 0) {
                $expectedTot = round($ovTotal, 2);
            } else {
                $loadedChk = tour_package_load($bookingData['package_id'], $cid);
                if (!$loadedChk) {
                    throw new RuntimeException('Paket wisata tidak ditemukan.');
                }
                $schedOv = null;
                if (!empty($bookingData['schedule_id'])) {
                    $stSO = db()->prepare('SELECT price_per_pax_override FROM tour_schedules WHERE id = ? AND company_id = ? LIMIT 1');
                    $stSO->bind_param('ii', $bookingData['schedule_id'], $cid);
                    $stSO->execute();
                    $soRow = $stSO->get_result()->fetch_assoc();
                    $stSO->close();
                    if ($soRow && $soRow['price_per_pax_override'] !== null && (float) $soRow['price_per_pax_override'] > 0) {
                        $schedOv = (float) $soRow['price_per_pax_override'];
                    }
                }
                $qChk = tour_calculate_quote($loadedChk['package'], $loadedChk['items'], $loadedChk['tiers'], $bookingData['pax_count'], [
                    'included_item_ids'       => $itemSelData['included_item_ids'],
                    'custom_qty'              => $itemSelData['custom_qty'],
                    'discount'                => $bookingData['discount_amount'],
                    'schedule_price_override' => $schedOv,
                ]);
                $expectedTot = (float) ($qChk['total_price'] ?? 0);
            }
            $manualPaySum = array_sum(array_map(static fn($r) => (float) ($r['amount'] ?? 0), $parsedPayments));
            if ($manualPaySum > $expectedTot + 0.001) {
                throw new InvalidArgumentException('Total pembayaran (' . rupiah($manualPaySum) . ') tidak boleh melebihi total tagihan (' . rupiah($expectedTot) . ').');
            }
        }

        $res = tour_booking_create($bookingData, $itemSelData, $parts, null, $user);
        $newBookingId = (int) ($res['id'] ?? 0);
        $newInvId     = (int) ($res['invoice_id'] ?? 0);
        if ($newBookingId > 0 && $crewSyncPresent) {
            booking_crew_sync('tour', $newBookingId, $cid, 0.0, $parsedCrew, null, $user);
        }
        if ($newBookingId > 0 && $newInvId > 0 && $paySyncPresent && !empty($parsedPayments)) {
            booking_upload_payment_proofs($parsedPayments, $cid, $newInvId);
            booking_payments_sync('tour', $newBookingId, $newInvId, $cid, $parsedPayments, $user);
        }
        audit('booking.tour.create', "Pemesanan wisata #{$res['id']} ({$res['document_number']})");
        flash('success', "Pemesanan wisata {$res['document_number']} berhasil dibuat (1 Invoice grup diterbitkan).");
        redirect('pages/tour/bookings/detail.php?id=' . $res['id'] . ($goQris ? '&open_qris=1#tab-payment' : ''));
    } catch (Throwable $ex) {
        flash('error', $ex->getMessage());
    }
}

$formVal = [
    'pax_count'     => $isEdit ? max(1, (int) $existing['pax_count']) : 4,
    'date'          => $isEdit ? (string) $existing['date'] : date('Y-m-d', strtotime('+3 days')),
    'end_date'      => $isEdit ? (string) $existing['end_date'] : date('Y-m-d', strtotime('+4 days')),
    'time'          => $isEdit ? substr((string) ($existing['time'] ?: '07:00'), 0, 5) : '06:30',
    'passenger_id'  => $isEdit ? (int) $existing['passenger_id'] : 0,
    'meeting_point' => $isEdit ? (string) ($existing['meeting_point'] ?? '') : '',
    'branch_id'     => $isEdit ? (int) ($existing['branch_id'] ?? 0) : 0,
    'guide_name'    => $isEdit ? (string) ($existing['guide_name'] ?? '') : '',
    'guide_phone'   => $isEdit ? (string) ($existing['guide_phone'] ?? '') : '',
    'discount'      => $isEdit ? (float) ($existing['discount_amount'] ?? 0) : 0.0,
    'override_tot'  => ($isEdit && ($existing['pricing_source'] ?? '') === 'manual_override') ? (float) $existing['total_price'] : null,
    'note'          => $isEdit ? (string) ($existing['note'] ?? '') : '',
    'paid_so_far'   => $isEdit ? (float) ($existing['total_payment'] ?? 0) : 0.0,
    'total_price'   => $isEdit ? (float) ($existing['total_price'] ?? 0) : 0.0,
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formVal['pax_count']     = max(1, (int) ($_POST['pax_count'] ?? $formVal['pax_count']));
    $formVal['date']          = trim((string) ($_POST['date'] ?? $formVal['date']));
    $formVal['end_date']      = trim((string) ($_POST['end_date'] ?? $formVal['end_date']));
    $formVal['time']          = substr(trim((string) ($_POST['time'] ?? $formVal['time'])), 0, 5);
    $formVal['passenger_id']  = (int) ($_POST['passenger_id'] ?? $formVal['passenger_id']);
    $formVal['meeting_point'] = trim((string) ($_POST['meeting_point'] ?? $formVal['meeting_point']));
    $formVal['branch_id']     = (int) ($_POST['branch_id'] ?? $formVal['branch_id']);
    $formVal['guide_name']    = trim((string) ($_POST['guide_name'] ?? $formVal['guide_name']));
    $formVal['guide_phone']   = trim((string) ($_POST['guide_phone'] ?? $formVal['guide_phone']));
    $formVal['discount']      = parse_rupiah_input($_POST['discount_amount'] ?? $formVal['discount']);
    $rawOvPost                = trim((string) ($_POST['total_price_override'] ?? ''));
    $formVal['override_tot']  = $rawOvPost !== '' ? parse_rupiah_input($rawOvPost) : null;
    $formVal['note']          = trim((string) ($_POST['note'] ?? $formVal['note']));
    if (isset($_POST['package_id'])) {
        $prePkg = (int) $_POST['package_id'];
    }
    if (isset($_POST['schedule_id'])) {
        $preSched = (int) $_POST['schedule_id'];
    }
}

$formParticipants = ($isEdit && !empty($existing['participants']))
    ? $existing['participants']
    : [['name' => '', 'gender' => '', 'age' => '', 'phone' => '', 'id_number' => '']];
$initItemSelection = null;
if ($isEdit && abs((float) ($existing['addon_total'] ?? 0)) > 0.01) {
    $pkgLoadedForEdit = tour_package_load((int) $existing['package_id'], $cid);
    $pkgItemsList = $pkgLoadedForEdit['items'] ?? [];
    $pkgIdSet = [];
    $pkgByName = [];
    foreach ($pkgItemsList as $pki) {
        $pkgIdSet[(int) $pki['id']] = true;
        $pkgByName[mb_strtolower(trim((string) $pki['name']), 'UTF-8')] = (int) $pki['id'];
    }
    $initInc = [];
    $initQty = [];
    foreach ($existing['items'] as $eit) {
        if (empty($eit['is_included'])) continue;
        $pidItem = (int) ($eit['package_item_id'] ?? 0);
        if ($pidItem <= 0 || !isset($pkgIdSet[$pidItem])) {
            $nmKey = mb_strtolower(trim((string) ($eit['name'] ?? '')), 'UTF-8');
            $pidItem = (int) ($pkgByName[$nmKey] ?? 0);
        }
        if ($pidItem > 0) {
            $initInc[] = $pidItem;
            $initQty[$pidItem] = (int) $eit['qty'];
        }
    }
    $initInc = array_values(array_unique($initInc));
    if ($initInc) {
        $initItemSelection = ['included_item_ids' => $initInc, 'custom_qty' => $initQty];
    }
}

$crewEmpIds   = array_values(array_filter(array_map('intval', array_column($in_crew, 'employee_id'))));
$employees    = opts_employees($cid, $crewEmpIds, 50);
$qrisChannels = gateway_active_channels($cid);

$bookingStatus  = $isEdit ? (string) ($existing['current_status'] ?? 'draft') : 'draft';
$invTotal       = $inv ? max(0.0, (float) $inv['total']) : $formVal['total_price'];
$paidTotal      = $inv ? max(0.0, (float) ($inv['paid_total'] ?? 0)) : $formVal['paid_so_far'];
$qrisRemaining  = max(0.0, round($invTotal - $paidTotal, 2));
$payStatusNow   = $inv ? (string) ($inv['pay_status'] ?? 'unpaid') : 'unpaid';
$payBadgeHtml   = invoice_pay_badge($payStatusNow);
$hasPendingQris = false;
$hist           = [];
if ($isEdit) {
    if ($invId > 0) {
        $stQChk = db()->prepare("SELECT 1 FROM payment_gateway_orders WHERE invoice_id = ? AND status = 'PENDING' AND (expired_at IS NULL OR expired_at > NOW()) LIMIT 1");
        $stQChk->bind_param('i', $invId);
        $stQChk->execute();
        $hasPendingQris = (bool) $stQChk->get_result()->fetch_row();
        $stQChk->close();
    }
    $stH = db()->prepare("SELECT from_status, to_status, reason, changed_by, changed_at FROM booking_status_history WHERE booking_type = 'tour' AND booking_id = ? ORDER BY id DESC LIMIT 30");
    $stH->bind_param('i', $editId);
    $stH->execute();
    $hist = $stH->get_result()->fetch_all(MYSQLI_ASSOC);
    $stH->close();
}

$active = 'tour_bookings';
$title  = $isEdit ? ('Edit Pemesanan Wisata ' . $existing['document_number']) : 'Buat Pemesanan Paket Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-2 p-md-3 w-100 flex-grow-1">
    <!-- Top Action Toolbar -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge bg-primary text-white"><i class="bi bi-compass me-1"></i>Pemesanan Paket Wisata</span>
            <?php if ($isEdit): ?>
                <strong class="fs-6"><?= e($existing['document_number']) ?></strong>
                <span id="bookingStatusBadgeWrap"><?= status_badge($bookingStatus) ?></span>
            <?php else: ?>
                <span class="badge bg-secondary-subtle text-secondary border">Draft Baru</span>
            <?php endif; ?>
            <span class="small text-muted d-none d-md-inline">Akses: <strong><?= e($curCompany['label']) ?></strong></span>
        </div>
        <div class="d-flex flex-wrap gap-2 ms-auto">
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(APP_URL) ?>/<?= $isEdit ? ('pages/tour/bookings/detail.php?id=' . $editId) : 'pages/tour/bookings/index.php' ?>">
                <i class="bi bi-arrow-left me-1"></i><?= $isEdit ? 'Kembali' : 'Batal' ?>
            </a>
            <?php if ($packages): ?>
                <button type="submit" form="tourBookForm" class="btn btn-primary btn-sm px-3">
                    <i class="bi bi-check2-circle me-1"></i><?= $isEdit ? 'Simpan Perubahan' : 'Simpan Pemesanan' ?>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$packages): ?>
        <div class="alert alert-warning" data-no-autodismiss>Belum ada paket wisata aktif. Silakan tambah di <a href="<?= e(APP_URL) ?>/pages/tour/packages/index.php">Katalog Paket Wisata</a> terlebih dahulu.</div>
    <?php else: ?>
    <!-- ERP Window Container -->
    <div class="erp-window-card">
        <ul class="nav nav-tabs erp-sub-tabs" id="tourFormTabs" role="tablist">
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
                <button class="nav-link<?= $activeTab === 'note' ? ' active' : '' ?>" id="tab-note-btn" data-bs-toggle="tab" data-bs-target="#tab-note" type="button" role="tab">Keterangan</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $activeTab === 'audit' ? ' active' : '' ?>" id="tab-audit-btn" data-bs-toggle="tab" data-bs-target="#tab-audit" type="button" role="tab">Audit Trail</button>
            </li>
        </ul>

        <div class="erp-content-body">
            <form method="post" id="tourBookForm" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= (int) $editId ?>"><?php endif; ?>
                <input type="hidden" name="active_tab" id="activeTabInput" value="<?= e($activeTab) ?>">
                <input type="hidden" name="guide_name" id="tbGuideName" value="<?= e($formVal['guide_name']) ?>">
                <input type="hidden" name="guide_phone" id="tbGuidePhone" value="<?= e($formVal['guide_phone']) ?>">

                <div class="tab-content" id="tourFormTabContent">
                    <!-- ================= TAB 1: DETAIL ================= -->
                    <div class="tab-pane fade<?= $activeTab === 'detail' ? ' show active' : '' ?>" id="tab-detail" role="tabpanel" aria-labelledby="tab-detail-btn">
                        <div class="row g-3">
                            <div class="col-12 col-xl-8">
                                <div class="card shadow-sm border-0 mb-3">
                                    <div class="card-header bg-transparent fw-bold">1. Pilih Paket, Jadwal &amp; Peserta</div>
                                    <div class="card-body row g-3">
                                        <div class="col-12 col-md-6">
                                            <label class="form-label small fw-semibold">Paket Wisata *</label>
                                            <select name="package_id" id="tbPkgSel" class="form-select form-select-sm" required>
                                                <?php foreach ($packages as $pk): ?>
                                                    <option value="<?= (int) $pk['id'] ?>" <?= $prePkg === (int) $pk['id'] ? 'selected' : '' ?>>
                                                        <?= e('[' . ($pk['trip_mode'] === 'open_trip' ? 'Open Trip' : 'Private') . '] ' . $pk['name']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-12 col-md-6 d-none" id="tbSchedWrap">
                                            <label class="form-label small fw-semibold">Jadwal Batch Open Trip *</label>
                                            <select name="schedule_id" id="tbSchedSel" class="form-select form-select-sm">
                                                <option value="">— Pilih Jadwal Batch —</option>
                                                <?php foreach ($schedules as $sc):
                                                    $remQ = max(0, (int) $sc['quota_max'] - (int) $sc['booked_pax']); ?>
                                                    <option value="<?= (int) $sc['id'] ?>" data-pkg="<?= (int) $sc['package_id'] ?>" <?= $preSched === (int) $sc['id'] ? 'selected' : '' ?>>
                                                        <?= e($sc['code'] . ' · ' . $sc['start_date'] . ' (Sisa ' . $remQ . ' pax)') ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>

                                        <div class="col-4 col-md-2">
                                            <label class="form-label small fw-semibold">Jumlah Pax *</label>
                                            <input type="number" min="1" name="pax_count" id="tbPaxInput" class="form-control form-control-sm" value="<?= (int) $formVal['pax_count'] ?>" required>
                                        </div>
                                        <div class="col-8 col-md-4">
                                            <label class="form-label small fw-semibold">Tanggal Berangkat *</label>
                                            <input type="date" name="date" id="tbStartDate" class="form-control form-control-sm" value="<?= e($formVal['date']) ?>" required>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label small fw-semibold">Tanggal Pulang</label>
                                            <input type="date" name="end_date" id="tbEndDate" class="form-control form-control-sm" value="<?= e($formVal['end_date']) ?>">
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label small fw-semibold">Jam Kumpul</label>
                                            <input type="time" name="time" id="tbTime" class="form-control form-control-sm" value="<?= e($formVal['time']) ?>">
                                        </div>

                                        <div class="col-12 col-md-6">
                                            <label class="form-label small fw-semibold">Koordinator / Pemesan (Master Penumpang)</label>
                                            <select name="passenger_id" id="tbPaxSel" class="form-select form-select-sm">
                                                <option value="0">+ Tambah Pemesan Baru di Bawah</option>
                                                <?php foreach ($passengers as $px): ?>
                                                    <option value="<?= (int) $px['id'] ?>" <?= $formVal['passenger_id'] === (int) $px['id'] ? 'selected' : '' ?>><?= e($px['name'] . ($px['phone_number'] ? ' · ' . $px['phone_number'] : '')) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3" id="tbNewPaxNameWrap">
                                            <label class="form-label small fw-semibold">Nama Pemesan Baru</label>
                                            <input type="text" name="new_pax_name" class="form-control form-control-sm" placeholder="Jika tidak dipilih">
                                        </div>
                                        <div class="col-6 col-md-3" id="tbNewPaxPhoneWrap">
                                            <label class="form-label small fw-semibold">No. WA Pemesan</label>
                                            <input type="text" name="new_pax_phone" class="form-control form-control-sm" placeholder="08...">
                                        </div>

                                        <div class="col-12 col-md-8">
                                            <label class="form-label small fw-semibold">Meeting Point</label>
                                            <input type="text" name="meeting_point" id="tbMeetPt" class="form-control form-control-sm" value="<?= e($formVal['meeting_point']) ?>">
                                        </div>
                                        <div class="col-12 col-md-4">
                                            <label class="form-label small fw-semibold">Cabang</label>
                                            <select name="branch_id" class="form-select form-select-sm">
                                                <option value="">— Pusat —</option>
                                                <?php foreach ($branches as $br): ?><option value="<?= (int) $br['id'] ?>" <?= $formVal['branch_id'] === (int) $br['id'] ? 'selected' : '' ?>><?= e((string) $br['name']) ?></option><?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <!-- KOMPONEN FASILITAS & ADD-ON -->
                                <div class="card shadow-sm border-0 mb-3">
                                    <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2">
                                        <div>
                                            <span class="fw-bold">2. Rincian Fasilitas, Add-On &amp; Modal HPP (Live)</span>
                                            <div class="text-muted" style="font-size:.76rem">Harga paket dihitung otomatis berdasarkan rincian komponen, margin, pembulatan, dan jumlah pax.</div>
                                        </div>
                                        <span class="badge bg-info-subtle text-info-emphasis border" id="tbSourceBadge">Memuat...</span>
                                    </div>
                                    <div class="card-body p-0"><div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0 small">
                                            <thead class="table-light">
                                                <tr><th style="width:40px">Pilih</th><th>Item Fasilitas</th><th style="width:84px" class="text-center">Qty</th><th class="text-end" style="width:120px">Modal (HPP)</th><th class="text-end" style="width:125px">Subtotal Jual</th></tr>
                                            </thead>
                                            <tbody id="tbItemsBody"></tbody>
                                            <tfoot class="table-light fw-bold">
                                                <tr>
                                                    <td colspan="3" class="text-end">Total Rincian</td>
                                                    <td class="text-end text-danger" id="tbItemsTotalHpp">Rp 0</td>
                                                    <td class="text-end text-primary" id="tbItemsTotalSell">Rp 0</td>
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div></div>
                                </div>

                                <!-- MANIFEST PESERTA -->
                                <div class="card shadow-sm border-0 mb-0">
                                    <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
                                        <span class="fw-bold">3. Daftar Nama Peserta (Manifest — Opsional)</span>
                                        <button type="button" class="btn btn-sm btn-outline-primary" id="btnAddPart"><i class="bi bi-plus-lg me-1"></i>Tambah Baris</button>
                                    </div>
                                    <div class="card-body p-2 p-md-3" id="tbPartWrap">
                                        <div class="row g-2 mb-1 d-none d-md-flex small text-muted fw-semibold px-1">
                                            <div class="col-md-3">Nama Peserta</div>
                                            <div class="col-md-2">Jenis Kelamin</div>
                                            <div class="col-md-2">Umur</div>
                                            <div class="col-md-2">No. HP</div>
                                            <div class="col-md-3">No. KTP / Identitas</div>
                                        </div>
                                        <?php foreach ($formParticipants as $fpi => $fpt):
                                            $ptG = strtoupper(trim((string) ($fpt['gender'] ?? ''))); ?>
                                        <div class="row g-2 mb-2 pt-row align-items-center">
                                            <div class="col-12 col-md-3"><input type="text" name="pt_name[]" class="form-control form-control-sm" value="<?= e((string) ($fpt['name'] ?? '')) ?>" placeholder="Nama Ketua Rombongan"></div>
                                            <div class="col-6 col-md-2">
                                                <select name="pt_gender[]" class="form-select form-select-sm">
                                                    <option value="">— L/P —</option>
                                                    <option value="L" <?= $ptG === 'L' ? 'selected' : '' ?>>Laki-laki</option>
                                                    <option value="P" <?= $ptG === 'P' ? 'selected' : '' ?>>Perempuan</option>
                                                </select>
                                            </div>
                                            <div class="col-6 col-md-2"><input type="number" min="0" max="120" name="pt_age[]" class="form-control form-control-sm text-center" value="<?= ($fpt['age'] ?? null) !== null && $fpt['age'] !== '' ? (int) $fpt['age'] : '' ?>" placeholder="Umur (thn)"></div>
                                            <div class="col-6 col-md-2"><input type="text" name="pt_phone[]" class="form-control form-control-sm" value="<?= e((string) ($fpt['phone'] ?? '')) ?>" placeholder="No. HP"></div>
                                            <div class="col-6 col-md-3<?= $fpi > 0 ? ' d-flex gap-1' : '' ?>">
                                                <input type="text" name="pt_idnum[]" class="form-control form-control-sm" value="<?= e((string) ($fpt['id_number'] ?? '')) ?>" placeholder="No. KTP (opsional)">
                                                <?php if ($fpi > 0): ?><button type="button" class="btn btn-sm btn-outline-danger js-del-pt" title="Hapus baris"><i class="bi bi-x"></i></button><?php endif; ?>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>

                            <!-- RINGKASAN HARGA -->
                            <div class="col-12 col-xl-4">
                                <div class="card shadow-sm border-0 sticky-top" style="top:76px;">
                                    <div class="card-header bg-transparent fw-bold"><i class="bi bi-calculator me-1 text-primary"></i>Ringkasan Tagihan &amp; Margin</div>
                                    <div class="card-body small">
                                        <input type="hidden" id="tourTotalPriceValue" value="<?= (int) round($formVal['total_price']) ?>">
                                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Harga Paket Dasar</span><strong id="sumBase">Rp 0</strong></div>
                                        <div class="d-flex justify-content-between mb-1"><span class="text-muted">Penyesuaian Optional/Add-on</span><strong id="sumAddon">Rp 0</strong></div>
                                        <div class="mb-2">
                                            <label class="form-label small text-muted mb-1">Diskon Grup (Rp)</label>
                                            <input type="text" inputmode="numeric" name="discount_amount" id="tbDiscount" class="form-control form-control-sm js-rupiah-input text-end" value="<?= e(format_nominal($formVal['discount'])) ?>">
                                        </div>
                                        <div class="border-top pt-2 mt-2 d-flex justify-content-between align-items-center">
                                            <span class="fw-bold">TOTAL TAGIHAN GRUP</span>
                                            <span class="fs-5 fw-bold text-primary" id="sumTotal">Rp 0</span>
                                        </div>
                                        <div class="d-flex justify-content-between text-muted mb-2"><span>Harga Rata-rata / Orang</span><strong id="sumPerPax">Rp 0</strong></div>
                                        <div class="mb-2">
                                            <label class="form-label small text-muted mb-1">Override Total Kesepakatan (Kosongkan = Otomatis)</label>
                                            <input type="text" inputmode="numeric" name="total_price_override" id="tbOverrideTotal" class="form-control form-control-sm js-rupiah-input text-end" data-allow-empty="1" value="<?= $formVal['override_tot'] !== null ? e(format_nominal($formVal['override_tot'])) : '' ?>" placeholder="Opsional harga deal khusus">
                                        </div>
                                        <div class="bg-body-tertiary rounded p-2 mb-3">
                                            <div class="d-flex justify-content-between"><span class="text-muted">Estimasi Modal (HPP)</span><strong class="text-danger" id="sumHpp">Rp 0</strong></div>
                                            <div class="d-flex justify-content-between"><span class="text-muted">Estimasi Profit Bersih</span><strong class="text-success" id="sumProfit">Rp 0</strong></div>
                                        </div>

                                        <?php if ($isEdit): ?>
                                        <div class="bg-info-subtle text-info-emphasis border border-info-subtle rounded p-2 mb-3">
                                            <div class="d-flex justify-content-between"><span>Sudah Dibayar (Invoice)</span><strong><?= e(rupiah($formVal['paid_so_far'])) ?></strong></div>
                                            <div class="d-flex justify-content-between mt-1"><span>Sisa Tagihan Baru</span><strong id="sumEditRemaining">Rp 0</strong></div>
                                            <div class="mt-1" style="font-size:.72rem">Kelola DP, cicilan &amp; QRIS langsung dari tab <strong>Pembayaran Trip</strong>.</div>
                                        </div>
                                        <?php endif; ?>

                                        <div class="d-grid gap-2">
                                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="BookingErp.initTabs && document.getElementById('tab-crew-btn').click()">
                                                <i class="bi bi-person-badge me-1"></i>Atur Karyawan Tour Guide
                                            </button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.getElementById('tab-payment-btn').click()">
                                                <i class="bi bi-wallet2 me-1"></i>Isi Pembayaran Trip
                                            </button>
                                            <button type="submit" class="btn btn-primary mt-1">
                                                <i class="bi bi-check2-circle me-1"></i><?= $isEdit ? 'Simpan Perubahan' : 'Simpan &amp; Terbitkan Invoice' ?>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ================= TAB 2: TOUR GUIDE (KARYAWAN) ================= -->
                    <?php
                    $formId             = 'tourBookForm';
                    $companyId          = $cid;
                    $canManage          = true;
                    $showBbm            = false;
                    $showAutoRegulation = false;
                    $crewPanelTitle     = 'Karyawan (Tour Guide)';
                    $crewRolesList      = $tourCrewRoles;
                    $defaultCrewRole    = 'Tour Guide';
                    $crew_rows          = $in_crew;
                    $bbm                = 0.0;
                    $assignments        = [];
                    $dispatchUrl        = '';
                    require __DIR__ . '/../../../includes/booking_crew_tab.php';
                    ?>

                    <!-- ================= TAB 3: PEMBAYARAN TRIP ================= -->
                    <?php
                    $formId        = 'tourBookForm';
                    $companyId     = $cid;
                    $canManage     = true;
                    $payments      = $in_payments;
                    $totalPrice    = $formVal['total_price'];
                    $isDetailMode  = $isEdit;
                    $tabTitle      = 'Pembayaran Trip';
                    $invoice       = $inv;
                    $invoiceTotal  = $invTotal;
                    $paidTotal     = $paidTotal;
                    $bookingStatus = $bookingStatus;
                    require __DIR__ . '/../../../includes/booking_payment_tab.php';
                    ?>

                    <!-- ================= TAB 4: KETERANGAN ================= -->
                    <div class="tab-pane fade<?= $activeTab === 'note' ? ' show active' : '' ?>" id="tab-note" role="tabpanel" aria-labelledby="tab-note-btn">
                        <div class="rnt-panel mb-0">
                            <div class="rnt-panel-header"><span>Keterangan / Catatan Tambahan</span></div>
                            <div class="rnt-panel-body">
                                <div class="rnt-row align-items-start">
                                    <label class="rnt-label pt-1">Catatan Pemesanan</label>
                                    <div class="rnt-field">
                                        <textarea class="form-control form-control-sm" name="note" rows="5" maxlength="2000" placeholder="Permintaan khusus peserta, jam kapal, alergi makanan, dll..."><?= e($formVal['note']) ?></textarea>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ================= TAB 5: AUDIT TRAIL ================= -->
                    <div class="tab-pane fade<?= $activeTab === 'audit' ? ' show active' : '' ?>" id="tab-audit" role="tabpanel" aria-labelledby="tab-audit-btn">
                        <?php if ($isEdit): ?>
                            <div class="rnt-panel">
                                <div class="rnt-panel-header"><span>Audit Trail Dokumen</span></div>
                                <div class="rnt-panel-body">
                                    <div class="rnt-row">
                                        <label class="rnt-label">Dibuat Oleh</label>
                                        <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= e($existing['created_user'] ?? '-') ?>" readonly></div>
                                    </div>
                                    <div class="rnt-row">
                                        <label class="rnt-label">Dibuat Tanggal</label>
                                        <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= !empty($existing['created_date']) ? e(date('d-M-Y H:i', strtotime((string) $existing['created_date']))) : '-' ?>" readonly></div>
                                    </div>
                                    <div class="rnt-row">
                                        <label class="rnt-label">Diubah Oleh</label>
                                        <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= e($existing['modified_user'] ?? '-') ?>" readonly></div>
                                    </div>
                                    <div class="rnt-row">
                                        <label class="rnt-label">Diubah Tanggal</label>
                                        <div class="rnt-field"><input type="text" class="form-control form-control-sm bg-light" value="<?= !empty($existing['modified_date']) ? e(date('d-M-Y H:i', strtotime((string) $existing['modified_date']))) : '-' ?>" readonly></div>
                                    </div>
                                </div>
                            </div>
                            <div class="rnt-panel mb-0">
                                <div class="rnt-panel-header"><span>Riwayat Perubahan Status</span></div>
                                <div class="table-responsive">
                                    <table class="erp-grid-table">
                                        <thead><tr><th style="width:160px;">Waktu</th><th style="width:130px;">Dari</th><th style="width:130px;">Menjadi</th><th>Alasan / Catatan</th><th style="width:140px;">Oleh</th></tr></thead>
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
                        <?php else: ?>
                            <div class="rnt-panel mb-0">
                                <div class="rnt-panel-header"><span>Audit Trail</span></div>
                                <div class="rnt-panel-body">
                                    <div class="text-muted small py-2">
                                        <i class="bi bi-clock-history me-1"></i>Audit trail dokumen &amp; riwayat status akan tercatat otomatis setelah pemesanan disimpan.
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
</main>
<?php if ($isEdit): require __DIR__ . '/../../../includes/qris_modal.php'; endif; ?>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
<script src="<?= e(APP_URL) ?>/assets/js/booking_erp.js?v=<?= @filemtime(__DIR__ . '/../../../assets/js/booking_erp.js') ?: time() ?>"></script>
<script>
(function () {
  var pkgSel = document.getElementById('tbPkgSel');
  if (!pkgSel) return;
  var schedWrap = document.getElementById('tbSchedWrap');
  var schedSel  = document.getElementById('tbSchedSel');
  var paxInp    = document.getElementById('tbPaxInput');
  var discInp   = document.getElementById('tbDiscount');
  var ovInp     = document.getElementById('tbOverrideTotal');
  var itemsBody = document.getElementById('tbItemsBody');
  var totalValEl = document.getElementById('tourTotalPriceValue');
  var apiUrl    = <?= json_encode(APP_URL . '/pages/tour/bookings/calc_api.php') ?>;
  var appUrl    = <?= json_encode(APP_URL) ?>;
  var cid       = <?= (int) $cid ?>;
  var isEdit    = <?= json_encode($isEdit) ?>;
  var paidSoFar = <?= json_encode((float) $formVal['paid_so_far']) ?>;
  var initItemSel = <?= json_encode($initItemSelection) ?>;
  var customQtyState = (initItemSel && initItemSel.custom_qty) ? Object.assign({}, initItemSel.custom_qty) : {};
  var userTouchedItems = isEdit && !!initItemSel;
  var applyScheduleFields = !isEdit;
  var lastQuote = null;
  var quoteReqSeq = 0;
  var qtyDebounceTimer = null;

  var qrisCtrl = null;
  BookingErp.initTabs({
    tabNavId: 'tourFormTabs',
    activeTabInputId: 'activeTabInput',
    defaultTab: <?= json_encode($activeTab) ?>,
    onTabShown: function () {
      if (qrisCtrl) qrisCtrl.refreshBgPoller();
    }
  });

  BookingErp.initCrewTab({
    formId: 'tourBookForm',
    appUrl: appUrl,
    companyId: cid,
    canManage: true,
    showBbm: false,
    crewRoles: <?= json_encode($tourCrewRoles, JSON_UNESCAPED_UNICODE) ?>,
    defaultRole: 'Tour Guide'
  });

  var payCtrl = BookingErp.initPaymentTab({
    formId: 'tourBookForm',
    canManage: true,
    isDetailMode: isEdit,
    invoiceTotal: <?= (float) $invTotal ?>,
    origBookingPrice: <?= (float) $formVal['total_price'] ?>,
    taxPercent: <?= (float) ($inv['tax_percent'] ?? 0) ?>,
    remainingDisplayEl: document.getElementById('qrisRemainingDisplay'),
    todayIso: <?= json_encode(date('Y-m-d')) ?>,
    getBillTotal: function () {
      return totalValEl ? BookingErp.parseRp(totalValEl.value) : 0;
    }
  });

  BookingErp.initFormTabValidation({
    formId: 'tourBookForm',
    paymentCtrl: payCtrl,
    getBillTotal: function () {
      return totalValEl ? BookingErp.parseRp(totalValEl.value) : 0;
    }
  });

  <?php if ($isEdit): ?>
  qrisCtrl = BookingErp.initQrisController({
    bookingId: <?= (int) $editId ?>,
    bookingType: 'tour',
    appUrl: appUrl,
    csrfToken: <?= json_encode(csrf_token()) ?>,
    canManage: true,
    invoiceTotal: <?= (float) $invTotal ?>,
    paidTotal: <?= (float) $paidTotal ?>,
    bookingStatus: <?= json_encode($bookingStatus) ?>,
    hasPending: <?= json_encode($hasPendingQris) ?>,
    todayIso: <?= json_encode(date('Y-m-d')) ?>,
    paymentCtrl: payCtrl,
    getLivePrice: function () {
      return totalValEl ? BookingErp.parseRp(totalValEl.value) : <?= (float) $invTotal ?>;
    },
    onStatusBadge: function (badgeHtml) {
      var wrap = document.getElementById('bookingStatusBadgeWrap');
      if (wrap) wrap.innerHTML = badgeHtml;
    }
  });
  <?php endif; ?>

  function fmtRp(n) {
    return 'Rp ' + Math.round(Number(n || 0)).toLocaleString('id-ID');
  }
  function parseRp(v) {
    return window.parseRupiah ? window.parseRupiah(v) : (Number(String(v || '0').replace(/[^0-9]/g, '')) || 0);
  }

  function applySummaryDisplay() {
    if (!lastQuote) return;
    var q   = lastQuote;
    var pax = Math.max(1, Number(paxInp.value || 1));
    var ov  = ovInp ? parseRp(ovInp.value) : 0;
    var totalDeal = ov > 0 ? ov : Number(q.total_price || 0);
    var perPax = totalDeal / pax;
    var profit = totalDeal - Number(q.total_cost_hpp || 0);
    var mPct   = totalDeal > 0 ? ((profit / totalDeal) * 100).toFixed(2) : '0.00';

    if (totalValEl) totalValEl.value = String(Math.round(totalDeal));
    document.getElementById('sumBase').textContent = fmtRp(q.base_sell_total);
    document.getElementById('sumAddon').textContent = (q.addon_total >= 0 ? '' : '-') + fmtRp(Math.abs(q.addon_total || 0));
    document.getElementById('sumTotal').textContent = fmtRp(totalDeal);
    document.getElementById('sumPerPax').textContent = fmtRp(perPax) + ' / pax';
    document.getElementById('sumHpp').textContent = fmtRp(q.total_cost_hpp);
    var profEl = document.getElementById('sumProfit');
    profEl.textContent = fmtRp(profit) + ' (' + mPct + '%)';
    profEl.className = profit >= 0 ? 'text-success fw-bold' : 'text-danger fw-bold';
    var remEl = document.getElementById('sumEditRemaining');
    if (remEl) {
      remEl.textContent = fmtRp(Math.max(0, totalDeal - paidSoFar));
    }
    var totHppEl = document.getElementById('tbItemsTotalHpp');
    var totSellEl = document.getElementById('tbItemsTotalSell');
    if (totHppEl) totHppEl.textContent = fmtRp(q.total_cost_hpp);
    if (totSellEl) totSellEl.textContent = fmtRp(q.actual_sell_sum);
    if (payCtrl && typeof payCtrl.recalcPayTotals === 'function') {
      payCtrl.recalcPayTotals();
    }
  }

  function filterScheduleOptions() {
    var pid = pkgSel.value;
    var hasMatch = false;
    Array.from(schedSel.options).forEach(function (opt) {
      if (!opt.value) return;
      var ok = opt.getAttribute('data-pkg') === pid;
      opt.hidden = !ok;
      if (ok) hasMatch = true;
      if (!ok && opt.selected) schedSel.value = '';
    });
    return hasMatch;
  }

  function refreshQuote() {
    var mySeq = ++quoteReqSeq;
    var discVal = parseRp(discInp.value);
    var payload = {
      package_id: Number(pkgSel.value || 0),
      schedule_id: Number(schedSel.value || 0),
      pax_count: Math.max(1, Number(paxInp.value || 1)),
      discount_amount: Math.max(0, discVal)
    };
    if (userTouchedItems) {
      if (initItemSel && itemsBody.querySelectorAll('tr.tb-qrow').length === 0) {
        payload.included_item_ids = initItemSel.included_item_ids || [];
      } else {
        var incIds = [];
        itemsBody.querySelectorAll('tr.tb-qrow').forEach(function (tr) {
          var iid = Number(tr.getAttribute('data-iid'));
          var cb  = tr.querySelector('.js-q-cb');
          if (cb && cb.checked) incIds.push(iid);
        });
        payload.included_item_ids = incIds;
      }
      payload.custom_qty = Object.assign({}, customQtyState);
    }

    fetch(apiUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok || mySeq !== quoteReqSeq) return;
      var pkg = d.package || {};
      var q   = d.quote || {};
      lastQuote = q;
      var isOpen = pkg.trip_mode === 'open_trip';
      var hasMatchSched = filterScheduleOptions();
      schedWrap.classList.toggle('d-none', !isOpen && !hasMatchSched);
      if (!document.getElementById('tbMeetPt').value && pkg.meeting_point) {
        document.getElementById('tbMeetPt').value = pkg.meeting_point;
      }
      if (d.schedule && applyScheduleFields) {
        document.getElementById('tbStartDate').value = d.schedule.start_date;
        document.getElementById('tbEndDate').value = d.schedule.end_date;
        if (d.schedule.departure_time) document.getElementById('tbTime').value = d.schedule.departure_time;
        if (d.schedule.meeting_point) document.getElementById('tbMeetPt').value = d.schedule.meeting_point;
        if (d.schedule.guide_name && document.getElementById('tbGuideName')) document.getElementById('tbGuideName').value = d.schedule.guide_name;
        if (d.schedule.guide_phone && document.getElementById('tbGuidePhone')) document.getElementById('tbGuidePhone').value = d.schedule.guide_phone;
      }

      var srcLabel = {
        tier: 'Harga Tier Brosur',
        tier_plus_addon: 'Tier Brosur + Custom Add-on',
        calculator_actual: 'Kalkulator Komponen Aktual',
        open_trip: 'Tarif Open Trip Batch',
        calculator: 'Kalkulator Aktual'
      }[q.pricing_source] || q.pricing_source;
      document.getElementById('tbSourceBadge').textContent = srcLabel;

      applySummaryDisplay();

      var visibleItems = (q.items_resolved || []).filter(function (it) { return !!it.in_pax_range; });
      var existingRows = Array.from(itemsBody.querySelectorAll('tr.tb-qrow'));
      var sameStructure = existingRows.length === visibleItems.length && existingRows.every(function (tr, idx) {
        return Number(tr.getAttribute('data-iid')) === Number(visibleItems[idx].package_item_id);
      });

      if (sameStructure) {
        visibleItems.forEach(function (it, idx) {
          var tr    = existingRows[idx];
          var cb    = tr.querySelector('.js-q-cb');
          var qIn   = tr.querySelector('.js-q-qty');
          var hidEl = tr.querySelector('.js-q-hid');
          var canUncheck = it.category !== 'wajib';
          if (cb) {
            cb.checked  = !!it.is_included;
            cb.disabled = !canUncheck;
          }
          if (it.category === 'wajib' && it.is_included) {
            if (!hidEl) {
              hidEl = document.createElement('input');
              hidEl.type = 'hidden';
              hidEl.name = 'inc_item[]';
              hidEl.className = 'js-q-hid';
              hidEl.value = String(it.package_item_id);
              cb.parentNode.insertBefore(hidEl, cb);
            } else {
              hidEl.value = String(it.package_item_id);
            }
          } else if (hidEl) {
            hidEl.remove();
          }
          if (qIn) {
            qIn.disabled = !it.is_included && canUncheck;
            if (document.activeElement !== qIn) {
              qIn.value = String(it.qty);
            }
          }
          var costCell = tr.querySelector('.js-q-cost-cell');
          var sellCell = tr.querySelector('.js-q-sell-cell');
          if (costCell) costCell.textContent = fmtRp(it.subtotal_cost);
          if (sellCell) sellCell.textContent = fmtRp(it.subtotal_sell);
        });
      } else {
        var html = '';
        visibleItems.forEach(function (it) {
          var isWajib = it.category === 'wajib';
          var dis = isWajib ? ' disabled' : '';
          var chk = it.is_included ? ' checked' : '';
          var hid = (isWajib && it.is_included) ? '<input type="hidden" name="inc_item[]" class="js-q-hid" value="' + it.package_item_id + '">' : '';
          var badge = it.category === 'addon' ? '<span class="badge bg-warning-subtle text-warning-emphasis border ms-1">Add-on</span>' : (it.category === 'optional' ? '<span class="badge bg-info-subtle text-info-emphasis border ms-1">Optional</span>' : '');
          var stepBadge = '';
          if (it.pax_step && Number(it.pax_step) > 0) {
            stepBadge = it.calc_type === 'per_unit'
              ? '<span class="badge bg-secondary-subtle text-secondary-emphasis border ms-1">Maks ' + Number(it.pax_step) + ' org/unit</span>'
              : '<span class="badge bg-secondary-subtle text-secondary-emphasis border ms-1">Kelipatan ' + Number(it.pax_step) + ' pax</span>';
          }
          var minQty = isWajib ? 1 : 0;
          var qtyDis = (!it.is_included && !isWajib) ? ' disabled' : '';
          html += '<tr class="tb-qrow" data-iid="' + it.package_item_id + '" data-cat="' + String(it.category || '') + '">'
            + '<td>' + hid + '<input type="checkbox" class="form-check-input js-q-cb" name="inc_item[]" value="' + it.package_item_id + '"' + chk + dis + '></td>'
            + '<td><strong>' + String(it.name) + '</strong>' + badge + stepBadge + '</td>'
            + '<td><input type="number" min="' + minQty + '" name="item_qty[' + it.package_item_id + ']" class="form-control form-control-sm js-q-qty text-center mx-auto" style="width:76px" value="' + it.qty + '"' + qtyDis + '></td>'
            + '<td class="text-end text-danger js-q-cost-cell">' + fmtRp(it.subtotal_cost) + '</td>'
            + '<td class="text-end fw-semibold js-q-sell-cell">' + fmtRp(it.subtotal_sell) + '</td>'
            + '</tr>';
        });
        itemsBody.innerHTML = html;
      }
      initItemSel = null;
    });
  }

  pkgSel.addEventListener('change', function () {
    userTouchedItems = false;
    initItemSel = null;
    customQtyState = {};
    applyScheduleFields = true;
    document.getElementById('tbMeetPt').value = '';
    refreshQuote();
  });
  schedSel.addEventListener('change', function () { applyScheduleFields = true; refreshQuote(); });
  paxInp.addEventListener('input', function () {
    userTouchedItems = false;
    initItemSel = null;
    customQtyState = {};
    refreshQuote();
  });
  discInp.addEventListener('input', refreshQuote);
  if (ovInp) ovInp.addEventListener('input', applySummaryDisplay);

  function handleQtyChange(qIn, immediate) {
    var tr = qIn.closest('tr.tb-qrow');
    if (!tr) return;
    var iid = String(tr.getAttribute('data-iid') || '');
    var isWajib = tr.getAttribute('data-cat') === 'wajib';
    var raw = String(qIn.value || '').trim();
    if (raw === '' && !immediate) return;
    var parsed = parseInt(raw, 10);
    if (Number.isNaN(parsed)) parsed = isWajib ? 1 : 0;
    var val = Math.max(isWajib ? 1 : 0, parsed);
    if (immediate) qIn.value = String(val);

    var cb = tr.querySelector('.js-q-cb');
    if (!isWajib && val === 0) {
      if (cb) cb.checked = false;
      delete customQtyState[iid];
    } else {
      if (cb && !cb.checked && !cb.disabled) cb.checked = true;
      customQtyState[iid] = val;
    }
    userTouchedItems = true;
    clearTimeout(qtyDebounceTimer);
    if (immediate) {
      refreshQuote();
    } else {
      qtyDebounceTimer = setTimeout(refreshQuote, 180);
    }
  }

  itemsBody.addEventListener('input', function (e) {
    if (e.target.classList.contains('js-q-qty')) {
      handleQtyChange(e.target, false);
    }
  });
  itemsBody.addEventListener('change', function (e) {
    if (e.target.classList.contains('js-q-cb')) {
      var tr = e.target.closest('tr.tb-qrow');
      if (tr) {
        var iid = String(tr.getAttribute('data-iid') || '');
        if (!e.target.checked || Number(customQtyState[iid]) === 0) {
          delete customQtyState[iid];
        }
      }
      userTouchedItems = true;
      clearTimeout(qtyDebounceTimer);
      refreshQuote();
    } else if (e.target.classList.contains('js-q-qty')) {
      handleQtyChange(e.target, true);
    }
  });

  var paxSel = document.getElementById('tbPaxSel');
  function toggleNewPax() {
    var isNew = paxSel.value === '0';
    document.getElementById('tbNewPaxNameWrap').classList.toggle('d-none', !isNew);
    document.getElementById('tbNewPaxPhoneWrap').classList.toggle('d-none', !isNew);
  }
  paxSel.addEventListener('change', toggleNewPax);
  toggleNewPax();

  document.getElementById('btnAddPart').addEventListener('click', function () {
    var row = document.createElement('div');
    row.className = 'row g-2 mb-2 pt-row align-items-center';
    row.innerHTML = '<div class="col-12 col-md-3"><input type="text" name="pt_name[]" class="form-control form-control-sm" placeholder="Nama Peserta"></div>'
      + '<div class="col-6 col-md-2"><select name="pt_gender[]" class="form-select form-select-sm"><option value="">— L/P —</option><option value="L">Laki-laki</option><option value="P">Perempuan</option></select></div>'
      + '<div class="col-6 col-md-2"><input type="number" min="0" max="120" name="pt_age[]" class="form-control form-control-sm text-center" placeholder="Umur (thn)"></div>'
      + '<div class="col-6 col-md-2"><input type="text" name="pt_phone[]" class="form-control form-control-sm" placeholder="No. HP"></div>'
      + '<div class="col-6 col-md-3 d-flex gap-1"><input type="text" name="pt_idnum[]" class="form-control form-control-sm" placeholder="No. KTP"><button type="button" class="btn btn-sm btn-outline-danger js-del-pt" title="Hapus baris"><i class="bi bi-x"></i></button></div>';
    document.getElementById('tbPartWrap').appendChild(row);
  });
  document.getElementById('tbPartWrap').addEventListener('click', function (e) {
    var b = e.target.closest('.js-del-pt');
    if (b) b.closest('.pt-row').remove();
  });

  refreshQuote();
})();
</script>
