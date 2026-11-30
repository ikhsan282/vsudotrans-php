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
    'rounding_step'      => 1000,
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $user = (string) ($_SESSION['username'] ?? 'admin');
    $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
    $name = trim((string) ($_POST['name'] ?? ''));
    $nameEn = trim((string) ($_POST['name_en'] ?? ''));
    $tripMode = in_array($_POST['trip_mode'] ?? 'private', ['private', 'open_trip'], true) ? (string) $_POST['trip_mode'] : 'private';
    $transMode = 'partner_only';
    $dest = trim((string) ($_POST['destination'] ?? ''));
    $meet = trim((string) ($_POST['meeting_point'] ?? ''));
    $days = max(1, (int) ($_POST['duration_days'] ?? 1));
    $nights = max(0, (int) ($_POST['duration_nights'] ?? 0));
    $marginPct = max(0.0, (float) ($_POST['default_margin_pct'] ?? 10));
    $roundStep = max(1, (int) round(parse_rupiah_input($_POST['rounding_step'] ?? 1000)));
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
                    'sssssssiididiisssisii',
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
                    'isssssssiididiisssis',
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
            $iSteps = (array) ($_POST['item_pax_step'] ?? []);
            $iCosts = (array) ($_POST['item_cost'] ?? []);
            $iSells = (array) ($_POST['item_sell'] ?? []);
            $iDefs = (array) ($_POST['item_default'] ?? []);
            $iVars = (array) ($_POST['item_variants'] ?? []);

            $insI = $db->prepare('INSERT INTO tour_package_items
                (package_id, company_id, sort_order, name, name_en, category, calc_type, min_pax, max_pax, pax_step, partner_id, cost_price, sell_price, default_selected, variant_options)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $sortIdx = 0;
            foreach ($iNames as $k => $rawNm) {
                $nm = trim((string) $rawNm);
                if ($nm === '') {
                    continue;
                }
                $sortIdx++;
                $nmEn = trim((string) ($iNameEns[$k] ?? ''));
                $cat  = in_array($iCats[$k] ?? 'wajib', ['wajib', 'optional', 'addon', 'exclude'], true) ? (string) $iCats[$k] : 'wajib';
                $calc = in_array($iCalcs[$k] ?? 'per_pax', ['per_pax', 'per_group', 'per_unit'], true) ? (string) $iCalcs[$k] : 'per_pax';
                $minI = trim((string) ($iMins[$k] ?? '')) !== '' ? max(1, (int) $iMins[$k]) : null;
                $maxI = trim((string) ($iMaxs[$k] ?? '')) !== '' ? max(1, (int) $iMaxs[$k]) : null;
                $stepI = ($calc !== 'per_pax' && trim((string) ($iSteps[$k] ?? '')) !== '') ? max(1, (int) $iSteps[$k]) : null;
                $prtI = null;
                $costV = parse_rupiah_input($iCosts[$k] ?? 0);
                $sellV = parse_rupiah_input($iSells[$k] ?? 0);
                $defV  = $cat === 'wajib' ? 1 : ($cat === 'exclude' ? 0 : (!empty($iDefs[$k]) ? 1 : 0));
                $parsedVars = tour_parse_item_variants((string) ($iVars[$k] ?? ''));
                $varJson = null;
                if ($parsedVars) {
                    $varJson = json_encode($parsedVars, JSON_UNESCAPED_UNICODE);
                    foreach ($parsedVars as $pv) {
                        if (!empty($pv['is_default'])) {
                            if ((float) $pv['cost_price'] > 0) $costV = (float) $pv['cost_price'];
                            if ((float) $pv['sell_price'] > 0) $sellV = (float) $pv['sell_price'];
                            break;
                        }
                    }
                }
                $insI->bind_param('iiissssiiiiddis', $pkgId, $cid, $sortIdx, $nm, $nmEn, $cat, $calc, $minI, $maxI, $stepI, $prtI, $costV, $sellV, $defV, $varJson);
                $insI->execute();
            }
            $insI->close();

            // Simpan tabel harga tier hasil simulasi live (Private Trip)
            $db->query("DELETE FROM tour_package_tiers WHERE package_id = {$pkgId} AND company_id = {$cid}");
            if ($tripMode === 'private') {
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
                    if ($ppx > 0) {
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
            }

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

                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold">Jenis Trip *</label>
                        <select name="trip_mode" id="pkgTripMode" class="form-select form-select-sm">
                            <?php foreach (tour_trip_modes() as $k => $lbl): ?>
                                <option value="<?= e($k) ?>" <?= ($pkg['trip_mode'] ?? 'private') === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold">Destinasi</label>
                        <input type="text" name="destination" class="form-control form-control-sm" value="<?= e((string) ($pkg['destination'] ?? '')) ?>" placeholder="Pulau Pari, Kepulauan Seribu">
                    </div>
                    <div class="col-12 col-md-4">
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
                        <label class="form-label small fw-semibold">Margin Profit (%)</label>
                        <input type="number" step="0.5" min="0" name="default_margin_pct" id="pkgMarginPct" class="form-control form-control-sm" value="<?= e((string) $pkg['default_margin_pct']) ?>">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small fw-semibold">Pembulatan (Rp)</label>
                        <input type="text" inputmode="numeric" name="rounding_step" id="pkgRoundStep" class="form-control form-control-sm js-rupiah-input text-end" value="<?= e(format_nominal((float) $pkg['rounding_step'])) ?>">
                    </div>
                    <div class="col-6 col-md-2" id="pkgOpenPriceWrap">
                        <label class="form-label small fw-semibold">Harga Open Trip / Pax</label>
                        <input type="text" inputmode="numeric" name="open_trip_price" id="pkgOpenPrice" class="form-control form-control-sm js-rupiah-input text-end" value="<?= e(format_nominal((float) $pkg['open_trip_price'])) ?>">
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
                    <span class="fw-bold"><i class="bi bi-list-check me-1 text-success"></i>Komponen Biaya &amp; Modal (HPP)</span>
                    <div class="text-muted" style="font-size:.75rem">Wajib: masuk paket &bull; Optional: default aktif &bull; Add-On: ekstra &bull; Exclude: bayar di lokasi &bull; Kelipatan/Kapasitas: <em>Per Grup</em> (+1 tiap kelipatan X pax) / <em>Per Kapasitas</em> (maks X org/unit, mis. 18 &rarr; 19–36 org jadi 2)</div>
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
                                <th style="width:72px;min-width:72px" class="text-center" title="Khusus Per Grup: tiap kelipatan X pax qty otomatis bertambah +1">Kelipatan</th>
                                <th style="width:110px;min-width:110px" class="text-end">Modal (HPP)</th>
                                <th style="width:110px;min-width:110px" class="text-end">Tarif Jual</th>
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
                            'per_unit'  => 'Per Kapasitas',
                        ];
                        if (!$items) {
                            $items = [['name' => '', 'name_en' => '', 'category' => 'wajib', 'calc_type' => 'per_pax', 'min_pax' => 1, 'max_pax' => '', 'pax_step' => '', 'cost_price' => 0, 'sell_price' => 0, 'default_selected' => 1]];
                        }
                        foreach ($items as $idx => $it): ?>
                            <tr class="pkg-item-row">
                                <td>
                                    <input type="text" name="item_name[<?= $idx ?>]" class="form-control form-control-sm mb-1" value="<?= e((string) $it['name']) ?>" placeholder="Nama fasilitas">
                                    <input type="text" name="item_name_en[<?= $idx ?>]" class="form-control form-control-sm text-muted mb-1" value="<?= e((string) ($it['name_en'] ?? '')) ?>" placeholder="English (opsional)">
                                    <input type="text" name="item_variants[<?= $idx ?>]" class="form-control form-control-sm text-primary" value="<?= e(tour_format_item_variants_text($it['variant_options'] ?? null)) ?>" placeholder="Varian (opsional): Traditional:75000, Dishub:50000, Premium SpeedBoat:200000" title="Format: NamaVarian:Harga atau NamaVarian:Modal:Jual (pisahkan koma)">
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
                                <td><input type="number" min="1" name="item_pax_step[<?= $idx ?>]" class="form-control form-control-sm js-it-step text-center" value="<?= e((string) ($it['pax_step'] ?? '')) ?>" placeholder="—"></td>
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

        <!-- SIMULASI MODAL HPP VS HARGA JUAL (LIVE) -->
        <?php
        $simByPax = [];
        foreach ($tiers as $tr) {
            $pxVal = (int) ($tr['pax_count'] ?? 0);
            if ($pxVal <= 0) {
                continue;
            }
            $savedPpx = (float) ($tr['price_per_pax'] ?? 0);
            $savedTot = (float) ($tr['total_price'] ?? 0);
            $simByPax[$pxVal] = [
                'pax'           => $pxVal,
                'price_per_pax' => $savedPpx,
                'total_price'   => $savedTot,
                'manual'        => $savedPpx > 0,
            ];
        }
        ksort($simByPax);
        $simRows = array_values($simByPax);
        if (!$simRows) {
            foreach ([2, 3, 4, 6, 8, 10, 12, 15] as $defPx) {
                $simRows[] = [
                    'pax'           => $defPx,
                    'price_per_pax' => 0.0,
                    'total_price'   => 0.0,
                    'manual'        => false,
                ];
            }
        }
        ?>
        <div class="card shadow-sm border-0 mb-3">
            <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <span class="fw-bold"><i class="bi bi-bar-chart-line me-1 text-info"></i>Simulasi Modal HPP vs Harga Jual (Live)</span>
                    <div class="text-muted" style="font-size:.75rem">Kolom <strong>Harga Jual / Org</strong> dapat diedit manual agar sesuai harga brosur &amp; tidak akan tertimpa saat disimpan. Klik ikon reset jika ingin menghitung ulang dari margin.</div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btnRecalcSim"><i class="bi bi-arrow-counterclockwise me-1"></i>Hitung Ulang dari Margin</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnAddSimRow"><i class="bi bi-plus-lg me-1"></i>Tambah Baris Pax</button>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-striped align-middle small mb-0" id="pkgSimTbl">
                        <thead class="table-light">
                            <tr>
                                <th style="width:120px">Peserta (Pax)</th>
                                <th class="text-end">Modal (HPP)</th>
                                <th class="text-end">Rincian Jual</th>
                                <th class="text-end" style="width:165px;min-width:145px">Harga Jual / Org</th>
                                <th class="text-end">Total Harga Grup</th>
                                <th class="text-end">Estimasi Profit</th>
                                <th style="width:78px"></th>
                            </tr>
                        </thead>
                        <tbody id="pkgSimBody">
                        <?php foreach ($simRows as $si => $sRow): ?>
                            <tr class="pkg-sim-row" data-manual="<?= !empty($sRow['manual']) ? '1' : '0' ?>">
                                <td>
                                    <div class="d-flex align-items-center gap-1">
                                        <input type="number" min="1" name="tier_pax[<?= $si ?>]" class="form-control form-control-sm js-sim-pax text-center" style="width:76px" value="<?= (int) $sRow['pax'] ?>">
                                        <span class="text-muted">pax</span>
                                    </div>
                                    <input type="hidden" name="tier_total[<?= $si ?>]" class="js-sim-hid-tot" value="<?= e((string) round((float) $sRow['total_price'])) ?>">
                                </td>
                                <td class="text-end js-sim-cost">Rp 0</td>
                                <td class="text-end text-muted js-sim-sell">Rp 0</td>
                                <td class="text-end">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text">Rp</span>
                                        <input type="text" inputmode="numeric" name="tier_price_per_pax[<?= $si ?>]" class="form-control form-control-sm js-sim-ppx-input js-rupiah-input text-end fw-semibold<?= !empty($sRow['manual']) ? ' border-primary' : '' ?>" value="<?= $sRow['price_per_pax'] > 0 ? e(format_nominal((float) $sRow['price_per_pax'])) : '' ?>" placeholder="Auto">
                                    </div>
                                </td>
                                <td class="text-end fw-semibold text-primary js-sim-tot">Rp 0</td>
                                <td class="text-end fw-bold js-sim-prof">Rp 0</td>
                                <td class="text-center">
                                    <div class="btn-group btn-group-sm">
                                        <button type="button" class="btn btn-sm btn-outline-secondary js-reset-sim" title="Hitung ulang dari margin"><i class="bi bi-arrow-counterclockwise"></i></button>
                                        <button type="button" class="btn btn-sm btn-outline-danger js-del-sim" title="Hapus baris"><i class="bi bi-x"></i></button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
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
  var itemsBody   = document.getElementById('pkgItemsBody');
  var simBody     = document.getElementById('pkgSimBody');
  var tripModeSel = document.getElementById('pkgTripMode');
  var itemSeq     = itemsBody.querySelectorAll('tr').length + 10;
  var simSeq      = simBody.querySelectorAll('tr.pkg-sim-row').length + 10;

  function fmtRp(n) {
    return 'Rp ' + Math.round(Number(n || 0)).toLocaleString('id-ID');
  }
  function fmtNum(n) {
    var rounded = Math.round(Number(n || 0));
    return window.formatRupiah ? window.formatRupiah(rounded) : rounded.toLocaleString('id-ID');
  }
  function parseRp(v) {
    return window.parseRupiah ? window.parseRupiah(v) : (Number(String(v || '0').replace(/[^0-9]/g, '')) || 0);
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
      var stepP = parseInt((tr.querySelector('.js-it-step') || {}).value || '', 10) || 0;
      var qty;
      if (calc === 'per_unit') {
        qty = stepP > 0 ? Math.ceil(pax / stepP) : 1;
      } else if (calc === 'per_group') {
        qty = stepP > 0 ? (Math.floor(pax / stepP) + 1) : 1;
      } else {
        qty = pax;
      }
      costSum += parseRp(tr.querySelector('.js-it-cost').value) * qty;
      sellSum += parseRp(tr.querySelector('.js-it-sell').value) * qty;
    });
    return { cost: costSum, sell: sellSum };
  }

  function syncStepInputs() {
    itemsBody.querySelectorAll('tr.pkg-item-row').forEach(function (tr) {
      var stepIn = tr.querySelector('.js-it-step');
      var calcEl = tr.querySelector('.js-it-calc');
      if (!stepIn || !calcEl) return;
      var hasStep = calcEl.value !== 'per_pax';
      stepIn.classList.toggle('bg-body-tertiary', !hasStep);
      stepIn.classList.toggle('text-muted', !hasStep);
    });
  }

  function renderSimulation() {
    syncStepInputs();
    var margin      = Math.max(0, Number(document.getElementById('pkgMarginPct').value || 0));
    var step        = Math.max(1, parseRp(document.getElementById('pkgRoundStep').value) || 1000);
    var isOpen      = tripModeSel.value === 'open_trip';
    var openPxEl    = document.getElementById('pkgOpenPrice');
    var openPxPrice = openPxEl ? parseRp(openPxEl.value) : 0;

    simBody.querySelectorAll('tr.pkg-sim-row').forEach(function (tr) {
      var pxInput  = tr.querySelector('.js-sim-pax');
      var px       = Math.max(1, parseInt(pxInput.value, 10) || 1);
      var r        = calcActualForPax(px);
      var ppxInput = tr.querySelector('.js-sim-ppx-input');
      var isManual = tr.dataset.manual === '1';
      var sellPubTot, perPax;

      if (isOpen && openPxPrice > 0) {
        perPax     = openPxPrice;
        sellPubTot = openPxPrice * px;
        if (ppxInput) {
          if (document.activeElement !== ppxInput) ppxInput.value = fmtNum(perPax);
          ppxInput.classList.remove('border-primary');
        }
      } else if (isManual && ppxInput) {
        perPax     = parseRp(ppxInput.value);
        sellPubTot = perPax * px;
        ppxInput.classList.add('border-primary');
      } else {
        var rawTot    = margin > 0 ? (r.sell * (1 + margin / 100)) : r.sell;
        var rawPerPax = rawTot / px;
        perPax        = (margin > 0 && step > 1) ? (Math.ceil(rawPerPax / step) * step) : Math.round(rawPerPax);
        sellPubTot    = perPax * px;
        if (ppxInput) {
          if (document.activeElement !== ppxInput) ppxInput.value = fmtNum(perPax);
          ppxInput.classList.remove('border-primary');
        }
      }

      var profit       = sellPubTot - r.cost;
      var actualMargin = sellPubTot > 0 ? ((profit / sellPubTot) * 100).toFixed(1) : '0.0';

      tr.querySelector('.js-sim-cost').textContent = fmtRp(r.cost);
      tr.querySelector('.js-sim-sell').textContent = fmtRp(r.sell);
      tr.querySelector('.js-sim-tot').textContent  = fmtRp(sellPubTot);
      var profEl = tr.querySelector('.js-sim-prof');
      profEl.textContent = fmtRp(profit) + ' (' + actualMargin + '%)';
      profEl.className   = 'text-end fw-bold js-sim-prof ' + (profit >= 0 ? 'text-success' : 'text-danger');

      tr.querySelector('.js-sim-hid-tot').value = String(Math.round(sellPubTot));
    });
  }

  document.getElementById('btnAddItemRow').addEventListener('click', function () {
    var k = itemSeq++;
    var tr = document.createElement('tr');
    tr.className = 'pkg-item-row';
    tr.innerHTML = '<td><input type="text" name="item_name[' + k + ']" class="form-control form-control-sm mb-1" placeholder="Nama fasilitas"><input type="text" name="item_name_en[' + k + ']" class="form-control form-control-sm text-muted mb-1" placeholder="English (opsional)"><input type="text" name="item_variants[' + k + ']" class="form-control form-control-sm text-primary" placeholder="Varian (opsional): Traditional:75000, Dishub:50000"></td>'
      + '<td><select name="item_category[' + k + ']" class="form-select form-select-sm js-it-cat"><option value="wajib">Wajib</option><option value="optional">Optional</option><option value="addon">Add-On</option><option value="exclude">Exclude</option></select></td>'
      + '<td><select name="item_calc[' + k + ']" class="form-select form-select-sm js-it-calc"><option value="per_pax">Per Pax</option><option value="per_group">Per Grup</option><option value="per_unit">Per Kapasitas</option></select></td>'
      + '<td><input type="number" min="1" name="item_min_pax[' + k + ']" class="form-control form-control-sm js-it-min text-center" placeholder="1"></td>'
      + '<td><input type="number" min="1" name="item_max_pax[' + k + ']" class="form-control form-control-sm js-it-max text-center" placeholder="∞"></td>'
      + '<td><input type="number" min="1" name="item_pax_step[' + k + ']" class="form-control form-control-sm js-it-step text-center" placeholder="—"></td>'
      + '<td><input type="text" inputmode="numeric" name="item_cost[' + k + ']" class="form-control form-control-sm js-it-cost js-rupiah-input text-end" value="0"></td>'
      + '<td><input type="text" inputmode="numeric" name="item_sell[' + k + ']" class="form-control form-control-sm js-it-sell js-rupiah-input text-end" value="0"></td>'
      + '<td class="text-center"><input type="checkbox" name="item_default[' + k + ']" value="1" class="form-check-input js-it-def" checked></td>'
      + '<td><button type="button" class="btn btn-sm btn-outline-danger js-del-row"><i class="bi bi-x"></i></button></td>';
    itemsBody.appendChild(tr);
    renderSimulation();
  });

  document.getElementById('btnAddSimRow').addEventListener('click', function () {
    var k = simSeq++;
    var maxPx = 1;
    simBody.querySelectorAll('.js-sim-pax').forEach(function (el) {
      var v = parseInt(el.value, 10) || 0;
      if (v > maxPx) maxPx = v;
    });
    var nextPx = maxPx + 1;
    var tr = document.createElement('tr');
    tr.className = 'pkg-sim-row';
    tr.dataset.manual = '0';
    tr.innerHTML = '<td><div class="d-flex align-items-center gap-1"><input type="number" min="1" name="tier_pax[' + k + ']" class="form-control form-control-sm js-sim-pax text-center" style="width:76px" value="' + nextPx + '"><span class="text-muted">pax</span></div>'
      + '<input type="hidden" name="tier_total[' + k + ']" class="js-sim-hid-tot" value="0"></td>'
      + '<td class="text-end js-sim-cost">Rp 0</td>'
      + '<td class="text-end text-muted js-sim-sell">Rp 0</td>'
      + '<td class="text-end"><div class="input-group input-group-sm"><span class="input-group-text">Rp</span><input type="text" inputmode="numeric" name="tier_price_per_pax[' + k + ']" class="form-control form-control-sm js-sim-ppx-input js-rupiah-input text-end fw-semibold" value="" placeholder="Auto"></div></td>'
      + '<td class="text-end fw-semibold text-primary js-sim-tot">Rp 0</td>'
      + '<td class="text-end fw-bold js-sim-prof">Rp 0</td>'
      + '<td class="text-center"><div class="btn-group btn-group-sm"><button type="button" class="btn btn-sm btn-outline-secondary js-reset-sim" title="Hitung ulang dari margin"><i class="bi bi-arrow-counterclockwise"></i></button><button type="button" class="btn btn-sm btn-outline-danger js-del-sim" title="Hapus baris"><i class="bi bi-x"></i></button></div></td>';
    simBody.appendChild(tr);
    renderSimulation();
  });

  document.getElementById('btnRecalcSim').addEventListener('click', function () {
    simBody.querySelectorAll('tr.pkg-sim-row').forEach(function (tr) {
      tr.dataset.manual = '0';
    });
    renderSimulation();
  });

  var pkgForm = document.getElementById('tourPkgForm');
  pkgForm.addEventListener('input', function (e) {
    if (e.target && e.target.classList && e.target.classList.contains('js-sim-ppx-input')) {
      var row = e.target.closest('tr.pkg-sim-row');
      if (row) row.dataset.manual = '1';
    }
    renderSimulation();
  });
  pkgForm.addEventListener('change', renderSimulation);
  pkgForm.addEventListener('click', function (e) {
    var delR = e.target.closest('.js-del-row');
    if (delR) { delR.closest('tr').remove(); renderSimulation(); return; }
    var resetS = e.target.closest('.js-reset-sim');
    if (resetS) {
      var rRow = resetS.closest('tr.pkg-sim-row');
      if (rRow) rRow.dataset.manual = '0';
      renderSimulation();
      return;
    }
    var delS = e.target.closest('.js-del-sim');
    if (delS) { delS.closest('tr').remove(); renderSimulation(); }
  });

  function syncModeUi() {
    document.getElementById('pkgOpenPriceWrap').classList.toggle('d-none', tripModeSel.value !== 'open_trip');
    renderSimulation();
  }
  tripModeSel.addEventListener('change', syncModeUi);
  syncModeUi();
})();
</script>
