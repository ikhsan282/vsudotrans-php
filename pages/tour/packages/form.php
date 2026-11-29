<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.manage');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid = active_company_id();
if ($cid === null) {
    flash('error', 'Pilih perusahaan aktif terlebih dahulu sebelum membuat/mengubah paket wisata.');
    redirect('pages/tour/packages/index.php');
}

$id     = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$loaded = $id > 0 ? tour_package_load($id, $cid) : null;
if ($id > 0 && !$loaded) {
    flash('error', 'Paket wisata tidak ditemukan.');
    redirect('pages/tour/packages/index.php');
}

$pkg      = $loaded['package'] ?? [
    'id'                 => 0,
    'code'               => '',
    'name'               => '',
    'name_en'            => '',
    'trip_mode'          => 'private',
    'transport_mode'     => 'partner_only',
    'destination'        => '',
    'meeting_point'      => '',
    'duration_days'      => 2,
    'duration_nights'    => 1,
    'default_margin_pct' => 10.00,
    'rounding_step'      => 5000,
    'open_trip_price'    => 0,
    'min_pax'            => 2,
    'max_pax'            => 18,
    'itinerary'          => '',
    'terms'              => '',
    'notes'              => '',
    'is_active'          => 1,
];
$items    = $loaded['items'] ?? [];
$tiers    = $loaded['tiers'] ?? [];
$partners = tour_partner_options($cid);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $user = (string) ($_SESSION['username'] ?? 'admin');
    $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
    $name = trim((string) ($_POST['name'] ?? ''));
    $nameEn = trim((string) ($_POST['name_en'] ?? ''));
    $tripMode = in_array($_POST['trip_mode'] ?? 'private', ['private', 'open_trip'], true) ? (string) $_POST['trip_mode'] : 'private';
    $transMode = in_array($_POST['transport_mode'] ?? 'partner_only', ['partner_only', 'own_fleet', 'hybrid'], true) ? (string) $_POST['transport_mode'] : 'partner_only';
    $dest = trim((string) ($_POST['destination'] ?? ''));
    $meet = trim((string) ($_POST['meeting_point'] ?? ''));
    $days = max(1, (int) ($_POST['duration_days'] ?? 1));
    $nights = max(0, (int) ($_POST['duration_nights'] ?? 0));
    $marginPct = max(0.0, (float) ($_POST['default_margin_pct'] ?? 10));
    $roundStep = max(1, (int) round(parse_rupiah_input($_POST['rounding_step'] ?? 5000)));
    $openPrice = parse_rupiah_input($_POST['open_trip_price'] ?? 0);
    $minPax = max(1, (int) ($_POST['min_pax'] ?? 1));
    $maxPax = trim((string) ($_POST['max_pax'] ?? '')) !== '' ? max($minPax, (int) $_POST['max_pax']) : null;
    $itin = trim((string) ($_POST['itinerary'] ?? ''));
    $terms = trim((string) ($_POST['terms'] ?? ''));
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $isAct = !empty($_POST['is_active']) ? 1 : 0;

    if ($code === '' || $name === '') {
        flash('error', 'Kode dan Nama Paket Wisata wajib diisi.');
    } else {
        $db = db();
        $db->begin_transaction();
        try {
            if ($id > 0) {
                $st = $db->prepare('UPDATE tour_packages
                    SET code=?, name=?, name_en=?, trip_mode=?, transport_mode=?, destination=?, meeting_point=?,
                        duration_days=?, duration_nights=?, default_margin_pct=?, rounding_step=?, open_trip_price=?,
                        min_pax=?, max_pax=?, itinerary=?, terms=?, notes=?, is_active=?, modified_user=?, modified_date=NOW()
                    WHERE id=? AND company_id=?');
                $st->bind_param(
                    'sssssssiiddiiisssisi',
                    $code, $name, $nameEn, $tripMode, $transMode, $dest, $meet,
                    $days, $nights, $marginPct, $roundStep, $openPrice,
                    $minPax, $maxPax, $itin, $terms, $notes, $isAct, $user, $id, $cid
                );
                $st->execute();
                $st->close();
                $pkgId = $id;
            } else {
                $st = $db->prepare('INSERT INTO tour_packages
                    (company_id, code, name, name_en, trip_mode, transport_mode, destination, meeting_point,
                     duration_days, duration_nights, default_margin_pct, rounding_step, open_trip_price,
                     min_pax, max_pax, itinerary, terms, notes, is_active, created_user)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $st->bind_param(
                    'isssssssiiddiiisssis',
                    $cid, $code, $name, $nameEn, $tripMode, $transMode, $dest, $meet,
                    $days, $nights, $marginPct, $roundStep, $openPrice,
                    $minPax, $maxPax, $itin, $terms, $notes, $isAct, $user
                );
                $st->execute();
                $pkgId = (int) $db->insert_id;
                $st->close();
            }

            // Simpan komponen biaya (items)
            $db->query("DELETE FROM tour_package_items WHERE package_id = {$pkgId} AND company_id = {$cid}");
            $iNames = (array) ($_POST['item_name'] ?? []);
            $iNameEns = (array) ($_POST['item_name_en'] ?? []);
            $iCats = (array) ($_POST['item_category'] ?? []);
            $iCalcs = (array) ($_POST['item_calc'] ?? []);
            $iMins = (array) ($_POST['item_min_pax'] ?? []);
            $iMaxs = (array) ($_POST['item_max_pax'] ?? []);
            $iParts = (array) ($_POST['item_partner_id'] ?? []);
            $iCosts = (array) ($_POST['item_cost'] ?? []);
            $iSells = (array) ($_POST['item_sell'] ?? []);
            $iDefs = (array) ($_POST['item_default'] ?? []);

            $insI = $db->prepare('INSERT INTO tour_package_items
                (package_id, company_id, sort_order, name, name_en, category, calc_type, min_pax, max_pax, partner_id, cost_price, sell_price, default_selected)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $sortIdx = 0;
            foreach ($iNames as $k => $rawNm) {
                $nm = trim((string) $rawNm);
                if ($nm === '') {
                    continue;
                }
                $sortIdx++;
                $nmEn = trim((string) ($iNameEns[$k] ?? ''));
                $cat  = in_array($iCats[$k] ?? 'wajib', ['wajib', 'optional', 'addon', 'exclude'], true) ? (string) $iCats[$k] : 'wajib';
                $calc = in_array($iCalcs[$k] ?? 'per_pax', ['per_pax', 'per_group'], true) ? (string) $iCalcs[$k] : 'per_pax';
                $minI = trim((string) ($iMins[$k] ?? '')) !== '' ? max(1, (int) $iMins[$k]) : null;
                $maxI = trim((string) ($iMaxs[$k] ?? '')) !== '' ? max(1, (int) $iMaxs[$k]) : null;
                $prtI = !empty($iParts[$k]) ? (int) $iParts[$k] : null;
                $costV = parse_rupiah_input($iCosts[$k] ?? 0);
                $sellV = parse_rupiah_input($iSells[$k] ?? 0);
                $defV  = $cat === 'wajib' ? 1 : ($cat === 'exclude' ? 0 : (!empty($iDefs[$k]) ? 1 : 0));
                $insI->bind_param('iiissssiiiddi', $pkgId, $cid, $sortIdx, $nm, $nmEn, $cat, $calc, $minI, $maxI, $prtI, $costV, $sellV, $defV);
                $insI->execute();
            }
            $insI->close();

            // Simpan tabel harga tier (Private Trip)
            $db->query("DELETE FROM tour_package_tiers WHERE package_id = {$pkgId} AND company_id = {$cid}");
            $tPaxs = (array) ($_POST['tier_pax'] ?? []);
            $tPpxs = (array) ($_POST['tier_price_per_pax'] ?? []);
            $tTots = (array) ($_POST['tier_total'] ?? []);
            $tNotes = (array) ($_POST['tier_note'] ?? []);

            $insT = $db->prepare('INSERT INTO tour_package_tiers (package_id, company_id, pax_count, price_per_pax, total_price, note) VALUES (?, ?, ?, ?, ?, ?)');
            $seenPax = [];
            foreach ($tPaxs as $k => $rawPax) {
                $px = (int) $rawPax;
                if ($px <= 0 || isset($seenPax[$px])) {
                    continue;
                }
                $seenPax[$px] = true;
                $ppx = parse_rupiah_input($tPpxs[$k] ?? 0);
                $tot = parse_rupiah_input($tTots[$k] ?? 0);
                if ($ppx > 0 && $tot <= 0) {
                    $tot = round($ppx * $px, 2);
                } elseif ($tot > 0 && $ppx <= 0) {
                    $ppx = round($tot / $px, 2);
                }
                if ($tot <= 0) {
                    continue;
                }
                $tn = trim((string) ($tNotes[$k] ?? ''));
                $insT->bind_param('iiidds', $pkgId, $cid, $px, $ppx, $tot, $tn);
                $insT->execute();
            }
            $insT->close();

            $db->commit();
            audit('tour.package.save', "Simpan paket {$code} (#{$pkgId})");
            flash('success', "Paket wisata {$name} berhasil disimpan.");
            redirect('pages/tour/packages/form.php?id=' . $pkgId);
        } catch (Throwable $ex) {
            $db->rollback();
            flash('error', 'Gagal menyimpan paket: ' . $ex->getMessage());
        }
    }
}

$active = 'tour_packages';
$title  = $id > 0 ? ('Edit Paket: ' . $pkg['name']) : 'Tambah Paket Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        $title,
        ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Katalog Paket Wisata' => 'pages/tour/packages/index.php', $id > 0 ? 'Edit' : 'Baru' => null],
        [],
        array_filter([
            ['label' => 'Kembali ke Katalog', 'href' => 'pages/tour/packages/index.php', 'icon' => 'arrow-left', 'class' => 'btn btn-sm btn-outline-secondary'],
            $id > 0 ? ['label' => 'Buat Booking', 'href' => 'pages/tour/bookings/form.php?package_id=' . $id, 'icon' => 'calendar-plus', 'class' => 'btn btn-sm btn-primary'] : null,
        ])
    ) ?>

    <form method="post" id="tourPkgForm">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $id ?>">

        <div class="card shadow-sm border-0 mb-3">
            <div class="card-header bg-transparent fw-bold"><i class="bi bi-info-circle me-1 text-primary"></i>Informasi Umum Paket Wisata</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-semibold">Kode Paket *</label>
                        <input type="text" name="code" class="form-control form-control-sm text-uppercase" value="<?= e((string) $pkg['code']) ?>" required placeholder="PARI-2H1M-PRV">
                    </div>
                    <div class="col-12 col-md-5">
                        <label class="form-label small fw-semibold">Nama Paket (Indonesia) *</label>
                        <input type="text" name="name" class="form-control form-control-sm" value="<?= e((string) $pkg['name']) ?>" required placeholder="Private Trip Pulau Pari 2H1M">
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold">Nama Paket (English — Opsional Brosur)</label>
                        <input type="text" name="name_en" class="form-control form-control-sm" value="<?= e((string) ($pkg['name_en'] ?? '')) ?>" placeholder="Private Trip Pari Island (2D1N)">
                    </div>

                    <div class="col-6 col-md-3">
                        <label class="form-label small fw-semibold">Jenis Trip *</label>
                        <select name="trip_mode" id="pkgTripMode" class="form-select form-select-sm">
                            <?php foreach (tour_trip_modes() as $k => $lbl): ?>
                                <option value="<?= e($k) ?>" <?= ($pkg['trip_mode'] ?? 'private') === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label small fw-semibold">Mode Transport / Mitra *</label>
                        <select name="transport_mode" class="form-select form-select-sm">
                            <?php foreach (tour_transport_modes() as $k => $lbl): ?>
                                <option value="<?= e($k) ?>" <?= ($pkg['transport_mode'] ?? 'partner_only') === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-semibold">Destinasi</label>
                        <input type="text" name="destination" class="form-control form-control-sm" value="<?= e((string) ($pkg['destination'] ?? '')) ?>" placeholder="Pulau Pari, Kepulauan Seribu">
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-semibold">Meeting Point / Start</label>
                        <input type="text" name="meeting_point" class="form-control form-control-sm" value="<?= e((string) ($pkg['meeting_point'] ?? '')) ?>" placeholder="Pelabuhan Kali Adem, Muara Angke">
                    </div>

                    <div class="col-4 col-md-2">
                        <label class="form-label small fw-semibold">Hari</label>
                        <input type="number" name="duration_days" min="1" class="form-control form-control-sm" value="<?= (int) $pkg['duration_days'] ?>">
                    </div>
                    <div class="col-4 col-md-2">
                        <label class="form-label small fw-semibold">Malam</label>
                        <input type="number" name="duration_nights" min="0" class="form-control form-control-sm" value="<?= (int) $pkg['duration_nights'] ?>">
                    </div>
                    <div class="col-4 col-md-2">
                        <label class="form-label small fw-semibold">Margin Pax Ganjil (%)</label>
                        <input type="number" step="0.5" min="0" name="default_margin_pct" id="pkgMarginPct" class="form-control form-control-sm" value="<?= e((string) $pkg['default_margin_pct']) ?>">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold">Pembulatan (Rp)</label>
                        <input type="text" inputmode="numeric" name="rounding_step" id="pkgRoundStep" class="form-control form-control-sm js-rupiah-input text-end" value="<?= e(format_nominal((float) $pkg['rounding_step'])) ?>">
                    </div>
                    <div class="col-6 col-md-2" id="pkgOpenPriceWrap">
                        <label class="form-label small fw-semibold">Harga Open Trip / Pax</label>
                        <input type="text" inputmode="numeric" name="open_trip_price" class="form-control form-control-sm js-rupiah-input text-end" value="<?= e(format_nominal((float) $pkg['open_trip_price'])) ?>">
                    </div>
                    <div class="col-12 col-md-2 d-flex align-items-end">
                        <div class="form-check form-switch mb-1">
                            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="pkgActive" <?= !empty($pkg['is_active']) ? 'checked' : '' ?>>
                            <label class="form-check-label small fw-semibold" for="pkgActive">Paket Aktif</label>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- KOMPONEN BIAYA & HPP MITRA -->
        <div class="card shadow-sm border-0 mb-3">
            <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <span class="fw-bold"><i class="bi bi-list-check me-1 text-success"></i>Komponen Biaya &amp; Modal Mitra (HPP)</span>
                    <div class="text-muted" style="font-size:.75rem">Wajib: masuk paket &bull; Optional: default aktif (bisa dilepas) &bull; Add-On: ekstra opsional &bull; Exclude: bayar di lokasi</div>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary" id="btnAddItemRow"><i class="bi bi-plus-lg me-1"></i>Tambah Item Biaya</button>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="pkgItemsTbl">
                        <thead class="table-light small">
                            <tr>
                                <th style="min-width:210px">Item Fasilitas</th>
                                <th style="width:120px;min-width:120px">Kategori</th>
                                <th style="width:118px;min-width:118px">Hitung</th>
                                <th style="width:58px;min-width:58px" class="text-center">Min</th>
                                <th style="width:58px;min-width:58px" class="text-center">Max</th>
                                <th style="min-width:170px">Mitra / Vendor</th>
                                <th style="width:104px;min-width:104px" class="text-end">Tarif Mitra</th>
                                <th style="width:104px;min-width:104px" class="text-end">Tarif Jual</th>
                                <th style="width:46px" class="text-center" title="Default Aktif">Def</th>
                                <th style="width:38px"></th>
                            </tr>
                        </thead>
                        <tbody id="pkgItemsBody">
                        <?php
                        $catShortLabels = [
                            'wajib'    => 'Wajib',
                            'optional' => 'Optional',
                            'addon'    => 'Add-On',
                            'exclude'  => 'Exclude',
                        ];
                        $calcShortLabels = [
                            'per_pax'   => 'Per Pax',
                            'per_group' => 'Per Grup',
                        ];
                        if (!$items) {
                            $items = [['name' => '', 'name_en' => '', 'category' => 'wajib', 'calc_type' => 'per_pax', 'min_pax' => 1, 'max_pax' => '', 'partner_id' => '', 'cost_price' => 0, 'sell_price' => 0, 'default_selected' => 1]];
                        }
                        foreach ($items as $idx => $it): ?>
                            <tr class="pkg-item-row">
                                <td>
                                    <input type="text" name="item_name[<?= $idx ?>]" class="form-control form-control-sm mb-1" value="<?= e((string) $it['name']) ?>" placeholder="Nama fasilitas">
                                    <input type="text" name="item_name_en[<?= $idx ?>]" class="form-control form-control-sm text-muted" value="<?= e((string) ($it['name_en'] ?? '')) ?>" placeholder="English (opsional)">
                                </td>
                                <td>
                                    <select name="item_category[<?= $idx ?>]" class="form-select form-select-sm js-it-cat">
                                        <?php foreach ($catShortLabels as $ck => $cl): ?>
                                            <option value="<?= e($ck) ?>" <?= ($it['category'] ?? 'wajib') === $ck ? 'selected' : '' ?>><?= e($cl) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td>
                                    <select name="item_calc[<?= $idx ?>]" class="form-select form-select-sm js-it-calc">
                                        <?php foreach ($calcShortLabels as $tk => $tl): ?>
                                            <option value="<?= e($tk) ?>" <?= ($it['calc_type'] ?? 'per_pax') === $tk ? 'selected' : '' ?>><?= e($tl) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="number" min="1" name="item_min_pax[<?= $idx ?>]" class="form-control form-control-sm js-it-min text-center" value="<?= e((string) ($it['min_pax'] ?? '')) ?>" placeholder="1"></td>
                                <td><input type="number" min="1" name="item_max_pax[<?= $idx ?>]" class="form-control form-control-sm js-it-max text-center" value="<?= e((string) ($it['max_pax'] ?? '')) ?>" placeholder="∞"></td>
                                <td>
                                    <select name="item_partner_id[<?= $idx ?>]" class="form-select form-select-sm">
                                        <option value="">— Internal / Umum —</option>
                                        <?php foreach ($partners as $pr): ?>
                                            <option value="<?= (int) $pr['id'] ?>" <?= (int) ($it['partner_id'] ?? 0) === (int) $pr['id'] ? 'selected' : '' ?>><?= e((string) $pr['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="text" inputmode="numeric" name="item_cost[<?= $idx ?>]" class="form-control form-control-sm js-it-cost js-rupiah-input text-end" value="<?= e(format_nominal((float) ($it['cost_price'] ?? 0))) ?>"></td>
                                <td><input type="text" inputmode="numeric" name="item_sell[<?= $idx ?>]" class="form-control form-control-sm js-it-sell js-rupiah-input text-end" value="<?= e(format_nominal((float) ($it['sell_price'] ?? 0))) ?>"></td>
                                <td class="text-center">
                                    <input type="checkbox" name="item_default[<?= $idx ?>]" value="1" class="form-check-input js-it-def" <?= !empty($it['default_selected']) ? 'checked' : '' ?>>
                                </td>
                                <td><button type="button" class="btn btn-sm btn-outline-danger js-del-row" title="Hapus"><i class="bi bi-x"></i></button></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- TABEL HARGA PUBLIK PER TIER PAX (PRIVATE TRIP) -->
        <div class="row g-3 mb-3">
            <div class="col-12 col-lg-6">
                <div class="card shadow-sm border-0 h-100">
                    <div class="card-header bg-transparent d-flex justify-content-between align-items-center gap-2">
                        <span class="fw-bold"><i class="bi bi-tags me-1 text-warning"></i>Tabel Harga Publik (Tier Pax)</span>
                        <div class="d-flex gap-1">
                            <button type="button" class="btn btn-sm btn-outline-success" id="btnAutoFillTiers"><i class="bi bi-calculator me-1"></i>Hitung Otomatis</button>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="btnAddTierRow"><i class="bi bi-plus-lg"></i></button>
                        </div>
                    </div>
                    <div class="card-body p-2">
                        <div class="text-muted small mb-2">Jika tamu memesan jumlah pax yang cocok persis di tabel ini, harga paket mengikuti angka brosur di bawah. Jika jumlah pax ganjil / tidak ada di tabel, sistem memakai <strong>Kalkulator Komponen Aktual + Margin %</strong>.</div>
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light small">
                                <tr><th style="width:85px">Pax</th><th>Harga / Org (Rp)</th><th>Total Grup (Rp)</th><th style="width:40px"></th></tr>
                            </thead>
                            <tbody id="pkgTiersBody">
                            <?php foreach ($tiers as $ti => $tr): ?>
                                <tr class="pkg-tier-row">
                                    <td><input type="number" min="1" name="tier_pax[<?= $ti ?>]" class="form-control form-control-sm js-tr-pax text-center" value="<?= (int) $tr['pax_count'] ?>"></td>
                                    <td><input type="text" inputmode="numeric" name="tier_price_per_pax[<?= $ti ?>]" class="form-control form-control-sm js-tr-ppx js-rupiah-input text-end" value="<?= e(format_nominal((float) $tr['price_per_pax'])) ?>"></td>
                                    <td><input type="text" inputmode="numeric" name="tier_total[<?= $ti ?>]" class="form-control form-control-sm js-tr-tot js-rupiah-input text-end" value="<?= e(format_nominal((float) $tr['total_price'])) ?>"></td>
                                    <td><button type="button" class="btn btn-sm btn-outline-danger js-del-tier"><i class="bi bi-x"></i></button></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-12 col-lg-6">
                <div class="card shadow-sm border-0 h-100">
                    <div class="card-header bg-transparent fw-bold"><i class="bi bi-bar-chart-line me-1 text-info"></i>Simulasi Modal HPP vs Harga Jual (Live)</div>
                    <div class="card-body p-2">
                        <div class="table-responsive">
                            <table class="table table-sm table-striped small mb-0" id="pkgSimTbl">
                                <thead>
                                    <tr><th>Peserta</th><th class="text-end">Modal HPP</th><th class="text-end">Rincian Jual</th><th class="text-end">Harga Publik / Org</th><th class="text-end">Estimasi Profit</th></tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow-sm border-0 mb-3">
            <div class="card-header bg-transparent fw-bold">Itinerary, Syarat &amp; Catatan</div>
            <div class="card-body row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Itinerary / Rundown</label>
                    <textarea name="itinerary" rows="5" class="form-control form-control-sm"><?= e((string) ($pkg['itinerary'] ?? '')) ?></textarea>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Syarat &amp; Ketentuan Voucher</label>
                    <textarea name="terms" rows="5" class="form-control form-control-sm"><?= e((string) ($pkg['terms'] ?? '')) ?></textarea>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-end gap-2 mb-4 pb-2">
            <a href="index.php" class="btn btn-outline-secondary">Batal</a>
            <button type="submit" class="btn btn-primary px-4"><i class="bi bi-save me-1"></i>Simpan Paket Wisata</button>
        </div>
    </form>
</main>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
<script>
(function () {
  var itemsBody = document.getElementById('pkgItemsBody');
  var tiersBody = document.getElementById('pkgTiersBody');
  var simBody   = document.querySelector('#pkgSimTbl tbody');
  var itemSeq   = itemsBody.querySelectorAll('tr').length + 10;
  var tierSeq   = tiersBody.querySelectorAll('tr').length + 10;
  var partnerOptsHtml = '<option value="">— Internal / Umum —</option>' + <?php
      $pOpts = '';
      foreach ($partners as $pr) {
          $pOpts .= '<option value="' . (int) $pr['id'] . '">' . e((string) $pr['name']) . '</option>';
      }
      echo json_encode($pOpts, JSON_UNESCAPED_UNICODE);
  ?>;

  function fmtRp(n) {
    return 'Rp ' + Math.round(Number(n || 0)).toLocaleString('id-ID');
  }
  function parseRp(v) {
    return window.parseRupiah ? window.parseRupiah(v) : (Number(String(v || '0').replace(/[^0-9]/g, '')) || 0);
  }
  function fmtInputRp(n) {
    var num = Math.max(0, Math.round(Number(n || 0)));
    return window.formatRupiah ? window.formatRupiah(num) : String(num);
  }

  function calcActualForPax(pax) {
    var costSum = 0, sellSum = 0;
    itemsBody.querySelectorAll('tr.pkg-item-row').forEach(function (tr) {
      var cat  = tr.querySelector('.js-it-cat').value;
      if (cat === 'exclude') return;
      var def  = tr.querySelector('.js-it-def').checked;
      if (cat !== 'wajib' && !def) return;
      var minP = tr.querySelector('.js-it-min').value;
      var maxP = tr.querySelector('.js-it-max').value;
      if (minP && pax < Number(minP)) return;
      if (maxP && pax > Number(maxP)) return;
      var calc = tr.querySelector('.js-it-calc').value;
      var qty  = calc === 'per_group' ? 1 : pax;
      costSum += parseRp(tr.querySelector('.js-it-cost').value) * qty;
      sellSum += parseRp(tr.querySelector('.js-it-sell').value) * qty;
    });
    return { cost: costSum, sell: sellSum };
  }

  function renderSimulation() {
    var margin = Number(document.getElementById('pkgMarginPct').value || 0);
    var step   = Math.max(1, parseRp(document.getElementById('pkgRoundStep').value) || 5000);
    var tierMap = {};
    tiersBody.querySelectorAll('tr.pkg-tier-row').forEach(function (tr) {
      var px  = Number(tr.querySelector('.js-tr-pax').value || 0);
      var tot = parseRp(tr.querySelector('.js-tr-tot').value);
      if (px > 0 && tot > 0) tierMap[px] = tot;
    });
    var samplePaxes = [2, 3, 4, 6, 8, 10, 12, 15];
    var h = '';
    samplePaxes.forEach(function (px) {
      var r = calcActualForPax(px);
      var sellPubTot = tierMap[px] || (Math.ceil((r.sell * (1 + margin / 100)) / step) * step);
      var profit = sellPubTot - r.cost;
      var isTier = Boolean(tierMap[px]);
      h += '<tr>'
        + '<td><strong>' + px + ' Pax</strong> ' + (isTier ? '<span class="badge bg-warning-subtle text-warning-emphasis border">Tier</span>' : '<span class="badge bg-info-subtle text-info-emphasis border">Aktual</span>') + '</td>'
        + '<td class="text-end">' + fmtRp(r.cost) + '</td>'
        + '<td class="text-end text-muted">' + fmtRp(r.sell) + '</td>'
        + '<td class="text-end fw-semibold">' + fmtRp(sellPubTot / px) + '</td>'
        + '<td class="text-end fw-bold ' + (profit >= 0 ? 'text-success' : 'text-danger') + '">' + fmtRp(profit) + '</td>'
        + '</tr>';
    });
    simBody.innerHTML = h;
  }

  document.getElementById('btnAddItemRow').addEventListener('click', function () {
    var k = itemSeq++;
    var tr = document.createElement('tr');
    tr.className = 'pkg-item-row';
    tr.innerHTML = '<td><input type="text" name="item_name[' + k + ']" class="form-control form-control-sm mb-1" placeholder="Nama fasilitas"><input type="text" name="item_name_en[' + k + ']" class="form-control form-control-sm text-muted" placeholder="English (opsional)"></td>'
      + '<td><select name="item_category[' + k + ']" class="form-select form-select-sm js-it-cat"><option value="wajib">Wajib</option><option value="optional">Optional</option><option value="addon">Add-On</option><option value="exclude">Exclude</option></select></td>'
      + '<td><select name="item_calc[' + k + ']" class="form-select form-select-sm js-it-calc"><option value="per_pax">Per Pax</option><option value="per_group">Per Grup</option></select></td>'
      + '<td><input type="number" min="1" name="item_min_pax[' + k + ']" class="form-control form-control-sm js-it-min text-center" placeholder="1"></td>'
      + '<td><input type="number" min="1" name="item_max_pax[' + k + ']" class="form-control form-control-sm js-it-max text-center" placeholder="∞"></td>'
      + '<td><select name="item_partner_id[' + k + ']" class="form-select form-select-sm">' + partnerOptsHtml + '</select></td>'
      + '<td><input type="text" inputmode="numeric" name="item_cost[' + k + ']" class="form-control form-control-sm js-it-cost js-rupiah-input text-end" value="0"></td>'
      + '<td><input type="text" inputmode="numeric" name="item_sell[' + k + ']" class="form-control form-control-sm js-it-sell js-rupiah-input text-end" value="0"></td>'
      + '<td class="text-center"><input type="checkbox" name="item_default[' + k + ']" value="1" class="form-check-input js-it-def" checked></td>'
      + '<td><button type="button" class="btn btn-sm btn-outline-danger js-del-row"><i class="bi bi-x"></i></button></td>';
    itemsBody.appendChild(tr);
    renderSimulation();
  });

  function addTierRow(px, ppx, tot) {
    var k = tierSeq++;
    var tr = document.createElement('tr');
    tr.className = 'pkg-tier-row';
    tr.innerHTML = '<td><input type="number" min="1" name="tier_pax[' + k + ']" class="form-control form-control-sm js-tr-pax text-center" value="' + (px || '') + '"></td>'
      + '<td><input type="text" inputmode="numeric" name="tier_price_per_pax[' + k + ']" class="form-control form-control-sm js-tr-ppx js-rupiah-input text-end" value="' + fmtInputRp(ppx || 0) + '"></td>'
      + '<td><input type="text" inputmode="numeric" name="tier_total[' + k + ']" class="form-control form-control-sm js-tr-tot js-rupiah-input text-end" value="' + fmtInputRp(tot || 0) + '"></td>'
      + '<td><button type="button" class="btn btn-sm btn-outline-danger js-del-tier"><i class="bi bi-x"></i></button></td>';
    tiersBody.appendChild(tr);
  }
  document.getElementById('btnAddTierRow').addEventListener('click', function () { addTierRow('', 0, 0); });

  document.getElementById('btnAutoFillTiers').addEventListener('click', function () {
    var margin = Number(document.getElementById('pkgMarginPct').value || 10);
    var step   = Math.max(1, parseRp(document.getElementById('pkgRoundStep').value) || 5000);
    tiersBody.innerHTML = '';
    [2, 4, 6, 8, 10, 12].forEach(function (px) {
      var r = calcActualForPax(px);
      var tot = Math.ceil((r.sell * (1 + margin / 100)) / step) * step;
      var ppx = Math.round(tot / px);
      addTierRow(px, ppx, ppx * px);
    });
    renderSimulation();
  });

  document.getElementById('tourPkgForm').addEventListener('input', function (e) {
    var row = e.target.closest('tr.pkg-tier-row');
    if (row) {
      var px = Math.max(1, Number(row.querySelector('.js-tr-pax').value || 1));
      if (e.target.classList.contains('js-tr-ppx')) {
        row.querySelector('.js-tr-tot').value = fmtInputRp(parseRp(e.target.value) * px);
      } else if (e.target.classList.contains('js-tr-tot')) {
        row.querySelector('.js-tr-ppx').value = fmtInputRp(Math.round(parseRp(e.target.value) / px));
      } else if (e.target.classList.contains('js-tr-pax')) {
        var curPpx = parseRp(row.querySelector('.js-tr-ppx').value);
        if (curPpx > 0) row.querySelector('.js-tr-tot').value = fmtInputRp(curPpx * px);
      }
    }
    renderSimulation();
  });
  document.getElementById('tourPkgForm').addEventListener('click', function (e) {
    var delR = e.target.closest('.js-del-row');
    if (delR) { delR.closest('tr').remove(); renderSimulation(); return; }
    var delT = e.target.closest('.js-del-tier');
    if (delT) { delT.closest('tr').remove(); renderSimulation(); }
  });

  var tripModeSel = document.getElementById('pkgTripMode');
  function syncModeUi() {
    document.getElementById('pkgOpenPriceWrap').classList.toggle('d-none', tripModeSel.value !== 'open_trip');
  }
  tripModeSel.addEventListener('change', syncModeUi);
  syncModeUi();
  renderSimulation();
})();
</script>
