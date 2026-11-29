<?php
require_once __DIR__ . '/../../../config/config.php';
require_permission('tour.view');
require_once __DIR__ . '/../_helpers.php';

tour_ensure_schema();
$cid       = active_company_id();
$canManage = can('tour.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'seed_pari') {
    require_permission('tour.manage');
    verify_csrf();
    $targetCid = $cid ?? (int) ($_POST['company_id'] ?? 0);
    if ($targetCid <= 0) {
        flash('error', 'Pilih perusahaan aktif terlebih dahulu.');
        redirect('pages/tour/packages/index.php');
    }
    assert_company_access($targetCid);
    $pkgId = tour_seed_pulau_pari_sample($targetCid, (string) ($_SESSION['username'] ?? 'admin'));
    audit('tour.package.seed', "Muat contoh Pulau Pari 2H1M (#{$pkgId})");
    flash('success', 'Paket contoh Private Trip Pulau Pari 2H1M (Start Kali Adem) berhasil dimuat.');
    redirect('pages/tour/packages/form.php?id=' . $pkgId);
}

$tripMode = trim((string) ($_GET['trip_mode'] ?? ''));
$q        = trim((string) ($_GET['q'] ?? ''));

[$wSql, $wTypes, $wParams] = company_scope('tp.company_id');
$where  = [$wSql !== '' ? $wSql : '1=1'];
$types  = $wTypes;
$params = $wParams;

if (in_array($tripMode, ['private', 'open_trip'], true)) {
    $where[]  = 'tp.trip_mode = ?';
    $types   .= 's';
    $params[] = $tripMode;
}
if ($q !== '') {
    $like     = '%' . $q . '%';
    $where[]  = '(tp.code LIKE ? OR tp.name LIKE ? OR tp.destination LIKE ? OR tp.meeting_point LIKE ?)';
    $types   .= 'ssss';
    array_push($params, $like, $like, $like, $like);
}

$sql = "SELECT tp.*, c.code AS company_code, c.name AS company_name,
        (SELECT COUNT(*) FROM tour_package_items tpi WHERE tpi.package_id = tp.id) AS item_count,
        (SELECT COUNT(*) FROM tour_package_tiers tpt WHERE tpt.package_id = tp.id) AS tier_count,
        (SELECT MIN(tpt.price_per_pax) FROM tour_package_tiers tpt WHERE tpt.package_id = tp.id) AS min_tier_price
    FROM tour_packages tp
    JOIN companies c ON c.id = tp.company_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY tp.is_active DESC, tp.trip_mode ASC, tp.name ASC";

$st = db()->prepare($sql);
if ($types !== '') {
    $st->bind_param($types, ...$params);
}
$st->execute();
$packages = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

// Preload brosur ID/EN per paket + cek apakah contoh Pulau Pari sudah ada di DB perusahaan aktif
$brochures     = [];
$hasSamplePari = false;
foreach ($packages as $pk) {
    $pid = (int) $pk['id'];
    $pcid = (int) $pk['company_id'];
    $brochures[$pid] = [
        'name' => (string) $pk['name'],
        'id'   => tour_generate_brochure_text($pid, $pcid, 'id'),
        'en'   => tour_generate_brochure_text($pid, $pcid, 'en'),
    ];
    if (strtoupper((string) ($pk['code'] ?? '')) === 'PARI-2H1M-PRV') {
        $hasSamplePari = true;
    }
}
if (!$hasSamplePari && $cid !== null) {
    $stSample = db()->prepare("SELECT 1 FROM tour_packages WHERE company_id = ? AND code = 'PARI-2H1M-PRV' LIMIT 1");
    $stSample->bind_param('i', $cid);
    $stSample->execute();
    $hasSamplePari = (bool) $stSample->get_result()->fetch_column();
    $stSample->close();
}

$actions = [];
if ($canManage) {
    $actions[] = ['label' => 'Tambah Paket Wisata', 'href' => 'pages/tour/packages/form.php', 'icon' => 'plus-lg', 'class' => 'btn btn-sm btn-primary'];
}

