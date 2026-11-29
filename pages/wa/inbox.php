<?php
/**
 * Inbox Omnichannel WhatsApp Web (Multi-Nomor 3 Kolom + CRM + AI Extract + WS/Delta Polling).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

wa_omni_ensure_schema();
$uid = (int) ($_SESSION['user_id'] ?? 0);
$cid = active_company_id();
$allowedSessions = wa_omni_user_sessions($uid, $cid, true);
$canManage = can('wa.manage');
$canReplyGlobal = can('wa.reply');
$canTravelForm = can('travel.manage');
$canRentalForm = can('rental.manage');

$active = 'wa_inbox';
$title  = 'Inbox WhatsApp Omnichannel';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.wa-omni-wrap { display: flex; flex-direction: column; height: calc(100vh - 64px); min-height: 540px; }
.wa-omni-grid { flex: 1 1 auto; display: flex; min-height: 0; border: 1px solid var(--bs-border-color); border-radius: .5rem; overflow: hidden; background: var(--bs-body-bg); }
.wa-col-list { width: 325px; min-width: 280px; border-right: 1px solid var(--bs-border-color); display: flex; flex-direction: column; background: var(--bs-body-bg); }
.wa-col-chat { flex: 1 1 auto; display: flex; flex-direction: column; min-width: 0; background: var(--bs-tertiary-bg); position: relative; }
.wa-col-crm  { width: 315px; min-width: 270px; border-left: 1px solid var(--bs-border-color); display: flex; flex-direction: column; background: var(--bs-body-bg); overflow-y: auto; }
.wa-list-scroll { flex: 1 1 auto; overflow-y: auto; }
.wa-chat-scroll { flex: 1 1 auto; overflow-y: auto; padding: 1rem; display: flex; flex-direction: column; gap: .45rem; }
.wa-conv-item { cursor: pointer; border-bottom: 1px solid var(--bs-border-color-translucent); padding: .6rem .75rem; transition: background .12s; }
.wa-conv-item:hover { background: var(--bs-tertiary-bg); }
.wa-conv-item.active { background: rgba(13, 110, 253, .10); border-left: 3px solid var(--bs-primary); }
.wa-bubble-row { display: flex; flex-direction: column; max-width: 78%; }
.wa-bubble-row.in  { align-self: flex-start; }
.wa-bubble-row.out { align-self: flex-end; align-items: flex-end; }
.wa-bubble-row.note { align-self: center; max-width: 88%; }
.wa-bubble { padding: .48rem .72rem; border-radius: .65rem; font-size: .87rem; line-height: 1.42; word-break: break-word; white-space: pre-wrap; box-shadow: 0 1px 1px rgba(0,0,0,.05); position: relative; }
.wa-bubble.in   { background: var(--bs-body-bg); border: 1px solid var(--bs-border-color-translucent); border-top-left-radius: .15rem; }
.wa-bubble.out  { background: #d9fdd3; color: #111b21; border-top-right-radius: .15rem; }
.wa-bubble.note { background: #fff3cd; color: #664d03; border: 1px dashed #ffc107; }
[data-bs-theme="dark"] .wa-bubble.out  { background: #005c4b; color: #e9edef; }
[data-bs-theme="dark"] .wa-bubble.note { background: #332701; color: #ffda6a; border-color: #997404; }
.wa-quote-box { border-left: 3px solid var(--bs-primary); padding: .25rem .45rem; margin-bottom: .35rem; font-size: .76rem; background: rgba(0,0,0,.05); border-radius: .25rem; }
.wa-msg-body { white-space: normal; }
.wa-msg-body .wa-md-line { white-space: pre-wrap; }
.wa-msg-body .wa-md-empty { height: .45em; }
.wa-msg-body code { font-family: var(--bs-font-monospace); font-size: .83em; background: rgba(0,0,0,.07); padding: .08rem .3rem; border-radius: .25rem; }
.wa-msg-body pre.wa-md-pre { font-family: var(--bs-font-monospace); font-size: .81em; background: rgba(0,0,0,.08); padding: .45rem .6rem; border-radius: .35rem; margin: .25rem 0; white-space: pre-wrap; overflow-x: auto; }
.wa-msg-body .wa-md-quote { border-left: 3px solid rgba(13, 110, 253, .65); padding: .15rem .5rem; margin: .15rem 0; background: rgba(0,0,0,.04); border-radius: 0 .25rem .25rem 0; opacity: .92; }
.wa-msg-body .wa-md-li { padding-left: .85rem; text-indent: -.65rem; }
.wa-msg-body a { color: #0a58ca; text-decoration: underline; word-break: break-all; }
[data-bs-theme="dark"] .wa-msg-body code { background: rgba(255,255,255,.12); }
[data-bs-theme="dark"] .wa-msg-body pre.wa-md-pre { background: rgba(0,0,0,.28); }
[data-bs-theme="dark"] .wa-msg-body .wa-md-quote { background: rgba(255,255,255,.06); border-left-color: #6ea8fe; }
[data-bs-theme="dark"] .wa-bubble.out .wa-msg-body a { color: #8ef5c8; }
[data-bs-theme="dark"] .wa-bubble.in .wa-msg-body a { color: #6ea8fe; }
.wa-fmt-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem; padding-bottom: .35rem; }
.wa-fmt-btn { padding: .1rem .42rem; font-size: .75rem; line-height: 1.25; }
.wa-quick-pop { position: absolute; bottom: 100%; left: .75rem; right: .75rem; max-height: 220px; overflow-y: auto; background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); border-radius: .5rem; box-shadow: 0 6px 24px rgba(0,0,0,.15); z-index: 30; }
.wa-composer-note { background: rgba(255, 193, 7, .14) !important; }
@media (max-width: 1199.98px) {
  .wa-col-crm { position: fixed; right: 0; top: 56px; bottom: 0; z-index: 1040; display: none; box-shadow: -4px 0 20px rgba(0,0,0,.18); }
  .wa-col-crm.show-mobile { display: flex; }
}
@media (max-width: 767.98px) {
  .wa-col-list { width: 100%; }
  .wa-col-chat { display: none; width: 100%; }
  .wa-omni-grid.mobile-chat-open .wa-col-list { display: none; }
  .wa-omni-grid.mobile-chat-open .wa-col-chat { display: flex; }
  .wa-list-scroll { padding-bottom: 68px; }
  body.wa-mobile-chat-open #vstAiFab { display: none !important; }
}
</style>

<main class="p-2 p-lg-3 w-100 flex-grow-1 wa-omni-wrap">
    <!-- Top Owner Status & SLA Strip -->
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2 px-1">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <h5 class="fw-bold mb-0"><i class="bi bi-whatsapp text-success me-2"></i>Inbox Omnichannel</h5>
            <span class="badge bg-body-secondary text-body-secondary border small" id="waRtModeBadge">Polling 2.5d</span>
            <div class="d-flex flex-wrap align-items-center gap-1" id="waSessionStrip">
                <?php if (!$allowedSessions): ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis border">Belum ada nomor WA yang dapat diakses</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary py-1" id="waSoundBtn" title="Suara Notifikasi Chat Masuk">
                <i class="bi bi-volume-up-fill me-1"></i><span>Suara On</span>
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary py-1" id="waDesktopNotifBtn" title="Aktifkan Notifikasi Pop-up Browser">
                <i class="bi bi-bell me-1"></i><span>Notif</span>
            </button>
            <a href="<?= e(APP_URL) ?>/pages/wa/sla.php" class="btn btn-sm btn-outline-secondary py-1"><i class="bi bi-graph-up me-1"></i>SLA CS</a>
            <?php if ($canManage): ?>
                <a href="<?= e(APP_URL) ?>/pages/wa/sessions.php" class="btn btn-sm btn-outline-primary py-1"><i class="bi bi-qr-code me-1"></i>Perangkat &amp; Akses</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$allowedSessions): ?>
        <div class="alert alert-info">
            <i class="bi bi-info-circle me-1"></i>
            Belum ada nomor WhatsApp aktif untuk akun Anda.
            <?php if ($canManage): ?>
                Silakan buka <a href="<?= e(APP_URL) ?>/pages/wa/sessions.php" class="fw-semibold">Perangkat &amp; Akses WA</a> untuk membuat/menautkan 4 nomor WhatsApp (Pusat, Cabang, Bot Hermes).
            <?php else: ?>
                Hubungi Owner / Admin Pusat untuk mencentang akses nomor WhatsApp Anda.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="wa-omni-grid" id="waOmniGrid">
        <!-- KOLOM 1: DAFTAR PERCAKAPAN -->
        <div class="wa-col-list">
            <div class="p-2 border-bottom">
                <div class="d-flex flex-wrap gap-1 mb-2" id="waChannelTabs">
                    <button type="button" class="btn btn-sm btn-primary py-0 px-2 wa-sess-tab active" data-sid="0">Semua</button>
                </div>
                <div class="input-group input-group-sm mb-2">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" id="waSearchInput" placeholder="Cari nama, nomor, isi chat...">
                </div>
                <div class="d-flex gap-1 align-items-center">
                    <select class="form-select form-select-sm" id="waFilterSelect">
                        <option value="all">Semua Chat</option>
                        <option value="sla_overdue">Belum Dibalas (&gt; 5 mnt)</option>
                        <option value="unread">Belum Dibaca</option>
                        <option value="mine">Milik Saya</option>
                        <option value="unassigned">Belum Di-assign</option>
                        <option value="group">Grup WhatsApp</option>
                        <option value="resolved">Sudah Selesai</option>
                    </select>
                    <select class="form-select form-select-sm" id="waTagFilterSelect" style="max-width:128px" title="Filter Tag Chat">
                        <option value="">Semua Tag</option>
                    </select>
                </div>
            </div>
            <div class="wa-list-scroll" id="waConvList">
                <div class="text-center text-muted small py-5">Memuat percakapan...</div>
            </div>
        </div>

        <!-- KOLOM 2: RUANG CHAT -->
        <div class="wa-col-chat">
            <!-- Header Chat -->
            <div class="p-2 px-3 bg-body border-bottom d-flex align-items-center justify-content-between gap-2 d-none" id="waChatHeader">
                <div class="d-flex align-items-center gap-2 min-width-0">
                    <button type="button" class="btn btn-sm btn-outline-secondary d-md-none" id="waBackMobile"><i class="bi bi-arrow-left"></i></button>
                    <div class="rounded-circle bg-success-subtle text-success d-flex align-items-center justify-content-center fw-bold flex-shrink-0" style="width:36px;height:36px" id="waHdrAvatar">WA</div>
                    <div class="min-width-0">
                        <div class="fw-bold text-truncate d-flex align-items-center gap-2" style="font-size:.95rem">
                            <span id="waHdrName">-</span>
                            <span class="badge bg-secondary-subtle text-secondary border" style="font-size:.68rem" id="waHdrSess"></span>
                        </div>
                        <div class="text-muted small text-truncate" id="waHdrSub">-</div>
                        <div class="d-flex flex-wrap gap-1 mt-1" id="waHdrTags"></div>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-1 gap-sm-2 flex-shrink-0">
                    <select class="form-select form-select-sm" id="waAssignSelect" style="max-width:145px" title="Assign ke CS">
                        <option value="0">— Belum Assign —</option>
                    </select>
                    <button type="button" class="btn btn-sm btn-outline-success" id="waResolveBtn" title="Tandai Selesai">
                        <i class="bi bi-check2-circle me-1"></i><span>Selesai</span>
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-primary d-xl-none" id="waToggleCrmBtn" title="Panel Penumpang & Booking">
                        <i class="bi bi-person-lines-fill"></i>
                    </button>
                </div>
            </div>

            <!-- Pola B Notice (khusus Bot Hermes) -->
            <div class="alert alert-info py-1 px-3 mb-0 rounded-0 border-0 border-bottom small d-none" id="waHermesNotice">
                <i class="bi bi-robot me-1"></i>
                <strong>Pola B (Mirror Hermes):</strong> Bot Hermes tetap menjawab otomatis di nomor ini. Anda dapat memantau penuh dan ikut membalas bila dibutuhkan.
            </div>

            <!-- Empty State -->
            <div class="m-auto text-center text-muted p-4" id="waEmptyState">
                <i class="bi bi-chat-square-dots fs-1 d-block mb-2 opacity-50"></i>
                <div class="fw-semibold">Pilih percakapan di sebelah kiri</div>
                <div class="small">Semua pesan dari 4 nomor WhatsApp (Pusat, Cabang, &amp; Bot Hermes) terpusat di sini.</div>
            </div>

            <!-- Messages Stream -->
            <div class="wa-chat-scroll d-none" id="waMsgScroll">
                <div class="text-center mb-2 d-none" id="waLoadOlderWrap">
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-3" id="waLoadOlderBtn">Muat pesan sebelumnya</button>
                </div>
                <div id="waMsgContainer" class="d-flex flex-column gap-2"></div>
            </div>

            <!-- Composer Footer -->
            <div class="bg-body border-top p-2 position-relative d-none" id="waComposerWrap">
                <div class="wa-quick-pop d-none" id="waQuickPop"></div>
                <div class="d-flex align-items-center justify-content-between bg-body-tertiary border rounded px-2 py-1 mb-2 small d-none" id="waQuoteBar">
                    <div class="text-truncate"><i class="bi bi-reply-fill me-1 text-primary"></i><span id="waQuoteText"></span></div>
                    <button type="button" class="btn-close btn-sm" id="waQuoteClear"></button>
                </div>
                <div class="d-flex align-items-center gap-2 mb-1 small d-none" id="waFileChip">
                    <span class="badge bg-primary-subtle text-primary-emphasis border"><i class="bi bi-paperclip me-1"></i><span id="waFileName"></span></span>
                    <button type="button" class="btn btn-link btn-sm p-0 text-danger text-decoration-none" id="waFileClear">Batal</button>
                </div>
                <div id="waReadonlyWarn" class="alert alert-secondary py-1 px-2 small mb-0 d-none">
                    <i class="bi bi-eye me-1"></i>Akses Anda pada nomor ini adalah <strong>Pantau Saja (Read-only)</strong>.
                </div>
                <div class="wa-fmt-bar" id="waFmtBar">
                    <button type="button" class="btn btn-outline-secondary wa-fmt-btn fw-bold" data-wa-wrap="*" title="Tebal (*teks* · Ctrl+B)">B</button>
                    <button type="button" class="btn btn-outline-secondary wa-fmt-btn fst-italic" data-wa-wrap="_" title="Miring (_teks_ · Ctrl+I)">I</button>
                    <button type="button" class="btn btn-outline-secondary wa-fmt-btn text-decoration-line-through" data-wa-wrap="~" title="Coret (~teks~)">S</button>
                    <button type="button" class="btn btn-outline-secondary wa-fmt-btn font-monospace" data-wa-wrap="`" title="Monospace (`kode`)">` `</button>
                    <button type="button" class="btn btn-outline-secondary wa-fmt-btn font-monospace" data-wa-wrap="```" title="Blok Kode (```kode```)">&lt;/&gt;</button>
                    <button type="button" class="btn btn-outline-secondary wa-fmt-btn" data-wa-prefix="> " title="Kutipan (> teks)">&gt;</button>
                    <button type="button" class="btn btn-outline-secondary wa-fmt-btn" data-wa-prefix="- " title="Daftar Poin (- item)">&bull;</button>
                    <span class="text-muted ms-auto d-none d-md-inline" style="font-size:.7rem">*tebal* _miring_ ~coret~ `kode`</span>
                </div>
                <form id="waSendForm" class="d-flex align-items-end gap-2">
                    <input type="file" id="waFileInput" class="d-none" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,audio/*,video/mp4">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="waAttachBtn" title="Lampirkan Gambar / PDF"><i class="bi bi-paperclip"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="waQuickBtn" title="Balasan Cepat (/)"><i class="bi bi-lightning-charge"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-warning" id="waNoteToggleBtn" title="Mode Catatan Internal (tidak terkirim ke WA customer)">
                        <i class="bi bi-sticky"></i>
                    </button>
                    <textarea class="form-control form-control-sm" id="waMsgInput" rows="1" placeholder="Ketik pesan atau /shortcut... (Enter kirim, Shift+Enter baris baru)" style="resize:none;max-height:110px"></textarea>
                    <button type="submit" class="btn btn-sm btn-success px-3" id="waSendBtn"><i class="bi bi-send-fill"></i></button>
                </form>
            </div>
        </div>

        <!-- KOLOM 3: PANEL CRM VSUDOTRANS & AI EXTRACT -->
        <div class="wa-col-crm p-3" id="waCrmPanel">
            <div class="d-flex justify-content-between align-items-center mb-2 d-xl-none">
                <strong class="small">Info Penumpang &amp; Booking</strong>
                <button type="button" class="btn-close btn-sm" id="waCloseCrmMobile"></button>
            </div>
            <div id="waCrmBody" class="small text-muted">
                Pilih percakapan untuk melihat profil penumpang &amp; histori booking VSudoTrans.
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
<script>
(function () {
  var APP = <?= json_encode(APP_URL) ?>;
  var CSRF = <?= json_encode(csrf_token()) ?>;
  var CAN_REPLY_GLOBAL = <?= json_encode($canReplyGlobal) ?>;
  var CAN_TRAVEL_FORM = <?= json_encode($canTravelForm) ?>;
  var CAN_RENTAL_FORM = <?= json_encode($canRentalForm) ?>;
  var POLL_URL = APP + '/api/wa/poll.php';
  var SEND_URL = APP + '/api/wa/send.php';
  var ACT_URL  = APP + '/api/wa/action.php';
  var AI_URL   = APP + '/api/wa/ai_extract.php';
  var WS_TOK_URL = APP + '/api/wa/ws_token.php';

  var state = {
    sessionId: 0,
    filter: 'all',
    tag: '',
    q: '',
    convId: 0,
    activeConv: null,
    lastMsgId: 0,
    firstMsgId: 0,
    hasOlder: false,
    sessions: [],
    quickReplies: [],
    agents: [],
    presetTags: ['Hot Lead', 'Sudah DP', 'VIP', 'Komplain', 'Follow Up'],
    prevUnread: null,
    soundEnabled: localStorage.getItem('vst_wa_sound') !== '0',
    desktopNotifEnabled: localStorage.getItem('vst_wa_desktop_notif') !== '0',
    isNoteMode: false,
    quotedWamid: '',
    isSending: false,
    pollTimer: null,
    pollSeq: 0,
    pollCtrl: null,
    wsPollTimer: null,
    ws: null,
    wsConnected: false
  };

  var elGrid = document.getElementById('waOmniGrid');
  var elStrip = document.getElementById('waSessionStrip');
  var elTabs = document.getElementById('waChannelTabs');
  var elConvList = document.getElementById('waConvList');
  var elChatHdr = document.getElementById('waChatHeader');
  var elHermesNotice = document.getElementById('waHermesNotice');
  var elEmpty = document.getElementById('waEmptyState');
  var elMsgScroll = document.getElementById('waMsgScroll');
  var elMsgContainer = document.getElementById('waMsgContainer');
  var elLoadOlderWrap = document.getElementById('waLoadOlderWrap');
  var elCompWrap = document.getElementById('waComposerWrap');
  var elSendForm = document.getElementById('waSendForm');
  var elReadonlyWarn = document.getElementById('waReadonlyWarn');
  var elMsgInput = document.getElementById('waMsgInput');
  var elFileInput = document.getElementById('waFileInput');
  var elFileChip = document.getElementById('waFileChip');
  var elFileName = document.getElementById('waFileName');
  var elQuoteBar = document.getElementById('waQuoteBar');
  var elQuoteText = document.getElementById('waQuoteText');
  var elQuickPop = document.getElementById('waQuickPop');
  var elCrmBody = document.getElementById('waCrmBody');
  var elCrmPanel = document.getElementById('waCrmPanel');
  var elAssignSel = document.getElementById('waAssignSelect');
  var elResolveBtn = document.getElementById('waResolveBtn');
  var elRtBadge = document.getElementById('waRtModeBadge');
  var elSoundBtn = document.getElementById('waSoundBtn');
  var elNotifBtn = document.getElementById('waDesktopNotifBtn');
  var elTagFilter = document.getElementById('waTagFilterSelect');
  var elHdrTags = document.getElementById('waHdrTags');

  function playNotifBeep() {
    if (!state.soundEnabled) return;
    try {
      var AC = window.AudioContext || window.webkitAudioContext;
      if (!AC) return;
      var ctx = new AC();
      var osc = ctx.createOscillator();
      var gain = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(880, ctx.currentTime);
      osc.frequency.exponentialRampToValueAtTime(1174, ctx.currentTime + 0.08);
      gain.gain.setValueAtTime(0.08, ctx.currentTime);
      gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.25);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start();
      osc.stop(ctx.currentTime + 0.25);
    } catch (e) {}
  }

  function updateNotifButtonsUI() {
    if (elSoundBtn) {
      elSoundBtn.innerHTML = state.soundEnabled
        ? '<i class="bi bi-volume-up-fill text-success me-1"></i><span>Suara On</span>'
        : '<i class="bi bi-volume-mute me-1"></i><span>Suara Off</span>';
    }
    if (!elNotifBtn) return;
    if (!('Notification' in window)) {
      elNotifBtn.innerHTML = '<i class="bi bi-bell-slash text-muted me-1"></i><span>Notif N/A</span>';
      elNotifBtn.title = 'Notifikasi pop-up memerlukan browser modern di HTTPS';
      return;
    }
    var perm = Notification.permission;
    if (perm === 'granted') {
      if (state.desktopNotifEnabled) {
        elNotifBtn.innerHTML = '<i class="bi bi-bell-fill text-success me-1"></i><span>Notif On</span>';
        elNotifBtn.title = 'Notifikasi pop-up saat tab tidak aktif menyala (klik untuk matikan)';
      } else {
        elNotifBtn.innerHTML = '<i class="bi bi-bell-slash text-muted me-1"></i><span>Notif Off</span>';
        elNotifBtn.title = 'Notifikasi pop-up dimatikan (klik untuk nyalakan)';
      }
    } else if (perm === 'denied') {
      elNotifBtn.innerHTML = '<i class="bi bi-bell-slash text-danger me-1"></i><span>Notif Diblokir</span>';
      elNotifBtn.title = 'Klik untuk melihat cara membuka blokir notifikasi di browser';
    } else {
      elNotifBtn.innerHTML = '<i class="bi bi-bell me-1"></i><span>Aktifkan Notif</span>';
      elNotifBtn.title = 'Aktifkan notifikasi pop-up browser saat chat baru masuk';
    }
  }
  updateNotifButtonsUI();

  function notifyDesktop(title, body) {
    if (!state.desktopNotifEnabled || !('Notification' in window) || Notification.permission !== 'granted') return;
    if (!document.hidden && document.hasFocus()) return;
    try {
      var n = new Notification(title, { body: body || 'Pesan WhatsApp baru masuk' });
      n.onclick = function () { window.focus(); n.close(); };
    } catch (e) {}
  }

  function esc(s) {
    var d = document.createElement('div');
    d.textContent = s == null ? '' : String(s);
    return d.innerHTML;
  }

  function formatWaText(raw) {
    var src = String(raw == null ? '' : raw);
    var blocks = [];
    src = src.replace(/```([\s\S]*?)```/g, function (_m, inner) {
      var idx = blocks.length;
      blocks.push('<pre class="wa-md-pre">' + esc(String(inner).replace(/^\r?\n|\r?\n$/g, '')) + '</pre>');
      return '%%WABLOCK' + idx + '%%';
    });

    var safe = esc(src);

    var codes = [];
    safe = safe.replace(/`([^`\r\n]+)`/g, function (_m, inner) {
      var idx = codes.length;
      codes.push('<code>' + inner + '</code>');
      return '%%WACODE' + idx + '%%';
    });

    var urls = [];
    safe = safe.replace(/https?:\/\/[^\s<>"']+/gi, function (rawUrl) {
      var clean = rawUrl;
      var suffix = '';
      while (clean.length > 0 && /[.,!?:)\]]$/.test(clean)) {
        suffix = clean.slice(-1) + suffix;
        clean = clean.slice(0, -1);
      }
      while (clean.length > 0 && /;$/.test(clean) && !/&(?:amp|lt|gt);$/i.test(clean)) {
        suffix = ';' + suffix;
        clean = clean.slice(0, -1);
      }
      if (!/^https?:\/\/\S+/i.test(clean)) return rawUrl;
      var idx = urls.length;
      urls.push('<a href="' + clean + '" target="_blank" rel="noopener noreferrer">' + clean + '</a>');
      return '%%WAURL' + idx + '%%' + suffix;
    });

    var applyBold = function (s) {
      return s.replace(/(^|[\s(>\[_~]|<em>|<del>)\*([^\s*](?:[^\n*]*[^\s*])?)\*(?=[\s.,!?:;)\]<_~*]|<\/em>|<\/del>|$)/g, '$1<strong>$2</strong>');
    };
    var applyItalic = function (s) {
      return s.replace(/(^|[\s(>\[~]|<strong>|<del>)_([^\s_](?:[^\n_]*[^\s_])?)_(?=[\s.,!?:;)\]<~]|<\/strong>|<\/del>|$)/g, '$1<em>$2</em>');
    };
    var applyStrike = function (s) {
      return s.replace(/(^|[\s(>\[_*]|<strong>|<em>)~([^\s~](?:[^\n~]*[^\s~])?)~(?=[\s.,!?:;)\]<_*]|<\/strong>|<\/em>|$)/g, '$1<del>$2</del>');
    };

    safe = applyBold(safe);
    safe = applyItalic(safe);
    safe = applyStrike(safe);
    safe = applyBold(safe);

    var lines = safe.split(/\r?\n/);
    var outLines = lines.map(function (ln) {
      var trimLn = ln.trim();
      if (/^%%WABLOCK\d+%%$/.test(trimLn)) {
        return trimLn;
      }
      if (/^&gt;\s+.+$/.test(ln)) {
        return '<div class="wa-md-quote wa-md-line">' + ln.replace(/^&gt;\s+/, '') + '</div>';
      }
      if (/^[-*]\s+.+$/.test(ln)) {
        return '<div class="wa-md-li wa-md-line">&bull; ' + ln.replace(/^[-*]\s+/, '') + '</div>';
      }
      if (/^\d+\.\s+.+$/.test(ln)) {
        return ln.replace(/^(\d+)\.\s+(.+)$/, '<div class="wa-md-li wa-md-line"><span class="fw-semibold">$1.</span> $2</div>');
      }
      if (trimLn === '') {
        return '<div class="wa-md-empty"></div>';
      }
      return '<div class="wa-md-line">' + ln + '</div>';
    });

    var html = outLines.join('');
    html = html.replace(/%%WAURL(\d+)%%/g, function (_m, i) { return urls[Number(i)] || ''; });
    html = html.replace(/%%WACODE(\d+)%%/g, function (_m, i) { return codes[Number(i)] || ''; });
    html = html.replace(/%%WABLOCK(\d+)%%/g, function (_m, i) { return blocks[Number(i)] || ''; });
    return html;
  }

  function fmtTime(dtStr) {
    if (!dtStr) return '';
    var p = String(dtStr).split(' ');
    if (p.length < 2) return dtStr;
    return p[1].slice(0, 5);
  }

  function statusDotClass(st) {
    if (st === 'connected') return 'bg-success';
    if (st === 'qr' || st === 'connecting') return 'bg-warning';
    return 'bg-danger';
  }

  function postAction(payload) {
    payload.csrf_token = CSRF;
    return fetch(ACT_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (r) { return r.json(); });
  }

  function renderSessionsUI() {
    var stripHtml = '';
    var tabHtml = '<button type="button" class="btn btn-sm ' + (state.sessionId === 0 ? 'btn-primary active' : 'btn-outline-secondary') + ' py-0 px-2 wa-sess-tab" data-sid="0">Semua</button>';
    var totalSla = 0;

    state.sessions.forEach(function (s) {
      var sid = Number(s.id);
      var sla = Number(s.sla_overdue || 0);
      var unr = Number(s.unread_total || 0);
      totalSla += sla;
      stripHtml += '<span class="badge bg-body border text-body d-inline-flex align-items-center gap-1">'
        + '<span class="rounded-circle d-inline-block ' + statusDotClass(s.status) + '" style="width:8px;height:8px"></span>'
        + esc(s.label)
        + (unr > 0 ? '<span class="badge text-bg-primary ms-1">' + unr + '</span>' : '')
        + (sla > 0 ? '<span class="badge text-bg-danger ms-1" title="Belum dibalas >5 menit">' + sla + '&gt;5m</span>' : '')
        + '</span>';

      var activeCls = state.sessionId === sid ? 'btn-primary active' : 'btn-outline-secondary';
      tabHtml += '<button type="button" class="btn btn-sm ' + activeCls + ' py-0 px-2 wa-sess-tab" data-sid="' + sid + '">'
        + esc(s.label)
        + (unr > 0 ? ' <span class="badge text-bg-light text-dark">' + unr + '</span>' : '')
        + (sla > 0 ? ' <span class="badge text-bg-danger">' + sla + '</span>' : '')
        + '</button>';
    });

    if (state.sessions.length) {
      elStrip.innerHTML = stripHtml;
      elTabs.innerHTML = tabHtml;
    }

    var slaOpt = document.querySelector('#waFilterSelect option[value="sla_overdue"]');
    if (slaOpt) {
      slaOpt.textContent = totalSla > 0 ? ('Belum Dibalas > 5 mnt (' + totalSla + ')') : 'Belum Dibalas (> 5 mnt)';
    }

    document.querySelectorAll('.wa-sess-tab').forEach(function (btn) {
      btn.addEventListener('click', function () {
        state.sessionId = Number(btn.getAttribute('data-sid'));
        renderSessionsUI();
        pollNow(false);
      });
    });
  }

  function renderConversations(convs) {
    if (!convs.length) {
      elConvList.innerHTML = '<div class="text-center text-muted small py-5">Tidak ada percakapan cocok.</div>';
      return;
    }
    var html = '';
    convs.forEach(function (c) {
      var isAct = Number(c.id) === state.convId;
      var iconBadge = c.is_group ? '<i class="bi bi-people-fill text-primary me-1" title="Grup WA"></i>' : '';
      var botIcon = c.session_type === 'bot_hermes' ? '<i class="bi bi-robot text-info me-1" title="Nomor Hermes"></i>' : '';
      var tagHtml = '';
      if (c.tags) {
        String(c.tags).split(',').filter(Boolean).slice(0, 3).forEach(function (tg) {
          tagHtml += '<span class="badge bg-warning-subtle text-warning-emphasis border ms-1" style="font-size:.62rem">' + esc(tg) + '</span>';
        });
      }
      html += '<div class="wa-conv-item' + (isAct ? ' active' : '') + '" data-cid="' + c.id + '">'
        + '<div class="d-flex justify-content-between align-items-start gap-1">'
        + '<div class="fw-semibold text-truncate small">' + iconBadge + botIcon + esc(c.contact_name || c.phone) + '</div>'
        + '<span class="text-muted flex-shrink-0" style="font-size:.7rem">' + esc(fmtTime(c.last_message_at)) + '</span>'
        + '</div>'
        + '<div class="d-flex justify-content-between align-items-center gap-1 mt-1">'
        + '<div class="text-muted text-truncate" style="font-size:.77rem">' + esc(c.last_message_preview || '') + '</div>'
        + '<div class="d-flex align-items-center gap-1 flex-shrink-0">'
        + (c.sla_overdue ? '<span class="badge text-bg-danger" style="font-size:.65rem">' + c.wait_minutes + 'm</span>' : '')
        + (c.unread_count > 0 ? '<span class="badge rounded-pill text-bg-success" style="font-size:.68rem">' + c.unread_count + '</span>' : '')
        + '</div></div>'
        + '<div class="d-flex justify-content-between align-items-center gap-1 mt-1" style="font-size:.68rem">'
        + '<span class="text-muted text-truncate">' + esc(c.session_label) + (c.assigned_name ? (' · ' + esc(c.assigned_name)) : '') + tagHtml + '</span>'
        + (c.viewing_name ? '<span class="badge bg-info-subtle text-info-emphasis">Dilihat: ' + esc(c.viewing_name) + '</span>' : '')
        + '</div></div>';
    });
    elConvList.innerHTML = html;
    elConvList.querySelectorAll('.wa-conv-item').forEach(function (row) {
      row.addEventListener('click', function () {
        selectConversation(Number(row.getAttribute('data-cid')));
      });
    });
  }

  function ackIcon(ack) {
    if (ack === 'pending') return '<i class="bi bi-clock text-muted ms-1"></i>';
    if (ack === 'sent') return '<i class="bi bi-check text-muted ms-1"></i>';
    if (ack === 'delivered') return '<i class="bi bi-check-all text-muted ms-1"></i>';
    if (ack === 'read') return '<i class="bi bi-check-all text-primary ms-1"></i>';
    if (ack === 'failed') return '<i class="bi bi-exclamation-circle-fill text-danger ms-1" title="Gagal kirim"></i>';
    return '';
  }

  function senderBadge(m) {
    if (m.msg_type === 'note') {
      return '<span class="badge text-bg-warning me-1">Catatan Internal · ' + esc(m.sender_name || 'CS') + '</span>';
    }
    if (m.direction !== 'out') return '';
    if (m.sender_type === 'bot_hermes') return '<span class="badge bg-info-subtle text-info-emphasis border me-1">Bot Hermes</span>';
    if (m.sender_type === 'phone_device') return '<span class="badge bg-secondary-subtle text-secondary border me-1">Via HP</span>';
    if (m.sender_type === 'system') return '<span class="badge bg-primary-subtle text-primary-emphasis border me-1">Sistem</span>';
    return '<span class="text-muted me-1">' + esc(m.sender_name || 'CS') + '</span>';
  }

  function renderBubbleHtml(m) {
    var rowCls = m.msg_type === 'note' ? 'note' : (m.direction === 'out' ? 'out' : 'in');
    var partHtml = '';
    if (m.direction === 'in' && m.participant_name) {
      partHtml = '<div class="fw-semibold text-primary mb-1" style="font-size:.73rem">' + esc(m.participant_name) + '</div>';
    }
    var quoteHtml = '';
    if (m.quoted_body) {
      quoteHtml = '<div class="wa-quote-box text-truncate">' + esc(m.quoted_body) + '</div>';
    }
    var mediaHtml = '';
    if (m.media_url) {
      if (m.msg_type === 'image' || m.msg_type === 'sticker') {
        mediaHtml = '<div class="mb-1"><a href="' + esc(m.media_url) + '" target="_blank" rel="noopener"><img src="' + esc(m.media_url) + '" alt="Media" class="rounded img-fluid" style="max-height:240px"></a></div>';
      } else if (m.msg_type === 'audio') {
        mediaHtml = '<audio controls class="mb-1" style="max-width:250px"><source src="' + esc(m.media_url) + '"></audio>';
      } else if (m.msg_type === 'video') {
        mediaHtml = '<video controls class="mb-1 rounded" style="max-width:260px;max-height:220px"><source src="' + esc(m.media_url) + '"></video>';
      } else {
        mediaHtml = '<div class="mb-1"><a href="' + esc(m.media_url) + '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary py-0 px-2"><i class="bi bi-file-earmark-arrow-down me-1"></i>' + esc(m.media_name || 'Unduh Dokumen') + '</a></div>';
      }
    }
    var replyBtn = (m.wa_message_id && m.msg_type !== 'note')
      ? '<button type="button" class="btn btn-link btn-sm p-0 ms-2 text-muted text-decoration-none wa-btn-quote" data-wamid="' + esc(m.wa_message_id) + '" data-qtxt="' + esc((m.body || '[' + m.msg_type + ']').slice(0, 80)) + '" title="Balas pesan ini"><i class="bi bi-reply"></i></button>'
      : '';

    var bodyHtml = '';
    if (m.body) {
      if (m.msg_type === 'location') {
        var mUrl = String(m.body).match(/https:\/\/maps\.google\.com\/\?q=[^\s]+/i);
        if (mUrl) {
          var labelTxt = String(m.body).replace(mUrl[0], '').replace(/[—\-]\s*$/, '').trim();
          bodyHtml = '<div>'
            + (labelTxt ? '<div class="mb-1">' + esc(labelTxt) + '</div>' : '')
            + '<a href="' + esc(mUrl[0]) + '" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary py-0 px-2">'
            + '<i class="bi bi-geo-alt-fill me-1"></i>Buka Lokasi di Google Maps</a></div>';
        } else {
          bodyHtml = '<div class="wa-msg-body">' + formatWaText(m.body) + '</div>';
        }
      } else {
        bodyHtml = '<div class="wa-msg-body">' + formatWaText(m.body) + '</div>';
      }
    }

    return '<div class="wa-bubble-row ' + rowCls + '" data-mid="' + m.id + '">'
      + '<div class="wa-bubble ' + rowCls + '">'
      + partHtml + quoteHtml + mediaHtml
      + bodyHtml
      + '<div class="d-flex justify-content-end align-items-center mt-1" style="font-size:.67rem;opacity:.8">'
      + senderBadge(m)
      + '<span>' + esc(fmtTime(m.wa_timestamp)) + '</span>'
      + '<span class="wa-ack-slot">' + (m.direction === 'out' && m.msg_type !== 'note' ? ackIcon(m.ack_status) : '') + '</span>'
      + replyBtn
      + '</div>'
      + '<div class="wa-err-slot">' + (m.error_msg ? '<div class="text-danger small mt-1">' + esc(m.error_msg) + '</div>' : '') + '</div>'
      + '</div></div>';
  }

  elMsgContainer.addEventListener('click', function (ev) {
    var b = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-quote') : null;
    if (!b) return;
    state.quotedWamid = b.getAttribute('data-wamid') || '';
    elQuoteText.textContent = b.getAttribute('data-qtxt') || 'Pesan';
    elQuoteBar.classList.remove('d-none');
    elMsgInput.focus();
  });

  function renderCrm(crm) {
    if (!crm) return;
    if (crm.is_group) {
      elCrmBody.innerHTML = '<div class="alert alert-light border py-2 px-3 small">'
        + '<i class="bi bi-people-fill text-primary me-1"></i><strong>Grup WhatsApp Kerja</strong>'
        + '<div class="text-muted mt-1">Riwayat grup tampil terpusat di website bersama nama masing-masing pengirim.</div></div>';
      return;
    }

    var aiBtns = '';
    if (CAN_TRAVEL_FORM || CAN_RENTAL_FORM) {
      aiBtns = '<div class="d-grid gap-1 mb-3">'
        + (CAN_TRAVEL_FORM ? '<button type="button" class="btn btn-sm btn-outline-primary wa-ai-extract" data-type="travel"><i class="bi bi-stars me-1"></i>Ekstrak ke Booking Travel (AI)</button>' : '')
        + (CAN_RENTAL_FORM ? '<button type="button" class="btn btn-sm btn-outline-secondary wa-ai-extract" data-type="rental"><i class="bi bi-stars me-1"></i>Ekstrak ke Booking Rental (AI)</button>' : '')
        + '</div>';
    }

    var pax = crm.passenger;
    var html = aiBtns;
    if (!pax) {
      html += '<div class="alert alert-warning py-2 px-2 small mb-2">'
        + 'Nomor ini belum tertaut ke data Penumpang VSudoTrans.'
        + '<div class="mt-2"><a href="' + esc(APP + '/pages/transport/passengers/form.php') + '" target="_blank" class="btn btn-sm btn-success py-0 px-2"><i class="bi bi-person-plus me-1"></i>Tambah Penumpang</a></div>'
        + '</div>';
    } else {
      html += '<div class="card border mb-3"><div class="card-body p-2">'
        + '<div class="fw-bold">' + esc(pax.name) + '</div>'
        + '<div class="text-muted small">' + esc(pax.code || '') + ' · ' + esc(pax.phone_number || '') + '</div>'
        + (pax.note ? '<div class="text-muted small mt-1">' + esc(pax.note) + '</div>' : '')
        + '</div></div>';
    }

    var bks = crm.bookings || [];
    var canReplyCur = CAN_REPLY_GLOBAL && (!state.activeConv || Number(state.activeConv.can_reply || 0) === 1);
    var disAttr = canReplyCur ? '' : ' disabled';
    html += '<div class="fw-semibold mb-2">Riwayat Booking (' + bks.length + ')</div>';
    if (!bks.length) {
      html += '<div class="text-muted small">Belum ada booking tercatat untuk kontak ini.</div>';
    } else {
      bks.forEach(function (b) {
        var stBadge = b.status === 'cancelled' ? 'danger' : (b.status === 'done' ? 'success' : 'primary');
        html += '<div class="card border mb-2"><div class="card-body p-2">'
          + '<div class="d-flex justify-content-between align-items-center">'
          + '<a href="' + esc(b.detail_url) + '" target="_blank" class="fw-bold text-decoration-none">' + esc(b.document_number) + '</a>'
          + '<span class="badge text-bg-' + stBadge + '">' + esc(b.status) + '</span>'
          + '</div>'
          + '<div class="small text-muted">' + esc(b.date_label) + ' · ' + esc(b.time_label) + '</div>'
          + '<div class="small">' + esc(b.route) + '</div>'
          + '<div class="small mt-1">Tagihan: <strong>Rp ' + Number(b.total_price).toLocaleString('id-ID') + '</strong>'
          + (b.remaining > 0.01 ? ' <span class="text-danger">(Sisa Rp ' + Number(b.remaining).toLocaleString('id-ID') + ')</span>' : ' <span class="text-success">(Lunas)</span>')
          + '</div>'
          + '<div class="d-flex flex-wrap gap-1 mt-2">'
          + '<button type="button" class="btn btn-sm btn-outline-success py-0 px-2 wa-insert-tpl" data-tpl="' + esc(b.tpl_ticket) + '"' + disAttr + '>E-Tiket</button>'
          + '<button type="button" class="btn btn-sm btn-danger py-0 px-2 wa-send-pdf" data-btype="' + esc(b.type) + '" data-bid="' + b.id + '"' + disAttr + '><i class="bi bi-file-earmark-pdf me-1"></i>Kirim PDF</button>'
          + (b.remaining > 0.01 ? '<button type="button" class="btn btn-sm btn-outline-warning py-0 px-2 wa-insert-tpl" data-tpl="' + esc(b.tpl_bill) + '"' + disAttr + '>Tagihan/QRIS</button>' : '')
          + '<button type="button" class="btn btn-sm btn-outline-info py-0 px-2 wa-insert-tpl" data-tpl="' + esc(b.tpl_driver) + '"' + disAttr + '>Info Sopir</button>'
          + '</div></div></div>';
      });
    }
    elCrmBody.innerHTML = html;

    elCrmBody.querySelectorAll('.wa-insert-tpl').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (btn.disabled) return;
        elMsgInput.value = btn.getAttribute('data-tpl') || '';
        elMsgInput.dispatchEvent(new Event('input'));
        elMsgInput.focus();
      });
    });
    elCrmBody.querySelectorAll('.wa-send-pdf').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (btn.disabled || !state.convId) return;
        var origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.textContent = 'Mengirim...';
        postAction({
          action: 'send_booking_pdf',
          conv_id: state.convId,
          booking_type: btn.getAttribute('data-btype'),
          booking_id: Number(btn.getAttribute('data-bid'))
        }).then(function (r) {
          btn.disabled = false;
          btn.innerHTML = origHtml;
          if (!r.ok) {
            alert(r.error || 'Gagal mengirim PDF E-Tiket');
            return;
          }
          pollNow(false, false, true);
        }).catch(function () {
          btn.disabled = false;
          btn.innerHTML = origHtml;
        });
      });
    });
    elCrmBody.querySelectorAll('.wa-ai-extract').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var bType = btn.getAttribute('data-type');
        var preWin = window.open('about:blank', '_blank');
        btn.disabled = true;
        fetch(AI_URL + '?conv_id=' + encodeURIComponent(state.convId))
          .then(function (r) { return r.json(); })
          .then(function (d) {
            btn.disabled = false;
            if (d.ok && d.text) {
              sessionStorage.setItem('vst_wa_ai_prefill', d.text);
              var targetUrl = APP + '/pages/' + bType + '/bookings/form.php?from_wa=1';
              if (preWin && !preWin.closed) preWin.location.href = targetUrl;
              else window.open(targetUrl, '_blank');
            } else {
              if (preWin && !preWin.closed) preWin.close();
              alert(d.error || 'Belum ada teks percakapan yang cukup untuk diekstrak.');
            }
          })
          .catch(function () {
            btn.disabled = false;
            if (preWin && !preWin.closed) preWin.close();
          });
      });
    });
  }

  function applyActiveConvHeader(conv) {
    state.activeConv = conv;
    if (!conv) {
      elChatHdr.classList.add('d-none');
      elHermesNotice.classList.add('d-none');
      elMsgScroll.classList.add('d-none');
      elCompWrap.classList.add('d-none');
      elEmpty.classList.remove('d-none');
      return;
    }
    elEmpty.classList.add('d-none');
    elChatHdr.classList.remove('d-none');
    elMsgScroll.classList.remove('d-none');
    elCompWrap.classList.remove('d-none');

    document.getElementById('waHdrName').textContent = conv.contact_name || conv.phone || conv.remote_jid;
    document.getElementById('waHdrSess').textContent = conv.session_label || '';
    document.getElementById('waHdrSub').textContent = conv.is_group == 1 ? 'Grup WhatsApp' : (conv.phone || conv.remote_jid);
    document.getElementById('waHdrAvatar').textContent = conv.is_group == 1 ? 'GR' : String(conv.contact_name || 'WA').slice(0, 2).toUpperCase();

    if (conv.session_type === 'bot_hermes') {
      elHermesNotice.classList.remove('d-none');
    } else {
      elHermesNotice.classList.add('d-none');
    }

    elAssignSel.value = String(conv.assigned_user_id || 0);
    if (conv.status === 'resolved') {
      elResolveBtn.className = 'btn btn-sm btn-outline-warning';
      elResolveBtn.innerHTML = '<i class="bi bi-arrow-counterclockwise me-1"></i><span>Buka Lagi</span>';
    } else {
      elResolveBtn.className = 'btn btn-sm btn-outline-success';
      elResolveBtn.innerHTML = '<i class="bi bi-check2-circle me-1"></i><span>Selesai</span>';
    }

    var canReply = CAN_REPLY_GLOBAL && Number(conv.can_reply || 0) === 1;
    elAssignSel.disabled = !canReply;
    elResolveBtn.disabled = !canReply;
    var elFmtBar = document.getElementById('waFmtBar');
    if (elFmtBar) elFmtBar.classList.toggle('d-none', !canReply);
    elSendForm.classList.toggle('d-none', !canReply);
    elReadonlyWarn.classList.toggle('d-none', canReply);

    if (elHdrTags) {
      var curTags = String(conv.tags || '').split(',').filter(Boolean);
      var tagBtns = '';
      state.presetTags.forEach(function (tg) {
        var on = curTags.indexOf(tg) !== -1;
        tagBtns += '<button type="button" class="btn btn-sm py-0 px-2 wa-tag-toggle '
          + (on ? 'btn-warning text-dark fw-semibold' : 'btn-outline-secondary')
          + '" style="font-size:.67rem" data-tag="' + esc(tg) + '"' + (canReply ? '' : ' disabled') + '>' + esc(tg) + '</button>';
      });
      elHdrTags.innerHTML = tagBtns;
      elHdrTags.querySelectorAll('.wa-tag-toggle').forEach(function (tb) {
        tb.addEventListener('click', function () {
          var t = tb.getAttribute('data-tag');
          var idx = curTags.indexOf(t);
          if (idx === -1) curTags.push(t);
          else curTags.splice(idx, 1);
          postAction({ action: 'set_tags', conv_id: state.convId, tags: curTags }).then(function (r) {
            if (r.ok && state.activeConv) {
              state.activeConv.tags = r.tags || '';
              applyActiveConvHeader(state.activeConv);
              pollNow(false, false, false);
            }
          });
        });
      });
    }
  }

  function selectConversation(cid) {
    state.convId = cid;
    state.lastMsgId = 0;
    state.firstMsgId = 0;
    state.hasOlder = false;
    elMsgContainer.innerHTML = '';
    elGrid.classList.add('mobile-chat-open');
    document.body.classList.add('wa-mobile-chat-open');
    if (state.pollCtrl) {
      try { state.pollCtrl.abort(); } catch (e) {}
    }
    pollNow(true, true, true);
  }

  function pollNow(includeMeta, includeCrm, markSeen) {
    var reqConvId = state.convId;
    var reqSeq = ++state.pollSeq;
    var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    if (state.pollCtrl && (includeCrm || markSeen)) {
      try { state.pollCtrl.abort(); } catch (e) {}
    }
    state.pollCtrl = ctrl;

    var params = new URLSearchParams({
      session_id: String(state.sessionId),
      filter: state.filter,
      tag: state.tag,
      q: state.q,
      conv_id: String(reqConvId),
      since_msg_id: String(state.lastMsgId),
      include_meta: includeMeta ? '1' : '0',
      include_crm: includeCrm ? '1' : '0',
      mark_seen: markSeen ? '1' : '0'
    });
    return fetch(POLL_URL + '?' + params.toString(), ctrl ? { signal: ctrl.signal } : {})
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) return;
        var newUnread = Number(d.unread_total || 0);
        if (state.prevUnread !== null && newUnread > state.prevUnread) {
          playNotifBeep();
          notifyDesktop('Inbox WhatsApp VSudoTrans', 'Ada ' + newUnread + ' chat belum dibaca');
        }
        state.prevUnread = newUnread;
        state.sessions = d.sessions || [];
        if (includeMeta) {
          state.quickReplies = d.quickReplies || d.quick_replies || [];
          state.agents = d.agents || [];
          if (Array.isArray(d.preset_tags) && d.preset_tags.length) {
            state.presetTags = d.preset_tags;
          }
          if (elTagFilter) {
            var tOpts = '<option value="">Semua Tag</option>';
            state.presetTags.forEach(function (tg) {
              tOpts += '<option value="' + esc(tg) + '"' + (state.tag === tg ? ' selected' : '') + '>' + esc(tg) + '</option>';
            });
            elTagFilter.innerHTML = tOpts;
          }
          var opts = '<option value="0">— Belum Assign —</option>';
          state.agents.forEach(function (a) {
            opts += '<option value="' + a.id + '">' + esc(a.full_name) + '</option>';
          });
          elAssignSel.innerHTML = opts;
        }
        renderSessionsUI();
        renderConversations(d.conversations || []);

        // Abaikan pembaruan ruang chat bila user sudah pindah percakapan saat request di perjalanan
        if (reqConvId !== state.convId || (reqConvId > 0 && reqSeq < state.pollSeq && includeCrm)) {
          return;
        }

        if (d.active_conv) {
          applyActiveConvHeader(d.active_conv);
        }
        if (d.crm) {
          renderCrm(d.crm);
        }

        var ackUpdates = d.ack_updates || [];
        if (ackUpdates.length) {
          ackUpdates.forEach(function (ak) {
            var row = elMsgContainer.querySelector('[data-mid="' + ak.id + '"]');
            if (!row) return;
            var slot = row.querySelector('.wa-ack-slot');
            if (slot) slot.innerHTML = ackIcon(ak.ack_status);
            var errSlot = row.querySelector('.wa-err-slot');
            if (errSlot) {
              errSlot.innerHTML = ak.error_msg ? ('<div class="text-danger small mt-1">' + esc(ak.error_msg) + '</div>') : '';
            }
          });
        }

        var msgs = d.messages || [];
        if (msgs.length) {
          var wasNearBottom = (elMsgScroll.scrollHeight - elMsgScroll.scrollTop - elMsgScroll.clientHeight) < 120;
          var isInitial = state.lastMsgId === 0;
          var frag = '';
          msgs.forEach(function (m) {
            if (!elMsgContainer.querySelector('[data-mid="' + m.id + '"]')) {
              frag += renderBubbleHtml(m);
            }
            if (m.id > state.lastMsgId) state.lastMsgId = m.id;
            if (state.firstMsgId === 0 || m.id < state.firstMsgId) state.firstMsgId = m.id;
          });
          if (frag) {
            elMsgContainer.insertAdjacentHTML('beforeend', frag);
            if (isInitial || wasNearBottom) {
              elMsgScroll.scrollTop = elMsgScroll.scrollHeight;
            }
          }
          if (isInitial) {
            state.hasOlder = Boolean(d.has_older);
            elLoadOlderWrap.classList.toggle('d-none', !state.hasOlder);
          }
        }
      })
      .catch(function () {});
  }

  // Load older cursor messages
  document.getElementById('waLoadOlderBtn').addEventListener('click', function () {
    if (!state.convId || !state.firstMsgId) return;
    var reqCid = state.convId;
    var params = new URLSearchParams({
      conv_id: String(reqCid),
      before_msg_id: String(state.firstMsgId)
    });
    fetch(POLL_URL + '?' + params.toString())
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok || reqCid !== state.convId) return;
        var msgs = d.messages || [];
        var prevH = elMsgScroll.scrollHeight;
        var frag = '';
        msgs.forEach(function (m) {
          if (!elMsgContainer.querySelector('[data-mid="' + m.id + '"]')) {
            frag += renderBubbleHtml(m);
          }
          if (state.firstMsgId === 0 || m.id < state.firstMsgId) state.firstMsgId = m.id;
        });
        if (frag) {
          elMsgContainer.insertAdjacentHTML('afterbegin', frag);
          elMsgScroll.scrollTop = elMsgScroll.scrollHeight - prevH;
        }
        state.hasOlder = Boolean(d.has_older);
        elLoadOlderWrap.classList.toggle('d-none', !state.hasOlder);
      });
  });

  // Send message / Note
  function sendCurrentMessage() {
    if (state.isSending || !state.convId) return;
    var txt = elMsgInput.value.trim();
    var file = elFileInput.files && elFileInput.files[0];
    if (!txt && !file) return;

    state.isSending = true;
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    fd.append('conv_id', String(state.convId));
    fd.append('body', txt);
    fd.append('is_note', state.isNoteMode ? '1' : '0');
    if (state.quotedWamid) fd.append('quoted_wa_msg_id', state.quotedWamid);
    if (file && !state.isNoteMode) fd.append('media', file);

    fetch(SEND_URL, { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        state.isSending = false;
        if (!res.ok) {
          alert(res.error || 'Gagal mengirim pesan');
          return;
        }
        elMsgInput.value = '';
        elMsgInput.style.height = 'auto';
        elFileInput.value = '';
        elFileChip.classList.add('d-none');
        state.quotedWamid = '';
        elQuoteBar.classList.add('d-none');
        elQuickPop.classList.add('d-none');
        pollNow(false, false, true);
      })
      .catch(function () {
        state.isSending = false;
      });
  }

  function applyWaFormat(wrap, prefix) {
    if (!elMsgInput) return;
    var val = elMsgInput.value;
    var st = elMsgInput.selectionStart != null ? elMsgInput.selectionStart : val.length;
    var en = elMsgInput.selectionEnd != null ? elMsgInput.selectionEnd : val.length;
    if (wrap) {
      var sel = val.slice(st, en);
      if (sel.length > 0) {
        var rep = wrap === '```' ? ('```\n' + sel + '\n```') : (wrap + sel + wrap);
        elMsgInput.value = val.slice(0, st) + rep + val.slice(en);
        elMsgInput.setSelectionRange(st + wrap.length + (wrap === '```' ? 1 : 0), st + rep.length - wrap.length - (wrap === '```' ? 1 : 0));
      } else {
        var ph = wrap === '```' ? 'kode' : 'teks';
        var ins = wrap === '```' ? ('```\n' + ph + '\n```') : (wrap + ph + wrap);
        elMsgInput.value = val.slice(0, st) + ins + val.slice(en);
        var pStart = st + wrap.length + (wrap === '```' ? 1 : 0);
        elMsgInput.setSelectionRange(pStart, pStart + ph.length);
      }
    } else if (prefix) {
      var lineStart = val.lastIndexOf('\n', Math.max(0, st - 1)) + 1;
      elMsgInput.value = val.slice(0, lineStart) + prefix + val.slice(lineStart);
      elMsgInput.setSelectionRange(st + prefix.length, en + prefix.length);
    }
    elMsgInput.dispatchEvent(new Event('input'));
    elMsgInput.focus();
  }
  window.__vstFormatWaText = formatWaText;

  document.querySelectorAll('#waFmtBar [data-wa-wrap], #waFmtBar [data-wa-prefix]').forEach(function (fb) {
    fb.addEventListener('click', function () {
      applyWaFormat(fb.getAttribute('data-wa-wrap') || '', fb.getAttribute('data-wa-prefix') || '');
    });
  });

  elSendForm.addEventListener('submit', function (e) {
    e.preventDefault();
    sendCurrentMessage();
  });
  elMsgInput.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && !e.altKey) {
      var k = String(e.key || '').toLowerCase();
      if (k === 'b') {
        e.preventDefault();
        applyWaFormat('*', '');
        return;
      }
      if (k === 'i') {
        e.preventDefault();
        applyWaFormat('_', '');
        return;
      }
    }
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      sendCurrentMessage();
    }
  });
  elMsgInput.addEventListener('paste', function (e) {
    var items = (e.clipboardData && e.clipboardData.items) ? e.clipboardData.items : [];
    for (var i = 0; i < items.length; i++) {
      if (items[i].kind === 'file' && items[i].type && items[i].type.startsWith('image/')) {
        var f = items[i].getAsFile();
        if (f && typeof DataTransfer !== 'undefined') {
          var dt = new DataTransfer();
          dt.items.add(f);
          elFileInput.files = dt.files;
          elFileName.textContent = f.name || 'screenshot.png';
          elFileChip.classList.remove('d-none');
          e.preventDefault();
          break;
        }
      }
    }
  });

  // Quick Reply popover (/shortcut)
  function showQuickPop(filterStr) {
    var q = String(filterStr || '').toLowerCase();
    var matched = state.quickReplies.filter(function (qr) {
      return !q || qr.shortcut.toLowerCase().includes(q) || qr.title.toLowerCase().includes(q);
    });
    if (!matched.length) {
      elQuickPop.classList.add('d-none');
      return;
    }
    var h = '';
    matched.forEach(function (qr) {
      h += '<button type="button" class="btn btn-sm w-100 text-start border-bottom rounded-0 py-2 px-3 wa-qr-pick" data-body="' + esc(qr.body) + '">'
        + '<code>/' + esc(qr.shortcut) + '</code> <strong class="ms-1">' + esc(qr.title) + '</strong>'
        + '<div class="text-muted small text-truncate">' + esc(qr.body) + '</div></button>';
    });
    elQuickPop.innerHTML = h;
    elQuickPop.classList.remove('d-none');
    elQuickPop.querySelectorAll('.wa-qr-pick').forEach(function (b) {
      b.addEventListener('click', function () {
        elMsgInput.value = b.getAttribute('data-body') || '';
        elQuickPop.classList.add('d-none');
        elMsgInput.focus();
      });
    });
  }
  elMsgInput.addEventListener('input', function () {
    elMsgInput.style.height = 'auto';
    elMsgInput.style.height = Math.min(elMsgInput.scrollHeight, 110) + 'px';
    var val = elMsgInput.value;
    if (val.startsWith('/')) {
      showQuickPop(val.slice(1).split(/\s/)[0]);
    } else {
      elQuickPop.classList.add('d-none');
    }
  });
  document.getElementById('waQuickBtn').addEventListener('click', function () {
    if (elQuickPop.classList.contains('d-none')) showQuickPop('');
    else elQuickPop.classList.add('d-none');
  });

  // Note mode, File attach, Quote clear
  document.getElementById('waNoteToggleBtn').addEventListener('click', function () {
    state.isNoteMode = !state.isNoteMode;
    elCompWrap.classList.toggle('wa-composer-note', state.isNoteMode);
    elMsgInput.placeholder = state.isNoteMode
      ? 'Tulis CATATAN INTERNAL (hanya terlihat oleh CS/Owner, tidak dikirim ke WA)...'
      : 'Ketik pesan atau /shortcut... (Enter kirim, Shift+Enter baris baru)';
  });
  document.getElementById('waAttachBtn').addEventListener('click', function () { elFileInput.click(); });
  elFileInput.addEventListener('change', function () {
    var f = elFileInput.files && elFileInput.files[0];
    if (f) {
      elFileName.textContent = f.name;
      elFileChip.classList.remove('d-none');
    } else {
      elFileChip.classList.add('d-none');
    }
  });
  document.getElementById('waFileClear').addEventListener('click', function () {
    elFileInput.value = '';
    elFileChip.classList.add('d-none');
  });
  document.getElementById('waQuoteClear').addEventListener('click', function () {
    state.quotedWamid = '';
    elQuoteBar.classList.add('d-none');
  });

  // Assign / Resolve / Search / Filters / Mobile UI
  elAssignSel.addEventListener('change', function () {
    if (!state.convId) return;
    postAction({ action: 'assign', conv_id: state.convId, user_id: Number(elAssignSel.value) }).then(function (r) {
      if (r && !r.ok) alert(r.error || 'Gagal mengubah penugasan CS.');
      pollNow(false, false, false);
    });
  });
  elResolveBtn.addEventListener('click', function () {
    if (!state.convId || !state.activeConv) return;
    var act = state.activeConv.status === 'resolved' ? 'reopen' : 'resolve';
    postAction({ action: act, conv_id: state.convId }).then(function (r) {
      if (r && !r.ok) alert(r.error || 'Gagal memperbarui status percakapan.');
      pollNow(false, false, false);
    });
  });
  document.getElementById('waFilterSelect').addEventListener('change', function (e) {
    state.filter = e.target.value;
    pollNow(false, false, false);
  });
  if (elTagFilter) {
    elTagFilter.addEventListener('change', function (e) {
      state.tag = e.target.value;
      pollNow(false, false, false);
    });
  }
  if (elSoundBtn) {
    elSoundBtn.addEventListener('click', function () {
      state.soundEnabled = !state.soundEnabled;
      localStorage.setItem('vst_wa_sound', state.soundEnabled ? '1' : '0');
      updateNotifButtonsUI();
      if (state.soundEnabled) playNotifBeep();
    });
  }
  if (elNotifBtn) {
    elNotifBtn.addEventListener('click', function () {
      if (!('Notification' in window)) {
        alert('Notifikasi pop-up desktop membutuhkan browser modern pada koneksi HTTPS.');
        return;
      }
      var perm = Notification.permission;
      if (perm === 'denied') {
        alert(
          'Izin Notifikasi browser saat ini DIBLOKIR.\n\n'
          + 'Cara membukanya:\n'
          + '1. Klik ikon gembok / pengaturan situs di sebelah kiri alamat URL.\n'
          + '2. Ubah opsi Notifications / Notifikasi menjadi Allow / Izinkan.\n'
          + '3. Refresh halaman ini, lalu klik tombol Notif lagi.'
        );
        return;
      }
      if (perm === 'granted') {
        state.desktopNotifEnabled = !state.desktopNotifEnabled;
        localStorage.setItem('vst_wa_desktop_notif', state.desktopNotifEnabled ? '1' : '0');
        updateNotifButtonsUI();
        if (state.desktopNotifEnabled) {
          try {
            var nt = new Notification('Inbox WhatsApp VSudoTrans', { body: 'Notifikasi pop-up chat masuk aktif.' });
            nt.onclick = function () { window.focus(); nt.close(); };
          } catch (e) {}
        }
        return;
      }
      Notification.requestPermission().then(function (res) {
        if (res === 'granted') {
          state.desktopNotifEnabled = true;
          localStorage.setItem('vst_wa_desktop_notif', '1');
          updateNotifButtonsUI();
          try {
            var nt = new Notification('Inbox WhatsApp VSudoTrans', { body: 'Notifikasi pop-up chat masuk aktif.' });
            nt.onclick = function () { window.focus(); nt.close(); };
          } catch (e) {}
        } else {
          updateNotifButtonsUI();
          if (res === 'denied') {
            alert('Notifikasi diblokir. Anda tetap bisa menyalakannya lewat ikon pengaturan situs di kiri URL browser.');
          }
        }
      });
    });
  }
  var searchTimer = null;
  document.getElementById('waSearchInput').addEventListener('input', function (e) {
    state.q = e.target.value.trim();
    clearTimeout(searchTimer);
    searchTimer = setTimeout(function () { pollNow(false, false, false); }, 250);
  });
  document.getElementById('waBackMobile').addEventListener('click', function () {
    elGrid.classList.remove('mobile-chat-open');
    document.body.classList.remove('wa-mobile-chat-open');
  });
  document.getElementById('waToggleCrmBtn').addEventListener('click', function () {
    elCrmPanel.classList.add('show-mobile');
  });
  document.getElementById('waCloseCrmMobile').addEventListener('click', function () {
    elCrmPanel.classList.remove('show-mobile');
  });

  // Adaptive Smart Polling + Fase 2 WebSocket upgrade
  function schedulePoll() {
    clearTimeout(state.pollTimer);
    var ms = state.wsConnected ? 15000 : (document.hidden ? 10000 : 2500);
    state.pollTimer = setTimeout(function () {
      pollNow(false, false, state.convId > 0 && !document.hidden).finally(schedulePoll);
    }, ms);
  }
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) {
      pollNow(false, false, state.convId > 0);
    }
    schedulePoll();
  });

  function connectWebSocket() {
    fetch(WS_TOK_URL)
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok || !d.enabled || !d.ws_url || !d.token) return;
        var sep = d.ws_url.indexOf('?') === -1 ? '?' : '&';
        var ws = new WebSocket(d.ws_url + sep + 'token=' + encodeURIComponent(d.token));
        ws.addEventListener('open', function () {
          state.ws = ws;
          state.wsConnected = true;
          elRtBadge.textContent = 'WebSocket Live';
          elRtBadge.className = 'badge bg-success-subtle text-success border border-success-subtle small';
        });
        ws.addEventListener('message', function (ev) {
          try {
            var dWs = JSON.parse(String(ev.data || '{}'));
            if (dWs && dWs.event === 'ws_ready') return;
          } catch (e) {}
          clearTimeout(state.wsPollTimer);
          state.wsPollTimer = setTimeout(function () {
            pollNow(false, false, state.convId > 0 && !document.hidden);
          }, 350);
        });
        ws.addEventListener('close', function (ev) {
          state.wsConnected = false;
          elRtBadge.textContent = 'Polling 2.5d';
          elRtBadge.className = 'badge bg-body-secondary text-body-secondary border small';
          if (ev && (ev.code === 4001 || ev.code === 4003)) return;
          setTimeout(connectWebSocket, 10000);
        });
      })
      .catch(function () {});
  }

  pollNow(true, false, false).then(function () {
    schedulePoll();
    connectWebSocket();
  });
})();
</script>
