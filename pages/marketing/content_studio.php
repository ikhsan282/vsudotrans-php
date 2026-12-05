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
if ($rawPhone === '' || str_ends_with($rawPhone, '0000000')) {
    $waFormatted = '';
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
    'ai_caption_url'   => APP_URL . '/pages/marketing/content_studio_ai_caption.php',
    'wa_send_url'      => APP_URL . '/pages/marketing/content_studio_wa_send.php',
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
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,600;1,600;1,700&family=Fredoka:wght@600;700&family=Great+Vibes&family=Montserrat:wght@700;800;900&family=Pacifico&family=Playfair+Display:ital,wght@0,700;0,800;0,900;1,700&display=swap" rel="stylesheet">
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
                <button type="button" class="cs-mode-btn" data-cs-mode="carousel">
                    <i class="bi bi-layers-fill"></i><span>Carousel Multi-Slide (4 Slide)</span>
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
                        <button type="button" class="cs-chip-btn active" data-tw-cat="all">Semua (14)</button>
                        <button type="button" class="cs-chip-btn" data-tw-cat="travel">Travel Door to Door</button>
                        <button type="button" class="cs-chip-btn" data-tw-cat="bus">PO Bus &amp; Armada</button>
                        <button type="button" class="cs-chip-btn" data-tw-cat="wisata">Wisata &amp; Open Trip</button>
                        <button type="button" class="cs-chip-btn" data-tw-cat="ops">Operasional &amp; Promo</button>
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
                        <button type="button" class="cs-preset-btn" data-tw-preset="ops_empty_leg" data-cat="ops">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Empty Leg / Bus Pulang</div>
                                <span class="cs-cat-tag cs-cat-ops">Operasional</span>
                            </div>
                            <div class="cs-preset-sub">Harga miring jalur searah • Stempel Empty Leg</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="ops_sisa_seat" data-cat="ops">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Flash Sisa Kursi Travel</div>
                                <span class="cs-cat-tag cs-cat-ops">Operasional</span>
                            </div>
                            <div class="cs-preset-sub">Berangkat malam ini / besok • Harga Coret</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="ops_hari_besar" data-cat="ops">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Ucapan Hari Besar / Libur</div>
                                <span class="cs-cat-tag cs-cat-ops">Operasional</span>
                            </div>
                            <div class="cs-preset-sub">Idul Fitri / Tahun Baru / Libur Panjang • Gold Frame</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-tw-preset="ops_loker_crew" data-cat="ops">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Lowongan Driver &amp; Crew</div>
                                <span class="cs-cat-tag cs-cat-ops">Operasional</span>
                            </div>
                            <div class="cs-preset-sub">Hiring Driver Bus / Travel • SIM B1/B2 Umum</div>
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
                                <div class="col-4 col-sm-4">
                                    <label class="form-label small fw-semibold mb-1">Harga Coret (Opsional)</label>
                                    <input type="text" id="twStrikePrice" class="form-control form-control-sm" maxlength="25" placeholder="Rp 300K">
                                </div>
                                <div class="col-5 col-sm-5">
                                    <label class="form-label small fw-semibold mb-1">Teks Harga / Highlight</label>
                                    <input type="text" id="twPriceText" class="form-control form-control-sm" maxlength="30">
                                </div>
                                <div class="col-3 col-sm-3">
                                    <label class="form-label small fw-semibold mb-1">Satuan</label>
                                    <input type="text" id="twPriceUnit" class="form-control form-control-sm" maxlength="20">
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Stempel Sudut Promo (Opsional)</label>
                            <div class="d-flex flex-wrap gap-1 mb-1 cs-stamp-chips">
                                <input type="text" id="twPromoStamp" class="form-control form-control-sm flex-grow-1" style="min-width:140px;" maxlength="24" placeholder="Contoh: PROMO SPESIAL / EMPTY LEG">
                                <button type="button" class="cs-chip-btn" data-stamp-target="tw" data-stamp-val="">Kosong</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="tw" data-stamp-val="PROMO SPESIAL">Promo</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="tw" data-stamp-val="SISA 2 SEAT">Sisa 2 Seat</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="tw" data-stamp-val="EMPTY LEG">Empty Leg</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="tw" data-stamp-val="READY BESOK">Ready Besok</button>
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
                        <div class="col-12 d-flex flex-wrap gap-3 mt-1">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="twHasBotScrim">
                                <label class="form-check-label small" for="twHasBotScrim">Gradasi gelap bawah</label>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="twSafeZone">
                                <label class="form-check-label small text-warning-emphasis fw-semibold" for="twSafeZone">Garis Bantu Safe-Zone Reels/TikTok (Hanya Preview)</label>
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
                                <button type="button" class="cs-swatch-btn" style="background:#9E3F3B;" data-brand-swatch="#9E3F3B" title="Crimson Red"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#065f46;" data-brand-swatch="#065f46" title="Emerald Hijau"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#0f4c81;" data-brand-swatch="#0f4c81" title="Ocean Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#1d4ed8;" data-brand-swatch="#1d4ed8" title="Royal Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#b45309;" data-brand-swatch="#b45309" title="Amber Gold"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#1e293b;" data-brand-swatch="#1e293b" title="Midnight"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#0284c7;" data-brand-swatch="#0284c7" title="Ocean Cyan"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#059669;" data-brand-swatch="#059669" title="Tropical Emerald"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#db2777;" data-brand-swatch="#db2777" title="Vibrant Pink"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#ea580c;" data-brand-swatch="#ea580c" title="Sunset Coral"></button>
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

                    <div class="mt-2 pt-2 border-top">
                        <div class="cs-hint fw-semibold mb-1">Template Operasional Cepat (1 Klik):</div>
                        <div class="cs-filter-chips">
                            <button type="button" class="cs-chip-btn" data-sc-ops="sisa_seat">Flash Sisa Kursi Travel</button>
                            <button type="button" class="cs-chip-btn" data-sc-ops="empty_leg">Empty Leg Bus Pulang</button>
                            <button type="button" class="cs-chip-btn" data-sc-ops="hari_besar">Ucapan Hari Besar / Libur</button>
                            <button type="button" class="cs-chip-btn" data-sc-ops="loker_crew">Lowongan Driver &amp; Crew</button>
                        </div>
                    </div>
                    <div class="mt-2 pt-2 border-top">
                        <div class="cs-hint fw-semibold mb-1">Template Flyer Cerah Dual-Harga (1 Klik):</div>
                        <div class="cs-filter-chips">
                            <button type="button" class="cs-chip-btn" data-sc-vibrant="pulau_glass">Open Trip Glass 4:5</button>
                            <button type="button" class="cs-chip-btn" data-sc-vibrant="pulau_split">Open Trip Split 4:5</button>
                            <button type="button" class="cs-chip-btn" data-sc-vibrant="story_liburan">Flyer Story Liburan 9:16</button>
                            <button type="button" class="cs-chip-btn" data-sc-vibrant="travel_dual">Travel Reguler vs Carter</button>
                            <button type="button" class="cs-chip-btn" data-sc-vibrant="bus_dual">Medium vs Big Bus</button>
                        </div>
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
                        <button type="button" class="cs-preset-btn" data-sc-theme="tropical_glass">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Tropical Glass Dual-Price</div>
                                <span class="cs-badge-new">Baru</span>
                            </div>
                            <div class="cs-preset-sub">Foto full-bleed cerah + 2 kartu harga kaca + WA/IG/TikTok</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-sc-theme="tropical_split">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Tropical Split Dual-Card</div>
                                <span class="cs-badge-new">Baru</span>
                            </div>
                            <div class="cs-preset-sub">2 kartu harga cerah berdampingan + footer gelombang laut</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-sc-theme="flyer_story">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <div class="cs-preset-title">Flyer Lengkap Story 9:16</div>
                                <span class="cs-badge-new">Baru</span>
                            </div>
                            <div class="cs-preset-sub">Header cerah + 2 harga + destinasi/jadwal + pita promo musiman</div>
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
                        <div class="col-6 col-sm-2">
                            <label class="form-label small fw-semibold mb-1">Harga Coret</label>
                            <input type="text" id="scStrikePrice" class="form-control form-control-sm" maxlength="25" placeholder="Rp 300K">
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label small fw-semibold mb-1">Harga / Tagline Sorot</label>
                            <input type="text" id="scPriceLine" class="form-control form-control-sm fw-bold" maxlength="42">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Stempel Sudut Promo (Opsional)</label>
                            <div class="d-flex flex-wrap gap-1 cs-stamp-chips">
                                <input type="text" id="scPromoStamp" class="form-control form-control-sm flex-grow-1" style="min-width:140px;" maxlength="24" placeholder="Contoh: PROMO SPESIAL / EMPTY LEG">
                                <button type="button" class="cs-chip-btn" data-stamp-target="sc" data-stamp-val="">Kosong</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="sc" data-stamp-val="PROMO SPESIAL">Promo</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="sc" data-stamp-val="DISKON 15%">Diskon 15%</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="sc" data-stamp-val="EMPTY LEG">Empty Leg</button>
                                <button type="button" class="cs-chip-btn" data-stamp-target="sc" data-stamp-val="SISA 3 SEAT">Sisa 3 Seat</button>
                            </div>
                        </div>
                        <div id="scVibrantFields" class="col-12 d-none">
                            <div class="cs-vibrant-box">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="small fw-bold text-primary-emphasis"><i class="bi bi-stars me-1"></i>Konten Khusus Flyer Dual-Harga &amp; Promo Musiman</span>
                                </div>
                                <div class="row g-2">
                                    <div class="col-12 col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">Judul Kartu Harga 1</label>
                                        <input type="text" id="scOpt1Title" class="form-control form-control-sm fw-bold" maxlength="28" placeholder="VIA ANGKE">
                                    </div>
                                    <div class="col-12 col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">Subjudul Kartu 1</label>
                                        <input type="text" id="scOpt1Sub" class="form-control form-control-sm" maxlength="36" placeholder="Kapal Fery Tradisional">
                                    </div>
                                    <div class="col-12 col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">Nominal Harga 1</label>
                                        <input type="text" id="scOpt1Price" class="form-control form-control-sm fw-bold" maxlength="28" placeholder="Rp 390.000">
                                    </div>

                                    <div class="col-12 col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">Judul Kartu Harga 2</label>
                                        <input type="text" id="scOpt2Title" class="form-control form-control-sm fw-bold" maxlength="28" placeholder="VIA SPEEDBOAT">
                                    </div>
                                    <div class="col-12 col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">Subjudul Kartu 2</label>
                                        <input type="text" id="scOpt2Sub" class="form-control form-control-sm" maxlength="36" placeholder="Pelabuhan Marina / Sunda">
                                    </div>
                                    <div class="col-12 col-sm-4">
                                        <label class="form-label small fw-semibold mb-1">Nominal Harga 2</label>
                                        <input type="text" id="scOpt2Price" class="form-control form-control-sm fw-bold" maxlength="28" placeholder="Rp 800.000">
                                    </div>

                                    <div class="col-12">
                                        <label class="form-label small fw-semibold mb-1">Pita Promo Musiman (Opsional)</label>
                                        <div class="d-flex flex-wrap gap-1 cs-stamp-chips">
                                            <input type="text" id="scSeasonalBanner" class="form-control form-control-sm flex-grow-1" style="min-width:170px;" maxlength="48" placeholder="Kosongkan jika tanpa pita musiman...">
                                            <button type="button" class="cs-chip-btn" data-seasonal-val="">Kosong</button>
                                            <button type="button" class="cs-chip-btn" data-seasonal-val="Liburan Natal &amp; Tahun Baru">Nataru</button>
                                            <button type="button" class="cs-chip-btn" data-seasonal-val="Promo Long Weekend">Long Weekend</button>
                                            <button type="button" class="cs-chip-btn" data-seasonal-val="Spesial Libur Lebaran">Libur Lebaran</button>
                                        </div>
                                    </div>

                                    <div class="col-6 col-sm-6">
                                        <label class="form-label small fw-semibold mb-1">Handle Instagram</label>
                                        <input type="text" id="scSocialIg" class="form-control form-control-sm" maxlength="40" placeholder="<?= e('@' . $handleDefault) ?>">
                                    </div>
                                    <div class="col-6 col-sm-6">
                                        <label class="form-label small fw-semibold mb-1">Handle TikTok</label>
                                        <input type="text" id="scSocialTiktok" class="form-control form-control-sm" maxlength="40" placeholder="<?= e('@' . $handleDefault) ?>">
                                    </div>
                                    <div class="col-12">
                                        <div class="cs-hint"><i class="bi bi-info-circle me-1"></i>Tip: Kolom <strong>Isi Info 1</strong> di bawah mendukung 2 titik berangkat/meeting point yang dipisah tanda <code>|</code> (contoh: <code>Start Pelabuhan Angke, JKT | Start Dermaga Sunda Kelapa</code>).</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Judul Bagian Tabel / Destinasi</label>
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
                                <button type="button" class="cs-swatch-btn" style="background:#9E3F3B;" data-brand-swatch="#9E3F3B" title="Crimson Red"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#065f46;" data-brand-swatch="#065f46" title="Emerald Hijau"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#0f4c81;" data-brand-swatch="#0f4c81" title="Ocean Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#1d4ed8;" data-brand-swatch="#1d4ed8" title="Royal Blue"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#b45309;" data-brand-swatch="#b45309" title="Amber Gold"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#1e293b;" data-brand-swatch="#1e293b" title="Midnight"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#0284c7;" data-brand-swatch="#0284c7" title="Ocean Cyan"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#059669;" data-brand-swatch="#059669" title="Tropical Emerald"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#db2777;" data-brand-swatch="#db2777" title="Vibrant Pink"></button>
                                <button type="button" class="cs-swatch-btn" style="background:#ea580c;" data-brand-swatch="#ea580c" title="Sunset Coral"></button>
                            </div>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" id="scSafeZone">
                                <label class="form-check-label small text-warning-emphasis fw-semibold" for="scSafeZone">Garis Bantu Safe-Zone Story/WA (Hanya Preview saat ukuran 9:16)</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- PANEL KONTROL MODE 4: CAROUSEL MULTI-SLIDE (4 SLIDE) -->
            <div id="csCarouselControls" class="d-flex flex-column gap-3 d-none">
                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>1. Tema, Rasio &amp; Isi Cepat 4 Slide Carousel</span>
                        <div class="cs-ratio-pills" role="group" aria-label="Rasio Carousel">
                            <button type="button" class="cs-ratio-btn active" data-cr-ratio="4:5">4:5 IG Feed</button>
                            <button type="button" class="cs-ratio-btn" data-cr-ratio="1:1">1:1 Square</button>
                        </div>
                    </div>
                    <div class="cs-preset-grid cs-grid-compact mb-2">
                        <button type="button" class="cs-preset-btn active" data-cr-theme="editorial_light">
                            <div class="cs-preset-title">Editorial Cream</div>
                            <div class="cs-preset-sub">Kertas cream elegan • Bersih &amp; premium</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-cr-theme="executive_dark">
                            <div class="cs-preset-title">Executive Dark Gold</div>
                            <div class="cs-preset-sub">Navy gelap + aksen emas • Mewah PO Bus</div>
                        </button>
                        <button type="button" class="cs-preset-btn" data-cr-theme="bold_brand">
                            <div class="cs-preset-title">Bold Brand Split</div>
                            <div class="cs-preset-sub">Kontras warna brand kuat • Menarik klik</div>
                        </button>
                    </div>
                    <div class="cs-hint fw-semibold mb-1">Isi Cepat 4 Slide / Tarik dari Database:</div>
                    <div class="cs-filter-chips">
                        <button type="button" class="cs-chip-btn" data-cr-preset="bus">Preset PO Bus</button>
                        <button type="button" class="cs-chip-btn" data-cr-preset="travel">Preset Travel</button>
                        <button type="button" class="cs-chip-btn" data-cr-preset="wisata">Preset Wisata</button>
                        <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" id="btnCrPullTravel">
                            <i class="bi bi-cloud-download me-1"></i>Tarik Rute Travel
                        </button>
                        <button type="button" class="btn btn-outline-success btn-sm py-0 px-2" id="btnCrPullFleet">
                            <i class="bi bi-bus-front me-1"></i>Tarik Armada Bus
                        </button>
                    </div>
                    <div id="crPullInfo" class="small text-primary-emphasis mt-2 d-none"></div>
                </div>

                <div class="cs-card">
                    <div class="cs-section-title">
                        <span>2. Edit Konten Slide (Klik Tab untuk Ganti Slide)</span>
                    </div>
                    <div class="cs-source-tabs mb-3" role="tablist">
                        <button type="button" class="cs-source-tab active" data-cr-slide="0">1. Cover Hook</button>
                        <button type="button" class="cs-source-tab" data-cr-slide="1">2. Rute / Armada</button>
                        <button type="button" class="cs-source-tab" data-cr-slide="2">3. Fasilitas</button>
                        <button type="button" class="cs-source-tab" data-cr-slide="3">4. Testimoni &amp; CTA</button>
                    </div>

                    <!-- Slide 1 Editor -->
                    <div id="crPane0" class="row g-2">
                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-semibold mb-0">Foto Cover Slide 1 (Opsional)</label>
                                <button type="button" id="crCoverClearBtn" class="btn btn-link btn-sm p-0 text-danger text-decoration-none d-none">Hapus Foto</button>
                            </div>
                            <div class="row g-2 align-items-center">
                                <div class="col-12 col-sm-7">
                                    <input type="file" id="crCoverFile" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp">
                                </div>
                                <div class="col-12 col-sm-5">
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="cs-hint flex-shrink-0">Fokus Y</span>
                                        <input type="range" id="crFocusY" class="form-range" min="0" max="100" value="50">
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Badge Atas Cover</label>
                            <input type="text" id="crBadge" class="form-control form-control-sm" maxlength="36">
                        </div>
                        <div class="col-6 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Ajakan Geser Bawah</label>
                            <input type="text" id="crSwipeText" class="form-control form-control-sm" maxlength="36">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Judul Hook Cover (Bisa Enter 2–3 Baris)</label>
                            <textarea id="crHookTitle" class="form-control form-control-sm fw-bold" rows="2" maxlength="90"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Subjudul / Pancingan Cover</label>
                            <input type="text" id="crHookSub" class="form-control form-control-sm" maxlength="100">
                        </div>
                    </div>

                    <!-- Slide 2 Editor -->
                    <div id="crPane1" class="row g-2 d-none">
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Judul Slide 2</label>
                            <input type="text" id="crS2Title" class="form-control form-control-sm fw-bold" maxlength="55">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Subjudul Slide 2</label>
                            <input type="text" id="crS2Sub" class="form-control form-control-sm" maxlength="70">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Daftar Rute / Armada <span class="cs-hint fw-normal">(Format: <code>Item | Harga/Seat | Ket</code>, maks 6 baris)</span></label>
                            <textarea id="crS2Rows" class="form-control form-control-sm font-monospace" rows="6"></textarea>
                        </div>
                    </div>

                    <!-- Slide 3 Editor -->
                    <div id="crPane2" class="row g-2 d-none">
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Judul Slide 3</label>
                            <input type="text" id="crS3Title" class="form-control form-control-sm fw-bold" maxlength="55">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Subjudul Slide 3</label>
                            <input type="text" id="crS3Sub" class="form-control form-control-sm" maxlength="70">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">4 Keunggulan / Fasilitas <span class="cs-hint fw-normal">(Format: <code>Judul Fitur | Penjelasan Singkat</code>, maks 4 baris)</span></label>
                            <textarea id="crS3Items" class="form-control form-control-sm" rows="5"></textarea>
                        </div>
                    </div>

                    <!-- Slide 4 Editor -->
                    <div id="crPane3" class="row g-2 d-none">
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Judul Slide 4</label>
                            <input type="text" id="crS4Title" class="form-control form-control-sm fw-bold" maxlength="60">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Kutipan Testimoni</label>
                            <textarea id="crS4Quote" class="form-control form-control-sm" rows="2" maxlength="200"></textarea>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Nama / Instansi</label>
                            <input type="text" id="crS4Author" class="form-control form-control-sm" maxlength="65">
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Ajakan Booking (CTA Besar)</label>
                            <input type="text" id="crS4Cta" class="form-control form-control-sm" maxlength="60">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold mb-1">Catatan Bawah CTA</label>
                            <input type="text" id="crS4Note" class="form-control form-control-sm" maxlength="80">
                        </div>
                    </div>

                    <div class="mt-3 pt-2 border-top">
                        <label class="form-label small fw-semibold mb-1">Warna Brand Carousel</label>
                        <div class="cs-swatch-row">
                            <input type="color" id="crBrandColor" class="form-control form-control-sm form-control-color" style="width:46px;height:32px;">
                            <button type="button" class="cs-swatch-btn" style="background:#9E3F3B;" data-brand-swatch="#9E3F3B" title="Crimson Red"></button>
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

        <!-- KOLOM KANAN: LIVE PREVIEW + TOMBOL EXPORT -->
        <div class="cs-preview-sticky">
            <div class="cs-card">
                <div class="cs-section-title">
                    <span><i class="bi bi-eye me-1"></i>Preview Live</span>
                    <span id="csResolutionBadge" class="badge text-bg-light border">1080 × 1920 px</span>
                </div>

                <div class="cs-stage-wrap mb-2">
                    <canvas id="csCanvas" class="cs-canvas" width="1080" height="1920"></canvas>
                </div>

                <!-- Navigator Slide Carousel -->
                <div id="csCarouselNav" class="cs-carousel-nav mb-3 d-none">
                    <button type="button" id="btnCrPrev" class="btn btn-outline-secondary btn-sm py-0 px-2"><i class="bi bi-chevron-left"></i></button>
                    <div class="d-flex gap-1">
                        <button type="button" class="cs-chip-btn active" data-cr-nav="0">1</button>
                        <button type="button" class="cs-chip-btn" data-cr-nav="1">2</button>
                        <button type="button" class="cs-chip-btn" data-cr-nav="2">3</button>
                        <button type="button" class="cs-chip-btn" data-cr-nav="3">4</button>
                    </div>
                    <button type="button" id="btnCrNext" class="btn btn-outline-secondary btn-sm py-0 px-2"><i class="bi bi-chevron-right"></i></button>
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

                <!-- Export Buttons: Carousel 4 Slide -->
                <div id="csExportCarouselWrap" class="d-grid gap-2 d-none">
                    <button type="button" id="btnDlCarouselAll" class="btn btn-primary fw-semibold">
                        <i class="bi bi-images me-1"></i>Download Semua 4 Slide (<span id="crDlSizeLabel">1080×1350</span>)
                    </button>
                    <button type="button" id="btnDlCarouselOne" class="btn btn-outline-secondary btn-sm fw-semibold">
                        <i class="bi bi-download me-1"></i>Download Slide Aktif Saja (JPG)
                    </button>
                </div>

                <!-- Jembatan Langsung ke WhatsApp -->
                <div class="d-grid mt-2">
                    <button type="button" id="btnOpenWaModal" class="btn btn-success btn-sm fw-semibold">
                        <i class="bi bi-whatsapp me-1"></i>Kirim Gambar + Caption ke WhatsApp
                    </button>
                </div>

                <!-- Auto Caption & Variasi AI -->
                <div class="mt-3 pt-3 border-top">
                    <div class="cs-section-title mb-2 flex-wrap">
                        <span><i class="bi bi-chat-square-quote me-1"></i>Auto-Caption &amp; AI</span>
                        <div class="d-flex align-items-center gap-1 flex-wrap">
                            <select id="csCaptionVertical" class="form-select form-select-sm py-0" style="width:auto;font-size:.74rem;" aria-label="Kategori Hashtag Caption">
                                <option value="auto">Otomatis</option>
                                <option value="travel">Travel</option>
                                <option value="bus">PO Bus</option>
                                <option value="wisata">Wisata</option>
                            </select>
                            <button type="button" id="btnRefreshCaption" class="btn btn-outline-secondary btn-sm py-0 px-2" title="Buat ulang caption otomatis dari teks desain">
                                <i class="bi bi-arrow-repeat"></i>
                            </button>
                            <button type="button" id="btnCopyCaption" class="btn btn-outline-primary btn-sm py-0 px-2 fw-semibold">
                                <i class="bi bi-clipboard me-1"></i>Salin
                            </button>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-1 mb-2">
                        <select id="csAiTone" class="form-select form-select-sm flex-grow-1" style="min-width:140px;" aria-label="Gaya Bahasa Caption AI">
                            <option value="santai">Gaya Santai / IG &amp; TikTok</option>
                            <option value="formal">Gaya Formal (Korporat / Sekolah)</option>
                            <option value="wa_broadcast">Format Singkat WA Broadcast</option>
                            <option value="hard_sell">Promo Urgensi / Hard Sell</option>
                        </select>
                        <button type="button" id="btnAiCaption" class="btn btn-outline-primary btn-sm fw-semibold text-nowrap">
                            <i class="bi bi-stars me-1"></i>Variasi AI
                        </button>
                        <span id="csAiCaptionBadge" class="badge text-bg-light border d-none">AI</span>
                    </div>
                    <textarea id="csCaptionBox" class="form-control form-control-sm" rows="6"></textarea>
                </div>
            </div>
        </div>
    </div>
</main>

<!-- Modal Kirim ke WhatsApp Omnichannel -->
<div class="modal fade" id="csWaSendModal" tabindex="-1" aria-labelledby="csWaSendModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold" id="csWaSendModalLabel">
                    <i class="bi bi-whatsapp text-success me-1"></i>Kirim Konten ke WhatsApp
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <div class="text-center mb-3">
                    <img id="waModalThumb" src="" alt="Preview Konten">
                    <div id="waModalInfo" class="cs-hint mt-1"></div>
                </div>

                <div class="mb-2">
                    <div class="btn-group btn-group-sm w-100" role="group">
                        <input type="radio" class="btn-check" name="waTargetMode" id="waModeConv" value="conversation" checked>
                        <label class="btn btn-outline-success" for="waModeConv">Pilih Chat / Grup WA Terbaru</label>
                        <input type="radio" class="btn-check" name="waTargetMode" id="waModePhone" value="phone">
                        <label class="btn btn-outline-success" for="waModePhone">Kirim ke Nomor HP Baru</label>
                    </div>
                </div>

                <div id="waTargetConvWrap" class="mb-2">
                    <label class="form-label small fw-semibold mb-1">Percakapan / Grup Tujuan</label>
                    <select id="waConvSelect" class="form-select form-select-sm">
                        <option value="">Memuat daftar chat WA...</option>
                    </select>
                </div>

                <div id="waTargetPhoneWrap" class="row g-2 mb-2 d-none">
                    <div class="col-12 col-sm-6">
                        <label class="form-label small fw-semibold mb-1">Perangkat WA Pengirim</label>
                        <select id="waSessionSelect" class="form-select form-select-sm">
                            <option value="">Memuat perangkat...</option>
                        </select>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label small fw-semibold mb-1">Nomor WA Tujuan</label>
                        <input type="text" id="waPhoneInput" class="form-control form-control-sm" placeholder="0812xxxx / 62812xxxx">
                    </div>
                </div>

                <div class="mb-2">
                    <label class="form-label small fw-semibold mb-1">Caption Pesan</label>
                    <textarea id="waCaptionInput" class="form-control form-control-sm" rows="4"></textarea>
                </div>

                <div id="waSendAlert" class="alert py-2 px-3 small mb-0 d-none"></div>
            </div>
            <div class="modal-footer py-2 justify-content-between flex-wrap gap-2">
                <a id="waWebFallbackBtn" href="https://wa.me/" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-box-arrow-up-right me-1"></i>Buka WA Web (Teks)
                </a>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Tutup</button>
                    <button type="button" id="btnConfirmWaSend" class="btn btn-success btn-sm fw-semibold">
                        <i class="bi bi-send me-1"></i>Kirim via WA Omnichannel
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
window.VST_CONTENT_STUDIO = <?= json_encode($studioConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="<?= e(APP_URL) ?>/assets/js/content_studio.js?v=<?= $jsVer ?>"></script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