$active = 'tour_packages';
$title  = 'Katalog Paket Wisata';
require __DIR__ . '/../../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Katalog Paket Wisata',
        ['Dashboard' => 'pages/dashboard/index.php', 'Paket Wisata' => null, 'Katalog Paket Wisata' => null],
        [['text' => number_format(count($packages), 0, ',', '.') . ' Paket', 'class' => 'bg-light text-secondary border']],
        $actions
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form method="get" class="row g-2 align-items-center erp-filter-bar">
                <div class="col-12 col-md-5">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white text-muted"><i class="bi bi-search"></i></span>
                        <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Cari kode, nama paket, destinasi, meeting point...">
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <select name="trip_mode" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Semua Jenis Trip</option>
                        <option value="private" <?= $tripMode === 'private' ? 'selected' : '' ?>>Private Trip</option>
                        <option value="open_trip" <?= $tripMode === 'open_trip' ? 'selected' : '' ?>>Open Trip</option>
                    </select>
                </div>
                <div class="col-6 col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Filter</button>
                    <?php if ($q !== '' || $tripMode !== ''): ?>
                        <a href="index.php" class="btn btn-sm btn-outline-secondary">Reset</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <?php if ($canManage && $cid !== null && !$hasSamplePari): ?>
        <div class="alert alert-info py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" data-no-autodismiss>
            <div class="small">
                <i class="bi bi-lightbulb-fill me-1"></i>
                <strong>Template Siap Pakai:</strong> Muat contoh <em>Private Trip Pulau Pari 2H1M (Start Kali Adem)</em> lengkap dengan 18 komponen HPP/jual &amp; tier 2–12 pax.
            </div>
            <form method="post" class="m-0">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="seed_pari">
                <input type="hidden" name="company_id" value="<?= (int) $cid ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-magic me-1"></i>Muat Contoh Pulau Pari 2H1M</button>
            </form>
        </div>
    <?php endif; ?>

    <div class="row g-3">
        <?php if (!$packages): ?>
            <div class="col-12">
                <div class="card shadow-sm border-0">
                    <div class="card-body text-center text-muted py-5">
                        <i class="bi bi-compass fs-1 d-block mb-2 opacity-50"></i>
                        <div class="fw-semibold">Belum ada paket wisata tercatat.</div>
                        <div class="small mt-1">Klik <strong>Tambah Paket Wisata</strong> atau muat template contoh <strong>Pulau Pari 2H1M</strong> di atas.</div>
                    </div>
                </div>
            </div>
        <?php else: foreach ($packages as $pk):
            $pid = (int) $pk['id'];
            $priceHint = $pk['trip_mode'] === 'open_trip'
                ? (rupiah((float) $pk['open_trip_price']) . '/pax')
                : ($pk['min_tier_price'] ? ('Mulai ' . rupiah((float) $pk['min_tier_price']) . '/pax') : 'Kalkulator Komponen');
        ?>
            <div class="col-12 col-md-6 col-xl-4">
                <div class="card shadow-sm border-0 h-100 <?= empty($pk['is_active']) ? 'opacity-75' : '' ?>">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <div class="min-w-0">
                                <span class="badge bg-body-secondary text-body border small mb-1"><?= e((string) $pk['code']) ?></span>
                                <?= tour_mode_badge((string) $pk['trip_mode']) ?>
                                <?= tour_transport_badge((string) $pk['transport_mode']) ?>
                                <?php if (empty($pk['is_active'])): ?><span class="badge text-bg-secondary">Nonaktif</span><?php endif; ?>
                            </div>
                            <?php if ($cid === null): ?><span class="badge bg-light text-dark border"><?= e((string) $pk['company_code']) ?></span><?php endif; ?>
                        </div>
                        <h6 class="fw-bold mb-1"><?= e((string) $pk['name']) ?></h6>
                        <div class="small text-muted mb-2">
                            <i class="bi bi-geo-alt me-1"></i><?= e((string) ($pk['destination'] ?: '-')) ?>
                            · <?= (int) $pk['duration_days'] ?>H<?= (int) $pk['duration_nights'] ?>M
                        </div>
                        <div class="small text-muted mb-2">
                            <i class="bi bi-flag me-1"></i>Start: <?= e((string) ($pk['meeting_point'] ?: '-')) ?>
                        </div>
                        <div class="d-flex justify-content-between align-items-center bg-body-tertiary rounded p-2 mb-3 mt-auto">
                            <div>
                                <div class="text-muted" style="font-size:.72rem">Estimasi Harga</div>
                                <div class="fw-bold text-primary"><?= e($priceHint) ?></div>
                            </div>
                            <div class="text-end small text-muted">
                                <div><?= (int) $pk['item_count'] ?> komponen HPP</div>
                                <?php if ($pk['trip_mode'] === 'private'): ?><div><?= (int) $pk['tier_count'] ?> tier pax</div><?php endif; ?>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-1">
                            <button type="button" class="btn btn-sm btn-outline-success flex-grow-1 js-brochure-btn" data-pid="<?= $pid ?>">
                                <i class="bi bi-whatsapp me-1"></i>Brosur WA
                            </button>
                            <?php if ($canManage): ?>
                                <a href="<?= e(APP_URL) ?>/pages/tour/bookings/form.php?package_id=<?= $pid ?>" class="btn btn-sm btn-primary">
                                    <i class="bi bi-calendar-plus me-1"></i>Booking
                                </a>
                                <a href="form.php?id=<?= $pid ?>" class="btn btn-sm btn-outline-secondary" title="Edit Paket"><i class="bi bi-pencil"></i></a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </div>
