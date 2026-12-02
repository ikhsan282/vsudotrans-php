<?php
/**
 * Studio Konten Promosi:
 * - Twibbon Reels / TikTok (1080x1920, PNG Transparan siap CapCut atau JPG + Foto)
 * - Rekap Rombongan IG (1080x1350, Opsi A Full-Bleed Grid 4 & Opsi B Editorial Collage)
 * - Multi-perusahaan otomatis (logo, nama, website, WA, warna ikut perusahaan aktif) + Tarik Peserta dari DB.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/azure_blob.php';
require_login();

$companies = accessible_companies();
$reqCid    = (int) ($_GET['company_id'] ?? 0);
if (is_super_admin() && $reqCid > 0) {
    $cid = $reqCid;
} else {
    $cid = (int) (active_company_id() ?? 0);
}
if ($cid <= 0 && !empty($companies)) {
    $cid = (int) $companies[0]['id'];
}
if ($cid > 0) {
    assert_company_access($cid);
}

$compRow = null;
if ($cid > 0) {
    $st = db()->prepare('SELECT id, code, name, website, phone_number, logo FROM companies WHERE id = ? LIMIT 1');
    $st->bind_param('i', $cid);
    $st->execute();
    $compRow = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
}

$compCode = strtoupper(trim((string) ($compRow['code'] ?? 'MTM')));
$compName = trim((string) ($compRow['name'] ?? APP_NAME));

// Resolve Data URI logo agar export HTML5 Canvas bebas CORS taint
$logoDataUri = '';
if (!empty($compRow['logo'])) {
    $logoDataUri = resolve_asset_data_uri((string) $compRow['logo']);
}
if ($logoDataUri === '') {
    $lowerCode = strtolower($compCode);
    $candidates = [
        "assets/brand/logo-{$lowerCode}-compact.png",
        "assets/brand/logo-{$lowerCode}.png",
        "assets/brand/logo-{$lowerCode}-square.jpg",
        'assets/brand/logo-mtm.png',
        'assets/brand/logo-vsudo-white.png',
    ];
    foreach ($candidates as $cand) {
        $logoDataUri = resolve_asset_data_uri($cand);
        if ($logoDataUri !== '') {
            break;
        }
    }
}

// Derive website, handle & format WA dari profil perusahaan
$rawWeb = trim((string) ($compRow['website'] ?? ''));
$cleanHost = '';
if ($rawWeb !== '') {
    $host = parse_url(str_contains($rawWeb, '://') ? $rawWeb : ('https://' . $rawWeb), PHP_URL_HOST) ?: $rawWeb;
    $cleanHost = strtolower(preg_replace('/^www\./i', '', trim((string) $host)));
}
if ($cleanHost === '') {
    $slugName = preg_replace('/[^a-z0-9]+/', '', strtolower($compName));
    $cleanHost = ($slugName ?: strtolower($compCode)) . '.com';
}
$handleDefault = preg_replace('/\.(com|co\.id|id|net|org|biz\.id)$/i', '', $cleanHost);
$handleDefault = preg_replace('/[^a-z0-9._-]+/', '', strtolower($handleDefault)) ?: strtolower($compCode);

$rawPhone = preg_replace('/\D+/', '', (string) ($compRow['phone_number'] ?? ''));
if (str_starts_with($rawPhone, '62')) {
    $rawPhone = '0' . substr($rawPhone, 2);
}
if ($rawPhone === '' || $rawPhone === '0210000000') {
    $waFormatted = '0822-2322-6007';
} elseif (strlen($rawPhone) >= 11) {
    $waFormatted = substr($rawPhone, 0, 4) . '-' . substr($rawPhone, 4, 4) . '-' . substr($rawPhone, 8);
} else {
    $waFormatted = $rawPhone;
}

$brandColor = match ($compCode) {
    'NTM'   => '#0f4c81',
    'LIZ'   => '#065f46',
    'GTM'   => '#1e3a8a',
    'TTM'   => '#4338ca',
    default => '#9E3F3B',
};

$lastMonTs   = strtotime('monday last week');
$defaultFrom = date('Y-m-d', $lastMonTs);
$defaultTo   = date('Y-m-d', strtotime('+6 days', $lastMonTs));

$studioConfig = [
    'company_id'    => $cid,
    'company_code'  => $compCode,
    'brand_name'    => strtoupper($compName),
    'brand_handle'  => $handleDefault,
    'brand_website' => $cleanHost,
    'brand_wa'      => $waFormatted,
    'brand_color'   => $brandColor,
    'logo_data_uri' => $logoDataUri,
    'stats_url'     => APP_URL . '/pages/marketing/content_studio_stats.php',
    'tours_url'     => APP_URL . '/pages/marketing/content_studio_tours.php',
    'presets_url'   => APP_URL . '/pages/marketing/content_studio_presets.php',
    'csrf_token'    => csrf_token(),
];

$active = 'content_studio';
$title  = 'Studio Konten';
require __DIR__ . '/../../includes/header.php';
$cssVer = (int) @filemtime(__DIR__ . '/../../assets/css/content_studio.css');
$jsVer  = (int) @filemtime(__DIR__ . '/../../assets/js/content_studio.js');
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,600;1,600;1,700&family=Great+Vibes&family=Playfair+Display:ital,wght@0,700;0,800;0,900;1,700&display=swap" rel="stylesheet">
<link href="<?= e(APP_URL) ?>/assets/css/content_studio.css?v=<?= $cssVer ?>" rel="stylesheet">

<main class="p-2 p-md-3 w-100 flex-grow-1 min-w-0">
    <!-- Toolbar -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="cs-mode-pills" role="tablist">
                <button type="button" class="cs-mode-btn active" data-cs-mode="twibbon">
                    <i class="bi bi-film"></i><span>Twibbon Reels / TikTok (9:16)</span>
                </button>
                <button type="button" class="cs-mode-btn" data-cs-mode="rekap">
                    <i class="bi bi-grid-1x2-fill"></i><span>Rekap Rombongan IG (4:5)</span>
                </button>
                <button type="button" class="cs-mode-btn" data-cs-mode="schedule">
                    <i class="bi bi-calendar2-week"></i><span>Poster Jadwal / Promo (4:5)</span>
                </button>
            </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if (is_super_admin() && count($companies) > 1): ?>
                <select id="csCompanySelect" class="form-select form-select-sm" style="width:auto;min-width:190px;" aria-label="Pilih Perusahaan Brand">
                    <?php foreach ($companies as $c): ?>
                        <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $cid ? 'selected' : '' ?>>
                            <?= e($c['code'] . ' - ' . $c['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button type="button" id="btnResetStudio" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-counterclockwise me-1"></i>Reset Default
            </button>
        </div>
    </div>

    <div class="cs-shell">
        <!-- KOLOM KIRI: KONTROL -->
        <div class="d-flex flex-column gap-3 min-w-0">
            <!-- BAR PRESET TERSIMPAN DI DATABASE -->
            <div class="cs-card py-2 px-3" id="csDbPresetBar">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="small fw-bold text-nowrap"><i class="bi bi-bookmark-star me-1 text-primary"></i>Preset Tersimpan:</span>
                    <select id="csPresetSelect" class="form-select form-select-sm flex-grow-1" style="min-width:150px;max-width:240px;">
                        <option value="">-- Pilih Preset DB --</option>
                    </select>
                    <button type="button" id="btnLoadDbPreset" class="btn btn-outline-primary btn-sm">Muat</button>
                    <button type="button" id="btnDelDbPreset" class="btn btn-outline-danger btn-sm" title="Hapus Preset Terpilih"><i class="bi bi-trash"></i></button>
                    <div class="input-group input-group-sm flex-grow-1" style="min-width:190px;max-width:280px;">
                        <input type="text" id="csPresetName" class="form-control" maxlength="100" placeholder="Nama preset baru...">
                        <button type="button" id="btnSaveDbPreset" class="btn btn-primary">Simpan</button>
                    </div>
                </div>
                <div id="csPresetMsg" class="cs-hint mt-1 d-none"></div>
            </div>

            <!-- PANEL KONTROL TWIBBON -->
            <div id="csTwibbonControls" class="d-flex flex-column gap-3">
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>1. Pilih Preset Twibbon (9:16 Reels / TikTok)</span>
                    </div>
                    <div class="cs-preset-grid">
                        <button type="button" class="cs-preset-btn active" data-tw-preset="open_trip">
                            <div class="cs-preset-title">Open Trip (Pulau Pari)</div>
                            <div class="cs-preset-sub">Ocean dark • Garis meta + Harga emas</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="private_trip">
                            <div class="cs-preset-title">Private &amp; Gathering</div>
                            <div class="cs-preset-sub">Bebas pilih tanggal • Mulai 390K</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="english">
                            <div class="cs-preset-title">International / English</div>
                            <div class="cs-preset-sub">Jakarta Island Escape • IDR 390K/pax</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="travel">
                            <div class="cs-preset-title">Travel Antar Kota</div>
                            <div class="cs-preset-sub">24 Jam Door to Door • Pill rute + WA bawah</div>
                        </button>
                    </div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>2. Foto Background (Opsional — Kosong = Transparan)</span>
                        <button type="button" id="twBgClearBtn" class="btn btn-link btn-sm p-0 text-danger text-decoration-none d-none">
                            Hapus Foto
                        </button>
                    </div>
                    <div class="row g-2 align-items-center">
                        <div class="col-12">
                            <input type="file" id="twBgFile" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp">
                            <div class="cs-hint mt-1">Kosongkan bila ingin download <strong>PNG Transparan</strong> untuk ditempel di atas video CapCut / Reels.</div>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-0">Fokus Vertikal</label>
                            <input type="range" id="twFocusY" class="form-range" min="0" max="100" value="50">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold mb-0">Zoom Foto</label>
                            <input type="range" id="twZoom" class="form-range" min="100" max="180" value="100">
                        </div>
                    </div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>3. Edit Teks &amp; Gaya Overlay</span>
                    </div>
                    <div class="row g-2">
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Tema Scrim Atas</label>
                            <select id="twScrimTheme" class="form-select form-select-sm">
                                <option value="ocean">Ocean Dark</option>
                                <option value="red">Crimson / Marun</option>
                                <option value="emerald">Emerald Hijau</option>
                                <option value="midnight">Midnight Navy</option>
                            </select>
                        </div>
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Posisi Teks</label>
                            <select id="twPosition" class="form-select form-select-sm">
                                <option value="top">V2-Atas (Safe Reels)</option>
                                <option value="center">Tengah (Center)</option>
                            </select>
                        </div>
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Logo Brand</label>
                            <select id="twLogoMode" class="form-select form-select-sm">
                                <option value="white">Putih (Monokrom)</option>
                                <option value="original">Warna Asli</option>
                                <option value="hide">Sembunyikan</option>
                            </select>
                        </div>

                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Watermark Atas</label>
                            <input type="text" id="twWatermark" class="form-control form-control-sm" maxlength="40">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Teks Script Emas</label>
                            <input type="text" id="twScriptTop" class="form-control form-control-sm" maxlength="50">
                        </div>

                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Judul Utama (Bisa Enter 2 Baris)</label>
                            <textarea id="twHeadline" class="form-control form-control-sm" rows="2" maxlength="80"></textarea>
                        </div>

                        <div class="col-12 col-sm-5">
                            <label class="form-label small fw-semibold mb-1">Model Sub-baris</label>
                            <select id="twSubMode" class="form-select form-select-sm">
                                <option value="price">Garis + Harga Emas</option>
                                <option value="pill">Pill Badge Rute</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-7">
                            <label id="twMetaLabel" class="form-label small fw-semibold mb-1">Meta / Durasi (di tengah garis)</label>
                            <input type="text" id="twMetaText" class="form-control form-control-sm" maxlength="60">
                        </div>

                        <div id="twPriceFields" class="col-12">
                            <div class="row g-2">
                                <div class="col-7">
                                    <label class="form-label small fw-semibold mb-1">Teks Harga Emas</label>
                                    <input type="text" id="twPriceText" class="form-control form-control-sm" maxlength="30">
                                </div>
                                <div class="col-5">
                                    <label class="form-label small fw-semibold mb-1">Satuan</label>
                                    <input type="text" id="twPriceUnit" class="form-control form-control-sm" maxlength="20">
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Caption Penjelas</label>
                            <input type="text" id="twSubCaption" class="form-control form-control-sm" maxlength="100">
                        </div>

                        <div class="col-12 col-sm-8">
                            <label class="form-label small fw-semibold mb-1">Tag Bawah / CTA WA (Opsional)</label>
                            <input type="text" id="twBotTag" class="form-control form-control-sm" maxlength="80" placeholder="Kosongkan jika tidak perlu footer">
                        </div>
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Warna Pill</label>
                            <input type="color" id="twPillColor" class="form-control form-control-sm form-control-color w-100">
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch mt-1">
                                <input class="form-check-input" type="checkbox" id="twHasBotScrim">
                                <label class="form-check-label small" for="twHasBotScrim">Aktifkan gradasi gelap di area bawah</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- PANEL KONTROL REKAP IG 4:5 -->
            <div id="csRekapControls" class="d-flex flex-column gap-3 d-none">
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>1. Pilih Layout Rekap IG (4:5 Feed)</span>
                    </div>
                    <div class="cs-preset-grid">
                        <button type="button" class="cs-preset-btn active" data-rk-layout="opsi_a">
                            <div class="cs-preset-title">Opsi A • Full-Bleed + 4 Grid</div>
                            <div class="cs-preset-sub">Hero full-bleed atas + 4 foto + footer bar</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-rk-layout="opsi_b">
                            <div class="cs-preset-title">Opsi B • Editorial Collage</div>
                            <div class="cs-preset-sub">Kertas cream hangat + 1 hero + 3 grid mozaik</div>
                        </button>
                    </div>
                </div>

                <!-- Tarik Statistik Peserta Langsung dari DB -->
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>2. Tarik Jumlah Peserta dari Data Booking</span>
                    </div>
                    <div class="cs-stats-box">
                        <div class="d-flex flex-wrap gap-1 mb-2">
                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" data-stats-preset="last_week">Minggu Lalu</button>
                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" data-stats-preset="this_month">Bulan Ini</button>
                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" data-stats-preset="last_30">30 Hari Terakhir</button>
                        </div>
                        <div class="row g-2 align-items-end">
                            <div class="col-6 col-sm-3">
                                <label class="form-label small fw-semibold mb-1">Dari</label>
                                <input type="date" id="csStatsFrom" class="form-control form-control-sm" value="<?= e($defaultFrom) ?>">
                            </div>
                            <div class="col-6 col-sm-3">
                                <label class="form-label small fw-semibold mb-1">Sampai</label>
                                <input type="date" id="csStatsTo" class="form-control form-control-sm" value="<?= e($defaultTo) ?>">
                            </div>
                            <div class="col-7 col-sm-3">
                                <label class="form-label small fw-semibold mb-1">Sumber</label>
                                <select id="csStatsSource" class="form-select form-select-sm">
                                    <option value="all">Semua Layanan</option>
                                    <option value="tour">Paket Wisata</option>
                                    <option value="travel">Travel</option>
                                    <option value="rental">Rental</option>
                                </select>
                            </div>
                            <div class="col-5 col-sm-3">
                                <button type="button" id="btnFetchStats" class="btn btn-primary btn-sm w-100">
                                    <i class="bi bi-cloud-download me-1"></i>Tarik Data
                                </button>
                            </div>
                        </div>
                        <div id="csStatsResult" class="small text-primary-emphasis mt-2 d-none"></div>
                    </div>
                </div>

                <!-- Upload Foto Slot -->
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>3. Upload Foto Rombongan (Maks 5 Foto)</span>
                        <label class="btn btn-outline-primary btn-sm py-0 px-2 mb-0" style="cursor:pointer;">
                            <i class="bi bi-images me-1"></i>Upload Banyak Sekaligus
                            <input type="file" id="rkBulkFiles" class="d-none" accept="image/jpeg,image/png,image/webp" multiple>
                        </label>
                    </div>

                    <div class="cs-photo-slots">
                        <?php
                        $slotLabels = [
                            0 => ['Hero Utama', 'Foto pantai / armada lebar'],
                            1 => ['Foto Grid 1', 'Opsi B: Foto Kiri Tinggi'],
                            2 => ['Foto Grid 2', 'Opsi B: Kanan Atas'],
                            3 => ['Foto Grid 3', 'Opsi B: Kanan Bawah'],
                            4 => ['Foto Grid 4', 'Khusus Opsi A (Grid ke-4)'],
                        ];
                        foreach ($slotLabels as $idx => [$sTitle, $sSub]):
                        ?>
                            <div class="cs-slot-card<?= $idx === 0 ? ' border-primary-subtle' : '' ?>" id="csSlotCard<?= $idx ?>">
                                <div class="cs-slot-head">
                                    <div class="cs-slot-thumb" id="rkThumb<?= $idx ?>"><i class="bi bi-image"></i></div>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="small fw-bold text-truncate"><?= e($sTitle) ?></div>
                                        <div class="cs-hint text-truncate"><?= e($sSub) ?></div>
                                    </div>
                                    <button type="button" id="rkClear<?= $idx ?>" class="btn btn-outline-danger btn-sm py-0 px-1 d-none" title="Hapus foto">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                </div>
                                <input type="file" id="rkFile<?= $idx ?>" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="cs-hint flex-shrink-0">Fokus Y</span>
                                    <input type="range" id="rkFocus<?= $idx ?>" class="form-range" min="0" max="100" value="50">
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Teks & Warna Rekap -->
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>4. Edit Teks, Brand &amp; Warna Footer</span>
                    </div>
                    <div class="row g-2">
                        <div class="col-4 col-sm-3">
                            <label class="form-label small fw-semibold mb-1">Angka Besar</label>
                            <input type="text" id="rkBigNum" class="form-control form-control-sm fw-bold" maxlength="12">
                        </div>
                        <div class="col-4 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Satuan</label>
                            <input type="text" id="rkUnitWord" class="form-control form-control-sm" maxlength="20">
                        </div>
                        <div class="col-4 col-sm-5">
                            <label class="form-label small fw-semibold mb-1">Badge Periode</label>
                            <input type="text" id="rkWeekBadge" class="form-control form-control-sm" maxlength="30">
                        </div>

                        <div id="rkOpsiBOnlyFields" class="col-12 d-none">
                            <label class="form-label small fw-semibold mb-1">Eyebrow Atas (Khusus Opsi B)</label>
                            <input type="text" id="rkEyebrow" class="form-control form-control-sm" maxlength="50">
                        </div>

                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Subjudul Trip</label>
                            <input type="text" id="rkTripSub" class="form-control form-control-sm" maxlength="60">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Tag Lokasi di Foto Hero</label>
                            <input type="text" id="rkLocationTag" class="form-control form-control-sm" maxlength="60">
                        </div>

                        <div id="rkOpsiAOnlyFields" class="col-12">
                            <div class="row g-2">
                                <div class="col-12 col-sm-6">
                                    <label class="form-label small fw-semibold mb-1">Nama Footer</label>
                                    <input type="text" id="rkFooterName" class="form-control form-control-sm" maxlength="60">
                                </div>
                                <div class="col-12 col-sm-6">
                                    <label class="form-label small fw-semibold mb-1">Layanan Footer</label>
                                    <input type="text" id="rkFooterSub" class="form-control form-control-sm" maxlength="70">
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Teks Ajakan (CTA)</label>
                            <input type="text" id="rkFooterCta" class="form-control form-control-sm" maxlength="50">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">IG / Website</label>
                            <input type="text" id="rkFooterSocial" class="form-control form-control-sm" maxlength="70">
                        </div>

                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Warna Brand / Footer</label>
                            <div class="cs-swatch-row">
                                <input type="color" id="rkBrandColor" class="form-control form-control-sm form-control-color" style="width:46px;height:32px;">
                                <button type="button" class="cs-swatch-btn" style="background:#9E3F3B;" data-brand-swatch="#9E3F3B" title="Maura Red"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#065f46;" data-brand-swatch="#065f46" title="Emerald Hijau"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#0f4c81;" data-brand-swatch="#0f4c81" title="Ocean Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#1e293b;" data-brand-swatch="#1e293b" title="Midnight"></button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- PANEL KONTROL POSTER JADWAL & PROMO PAKET (4:5) -->
            <div id="csScheduleControls" class="d-flex flex-column gap-3 d-none">
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>1. Tarik dari Katalog &amp; Jadwal Paket Wisata</span>
                    </div>
                    <div class="cs-stats-box">
                        <div class="row g-2 align-items-end">
                            <div class="col-12 col-sm-8">
                                <label class="form-label small fw-semibold mb-1">Pilih Paket Wisata</label>
                                <select id="scPkgSelect" class="form-select form-select-sm">
                                    <option value="">Memuat paket wisata...</option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-4">
                                <button type="button" id="btnFetchTours" class="btn btn-primary btn-sm w-100">
                                    <i class="bi bi-calendar2-check me-1"></i>Tarik Jadwal / Harga
                                </button>
                            </div>
                        </div>
                        <div id="scToursInfo" class="small text-primary-emphasis mt-2 d-none"></div>
                    </div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>2. Foto Hero Background (Opsional)</span>
                        <button type="button" id="scBgClearBtn" class="btn btn-link btn-sm p-0 text-danger text-decoration-none d-none">Hapus Foto</button>
                    </div>
                    <div class="row g-2 align-items-center">
                        <div class="col-12 col-sm-7">
                            <input type="file" id="scBgFile" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp">
                        </div>
                        <div class="col-12 col-sm-5">
                            <div class="d-flex align-items-center gap-2">
                                <span class="cs-hint flex-shrink-0">Fokus Y</span>
                                <input type="range" id="scFocusY" class="form-range" min="0" max="100" value="55">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>3. Edit Isi Poster Jadwal / Daftar Harga</span>
                    </div>
                    <div class="row g-2">
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Badge Atas</label>
                            <input type="text" id="scBadge" class="form-control form-control-sm" maxlength="32">
                        </div>
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Script Emas</label>
                            <input type="text" id="scScriptTop" class="form-control form-control-sm" maxlength="40">
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Durasi / Subjudul</label>
                            <input type="text" id="scDuration" class="form-control form-control-sm" maxlength="40">
                        </div>
                        <div class="col-12 col-sm-7">
                            <label class="form-label small fw-semibold mb-1">Judul Destinasi / Paket</label>
                            <input type="text" id="scTitle" class="form-control form-control-sm fw-bold" maxlength="60">
                        </div>
                        <div class="col-12 col-sm-5">
                            <label class="form-label small fw-semibold mb-1">Harga Headline</label>
                            <input type="text" id="scPriceLine" class="form-control form-control-sm fw-bold" maxlength="35">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Daftar Baris Jadwal / Tier Harga <span class="cs-hint fw-normal">(Format: <code>Tanggal/Pax | Harga | Keterangan</code>, maks 6 baris)</span></label>
                            <textarea id="scRows" class="form-control form-control-sm font-monospace" rows="5" placeholder="05–06 Des 2026 | Rp 420K | Sisa 48 seat"></textarea>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Meeting Point / Lokasi</label>
                            <input type="text" id="scMeetingPoint" class="form-control form-control-sm" maxlength="80">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Include / Fasilitas Singkat</label>
                            <input type="text" id="scFacilities" class="form-control form-control-sm" maxlength="90">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Ajakan Booking (Footer)</label>
                            <input type="text" id="scFooterCta" class="form-control form-control-sm" maxlength="60">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">WA / IG / Website</label>
                            <input type="text" id="scFooterSocial" class="form-control form-control-sm" maxlength="70">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Warna Brand Poster</label>
                            <div class="cs-swatch-row">
                                <input type="color" id="scBrandColor" class="form-control form-control-sm form-control-color" style="width:46px;height:32px;">
                                <button type="button" class="cs-swatch-btn" style="background:#9E3F3B;" data-brand-swatch="#9E3F3B" title="Maura Red"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#065f46;" data-brand-swatch="#065f46" title="Emerald Hijau"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#0f4c81;" data-brand-swatch="#0f4c81" title="Ocean Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#1e293b;" data-brand-swatch="#1e293b" title="Midnight"></button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- KOLOM KANAN: LIVE PREVIEW + TOMBOL EXPORT -->
        <div class="cs-preview-sticky">
            <div class="cs-card">
                <div class="cs-section-title">
                    <span><i class="bi bi-eye me-1"></i>Preview Live</span>
                    <span id="csResolutionBadge" class="badge text-bg-light border">1080 × 1920 px</span>
                </div>

                <div class="cs-stage-wrap mb-3">
                    <canvas id="csCanvas" class="cs-canvas" width="1080" height="1920"></canvas>
                </div>

                <!-- Export Buttons: Twibbon -->
                <div id="csExportTwibbonWrap" class="d-grid gap-2">
                    <button type="button" id="btnDlTwibbonPng" class="btn btn-primary fw-semibold">
                        <i class="bi bi-download me-1"></i>Download PNG Transparan (CapCut / Reels)
                    </button>
                    <button type="button" id="btnDlTwibbonJpg" class="btn btn-outline-secondary btn-sm fw-semibold">
                        <i class="bi bi-file-earmark-image me-1"></i>Download JPG (Dengan Foto / Background)
                    </button>
                </div>

                <!-- Export Buttons: Rekap IG -->
                <div id="csExportRekapWrap" class="d-grid gap-2 d-none">
                    <button type="button" id="btnDlRekapJpg" class="btn btn-primary fw-semibold">
                        <i class="bi bi-download me-1"></i>Download JPG Siap Upload IG (1080×1350)
                    </button>
                    <button type="button" id="btnDlRekapPng" class="btn btn-outline-secondary btn-sm fw-semibold">
                        <i class="bi bi-file-earmark-image me-1"></i>Download PNG HD (Tanpa Kompresi)
                    </button>
                </div>

                <!-- Export Buttons: Poster Jadwal -->
                <div id="csExportScheduleWrap" class="d-grid gap-2 d-none">
                    <button type="button" id="btnDlScheduleJpg" class="btn btn-primary fw-semibold">
                        <i class="bi bi-download me-1"></i>Download JPG Poster Jadwal (1080×1350)
                    </button>
                    <button type="button" id="btnDlSchedulePng" class="btn btn-outline-secondary btn-sm fw-semibold">
                        <i class="bi bi-file-earmark-image me-1"></i>Download PNG HD (Tanpa Kompresi)
                    </button>
                </div>

                <!-- Auto Caption & Hashtag 1-Klik -->
                <div class="mt-3 pt-3 border-top">
                    <div class="cs-section-title mb-2">
                        <span><i class="bi bi-chat-square-quote me-1"></i>Auto-Caption &amp; Hashtag (Siap Paste)</span>
                        <div class="d-flex gap-1">
                            <button type="button" id="btnRefreshCaption" class="btn btn-outline-secondary btn-sm py-0 px-2" title="Buat ulang caption otomatis dari teks poster">
                                <i class="bi bi-arrow-repeat"></i>
                            </button>
                            <button type="button" id="btnCopyCaption" class="btn btn-outline-primary btn-sm py-0 px-2 fw-semibold">
                                <i class="bi bi-clipboard me-1"></i>Salin Caption
                            </button>
                        </div>
                    </div>
                    <textarea id="csCaptionBox" class="form-control form-control-sm" rows="5"></textarea>
                </div>
            </div>
        </div>
    </div>
</main>

<script>
window.VST_CONTENT_STUDIO = <?= json_encode($studioConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="<?= e(APP_URL) ?>/assets/js/content_studio.js?v=<?= $jsVer ?>"></script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
