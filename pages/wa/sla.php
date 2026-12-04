<?php
/**
 * Fase 2: Laporan SLA & Performa CS Omnichannel WhatsApp (per Nomor WA & per CS).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

wa_omni_ensure_schema();
$uid = (int) ($_SESSION['user_id'] ?? 0);
$activeCid = active_company_id();
if (is_super_admin() && $activeCid === null) {
    $cid = (int) ($_GET['company_id'] ?? 0);
    if ($cid <= 0) {
        $comps = accessible_companies();
        $cid = (int) ($comps[0]['id'] ?? 1);
    }
} else {
    $cid = (int) ($activeCid ?? 0);
}
if ($cid <= 0) {
    flash('error', 'Pilih perusahaan aktif terlebih dahulu.');
    redirect('pages/dashboard/index.php');
}
assert_company_access($cid);

$from = trim((string) ($_GET['from'] ?? date('Y-m-01')));
$to   = trim((string) ($_GET['to'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];

$allowedSessions = wa_omni_user_sessions($uid, $cid, false);
$allowedSids = array_map(static fn($s) => (int) $s['id'], $allowedSessions);
$filterSid = (int) ($_GET['session_id'] ?? 0);
if ($filterSid > 0 && !in_array($filterSid, $allowedSids, true)) {
    $filterSid = 0;
}
$querySids = $filterSid > 0 ? [$filterSid] : $allowedSids;
$sla = $querySids ? wa_omni_sla_report($cid, $from, $to, $querySids) : ['summary' => [], 'sessions' => [], 'agents' => []];
$sum = $sla['summary'];

$fmtSec = static function ($sec): string {
    if ($sec === null || $sec === '') return '—';
    $s = (int) round((float) $sec);
    if ($s < 60) return $s . ' dtk';
    $m = intdiv($s, 60);
    $remS = $s % 60;
    if ($m < 60) return $m . 'm ' . $remS . 'd';
    $h = intdiv($m, 60);
    return $h . 'j ' . ($m % 60) . 'm';
};

$active = 'wa_sla';
$title  = 'Laporan SLA & Performa CS WA';
require __DIR__ . '/../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?= ui_page_header(
        'Laporan SLA & Performa CS WhatsApp',
        ['Dashboard' => 'pages/dashboard/index.php', 'WhatsApp Omnichannel' => 'pages/wa/inbox.php', 'Laporan SLA CS' => null],
        [['text' => tanggal_indo($from) . ' – ' . tanggal_indo($to), 'class' => 'bg-light text-secondary border']],
        [
            ['label' => 'Antrean Follow-Up', 'icon' => 'bell', 'href' => 'pages/wa/followups.php', 'class' => 'btn btn-sm btn-outline-warning'],
            ['label' => 'Buka Inbox WA', 'icon' => 'chat-dots', 'href' => 'pages/wa/inbox.php', 'class' => 'btn btn-sm btn-outline-success'],
        ]
    ) ?>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form method="get" class="row g-2 align-items-end">
                <?php if (is_super_admin() && $activeCid === null): ?>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label small mb-1">Perusahaan</label>
                    <select name="company_id" class="form-select form-select-sm">
                        <?php foreach (accessible_companies() as $co): ?>
                            <option value="<?= (int) $co['id'] ?>"<?= $cid === (int) $co['id'] ? ' selected' : '' ?>><?= e(($co['code'] ?? '') . ' - ' . ($co['name'] ?? '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label small mb-1">Dari</label>
                    <input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>">
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label small mb-1">Sampai</label>
                    <input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>">
                </div>
                <div class="col-12 col-sm-4 col-lg-3">
                    <label class="form-label small mb-1">Nomor WA</label>
                    <select name="session_id" class="form-select form-select-sm">
                        <option value="0">Semua Nomor (<?= count($allowedSessions) ?>)</option>
                        <?php foreach ($allowedSessions as $as): ?>
                            <option value="<?= (int) $as['id'] ?>"<?= $filterSid === (int) $as['id'] ? ' selected' : '' ?>><?= e($as['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Terapkan</button>
                </div>
            </form>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100"><div class="card-body">
                <div class="text-muted small">Pesan Masuk / Percakapan</div>
                <div class="fs-5 fw-bold text-primary"><?= number_format((int) ($sum['msg_in'] ?? 0), 0, ',', '.') ?> <span class="fs-6 fw-normal text-muted">/ <?= (int) ($sum['active_convs'] ?? 0) ?> chat</span></div>
            </div></div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100"><div class="card-body">
                <div class="text-muted small">Balasan Keluar (Web / Hermes / HP)</div>
                <div class="fs-5 fw-bold text-success"><?= number_format((int) ($sum['msg_out'] ?? 0), 0, ',', '.') ?></div>
                <div class="small text-muted">CS Web <?= (int) ($sum['msg_agent'] ?? 0) ?> · Hermes <?= (int) ($sum['msg_bot'] ?? 0) ?> · HP <?= (int) ($sum['msg_phone'] ?? 0) ?></div>
            </div></div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100"><div class="card-body">
                <div class="text-muted small">Rata-rata Respon Pertama</div>
                <div class="fs-5 fw-bold text-info"><?= e($fmtSec($sum['avg_resp_sec'] ?? null)) ?></div>
            </div></div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100"><div class="card-body">
                <div class="text-muted small">SLA Respon &le; 5 Menit</div>
                <?php $slaPct = $sum['sla_pct'] ?? null; ?>
                <div class="fs-5 fw-bold <?= $slaPct === null ? 'text-secondary' : (((float) $slaPct) >= 80 ? 'text-success' : 'text-warning') ?>"><?= $slaPct !== null ? (number_format((float) $slaPct, 1, ',', '.') . '%') : '—' ?></div>
                <div class="small text-muted"><?= (int) ($sum['resp_sla_ok'] ?? 0) ?> dari <?= (int) ($sum['resp_count'] ?? 0) ?> balasan awal</div>
            </div></div>
        </div>
    </div>

    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header bg-body fw-semibold">Rekap per Nomor WhatsApp (Pusat, Cabang, Bot Hermes)</div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr>
                    <th>Nomor / Label</th><th>Peran</th><th>Status</th>
                    <th class="text-end">Pesan Masuk</th><th class="text-end">Balas CS Web</th>
                    <th class="text-end">Bot Hermes</th><th class="text-end">Via HP</th>
                    <th class="text-end">Avg Respon</th><th class="text-end">SLA &le; 5m</th>
                </tr></thead>
                <tbody>
                <?php foreach ($sla['sessions'] as $sr):
                    if (!in_array((int) $sr['id'], $querySids, true)) continue;
                ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($sr['label']) ?></div>
                            <div class="text-muted small"><?= e($sr['phone_number'] ?: '-') ?></div>
                        </td>
                        <td class="small"><?= e(wa_omni_session_types()[$sr['session_type']] ?? $sr['session_type']) ?></td>
                        <td><span class="badge text-bg-<?= $sr['status'] === 'connected' ? 'success' : 'secondary' ?>"><?= e($sr['status']) ?></span></td>
                        <td class="text-end"><?= (int) $sr['msg_in'] ?></td>
                        <td class="text-end"><?= (int) $sr['msg_agent'] ?></td>
                        <td class="text-end"><?= (int) $sr['msg_bot'] ?></td>
                        <td class="text-end"><?= (int) $sr['msg_phone'] ?></td>
                        <td class="text-end"><?= e($fmtSec($sr['avg_resp_sec'])) ?></td>
                        <td class="text-end fw-semibold"><?= $sr['sla_pct'] !== null ? (number_format((float) $sr['sla_pct'], 1, ',', '.') . '%') : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$sla['sessions']): ?>
                    <tr><td colspan="9" class="text-center text-muted py-3">Belum ada session WA terdaftar.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-header bg-body fw-semibold">Performa CS / Admin (Termasuk Backup Lintas Nomor)</div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead><tr>
                    <th>Nama CS / Admin</th>
                    <th class="text-end">Total Balasan Web</th>
                    <th class="text-end">Chat Ditangani</th>
                    <th class="text-end">Nomor WA Dipegang</th>
                    <th class="text-end">Balas di Cabang</th>
                    <th class="text-end">Avg Respon Pertama</th>
                    <th class="text-end">SLA &le; 5m</th>
                </tr></thead>
                <tbody>
                <?php foreach ($sla['agents'] as $ar): ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($ar['full_name']) ?></div>
                            <div class="text-muted small">@<?= e($ar['username']) ?></div>
                        </td>
                        <td class="text-end fw-semibold"><?= (int) $ar['total_replies'] ?></td>
                        <td class="text-end"><?= (int) $ar['convs_handled'] ?></td>
                        <td class="text-end"><?= (int) $ar['sessions_handled'] ?></td>
                        <td class="text-end"><?= (int) $ar['branch_replies'] ?></td>
                        <td class="text-end"><?= e($fmtSec($ar['avg_resp_sec'])) ?></td>
                        <td class="text-end fw-semibold"><?= $ar['sla_pct'] !== null ? (number_format((float) $ar['sla_pct'], 1, ',', '.') . '%') : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$sla['agents']): ?>
                    <tr><td colspan="7" class="text-center text-muted py-3">Belum ada balasan CS pada periode ini.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
