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

// Hitung ketersediaan vertikal bisnis aktif perusahaan untuk smart default
$tourCnt  = 0;
$ruteCnt  = 0;
$fleetCnt = 0;
if ($cid > 0) {
    $db = db();
    foreach ([
        'tours' => 'SELECT COUNT(*) FROM tour_packages WHERE company_id = ? AND is_active = 1',
        'rutes' => 'SELECT COUNT(*) FROM rutes WHERE company_id = ? AND is_active = 1',
        'fleet' => 'SELECT COUNT(*) FROM vehicles WHERE company_id = ? AND is_active = 1',
    ] as $k => $sqlCnt) {
        $stCnt = $db->prepare($sqlCnt);
        $stCnt->bind_param('i', $cid);
        $stCnt->execute();
        $val = (int) $stCnt->get_result()->fetch_row()[0];
        $stCnt->close();
        if ($k === 'tours') {
            $tourCnt = $val;
        } elseif ($k === 'rutes') {
            $ruteCnt = $val;
        } else {
            $fleetCnt = $val;
        }
    }
}

$defaultVertical = 'wisata';
if ($compCode === 'LIZ' || ($fleetCnt > 0 && $tourCnt === 0 && $ruteCnt === 0)) {
    $defaultVertical = 'bus';
} elseif ($ruteCnt > 0 && $tourCnt === 0) {
    $defaultVertical = 'travel';
}

$studioConfig = [
    'company_id'       => $cid,
    'company_code'     => $compCode,
    'brand_name'       => strtoupper($compName),
    'brand_handle'     => $handleDefault,
    'brand_website'    => $cleanHost,
    'brand_wa'         => $waFormatted,
    'brand_color'      => $brandColor,
    'logo_data_uri'    => $logoDataUri,
    'default_vertical' => $defaultVertical,
    'counts'           => [
        'tours' => $tourCnt,
        'rutes' => $ruteCnt,
        'fleet' => $fleetCnt,
    ],
    'stats_url'        => APP_URL . '/pages/marketing/content_studio_stats.php',
    'tours_url'        => APP_URL . '/pages/marketing/content_studio_tours.php',
    'sources_url'      => APP_URL . '/pages/marketing/content_studio_sources.php',
    'presets_url'      => APP_URL . '/pages/marketing/content_studio_presets.php',
    'csrf_token'       => csrf_token(),
];

