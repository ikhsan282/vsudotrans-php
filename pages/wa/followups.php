<?php
/**
 * Antrean Follow-Up & Win-Back CS WhatsApp Omnichannel (1-on-1 Personal, Anti-Ban).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_followup_service.php';

wa_omni_ensure_schema();
wa_followup_ensure_schema();

$uid       = (int) ($_SESSION['user_id'] ?? 0);
$activeCid = active_company_id();
if (is_super_admin() && $activeCid === null) {
    $cid = (int) ($_GET['company_id'] ?? 0);
    if ($cid <= 0) {
        $comps = accessible_companies();
        $cid   = (int) ($comps[0]['id'] ?? 1);
    }
} else {
    $cid = (int) ($activeCid ?? 0);
}
if ($cid <= 0) {
    flash('error', 'Pilih perusahaan aktif terlebih dahulu.');
    redirect('pages/dashboard/index.php');
}
assert_company_access($cid);

wa_followup_seed_quick_replies($cid);

$from = trim((string) ($_GET['from'] ?? date('Y-m-01')));
$to   = trim((string) ($_GET['to'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];

$tab           = trim((string) ($_GET['tab'] ?? 'unpaid_dp'));
$service       = trim((string) ($_GET['service'] ?? 'all'));
$searchQ       = trim((string) ($_GET['q'] ?? ''));
$showContacted = !empty($_GET['show_contacted']);

if (!in_array($tab, ['unpaid_dp', 'cancelled', 'h1_confirm', 'snoozed'], true)) {
    $tab = 'unpaid_dp';
}
if (!in_array($service, ['all', 'rental', 'travel', 'tour'], true)) {
    $service = 'all';
}

$canReply = can('wa.reply');
$allowedSessions = wa_omni_user_sessions($uid, $cid, true);
$writableSessions = array_values(array_filter($allowedSessions, static fn ($s) => (int) ($s['access_can_reply'] ?? 0) === 1));

$metrics = wa_followup_metrics($cid, $from, $to);
$queue   = wa_followup_get_queue($cid, [
    'tab'            => $tab,
    'service'        => $service,
    'q'              => $searchQ,
    'show_contacted' => $showContacted,
]);
$counts = $queue['counts'];
$items  = $queue['items'];

$buildTabUrl = static function (string $tName) use ($cid, $activeCid, $from, $to, $service, $searchQ, $showContacted): string {
    $p = [
        'tab'     => $tName,
        'from'    => $from,
        'to'      => $to,
        'service' => $service,
    ];
    if ($searchQ !== '') $p['q'] = $searchQ;
    if ($showContacted) $p['show_contacted'] = '1';
    if (is_super_admin() && $activeCid === null) $p['company_id'] = $cid;
    return APP_URL . '/pages/wa/followups.php?' . http_build_query($p);
};

$fmtAge = static function (int $hours): string {
    if ($hours < 1) return 'Baru saja';
    if ($hours < 24) return $hours . ' jam lalu';
    $days = intdiv($hours, 24);
    return $days . ' hari lalu';
};

$active = 'wa_followups';
$title  = 'Antrean Follow-Up & Win-Back CS';
require __DIR__ . '/../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Antrean Follow-Up & Win-Back CS',
        ['Dashboard' => 'pages/dashboard/index.php', 'WhatsApp Omnichannel' => 'pages/wa/inbox.php', 'Antrean Follow-Up' => null],
        [['text' => 'Personal 1-on-1 · Anti-Ban', 'class' => 'bg-success-subtle text-success border border-success-subtle']],
        [
            ['label' => 'Buka Inbox WA', 'icon' => 'chat-dots', 'href' => 'pages/wa/inbox.php', 'class' => 'btn btn-sm btn-outline-success'],
            ['label' => 'Laporan SLA CS', 'icon' => 'graph-up', 'href' => 'pages/wa/sla.php', 'class' => 'btn btn-sm btn-outline-secondary'],
        ]
    ) ?>

    <!-- 4 Kartu Metrik Owner -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body">
                    <div class="text-muted small">Belum DP Aktif (&ge; 2 jam)</div>
                    <div class="fs-5 fw-bold text-warning-emphasis"><?= (int) $metrics['unpaid_count'] ?> order</div>
                    <div class="small text-muted">Potensi: <strong><?= e(rupiah((float) $metrics['unpaid_value'])) ?></strong></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body">
                    <div class="text-muted small">Total Cancel (Periode)</div>
                    <div class="fs-5 fw-bold text-danger"><?= (int) $metrics['cancel_count'] ?> order</div>
                    <div class="small text-muted">Nilai: <strong><?= e(rupiah((float) $metrics['cancel_value'])) ?></strong></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body">
                    <div class="text-muted small">Sudah Di-Follow Up CS</div>
                    <div class="fs-5 fw-bold text-primary"><?= number_format((float) $metrics['contacted_pct'], 1, ',', '.') ?>%</div>
                    <div class="small text-muted"><?= (int) $metrics['cancel_contacted'] ?>/<?= (int) $metrics['cancel_count'] ?> cancel (<?= (int) $metrics['contacted_in_period'] ?> aksi WA)</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body">
                    <div class="text-muted small">Berhasil Balik (Recovery)</div>
                    <div class="fs-5 fw-bold text-success"><?= (int) $metrics['recovered_count'] ?> order</div>
                    <div class="small text-muted">Omzet balik: <strong><?= e(rupiah((float) $metrics['recovered_value'])) ?></strong></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter & Pengirim WA -->
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form method="get" class="row g-2 align-items-end">
                <input type="hidden" name="tab" value="<?= e($tab) ?>">
                <?php if (is_super_admin() && $activeCid === null): ?>
                <div class="col-12 col-md-4 col-lg-3">
                    <label class="form-label small mb-1">Perusahaan</label>
                    <select name="company_id" class="form-select form-select-sm">
                        <?php foreach (accessible_companies() as $co): ?>
                            <option value="<?= (int) $co['id'] ?>"<?= $cid === (int) $co['id'] ? ' selected' : '' ?>><?= e(($co['code'] ?? '') . ' - ' . ($co['name'] ?? '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label small mb-1">Metrik Dari</label>
                    <input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>">
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label small mb-1">Metrik Sampai</label>
                    <input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>">
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label small mb-1">Layanan</label>
                    <select name="service" class="form-select form-select-sm">
                        <option value="all"<?= $service === 'all' ? ' selected' : '' ?>>Semua Layanan</option>
                        <option value="rental"<?= $service === 'rental' ? ' selected' : '' ?>>Rental Mobil</option>
                        <option value="travel"<?= $service === 'travel' ? ' selected' : '' ?>>Travel Reguler</option>
                        <option value="tour"<?= $service === 'tour' ? ' selected' : '' ?>>Paket Wisata</option>
                    </select>
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label small mb-1">Cari Nama / HP / Dok</label>
                    <input type="text" name="q" class="form-control form-control-sm" value="<?= e($searchQ) ?>" placeholder="Nama, 08xx, no dok...">
                </div>
                <div class="col-auto d-flex align-items-center gap-2">
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="checkbox" name="show_contacted" value="1" id="chkShowContacted"<?= $showContacted ? ' checked' : '' ?>>
                        <label class="form-check-label small" for="chkShowContacted">Tampilkan yg sudah disapa</label>
                    </div>
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Terapkan</button>
                </div>
            </form>
            <?php if ($canReply): ?>
            <div class="border-top mt-2 pt-2 d-flex flex-wrap align-items-center justify-content-between gap-2 small">
                <div class="text-muted">
                    <i class="bi bi-info-circle me-1 text-primary"></i>
                    Klik <strong>Follow-Up WA</strong> untuk membuka chat 1-on-1 di Inbox dengan draft personal siap kirim (tidak pernah mengirim otomatis).
                </div>
                <?php if ($writableSessions): ?>
                <div class="d-flex align-items-center gap-2">
                    <label for="waFollowupSessionId" class="text-muted mb-0 text-nowrap">Kirim dari nomor:</label>
                    <select id="waFollowupSessionId" class="form-select form-select-sm" style="width:auto;min-width:190px">
                        <option value="0">Otomatis (Perangkat CS Aktif)</option>
                        <?php foreach ($writableSessions as $ws): ?>
                            <option value="<?= (int) $ws['id'] ?>">
                                <?= e($ws['label']) ?> (<?= ($ws['status'] ?? '') === 'connected' ? 'Online' : 'Offline' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php else: ?>
                <span class="badge bg-warning-subtle text-warning-emphasis border">Akun Anda belum punya nomor WA dengan izin balas</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 4 Tab Antrean -->
    <ul class="nav nav-pills flex-nowrap overflow-auto pb-1 mb-3 gap-1">
        <li class="nav-item flex-shrink-0">
            <a class="nav-link py-1 px-3<?= $tab === 'unpaid_dp' ? ' active' : '' ?>" href="<?= e($buildTabUrl('unpaid_dp')) ?>">
                <i class="bi bi-cash-coin me-1"></i>Belum DP (&ge; 2 jam)
                <span class="badge rounded-pill ms-1 <?= $tab === 'unpaid_dp' ? 'bg-light text-dark' : 'bg-warning text-dark' ?>"><?= (int) $counts['unpaid_dp'] ?></span>
            </a>
        </li>
        <li class="nav-item flex-shrink-0">
            <a class="nav-link py-1 px-3<?= $tab === 'cancelled' ? ' active' : '' ?>" href="<?= e($buildTabUrl('cancelled')) ?>">
                <i class="bi bi-arrow-repeat me-1"></i>Pasca-Cancel (Win-Back)
                <span class="badge rounded-pill ms-1 <?= $tab === 'cancelled' ? 'bg-light text-dark' : 'bg-danger text-white' ?>"><?= (int) $counts['cancelled'] ?></span>
            </a>
        </li>
        <li class="nav-item flex-shrink-0">
            <a class="nav-link py-1 px-3<?= $tab === 'h1_confirm' ? ' active' : '' ?>" href="<?= e($buildTabUrl('h1_confirm')) ?>">
                <i class="bi bi-alarm me-1"></i>Konfirmasi H-1
                <span class="badge rounded-pill ms-1 <?= $tab === 'h1_confirm' ? 'bg-light text-dark' : 'bg-info text-dark' ?>"><?= (int) $counts['h1_confirm'] ?></span>
            </a>
        </li>
        <li class="nav-item flex-shrink-0">
            <a class="nav-link py-1 px-3<?= $tab === 'snoozed' ? ' active' : '' ?>" href="<?= e($buildTabUrl('snoozed')) ?>">
                <i class="bi bi-clock-history me-1"></i>Ditunda (Snooze)
                <span class="badge rounded-pill ms-1 <?= $tab === 'snoozed' ? 'bg-light text-dark' : 'bg-secondary text-white' ?>"><?= (int) $counts['snoozed'] ?></span>
            </a>
        </li>
    </ul>

    <!-- Daftar Antrean -->
    <div class="card shadow-sm border-0">
        <?php if (!$items): ?>
            <div class="card-body text-center py-5 text-muted">
                <i class="bi bi-check2-circle fs-1 d-block mb-2 text-success opacity-75"></i>
                <div class="fw-semibold">Tidak ada antrean yang perlu ditindaklanjuti pada kategori ini.</div>
                <div class="small mt-1">Semua pelanggan terpantau rapi!</div>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Pelanggan &amp; WA</th>
                            <th>Layanan &amp; Rute / Paket</th>
                            <th>Berangkat</th>
                            <th class="text-end">Nominal &amp; Status</th>
                            <th>Status Follow-Up</th>
                            <th class="text-end">Aksi CS</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $it):
                        $bt       = (string) $it['booking_type'];
                        $bid      = (int) $it['booking_id'];
                        $cat      = (string) $it['category'];
                        $total    = (float) ($it['total_price'] ?? 0);
                        $paid     = (float) ($it['total_payment'] ?? 0);
                        $hadDp    = !empty($it['had_dp']);
                        $phoneStr = (string) ($it['phone_62'] ?: ($it['phone_number'] ?? ''));
                        $rowAttr  = 'data-cid="' . $cid . '" data-btype="' . e($bt) . '" data-bid="' . $bid . '" data-cat="' . e($cat) . '"';
                    ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e((string) ($it['passenger_name'] ?: 'Pelanggan')) ?></div>
                                <div class="small text-muted">
                                    <?php if ($phoneStr !== ''): ?>
                                        <i class="bi bi-whatsapp text-success me-1"></i><?= e($phoneStr) ?>
                                    <?php else: ?>
                                        <span class="text-danger">No. WA kosong</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                                    <span class="badge bg-primary-subtle text-primary-emphasis border"><?= e((string) $it['service_label']) ?></span>
                                    <a href="<?= e(APP_URL . '/' . ltrim((string) $it['detail_href'], '/')) ?>" class="small fw-semibold text-decoration-none">
                                        #<?= e((string) ($it['document_number'] ?: $bid)) ?>
                                    </a>
                                </div>
                                <div class="small text-body-secondary"><?= e((string) ($it['route_label'] ?: '-')) ?></div>
                            </td>
                            <td>
                                <div class="small fw-semibold"><?= !empty($it['trip_date']) ? e(tanggal_indo((string) $it['trip_date'])) : '—' ?></div>
                                <?php if (!empty($it['trip_time']) && $it['trip_time'] !== '00:00:00'): ?>
                                    <div class="small text-muted"><?= e(substr((string) $it['trip_time'], 0, 5)) ?> WIB</div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <div class="fw-semibold"><?= e(rupiah($total)) ?></div>
                                <?php if ($cat === 'cancelled'): ?>
                                    <?php if ($hadDp): ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border">Cancel (Sudah DP <?= e(rupiah($paid)) ?>)</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger-subtle text-danger-emphasis border">Cancel (Belum DP)</span>
                                    <?php endif; ?>
                                <?php elseif ($paid <= 0.001): ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis border">Belum DP · <?= e($fmtAge((int) ($it['age_hours'] ?? 0))) ?></span>
                                <?php else: ?>
                                    <span class="badge bg-success-subtle text-success-emphasis border">Sudah DP <?= e(rupiah($paid)) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (($it['followup_status'] ?? '') === 'contacted'): ?>
                                    <span class="badge bg-primary-subtle text-primary-emphasis border">Sudah disapa (<?= (int) $it['contact_count'] ?>x)</span>
                                    <?php if (!empty($it['last_contacted_at'])): ?>
                                        <div class="small text-muted mt-1"><?= e(date('d/m H:i', strtotime((string) $it['last_contacted_at']))) ?><?= !empty($it['contacted_by_name']) ? ' · ' . e((string) $it['contacted_by_name']) : '' ?></div>
                                    <?php endif; ?>
                                <?php elseif (($it['followup_status'] ?? '') === 'snoozed'): ?>
                                    <span class="badge <?= !empty($it['is_due']) ? 'bg-warning text-dark' : 'bg-secondary-subtle text-secondary-emphasis border' ?>">
                                        <?= !empty($it['is_due']) ? 'Jatuh Tempo' : 'Ditunda s/d' ?> <?= !empty($it['next_followup_at']) ? e(date('d/m/Y', strtotime((string) $it['next_followup_at']))) : '' ?>
                                    </span>
                                <?php elseif ($cat === 'h1_confirm' && !empty($it['already_chatted_24h'])): ?>
                                    <span class="badge bg-success-subtle text-success-emphasis border">Ada chat keluar 24j terakhir</span>
                                <?php else: ?>
                                    <span class="badge bg-body-secondary text-body-secondary border">Belum disentuh CS</span>
                                    <?php if ($cat === 'cancelled'): ?>
                                        <div class="small text-muted mt-1">Batal <?= e($fmtAge((int) ($it['age_hours'] ?? 0))) ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($canReply && $writableSessions): ?>
                                    <div class="btn-group btn-group-sm" role="group">
                                        <button type="button" class="btn btn-success btn-waf-chat" <?= $rowAttr ?> <?= $phoneStr === '' ? 'disabled' : '' ?> title="Buka Chat WA dengan Draft Personal">
                                            <i class="bi bi-whatsapp me-1"></i>Follow-Up WA
                                        </button>
                                        <button type="button" class="btn btn-outline-secondary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Opsi tindak lanjut">
                                            <span class="visually-hidden">Opsi</span>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow-sm small">
                                            <li><button type="button" class="dropdown-item btn-waf-snooze" data-days="1" <?= $rowAttr ?>><i class="bi bi-clock me-2 text-warning"></i>Tunda +1 Hari</button></li>
                                            <li><button type="button" class="dropdown-item btn-waf-snooze" data-days="3" <?= $rowAttr ?>><i class="bi bi-clock me-2 text-warning"></i>Tunda +3 Hari</button></li>
                                            <li><button type="button" class="dropdown-item btn-waf-snooze" data-days="7" <?= $rowAttr ?>><i class="bi bi-clock me-2 text-warning"></i>Tunda +7 Hari</button></li>
                                            <?php if ($tab === 'snoozed'): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <li><button type="button" class="dropdown-item text-primary btn-waf-reopen" <?= $rowAttr ?>><i class="bi bi-arrow-counterclockwise me-2"></i>Kembalikan ke Antrean</button></li>
                                            <?php endif; ?>
                                            <li><hr class="dropdown-divider"></li>
                                            <li><button type="button" class="dropdown-item text-danger btn-waf-dismiss" <?= $rowAttr ?>><i class="bi bi-x-circle me-2"></i>Tutup / Batal Permanen</button></li>
                                        </ul>
                                    </div>
                                <?php else: ?>
                                    <a href="<?= e(APP_URL . '/' . ltrim((string) $it['detail_href'], '/')) ?>" class="btn btn-sm btn-outline-secondary">Lihat Booking</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>

<script>
(function () {
  var APP = <?= json_encode(APP_URL) ?>;
  var CSRF = <?= json_encode(csrf_token()) ?>;
  var API_URL = APP + '/api/wa/followup_action.php';

  function postFollowup(payload) {
    payload.csrf_token = CSRF;
    return fetch(API_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (r) {
      return r.text().then(function (raw) {
        try { return JSON.parse(raw); }
        catch (e) { return { ok: false, error: 'Respons server tidak valid (HTTP ' + r.status + ')' }; }
      });
    });
  }

  function rowPayload(btn) {
    return {
      company_id: Number(btn.getAttribute('data-cid') || 0),
      booking_type: btn.getAttribute('data-btype') || '',
      booking_id: Number(btn.getAttribute('data-bid') || 0),
      category: btn.getAttribute('data-cat') || 'cancelled'
    };
  }

  document.querySelectorAll('.btn-waf-chat').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (btn.disabled) return;
      var origHtml = btn.innerHTML;
      btn.disabled = true;
      btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Membuka...';
      var sel = document.getElementById('waFollowupSessionId');
      var payload = rowPayload(btn);
      payload.action = 'open_chat';
      payload.session_id = sel ? Number(sel.value || 0) : 0;

      postFollowup(payload).then(function (res) {
        if (!res || !res.ok || !res.conv_id) {
          btn.disabled = false;
          btn.innerHTML = origHtml;
          alert((res && res.error) ? res.error : 'Gagal membuka percakapan WhatsApp.');
          return;
        }
        try {
          if (res.draft) {
            sessionStorage.setItem('vst_wa_followup_draft_' + String(res.conv_id), String(res.draft));
          }
        } catch (e) {}
        var target = APP + '/pages/wa/inbox.php?conv_id=' + encodeURIComponent(String(res.conv_id));
        if (res.followup_id) {
          target += '&followup_id=' + encodeURIComponent(String(res.followup_id));
        }
        window.location.href = target;
      }).catch(function () {
        btn.disabled = false;
        btn.innerHTML = origHtml;
        alert('Gagal menghubungi server. Silakan coba lagi.');
      });
    });
  });

  document.querySelectorAll('.btn-waf-snooze').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var payload = rowPayload(btn);
      payload.action = 'snooze';
      payload.days = Number(btn.getAttribute('data-days') || 3);
      postFollowup(payload).then(function (res) {
        if (!res || !res.ok) {
          alert((res && res.error) ? res.error : 'Gagal menunda follow-up.');
          return;
        }
        window.location.reload();
      });
    });
  });

  document.querySelectorAll('.btn-waf-dismiss').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!confirm('Tutup antrean follow-up ini (batal permanen)?')) return;
      var payload = rowPayload(btn);
      payload.action = 'dismiss';
      postFollowup(payload).then(function (res) {
        if (!res || !res.ok) {
          alert((res && res.error) ? res.error : 'Gagal menutup antrean.');
          return;
        }
        window.location.reload();
      });
    });
  });

  document.querySelectorAll('.btn-waf-reopen').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var payload = rowPayload(btn);
      payload.action = 'reopen';
      postFollowup(payload).then(function (res) {
        if (!res || !res.ok) {
          alert((res && res.error) ? res.error : 'Gagal mengembalikan antrean.');
          return;
        }
        window.location.reload();
      });
    });
  });
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