</main>

<!-- Modal Brosur WA -->
<div class="modal fade" id="tourBrochureModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-whatsapp text-success me-2"></i>Brosur WhatsApp — <span id="tbTitle"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex gap-2 mb-2">
                    <button type="button" class="btn btn-sm btn-primary js-lang-btn active" data-lang="id">Bahasa Indonesia</button>
                    <button type="button" class="btn btn-sm btn-outline-primary js-lang-btn" data-lang="en">English</button>
                    <button type="button" class="btn btn-sm btn-success ms-auto" id="tbCopyBtn"><i class="bi bi-clipboard me-1"></i>Salin Teks WA</button>
                </div>
                <textarea class="form-control font-monospace small" id="tbTextarea" rows="16" readonly></textarea>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
<script>
(function () {
  var brochures = <?= json_encode($brochures, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
  var curPid = 0, curLang = 'id';
  var modalEl = document.getElementById('tourBrochureModal');
  var ta = document.getElementById('tbTextarea');
  var titleEl = document.getElementById('tbTitle');
  var copyBtn = document.getElementById('tbCopyBtn');

  function renderBrochure() {
    var d = brochures[String(curPid)];
    if (!d) return;
    titleEl.textContent = d.name || '';
    ta.value = d[curLang] || d.id || '';
    document.querySelectorAll('.js-lang-btn').forEach(function (b) {
      var on = b.getAttribute('data-lang') === curLang;
      b.className = 'btn btn-sm js-lang-btn ' + (on ? 'btn-primary active' : 'btn-outline-primary');
    });
  }

  document.querySelectorAll('.js-brochure-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      curPid = Number(btn.getAttribute('data-pid'));
      curLang = 'id';
      renderBrochure();
      bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });
  });
  document.querySelectorAll('.js-lang-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      curLang = btn.getAttribute('data-lang') || 'id';
      renderBrochure();
    });
  });
  copyBtn.addEventListener('click', function () {
    ta.select();
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(ta.value);
    } else {
      document.execCommand('copy');
    }
    var orig = copyBtn.innerHTML;
    copyBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Tersalin!';
    setTimeout(function () { copyBtn.innerHTML = orig; }, 1600);
  });
})();
</script>