$active = 'content_studio';
$title  = 'Studio Konten';
require __DIR__ . '/../../includes/header.php';
$cssVer = (int) @filemtime(__DIR__ . '/../../assets/css/content_studio.css');
$jsVer  = (int) @filemtime(__DIR__ . '/../../assets/js/content_studio.js');
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,600;1,600;1,700&family=Great+Vibes&family=Montserrat:wght@700;800;900&family=Playfair+Display:ital,wght@0,700;0,800;0,900;1,700&display=swap" rel="stylesheet">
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
                    <i class="bi bi-grid-1x2-fill"></i><span>Rekap &amp; Showcase Armada</span>
                </button>
                <button type="button" class="cs-mode-btn" data-cs-mode="schedule">
                    <i class="bi bi-calendar2-week"></i><span>Poster Tarif / Jadwal / Armada</span>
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
                    <div class="cs-filter-chips mb-2" role="group" aria-label="Filter Vertikal Twibbon">
                        <button type="button" class="cs-chip-btn active" data-tw-cat="all">Semua (10)</button>
                        <button type="button" class="cs-chip-btn" data-tw-cat="travel">Travel Door to Door</button>
                        <button type="button" class="cs-chip-btn" data-tw-cat="bus">PO Bus &amp; Armada</button>
                        <button type="button" class="cs-chip-btn" data-tw-cat="wisata">Wisata &amp; Open Trip</button>
                    </div>
                    <div class="cs-preset-grid cs-grid-compact">
                        <button type="button" class="cs-preset-btn" data-tw-preset="travel_d2d" data-cat="travel">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Travel Door to Door</div>
                                <span class="cs-cat-tag cs-cat-travel">Travel</span>
                            </div>
                            <div class="cs-preset-sub">24 Jam Antar Kota • Pill rute + WA bawah</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="travel_promo" data-cat="travel">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Promo Tarif Travel</div>
                                <span class="cs-cat-tag cs-cat-travel">Travel</span>
                            </div>
                            <div class="cs-preset-sub">Ribbon Promo • Tarif mulai per kursi</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="travel_carter" data-cat="travel">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Carter Drop &amp; Paket</div>
                                <span class="cs-cat-tag cs-cat-travel">Travel</span>
                            </div>
                            <div class="cs-preset-sub">Hiace / Innova / Elf • Berangkat Bebas</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="bus_pariwisata" data-cat="bus">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Sewa Bus Pariwisata</div>
                                <span class="cs-cat-tag cs-cat-bus">PO Bus</span>
                            </div>
                            <div class="cs-preset-sub">Big Bus 59 Seat &amp; Medium 31 Seat • Gold Frame</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="bus_studytour" data-cat="bus">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Study Tour &amp; Gathering</div>
                                <span class="cs-cat-tag cs-cat-bus">PO Bus</span>
                            </div>
                            <div class="cs-preset-sub">Rombongan Sekolah / Kantor / Instansi</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="bus_ziarah" data-cat="bus">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Bus Ziarah &amp; Religi</div>
                                <span class="cs-cat-tag cs-cat-bus">PO Bus</span>
                            </div>
                            <div class="cs-preset-sub">Emerald Gold Frame • Crew Berpengalaman</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="bus_showcase" data-cat="bus">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Unit Jetbus / Armada Ready</div>
                                <span class="cs-cat-tag cs-cat-bus">PO Bus</span>
                            </div>
                            <div class="cs-preset-sub">Carbon Sporty • Spec AC &amp; Karaoke</div>
                        </button>
                        <button type="button" class="cs-preset-btn active" data-tw-preset="open_trip" data-cat="wisata">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Open Trip Wisata</div>
                                <span class="cs-cat-tag cs-cat-wisata">Wisata</span>
                            </div>
                            <div class="cs-preset-sub">Ocean dark • Garis meta + Harga emas</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="private_trip" data-cat="wisata">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Private &amp; Gathering Trip</div>
                                <span class="cs-cat-tag cs-cat-wisata">Wisata</span>
                            </div>
                            <div class="cs-preset-sub">Bebas pilih tanggal • Rombongan bebas</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="english" data-cat="wisata">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">International / English</div>
                                <span class="cs-cat-tag cs-cat-wisata">Wisata</span>
                            </div>
                            <div class="cs-preset-sub">Tour &amp; Transport Copy • English Edition</div>
                        </button>
                    </div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>2. Foto / Video Frame Background (Opsional — Kosong = Transparan)</span>
                        <button type="button" id="twBgClearBtn" class="btn btn-link btn-sm p-0 text-danger text-decoration-none d-none">
                            Hapus Foto
                        </button>
                    </div>
                    <div class="row g-2 align-items-center">
                        <div class="col-12">
                            <input type="file" id="twBgFile" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp">
                            <div class="cs-hint mt-1">Kosongkan bila ingin download <strong>PNG Transparan</strong> untuk ditempel di atas video bus / perjalanan di CapCut atau Reels.</div>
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
                        <div class="col-6 col-sm-3">
                            <label class="form-label small fw-semibold mb-1">Gaya Bingkai</label>
                            <select id="twFrameStyle" class="form-select form-select-sm">
                                <option value="clean">Clean Scrim</option>
                                <option value="gold_frame">Luxury Gold Frame</option>
                                <option value="ribbon_badge">Promo Ribbon</option>
                                <option value="bold_stripe">Bold Stripe</option>
                            </select>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label small fw-semibold mb-1">Tema Warna</label>
                            <select id="twScrimTheme" class="form-select form-select-sm">
                                <option value="ocean">Ocean Dark</option>
                                <option value="red">Crimson / Marun</option>
                                <option value="emerald">Emerald Hijau</option>
                                <option value="midnight">Midnight Navy</option>
                                <option value="carbon">Carbon Gelap</option>
                                <option value="royal">Royal Blue</option>
                                <option value="sunset">Sunset Amber</option>
                            </select>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label small fw-semibold mb-1">Font Judul</label>
                            <select id="twHeadlineFont" class="form-select form-select-sm">
                                <option value="serif">Elegan Serif</option>
                                <option value="sans">Tegas Modern</option>
                            </select>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label small fw-semibold mb-1">Posisi &amp; Logo</label>
                            <select id="twPosition" class="form-select form-select-sm">
                                <option value="top">Atas (Safe Reels)</option>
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
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Skala Judul</label>
                            <input type="range" id="twTextScale" class="form-range mt-1" min="85" max="115" value="100">
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Warna Aksen / Harga</label>
                            <input type="color" id="twAccentColor" class="form-control form-control-sm form-control-color w-100" value="#fde68a">
                        </div>

                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Watermark Atas</label>
                            <input type="text" id="twWatermark" class="form-control form-control-sm" maxlength="40">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Teks Script / Eyebrow Emas</label>
                            <input type="text" id="twScriptTop" class="form-control form-control-sm" maxlength="50">
                        </div>

                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Judul Utama (Bisa Enter 2 Baris)</label>
                            <textarea id="twHeadline" class="form-control form-control-sm" rows="2" maxlength="80"></textarea>
                        </div>

                        <div class="col-12 col-sm-5">
                            <label class="form-label small fw-semibold mb-1">Model Sub-baris</label>
                            <select id="twSubMode" class="form-select form-select-sm">
                                <option value="price">Garis + Harga / Highlight</option>
                                <option value="pill">Pill Badge Rute / Armada</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-7">
                            <label id="twMetaLabel" class="form-label small fw-semibold mb-1">Meta / Durasi (di tengah garis)</label>
                            <input type="text" id="twMetaText" class="form-control form-control-sm" maxlength="60">
                        </div>

                        <div id="twPriceFields" class="col-12">
                            <div class="row g-2">
                                <div class="col-7">
                                    <label class="form-label small fw-semibold mb-1">Teks Harga / Highlight</label>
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
                            <label class="form-label small fw-semibold mb-1">Warna Pill / Aksen Brand</label>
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

            <!-- PANEL KONTROL REKAP & SHOWCASE ARMADA -->
            <div id="csRekapControls" class="d-flex flex-column gap-3 d-none">
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>1. Pilih Layout &amp; Rasio</span>
                        <div class="cs-ratio-pills" role="group" aria-label="Rasio Rekap">
                            <button type="button" class="cs-ratio-btn active" data-rk-ratio="4:5">4:5 IG Feed</button>
                            <button type="button" class="cs-ratio-btn" data-rk-ratio="1:1">1:1 Square</button>
                        </div>
                    </div>
                    <div class="cs-preset-grid cs-grid-compact mb-2">
                        <button type="button" class="cs-preset-btn active" data-rk-layout="opsi_a">
                            <div class="cs-preset-title">Opsi A • Full-Bleed + 4 Grid</div>
                            <div class="cs-preset-sub">Hero full-bleed + 4 foto + footer bar</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-rk-layout="opsi_b">
                            <div class="cs-preset-title">Opsi B • Editorial Collage</div>
                            <div class="cs-preset-sub">Kertas cream hangat + 1 hero + 3 mozaik</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-rk-layout="opsi_c">
                            <div class="cs-preset-title">Opsi C • Armada / Bus Showcase</div>
                            <div class="cs-preset-sub">1 Hero unit + 4 spec fasilitas + 2 interior</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-rk-layout="opsi_d">
                            <div class="cs-preset-title">Opsi D • Executive Dark Luxury</div>
                            <div class="cs-preset-sub">Latar gelap navy-emas + 1 hero + 3 grid</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-rk-layout="opsi_e">
                            <div class="cs-preset-title">Opsi E • Testimoni &amp; Highlight</div>
                            <div class="cs-preset-sub">Foto rombongan + kartu review 5 bintang</div>
                        </button>
                    </div>
                    <div class="cs-hint fw-semibold mb-1">Isi Copy Cepat sesuai Vertikal:</div>
                    <div class="cs-filter-chips">
                        <button type="button" class="cs-chip-btn" data-rk-preset="bus_unit">Showcase Big Bus</button>
                        <button type="button" class="cs-chip-btn" data-rk-preset="bus_rekap">Rekap Trip PO Bus</button>
                        <button type="button" class="cs-chip-btn" data-rk-preset="travel_rekap">Rekap Penumpang Travel</button>
                        <button type="button" class="cs-chip-btn" data-rk-preset="travel_unit">Showcase HiAce Travel</button>
                        <button type="button" class="cs-chip-btn" data-rk-preset="wisata_rekap">Rekap Trip Wisata</button>
                        <button type="button" class="cs-chip-btn" data-rk-preset="testimoni">Testimoni Pelanggan</button>
                    </div>
                </div>

                <!-- Tarik Statistik Peserta Langsung dari DB -->
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>2. Tarik Jumlah Peserta / Trip dari Data Booking</span>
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
                                    <option value="travel">Travel</option>
                                    <option value="rental">PO Bus / Rental Armada</option>
                                    <option value="tour">Paket Wisata</option>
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
                        <span>3. Upload Foto (Armada / Rombongan, Maks 5)</span>
                        <label class="btn btn-outline-primary btn-sm py-0 px-2 mb-0" style="cursor:pointer;">
                            <i class="bi bi-images me-1"></i>Upload Banyak Sekaligus
                            <input type="file" id="rkBulkFiles" class="d-none" accept="image/jpeg,image/png,image/webp" multiple>
                        </label>
                    </div>

                    <div class="cs-photo-slots">
                        <?php
                        $slotLabels = [
                            0 => ['Hero Utama', 'Foto armada / rombongan lebar'],
                            1 => ['Foto Grid 1', 'Opsi B/D: Foto 1 • Opsi C: Interior 1'],
                            2 => ['Foto Grid 2', 'Opsi B/D: Foto 2 • Opsi C: Interior 2'],
                            3 => ['Foto Grid 3', 'Opsi B/D: Foto 3'],
                            4 => ['Foto Grid 4', 'Khusus Opsi A (Grid ke-4)'],
                        ];
                        foreach ($slotLabels as $idx => [$sTitle, $sSub]):
                        ?>
                            <div class="cs-slot-card<?= $idx === 0 ? ' border-primary-subtle' : '' ?>" id="csSlotCard<?= $idx ?>">
                                <div class="cs-slot-head">
                                    <div class="cs-slot-thumb" id="rkThumb<?= $idx ?>"><i class="bi bi-image"></i></div>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="small fw-bold text-truncate"><?= e($sTitle) ?></div>
                                        <div class="cs-hint text-truncate" id="rkSlotSub<?= $idx ?>"><?= e($sSub) ?></div>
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
                        <span>4. Edit Teks, Spec / Testimoni &amp; Warna</span>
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
                            <label class="form-label small fw-semibold mb-1">Badge Periode / Status</label>
                            <input type="text" id="rkWeekBadge" class="form-control form-control-sm" maxlength="30">
                        </div>

                        <div id="rkOpsiBOnlyFields" class="col-12 d-none">
                            <label class="form-label small fw-semibold mb-1">Eyebrow Atas</label>
                            <input type="text" id="rkEyebrow" class="form-control form-control-sm" maxlength="50">
                        </div>

                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Judul / Subjudul Trip</label>
                            <input type="text" id="rkTripSub" class="form-control form-control-sm" maxlength="60">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Tag Lokasi / Model Armada</label>
                            <input type="text" id="rkLocationTag" class="form-control form-control-sm" maxlength="60">
                        </div>

                        <div id="rkSpecWrap" class="col-12 d-none">
                            <label class="form-label small fw-semibold mb-1">Chip Spesifikasi Armada <span class="cs-hint fw-normal">(Opsi C, pisahkan dengan <code>|</code>, maks 4)</span></label>
                            <input type="text" id="rkSpecChips" class="form-control form-control-sm" maxlength="110" placeholder="Full AC | Reclining Seat | Karaoke & TV | USB Charger">
                        </div>

                        <div id="rkQuoteWrap" class="col-12 d-none">
                            <div class="row g-2">
                                <div class="col-12">
                                    <label class="form-label small fw-semibold mb-1">Teks Testimoni Pelanggan (Opsi E)</label>
                                    <textarea id="rkQuote" class="form-control form-control-sm" rows="2" maxlength="220"></textarea>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small fw-semibold mb-1">Nama / Instansi Pemberi Testimoni</label>
                                    <input type="text" id="rkQuoteAuthor" class="form-control form-control-sm" maxlength="70">
                                </div>
                            </div>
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
                                <button type="button" class="cs-swatch-btn" style="background:#1d4ed8;" data-brand-swatch="#1d4ed8" title="Royal Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#b45309;" data-brand-swatch="#b45309" title="Amber Gold"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#1e293b;" data-brand-swatch="#1e293b" title="Midnight"></button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- PANEL KONTROL POSTER TARIF / JADWAL / ARMADA -->
            <div id="csScheduleControls" class="d-flex flex-column gap-3 d-none">
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>1. Tarik Data Langsung dari Database</span>
                    </div>
                    <div class="cs-source-tabs mb-2" role="tablist">
                        <button type="button" class="cs-source-tab active" data-sc-source="travel"><i class="bi bi-signpost-split me-1"></i>Rute Travel</button>
                        <button type="button" class="cs-source-tab" data-sc-source="fleet"><i class="bi bi-bus-front me-1"></i>Armada / PO Bus</button>
                        <button type="button" class="cs-source-tab" data-sc-source="tour"><i class="bi bi-compass me-1"></i>Paket Wisata</button>
                    </div>

                    <div class="cs-stats-box">
                        <!-- Sumber 1: Travel Rutes & Tariffs -->
                        <div id="scSrcTravel">
                            <div class="row g-2 align-items-end mb-2">
                                <div class="col-12 col-sm-7">
                                    <label class="form-label small fw-semibold mb-1">A. Daftar 6–8 Rute per Kota Asal</label>
                                    <select id="scTravelCity" class="form-select form-select-sm">
                                        <option value="">Memuat kota asal travel...</option>
                                    </select>
                                </div>
                                <div class="col-12 col-sm-5">
                                    <button type="button" id="btnApplyTravelCity" class="btn btn-primary btn-sm w-100">
                                        <i class="bi bi-list-check me-1"></i>Isi Rute Populer
                                    </button>
                                </div>
                            </div>
                            <div class="row g-2 align-items-end pt-2 border-top border-info-subtle">
                                <div class="col-12 col-sm-4">
                                    <label class="form-label small fw-semibold mb-1">B. Cari 1 Rute Spesifik</label>
                                    <input type="text" id="scTravelSearch" class="form-control form-control-sm" placeholder="Ketik kota tujuan...">
                                </div>
                                <div class="col-12 col-sm-4">
                                    <select id="scTravelRoute" class="form-select form-select-sm">
                                        <option value="">Memuat rute...</option>
                                    </select>
                                </div>
                                <div class="col-12 col-sm-4">
                                    <button type="button" id="btnApplyTravelRoute" class="btn btn-outline-primary btn-sm w-100 bg-body">
                                        <i class="bi bi-clock-history me-1"></i>Tarik Tarif &amp; Jam
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Sumber 2: Armada / PO Bus -->
                        <div id="scSrcFleet" class="d-none">
                            <div class="row g-2 align-items-end">
                                <div class="col-12 col-sm-7">
                                    <label class="form-label small fw-semibold mb-1">Pilih Daftar Armada Aktif</label>
                                    <select id="scFleetSelect" class="form-select form-select-sm">
                                        <option value="all">Ringkasan Semua Armada PO / Rental</option>
                                    </select>
                                </div>
                                <div class="col-12 col-sm-5">
                                    <button type="button" id="btnApplyFleet" class="btn btn-primary btn-sm w-100">
                                        <i class="bi bi-bus-front me-1"></i>Isi Daftar Armada
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Sumber 3: Paket Wisata -->
                        <div id="scSrcTour" class="d-none">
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
                        </div>

                        <div id="scToursInfo" class="small text-primary-emphasis mt-2 d-none"></div>
                    </div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>2. Pilih Tema Visual &amp; Ukuran Poster</span>
                        <div class="cs-ratio-pills" role="group" aria-label="Rasio Poster">
                            <button type="button" class="cs-ratio-btn active" data-sc-ratio="4:5">4:5 IG Feed</button>
                            <button type="button" class="cs-ratio-btn" data-sc-ratio="1:1">1:1 Square</button>
                            <button type="button" class="cs-ratio-btn" data-sc-ratio="9:16">9:16 Story / WA</button>
                        </div>
                    </div>
                    <div class="cs-preset-grid cs-grid-compact">
                        <button type="button" class="cs-preset-btn active" data-sc-theme="clean_light">
                            <div class="cs-preset-title">Clean Cream Card</div>
                            <div class="cs-preset-sub">Terang elegan, mudah dibaca</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-sc-theme="dark_gold">
                            <div class="cs-preset-title">Executive Dark Gold</div>
                            <div class="cs-preset-sub">Mewah navy-emas • Cocok PO Bus &amp; VIP</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-sc-theme="promo_bold">
                            <div class="cs-preset-title">Vibrant Promo Split</div>
                            <div class="cs-preset-sub">Header tegas + harga sorot kuning</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-sc-theme="modern_grid">
                            <div class="cs-preset-title">Modern 2-Kolom Grid</div>
                            <div class="cs-preset-sub">Kartu 2 kolom rapi untuk banyak rute/bus</div>
                        </button>
                    </div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>3. Foto Hero Background (Opsional)</span>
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
                        <span>4. Edit Isi Poster Tarif / Jadwal / Armada</span>
                    </div>
                    <div class="row g-2">
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Badge Atas</label>
                            <input type="text" id="scBadge" class="form-control form-control-sm" maxlength="32">
                        </div>
                        <div class="col-6 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Script / Eyebrow Emas</label>
                            <input type="text" id="scScriptTop" class="form-control form-control-sm" maxlength="40">
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Subjudul / Jam / Unit</label>
                            <input type="text" id="scDuration" class="form-control form-control-sm" maxlength="55">
                        </div>
                        <div class="col-12 col-sm-7">
                            <label class="form-label small fw-semibold mb-1">Judul Utama Poster</label>
                            <input type="text" id="scTitle" class="form-control form-control-sm fw-bold" maxlength="60">
                        </div>
                        <div class="col-12 col-sm-5">
                            <label class="form-label small fw-semibold mb-1">Harga / Tagline Sorot</label>
                            <input type="text" id="scPriceLine" class="form-control form-control-sm fw-bold" maxlength="42">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Judul Bagian Tabel</label>
                            <input type="text" id="scCardHeading" class="form-control form-control-sm" maxlength="50">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Daftar Baris Rute / Armada / Jadwal <span class="cs-hint fw-normal">(Format: <code>Item | Harga/Seat | Keterangan</code>, maks 8 baris)</span></label>
                            <textarea id="scRows" class="form-control form-control-sm font-monospace" rows="5" placeholder="Jakarta - Bandung | Rp 250K | 9 Jadwal/Hari"></textarea>
                        </div>
                        <div class="col-5 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Label Info 1</label>
                            <input type="text" id="scMetaLabel1" class="form-control form-control-sm" maxlength="25">
                        </div>
                        <div class="col-7 col-sm-8">
                            <label class="form-label small fw-semibold mb-1">Isi Info 1 (Area Jemput / Layanan)</label>
                            <input type="text" id="scMeetingPoint" class="form-control form-control-sm" maxlength="90">
                        </div>
                        <div class="col-5 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Label Info 2</label>
                            <input type="text" id="scMetaLabel2" class="form-control form-control-sm" maxlength="25">
                        </div>
                        <div class="col-7 col-sm-8">
                            <label class="form-label small fw-semibold mb-1">Isi Info 2 (Fasilitas / Include)</label>
                            <input type="text" id="scFacilities" class="form-control form-control-sm" maxlength="100">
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
                                <button type="button" class="cs-swatch-btn" style="background:#1d4ed8;" data-brand-swatch="#1d4ed8" title="Royal Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#b45309;" data-brand-swatch="#b45309" title="Amber Gold"></button>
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
                        <i class="bi bi-download me-1"></i>Download JPG Siap Upload (<span id="rkDlSizeLabel">1080×1350</span>)
                    </button>
                    <button type="button" id="btnDlRekapPng" class="btn btn-outline-secondary btn-sm fw-semibold">
                        <i class="bi bi-file-earmark-image me-1"></i>Download PNG HD (Tanpa Kompresi)
                    </button>
                </div>

                <!-- Export Buttons: Poster Tarif / Jadwal / Armada -->
                <div id="csExportScheduleWrap" class="d-grid gap-2 d-none">
                    <button type="button" id="btnDlScheduleJpg" class="btn btn-primary fw-semibold">
                        <i class="bi bi-download me-1"></i>Download JPG Poster (<span id="scDlSizeLabel">1080×1350</span>)
                    </button>
                    <button type="button" id="btnDlSchedulePng" class="btn btn-outline-secondary btn-sm fw-semibold">
                        <i class="bi bi-file-earmark-image me-1"></i>Download PNG HD (Tanpa Kompresi)
                    </button>
                </div>

                <!-- Auto Caption & Hashtag 1-Klik -->
                <div class="mt-3 pt-3 border-top">
                    <div class="cs-section-title mb-2 flex-wrap">
                        <span><i class="bi bi-chat-square-quote me-1"></i>Auto-Caption &amp; Hashtag</span>
                        <div class="d-flex align-items-center gap-1 flex-wrap">
                            <select id="csCaptionVertical" class="form-select form-select-sm py-0" style="width:auto;font-size:.74rem;" aria-label="Kategori Hashtag Caption">
                                <option value="auto">Otomatis</option>
                                <option value="travel">Travel</option>
                                <option value="bus">PO Bus</option>
                                <option value="wisata">Wisata</option>
                            </select>
                            <button type="button" id="btnRefreshCaption" class="btn btn-outline-secondary btn-sm py-0 px-2" title="Buat ulang caption otomatis dari teks poster">
                                <i class="bi bi-arrow-repeat"></i>
                            </button>
                            <button type="button" id="btnCopyCaption" class="btn btn-outline-primary btn-sm py-0 px-2 fw-semibold">
                                <i class="bi bi-clipboard me-1"></i>Salin
                            </button>
                        </div>
                    </div>
                    <textarea id="csCaptionBox" class="form-control form-control-sm" rows="6"></textarea>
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
