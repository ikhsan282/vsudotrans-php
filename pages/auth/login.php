<?php
require_once __DIR__ . '/../../config/config.php';

// Sudah login (atau punya cookie Ingat saya yang valid): langsung ke dashboard.
if (empty($_SESSION['user_id'])) {
    remember_try_auto_login();
}
if (!empty($_SESSION['user_id'])) {
    redirect('pages/dashboard/index.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');
    $remember = !empty($_POST['remember']);

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $error = login_user($username, $password, $remember);
        if ($error === null) {
            redirect('pages/dashboard/index.php');
        }
    }
}
?><!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk — <?= e(APP_NAME) ?></title>
    <?= vst_brand_head_tags([
        'robots'        => 'noindex, nofollow',
        'manifest'      => true,
        'apple_web_app' => true,
        'og_title'      => 'Masuk Staff — ' . APP_NAME,
        'og_desc'       => 'Portal login internal operasional travel, rental armada, paket wisata, keuangan, dan omnichannel WhatsApp ' . APP_NAME . '.',
        'og_url'        => rtrim(APP_URL, '/') . '/pages/auth/login.php',
    ]) ?>
    <script>
      (function(){try{var t=localStorage.getItem('vst_theme');if(!t)t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';document.documentElement.setAttribute('data-bs-theme',t);}catch(e){}})();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.2/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?= e(APP_URL) ?>/assets/css/style.css?v=<?= (int) @filemtime(__DIR__ . '/../../assets/css/style.css') ?>" rel="stylesheet">
    <link href="<?= e(APP_URL) ?>/assets/css/login.css?v=<?= (int) @filemtime(__DIR__ . '/../../assets/css/login.css') ?>" rel="stylesheet">
    <script defer src="<?= e(APP_URL) ?>/assets/js/login_scene.js?v=<?= (int) @filemtime(__DIR__ . '/../../assets/js/login_scene.js') ?>"></script>
</head>
<body class="lgx-body">
<div id="loginPage" class="lgx">
    <!-- ================= KIRI: Story & Interactive Transport Stage ================= -->
    <section class="lgx-story" id="lgxStory" aria-label="VSudoTrans Fleet & Operations Platform">
        <svg class="lgx-contours" viewBox="0 0 700 900" fill="none" aria-hidden="true">
            <g stroke="#93c5fd" stroke-width=".75">
                <ellipse cx="580" cy="240" rx="200" ry="340" transform="rotate(-28 580 240)" />
                <ellipse cx="580" cy="240" rx="245" ry="388" transform="rotate(-28 580 240)" />
                <ellipse cx="580" cy="240" rx="290" ry="436" transform="rotate(-28 580 240)" />
                <ellipse cx="580" cy="240" rx="335" ry="484" transform="rotate(-28 580 240)" />
                <ellipse cx="580" cy="240" rx="380" ry="532" transform="rotate(-28 580 240)" />
            </g>
        </svg>

        <!-- Pembatas gelombang SVG kanan + garis aksen emas -->
        <svg class="lgx-seam" viewBox="0 0 50 1000" preserveAspectRatio="none" aria-hidden="true">
            <path class="lgx-seam-fill" d="M50 0H36C12 180 44 330 24 500S8 820 38 1000H50Z" />
            <path d="M36 0C12 180 44 330 24 500S8 820 38 1000" fill="none" stroke="#f59e0b" stroke-opacity=".8"
                  stroke-width="1.8" vector-effect="non-scaling-stroke" />
        </svg>

        <header class="lgx-intro" id="lgxBrand">
            <div class="lgx-tilt" id="lgxTilt">
                <div class="lgx-logo">
                    <img src="<?= e(APP_URL) ?>/assets/brand/logo-transmandiri.png" alt="<?= e(APP_NAME) ?>">
                </div>
                <div class="lgx-brand-copy">
                    <p class="lgx-kicker">Travel &middot; Rental &middot; Wisata, Terpadu</p>
                    <h1 class="lgx-title">
                        <span>VSudoTrans</span>
                        <span class="lgx-t2">Travel, Rental, Wisata &amp; Finance ERP</span>
                    </h1>
                </div>
            </div>
            <p class="lgx-lead">Satu kendali terpadu untuk pemesanan travel antar-kota, sewa armada multi-hari, paket wisata Open/Private Trip, kalender dispatch, kas, QRIS, hingga Inbox WhatsApp.</p>
        </header>

        <div class="lgx-stage">
            <div class="lgx-scene" id="lgxScene" role="img"
                 aria-label="Ilustrasi panggung interaktif armada travel, sewa kendaraan, paket wisata, dispatch WhatsApp, dan keuangan VSudoTrans.">
                <svg class="lgx-back" viewBox="0 0 800 450" aria-hidden="true">
                    <ellipse cx="400" cy="232" rx="336" ry="150" fill="none" stroke="#93c5fd" stroke-opacity=".14" transform="rotate(-12 400 232)" />
                    <ellipse cx="400" cy="232" rx="304" ry="118" fill="none" stroke="#93c5fd" stroke-opacity=".18" transform="rotate(14 400 232)" />
                    <circle cx="400" cy="224" r="214" fill="none" stroke="#bfdbfe" stroke-opacity=".22" />
                </svg>

                <div class="lgx-orbit" aria-hidden="true"></div>
                <i class="lgx-spark" style="--x:25%;--y:10%" aria-hidden="true"></i>
                <i class="lgx-spark" style="--x:74%;--y:7%;--d:-1.4s" aria-hidden="true"></i>
                <i class="lgx-spark" style="--x:21%;--y:54%;--d:-2.6s" aria-hidden="true"></i>
                <i class="lgx-spark" style="--x:79%;--y:59%;--d:-.7s" aria-hidden="true"></i>

                <!-- Garis konektor kartu melayang ↔ panggung utama -->
                <svg class="lgx-links" viewBox="0 0 800 450" aria-hidden="true">
                    <path class="lk" d="M174 62C206 62 220 82 246 102M174 205C194 205 200 205 210 205M174 345C194 345 202 332 212 320M626 62C594 62 580 82 554 102M626 205C606 205 600 205 590 205M626 345C606 345 598 332 588 320" />
                    <path class="fl" d="M174 62C206 62 220 82 246 102M174 205C194 205 200 205 210 205M174 345C194 345 202 332 212 320M626 62C594 62 580 82 554 102M626 205C606 205 600 205 590 205M626 345C606 345 598 332 588 320" />
                    <g fill="#fbbf24">
                        <circle cx="246" cy="102" r="2.8" />
                        <circle cx="210" cy="205" r="2.8" />
                        <circle cx="212" cy="320" r="2.8" />
                        <circle cx="554" cy="102" r="2.8" />
                        <circle cx="590" cy="205" r="2.8" />
                        <circle cx="588" cy="320" r="2.8" />
                    </g>
                </svg>

                <!-- Jendela lengkung: 5 Adegan Animasi Layanan (Travel, Rental, Wisata, Dispatch/WA, Keuangan) -->
                <div class="lgx-arch" aria-hidden="true">
                    <!-- Adegan 0: Travel Antar-Kota -->
                    <div class="lgx-arch-layer is-active" data-scene="0">
                        <span class="lgx-arch-pill"><i class="bi bi-ticket-perforated-fill text-info"></i>Travel Antar-Kota</span>
                        <svg class="lgx-arch-svg" viewBox="0 0 400 340" preserveAspectRatio="xMidYMid slice">
                            <defs>
                                <linearGradient id="vstSkyTrv" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#071a38" />
                                    <stop offset=".48" stop-color="#13407c" />
                                    <stop offset=".85" stop-color="#2563eb" />
                                    <stop offset="1" stop-color="#f59e0b" stop-opacity=".35" />
                                </linearGradient>
                                <radialGradient id="vstGlowTrv">
                                    <stop offset="0" stop-color="#fde68a" stop-opacity=".9" />
                                    <stop offset=".45" stop-color="#38bdf8" stop-opacity=".32" />
                                    <stop offset="1" stop-color="#0b2550" stop-opacity="0" />
                                </radialGradient>
                                <linearGradient id="vstRoadTrv" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#1e293b" />
                                    <stop offset="1" stop-color="#090f1d" />
                                </linearGradient>
                            </defs>
                            <rect width="400" height="340" fill="url(#vstSkyTrv)" />
                            <circle cx="200" cy="175" r="125" fill="url(#vstGlowTrv)" />
                            <g fill="#0c244b" opacity=".88">
                                <rect x="26" y="135" width="26" height="90" rx="2" />
                                <rect x="58" y="114" width="32" height="111" rx="2" />
                                <rect x="96" y="148" width="22" height="77" rx="2" />
                                <rect x="280" y="128" width="28" height="97" rx="2" />
                                <rect x="314" y="106" width="34" height="119" rx="2" />
                                <rect x="354" y="142" width="24" height="83" rx="2" />
                            </g>
                            <path d="M55 156Q200 72 345 148" fill="none" stroke="#7dd3fc" stroke-width="1.8" stroke-dasharray="5 5" opacity=".75" />
                            <circle cx="55" cy="156" r="5" fill="#fbbf24" />
                            <circle cx="55" cy="156" r="6" fill="none" stroke="#fbbf24" stroke-width="1.5" class="lgx-hub-ping" />
                            <circle cx="345" cy="148" r="5" fill="#38bdf8" />
                            <circle cx="345" cy="148" r="6" fill="none" stroke="#38bdf8" stroke-width="1.5" class="lgx-hub-ping" />
                            <path d="M0 220H400V340H0Z" fill="url(#vstRoadTrv)" />
                            <path d="M0 220H400" stroke="#38bdf8" stroke-opacity=".45" stroke-width="2" />
                            <path class="lgx-road-dash" d="M-40 265H440" fill="none" stroke="#fbbf24" stroke-width="3" stroke-linecap="round" stroke-dasharray="48 36" opacity=".82" />
                            <g class="lgx-shuttle">
                                <ellipse cx="200" cy="252" rx="92" ry="7" fill="#020617" opacity=".55" />
                                <path d="M114 238V194C114 182 124 176 138 176H248C268 176 286 190 290 212V238C290 242 286 244 282 244H120C116 244 114 242 114 238Z"
                                      fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                                <path d="M114 218H290" stroke="#1d4ed8" stroke-width="5" />
                                <path d="M114 224H288" stroke="#f59e0b" stroke-width="2.2" />
                                <rect x="126" y="184" width="32" height="24" rx="4" fill="#0f172a" />
                                <rect x="164" y="184" width="34" height="24" rx="4" fill="#0f172a" />
                                <rect x="204" y="184" width="34" height="24" rx="4" fill="#0f172a" />
                                <path d="M244 184H267C275 184 281 192 283 208H244Z" fill="#1e293b" />
                                <path d="M289 230L355 218V244L289 236Z" fill="#fde68a" opacity=".24" />
                                <rect x="284" y="228" width="6" height="7" rx="2" fill="#fef08a" />
                                <g class="lgx-wheel-spin">
                                    <circle cx="152" cy="244" r="14" fill="#0f172a" stroke="#475569" stroke-width="2" />
                                    <circle cx="152" cy="244" r="6" fill="#cbd5e1" />
                                    <path d="M146 244H158M152 238V250" stroke="#475569" stroke-width="1.5" />
                                </g>
                                <g class="lgx-wheel-spin">
                                    <circle cx="256" cy="244" r="14" fill="#0f172a" stroke="#475569" stroke-width="2" />
                                    <circle cx="256" cy="244" r="6" fill="#cbd5e1" />
                                    <path d="M250 244H262M256 238V250" stroke="#475569" stroke-width="1.5" />
                                </g>
                            </g>
                        </svg>
                    </div>

                    <!-- Adegan 1: Rental & Charter Multi-Hari -->
                    <div class="lgx-arch-layer" data-scene="1">
                        <span class="lgx-arch-pill"><i class="bi bi-car-front-fill text-warning"></i>Rental &amp; Charter</span>
                        <svg class="lgx-arch-svg" viewBox="0 0 400 340" preserveAspectRatio="xMidYMid slice">
                            <defs>
                                <linearGradient id="vstSkyRnt" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#0f172a" />
                                    <stop offset=".5" stop-color="#1e1b4b" />
                                    <stop offset=".85" stop-color="#312e81" />
                                    <stop offset="1" stop-color="#f59e0b" stop-opacity=".38" />
                                </linearGradient>
                                <radialGradient id="vstGlowRnt">
                                    <stop offset="0" stop-color="#fbbf24" stop-opacity=".65" />
                                    <stop offset=".55" stop-color="#6366f1" stop-opacity=".28" />
                                    <stop offset="1" stop-color="#0f172a" stop-opacity="0" />
                                </radialGradient>
                                <linearGradient id="vstRoadRnt" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#1e293b" />
                                    <stop offset="1" stop-color="#090d16" />
                                </linearGradient>
                                <linearGradient id="vstCarBody" x1="0" y1="0" x2="1" y2="1">
                                    <stop offset="0" stop-color="#f8fafc" />
                                    <stop offset="1" stop-color="#cbd5e1" />
                                </linearGradient>
                            </defs>
                            <rect width="400" height="340" fill="url(#vstSkyRnt)" />
                            <circle cx="205" cy="160" r="130" fill="url(#vstGlowRnt)" />
                            <!-- Grid Kalender Jadwal Armada -->
                            <g stroke="#818cf8" stroke-opacity=".2" stroke-width="1">
                                <rect x="44" y="84" width="312" height="92" rx="10" fill="rgba(15,23,42,.35)" />
                                <line x1="122" y1="84" x2="122" y2="176" />
                                <line x1="200" y1="84" x2="200" y2="176" />
                                <line x1="278" y1="84" x2="278" y2="176" />
                                <line x1="44" y1="114" x2="356" y2="114" />
                                <line x1="44" y1="145" x2="356" y2="145" />
                            </g>
                            <!-- Bar Jadwal Multi-Hari & Guard Anti Bentrok -->
                            <rect x="54" y="120" width="136" height="18" rx="6" fill="#38bdf8" fill-opacity=".28" stroke="#38bdf8" stroke-width="1.2" />
                            <rect x="208" y="120" width="138" height="18" rx="6" fill="#22c55e" fill-opacity=".28" stroke="#4ade80" stroke-width="1.2" />
                            <rect x="130" y="151" width="140" height="18" rx="6" fill="#fbbf24" fill-opacity=".26" stroke="#fbbf24" stroke-width="1.2" />
                            <g transform="translate(296,92)">
                                <circle cx="14" cy="14" r="11" fill="#16a34a" />
                                <path d="M9 14.5l3.2 3.2 6.8-7" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
                                <circle cx="14" cy="14" r="11" fill="none" stroke="#4ade80" stroke-width="1.5" class="lgx-hub-ping" />
                            </g>
                            <!-- Jalan Raya -->
                            <path d="M0 220H400V340H0Z" fill="url(#vstRoadRnt)" />
                            <path d="M0 220H400" stroke="#fbbf24" stroke-opacity=".45" stroke-width="2" />
                            <path class="lgx-road-dash" d="M-40 266H440" fill="none" stroke="#e2e8f0" stroke-width="2.8" stroke-linecap="round" stroke-dasharray="42 36" opacity=".68" />
                            <!-- Unit MPV / SUV Executive Rental -->
                            <g class="lgx-shuttle">
                                <ellipse cx="202" cy="252" rx="88" ry="7" fill="#020617" opacity=".58" />
                                <path d="M112 238V214C112 206 118 198 130 194L156 180C165 175 178 174 196 174H232C246 174 258 180 268 195L288 206C294 210 296 218 296 226V238C296 242 292 244 286 244H120C115 244 112 242 112 238Z"
                                      fill="url(#vstCarBody)" stroke="#94a3b8" stroke-width="1.5" />
                                <path d="M116 221H295" stroke="#1e293b" stroke-width="2.2" opacity=".45" />
                                <path d="M122 226H290" stroke="#f59e0b" stroke-width="2.5" />
                                <!-- Kaca Jendela MPV -->
                                <path d="M140 198L161 182H196V204H136Z" fill="#0f172a" />
                                <rect x="202" y="182" width="30" height="22" rx="3" fill="#0f172a" />
                                <path d="M238 182H248C255 182 262 189 266 204H238Z" fill="#1e293b" />
                                <!-- Sorot Lampu LED -->
                                <path d="M294 222L364 210V242L294 232Z" fill="#fef08a" opacity=".24" />
                                <rect x="288" y="218" width="8" height="6" rx="2" fill="#fef08a" />
                                <!-- Roda Alloy -->
                                <g class="lgx-wheel-spin">
                                    <circle cx="152" cy="244" r="15" fill="#0f172a" stroke="#64748b" stroke-width="2" />
                                    <circle cx="152" cy="244" r="7" fill="#e2e8f0" />
                                    <path d="M146 244H158M152 238V250M148 240L156 248M156 240L148 248" stroke="#334155" stroke-width="1.3" />
                                </g>
                                <g class="lgx-wheel-spin">
                                    <circle cx="262" cy="244" r="15" fill="#0f172a" stroke="#64748b" stroke-width="2" />
                                    <circle cx="262" cy="244" r="7" fill="#e2e8f0" />
                                    <path d="M256 244H268M262 238V250M258 240L266 248M266 240L258 248" stroke="#334155" stroke-width="1.3" />
                                </g>
                            </g>
                        </svg>
                    </div>

                    <!-- Adegan 2: Paket Wisata (Pulau, Gunung, Kapal Speedboat) -->
                    <div class="lgx-arch-layer" data-scene="2">
                        <span class="lgx-arch-pill"><i class="bi bi-compass-fill text-success"></i>Paket Wisata &amp; Trip</span>
                        <svg class="lgx-arch-svg" viewBox="0 0 400 340" preserveAspectRatio="xMidYMid slice">
                            <defs>
                                <linearGradient id="vstSkyWst" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#06283d" />
                                    <stop offset=".45" stop-color="#0f766e" />
                                    <stop offset=".8" stop-color="#f59e0b" stop-opacity=".75" />
                                    <stop offset="1" stop-color="#fb7185" stop-opacity=".55" />
                                </linearGradient>
                                <radialGradient id="vstSunWst">
                                    <stop offset="0" stop-color="#fef08a" />
                                    <stop offset=".55" stop-color="#f59e0b" stop-opacity=".55" />
                                    <stop offset="1" stop-color="#f59e0b" stop-opacity="0" />
                                </radialGradient>
                                <linearGradient id="vstSeaWst" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#0d9488" />
                                    <stop offset=".45" stop-color="#0369a1" />
                                    <stop offset="1" stop-color="#082f49" />
                                </linearGradient>
                                <linearGradient id="vstBoatHull" x1="0" y1="0" x2="1" y2="0">
                                    <stop offset="0" stop-color="#ffffff" />
                                    <stop offset="1" stop-color="#e2e8f0" />
                                </linearGradient>
                            </defs>
                            <rect width="400" height="340" fill="url(#vstSkyWst)" />
                            <!-- Matahari Senja Tropis & Sinar -->
                            <circle cx="200" cy="166" r="90" fill="url(#vstSunWst)" />
                            <g class="lgx-sun-rays" stroke="#fde68a" stroke-opacity=".34" stroke-width="2" stroke-linecap="round">
                                <line x1="200" y1="100" x2="200" y2="116" />
                                <line x1="200" y1="216" x2="200" y2="232" />
                                <line x1="134" y1="166" x2="150" y2="166" />
                                <line x1="250" y1="166" x2="266" y2="166" />
                                <line x1="153" y1="119" x2="165" y2="131" />
                                <line x1="235" y1="201" x2="247" y2="213" />
                                <line x1="247" y1="119" x2="235" y2="131" />
                                <line x1="165" y1="201" x2="153" y2="213" />
                            </g>
                            <circle cx="200" cy="166" r="34" fill="#fde68a" opacity=".95" />
                            <!-- Siluet Pulau & Pegunungan -->
                            <path d="M0 218Q52 178 112 204Q154 220 185 218H0Z" fill="#064e3b" opacity=".9" />
                            <path d="M235 218Q290 156 346 184Q376 198 400 190V218Z" fill="#065f46" opacity=".92" />
                            <!-- Pohon Kelapa Tropis -->
                            <path d="M74 202Q66 174 56 154" fill="none" stroke="#022c22" stroke-width="3.2" stroke-linecap="round" />
                            <path d="M56 154Q38 148 30 162M56 154Q44 138 58 130M56 154Q74 142 82 154M56 154Q70 158 74 170" fill="none" stroke="#022c22" stroke-width="2.4" stroke-linecap="round" />
                            <!-- Burung Camar -->
                            <path d="M126 118Q133 112 138 118Q144 112 150 118M276 108Q281 103 285 108Q290 103 295 108" fill="none" stroke="#fef3c7" stroke-width="1.7" stroke-linecap="round" opacity=".82" />
                            <!-- Lautan Tropis -->
                            <path d="M0 216H400V340H0Z" fill="url(#vstSeaWst)" />
                            <path class="lgx-wave-1" d="M-40 232Q10 225 60 232T160 232T260 232T360 232T440 232" fill="none" stroke="#99f6e4" stroke-width="1.8" stroke-opacity=".52" />
                            <!-- Speedboat / Kapal Wisata -->
                            <g class="lgx-boat">
                                <ellipse cx="202" cy="260" rx="84" ry="7" fill="#042f2e" opacity=".45" />
                                <!-- Buih air belakang kapal -->
                                <path d="M98 256H130M88 262H126" stroke="#ccfbf1" stroke-width="2" stroke-linecap="round" opacity=".7" />
                                <!-- Lambung kapal -->
                                <path d="M128 242H268L292 224L276 254C272 259 266 261 258 261H144C135 261 130 256 128 242Z"
                                      fill="url(#vstBoatHull)" stroke="#94a3b8" stroke-width="1.3" />
                                <path d="M132 248H280" stroke="#0d9488" stroke-width="4" />
                                <path d="M136 252H275" stroke="#f59e0b" stroke-width="2" />
                                <!-- Kabin & Kanopi Wisatawan -->
                                <path d="M152 242L164 218H226L242 242Z" fill="#0f172a" opacity=".9" />
                                <path d="M168 223H192V238H160Z" fill="#38bdf8" opacity=".68" />
                                <path d="M198 223H223L232 238H198Z" fill="#38bdf8" opacity=".68" />
                                <path d="M158 216H232" stroke="#f8fafc" stroke-width="3" stroke-linecap="round" />
                                <!-- Bendera Wisata -->
                                <line x1="158" y1="216" x2="158" y2="198" stroke="#f8fafc" stroke-width="1.8" />
                                <path d="M158 198L174 203L158 208Z" fill="#f59e0b" />
                            </g>
                            <path class="lgx-wave-2" d="M-40 274Q20 267 80 274T200 274T320 274T440 274" fill="none" stroke="#5eead4" stroke-width="2" stroke-opacity=".48" />
                        </svg>
                    </div>

                    <!-- Adegan 3: Kalender Dispatch & Omnichannel WhatsApp -->
                    <div class="lgx-arch-layer" data-scene="3">
                        <span class="lgx-arch-pill"><i class="bi bi-whatsapp text-success"></i>Dispatch &amp; Inbox WA</span>
                        <svg class="lgx-arch-svg" viewBox="0 0 400 340" preserveAspectRatio="xMidYMid slice">
                            <defs>
                                <linearGradient id="vstBgDsp" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#06142e" />
                                    <stop offset=".6" stop-color="#0c2b4d" />
                                    <stop offset="1" stop-color="#064e3b" stop-opacity=".7" />
                                </linearGradient>
                                <radialGradient id="vstGlowDsp">
                                    <stop offset="0" stop-color="#22c55e" stop-opacity=".42" />
                                    <stop offset=".55" stop-color="#38bdf8" stop-opacity=".22" />
                                    <stop offset="1" stop-color="#06142e" stop-opacity="0" />
                                </radialGradient>
                            </defs>
                            <rect width="400" height="340" fill="url(#vstBgDsp)" />
                            <circle cx="200" cy="175" r="135" fill="url(#vstGlowDsp)" />
                            <!-- Radar Dispatch -->
                            <circle cx="200" cy="175" r="46" fill="none" stroke="#38bdf8" stroke-opacity=".35" stroke-width="1.2" />
                            <circle cx="200" cy="175" r="88" fill="none" stroke="#38bdf8" stroke-opacity=".24" stroke-width="1.2" stroke-dasharray="4 6" />
                            <circle cx="200" cy="175" r="130" fill="none" stroke="#22c55e" stroke-opacity=".2" stroke-width="1.2" />
                            <circle cx="200" cy="175" r="36" fill="none" stroke="#4ade80" stroke-width="1.8" class="lgx-radar-ring" />
                            <!-- Jalur Koneksi Antar Layanan -->
                            <path d="M98 148Q150 112 200 175Q256 122 308 150M98 148Q200 245 308 150"
                                  fill="none" stroke="#7dd3fc" stroke-width="1.8" stroke-dasharray="5 5" opacity=".75" />
                            <!-- Node Hub Travel (Biru) -->
                            <circle cx="98" cy="148" r="11" fill="#1d4ed8" stroke="#93c5fd" stroke-width="2" />
                            <circle cx="98" cy="148" r="11" fill="none" stroke="#60a5fa" stroke-width="1.5" class="lgx-hub-ping" />
                            <!-- Node Hub Rental (Amber) -->
                            <circle cx="200" cy="175" r="14" fill="#16a34a" stroke="#86efac" stroke-width="2" />
                            <path d="M194 175.5l4 4 8-8" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" />
                            <!-- Node Hub Wisata (Emerald) -->
                            <circle cx="308" cy="150" r="11" fill="#0d9488" stroke="#5eead4" stroke-width="2" />
                            <circle cx="308" cy="150" r="11" fill="none" stroke="#2dd4bf" stroke-width="1.5" class="lgx-hub-ping" />
                            <!-- Gelembung Chat WhatsApp & Tiket Terkirim -->
                            <g transform="translate(86,216)">
                                <rect width="128" height="36" rx="10" fill="rgba(15,23,42,.86)" stroke="#22c55e" stroke-opacity=".6" stroke-width="1.2" />
                                <circle cx="18" cy="18" r="7" fill="#22c55e" />
                                <rect x="32" y="11" width="76" height="5" rx="2.5" fill="#e2e8f0" opacity=".9" />
                                <rect x="32" y="21" width="52" height="4" rx="2" fill="#94a3b8" opacity=".8" />
                            </g>
                            <g transform="translate(198,96)">
                                <rect width="116" height="32" rx="10" fill="rgba(15,23,42,.86)" stroke="#fbbf24" stroke-opacity=".6" stroke-width="1.2" />
                                <circle cx="16" cy="16" r="5" fill="#fbbf24" />
                                <rect x="28" y="10" width="70" height="4.5" rx="2" fill="#fef3c7" opacity=".92" />
                                <rect x="28" y="19" width="46" height="4" rx="2" fill="#cbd5e1" opacity=".75" />
                            </g>
                        </svg>
                    </div>

                    <!-- Adegan 4: Keuangan, QRIS & Laba Kategori -->
                    <div class="lgx-arch-layer" data-scene="4">
                        <span class="lgx-arch-pill"><i class="bi bi-qr-code-scan text-warning"></i>Keuangan &amp; QRIS</span>
                        <svg class="lgx-arch-svg" viewBox="0 0 400 340" preserveAspectRatio="xMidYMid slice">
                            <defs>
                                <linearGradient id="vstBgFin" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#09152b" />
                                    <stop offset=".55" stop-color="#11284b" />
                                    <stop offset="1" stop-color="#1e1b4b" />
                                </linearGradient>
                                <radialGradient id="vstGlowFin">
                                    <stop offset="0" stop-color="#fbbf24" stop-opacity=".42" />
                                    <stop offset=".55" stop-color="#38bdf8" stop-opacity=".22" />
                                    <stop offset="1" stop-color="#09152b" stop-opacity="0" />
                                </radialGradient>
                                <linearGradient id="vstBarGrad" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#38bdf8" />
                                    <stop offset="1" stop-color="#1d4ed8" />
                                </linearGradient>
                                <linearGradient id="vstScanBeam" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0" stop-color="#4ade80" stop-opacity="0" />
                                    <stop offset=".5" stop-color="#4ade80" stop-opacity=".95" />
                                    <stop offset="1" stop-color="#4ade80" stop-opacity="0" />
                                </linearGradient>
                            </defs>
                            <rect width="400" height="340" fill="url(#vstBgFin)" />
                            <circle cx="200" cy="168" r="130" fill="url(#vstGlowFin)" />
                            <!-- Grafik Bar Laba 3 Kategori (Travel, Rental, Wisata) -->
                            <rect x="64" y="96" width="164" height="142" rx="12" fill="rgba(15,23,42,.72)" stroke="#38bdf8" stroke-opacity=".35" stroke-width="1.2" />
                            <line x1="80" y1="214" x2="212" y2="214" stroke="#475569" stroke-width="1.2" />
                            <rect class="lgx-fin-bar" x="88" y="156" width="22" height="58" rx="4" fill="url(#vstBarGrad)" />
                            <rect class="lgx-fin-bar" style="animation-delay:-.8s" x="122" y="138" width="22" height="76" rx="4" fill="#fbbf24" opacity=".92" />
                            <rect class="lgx-fin-bar" style="animation-delay:-1.6s" x="156" y="122" width="22" height="92" rx="4" fill="#2dd4bf" opacity=".92" />
                            <rect class="lgx-fin-bar" style="animation-delay:-2.2s" x="190" y="144" width="18" height="70" rx="4" fill="#60a5fa" opacity=".85" />
                            <path d="M88 148L124 128L162 112L204 120" fill="none" stroke="#fde68a" stroke-width="2.2" stroke-linecap="round" />
                            <circle cx="162" cy="112" r="4" fill="#fde68a" />
                            <!-- Kartu QRIS Scan Dinamis -->
                            <g transform="translate(242,102)">
                                <rect width="98" height="114" rx="12" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1.5" />
                                <rect x="14" y="14" width="70" height="70" rx="6" fill="#ffffff" stroke="#e2e8f0" />
                                <!-- Pola QR Sederhana -->
                                <rect x="20" y="20" width="18" height="18" rx="2" fill="none" stroke="#0f172a" stroke-width="3" />
                                <rect x="25" y="25" width="8" height="8" fill="#0f172a" />
                                <rect x="60" y="20" width="18" height="18" rx="2" fill="none" stroke="#0f172a" stroke-width="3" />
                                <rect x="65" y="25" width="8" height="8" fill="#0f172a" />
                                <rect x="20" y="60" width="18" height="18" rx="2" fill="none" stroke="#0f172a" stroke-width="3" />
                                <rect x="25" y="65" width="8" height="8" fill="#0f172a" />
                                <rect x="44" y="24" width="10" height="10" fill="#0f172a" />
                                <rect x="44" y="42" width="14" height="14" fill="#1d4ed8" />
                                <rect x="62" y="46" width="14" height="10" fill="#0f172a" />
                                <rect x="44" y="62" width="12" height="14" fill="#0f172a" />
                                <rect x="62" y="64" width="14" height="12" fill="#0f172a" />
                                <!-- Garis Laser Scan QRIS -->
                                <rect class="lgx-qris-scan" x="14" y="18" width="70" height="8" rx="4" fill="url(#vstScanBeam)" />
                                <rect x="22" y="92" width="54" height="12" rx="6" fill="#dcfce7" />
                                <text x="49" y="101" text-anchor="middle" font-size="8" font-weight="700" fill="#15803d">QRIS LUNAS</text>
                            </g>
                        </svg>
                    </div>
                </div>

                <!-- 4 Floating Sky Mini KPI Pills -->
                <div class="lgx-sky lgx-sky--0" style="--d:0s" aria-hidden="true">
                    <span>Okupansi Armada</span>
                    <span class="sk-donut"></span>
                </div>
                <div class="lgx-sky lgx-sky--1" style="--d:-2s" aria-hidden="true">
                    <span>Trip &amp; Wisata</span>
                    <span class="sk-bars"><i style="--h:52%"></i><i style="--h:80%"></i><i style="--h:68%"></i><i style="--h:94%"></i></span>
                </div>
                <div class="lgx-sky lgx-sky--2" style="--d:-3.6s" aria-hidden="true">
                    <span>Arus Kas</span>
                    <span class="sk-line"><svg viewBox="0 0 60 20" preserveAspectRatio="none"><path d="M0 16L12 13 24 14 36 8 48 9 60 4" /></svg></span>
                </div>
                <div class="lgx-sky lgx-sky--3" style="--d:-1.2s" aria-hidden="true">
                    <span class="sk-dot-live"></span>
                    <span>Dispatch &amp; WA Live</span>
                </div>

                <!-- 6 Floating Dashboard Preview Tiles (klik untuk lompat ke bab terkait) -->
                <button type="button" class="lgx-tile lgx-tile--trv" data-k="0" data-step="0" title="Lihat Travel &amp; E-Tiket">
                    <span class="lgx-ti"><i class="bi bi-ticket-perforated"></i></span>
                    <span class="lgx-tt"><b>Travel &amp; E-Tiket</b><small>Multi-penumpang &amp; rute</small></span>
                </button>
                <button type="button" class="lgx-tile lgx-tile--rnt" data-k="1" data-step="1" title="Lihat Rental &amp; Charter">
                    <span class="lgx-ti"><i class="bi bi-car-front"></i></span>
                    <span class="lgx-tt"><b>Rental &amp; Charter</b><small>Guard anti bentrok unit</small></span>
                </button>
                <button type="button" class="lgx-tile lgx-tile--wst" data-k="2" data-step="2" title="Lihat Paket Wisata">
                    <span class="lgx-ti"><i class="bi bi-compass"></i></span>
                    <span class="lgx-tt"><b>Paket Wisata</b><small>Open/Private trip &amp; kuota</small></span>
                </button>
                <button type="button" class="lgx-tile lgx-tile--dsp" data-k="3" data-step="3" title="Lihat Dispatch &amp; Inbox WA">
                    <span class="lgx-ti"><i class="bi bi-whatsapp"></i></span>
                    <span class="lgx-tt"><b>Dispatch &amp; WA</b><small>Kalender armada &amp; Inbox</small></span>
                </button>
                <button type="button" class="lgx-tile lgx-tile--fin" data-k="4" data-step="4" title="Lihat QRIS &amp; Buku Kas">
                    <span class="lgx-ti"><i class="bi bi-qr-code-scan"></i></span>
                    <span class="lgx-tt"><b>QRIS &amp; Buku Kas</b><small>Pelunasan &amp; piutang</small></span>
                </button>
                <button type="button" class="lgx-tile lgx-tile--rpt" data-k="4,2,0" data-step="4" title="Lihat Laba Kategori">
                    <span class="lgx-ti"><i class="bi bi-bar-chart-line"></i></span>
                    <span class="lgx-tt"><b>Laba Kategori</b><small>Travel, Rental &amp; Wisata</small></span>
                </button>

                <!-- Spotlight Caption Card -->
                <div class="lgx-caption--float" id="lgxCaption">
                    <span class="lgx-cap-no" id="lgxCapNo">01</span>
                    <div class="lgx-cap-txt" id="lgxCap" aria-live="polite">
                        <strong id="lgxCapTitle">Pemesanan Travel &amp; E-Tiket terintegrasi.</strong>
                        <p id="lgxCapDesc">Pemilihan rute antar-kota, banyak penumpang sekaligus, dan penerbitan E-Tiket otomatis.</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Stepper 5 Bab Interaktif -->
        <nav class="lgx-chapters" aria-label="Fitur Utama VSudoTrans">
            <button type="button" class="lgx-chap is-on" data-step="0" aria-pressed="true"><span>01</span>Travel &amp; E-Tiket</button>
            <button type="button" class="lgx-chap" data-step="1" aria-pressed="false"><span>02</span>Rental &amp; Charter</button>
            <button type="button" class="lgx-chap" data-step="2" aria-pressed="false"><span>03</span>Paket Wisata</button>
            <button type="button" class="lgx-chap" data-step="3" aria-pressed="false"><span>04</span>Dispatch &amp; WA</button>
            <button type="button" class="lgx-chap" data-step="4" aria-pressed="false"><span>05</span>Keuangan &amp; QRIS</button>
        </nav>
    </section>

    <!-- ================= KANAN: Panel Login ================= -->
    <button type="button" id="loginThemeToggle" class="btn btn-sm btn-outline-secondary lgx-theme-btn rounded-pill"
            aria-label="Ganti tema" title="Ganti tema">
        <i class="bi bi-moon-stars" aria-hidden="true"></i>
    </button>

    <section class="lgx-panel" aria-labelledby="lgxLoginTitle">
        <div class="lgx-card">
            <div class="lgx-login-brand">
                <span class="lgx-login-logo">
                    <img src="<?= e(APP_URL) ?>/assets/brand/logo-transmandiri.png" alt="" aria-hidden="true">
                </span>
                <div>
                    <p class="lgx-eyebrow"><?= e(APP_NAME) ?></p>
                    <h2 class="lgx-login-title" id="lgxLoginTitle">Panel Operasional</h2>
                </div>
            </div>

            <div class="lgx-hint">
                <svg viewBox="0 0 24 24" aria-hidden="true">
                    <circle cx="12" cy="12" r="9" />
                    <path d="M12 11v5M12 7.6v.2" />
                </svg>
                <span>Gunakan username dan kata sandi akun perusahaan Anda untuk masuk ke dashboard manajemen Travel, Bus, Rental &amp; Paket Wisata.</span>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-danger py-2 px-3 small d-flex align-items-center gap-2 lgx-alert mb-3" role="alert">
                    <i class="bi bi-exclamation-circle-fill flex-shrink-0" aria-hidden="true"></i>
                    <span><?= e($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="post" id="loginForm" autocomplete="off">
                <?= csrf_field() ?>

                <div class="lgx-input-group">
                    <label for="username" class="lgx-field-label">Username</label>
                    <div class="lgx-field">
                        <svg class="lgx-ic" viewBox="0 0 24 24" aria-hidden="true">
                            <circle cx="12" cy="8" r="3.6" />
                            <path d="M5 20.5v-1.2a7 7 0 0 1 14 0v1.2" />
                        </svg>
                        <input type="text" id="username" name="username" placeholder="nama@perusahaan.com atau username"
                               required autofocus value="<?= e($_POST['username'] ?? '') ?>">
                    </div>
                </div>

                <div class="lgx-input-group">
                    <label for="password" class="lgx-field-label">Password</label>
                    <div class="lgx-field">
                        <svg class="lgx-ic" viewBox="0 0 24 24" aria-hidden="true">
                            <rect x="5" y="10.5" width="14" height="10" rx="2.6" />
                            <path d="M8 10.5V7.6a4 4 0 0 1 8 0v2.9" />
                        </svg>
                        <input type="password" id="password" name="password" placeholder="Masukkan password Anda" required>
                        <button type="button" class="lgx-eye" id="toggleLoginPwd"
                                aria-label="Tampilkan atau sembunyikan password" aria-pressed="false"
                                title="Tampilkan / Sembunyikan Password">
                            <svg viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z" />
                                <circle cx="12" cy="12" r="3" />
                                <path class="lgx-eye-x" d="M4 4l16 16" />
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="lgx-remember-row">
                    <label class="lgx-check" for="remember">
                        <input type="checkbox" id="remember" name="remember" value="1"<?= !empty($_POST['remember']) ? ' checked' : '' ?>>
                        <span>Ingat saya selama 30 hari</span>
                    </label>
                </div>

                <button id="loginBtn" type="submit" class="lgx-submit">
                    Masuk <span class="arrow" aria-hidden="true">&rarr;</span>
                </button>
            </form>

            <div class="lgx-card-foot">
                <a href="<?= e(APP_URL) ?>/index.php" class="lgx-back-link">
                    <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Kembali ke Beranda
                </a>
            </div>
        </div>

        <p class="lgx-foot">&copy; <?= date('Y') ?> <?= e(APP_NAME) ?> &middot; Sistem Manajemen Transportasi Terpadu</p>
    </section>
</div>
<?= vst_pwa_sw_script() ?>
</body>
</html>
