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
$canTourForm   = can('tour.manage');

$active = 'wa_inbox';
$title  = 'Inbox WhatsApp Omnichannel';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.content-main-row > main.wa-omni-wrap { padding: .6rem .85rem !important; }
.wa-omni-wrap { display: flex; flex-direction: column; height: calc(100vh - var(--topbar-height, 60px)); height: calc(100dvh - var(--topbar-height, 60px)); min-height: 500px; }
.wa-omni-grid { flex: 1 1 auto; display: flex; min-height: 0; border: 1px solid var(--border-color, var(--bs-border-color)); border-radius: 12px; overflow: hidden; background: var(--surface, var(--bs-body-bg)); box-shadow: 0 1px 4px rgba(0,0,0,.04); }
.wa-col-list { width: 316px; min-width: 276px; min-height: 0; border-right: 1px solid var(--border-color, var(--bs-border-color)); display: flex; flex-direction: column; background: var(--surface, var(--bs-body-bg)); }
.wa-col-chat { flex: 1 1 auto; display: flex; flex-direction: column; min-width: 0; min-height: 0; overflow: hidden; background: #f2f0ec; background-image: radial-gradient(rgba(0,0,0,.04) 1px, transparent 1px); background-size: 18px 18px; position: relative; }
html[data-bs-theme="dark"] .wa-col-chat { background: #0b141a; background-image: radial-gradient(rgba(255,255,255,.035) 1px, transparent 1px); }
.wa-col-crm  { width: 300px; min-width: 268px; min-height: 0; border-left: 1px solid var(--border-color, var(--bs-border-color)); display: flex; flex-direction: column; background: var(--surface, var(--bs-body-bg)); overflow-y: auto; }
.wa-omni-grid.crm-collapsed .wa-col-crm { display: none; }
.wa-ghost-btn { border: 0; background: transparent; border-radius: 8px; padding: .28rem .52rem; font-size: .8rem; color: var(--muted-color, #64748b); display: inline-flex; align-items: center; gap: .32rem; text-decoration: none; transition: background .15s, color .15s; cursor: pointer; }
.wa-ghost-btn:hover { background: var(--bs-tertiary-bg); color: var(--text-color, var(--bs-body-color)); }
html[data-bs-theme="dark"] .wa-ghost-btn { color: #cbd5e1; }
html[data-bs-theme="dark"] .wa-ghost-btn:hover { background: rgba(255,255,255,.08); color: #f8fafc; }
.wa-ghost-btn.is-active { background: rgba(13,110,253,.13); color: var(--bs-primary); }
.wa-list-head { padding: .55rem .6rem; border-bottom: 1px solid var(--border-color, var(--bs-border-color)); display: flex; flex-direction: column; gap: .45rem; flex: 0 0 auto; }
.wa-device-picker { position: relative; width: 100%; }
.wa-device-trigger { width: 100%; display: flex; align-items: center; gap: .52rem; padding: .42rem .58rem; border-radius: 10px; border: 1px solid var(--border-color, var(--bs-border-color)); background: var(--surface, var(--bs-body-bg)); color: var(--text-color, var(--bs-body-color)); text-align: left; transition: border-color .15s, background .15s, box-shadow .15s; cursor: pointer; }
.wa-device-trigger:hover:not(.is-static) { background: var(--bs-tertiary-bg); border-color: rgba(13,110,253,.35); }
.wa-device-picker.is-open .wa-device-trigger { border-color: var(--bs-primary); box-shadow: 0 0 0 3px rgba(13,110,253,.12); }
.wa-device-trigger.is-filtered { border-color: rgba(13,110,253,.45); background: rgba(13,110,253,.06); }
html[data-bs-theme="dark"] .wa-device-trigger.is-filtered { background: rgba(13,110,253,.14); border-color: rgba(110,168,254,.45); }
.wa-device-trigger.is-static { cursor: default; }
.wa-dev-ico { width: 30px; height: 30px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; position: relative; font-size: .88rem; }
.wa-dev-ico.type-all { background: rgba(25,135,84,.13); color: #198754; }
.wa-dev-ico.type-hq { background: rgba(13,110,253,.12); color: #0d6efd; }
.wa-dev-ico.type-branch { background: rgba(25,135,84,.13); color: #198754; }
.wa-dev-ico.type-bot { background: rgba(13,202,240,.16); color: #0891b2; }
html[data-bs-theme="dark"] .wa-dev-ico.type-all,
html[data-bs-theme="dark"] .wa-dev-ico.type-branch { color: #6ee7b7; }
html[data-bs-theme="dark"] .wa-dev-ico.type-hq { color: #6ea8fe; }
html[data-bs-theme="dark"] .wa-dev-ico.type-bot { color: #67e8f9; }
.wa-dev-ico.is-offline { opacity: .72; }
.wa-dev-dot { position: absolute; right: -2px; bottom: -2px; width: 9px; height: 9px; border-radius: 50%; border: 1.5px solid var(--surface, var(--bs-body-bg)); }
html[data-bs-theme="dark"] .wa-dev-dot { border-color: #161e29; }
.wa-dev-info { min-width: 0; flex: 1 1 auto; line-height: 1.25; }
.wa-dev-title { font-size: .8rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: .32rem; }
.wa-dev-title-txt { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wa-dev-sub { font-size: .68rem; color: var(--bs-secondary-color); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 1px; display: block; }
.wa-dev-tag { font-size: .59rem; font-weight: 700; padding: .08rem .32rem; border-radius: 999px; background: rgba(13,202,240,.16); color: #0891b2; flex-shrink: 0; letter-spacing: .01em; }
html[data-bs-theme="dark"] .wa-dev-tag { color: #67e8f9; }
.wa-dev-right { display: inline-flex; align-items: center; gap: .28rem; flex-shrink: 0; }
.wa-dev-badge { font-size: .64rem; line-height: 1; padding: .2rem .38rem; border-radius: 999px; font-weight: 600; }
.wa-dev-other-dot { width: 6px; height: 6px; border-radius: 50%; background: #198754; flex-shrink: 0; }
.wa-dev-clear { border: 0; background: rgba(13,110,253,.14); color: var(--bs-primary); border-radius: 50%; width: 20px; height: 20px; display: inline-flex; align-items: center; justify-content: center; padding: 0; font-size: .78rem; line-height: 1; cursor: pointer; transition: background .12s; }
.wa-dev-clear:hover { background: rgba(13,110,253,.25); }
html[data-bs-theme="dark"] .wa-dev-clear { background: rgba(110,168,254,.2); color: #9ec5fe; }
.wa-dev-caret { font-size: .74rem; color: var(--bs-secondary-color); transition: transform .16s ease; margin-left: 1px; }
.wa-device-picker.is-open .wa-dev-caret { transform: rotate(180deg); }
.wa-device-menu { position: absolute; top: calc(100% + 5px); left: 0; right: 0; z-index: 45; background: var(--surface, var(--bs-body-bg)); border: 1px solid var(--border-color, var(--bs-border-color)); border-radius: 12px; box-shadow: 0 10px 28px rgba(15,23,42,.15); overflow: hidden; display: none; }
.wa-device-picker.is-open .wa-device-menu { display: block; }
html[data-bs-theme="dark"] .wa-device-menu { background: #161e29; border-color: #2b3847; box-shadow: 0 12px 30px rgba(0,0,0,.45); }
.wa-dev-menu-hdr { padding: .45rem .68rem; border-bottom: 1px solid var(--border-color, var(--bs-border-color)); display: flex; align-items: center; justify-content: space-between; font-size: .67rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--bs-secondary-color); background: var(--surface-muted, var(--bs-tertiary-bg)); }
.wa-dev-menu-list { max-height: 290px; overflow-y: auto; padding: .3rem; }
.wa-dev-opt { width: 100%; border: 0; background: transparent; color: inherit; border-radius: 8px; padding: .45rem .52rem; display: flex; align-items: center; gap: .52rem; text-align: left; cursor: pointer; transition: background .12s; }
.wa-dev-opt:hover { background: var(--bs-tertiary-bg); }
.wa-dev-opt.active { background: rgba(13,110,253,.1); }
html[data-bs-theme="dark"] .wa-dev-opt:hover { background: rgba(255,255,255,.06); }
html[data-bs-theme="dark"] .wa-dev-opt.active { background: rgba(13,110,253,.18); }
.wa-dev-check { font-size: .92rem; color: var(--bs-primary); margin-left: 2px; }
.wa-dev-divider { height: 1px; background: var(--border-color, var(--bs-border-color)); margin: .28rem .35rem; }
.wa-dev-menu-ftr { display: flex; align-items: center; justify-content: center; gap: .35rem; padding: .44rem .65rem; border-top: 1px solid var(--border-color, var(--bs-border-color)); font-size: .74rem; font-weight: 500; text-decoration: none; color: var(--bs-primary); background: var(--surface-muted, var(--bs-tertiary-bg)); transition: background .12s; }
.wa-dev-menu-ftr:hover { background: var(--bs-tertiary-bg); }
.wa-search-box { display: flex; align-items: center; gap: .42rem; background: var(--surface-muted, var(--bs-tertiary-bg)); border: 1px solid var(--border-color, var(--bs-border-color)); border-radius: 10px; padding: .32rem .68rem; transition: border-color .15s, box-shadow .15s; }
.wa-search-box:focus-within { border-color: var(--bs-primary); box-shadow: 0 0 0 2px rgba(13,110,253,.1); background: var(--surface, var(--bs-body-bg)); }
.wa-search-box input { border: 0; background: transparent; outline: none; box-shadow: none; font-size: .82rem; width: 100%; color: var(--text-color, var(--bs-body-color)); padding: 0; }
.wa-list-scroll { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: .35rem 0; }
.wa-chat-scroll { flex: 1 1 auto; min-height: 0; overflow-y: auto; overflow-x: hidden; padding: .85rem 1.15rem; display: flex; flex-direction: column; gap: .4rem; }
.wa-conv-item { cursor: pointer; margin: 2px 6px; border-radius: 10px; padding: .52rem .65rem; display: flex; align-items: center; gap: .62rem; transition: background .12s; }
.wa-conv-item:hover { background: var(--bs-tertiary-bg); }
.wa-conv-item.active { background: rgba(13, 110, 253, .11); }
.wa-conv-avatar { width: 38px; height: 38px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: .78rem; flex-shrink: 0; letter-spacing: .02em; }
.wa-chat-hdr { flex: 0 0 auto; padding: .48rem .85rem; min-height: 56px; background: var(--surface, var(--bs-body-bg)); border-bottom: 1px solid var(--border-color, var(--bs-border-color)); display: flex; align-items: center; justify-content: space-between; gap: .5rem; }
@media (max-width: 767.98px) { .wa-chat-hdr { flex-wrap: wrap; padding: .42rem .6rem; } }
.wa-tag-wrap { position: relative; display: inline-flex; flex-wrap: wrap; align-items: center; gap: .25rem; }
.wa-tag-pill { display: inline-flex; align-items: center; gap: .2rem; font-size: .66rem; padding: .08rem .42rem; border-radius: 999px; background: rgba(255,193,7,.18); color: #856404; border: 1px solid rgba(255,193,7,.4); }
[data-bs-theme="dark"] .wa-tag-pill { color: #ffda6a; }
.wa-tag-pop { position: absolute; top: calc(100% + 4px); left: 0; min-width: 175px; background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,.14); padding: .35rem; z-index: 40; }
.wa-date-divider { align-self: center; margin: .45rem 0; font-size: .69rem; font-weight: 600; color: var(--bs-secondary-color); background: rgba(255,255,255,.82); backdrop-filter: blur(4px); border-radius: 999px; padding: .16rem .68rem; box-shadow: 0 1px 2px rgba(0,0,0,.06); }
[data-bs-theme="dark"] .wa-date-divider { background: rgba(32,44,51,.88); }
.wa-bubble-row { display: flex; flex-direction: column; max-width: 76%; min-width: 0; }
@media (max-width: 767.98px) { .wa-bubble-row { max-width: 88%; } }
.wa-bubble-row.in  { align-self: flex-start; }
.wa-bubble-row.out { align-self: flex-end; align-items: flex-end; }
.wa-bubble-row.note { align-self: center; max-width: 86%; }
.wa-bubble { padding: .48rem .75rem; border-radius: 12px; font-size: .86rem; line-height: 1.44; max-width: 100%; min-width: 0; word-break: break-word; overflow-wrap: anywhere; box-shadow: 0 1px 1.5px rgba(0,0,0,.07); position: relative; }
.wa-bubble.in   { background: #ffffff; color: #111b21; border-top-left-radius: 3px; }
[data-bs-theme="dark"] .wa-bubble.in { background: #202c33; color: #e9edef; }
.wa-bubble.out  { background: #d9fdd3; color: #111b21; border-top-right-radius: 3px; }
[data-bs-theme="dark"] .wa-bubble.out  { background: #005c4b; color: #e9edef; }
.wa-bubble.note { background: #fff3cd; color: #664d03; border: 1px dashed #ffc107; }
[data-bs-theme="dark"] .wa-bubble.note { background: #332701; color: #ffda6a; border-color: #997404; }
.wa-btn-quote, .wa-btn-copy, .wa-btn-react, .wa-btn-forward { opacity: .45; color: inherit; transition: opacity .15s, color .15s; }
.wa-bubble-row:hover .wa-btn-quote, .wa-btn-quote:focus,
.wa-bubble-row:hover .wa-btn-copy, .wa-btn-copy:focus, .wa-btn-copy.is-copied,
.wa-bubble-row:hover .wa-btn-react, .wa-btn-react:focus,
.wa-bubble-row:hover .wa-btn-forward, .wa-btn-forward:focus { opacity: 1; }
.wa-btn-copy.is-copied { color: var(--bs-success) !important; }
[data-bs-theme="dark"] .wa-btn-copy.is-copied { color: #75b798 !important; }
@media (hover: none) { .wa-btn-quote, .wa-btn-copy, .wa-btn-react, .wa-btn-forward { opacity: .82; } }
.wa-react-bar { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
.wa-react-pill { border: 1px solid var(--bs-border-color); background: var(--surface, #ffffff); color: var(--bs-body-color); border-radius: 999px; font-size: .72rem; line-height: 1.25; padding: 2px 7px; cursor: pointer; display: inline-flex; align-items: center; gap: 3px; box-shadow: 0 1px 2px rgba(0,0,0,.06); transition: transform .1s, border-color .15s; }
.wa-react-pill:hover { transform: scale(1.06); }
.wa-react-pill.mine { border-color: #198754; background: rgba(25,135,84,.12); font-weight: 700; }
[data-bs-theme="dark"] .wa-react-pill { background: #202c33; border-color: #2a3942; }
[data-bs-theme="dark"] .wa-react-pill.mine { border-color: #4ade80; background: rgba(74,222,128,.16); }
.wa-react-pop { position: fixed; z-index: 1060; display: inline-flex; align-items: center; gap: 3px; padding: 4px 7px; border-radius: 999px; background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); box-shadow: 0 6px 24px rgba(0,0,0,.18); }
.wa-react-emoji-btn { border: 0; background: transparent; font-size: 1.12rem; line-height: 1; padding: 4px 6px; border-radius: 999px; cursor: pointer; transition: transform .1s, background .1s; }
.wa-react-emoji-btn:hover { transform: scale(1.2); background: var(--bs-tertiary-bg); }
.wa-chat-search-bar { flex: 0 0 auto; background: var(--surface, #ffffff); border-bottom: 1px solid var(--border-color, #e2e8f0); padding: .42rem .7rem; position: relative; z-index: 18; }
html[data-bs-theme="dark"] .wa-chat-search-bar { background: #1e2a31; }
.wa-search-results { max-height: 210px; overflow-y: auto; border: 1px solid var(--bs-border-color); border-radius: 8px; background: var(--bs-body-bg); margin-top: .38rem; }
.wa-ai-summary-card { background: rgba(13,110,253,.05); border: 1px solid rgba(13,110,253,.22); border-radius: 10px; padding: .6rem .7rem; margin-bottom: .75rem; }
[data-bs-theme="dark"] .wa-ai-summary-card { background: rgba(110,168,254,.08); border-color: rgba(110,168,254,.28); }
.wa-ai-summary-txt { font-size: .78rem; line-height: 1.45; white-space: pre-wrap; }
.wa-ai-tabs { display: inline-flex; border: 1px solid var(--bs-border-color); border-radius: 6px; overflow: hidden; background: var(--bs-body-bg); }
.wa-ai-tab-btn { border: 0; background: transparent; color: var(--bs-secondary-color); font-size: .7rem; font-weight: 600; padding: 2px 8px; cursor: pointer; }
.wa-ai-tab-btn.active { background: var(--bs-primary); color: #fff; }
.wa-ai-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px; margin-top: .5rem; }
.wa-ai-form-full { grid-column: 1 / -1; min-width: 0; }
.wa-ai-form-cell { min-width: 0; }
.wa-ai-form-lbl { display: block; font-size: .67rem; font-weight: 600; color: var(--bs-secondary-color); margin-bottom: 1px; }
.wa-ai-form-ctrl { width: 100%; min-width: 0; font-size: .75rem !important; padding: .2rem .4rem !important; line-height: 1.3 !important; }
.wa-ai-form-pills { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; margin-top: .45rem; }
.wa-ai-form-pill { border: 1px solid rgba(13,110,253,.3); background: var(--bs-body-bg); color: var(--bs-primary); border-radius: 999px; font-size: .68rem; font-weight: 600; padding: 2px 8px; cursor: pointer; line-height: 1.3; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wa-ai-form-pill:hover { background: rgba(13,110,253,.09); }
.wa-ai-form-pill.active { background: var(--bs-primary); border-color: var(--bs-primary); color: #fff; }
[data-bs-theme="dark"] .wa-ai-form-pill { background: #1c272e; border-color: rgba(110,168,254,.35); color: #8bb9fe; }
[data-bs-theme="dark"] .wa-ai-form-pill.active { background: var(--bs-primary); border-color: var(--bs-primary); color: #fff; }
.wa-imp-section { background: rgba(15, 23, 42, .025); border: 1px solid var(--bs-border-color); border-radius: 10px; padding: .6rem .75rem; margin-bottom: .65rem; }
[data-bs-theme="dark"] .wa-imp-section { background: rgba(255, 255, 255, .03); }
.wa-imp-sec-title { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--bs-secondary-color); margin-bottom: .45rem; display: flex; align-items: center; gap: 5px; }
.wa-imp-geo-bar { display: flex; align-items: flex-start; justify-content: space-between; gap: 6px; margin-top: 5px; }
.wa-imp-geo-pill { display: inline-flex; align-items: center; gap: 4px; font-size: .71rem; font-weight: 600; padding: 3px 8px; border-radius: 6px; max-width: 100%; line-height: 1.3; word-break: break-word; }
.wa-imp-geo-edit-btn { font-size: .72rem; font-weight: 600; white-space: nowrap; flex-shrink: 0; padding-top: 2px !important; }
.wa-imp-geo-picker { margin-top: 6px; border: 1px solid var(--bs-border-color); border-radius: 8px; padding: .45rem .5rem; background: var(--bs-body-bg); }
.wa-imp-geo-results { max-height: 155px; overflow-y: auto; margin-top: 4px; display: flex; flex-direction: column; gap: 2px; }
.wa-imp-geo-item { border: 0; background: transparent; text-align: left; padding: .3rem .45rem; border-radius: 6px; width: 100%; font-size: .74rem; line-height: 1.3; cursor: pointer; color: var(--bs-body-color); }
.wa-imp-geo-item:hover, .wa-imp-geo-item:focus-visible { background: rgba(13,110,253,.1); outline: none; }
[data-bs-theme="dark"] .wa-imp-geo-item:hover { background: rgba(110,168,254,.16); }
.wa-imp-raw-details { border: 1px dashed var(--bs-border-color); border-radius: 8px; padding: .35rem .6rem; background: var(--bs-tertiary-bg); }
.wa-imp-raw-details > summary { cursor: pointer; font-size: .75rem; font-weight: 600; color: var(--bs-secondary-color); user-select: none; }
.wa-imp-raw-pre { white-space: pre-wrap; word-break: break-word; font-family: inherit; font-size: .74rem; line-height: 1.4; max-height: 150px; overflow-y: auto; margin-top: .4rem; color: var(--bs-body-color); }
.wa-imp-success-box { border: 1px solid rgba(25, 135, 84, .32); background: rgba(25, 135, 84, .08); border-radius: 12px; padding: 1.15rem 1rem; text-align: center; }
[data-bs-theme="dark"] .wa-imp-success-box { background: rgba(25, 135, 84, .14); border-color: rgba(117, 183, 152, .35); }
.wa-quote-box { display: flex; align-items: flex-start; gap: .32rem; border-left: 3px solid var(--bs-primary); padding: .3rem .55rem; margin-bottom: .35rem; font-size: .75rem; line-height: 1.35; max-width: 100%; min-width: 0; overflow: hidden; background: rgba(0,0,0,.06); border-radius: 5px; }
.wa-quote-box-txt { flex: 1 1 auto; min-width: 0; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; white-space: normal; word-break: break-word; overflow-wrap: anywhere; }
.wa-quote-box.wa-quote-jump { cursor: pointer; transition: background-color .15s, transform .1s; user-select: none; }
.wa-quote-box.wa-quote-jump:hover, .wa-quote-box.wa-quote-jump:focus-visible { background: rgba(0,0,0,.11); outline: none; }
.wa-quote-box.wa-quote-jump:active { transform: scale(.99); }
[data-bs-theme="dark"] .wa-quote-box { background: rgba(255,255,255,.08); }
[data-bs-theme="dark"] .wa-quote-box.wa-quote-jump:hover, [data-bs-theme="dark"] .wa-quote-box.wa-quote-jump:focus-visible { background: rgba(255,255,255,.15); }
@keyframes waJumpFlash {
  0%   { box-shadow: 0 0 0 3px rgba(13,110,253,.7), 0 4px 16px rgba(13,110,253,.28); }
  70%  { box-shadow: 0 0 0 3px rgba(13,110,253,.45), 0 2px 10px rgba(13,110,253,.15); }
  100% { box-shadow: 0 1px 1.5px rgba(0,0,0,.07); }
}
.wa-bubble.wa-jump-highlight { animation: waJumpFlash 1.6s ease-out; outline: 2px solid var(--bs-primary); outline-offset: 2px; }
.wa-jump-toast { position: absolute; left: 50%; bottom: 78px; transform: translateX(-50%); background: rgba(17,27,33,.88); color: #fff; font-size: .78rem; padding: .35rem .85rem; border-radius: 999px; box-shadow: 0 4px 16px rgba(0,0,0,.22); z-index: 25; pointer-events: none; max-width: 90%; text-align: center; }
[data-bs-theme="dark"] .wa-jump-toast { background: rgba(32,44,51,.95); border: 1px solid rgba(255,255,255,.12); }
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
.wa-phone-link { color: #157347 !important; font-weight: 500; text-decoration: underline dotted !important; text-underline-offset: 2px; cursor: pointer; white-space: nowrap; word-break: normal !important; }
.wa-phone-link:hover { text-decoration: underline solid !important; }
[data-bs-theme="dark"] .wa-phone-link { color: #75e8a8 !important; }
.wa-drop-overlay { position: absolute; inset: 0; z-index: 60; background: rgba(13, 110, 253, .12); backdrop-filter: blur(2px); border: 2px dashed var(--bs-primary); border-radius: 10px; display: flex; align-items: center; justify-content: center; text-align: center; padding: 1rem; pointer-events: none; }
.wa-drop-overlay-box { background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); border-radius: 14px; padding: 1.25rem 1.75rem; box-shadow: 0 12px 32px rgba(0,0,0,.15); }
.wa-file-preview-thumb { width: 42px; height: 42px; border-radius: 8px; object-fit: cover; flex-shrink: 0; border: 1px solid var(--bs-border-color); }
.wa-conv-item.is-pinned { border-left: 3px solid #f59e0b; background: rgba(245, 158, 11, .05); }
.wa-conv-item.is-pinned.active { background: rgba(13, 110, 253, .12); }
.wa-loc-card { width: 286px; max-width: 100%; border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); border-radius: 10px; overflow: hidden; margin-top: .32rem; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
[data-bs-theme="dark"] .wa-loc-card { background: rgba(255,255,255,.06); }
.wa-loc-map-wrap { position: relative; display: block; width: 100%; height: 128px; background: linear-gradient(135deg, #e2e8f0 0%, #f1f5f9 100%); overflow: hidden; text-decoration: none; border-bottom: 1px solid var(--bs-border-color-translucent); }
[data-bs-theme="dark"] .wa-loc-map-wrap { background: linear-gradient(135deg, #1f2933 0%, #2a3942 100%); }
.wa-loc-map-img { width: 100%; height: 128px; object-fit: cover; display: block; transition: transform .2s ease; }
.wa-loc-map-wrap:hover .wa-loc-map-img { transform: scale(1.03); }
.wa-loc-map-placeholder { width: 100%; height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; color: var(--bs-secondary-color); font-size: .73rem; }
.wa-loc-map-badge { position: absolute; top: 6px; right: 6px; background: rgba(15, 23, 42, .72); color: #fff; font-size: .64rem; font-weight: 600; padding: 2px 7px; border-radius: 999px; backdrop-filter: blur(2px); }
.wa-loc-body { padding: .48rem .6rem; }
.wa-loc-title { font-weight: 600; font-size: .8rem; line-height: 1.25; color: var(--bs-body-color); word-break: break-word; }
.wa-loc-addr { font-size: .71rem; line-height: 1.32; color: var(--bs-secondary-color); margin-top: 2px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; word-break: break-word; }
.wa-img-zoom { cursor: zoom-in; }
.wa-composer-shell { flex: 0 0 auto; padding: .45rem .75rem .55rem; background: transparent; position: relative; min-width: 0; max-width: 100%; }
.wa-composer-box { background: var(--surface, #ffffff); border: 1px solid var(--border-color, #e2e8f0); border-radius: 16px; padding: .32rem .48rem; box-shadow: 0 1px 4px rgba(0,0,0,.06); transition: border-color .15s, background .15s; min-width: 0; max-width: 100%; overflow: hidden; }
html[data-bs-theme="dark"] .wa-composer-box { background: #1f2c33 !important; border-color: #2a3942 !important; }
.wa-composer-box.is-note { border-color: #ffc107 !important; background: rgba(255, 193, 7, .12) !important; }
.wa-composer-input { border: 0 !important; background: transparent !important; box-shadow: none !important; resize: none; max-height: 110px; font-size: .87rem; padding: .34rem .25rem; color: var(--text-color, var(--bs-body-color)) !important; }
.wa-composer-input::placeholder { color: var(--muted-color, #94a3b8); opacity: .85; }
.wa-send-circle { width: 34px; height: 34px; border-radius: 50%; border: 0; background: #198754; color: #fff; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; transition: background .15s, transform .1s; cursor: pointer; }
.wa-send-circle:hover { background: #157347; }
.wa-send-circle:active { transform: scale(.95); }
.wa-fmt-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem; padding: .2rem .25rem .35rem; border-bottom: 1px solid var(--bs-border-color-translucent); margin-bottom: .25rem; }
.wa-fmt-btn { padding: .1rem .44rem; font-size: .74rem; line-height: 1.25; border-radius: 6px; }
.wa-quick-pop { position: absolute; bottom: 100%; left: .75rem; right: .75rem; max-height: 220px; overflow-y: auto; background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); border-radius: 12px; box-shadow: 0 8px 28px rgba(0,0,0,.15); z-index: 30; }
.wa-mention-pop { z-index: 35; max-height: 250px; }
.wa-mention-item { transition: background-color .12s; }
.wa-mention-item.active, .wa-mention-item:hover { background: rgba(13,110,253,.10) !important; }
[data-bs-theme="dark"] .wa-mention-item.active, [data-bs-theme="dark"] .wa-mention-item:hover { background: rgba(110,168,254,.16) !important; }
.wa-mention-av { width: 28px; height: 28px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: .68rem; font-weight: 700; flex-shrink: 0; }
.wa-mention-chip { display: inline-flex; align-items: center; gap: .25rem; padding: .1rem .45rem; border-radius: 999px; font-size: .72rem; font-weight: 600; background: rgba(13,110,253,.12); color: #0a58ca; border: 1px solid rgba(13,110,253,.28); }
[data-bs-theme="dark"] .wa-mention-chip { background: rgba(110,168,254,.16); color: #9ec5fe; border-color: rgba(110,168,254,.35); }
.wa-mention-pill { display: inline-block; padding: 0 .28rem; border-radius: .35rem; font-weight: 600; background: rgba(13,110,253,.13); color: #0a58ca; }
[data-bs-theme="dark"] .wa-mention-pill { background: rgba(110,168,254,.2); color: #8ec5ff; }
@media (max-width: 1199.98px) {
  .wa-col-crm { position: fixed; right: 0; top: var(--topbar-height, 60px); bottom: 0; z-index: 1035; display: none; box-shadow: -4px 0 20px rgba(0,0,0,.18); }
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
    <!-- Compact Top Bar -->
    <div class="d-flex align-items-center justify-content-between gap-2 mb-2 px-1">
        <div class="d-flex align-items-center gap-2 min-w-0">
            <i class="bi bi-whatsapp text-success fs-5"></i>
            <h6 class="fw-bold mb-0 text-truncate">Inbox WhatsApp</h6>
            <span class="badge rounded-pill bg-body-secondary text-body-secondary border small" id="waRtModeBadge" style="font-size:.7rem">Polling</span>
        </div>
        <div class="d-flex align-items-center gap-1 flex-shrink-0">
            <button type="button" class="wa-ghost-btn" id="waSoundBtn" title="Suara Notifikasi Chat Masuk">
                <i class="bi bi-volume-up-fill"></i><span class="d-none d-sm-inline">Suara On</span>
            </button>
            <button type="button" class="wa-ghost-btn" id="waSoundSettingsBtn" title="Atur Nada Notifikasi per Perangkat">
                <i class="bi bi-music-note-beamed"></i><span class="d-none d-md-inline">Nada</span>
            </button>
            <button type="button" class="wa-ghost-btn" id="waDesktopNotifBtn" title="Notifikasi Pop-up Browser">
                <i class="bi bi-bell"></i><span class="d-none d-sm-inline">Notif</span>
            </button>
            <a href="<?= e(APP_URL) ?>/pages/wa/followups.php" class="wa-ghost-btn text-warning-emphasis" title="Antrean Follow-Up &amp; Win-Back CS"><i class="bi bi-bell"></i><span class="d-none d-sm-inline">Follow-Up</span></a>
            <a href="<?= e(APP_URL) ?>/pages/wa/sla.php" class="wa-ghost-btn" title="Laporan SLA CS"><i class="bi bi-graph-up"></i><span class="d-none d-sm-inline">SLA</span></a>
            <?php if ($canManage): ?>
                <a href="<?= e(APP_URL) ?>/pages/wa/sessions.php" class="wa-ghost-btn text-primary" title="Perangkat &amp; Akses WA"><i class="bi bi-qr-code"></i><span class="d-none d-sm-inline">Perangkat</span></a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$allowedSessions): ?>
        <div class="alert alert-info py-2 px-3 small mb-2">
            <i class="bi bi-info-circle me-1"></i>
            Belum ada nomor WhatsApp aktif untuk akun Anda.
            <?php if ($canManage): ?>
                Silakan buka <a href="<?= e(APP_URL) ?>/pages/wa/sessions.php" class="fw-semibold">Perangkat &amp; Akses WA</a> untuk menautkan nomor WhatsApp.
            <?php else: ?>
                Hubungi Owner / Admin Pusat untuk mencentang akses nomor WhatsApp Anda.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="wa-omni-grid" id="waOmniGrid">
        <!-- KOLOM 1: DAFTAR PERCAKAPAN -->
        <div class="wa-col-list">
            <div class="wa-list-head">
                <div class="wa-device-picker" id="waDevicePicker">
                    <button type="button" class="wa-device-trigger" id="waDeviceTrigger" aria-haspopup="listbox" aria-expanded="false">
                        <span class="wa-dev-ico type-all"><i class="bi bi-whatsapp"></i></span>
                        <span class="wa-dev-info">
                            <span class="wa-dev-title"><span class="wa-dev-title-txt">Semua Perangkat</span></span>
                            <span class="wa-dev-sub"><?= count($allowedSessions) ?> perangkat terdaftar</span>
                        </span>
                        <span class="wa-dev-right">
                            <i class="bi bi-chevron-down wa-dev-caret"></i>
                        </span>
                    </button>
                    <div class="wa-device-menu" id="waDeviceMenu" role="listbox" aria-label="Pilih Perangkat WhatsApp"></div>
                </div>
                <div class="d-flex gap-1 align-items-center">
                    <div class="wa-search-box flex-grow-1">
                        <i class="bi bi-search text-muted small"></i>
                        <input type="text" id="waSearchInput" placeholder="Cari nama, nomor, isi chat..." aria-label="Cari percakapan WhatsApp">
                    </div>
                    <?php if ($canReplyGlobal): ?>
                        <button type="button" class="btn btn-sm btn-success rounded-3 px-2 py-1 flex-shrink-0 fw-semibold" id="waNewChatBtn" title="Mulai Chat WhatsApp Baru" style="font-size:.76rem">
                            <i class="bi bi-plus-lg"></i> <span class="d-none d-xl-inline">Chat</span>
                        </button>
                    <?php endif; ?>
                </div>
                <div class="d-flex gap-1 align-items-center">
                    <select class="form-select form-select-sm border bg-body-tertiary" id="waFilterSelect" aria-label="Filter status percakapan" style="font-size:.78rem">
                        <option value="all">Semua Chat</option>
                        <option value="sla_overdue">Belum Dibalas (&gt; 5 mnt)</option>
                        <option value="unread">Belum Dibaca</option>
                        <option value="mine">Milik Saya</option>
                        <option value="unassigned">Belum Di-assign</option>
                        <option value="group">Grup WhatsApp</option>
                        <option value="resolved">Sudah Selesai</option>
                    </select>
                    <select class="form-select form-select-sm border bg-body-tertiary" id="waTagFilterSelect" aria-label="Filter tag percakapan" style="max-width:126px;font-size:.78rem" title="Filter Tag Chat">
                        <option value="">Semua Tag</option>
                    </select>
                </div>
            </div>
            <div class="wa-list-scroll" id="waConvList">
                <div class="text-center text-muted small py-5">Memuat percakapan...</div>
            </div>
        </div>

        <!-- KOLOM 2: RUANG CHAT -->
        <div class="wa-col-chat" id="waColChat">
            <div class="wa-drop-overlay d-none" id="waDropOverlay">
                <div class="wa-drop-overlay-box">
                    <i class="bi bi-cloud-arrow-up fs-1 text-primary d-block mb-1"></i>
                    <div class="fw-semibold">Lepaskan file atau gambar di sini</div>
                    <div class="small text-muted">Maksimal 15 MB (Gambar, PDF, Dokumen, Audio, Video)</div>
                </div>
            </div>
            <!-- Slim 1-Row Header Chat -->
            <div class="wa-chat-hdr d-none" id="waChatHeader">
                <div class="d-flex align-items-center gap-2 min-w-0 flex-grow-1">
                    <button type="button" class="wa-ghost-btn d-md-none px-1" id="waBackMobile" title="Kembali"><i class="bi bi-arrow-left fs-5"></i></button>
                    <div class="wa-conv-avatar" id="waHdrAvatar">WA</div>
                    <div class="min-w-0 flex-grow-1">
                        <div class="d-flex flex-wrap align-items-center gap-1 min-w-0">
                            <span class="fw-semibold text-truncate" style="font-size:.93rem" id="waHdrName">-</span>
                            <span class="badge bg-body-secondary text-body-secondary border-0" style="font-size:.66rem" id="waHdrSess"></span>
                            <div class="wa-tag-wrap" id="waHdrTags"></div>
                        </div>
                        <div class="text-muted text-truncate" style="font-size:.75rem" id="waHdrSub">-</div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                    <button type="button" class="wa-ghost-btn" id="waChatSearchBtn" title="Cari Pesan dalam Chat Ini" aria-label="Cari pesan dalam chat">
                        <i class="bi bi-search"></i>
                    </button>
                    <button type="button" class="wa-ghost-btn" id="waPinBtn" title="Sematkan / Pin Chat ke Atas" aria-label="Pin chat">
                        <i class="bi bi-pin-angle"></i>
                    </button>
                    <button type="button" class="wa-ghost-btn" id="waMarkUnreadBtn" title="Tandai Belum Dibaca" aria-label="Tandai belum dibaca">
                        <i class="bi bi-envelope-exclamation"></i>
                    </button>
                    <button type="button" class="wa-ghost-btn text-primary" id="waAiSummaryHdrBtn" title="Ringkas Percakapan dengan AI (Handover CS)" aria-label="Ringkas chat AI">
                        <i class="bi bi-stars"></i>
                    </button>
                    <select class="form-select form-select-sm border-0 bg-body-tertiary" id="waAssignSelect" aria-label="Assign percakapan ke CS" style="max-width:132px;font-size:.78rem" title="Assign ke CS">
                        <option value="0">— Assign CS —</option>
                    </select>
                    <button type="button" class="btn btn-sm btn-outline-success py-1 px-2" id="waResolveBtn" title="Tandai Selesai" style="font-size:.78rem">
                        <i class="bi bi-check2-circle me-1"></i><span>Selesai</span>
                    </button>
                    <button type="button" class="wa-ghost-btn" id="waToggleCrmBtn" title="Tampilkan / Sembunyikan Panel Info &amp; Booking">
                        <i class="bi bi-layout-sidebar-reverse"></i>
                    </button>
                </div>
            </div>

            <!-- In-Chat Search Bar -->
            <div class="wa-chat-search-bar d-none" id="waChatSearchBar">
                <div class="d-flex align-items-center gap-1">
                    <div class="input-group input-group-sm flex-grow-1">
                        <span class="input-group-text bg-body-tertiary"><i class="bi bi-search"></i></span>
                        <input type="text" class="form-control" id="waChatSearchInput" placeholder="Cari kata kunci di chat ini (min 2 huruf)..." aria-label="Cari pesan di ruang chat">
                        <span class="input-group-text small text-muted d-none" id="waChatSearchCount">0</span>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-1 px-2" id="waChatSearchPrev" title="Hasil sebelumnya"><i class="bi bi-chevron-up"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-1 px-2" id="waChatSearchNext" title="Hasil berikutnya"><i class="bi bi-chevron-down"></i></button>
                    <button type="button" class="btn-close btn-sm ms-1" id="waChatSearchClose" aria-label="Tutup pencarian chat"></button>
                </div>
                <div class="wa-search-results d-none" id="waChatSearchResults"></div>
            </div>

            <!-- Pola B Notice (khusus Bot Hermes) -->
            <div class="alert alert-info py-1 px-3 mb-0 rounded-0 border-0 border-bottom small d-none" id="waHermesNotice">
                <i class="bi bi-robot me-1"></i>
                <strong>Pola B (Mirror Hermes):</strong> Bot Hermes tetap menjawab otomatis di nomor ini; Anda bisa memantau &amp; ikut membalas kapan saja.
            </div>

            <!-- Empty State -->
            <div class="m-auto text-center text-muted p-4" id="waEmptyState">
                <div class="rounded-circle bg-success-subtle text-success d-inline-flex align-items-center justify-content-center mb-3" style="width:60px;height:60px">
                    <i class="bi bi-whatsapp fs-3"></i>
                </div>
                <div class="fw-semibold text-body">Pilih percakapan untuk mulai membalas</div>
                <div class="small mt-1">Pesan dari Pusat, Cabang, &amp; Bot Hermes terpusat di sini.</div>
            </div>

            <div class="wa-jump-toast d-none" id="waJumpToast"></div>

            <!-- Messages Stream -->
            <div class="wa-chat-scroll d-none" id="waMsgScroll">
                <div class="text-center mb-2 d-none" id="waLoadOlderWrap">
                    <button type="button" class="btn btn-sm bg-body border rounded-pill py-0 px-3 text-muted small" id="waLoadOlderBtn">Muat pesan sebelumnya</button>
                </div>
                <div id="waMsgContainer" class="d-flex flex-column gap-2 min-w-0"></div>
            </div>

            <!-- 1-Capsule Composer Footer -->
            <div class="wa-composer-shell d-none" id="waComposerWrap">
                <div class="wa-quick-pop d-none" id="waQuickPop"></div>
                <div class="wa-quick-pop wa-mention-pop d-none" id="waMentionPop" role="listbox" aria-label="Pilih orang untuk di-tag"></div>
                <div id="waReadonlyWarn" class="alert alert-secondary py-1 px-2 small mb-0 d-none">
                    <i class="bi bi-eye me-1"></i>Akses Anda pada nomor ini adalah <strong>Pantau Saja (Read-only)</strong>.
                </div>
                <div class="wa-composer-box" id="waComposerBox">
                    <div class="d-flex align-items-center justify-content-between text-success-emphasis bg-success-subtle rounded px-2 py-1 mb-1 small fw-semibold d-none" id="waFollowupBanner">
                        <span><i class="bi bi-magic me-1"></i>Draft Follow-Up personal siap — silakan cek/edit sebelum menekan Kirim.</span>
                        <button type="button" class="btn-close btn-sm" id="waFollowupBannerClose" aria-label="Tutup banner follow-up"></button>
                    </div>
                    <div class="d-flex align-items-center justify-content-between text-warning-emphasis px-2 pb-1 small fw-semibold d-none" id="waNoteBanner">
                        <span><i class="bi bi-sticky-fill me-1"></i>Mode Catatan Internal (tidak terkirim ke WhatsApp pelanggan)</span>
                    </div>
                    <div class="d-flex align-items-center justify-content-between gap-2 bg-body-tertiary rounded px-2 py-1 mb-1 small overflow-hidden d-none" id="waQuoteBar">
                        <div class="text-truncate flex-grow-1 min-w-0" id="waQuotePreviewClick" style="cursor:pointer" title="Klik untuk melihat pesan yang dibalas"><i class="bi bi-reply-fill me-1 text-primary"></i><span id="waQuoteText"></span></div>
                        <button type="button" class="btn-close btn-sm flex-shrink-0" id="waQuoteClear"></button>
                    </div>
                    <div class="d-flex align-items-center gap-2 px-2 py-1 mb-1 bg-body-tertiary rounded border small d-none" id="waFileChip">
                        <img id="waFileThumb" class="wa-file-preview-thumb d-none" alt="Preview lampiran">
                        <div class="min-w-0 flex-grow-1">
                            <div class="fw-semibold text-truncate" id="waFileName"></div>
                            <div class="text-muted" id="waFileMeta" style="font-size:.7rem"></div>
                        </div>
                        <button type="button" class="btn btn-link btn-sm p-0 text-danger text-decoration-none flex-shrink-0" id="waFileClear">Batal</button>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-1 px-1 pb-1 small d-none" id="waMentionChips"></div>
                    <div class="wa-fmt-bar d-none" id="waFmtBar">
                        <button type="button" class="btn btn-outline-secondary wa-fmt-btn fw-bold" data-wa-wrap="*" title="Tebal (*teks* · Ctrl+B)">B</button>
                        <button type="button" class="btn btn-outline-secondary wa-fmt-btn fst-italic" data-wa-wrap="_" title="Miring (_teks_ · Ctrl+I)">I</button>
                        <button type="button" class="btn btn-outline-secondary wa-fmt-btn text-decoration-line-through" data-wa-wrap="~" title="Coret (~teks~)">S</button>
                        <button type="button" class="btn btn-outline-secondary wa-fmt-btn font-monospace" data-wa-wrap="`" title="Monospace (`kode`)">` `</button>
                        <button type="button" class="btn btn-outline-secondary wa-fmt-btn font-monospace" data-wa-wrap="```" title="Blok Kode (```kode```)">&lt;/&gt;</button>
                        <button type="button" class="btn btn-outline-secondary wa-fmt-btn" data-wa-prefix="> " title="Kutipan (> teks)">&gt;</button>
                        <button type="button" class="btn btn-outline-secondary wa-fmt-btn" data-wa-prefix="- " title="Daftar Poin (- item)">&bull;</button>
                        <span class="text-muted ms-auto d-none d-md-inline" style="font-size:.69rem">*tebal* _miring_ ~coret~ `kode`</span>
                    </div>
                    <form id="waSendForm" class="d-flex align-items-end gap-1">
                        <input type="file" id="waFileInput" class="d-none" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,audio/*,video/mp4" aria-label="Lampirkan file media WhatsApp">
                        <button type="button" class="wa-ghost-btn px-2 py-1" id="waAttachBtn" title="Lampirkan Gambar / PDF"><i class="bi bi-paperclip"></i></button>
                        <button type="button" class="wa-ghost-btn px-2 py-1" id="waQuickBtn" title="Balasan Cepat (/)"><i class="bi bi-lightning-charge"></i></button>
                        <button type="button" class="wa-ghost-btn px-2 py-1 text-primary" id="waCatalogBtn" title="Sisipkan Tarif Travel / Jadwal Wisata / Armada dari Database" aria-label="Sisipkan info database"><i class="bi bi-journal-text"></i></button>
                        <button type="button" class="wa-ghost-btn px-2 py-1 text-success" id="waAiFollowupBtn" title="Buat Draft Follow-Up Personal AI" aria-label="Buat Draft Follow-Up AI"><i class="bi bi-magic"></i></button>
                        <button type="button" class="wa-ghost-btn px-2 py-1 d-none" id="waMentionBtn" title="Tag / Mention Orang (@)" aria-label="Tag orang"><i class="bi bi-at"></i></button>
                        <button type="button" class="wa-ghost-btn px-2 py-1 fw-semibold" id="waFmtToggleBtn" title="Tampilkan Format Teks WhatsApp">Aa</button>
                        <button type="button" class="wa-ghost-btn px-2 py-1" id="waNoteToggleBtn" title="Mode Catatan Internal"><i class="bi bi-sticky"></i></button>
                        <textarea class="form-control wa-composer-input flex-grow-1" id="waMsgInput" rows="1" placeholder="Ketik pesan atau /shortcut..." aria-label="Tulis pesan WhatsApp"></textarea>
                        <button type="submit" class="wa-send-circle" id="waSendBtn" title="Kirim Pesan"><i class="bi bi-send-fill" style="font-size:.82rem"></i></button>
                    </form>
                </div>
            </div>
        </div>

        <!-- KOLOM 3: PANEL CRM VSUDOTRANS & AI EXTRACT -->
        <div class="wa-col-crm p-3" id="waCrmPanel">
            <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                <strong class="small"><i class="bi bi-person-vcard me-1 text-primary"></i>Info Penumpang &amp; Booking</strong>
                <button type="button" class="btn-close btn-sm" id="waCloseCrmMobile" title="Tutup panel"></button>
            </div>
            <div id="waCrmBody" class="small text-muted">
                Pilih percakapan untuk melihat profil penumpang &amp; histori booking VSudoTrans.
            </div>
        </div>
    </div>
</main>

<!-- Modal Konfirmasi Hapus Pesan -->
<div class="modal fade" id="waDeleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-trash3 me-1 text-danger"></i>Hapus Pesan</h6>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body small">
                <div class="bg-body-tertiary border rounded p-2 mb-2 text-truncate fst-italic" id="waDelPreview"></div>
                <p class="text-muted mb-2" id="waDelHint"></p>
                <div class="alert alert-danger py-1 px-2 small mb-0 d-none" id="waDelErr"></div>
            </div>
            <div class="modal-footer flex-column align-items-stretch gap-1 py-2">
                <button type="button" class="btn btn-sm btn-danger d-none" id="waDelEveryoneBtn"><i class="bi bi-slash-circle me-1"></i>Hapus untuk Semua (WhatsApp)</button>
                <button type="button" class="btn btn-sm btn-outline-danger" id="waDelLocalBtn"><i class="bi bi-trash me-1"></i>Hapus dari Inbox Saja</button>
                <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Batal</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal #4: Mulai Chat Baru -->
<div class="modal fade" id="waNewChatModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="waNewChatForm">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-chat-plus me-1 text-success"></i>Mulai Chat WhatsApp Baru</h6>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body small">
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Perangkat WA Pengirim</label>
                    <select class="form-select form-select-sm" id="waNewChatSess" required></select>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold mb-1">Nomor HP Tujuan</label>
                        <input type="text" class="form-control form-control-sm" id="waNewChatPhone" placeholder="0812xxxx / 62812xxxx" required>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label class="form-label fw-semibold mb-1">Nama Kontak (Opsional)</label>
                        <input type="text" class="form-control form-control-sm" id="waNewChatName" maxlength="100" placeholder="Otomatis cocokkan data penumpang">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Pesan Pertama (Opsional)</label>
                    <textarea class="form-control form-control-sm" id="waNewChatMsg" rows="3" placeholder="Kosongkan jika hanya ingin membuka ruang chat terlebih dahulu..."></textarea>
                </div>
                <div class="alert alert-danger py-1 px-2 small mb-0 d-none" id="waNewChatErr"></div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-success fw-semibold" id="waNewChatSubmit"><i class="bi bi-send me-1"></i>Buka / Kirim Chat</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal #1: Teruskan Pesan (Forward) -->
<div class="modal fade" id="waForwardModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-forward me-1 text-primary"></i>Teruskan Pesan ke Chat / Grup</h6>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body small">
                <div class="bg-body-tertiary border rounded p-2 mb-2 text-truncate fst-italic" id="waFwdPreview"></div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Catatan Pengantar (Opsional)</label>
                    <input type="text" class="form-control form-control-sm" id="waFwdNote" maxlength="180" placeholder="Misal: Titip jemput penumpang berikut...">
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Cari &amp; Pilih Chat / Grup Tujuan</label>
                    <input type="text" class="form-control form-control-sm mb-2" id="waFwdSearch" placeholder="Ketik nama grup operasional, driver, atau kontak...">
                    <div class="border rounded" id="waFwdList" style="max-height:220px;overflow-y:auto;"></div>
                </div>
                <div class="alert alert-danger py-1 px-2 small mb-0 d-none" id="waFwdErr"></div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal #3: Sisipkan Info Tarif / Wisata / Armada dari DB -->
<div class="modal fade" id="waCatalogModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-journal-text me-1 text-primary"></i>Sisipkan Info Tarif, Jadwal &amp; Armada (Live DB)</h6>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body small">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="btn-group btn-group-sm" role="group" aria-label="Kategori Katalog">
                        <button type="button" class="btn btn-outline-primary active" data-wa-cat="travel"><i class="bi bi-signpost-split me-1"></i>Rute Travel</button>
                        <button type="button" class="btn btn-outline-primary" data-wa-cat="tour"><i class="bi bi-compass me-1"></i>Paket Wisata</button>
                        <button type="button" class="btn btn-outline-primary" data-wa-cat="fleet"><i class="bi bi-bus-front me-1"></i>Armada / Bus</button>
                    </div>
                    <input type="text" class="form-control form-control-sm" id="waCatalogSearch" style="max-width:260px;" placeholder="Cari rute, pulau, atau bus...">
                </div>
                <div id="waCatalogList" style="max-height:330px;overflow-y:auto;" class="d-flex flex-column gap-2">
                    <div class="text-center text-muted py-4">Memuat katalog dari database...</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Popover Picker Reaksi Emoji -->
<div class="wa-react-pop d-none" id="waReactPop" role="toolbar" aria-label="Pilih reaksi emoji">
    <button type="button" class="wa-react-emoji-btn" data-emoji="👍" title="Jempol">👍</button>
    <button type="button" class="wa-react-emoji-btn" data-emoji="✅" title="Selesai / OK">✅</button>
    <button type="button" class="wa-react-emoji-btn" data-emoji="🙏" title="Terima kasih">🙏</button>
    <button type="button" class="wa-react-emoji-btn" data-emoji="❤️" title="Suka">❤️</button>
    <button type="button" class="wa-react-emoji-btn" data-emoji="😂" title="Tertawa">😂</button>
    <button type="button" class="wa-react-emoji-btn" data-emoji="🔥" title="Mantap">🔥</button>
</div>

<!-- Modal #4: Lightbox Zoom Gambar -->
<div class="modal fade" id="waLightboxModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content bg-dark text-white border-secondary">
            <div class="modal-header border-secondary py-2">
                <h6 class="modal-title small mb-0 text-truncate" id="waLightboxTitle">Pratinjau Gambar</h6>
                <div class="d-flex align-items-center gap-2 ms-auto">
                    <a href="#" id="waLightboxOpenBtn" target="_blank" rel="noopener" class="btn btn-sm btn-outline-light py-0 px-2"><i class="bi bi-box-arrow-up-right me-1"></i>Tab Baru</a>
                    <a href="#" id="waLightboxDlBtn" download class="btn btn-sm btn-outline-success py-0 px-2"><i class="bi bi-download me-1"></i>Unduh</a>
                    <button type="button" class="btn-close btn-close-white btn-sm" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
            </div>
            <div class="modal-body text-center p-2" style="background:#0b141a;">
                <img id="waLightboxImg" src="" alt="Preview" class="img-fluid rounded" style="max-height:80vh;object-fit:contain;">
            </div>
        </div>
    </div>
</div>

<!-- Modal #5: 1-Klik Simpan ke Booking Travel dari Pesan Form WA -->
<div class="modal fade" id="waImportFormModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2 px-3">
                <div class="d-flex align-items-center gap-2 min-width-0">
                    <span class="rounded-3 bg-primary-subtle text-primary d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:32px;height:32px">
                        <i class="bi bi-calendar-plus"></i>
                    </span>
                    <div class="min-width-0">
                        <h6 class="modal-title fw-bold mb-0 lh-sm">Simpan ke Booking Travel</h6>
                        <div class="text-muted" style="font-size:.72rem">Otomatis terisi dari form chat WA &amp; verifikasi wilayah</div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 ms-auto">
                    <span id="waImpStatusBadge" class="badge bg-secondary-subtle text-secondary-emphasis d-none">Memuat...</span>
                    <button type="button" class="btn-close btn-sm ms-1" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
            </div>
            <form id="waImportFormEl" autocomplete="off">
                <div class="modal-body small p-3">
                    <div id="waImpLoading" class="text-center py-4 d-none">
                        <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                        <span class="fw-semibold">Membaca form WA &amp; mendeteksi wilayah kecamatan...</span>
                    </div>
                    <div id="waImpSuccessBox" class="wa-imp-success-box d-none">
                        <div class="text-success fs-2 lh-1 mb-2"><i class="bi bi-check-circle-fill"></i></div>
                        <h6 class="fw-bold mb-1">Booking Travel <span id="waImpSuccDoc" class="text-primary"></span> Berhasil Disimpan</h6>
                        <p class="text-muted small mb-3" id="waImpSuccMeta"></p>
                        <div class="d-flex justify-content-center gap-2 flex-wrap">
                            <a href="#" target="_blank" rel="noopener" id="waImpSuccDetailBtn" class="btn btn-sm btn-primary"><i class="bi bi-box-arrow-up-right me-1"></i>Buka Detail Booking</a>
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Tutup</button>
                        </div>
                    </div>
                    <div id="waImpErr" class="alert alert-danger py-2 px-3 small mb-2 d-none"></div>
                    <div id="waImpDupBox" class="alert alert-warning py-2 px-3 small mb-2 d-none">
                        <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap mb-1">
                            <div class="fw-semibold"><i class="bi bi-exclamation-triangle-fill me-1"></i>Ditemukan pemesanan aktif mirip: <span id="waImpDupText"></span></div>
                            <a href="#" target="_blank" rel="noopener" id="waImpDupLink" class="btn btn-outline-dark btn-sm py-0 px-2 d-none" style="font-size:.72rem">Lihat Booking</a>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="waImpForceDup">
                            <label class="form-check-label" for="waImpForceDup">Tetap simpan sebagai pemesanan baru</label>
                        </div>
                    </div>
                    <div id="waImpMissBox" class="alert alert-info py-2 px-3 small mb-2 d-none"></div>

                    <div id="waImpFields">
                        <details id="waImpRawDetails" class="wa-imp-raw-details mb-2 d-none">
                            <summary><i class="bi bi-chat-square-text me-1"></i>Lihat pesan form WA asli</summary>
                            <pre id="waImpRawText" class="wa-imp-raw-pre mb-0"></pre>
                        </details>

                        <div class="wa-imp-section">
                            <div class="wa-imp-sec-title"><i class="bi bi-person-vcard text-primary"></i>Data Penumpang</div>
                            <div class="row g-2">
                                <div class="col-12 col-md-6">
                                    <label class="form-label mb-1 fw-semibold" for="waImpName">Nama Penumpang <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control form-control-sm" id="waImpName" placeholder="Nama lengkap penumpang" required>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label mb-1 fw-semibold" for="waImpPhone">No. HP / WhatsApp</label>
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text text-success"><i class="bi bi-whatsapp"></i></span>
                                        <input type="text" class="form-control form-control-sm" id="waImpPhone" placeholder="08xx / 628xx">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="wa-imp-section">
                            <div class="wa-imp-sec-title"><i class="bi bi-calendar-event text-primary"></i>Jadwal &amp; Layanan</div>
                            <div class="row g-2">
                                <div class="col-6 col-md-3">
                                    <label class="form-label mb-1 fw-semibold" for="waImpDate">Tanggal <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control form-control-sm" id="waImpDate" required>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label mb-1 fw-semibold" for="waImpTime">Jam Berangkat <span class="text-danger">*</span></label>
                                    <input type="time" class="form-control form-control-sm" id="waImpTime" required>
                                </div>
                                <div class="col-7 col-md-4">
                                    <label class="form-label mb-1 fw-semibold" for="waImpCat">Kategori Armada</label>
                                    <select class="form-select form-select-sm" id="waImpCat">
                                        <option value="REG">Travel Reguler (REG)</option>
                                        <option value="PKT">Paket Barang/Dok (PKT)</option>
                                        <option value="CMB">Carter Mini Bus (CMB)</option>
                                        <option value="CHC">Carter Hiace (CHC)</option>
                                    </select>
                                </div>
                                <div class="col-5 col-md-2">
                                    <label class="form-label mb-1 fw-semibold" for="waImpSeats">Kursi</label>
                                    <input type="number" min="1" max="20" class="form-control form-control-sm text-center fw-semibold" id="waImpSeats" value="1">
                                </div>
                            </div>
                        </div>

                        <div class="wa-imp-section">
                            <div class="wa-imp-sec-title"><i class="bi bi-geo-alt text-primary"></i>Alamat Jemput &amp; Tujuan</div>
                            <div class="row g-2">
                                <div class="col-12 col-md-6">
                                    <label class="form-label mb-1 fw-semibold" for="waImpPickup">Alamat Jemput <span class="text-danger">*</span></label>
                                    <textarea class="form-control form-control-sm" id="waImpPickup" rows="2" placeholder="Jalan, gedung/patokan, kecamatan, kota" required></textarea>
                                    <div id="waImpPkGeoBar" class="wa-imp-geo-bar">
                                        <div id="waImpPkBadge" class="wa-imp-geo-pill bg-body-secondary text-body-secondary"></div>
                                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none wa-imp-geo-edit-btn" id="waImpPkEditBtn" data-geo-side="pk" title="Ubah kecamatan/kota penjemputan secara manual"><i class="bi bi-pencil-square me-1"></i>Ubah</button>
                                    </div>
                                    <div id="waImpPkPicker" class="wa-imp-geo-picker d-none">
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text"><i class="bi bi-search"></i></span>
                                            <input type="text" class="form-control form-control-sm" id="waImpPkSearch" placeholder="Cari kecamatan / kota jemput...">
                                            <button type="button" class="btn btn-outline-secondary" data-geo-auto="pk" title="Deteksi ulang otomatis dari teks alamat">Auto</button>
                                        </div>
                                        <div id="waImpPkResults" class="wa-imp-geo-results"></div>
                                    </div>
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label mb-1 fw-semibold" for="waImpDelivery">Alamat Tujuan <span class="text-danger">*</span></label>
                                    <textarea class="form-control form-control-sm" id="waImpDelivery" rows="2" placeholder="Jalan, tujuan, kecamatan, kota" required></textarea>
                                    <div id="waImpDlGeoBar" class="wa-imp-geo-bar">
                                        <div id="waImpDlBadge" class="wa-imp-geo-pill bg-body-secondary text-body-secondary"></div>
                                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none wa-imp-geo-edit-btn" id="waImpDlEditBtn" data-geo-side="dl" title="Ubah kecamatan/kota tujuan secara manual"><i class="bi bi-pencil-square me-1"></i>Ubah</button>
                                    </div>
                                    <div id="waImpDlPicker" class="wa-imp-geo-picker d-none">
                                        <div class="input-group input-group-sm">
                                            <span class="input-group-text"><i class="bi bi-search"></i></span>
                                            <input type="text" class="form-control form-control-sm" id="waImpDlSearch" placeholder="Cari kecamatan / kota tujuan...">
                                            <button type="button" class="btn btn-outline-secondary" data-geo-auto="dl" title="Deteksi ulang otomatis dari teks alamat">Auto</button>
                                        </div>
                                        <div id="waImpDlResults" class="wa-imp-geo-results"></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="wa-imp-section mb-0">
                            <div class="wa-imp-sec-title"><i class="bi bi-cash-coin text-primary"></i>Tarif &amp; Catatan</div>
                            <div class="row g-2">
                                <div class="col-12 col-md-4">
                                    <label class="form-label mb-1 fw-semibold" for="waImpPrice">Total Tarif</label>
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text">Rp</span>
                                        <input type="text" inputmode="numeric" class="form-control form-control-sm text-end fw-semibold" id="waImpPrice" value="0" placeholder="0">
                                    </div>
                                </div>
                                <div class="col-12 col-md-8">
                                    <label class="form-label mb-1 fw-semibold" for="waImpNote">Catatan &amp; Barang Bawaan</label>
                                    <input type="text" class="form-control form-control-sm" id="waImpNote" placeholder="Contoh: Barang bawaan tas gendong / catatan penjemputan">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer py-2 px-3 justify-content-between" id="waImpFooter">
                    <button type="button" id="waImpFallbackBtn" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-box-arrow-up-right me-1"></i>Buka Form Lengkap
                    </button>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-light border" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-sm btn-primary px-3" id="waImpSubmitBtn"><i class="bi bi-check2-circle me-1"></i>Simpan Booking</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal #6: Pengaturan Nada Notifikasi per Perangkat WA -->
<div class="modal fade" id="waSoundSettingsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2 px-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="rounded-3 bg-success-subtle text-success d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:32px;height:32px">
                        <i class="bi bi-music-note-beamed"></i>
                    </span>
                    <div>
                        <h6 class="modal-title fw-bold mb-0 lh-sm">Nada Notifikasi per Perangkat WA</h6>
                        <div class="text-muted" style="font-size:.72rem">Bedakan bunyi notifikasi tiap nomor WA &middot; tersimpan di database untuk semua CS</div>
                    </div>
                </div>
                <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body small p-3">
                <div class="wa-imp-section mb-3">
                    <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-1">
                        <label class="fw-semibold mb-0" for="waSoundVolRange"><i class="bi bi-volume-up me-1 text-primary"></i>Volume Notifikasi Peramban Anda</label>
                        <span class="badge bg-primary-subtle text-primary-emphasis" id="waSoundVolLabel">70%</span>
                    </div>
                    <input type="range" class="form-range mb-0" min="20" max="100" step="5" id="waSoundVolRange" value="70">
                </div>
                <?php if (!$canManage): ?>
                    <div class="alert alert-info py-2 px-3 small mb-2">
                        <i class="bi bi-info-circle me-1"></i>Anda dapat mengetes nada tiap perangkat di sini. Perubahan nada perangkat hanya dapat dilakukan oleh Admin/Owner (izin <code>Kelola Perangkat WA</code>).
                    </div>
                <?php endif; ?>
                <div id="waSoundDeviceList" class="d-flex flex-column gap-2"></div>
            </div>
            <div class="modal-footer py-2 px-3">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
<script>
(function () {
  var APP = <?= json_encode(APP_URL) ?>;
  var CSRF = <?= json_encode(csrf_token()) ?>;
  var CAN_REPLY_GLOBAL = <?= json_encode($canReplyGlobal) ?>;
  var CAN_MANAGE_WA    = <?= json_encode($canManage) ?>;
  var CAN_TRAVEL_FORM = <?= json_encode($canTravelForm) ?>;
  var CAN_RENTAL_FORM = <?= json_encode($canRentalForm) ?>;
  var CAN_TOUR_FORM   = <?= json_encode($canTourForm) ?>;
  var POLL_URL = APP + '/api/wa/poll.php';
  var SEND_URL = APP + '/api/wa/send.php';
  var ACT_URL  = APP + '/api/wa/action.php';
  var AI_URL   = APP + '/api/wa/ai_extract.php';
  var WS_TOK_URL = APP + '/api/wa/ws_token.php';
  var PARTICIPANTS_URL = APP + '/api/wa/participants.php';
  var SEARCH_URL = APP + '/api/wa/search_messages.php';
  var CATALOG_URL = APP + '/api/wa/catalog.php';
  var AI_SUMMARY_URL = APP + '/api/wa/ai_summary.php';
  var AI_FOLLOWUP_URL = APP + '/api/wa/ai_followup_draft.php';
  var IMPORT_FORM_URL = APP + '/api/wa/import_form_booking.php';
  var MAP_PREVIEW_URL = APP + '/api/wa/map_preview.php';
  var WA_SOUND_PRESETS = <?= json_encode(wa_omni_sound_presets(), JSON_UNESCAPED_UNICODE) ?>;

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
    conversations: [],
    quickReplies: [],
    agents: [],
    presetTags: ['Hot Lead', 'Sudah DP', 'VIP', 'Komplain', 'Follow Up', 'Cancel'],
    prevUnread: null,
    prevUnreadBySession: null,
    soundEnabled: localStorage.getItem('vst_wa_sound') !== '0',
    soundVolume: (function () {
      var v = parseFloat(localStorage.getItem('vst_wa_sound_vol') || '0.7');
      return isFinite(v) ? Math.max(0.2, Math.min(1, v)) : 0.7;
    })(),
    desktopNotifEnabled: localStorage.getItem('vst_wa_desktop_notif') !== '0',
    isNoteMode: false,
    quotedWamid: '',
    isSending: false,
    isLoadingOlder: false,
    isOpeningPhoneChat: false,
    pendingFile: null,
    pendingPreviewUrl: '',
    activeImportCtx: null,
    jumpToastTimer: null,
    pollTimer: null,
    pollSeq: 0,
    pollCtrl: null,
    wsPollTimer: null,
    ws: null,
    wsConnected: false,
    deviceMenuOpen: false,
    lastSessionsSig: '',
    msgBodyMap: {},
    groupParticipants: [],
    participantNameByToken: {},
    pendingMentions: [],
    mentionTrigger: null,
    mentionActiveIdx: 0,
    mentionCandidates: [],
    participantsCache: {},
    lastContentMsgId: 0,
    reactTargetMsgId: 0,
    reactBusy: {},
    forwardMsgId: 0,
    fwdSearchSeq: 0,
    fwdSearchTimer: null,
    catalogCache: null,
    catalogByCompany: {},
    catalogSeq: 0,
    catalogCat: 'travel',
    chatSearchMatches: [],
    chatSearchIdx: -1,
    chatSearchOpen: false,
    chatSearchSeq: 0,
    chatSearchCtrl: null,
    aiSummaryCache: {},
    aiSummarySeq: 0,
    aiSummaryCtrl: null,
    activeFollowupId: 0,
    aiFollowupSeq: 0,
    aiFollowupCtrl: null,
    mapPreviewCache: {},
    mapPreviewInflight: {}
  };

  var elGrid = document.getElementById('waOmniGrid');
  var elDevPicker = document.getElementById('waDevicePicker');
  var elDevTrigger = document.getElementById('waDeviceTrigger');
  var elDevMenu = document.getElementById('waDeviceMenu');
  var elConvList = document.getElementById('waConvList');
  var elChatHdr = document.getElementById('waChatHeader');
  var elHermesNotice = document.getElementById('waHermesNotice');
  var elEmpty = document.getElementById('waEmptyState');
  var elMsgScroll = document.getElementById('waMsgScroll');
  var elMsgContainer = document.getElementById('waMsgContainer');
  var elLoadOlderWrap = document.getElementById('waLoadOlderWrap');
  var elCompWrap = document.getElementById('waComposerWrap');
  var elCompBox = document.getElementById('waComposerBox');
  var elNoteBanner = document.getElementById('waNoteBanner');
  var elFollowupBanner = document.getElementById('waFollowupBanner');
  var elAiFollowupBtn = document.getElementById('waAiFollowupBtn');
  var elFmtBar = document.getElementById('waFmtBar');
  var elFmtToggleBtn = document.getElementById('waFmtToggleBtn');
  var elSendForm = document.getElementById('waSendForm');
  var elReadonlyWarn = document.getElementById('waReadonlyWarn');
  var elMsgInput = document.getElementById('waMsgInput');
  var elFileInput = document.getElementById('waFileInput');
  var elFileChip = document.getElementById('waFileChip');
  var elFileThumb = document.getElementById('waFileThumb');
  var elFileName = document.getElementById('waFileName');
  var elFileMeta = document.getElementById('waFileMeta');
  var elColChat = document.getElementById('waColChat');
  var elDropOverlay = document.getElementById('waDropOverlay');
  var elPinBtn = document.getElementById('waPinBtn');
  var elMarkUnreadBtn = document.getElementById('waMarkUnreadBtn');
  var elLightboxModalEl = document.getElementById('waLightboxModal');
  var elLightboxImg = document.getElementById('waLightboxImg');
  var elLightboxTitle = document.getElementById('waLightboxTitle');
  var elLightboxOpen = document.getElementById('waLightboxOpenBtn');
  var elLightboxDl = document.getElementById('waLightboxDlBtn');
  var elImportModalEl = document.getElementById('waImportFormModal');
  var elQuoteBar = document.getElementById('waQuoteBar');
  var elQuoteText = document.getElementById('waQuoteText');
  var elQuotePreviewClick = document.getElementById('waQuotePreviewClick');
  var elJumpToast = document.getElementById('waJumpToast');
  var elQuickPop = document.getElementById('waQuickPop');
  var elMentionPop = document.getElementById('waMentionPop');
  var elMentionChips = document.getElementById('waMentionChips');
  var elMentionBtn = document.getElementById('waMentionBtn');
  var elCrmBody = document.getElementById('waCrmBody');
  var elCrmPanel = document.getElementById('waCrmPanel');
  var elAssignSel = document.getElementById('waAssignSelect');
  var elResolveBtn = document.getElementById('waResolveBtn');
  var elRtBadge = document.getElementById('waRtModeBadge');
  var elSoundBtn = document.getElementById('waSoundBtn');
  var elSoundSettingsBtn = document.getElementById('waSoundSettingsBtn');
  var elSoundModalEl = document.getElementById('waSoundSettingsModal');
  var elSoundVolRange = document.getElementById('waSoundVolRange');
  var elSoundVolLabel = document.getElementById('waSoundVolLabel');
  var elSoundDeviceList = document.getElementById('waSoundDeviceList');
  var elNotifBtn = document.getElementById('waDesktopNotifBtn');
  var elTagFilter = document.getElementById('waTagFilterSelect');
  var elHdrTags = document.getElementById('waHdrTags');

  var waAudioCtx = null;
  function getWaAudioCtx() {
    var AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return null;
    if (!waAudioCtx || waAudioCtx.state === 'closed') {
      waAudioCtx = new AC();
    }
    return waAudioCtx;
  }

  function schedTone(ctx, startAt, freqFrom, freqTo, dur, wave, peakGain, harmonicGain) {
    var osc = ctx.createOscillator();
    var g = ctx.createGain();
    osc.type = wave || 'sine';
    osc.frequency.setValueAtTime(freqFrom, startAt);
    if (freqTo && freqTo !== freqFrom) {
      osc.frequency.exponentialRampToValueAtTime(freqTo, startAt + Math.min(dur * 0.65, 0.06));
    }
    g.gain.setValueAtTime(0.0001, startAt);
    g.gain.linearRampToValueAtTime(peakGain, startAt + 0.012);
    g.gain.exponentialRampToValueAtTime(0.0001, startAt + dur);
    osc.connect(g);
    g.connect(ctx.destination);
    osc.start(startAt);
    osc.stop(startAt + dur + 0.02);

    if (harmonicGain && harmonicGain > 0) {
      var o2 = ctx.createOscillator();
      var g2 = ctx.createGain();
      o2.type = 'sine';
      o2.frequency.setValueAtTime(freqFrom * 2, startAt);
      if (freqTo && freqTo !== freqFrom) {
        o2.frequency.exponentialRampToValueAtTime(freqTo * 2, startAt + Math.min(dur * 0.65, 0.06));
      }
      g2.gain.setValueAtTime(0.0001, startAt);
      g2.gain.linearRampToValueAtTime(peakGain * harmonicGain, startAt + 0.008);
      g2.gain.exponentialRampToValueAtTime(0.0001, startAt + (dur * 0.7));
      o2.connect(g2);
      g2.connect(ctx.destination);
      o2.start(startAt);
      o2.stop(startAt + dur + 0.02);
    }
  }

  function playNotifSound(presetKey, forceTest) {
    if (!forceTest && !state.soundEnabled) return;
    var key = String(presetKey || 'wa_web');
    if (key === 'mute') return;
    try {
      var ctx = getWaAudioCtx();
      if (!ctx) return;
      var run = function () {
        var now = ctx.currentTime + 0.01;
        var vol = Math.max(0.2, Math.min(1, Number(state.soundVolume || 0.7)));
        var v = 0.14 * vol;
        if (key === 'wa_pop') {
          schedTone(ctx, now, 620, 940, 0.14, 'sine', v * 1.15, 0.2);
        } else if (key === 'chime') {
          schedTone(ctx, now, 1046.5, 1046.5, 0.18, 'sine', v * 0.8, 0.25);
          schedTone(ctx, now + 0.065, 1318.5, 1318.5, 0.20, 'sine', v * 0.85, 0.25);
          schedTone(ctx, now + 0.13, 1568.0, 1568.0, 0.26, 'sine', v * 0.9, 0.2);
        } else if (key === 'ding_dong') {
          schedTone(ctx, now, 659.25, 659.25, 0.16, 'triangle', v * 0.9, 0.18);
          schedTone(ctx, now + 0.14, 523.25, 523.25, 0.30, 'sine', v * 1.0, 0.15);
        } else if (key === 'bell') {
          schedTone(ctx, now, 880, 880, 0.34, 'sine', v * 0.95, 0.38);
          schedTone(ctx, now + 0.02, 1318.5, 1318.5, 0.24, 'sine', v * 0.35, 0);
        } else if (key === 'marimba') {
          schedTone(ctx, now, 698.46, 698.46, 0.12, 'triangle', v * 0.95, 0.12);
          schedTone(ctx, now + 0.08, 880.00, 880.00, 0.12, 'triangle', v * 0.95, 0.12);
          schedTone(ctx, now + 0.16, 1046.50, 1046.50, 0.22, 'triangle', v * 1.0, 0.12);
        } else if (key === 'soft_ping') {
          schedTone(ctx, now, 1174.66, 1174.66, 0.24, 'sine', v * 0.9, 0.18);
        } else {
          // wa_web: dua ketuk lembut khas WhatsApp Web (G5 -> C6 hangat & bulat)
          schedTone(ctx, now, 783.99, 800, 0.095, 'sine', v * 0.85, 0.18);
          schedTone(ctx, now + 0.075, 1046.5, 1046.5, 0.23, 'sine', v * 1.05, 0.22);
        }
      };
      if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
        ctx.resume().then(run).catch(function () {});
      } else {
        run();
      }
    } catch (e) {}
  }

  function updateNotifButtonsUI() {
    if (elSoundBtn) {
      elSoundBtn.innerHTML = state.soundEnabled
        ? '<i class="bi bi-volume-up-fill text-success"></i><span class="d-none d-sm-inline">Suara On</span>'
        : '<i class="bi bi-volume-mute"></i><span class="d-none d-sm-inline">Suara Off</span>';
    }
    if (!elNotifBtn) return;
    if (!('Notification' in window)) {
      elNotifBtn.innerHTML = '<i class="bi bi-bell-slash text-muted"></i><span class="d-none d-sm-inline">Notif N/A</span>';
      elNotifBtn.title = 'Notifikasi pop-up memerlukan browser modern di HTTPS';
      return;
    }
    var perm = Notification.permission;
    if (perm === 'granted') {
      if (state.desktopNotifEnabled) {
        elNotifBtn.innerHTML = '<i class="bi bi-bell-fill text-success"></i><span class="d-none d-sm-inline">Notif On</span>';
        elNotifBtn.title = 'Notifikasi pop-up saat tab tidak aktif menyala (klik untuk matikan)';
      } else {
        elNotifBtn.innerHTML = '<i class="bi bi-bell-slash text-muted"></i><span class="d-none d-sm-inline">Notif Off</span>';
        elNotifBtn.title = 'Notifikasi pop-up dimatikan (klik untuk nyalakan)';
      }
    } else if (perm === 'denied') {
      elNotifBtn.innerHTML = '<i class="bi bi-bell-slash text-danger"></i><span class="d-none d-sm-inline">Notif Diblokir</span>';
      elNotifBtn.title = 'Klik untuk melihat cara membuka blokir notifikasi di browser';
    } else {
      elNotifBtn.innerHTML = '<i class="bi bi-bell"></i><span class="d-none d-sm-inline">Aktifkan Notif</span>';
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

  function normalizeWaPhone62(raw) {
    var d = String(raw == null ? '' : raw).replace(/\D+/g, '');
    if (!d) return '';
    if (d.indexOf('08') === 0 && d.length >= 10 && d.length <= 14) {
      d = '62' + d.slice(1);
    }
    if (d.indexOf('628') === 0 && d.length >= 11 && d.length <= 15) {
      return d;
    }
    return '';
  }

  function formatWaText(raw, opts) {
    var isNote = Boolean(opts && opts.isNote);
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

    // Highlight @mention WhatsApp (@62812... / @lid) & @Semua tanpa mengganggu URL/email
    var mentions = [];
    safe = safe.replace(/(^|[\s(>\[])@(\d{8,20})(?=$|[\s.,!?:;)\]<])/g, function (_m, lead, tok) {
      var resolved = (state.participantNameByToken && state.participantNameByToken[tok]) || tok;
      var idx = mentions.length;
      mentions.push('<span class="wa-mention-pill" data-mention-token="' + esc(tok) + '" title="@' + esc(tok) + '">@' + esc(resolved) + '</span>');
      return lead + '%%WAMENTION' + idx + '%%';
    });
    safe = safe.replace(/(^|[\s(>\[])(@Semua)(?=$|[\s.,!?:;)\]<])/g, function (_m, lead, tagTxt) {
      var idx = mentions.length;
      mentions.push('<span class="wa-mention-pill">' + tagTxt + '</span>');
      return lead + '%%WAMENTION' + idx + '%%';
    });
    if (isNote && Array.isArray(state.agents) && state.agents.length) {
      var agNames = state.agents.map(function (a) { return String(a.full_name || '').trim(); }).filter(Boolean);
      agNames.sort(function (a, b) { return b.length - a.length; });
      agNames.forEach(function (nm) {
        var escNm = esc(nm).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        var rx = new RegExp('(^|[\\s(>\\[])(@' + escNm + ')(?=$|[\\s.,!?:;)\\]<])', 'g');
        safe = safe.replace(rx, function (_m, lead, tagTxt) {
          var idx = mentions.length;
          mentions.push('<span class="wa-mention-pill">' + tagTxt + '</span>');
          return lead + '%%WAMENTION' + idx + '%%';
        });
      });
    }

    var phones = [];
    safe = safe.replace(/(^|[\s(>\[,:;\/])((?:\+?62[\s.-]?8|08)(?:[\d\s.-]{7,16}\d))(?=$|[\s.,!?:;)\]<\/])/g, function (full, lead, rawPh) {
      if (/[\s.-]{2,}/.test(rawPh)) return full;
      var p62 = normalizeWaPhone62(rawPh);
      if (!p62) return full;
      var idx = phones.length;
      phones.push('<a href="#" class="wa-phone-link" data-wa-phone="' + esc(p62) + '" title="Buka chat WhatsApp ' + esc(p62) + '"><i class="bi bi-whatsapp me-1" style="font-size:.78em"></i>' + rawPh + '</a>');
      return lead + '%%WAPHONE' + idx + '%%';
    });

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
    html = html.replace(/%%WAPHONE(\d+)%%/g, function (_m, i) { return phones[Number(i)] || ''; });
    html = html.replace(/%%WAMENTION(\d+)%%/g, function (_m, i) { return mentions[Number(i)] || ''; });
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

  function avatarPalette(name, isGroup) {
    if (isGroup) return 'background:rgba(13,110,253,.13);color:#0d6efd';
    var palettes = [
      'background:rgba(25,135,84,.14);color:#198754',
      'background:rgba(13,110,253,.14);color:#0d6efd',
      'background:rgba(111,66,193,.14);color:#6f42c1',
      'background:rgba(214,51,132,.14);color:#d63384',
      'background:rgba(13,202,240,.16);color:#0aa2c0',
      'background:rgba(253,126,20,.15);color:#e67700'
    ];
    var s = String(name || 'W');
    var h = 0;
    for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) & 0x7fffffff;
    return palettes[h % palettes.length];
  }

  function avatarInitials(name, isGroup) {
    if (isGroup) return 'GR';
    var words = String(name || 'WA').trim().split(/\s+/).map(function (w) {
      return w.replace(/[^a-zA-Z0-9]/g, '');
    }).filter(Boolean);
    if (words.length >= 2) return (words[0][0] + words[1][0]).toUpperCase();
    return String(words[0] || 'WA').slice(0, 2).toUpperCase();
  }

  function msgDayKey(dtStr) {
    return dtStr ? String(dtStr).slice(0, 10) : '';
  }

  function formatDateDivider(ymd) {
    if (!ymd || ymd.length < 10) return ymd || '';
    var now = new Date();
    var pad = function (n) { return n < 10 ? ('0' + n) : String(n); };
    var today = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
    var yestD = new Date(now.getTime() - 86400000);
    var yest = yestD.getFullYear() + '-' + pad(yestD.getMonth() + 1) + '-' + pad(yestD.getDate());
    if (ymd === today) return 'Hari Ini';
    if (ymd === yest) return 'Kemarin';
    var pts = ymd.split('-');
    var mNames = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    var mIdx = Math.max(0, Math.min(11, Number(pts[1]) - 1));
    return Number(pts[2]) + ' ' + mNames[mIdx] + ' ' + pts[0];
  }

  function syncDateDividers() {
    elMsgContainer.querySelectorAll('.wa-date-divider').forEach(function (d) { d.remove(); });
    var lastDay = '';
    elMsgContainer.querySelectorAll('.wa-bubble-row').forEach(function (row) {
      var day = row.getAttribute('data-day') || '';
      if (day && day !== lastDay) {
        var div = document.createElement('div');
        div.className = 'wa-date-divider';
        div.textContent = formatDateDivider(day);
        elMsgContainer.insertBefore(div, row);
        lastDay = day;
      }
    });
  }

  function sessionTypeMeta(type) {
    if (type === 'bot_hermes') return { cls: 'type-bot', icon: 'bi-robot', tag: 'Bot' };
    if (type === 'cs_hq') return { cls: 'type-hq', icon: 'bi-building', tag: 'Pusat' };
    return { cls: 'type-branch', icon: 'bi-whatsapp', tag: 'Cabang' };
  }

  function sessionStatusText(st) {
    if (st === 'connected') return { label: 'Terhubung', cls: 'text-success' };
    if (st === 'qr') return { label: 'Scan QR', cls: 'text-warning-emphasis' };
    if (st === 'connecting') return { label: 'Menghubungkan', cls: 'text-warning-emphasis' };
    return { label: 'Terputus', cls: 'text-muted' };
  }

  function setDeviceMenuOpen(open) {
    var canOpen = open && state.sessions.length >= 2;
    state.deviceMenuOpen = canOpen;
    if (elDevPicker) elDevPicker.classList.toggle('is-open', canOpen);
    if (elDevTrigger) elDevTrigger.setAttribute('aria-expanded', canOpen ? 'true' : 'false');
  }

  function renderDeviceIconHtml(meta, status) {
    var offCls = status === 'connected' ? '' : ' is-offline';
    return '<span class="wa-dev-ico ' + meta.cls + offCls + '">'
      + '<i class="bi ' + meta.icon + '"></i>'
      + '<span class="wa-dev-dot ' + statusDotClass(status) + '"></span>'
      + '</span>';
  }

  function renderDeviceBadgesHtml(unr, sla) {
    var h = '';
    if (unr > 0) h += '<span class="wa-dev-badge text-bg-success">' + unr + '</span>';
    if (sla > 0) h += '<span class="wa-dev-badge text-bg-danger" title="' + sla + ' chat &gt; 5 menit belum dibalas">' + sla + '</span>';
    return h;
  }

  function renderSessionsUI() {
    var sessions = state.sessions || [];
    if (state.sessionId > 0) {
      var stillExists = sessions.some(function (s) { return Number(s.id) === state.sessionId; });
      if (!stillExists) state.sessionId = 0;
    }

    var totalUnread = 0;
    var totalSla = 0;
    var onlineCnt = 0;
    var activeSess = null;

    sessions.forEach(function (s) {
      var sid = Number(s.id);
      totalUnread += Number(s.unread_total || 0);
      totalSla += Number(s.sla_overdue || 0);
      if (s.status === 'connected') onlineCnt++;
      if (sid === state.sessionId) activeSess = s;
    });

    var slaOpt = document.querySelector('#waFilterSelect option[value="sla_overdue"]');
    if (slaOpt) {
      slaOpt.textContent = totalSla > 0 ? ('Belum Dibalas > 5 mnt (' + totalSla + ')') : 'Belum Dibalas (> 5 mnt)';
    }

    var sig = String(state.sessionId) + '|' + sessions.map(function (s) {
      return [s.id, s.label || '', s.status || '', s.phone_number || '', s.session_type || '', s.unread_total || 0, s.sla_overdue || 0].join(':');
    }).join('|');
    if (sig === state.lastSessionsSig) return;
    state.lastSessionsSig = sig;

    if (!elDevTrigger || !elDevMenu) return;

    if (!sessions.length) {
      setDeviceMenuOpen(false);
      elDevTrigger.classList.remove('is-filtered');
      elDevTrigger.classList.add('is-static');
      elDevTrigger.innerHTML = '<span class="wa-dev-ico is-offline bg-body-secondary text-muted"><i class="bi bi-phone"></i></span>'
        + '<span class="wa-dev-info">'
        +   '<span class="wa-dev-title"><span class="wa-dev-title-txt">Belum ada perangkat</span></span>'
        +   '<span class="wa-dev-sub">Tautkan nomor WhatsApp terlebih dahulu</span>'
        + '</span>';
      elDevMenu.innerHTML = '';
      return;
    }

    if (sessions.length === 1) {
      setDeviceMenuOpen(false);
      var only = sessions[0];
      var onlyMeta = sessionTypeMeta(only.session_type);
      var onlySt = sessionStatusText(only.status);
      elDevTrigger.classList.remove('is-filtered');
      elDevTrigger.classList.add('is-static');
      elDevTrigger.innerHTML = renderDeviceIconHtml(onlyMeta, only.status)
        + '<span class="wa-dev-info">'
        +   '<span class="wa-dev-title"><span class="wa-dev-title-txt">' + esc(only.label) + '</span>'
        +     (only.session_type === 'bot_hermes' ? '<span class="wa-dev-tag">Bot</span>' : '')
        +   '</span>'
        +   '<span class="wa-dev-sub"><span class="' + onlySt.cls + '">' + esc(onlySt.label) + '</span>'
        +     (only.phone_number ? (' · ' + esc(only.phone_number)) : '')
        +   '</span>'
        + '</span>'
        + '<span class="wa-dev-right">' + renderDeviceBadgesHtml(Number(only.unread_total || 0), Number(only.sla_overdue || 0)) + '</span>';
      elDevMenu.innerHTML = '';
      return;
    }

    elDevTrigger.classList.remove('is-static');
    elDevTrigger.classList.toggle('is-filtered', Boolean(activeSess));

    if (!activeSess) {
      elDevTrigger.innerHTML = '<span class="wa-dev-ico type-all"><i class="bi bi-whatsapp"></i>'
        + '<span class="wa-dev-dot ' + (onlineCnt > 0 ? 'bg-success' : 'bg-danger') + '"></span></span>'
        + '<span class="wa-dev-info">'
        +   '<span class="wa-dev-title"><span class="wa-dev-title-txt">Semua Perangkat</span></span>'
        +   '<span class="wa-dev-sub">' + sessions.length + ' perangkat · ' + onlineCnt + ' terhubung</span>'
        + '</span>'
        + '<span class="wa-dev-right">'
        +   renderDeviceBadgesHtml(totalUnread, totalSla)
        +   '<i class="bi bi-chevron-down wa-dev-caret"></i>'
        + '</span>';
    } else {
      var actMeta = sessionTypeMeta(activeSess.session_type);
      var actSt = sessionStatusText(activeSess.status);
      var actUnr = Number(activeSess.unread_total || 0);
      var actSla = Number(activeSess.sla_overdue || 0);
      var otherHasUnread = totalUnread > actUnr;
      elDevTrigger.innerHTML = renderDeviceIconHtml(actMeta, activeSess.status)
        + '<span class="wa-dev-info">'
        +   '<span class="wa-dev-title"><span class="wa-dev-title-txt">' + esc(activeSess.label) + '</span>'
        +     (activeSess.session_type === 'bot_hermes' ? '<span class="wa-dev-tag">Bot</span>' : '')
        +   '</span>'
        +   '<span class="wa-dev-sub"><span class="' + actSt.cls + '">' + esc(actSt.label) + '</span>'
        +     (activeSess.phone_number ? (' · ' + esc(activeSess.phone_number)) : ' · Belum ditautkan')
        +   '</span>'
        + '</span>'
        + '<span class="wa-dev-right">'
        +   renderDeviceBadgesHtml(actUnr, actSla)
        +   (otherHasUnread ? '<span class="wa-dev-other-dot" title="Ada pesan belum dibaca di perangkat lain"></span>' : '')
        +   '<span role="button" tabindex="0" class="wa-dev-clear" data-clear-sid="1" title="Tampilkan semua perangkat"><i class="bi bi-x"></i></span>'
        +   '<i class="bi bi-chevron-down wa-dev-caret"></i>'
        + '</span>';
    }

    var menuHtml = '<div class="wa-dev-menu-hdr">'
      + '<span>Perangkat WhatsApp</span>'
      + '<span class="' + (onlineCnt > 0 ? 'text-success' : 'text-muted') + '">' + onlineCnt + '/' + sessions.length + ' online</span>'
      + '</div>'
      + '<div class="wa-dev-menu-list">'
      + '<button type="button" class="wa-dev-opt' + (state.sessionId === 0 ? ' active' : '') + '" data-sid="0" role="option" aria-selected="' + (state.sessionId === 0 ? 'true' : 'false') + '">'
      +   '<span class="wa-dev-ico type-all"><i class="bi bi-whatsapp"></i><span class="wa-dev-dot ' + (onlineCnt > 0 ? 'bg-success' : 'bg-danger') + '"></span></span>'
      +   '<span class="wa-dev-info">'
      +     '<span class="wa-dev-title"><span class="wa-dev-title-txt">Semua Perangkat</span></span>'
      +     '<span class="wa-dev-sub">Tampilkan chat dari ' + sessions.length + ' perangkat</span>'
      +   '</span>'
      +   '<span class="wa-dev-right">'
      +     renderDeviceBadgesHtml(totalUnread, totalSla)
      +     (state.sessionId === 0 ? '<i class="bi bi-check2 wa-dev-check"></i>' : '')
      +   '</span>'
      + '</button>'
      + '<div class="wa-dev-divider"></div>';

    sessions.forEach(function (s) {
      var sid = Number(s.id);
      var isAct = state.sessionId === sid;
      var meta = sessionTypeMeta(s.session_type);
      var st = sessionStatusText(s.status);
      var unr = Number(s.unread_total || 0);
      var sla = Number(s.sla_overdue || 0);
      menuHtml += '<button type="button" class="wa-dev-opt' + (isAct ? ' active' : '') + '" data-sid="' + sid + '" role="option" aria-selected="' + (isAct ? 'true' : 'false') + '">'
        + renderDeviceIconHtml(meta, s.status)
        + '<span class="wa-dev-info">'
        +   '<span class="wa-dev-title"><span class="wa-dev-title-txt">' + esc(s.label) + '</span>'
        +     (s.session_type === 'bot_hermes' ? '<span class="wa-dev-tag">Bot</span>' : '')
        +   '</span>'
        +   '<span class="wa-dev-sub"><span class="' + st.cls + '">' + esc(st.label) + '</span>'
        +     (s.phone_number ? (' · ' + esc(s.phone_number)) : ' · Belum ditautkan')
        +   '</span>'
        + '</span>'
        + '<span class="wa-dev-right">'
        +   renderDeviceBadgesHtml(unr, sla)
        +   (isAct ? '<i class="bi bi-check2 wa-dev-check"></i>' : '')
        + '</span>'
        + '</button>';
    });

    menuHtml += '</div>';
    if (CAN_MANAGE_WA) {
      menuHtml += '<a href="' + esc(APP + '/pages/wa/sessions.php') + '" class="wa-dev-menu-ftr"><i class="bi bi-qr-code"></i>Kelola Perangkat &amp; Scan QR</a>';
    }
    elDevMenu.innerHTML = menuHtml;
  }

  function renderConversations(convs) {
    state.conversations = Array.isArray(convs) ? convs : [];
    if (!convs.length) {
      elConvList.innerHTML = '<div class="text-center text-muted small py-5">Tidak ada percakapan cocok.</div>';
      return;
    }
    var html = '';
    convs.forEach(function (c) {
      var isAct = Number(c.id) === state.convId;
      var dispName = c.contact_name || c.phone || c.remote_jid;
      var avStyle = avatarPalette(dispName, Number(c.is_group) === 1);
      var avInit = avatarInitials(dispName, Number(c.is_group) === 1);
      var botIcon = c.session_type === 'bot_hermes' ? '<i class="bi bi-robot text-info me-1" title="Nomor Hermes"></i>' : '';
      var tagPill = '';
      if (c.tags) {
        var firstTag = String(c.tags).split(',').filter(Boolean)[0];
        if (firstTag) {
          tagPill = ' · <span class="text-warning-emphasis fw-semibold">' + esc(firstTag) + '</span>';
        }
      }
      var isPin = Number(c.is_pinned) === 1;
      var pinIcon = isPin ? '<i class="bi bi-pin-angle-fill text-warning me-1" title="Chat disematkan"></i>' : '';
      html += '<div class="wa-conv-item' + (isAct ? ' active' : '') + (isPin ? ' is-pinned' : '') + '" data-cid="' + c.id + '">'
        + '<div class="wa-conv-avatar" style="' + avStyle + '">' + esc(avInit) + '</div>'
        + '<div class="min-w-0 flex-grow-1">'
        +   '<div class="d-flex justify-content-between align-items-center gap-1">'
        +     '<div class="fw-semibold text-truncate" style="font-size:.84rem">' + pinIcon + botIcon + esc(dispName) + '</div>'
        +     '<span class="text-muted flex-shrink-0" style="font-size:.69rem">' + esc(fmtTime(c.last_message_at)) + '</span>'
        +   '</div>'
        +   '<div class="d-flex justify-content-between align-items-center gap-1 mt-1">'
        +     '<div class="text-muted text-truncate" style="font-size:.76rem">' + esc(c.last_message_preview || '') + '</div>'
        +     '<div class="d-flex align-items-center gap-1 flex-shrink-0">'
        +       (c.sla_overdue ? '<span class="badge text-bg-danger" style="font-size:.63rem">' + c.wait_minutes + 'm</span>' : '')
        +       (c.unread_count > 0 ? '<span class="badge rounded-pill text-bg-success" style="font-size:.66rem">' + c.unread_count + '</span>' : '')
        +     '</div>'
        +   '</div>'
        +   '<div class="text-muted text-truncate" style="font-size:.67rem;opacity:.85">'
        +     esc(c.session_label)
        +     (c.assigned_name ? (' · ' + esc(c.assigned_name)) : '')
        +     tagPill
        +     (c.viewing_name ? (' · <span class="text-info">Dilihat ' + esc(c.viewing_name) + '</span>') : '')
        +   '</div>'
        + '</div>'
        + '</div>';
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

  function buildCopyBtnHtml(msgId, bodyText) {
    if (!msgId || !String(bodyText || '').trim()) return '';
    return '<button type="button" class="btn btn-link btn-sm p-0 ms-2 text-decoration-none wa-btn-copy" data-mid="' + esc(String(msgId)) + '" title="Salin pesan" aria-label="Salin pesan"><i class="bi bi-copy"></i></button>';
  }

  function copyTextToClipboard(text) {
    var val = String(text || '');
    if (!val) return Promise.resolve(false);
    var fallbackCopy = function () {
      try {
        var ta = document.createElement('textarea');
        ta.value = val;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '0';
        ta.style.left = '-9999px';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        ta.setSelectionRange(0, val.length);
        var copied = false;
        try {
          copied = document.execCommand('copy');
        } catch (e) {
          copied = false;
        }
        document.body.removeChild(ta);
        return copied;
      } catch (e) {
        return false;
      }
    };
    if (window.isSecureContext && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      return navigator.clipboard.writeText(val).then(function () {
        return true;
      }).catch(function () {
        return fallbackCopy();
      });
    }
    return Promise.resolve(fallbackCopy());
  }

  function handleCopyMessageBtn(btn) {
    if (!btn) return;
    var mid = btn.getAttribute('data-mid') || '';
    var text = (mid && state.msgBodyMap && Object.prototype.hasOwnProperty.call(state.msgBodyMap, String(mid)))
      ? state.msgBodyMap[String(mid)]
      : '';
    if (!text) {
      var row = btn.closest ? btn.closest('.wa-bubble-row') : null;
      var bodyEl = row ? row.querySelector('.wa-msg-body') : null;
      text = bodyEl ? (bodyEl.innerText || bodyEl.textContent || '') : '';
    }
    if (!String(text || '').trim()) return;

    copyTextToClipboard(text).then(function (ok) {
      if (!ok) {
        showJumpToast('Gagal menyalin pesan', 2200);
        return;
      }
      clearTimeout(btn._copyTimer);
      btn.classList.add('is-copied');
      btn.innerHTML = '<i class="bi bi-check2"></i>';
      btn.setAttribute('title', 'Tersalin!');
      showJumpToast('Pesan disalin', 1800);
      btn._copyTimer = setTimeout(function () {
        btn.classList.remove('is-copied');
        btn.innerHTML = '<i class="bi bi-copy"></i>';
        btn.setAttribute('title', 'Salin pesan');
      }, 1600);
    });
  }

  function buildReplyBtnHtml(wamid, qtxt, qauthor) {
    if (!wamid) return '';
    return '<button type="button" class="btn btn-link btn-sm p-0 ms-2 text-decoration-none wa-btn-quote" data-wamid="' + esc(wamid) + '" data-qtxt="' + esc(qtxt || 'Pesan') + '" data-qauthor="' + esc(qauthor || '') + '" title="Balas pesan ini"><i class="bi bi-reply"></i></button>';
  }

  function buildReactBtnHtml(msgId, wamid) {
    if (!wamid || !CAN_REPLY_GLOBAL || (state.activeConv && Number(state.activeConv.can_reply || 0) === 0)) return '';
    return '<button type="button" class="btn btn-link btn-sm p-0 ms-2 text-muted text-decoration-none wa-btn-react" data-mid="' + msgId + '" data-wamid="' + esc(wamid) + '" title="Beri reaksi emoji"><i class="bi bi-emoji-smile"></i></button>';
  }

  function buildForwardBtnHtml(msgId) {
    if (!CAN_REPLY_GLOBAL) return '';
    return '<button type="button" class="btn btn-link btn-sm p-0 ms-2 text-muted text-decoration-none wa-btn-forward" data-mid="' + msgId + '" title="Teruskan pesan"><i class="bi bi-forward"></i></button>';
  }

  function renderReactionsBarHtml(msgId, reactions) {
    if (!Array.isArray(reactions) || !reactions.length) return '';
    var map = {};
    var order = [];
    reactions.forEach(function (r) {
      if (!r || !r.emoji) return;
      var em = String(r.emoji);
      if (!map[em]) {
        map[em] = { count: 0, mine: false, names: [] };
        order.push(em);
      }
      map[em].count++;
      if (r.from_me) map[em].mine = true;
      var nm = String(r.name || '').trim();
      if (nm && map[em].names.indexOf(nm) === -1) map[em].names.push(nm);
    });
    if (!order.length) return '';
    var out = '<div class="wa-react-bar">';
    order.forEach(function (em) {
      var info = map[em];
      var tip = info.names.length ? info.names.join(', ') : (info.mine ? 'Anda' : 'Reaksi');
      out += '<button type="button" class="wa-react-pill' + (info.mine ? ' mine' : '') + '" data-mid="' + msgId + '" data-emoji="' + esc(em) + '" title="' + esc(tip) + '">'
        + '<span>' + esc(em) + '</span>'
        + (info.count > 1 ? ('<span>' + info.count + '</span>') : '')
        + '</button>';
    });
    out += '</div>';
    return out;
  }

  function buildDeleteBtnHtml(msgId) {
    if (!CAN_REPLY_GLOBAL || (state.activeConv && state.activeConv.can_reply === 0)) return '';
    return '<button type="button" class="btn btn-link btn-sm p-0 ms-2 text-muted text-decoration-none wa-btn-delete" data-mid="' + msgId + '" title="Hapus pesan"><i class="bi bi-trash"></i></button>';
  }

  function extractCoordsFromMapUrl(url) {
    var s = String(url || '');
    var m = s.match(/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/)
      || s.match(/[?&](?:q|ll|query)=(-?\d+(?:\.\d+)?)[,%2C]+(-?\d+(?:\.\d+)?)/i)
      || s.match(/\/search\/(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/)
      || s.match(/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)(?:,(\d+(?:\.\d+)?)z)?/);
    if (!m) return null;
    var lat = parseFloat(m[1]);
    var lng = parseFloat(m[2]);
    if (!isFinite(lat) || !isFinite(lng) || lat < -85 || lat > 85 || lng < -180 || lng > 180) return null;
    var mz = s.match(/,(\d+(?:\.\d+)?)z/);
    var z = mz ? Math.round(parseFloat(mz[1])) : (m[3] ? Math.round(parseFloat(m[3])) : 15);
    z = Math.max(12, Math.min(16, z || 15));
    return { lat: lat, lng: lng, zoom: z };
  }

  function applyLocPreviewToCard(card, data) {
    if (!card || !data || !data.ok) return;
    card.removeAttribute('data-loc-hydrate');
    var wrap = card.querySelector('.wa-loc-map-wrap');
    if (wrap && data.img_url) {
      var existingImg = wrap.querySelector('.wa-loc-map-img');
      if (!existingImg) {
        wrap.innerHTML = '<img class="wa-loc-map-img" loading="lazy" alt="Preview Lokasi" src="' + esc(data.img_url) + '">'
          + '<span class="wa-loc-map-badge"><i class="bi bi-arrows-angle-expand me-1"></i>Lihat Peta</span>';
      }
      if (data.resolved_url) wrap.href = data.resolved_url;
    }
    var titleEl = card.querySelector('.wa-loc-title');
    if (titleEl && data.title && (!titleEl.getAttribute('data-has-custom-title') || titleEl.textContent.trim() === 'Lokasi Google Maps')) {
      titleEl.textContent = data.title;
    }
    var addrEl = card.querySelector('.wa-loc-addr');
    var addrTxt = String(data.address || data.area || data.coords_label || '').trim();
    if (addrEl && addrTxt) {
      addrEl.textContent = addrTxt;
      addrEl.title = addrTxt;
    }
    var openA = card.querySelector('.wa-btn-open-loc');
    if (openA && data.resolved_url) {
      openA.href = data.resolved_url;
    }
    if (data.address || data.title) {
      var copyText = [data.title && data.title !== 'Lokasi Google Maps' ? data.title : '', data.address || ''].filter(Boolean).join(' — ');
      var acts = card.querySelector('.wa-loc-actions');
      if (acts && copyText && !acts.querySelector('.wa-btn-copy-addr')) {
        var btnAddr = document.createElement('button');
        btnAddr.type = 'button';
        btnAddr.className = 'btn btn-sm btn-outline-success py-0 px-2 wa-btn-copy-addr';
        btnAddr.style.fontSize = '.72rem';
        btnAddr.setAttribute('data-loc-addr', copyText);
        btnAddr.innerHTML = '<i class="bi bi-geo-alt me-1"></i>Salin Alamat';
        acts.appendChild(btnAddr);
      }
    }
  }

  function hydrateLocCardsInDom() {
    if (!elMsgContainer) return;
    var cards = elMsgContainer.querySelectorAll('.wa-loc-card[data-loc-hydrate="1"]');
    if (!cards.length) return;
    cards.forEach(function (card) {
      var u = card.getAttribute('data-loc-url') || '';
      if (!u) return;
      var cached = state.mapPreviewCache[u];
      if (cached) {
        if (cached.ok) {
          applyLocPreviewToCard(card, cached);
        } else {
          card.removeAttribute('data-loc-hydrate');
        }
        return;
      }
      if (!state.mapPreviewInflight[u]) {
        state.mapPreviewInflight[u] = fetch(MAP_PREVIEW_URL + '?url=' + encodeURIComponent(u))
          .then(function (r) { return r.json(); })
          .then(function (d) {
            state.mapPreviewCache[u] = d && d.ok ? d : { ok: false };
            delete state.mapPreviewInflight[u];
            return state.mapPreviewCache[u];
          })
          .catch(function () {
            delete state.mapPreviewInflight[u];
            return { ok: false };
          });
      }
      state.mapPreviewInflight[u].then(function (res) {
        if (res && res.ok) {
          applyLocPreviewToCard(card, res);
        } else {
          card.removeAttribute('data-loc-hydrate');
          var addrEl = card.querySelector('.wa-loc-addr');
          if (addrEl && addrEl.getAttribute('data-loading') === '1') {
            addrEl.textContent = u;
          }
          var wrap = card.querySelector('.wa-loc-map-wrap');
          if (wrap && !wrap.querySelector('.wa-loc-map-img')) {
            wrap.classList.add('d-none');
          }
        }
      });
    });
  }

  function buildLocCardHtml(url, label) {
    var cleanUrl = String(url || '').trim();
    if (!cleanUrl) return '';
    var titleTxt = String(label || '').trim() || 'Lokasi Google Maps';
    var hasCustomTitle = Boolean(label && String(label).trim() && String(label).trim() !== 'Lokasi Google Maps');
    var coords = extractCoordsFromMapUrl(cleanUrl);
    var mapInner = '';
    if (coords) {
      var imgSrc = MAP_PREVIEW_URL
        + '?mode=img&lat=' + encodeURIComponent(coords.lat.toFixed(6))
        + '&lng=' + encodeURIComponent(coords.lng.toFixed(6))
        + '&z=' + encodeURIComponent(String(coords.zoom));
      mapInner = '<img class="wa-loc-map-img" loading="lazy" alt="Preview Peta Lokasi" src="' + esc(imgSrc) + '">'
        + '<span class="wa-loc-map-badge"><i class="bi bi-arrows-angle-expand me-1"></i>Lihat Peta</span>';
    } else {
      mapInner = '<div class="wa-loc-map-placeholder"><i class="bi bi-map fs-5"></i><span>Memuat preview peta...</span></div>';
    }
    var subTxt = coords ? (coords.lat.toFixed(5) + ', ' + coords.lng.toFixed(5) + ' · Memuat alamat...') : 'Mengurai tautan Google Maps...';
    return '<div class="wa-loc-card" data-loc-hydrate="1" data-loc-url="' + esc(cleanUrl) + '">'
      + '<a href="' + esc(cleanUrl) + '" target="_blank" rel="noopener noreferrer" class="wa-loc-map-wrap" title="Buka di Google Maps">' + mapInner + '</a>'
      + '<div class="wa-loc-body">'
      +   '<div class="d-flex align-items-start gap-2">'
      +     '<span class="rounded-circle bg-danger-subtle text-danger d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:26px;height:26px"><i class="bi bi-geo-alt-fill" style="font-size:.82rem"></i></span>'
      +     '<div class="min-w-0 flex-grow-1">'
      +       '<div class="wa-loc-title"' + (hasCustomTitle ? ' data-has-custom-title="1"' : '') + '>' + esc(titleTxt) + '</div>'
      +       '<div class="wa-loc-addr" data-loading="1">' + esc(subTxt) + '</div>'
      +     '</div>'
      +   '</div>'
      +   '<div class="d-flex flex-wrap gap-1 mt-2 wa-loc-actions">'
      +     '<a href="' + esc(cleanUrl) + '" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary py-0 px-2 wa-btn-open-loc" style="font-size:.72rem"><i class="bi bi-map me-1"></i>Buka Maps</a>'
      +     '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 wa-btn-copy-loc" data-loc-url="' + esc(cleanUrl) + '" style="font-size:.72rem"><i class="bi bi-copy me-1"></i>Salin Link</button>'
      +   '</div>'
      + '</div>'
      + '</div>';
  }

  function isWaTravelFormText(raw) {
    var txt = String(raw || '');
    if (!txt || txt.length < 35) return false;
    if (/form\s+pemesanan/i.test(txt) || /tiket\s+travel/i.test(txt)) return true;
    var hits = 0;
    if (/(?:nama|pemesan|penumpang)\s*:/i.test(txt)) hits++;
    if (/(?:no\.?\s*(?:hp|wa)|whatsapp|hp)\s*:/i.test(txt)) hits++;
    if (/(?:jemput|penjemputan|asal)\s*:/i.test(txt)) hits++;
    if (/(?:tujuan|antar|pengantaran)\s*:/i.test(txt)) hits++;
    if (/(?:tanggal|tgl)\s*:/i.test(txt)) hits++;
    return hits >= 3;
  }

  function openWaLightbox(url, title) {
    if (!elLightboxModalEl || !elLightboxImg || !url) return;
    elLightboxImg.src = url;
    if (elLightboxTitle) elLightboxTitle.textContent = title || 'Pratinjau Gambar';
    if (elLightboxOpen) elLightboxOpen.href = url;
    if (elLightboxDl) elLightboxDl.href = url;
    if (window.bootstrap) {
      window.bootstrap.Modal.getOrCreateInstance(elLightboxModalEl).show();
    }
  }

  function markBubbleRevoked(msgId) {
    if (!msgId || !elMsgContainer) return;
    var row = elMsgContainer.querySelector('[data-mid="' + msgId + '"]');
    if (!row || row.getAttribute('data-deleted') === '1') return;
    row.setAttribute('data-deleted', '1');
    row.setAttribute('data-type', 'deleted');
    var bubble = row.querySelector('.wa-bubble');
    if (!bubble) return;
    bubble.querySelectorAll('.wa-quote-box, .wa-msg-body, .wa-revoked-body, .mb-1, audio, video').forEach(function (el) {
      el.remove();
    });
    var footer = bubble.querySelector('.d-flex.justify-content-end');
    var placeholder = '<div class="small text-muted fst-italic wa-revoked-body"><i class="bi bi-slash-circle me-1"></i>Pesan ini telah dihapus</div>';
    if (footer) {
      footer.insertAdjacentHTML('beforebegin', placeholder);
      var cSlot = footer.querySelector('.wa-copy-slot');
      if (cSlot) cSlot.innerHTML = '';
      var rSlot = footer.querySelector('.wa-reply-slot');
      if (rSlot) rSlot.innerHTML = '';
      var rbSlot = footer.querySelector('.wa-react-btn-slot');
      if (rbSlot) rbSlot.innerHTML = '';
      var fSlot = footer.querySelector('.wa-fwd-slot');
      if (fSlot) fSlot.innerHTML = '';
    }
    var reactSlot = bubble.querySelector('.wa-react-slot');
    if (reactSlot) reactSlot.innerHTML = '';
    if (state.msgBodyMap) delete state.msgBodyMap[String(msgId)];
    var errSlot = bubble.querySelector('.wa-err-slot');
    if (errSlot) errSlot.innerHTML = '';
  }

  function hydrateBubbleWamid(msgId, wamid) {
    var cleanWamid = String(wamid || '').trim();
    if (!msgId || !cleanWamid || !elMsgContainer) return;
    var row = elMsgContainer.querySelector('[data-mid="' + msgId + '"]');
    if (!row) return;
    if (!row.getAttribute('data-wamid')) {
      row.setAttribute('data-wamid', cleanWamid);
    }
    var slot = row.querySelector('.wa-reply-slot');
    if (slot && !slot.querySelector('.wa-btn-quote') && !row.classList.contains('note')) {
      slot.innerHTML = buildReplyBtnHtml(cleanWamid, row.getAttribute('data-qtxt') || 'Pesan', row.getAttribute('data-qauthor') || 'Anda');
    }
    var rBtnSlot = row.querySelector('.wa-react-btn-slot');
    if (rBtnSlot && !rBtnSlot.querySelector('.wa-btn-react') && !row.classList.contains('note') && row.getAttribute('data-deleted') !== '1') {
      rBtnSlot.innerHTML = buildReactBtnHtml(msgId, cleanWamid);
    }
  }

  function renderBubbleHtml(m) {
    var isDeleted = m.msg_type === 'deleted';
    var rowCls = m.msg_type === 'note' ? 'note' : (m.direction === 'out' ? 'out' : 'in');
    var partHtml = '';
    if (!isDeleted && m.direction === 'in' && m.participant_name) {
      partHtml = '<div class="fw-semibold text-primary mb-1" style="font-size:.73rem">' + esc(m.participant_name) + '</div>';
    }
    var quoteHtml = '';
    if (!isDeleted && (m.quoted_body || m.quoted_wa_msg_id)) {
      var qLabel = String(m.quoted_body || 'Pesan dibalas').replace(/\s+/g, ' ').trim() || 'Pesan dibalas';
      var qJumpAttr = m.quoted_wa_msg_id
        ? (' wa-quote-jump" data-jump-wamid="' + esc(m.quoted_wa_msg_id) + '" role="button" tabindex="0" title="Klik untuk menuju pesan yang dibalas"')
        : '"';
      quoteHtml = '<div class="wa-quote-box' + qJumpAttr + '><i class="bi bi-reply-fill opacity-75 flex-shrink-0" style="margin-top:2px"></i><div class="wa-quote-box-txt">' + esc(qLabel) + '</div></div>';
    }
    var mediaHtml = '';
    if (!isDeleted && m.media_url) {
      if (m.msg_type === 'image' || m.msg_type === 'sticker') {
        mediaHtml = '<div class="mb-1"><a href="' + esc(m.media_url) + '" class="wa-img-zoom" data-wa-zoom-url="' + esc(m.media_url) + '" data-wa-zoom-title="' + esc(m.media_name || 'Foto WhatsApp') + '"><img src="' + esc(m.media_url) + '" alt="Media" class="rounded img-fluid" style="max-height:240px"></a></div>';
      } else if (m.msg_type === 'audio') {
        mediaHtml = '<audio controls class="mb-1" style="max-width:250px"><source src="' + esc(m.media_url) + '"></audio>';
      } else if (m.msg_type === 'video') {
        mediaHtml = '<video controls class="mb-1 rounded" style="max-width:260px;max-height:220px"><source src="' + esc(m.media_url) + '"></video>';
      } else {
        mediaHtml = '<div class="mb-1"><a href="' + esc(m.media_url) + '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary py-0 px-2"><i class="bi bi-file-earmark-arrow-down me-1"></i>' + esc(m.media_name || 'Unduh Dokumen') + '</a></div>';
      }
    } else if (!isDeleted && ['image', 'video', 'document', 'audio', 'sticker'].indexOf(m.msg_type) !== -1) {
      var phMap = {
        image: ['bi-image', '[Foto]'],
        video: ['bi-camera-video', '[Video]'],
        document: ['bi-file-earmark-text', m.media_name ? ('[Dokumen: ' + m.media_name + ']') : '[Dokumen]'],
        audio: ['bi-mic', '[Pesan Suara]'],
        sticker: ['bi-emoji-smile', '[Stiker]']
      };
      var ph = phMap[m.msg_type] || ['bi-paperclip', '[' + m.msg_type + ']'];
      mediaHtml = '<div class="small text-muted fst-italic mb-1"><i class="bi ' + ph[0] + ' me-1"></i>' + esc(ph[1]) + '</div>';
    }
    var qPreviewTxt = isDeleted
      ? 'Pesan ini telah dihapus'
      : (m.body || (m.media_name ? ('[' + m.msg_type + '] ' + m.media_name) : ('[' + m.msg_type + ']'))).replace(/\s+/g, ' ').trim().slice(0, 120);
    var qAuthor = m.direction === 'out'
      ? 'Anda'
      : (m.participant_name || (state.activeConv && (state.activeConv.contact_name || state.activeConv.phone)) || 'Pelanggan');
    var hasCopyText = !isDeleted && m.body && String(m.body).trim() !== '';
    if (hasCopyText) {
      state.msgBodyMap[String(m.id)] = String(m.body);
    } else if (state.msgBodyMap) {
      delete state.msgBodyMap[String(m.id)];
    }
    var copySlotHtml = hasCopyText
      ? ('<span class="wa-copy-slot">' + buildCopyBtnHtml(m.id, m.body) + '</span>')
      : '';
    var reactSlotHtml = (!isDeleted && m.msg_type !== 'note')
      ? ('<span class="wa-react-btn-slot">' + buildReactBtnHtml(m.id, m.wa_message_id || '') + '</span>')
      : '';
    var fwdSlotHtml = (!isDeleted && m.msg_type !== 'note')
      ? ('<span class="wa-fwd-slot">' + buildForwardBtnHtml(m.id) + '</span>')
      : '';
    var replySlotHtml = (!isDeleted && m.msg_type !== 'note')
      ? ('<span class="wa-reply-slot">' + buildReplyBtnHtml(m.wa_message_id || '', qPreviewTxt, qAuthor) + '</span>')
      : '';
    var delBtnHtml = buildDeleteBtnHtml(m.id);
    var reactBarHtml = !isDeleted ? renderReactionsBarHtml(m.id, m.reactions || []) : '';

    var bodyHtml = '';
    if (isDeleted) {
      bodyHtml = '<div class="small text-muted fst-italic wa-revoked-body"><i class="bi bi-slash-circle me-1"></i>Pesan ini telah dihapus</div>';
    } else if (m.body) {
      if (m.msg_type === 'location') {
        var mUrl = String(m.body).match(/https?:\/\/(?:maps\.google\.com|www\.google\.com\/maps|maps\.app\.goo\.gl|goo\.gl\/maps)[^\s<>"']+/i);
        if (mUrl) {
          var labelTxt = String(m.body).replace(mUrl[0], '').replace(/[—\-]\s*$/, '').trim();
          bodyHtml = buildLocCardHtml(mUrl[0], labelTxt);
        } else {
          bodyHtml = '<div class="wa-msg-body">' + formatWaText(m.body, { isNote: m.msg_type === 'note' }) + '</div>';
        }
      } else {
        bodyHtml = '<div class="wa-msg-body">' + formatWaText(m.body, { isNote: m.msg_type === 'note' }) + '</div>';
        var txtMapMatch = String(m.body).match(/https?:\/\/(?:maps\.google\.com|www\.google\.com\/maps|maps\.app\.goo\.gl|goo\.gl\/maps)[^\s<>"']+/i);
        if (txtMapMatch) {
          bodyHtml += buildLocCardHtml(txtMapMatch[0], 'Lokasi Google Maps');
        }
      }
      if (CAN_TRAVEL_FORM && m.msg_type !== 'note' && isWaTravelFormText(m.body)) {
        bodyHtml += '<div class="mt-1"><button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 wa-btn-import-form" data-mid="' + m.id + '" style="font-size:.73rem"><i class="bi bi-calendar-plus me-1"></i>Simpan ke Booking Travel</button></div>';
      }
    }

    var wamidAttr = m.wa_message_id ? (' data-wamid="' + esc(m.wa_message_id) + '"') : '';
    var delAttr = isDeleted ? ' data-deleted="1"' : '';
    return '<div class="wa-bubble-row ' + rowCls + '" data-mid="' + m.id + '"' + wamidAttr + delAttr + ' data-dir="' + esc(m.direction || 'in') + '" data-type="' + esc(m.msg_type || 'text') + '" data-day="' + esc(msgDayKey(m.wa_timestamp)) + '" data-qtxt="' + esc(qPreviewTxt) + '" data-qauthor="' + esc(qAuthor) + '">'
      + '<div class="wa-bubble ' + rowCls + '">'
      + partHtml + quoteHtml + mediaHtml
      + bodyHtml
      + '<div class="d-flex justify-content-end align-items-center mt-1" style="font-size:.67rem;opacity:.85">'
      + senderBadge(m)
      + '<span>' + esc(fmtTime(m.wa_timestamp)) + '</span>'
      + '<span class="wa-ack-slot">' + (!isDeleted && m.direction === 'out' && m.msg_type !== 'note' ? ackIcon(m.ack_status) : '') + '</span>'
      + copySlotHtml
      + reactSlotHtml
      + fwdSlotHtml
      + replySlotHtml
      + delBtnHtml
      + '</div>'
      + '<div class="wa-react-slot">' + reactBarHtml + '</div>'
      + '<div class="wa-err-slot">' + (!isDeleted && m.error_msg ? '<div class="text-danger small mt-1">' + esc(m.error_msg) + '</div>' : '') + '</div>'
      + '</div></div>';
  }

  function showJumpToast(text, autoHideMs) {
    if (!elJumpToast) return;
    clearTimeout(state.jumpToastTimer);
    if (!text) {
      elJumpToast.classList.add('d-none');
      elJumpToast.textContent = '';
      return;
    }
    elJumpToast.textContent = text;
    elJumpToast.classList.remove('d-none');
    if (autoHideMs && autoHideMs > 0) {
      state.jumpToastTimer = setTimeout(function () {
        elJumpToast.classList.add('d-none');
      }, autoHideMs);
    }
  }

  function findBubbleByWamid(wamid) {
    if (!wamid || !elMsgContainer) return null;
    var rows = elMsgContainer.querySelectorAll('.wa-bubble-row[data-wamid]');
    for (var i = 0; i < rows.length; i++) {
      if (rows[i].getAttribute('data-wamid') === wamid) return rows[i];
    }
    return null;
  }

  function scrollAndHighlightBubble(row) {
    if (!row) return;
    row.scrollIntoView({ behavior: 'smooth', block: 'center' });
    var bubble = row.querySelector('.wa-bubble') || row;
    bubble.classList.remove('wa-jump-highlight');
    void bubble.offsetWidth;
    bubble.classList.add('wa-jump-highlight');
    clearTimeout(bubble._jumpHighlightTimer);
    bubble._jumpHighlightTimer = setTimeout(function () {
      bubble.classList.remove('wa-jump-highlight');
    }, 1800);
  }

  function jumpToWaMessage(wamid) {
    var targetId = String(wamid || '').trim();
    if (!targetId) return;
    var direct = findBubbleByWamid(targetId);
    if (direct) {
      showJumpToast('');
      scrollAndHighlightBubble(direct);
      return;
    }
    if (!state.hasOlder) {
      showJumpToast('Pesan asli tidak ditemukan di riwayat Inbox ini.', 2800);
      return;
    }
    var startConvId = state.convId;
    var tries = 0;
    showJumpToast('Mencari pesan yang dibalas...');
    function step() {
      if (state.convId !== startConvId) {
        showJumpToast('');
        return;
      }
      var found = findBubbleByWamid(targetId);
      if (found) {
        showJumpToast('');
        scrollAndHighlightBubble(found);
        return;
      }
      if (!state.hasOlder || tries >= 6) {
        showJumpToast('Pesan asli belum tersimpan di riwayat Inbox ini.', 2800);
        return;
      }
      tries++;
      loadOlderMessagesBatch().then(function (loaded) {
        if (!loaded && state.convId === startConvId && !findBubbleByWamid(targetId)) {
          showJumpToast('Pesan asli belum tersimpan di riwayat Inbox ini.', 2800);
          return;
        }
        step();
      });
    }
    step();
  }

  function jumpToMessageId(msgId) {
    var targetMid = Number(msgId || 0);
    if (!targetMid || !elMsgContainer) return;
    var direct = elMsgContainer.querySelector('.wa-bubble-row[data-mid="' + targetMid + '"]');
    if (direct) {
      showJumpToast('');
      scrollAndHighlightBubble(direct);
      return;
    }
    if (!state.hasOlder) {
      showJumpToast('Pesan hasil pencarian tidak ditemukan di riwayat Inbox.', 2600);
      return;
    }
    var startConvId = state.convId;
    var tries = 0;
    showJumpToast('Memuat pesan lebih lama...');
    function step() {
      if (state.convId !== startConvId) {
        showJumpToast('');
        return;
      }
      var found = elMsgContainer.querySelector('.wa-bubble-row[data-mid="' + targetMid + '"]');
      if (found) {
        showJumpToast('');
        scrollAndHighlightBubble(found);
        return;
      }
      if (!state.hasOlder || tries >= 6) {
        showJumpToast('Pesan belum termuat di tampilan saat ini.', 2600);
        return;
      }
      tries++;
      loadOlderMessagesBatch().then(function (loaded) {
        if (!loaded && state.convId === startConvId && !elMsgContainer.querySelector('.wa-bubble-row[data-mid="' + targetMid + '"]')) {
          showJumpToast('Pesan belum termuat di tampilan saat ini.', 2600);
          return;
        }
        step();
      });
    }
    step();
  }

  function activateReplyFromBtn(b) {
    if (!b) return;
    state.quotedWamid = b.getAttribute('data-wamid') || '';
    var qAuthor = b.getAttribute('data-qauthor') || '';
    var qTxt = String(b.getAttribute('data-qtxt') || 'Pesan').replace(/\s+/g, ' ').trim() || 'Pesan';
    elQuoteText.textContent = qAuthor ? (qAuthor + ': ' + qTxt) : qTxt;
    elQuoteBar.setAttribute('data-jump-wamid', state.quotedWamid);
    elQuoteBar.classList.remove('d-none');
    elMsgInput.focus();
  }

  elMsgContainer.addEventListener('click', function (ev) {
    var zoomEl = ev.target && ev.target.closest ? ev.target.closest('.wa-img-zoom') : null;
    if (zoomEl) {
      ev.preventDefault();
      openWaLightbox(zoomEl.getAttribute('data-wa-zoom-url') || zoomEl.getAttribute('href') || '', zoomEl.getAttribute('data-wa-zoom-title') || '');
      return;
    }
    var addrBtn = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-copy-addr') : null;
    if (addrBtn) {
      var addrStr = addrBtn.getAttribute('data-loc-addr') || '';
      if (addrStr) {
        copyTextToClipboard(addrStr).then(function (ok) {
          showJumpToast(ok ? 'Alamat lokasi tersalin ke clipboard.' : 'Gagal menyalin alamat.', 2000);
        });
      }
      return;
    }
    var locBtn = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-copy-loc') : null;
    if (locBtn) {
      var locUrl = locBtn.getAttribute('data-loc-url') || '';
      if (locUrl) {
        copyTextToClipboard(locUrl).then(function (ok) {
          showJumpToast(ok ? 'Link lokasi tersalin ke clipboard.' : 'Gagal menyalin link lokasi.', 2000);
        });
      }
      return;
    }
    var impBtn = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-import-form') : null;
    if (impBtn) {
      openImportFormModal(Number(impBtn.getAttribute('data-mid') || 0));
      return;
    }
    var copyBtn = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-copy') : null;
    if (copyBtn) {
      handleCopyMessageBtn(copyBtn);
      return;
    }
    var b = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-quote') : null;
    if (b) {
      activateReplyFromBtn(b);
      return;
    }
    var qBox = ev.target && ev.target.closest ? ev.target.closest('.wa-quote-jump') : null;
    if (qBox) {
      jumpToWaMessage(qBox.getAttribute('data-jump-wamid') || '');
    }
  });
  elMsgContainer.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' && ev.key !== ' ') return;
    var qBox = ev.target && ev.target.closest ? ev.target.closest('.wa-quote-jump') : null;
    if (!qBox) return;
    ev.preventDefault();
    jumpToWaMessage(qBox.getAttribute('data-jump-wamid') || '');
  });
  function canMentionInComposer() {
    if (state.isNoteMode) return true;
    return Boolean(state.activeConv && Number(state.activeConv.is_group) === 1);
  }

  function syncMentionButtonVisibility() {
    if (elMentionBtn) {
      elMentionBtn.classList.toggle('d-none', !canMentionInComposer());
    }
    if (elAiFollowupBtn) {
      var canAiFu = Boolean(state.activeConv && Number(state.activeConv.is_group) !== 1 && !state.isNoteMode && CAN_REPLY_GLOBAL && Number(state.activeConv.can_reply || 0) === 1);
      elAiFollowupBtn.classList.toggle('d-none', !canAiFu);
    }
  }

  function setParticipantList(list) {
    state.groupParticipants = Array.isArray(list) ? list : [];
    var map = {};
    state.groupParticipants.forEach(function (p) {
      var nm = String(p.name || p.phone || p.token || '').trim();
      if (!nm) return;
      if (p.token) map[String(p.token)] = nm;
      if (p.phone) map[String(p.phone)] = nm;
    });
    state.participantNameByToken = map;
    refreshMentionLabelsInDom();
  }

  function refreshMentionLabelsInDom() {
    if (!elMsgContainer || !state.participantNameByToken) return;
    elMsgContainer.querySelectorAll('.wa-mention-pill[data-mention-token]').forEach(function (sp) {
      var tok = sp.getAttribute('data-mention-token') || '';
      if (tok && state.participantNameByToken[tok]) {
        sp.textContent = '@' + state.participantNameByToken[tok];
      }
    });
  }

  function loadGroupParticipants(convId, isGroup) {
    if (!convId || !isGroup) {
      setParticipantList([]);
      return Promise.resolve([]);
    }
    var cached = state.participantsCache && state.participantsCache[String(convId)];
    if (cached && (Date.now() - cached.ts) < 3 * 60 * 1000) {
      if (state.convId === convId) setParticipantList(cached.list);
      return Promise.resolve(cached.list);
    }
    return fetch(PARTICIPANTS_URL + '?conv_id=' + encodeURIComponent(String(convId)))
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var list = (d && d.ok && Array.isArray(d.participants)) ? d.participants : [];
        if (state.participantsCache) {
          state.participantsCache[String(convId)] = { list: list, ts: Date.now() };
        }
        if (state.convId === convId) {
          setParticipantList(list);
          if (state.mentionTrigger) openMentionPop(state.mentionTrigger);
        }
        return list;
      })
      .catch(function () {
        if (state.convId === convId) setParticipantList([]);
        return [];
      });
  }

  function renderMentionChips() {
    if (!elMentionChips) return;
    var txt = elMsgInput ? elMsgInput.value : '';
    state.pendingMentions = (state.pendingMentions || []).filter(function (m) {
      return m && m.display && txt.indexOf('@' + m.display) !== -1;
    });
    if (!state.pendingMentions.length) {
      elMentionChips.innerHTML = '';
      elMentionChips.classList.add('d-none');
      return;
    }
    var h = '<span class="text-muted" style="font-size:.7rem"><i class="bi bi-at"></i>Tag:</span>';
    state.pendingMentions.forEach(function (m, idx) {
      h += '<span class="wa-mention-chip">@' + esc(m.display)
        + '<button type="button" class="btn-close wa-mention-chip-rm" style="font-size:.48rem" data-idx="' + idx + '" aria-label="Hapus tag"></button>'
        + '</span>';
    });
    elMentionChips.innerHTML = h;
    elMentionChips.classList.remove('d-none');
  }

  function closeMentionPop() {
    state.mentionTrigger = null;
    state.mentionCandidates = [];
    state.mentionActiveIdx = 0;
    if (elMentionPop) {
      elMentionPop.classList.add('d-none');
      elMentionPop.innerHTML = '';
    }
  }

  function detectMentionTrigger() {
    if (!elMsgInput || !canMentionInComposer()) return null;
    var pos = elMsgInput.selectionStart != null ? elMsgInput.selectionStart : elMsgInput.value.length;
    var before = elMsgInput.value.slice(0, pos);
    var m = before.match(/(?:^|[\s(])@([^\s@]{0,30})$/);
    if (!m) return null;
    var atPos = before.lastIndexOf('@' + m[1]);
    if (atPos < 0) return null;
    return { start: atPos, end: pos, query: m[1] };
  }

  function buildMentionCandidates(query) {
    var q = String(query || '').toLowerCase();
    var cands = [];
    if (state.isNoteMode) {
      (state.agents || []).forEach(function (a) {
        var nm = String(a.full_name || '').trim();
        if (!nm) return;
        if (!q || nm.toLowerCase().indexOf(q) !== -1) {
          cands.push({
            kind: 'agent',
            display: nm,
            sub: 'Tim Internal CS',
            initials: avatarInitials(nm, false),
            pal: avatarPalette(nm, false),
            isAll: false,
            jid: ''
          });
        }
      });
      return cands.slice(0, 20);
    }

    var activeMembers = (state.groupParticipants || []).filter(function (p) { return !p.is_self && p.jid; });
    if (activeMembers.length >= 2 && (!q || 'semua anggota all everyone'.indexOf(q) !== -1)) {
      cands.push({
        kind: 'all',
        display: 'Semua',
        title: 'Semua Anggota (' + activeMembers.length + ')',
        sub: 'Tag seluruh anggota grup sekaligus',
        initials: 'ALL',
        pal: 'background:rgba(13,110,253,.14);color:#0d6efd',
        isAll: true,
        jids: activeMembers.map(function (p) { return p.jid; })
      });
    }
    activeMembers.forEach(function (p) {
      var nm = String(p.name || p.phone || p.token || '').trim();
      var ph = String(p.phone || '').trim();
      var role = String(p.role || '').trim();
      var hay = (nm + ' ' + ph + ' ' + role).toLowerCase();
      if (!q || hay.indexOf(q) !== -1) {
        cands.push({
          kind: 'wa',
          display: nm,
          sub: ph && ph !== nm ? ('+' + ph + (role ? ' · ' + role : '')) : (role || (p.jid.endsWith('@lid') ? 'Anggota Grup' : ('+' + (p.token || '')))),
          initials: avatarInitials(nm, false),
          pal: avatarPalette(nm, false),
          isAll: false,
          jid: p.jid,
          token: p.token || ph
        });
      }
    });
    return cands.slice(0, 25);
  }

  function renderMentionPopList() {
    if (!elMentionPop) return;
    var cands = state.mentionCandidates || [];
    if (!cands.length) {
      elMentionPop.innerHTML = '<div class="px-3 py-2 small text-muted">'
        + (state.isNoteMode ? 'Tidak ada admin/CS cocok.' : 'Belum ada anggota grup cocok (atau nomor grup belum terhubung).')
        + '</div>';
      elMentionPop.classList.remove('d-none');
      return;
    }
    if (state.mentionActiveIdx >= cands.length) state.mentionActiveIdx = 0;
    if (state.mentionActiveIdx < 0) state.mentionActiveIdx = cands.length - 1;

    var hdr = '<div class="px-3 py-1 border-bottom bg-body-tertiary text-muted fw-semibold d-flex justify-content-between" style="font-size:.7rem">'
      + '<span><i class="bi bi-at me-1"></i>' + (state.isNoteMode ? 'Tag Tim Internal (Catatan)' : 'Tag Anggota Grup WhatsApp') + '</span>'
      + '<span>&uarr;&darr; Enter</span></div>';
    var rows = '';
    cands.forEach(function (c, idx) {
      var actCls = idx === state.mentionActiveIdx ? ' active' : '';
      rows += '<button type="button" class="btn btn-sm w-100 text-start border-bottom rounded-0 py-2 px-3 d-flex align-items-center gap-2 wa-mention-item' + actCls + '" data-midx="' + idx + '" role="option">'
        + '<span class="wa-mention-av" style="' + c.pal + '">' + esc(c.initials) + '</span>'
        + '<span class="min-w-0 flex-grow-1">'
        +   '<div class="fw-semibold text-truncate">' + esc(c.title || c.display) + '</div>'
        +   '<div class="text-muted text-truncate" style="font-size:.72rem">' + esc(c.sub || '') + '</div>'
        + '</span>'
        + '</button>';
    });
    elMentionPop.innerHTML = hdr + rows;
    elMentionPop.classList.remove('d-none');
  }

  function openMentionPop(trigger) {
    if (!elMentionPop || !trigger) return;
    if (elQuickPop) elQuickPop.classList.add('d-none');
    state.mentionTrigger = trigger;
    state.mentionCandidates = buildMentionCandidates(trigger.query);
    state.mentionActiveIdx = 0;
    renderMentionPopList();
  }

  function pickMentionCandidate(cand) {
    if (!cand || !elMsgInput) return;
    var trg = state.mentionTrigger || detectMentionTrigger() || { start: elMsgInput.value.length, end: elMsgInput.value.length };
    var val = elMsgInput.value;
    var insertTxt = '@' + cand.display + ' ';
    var nextVal = val.slice(0, trg.start) + insertTxt + val.slice(trg.end);
    elMsgInput.value = nextVal;
    var newPos = trg.start + insertTxt.length;
    elMsgInput.setSelectionRange(newPos, newPos);

    if (!state.isNoteMode) {
      var exists = state.pendingMentions.some(function (m) {
        return m.display === cand.display && ((m.all && cand.isAll) || (m.jid && m.jid === cand.jid));
      });
      if (!exists) {
        state.pendingMentions.push({
          display: cand.display,
          all: Boolean(cand.isAll),
          jid: cand.jid || '',
          token: cand.token || '',
          jids: Array.isArray(cand.jids) ? cand.jids : []
        });
      }
      renderMentionChips();
    }
    closeMentionPop();
    elMsgInput.style.height = 'auto';
    elMsgInput.style.height = Math.min(elMsgInput.scrollHeight, 110) + 'px';
    elMsgInput.focus();
  }

  function buildOutgoingWirePayload(rawTxt) {
    var wire = String(rawTxt || '');
    var mentionJids = [];
    var seen = {};
    var addJid = function (jid) {
      if (!jid || seen[jid]) return;
      seen[jid] = true;
      mentionJids.push(jid);
    };

    if (!state.isNoteMode) {
      var sorted = (state.pendingMentions || []).slice().sort(function (a, b) {
        return String(b.display || '').length - String(a.display || '').length;
      });
      sorted.forEach(function (m) {
        if (!m || !m.display) return;
        var needle = '@' + m.display;
        if (wire.indexOf(needle) === -1) return;
        if (m.all && Array.isArray(m.jids)) {
          m.jids.forEach(addJid);
        } else if (m.jid && m.token) {
          wire = wire.split(needle).join('@' + m.token);
          addJid(m.jid);
        }
      });

      // Dukungan jika user mengetik manual @62812... atau @lid
      var rawRx = /(?:^|[\s(>\[])@(\d{8,20})(?=$|[\s.,!?:;)\]<])/g;
      var match;
      while ((match = rawRx.exec(wire)) !== null) {
        var tok = match[1];
        (state.groupParticipants || []).forEach(function (p) {
          if (p && !p.is_self && p.jid && (p.token === tok || p.phone === tok)) {
            addJid(p.jid);
          }
        });
      }
    }
    return { body: wire, mentions: mentionJids };
  }

  function defaultAiFormObj() {
    var ac = state.activeConv || {};
    var isGrp = Number(ac.is_group || 0) === 1;
    return {
      label: '',
      service_type: 'travel',
      customer_name: !isGrp ? String(ac.contact_name || '') : String(ac.contact_name || ''),
      phone: !isGrp ? String(ac.phone || '') : '',
      route_or_package: '',
      travel_date: '',
      departure_time: '',
      pax_or_unit: '',
      pickup_address: '',
      dropoff_address: '',
      price_or_dp: '',
      payment_status: 'belum_bayar',
      notes: '',
      follow_up: ''
    };
  }

  function normalizeAiFormsFromResponse(d) {
    var arr = [];
    if (d && Array.isArray(d.forms) && d.forms.length) {
      d.forms.forEach(function (item) {
        if (item && typeof item === 'object') {
          arr.push(Object.assign(defaultAiFormObj(), item));
        }
      });
    } else if (d && d.form && typeof d.form === 'object') {
      arr.push(Object.assign(defaultAiFormObj(), d.form));
    }
    return arr.length ? arr : [defaultAiFormObj()];
  }

  function renderAiFormPillsHtml(forms, activeIdx) {
    if (!Array.isArray(forms) || forms.length <= 1) return '';
    var idx = Math.max(0, Math.min(forms.length - 1, Number(activeIdx || 0)));
    var html = '<span class="badge bg-info-subtle text-info-emphasis border me-1" style="font-size:.66rem">' + forms.length + ' Form</span>';
    forms.forEach(function (fm, i) {
      var lbl = String((fm && fm.label) || '').trim() || ('Form ' + (i + 1) + (fm && fm.travel_date ? (' · ' + fm.travel_date) : ''));
      html += '<button type="button" class="wa-ai-form-pill' + (i === idx ? ' active' : '') + '" data-ai-fidx="' + i + '" title="' + esc(lbl) + '">' + esc(lbl) + '</button>';
    });
    return html;
  }

  function readAiSummaryForm(existingLabel) {
    var wrap = document.getElementById('waAiFormWrap');
    var f = defaultAiFormObj();
    if (typeof existingLabel === 'string') f.label = existingLabel;
    if (!wrap) return f;
    Object.keys(f).forEach(function (k) {
      if (k === 'label') return;
      var el = wrap.querySelector('[data-ai-f="' + k + '"]');
      if (el) f[k] = String(el.value || '').trim();
    });
    return f;
  }

  function syncActiveAiFormToCache() {
    var cid = state.convId;
    var c = cid && state.aiSummaryCache && state.aiSummaryCache[String(cid)];
    if (!c) return null;
    if (!Array.isArray(c.forms) || !c.forms.length) {
      c.forms = [Object.assign(defaultAiFormObj(), c.form || {})];
    }
    var idx = Math.max(0, Math.min(c.forms.length - 1, Number(c.activeFormIdx || 0)));
    var prevLabel = (c.forms[idx] && c.forms[idx].label) || '';
    var cur = readAiSummaryForm(prevLabel);
    c.forms[idx] = cur;
    c.form = cur;
    return cur;
  }

  function applyAiSummaryFormToDom(formObj) {
    var wrap = document.getElementById('waAiFormWrap');
    if (!wrap || !formObj) return;
    Object.keys(formObj).forEach(function (k) {
      if (k === 'label') return;
      var el = wrap.querySelector('[data-ai-f="' + k + '"]');
      if (el) el.value = String(formObj[k] || '');
    });
    syncAiBookingBtnLabel();
  }

  function aiBookingTypeFromForm(f) {
    var st = (f && f.service_type) || 'travel';
    if (st === 'rental' && CAN_RENTAL_FORM) return { type: 'rental', label: 'Booking Rental' };
    if (st === 'tour' && CAN_TOUR_FORM) return { type: 'tour', label: 'Booking Wisata' };
    if (CAN_TRAVEL_FORM) return { type: 'travel', label: 'Booking Travel' };
    if (CAN_RENTAL_FORM) return { type: 'rental', label: 'Booking Rental' };
    if (CAN_TOUR_FORM) return { type: 'tour', label: 'Booking Wisata' };
    return null;
  }

  function syncAiBookingBtnLabel() {
    var bBtn = document.getElementById('waAiSummaryBookingBtn');
    if (!bBtn) return;
    var f = readAiSummaryForm();
    var target = aiBookingTypeFromForm(f);
    if (!target) {
      bBtn.classList.add('d-none');
      return;
    }
    bBtn.classList.remove('d-none');
    var c = state.convId && state.aiSummaryCache && state.aiSummaryCache[String(state.convId)];
    var multiSuffix = (c && Array.isArray(c.forms) && c.forms.length > 1)
      ? (' (Form ' + (Number(c.activeFormIdx || 0) + 1) + ')')
      : '';
    bBtn.innerHTML = '<i class="bi bi-box-arrow-up-right me-1"></i>' + esc(target.label + multiSuffix);
  }

  function formatAiFormAsText(f, customTitle) {
    if (!f) f = readAiSummaryForm();
    var svcMap = { travel: 'TRAVEL', rental: 'RENTAL / CHARTER', tour: 'PAKET WISATA', other: 'LAYANAN UMUM' };
    var payMap = { belum_bayar: 'Belum Bayar', dp: 'Proses DP / Transfer', lunas: 'Lunas', negosiasi: 'Penawaran / Nego' };
    var headTitle = customTitle ? String(customTitle) : ('FORM PESANAN — ' + (svcMap[f.service_type] || 'TRAVEL'));
    var lines = ['*' + headTitle + '*'];
    if (f.customer_name) lines.push('Nama: ' + f.customer_name);
    if (f.phone) lines.push('No. HP: ' + f.phone);
    if (f.route_or_package) lines.push('Rute / Paket: ' + f.route_or_package);
    var dt = [f.travel_date, f.departure_time].filter(Boolean).join(' • ');
    if (dt) lines.push('Tanggal / Jam: ' + dt);
    if (f.pax_or_unit) lines.push('Jumlah: ' + f.pax_or_unit);
    if (f.pickup_address) lines.push('Jemput: ' + f.pickup_address);
    if (f.dropoff_address) lines.push('Tujuan: ' + f.dropoff_address);
    if (f.price_or_dp) lines.push('Tarif / DP: ' + f.price_or_dp);
    lines.push('Status Bayar: ' + (payMap[f.payment_status] || f.payment_status || 'Belum Bayar'));
    if (f.notes) lines.push('Catatan: ' + f.notes);
    if (f.follow_up) lines.push('Tindak Lanjut: ' + f.follow_up);
    return lines.join('\n');
  }

  function formatAllAiFormsAsText(c) {
    syncActiveAiFormToCache();
    var entry = c || (state.convId && state.aiSummaryCache && state.aiSummaryCache[String(state.convId)]);
    if (entry && Array.isArray(entry.forms) && entry.forms.length > 1) {
      return entry.forms.map(function (fm, idx) {
        var title = (fm && fm.label) ? fm.label : ('Form ' + (idx + 1));
        return formatAiFormAsText(fm, title);
      }).join('\n\n');
    }
    return formatAiFormAsText(readAiSummaryForm());
  }

  function formatAiMetaBadge(c) {
    if (!c) return '';
    var src = c.cached ? 'Cache' : (c.source === 'ai' ? 'AI' : 'Otomatis');
    var sec = (typeof c.elapsed_ms === 'number' && c.elapsed_ms >= 0)
      ? ((c.elapsed_ms / 1000).toFixed(c.elapsed_ms < 1000 ? 2 : 1) + 'd')
      : '';
    var fc = (Array.isArray(c.forms) && c.forms.length > 1) ? (c.forms.length + ' form') : '';
    return [src, sec, fc, (c.msg_count ? (c.msg_count + ' pesan') : '')].filter(Boolean).join(' · ');
  }

  function buildAiSummaryCardHtml(convId, canReplyCur) {
    var cached = (state.aiSummaryCache && state.aiSummaryCache[String(convId)]) || null;
    var forms = cached ? normalizeAiFormsFromResponse(cached) : [defaultAiFormObj()];
    var activeFIdx = cached ? Math.max(0, Math.min(forms.length - 1, Number(cached.activeFormIdx || 0))) : 0;
    var f = forms[activeFIdx] || defaultAiFormObj();
    var activeTab = (cached && cached.tab === 'summary') ? 'summary' : 'form';
    var metaTxt = cached ? formatAiMetaBadge(cached) : '';
    var actCls = cached ? '' : ' d-none';
    var canAnyBooking = (CAN_TRAVEL_FORM || CAN_RENTAL_FORM || CAN_TOUR_FORM);
    var bTarget = aiBookingTypeFromForm(f);
    var bMultiSuffix = (cached && forms.length > 1) ? (' (Form ' + (activeFIdx + 1) + ')') : '';
    var pillsInner = cached ? renderAiFormPillsHtml(forms, activeFIdx) : '';
    var pillsCls = (cached && activeTab === 'form' && pillsInner) ? '' : ' d-none';
    var bodyHtml = cached
      ? ('<div class="wa-ai-summary-txt mt-2' + (activeTab === 'summary' ? '' : ' d-none') + '" id="waAiSummaryBody">' + formatWaText(cached.summary, { isNote: false }) + '</div>')
      : '<div class="wa-ai-summary-txt text-muted mt-2' + (activeTab === 'summary' ? '' : ' d-none') + '" id="waAiSummaryBody">Klik "Ringkas &amp; Isi Form" untuk mengekstrak chat menjadi form terstruktur &amp; poin ringkasan.</div>';

    var formHtml = '<div id="waAiFormWrap" class="wa-ai-form-grid' + (cached && activeTab === 'form' ? '' : ' d-none') + '">'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">Layanan</label>'
      +   '<select class="form-select form-select-sm wa-ai-form-ctrl" data-ai-f="service_type">'
      +     '<option value="travel"' + (f.service_type === 'travel' ? ' selected' : '') + '>Travel</option>'
      +     '<option value="rental"' + (f.service_type === 'rental' ? ' selected' : '') + '>Rental / Bus</option>'
      +     '<option value="tour"' + (f.service_type === 'tour' ? ' selected' : '') + '>Paket Wisata</option>'
      +     '<option value="other"' + (f.service_type === 'other' ? ' selected' : '') + '>Lainnya</option>'
      +   '</select>'
      + '</div>'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">Status Bayar</label>'
      +   '<select class="form-select form-select-sm wa-ai-form-ctrl" data-ai-f="payment_status">'
      +     '<option value="belum_bayar"' + (f.payment_status === 'belum_bayar' ? ' selected' : '') + '>Belum Bayar</option>'
      +     '<option value="negosiasi"' + (f.payment_status === 'negosiasi' ? ' selected' : '') + '>Nego / Tanya</option>'
      +     '<option value="dp"' + (f.payment_status === 'dp' ? ' selected' : '') + '>Proses DP</option>'
      +     '<option value="lunas"' + (f.payment_status === 'lunas' ? ' selected' : '') + '>Lunas</option>'
      +   '</select>'
      + '</div>'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">Nama Pemesan</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="customer_name" value="' + esc(f.customer_name) + '" placeholder="Nama pelanggan">'
      + '</div>'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">No. HP / WA</label>'
      +   '<div class="input-group input-group-sm">'
      +     '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="phone" value="' + esc(f.phone) + '" placeholder="628xxx">'
      +     '<button type="button" class="btn btn-outline-success px-2" id="waAiSummaryChatPhoneBtn" title="Buka ruang chat WA nomor ini" aria-label="Buka chat nomor ini"><i class="bi bi-whatsapp"></i></button>'
      +   '</div>'
      + '</div>'
      + '<div class="wa-ai-form-full">'
      +   '<label class="wa-ai-form-lbl">Rute / Paket / Armada</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="route_or_package" value="' + esc(f.route_or_package) + '" placeholder="Misal: Travel Jogja - Semarang">'
      + '</div>'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">Tanggal</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="travel_date" value="' + esc(f.travel_date) + '" placeholder="Tgl / hari">'
      + '</div>'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">Jam Berangkat</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="departure_time" value="' + esc(f.departure_time) + '" placeholder="08:00">'
      + '</div>'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">Pax / Seat / Unit</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="pax_or_unit" value="' + esc(f.pax_or_unit) + '" placeholder="Misal: 3 seat">'
      + '</div>'
      + '<div class="wa-ai-form-cell">'
      +   '<label class="wa-ai-form-lbl">Tarif / DP</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="price_or_dp" value="' + esc(f.price_or_dp) + '" placeholder="Rp ...">'
      + '</div>'
      + '<div class="wa-ai-form-full">'
      +   '<label class="wa-ai-form-lbl">Alamat Jemput</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="pickup_address" value="' + esc(f.pickup_address) + '" placeholder="Lokasi penjemputan">'
      + '</div>'
      + '<div class="wa-ai-form-full">'
      +   '<label class="wa-ai-form-lbl">Tujuan / Antar</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="dropoff_address" value="' + esc(f.dropoff_address) + '" placeholder="Lokasi tujuan">'
      + '</div>'
      + '<div class="wa-ai-form-full">'
      +   '<label class="wa-ai-form-lbl">Catatan Pelanggan</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="notes" value="' + esc(f.notes) + '" placeholder="Catatan khusus / permintaan">'
      + '</div>'
      + '<div class="wa-ai-form-full">'
      +   '<label class="wa-ai-form-lbl">Tindak Lanjut CS</label>'
      +   '<input type="text" class="form-control form-control-sm wa-ai-form-ctrl" data-ai-f="follow_up" value="' + esc(f.follow_up) + '" placeholder="Langkah selanjutnya untuk CS">'
      + '</div>'
      + '</div>';

    return '<div class="wa-ai-summary-card mb-3" id="waAiSummaryCard">'
      + '<div class="d-flex justify-content-between align-items-center gap-2">'
      +   '<div class="fw-bold small"><i class="bi bi-stars text-primary me-1"></i>Ringkas &amp; Form (AI)</div>'
      +   '<span class="badge bg-primary-subtle text-primary-emphasis border' + (metaTxt ? '' : ' d-none') + '" id="waAiSummaryMeta" style="font-size:.65rem">' + esc(metaTxt) + '</span>'
      + '</div>'
      + '<div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mt-2">'
      +   '<button type="button" class="btn btn-sm btn-primary py-0 px-2" id="waAiSummaryBtn"><i class="bi bi-lightning-charge-fill me-1"></i>' + (cached ? 'Perbarui' : 'Ringkas &amp; Isi Form') + '</button>'
      +   '<div class="wa-ai-tabs' + actCls + '" id="waAiModeTabs">'
      +     '<button type="button" class="wa-ai-tab-btn' + (activeTab === 'form' ? ' active' : '') + '" data-ai-tab="form">Form</button>'
      +     '<button type="button" class="wa-ai-tab-btn' + (activeTab === 'summary' ? ' active' : '') + '" data-ai-tab="summary">Ringkasan</button>'
      +   '</div>'
      + '</div>'
      + (!cached ? '<div class="text-muted mt-2" id="waAiEmptyHint" style="font-size:.75rem">Otomatis ekstrak pesan chat menjadi Form Pesanan siap edit + ringkasan singkat.</div>' : '')
      + '<div class="alert alert-danger py-1 px-2 small mt-2 mb-0 d-none" id="waAiErrBox"></div>'
      + '<div id="waAiFormPills" class="wa-ai-form-pills' + pillsCls + '">' + pillsInner + '</div>'
      + formHtml
      + bodyHtml
      + '<div class="d-flex flex-wrap gap-1 mt-2' + actCls + '" id="waAiActionRow">'
      +   '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="waAiSummaryCopyBtn" title="Salin teks form/ringkasan"><i class="bi bi-copy me-1"></i>Salin</button>'
      +   (canReplyCur ? '<button type="button" class="btn btn-sm btn-outline-success py-0 px-2" id="waAiSummaryToChatBtn" title="Masukkan form ke kolom ketik chat"><i class="bi bi-chat-left-text me-1"></i>Ke Chat</button>' : '')
      +   (canReplyCur ? '<button type="button" class="btn btn-sm btn-outline-warning py-0 px-2" id="waAiSummarySaveNoteBtn" title="Simpan ke Catatan Internal"><i class="bi bi-journal-plus me-1"></i>Simpan Catatan</button>' : '')
      +   (canAnyBooking && bTarget ? ('<button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" id="waAiSummaryBookingBtn" title="Buka Form Booking ERP &amp; isi otomatis"><i class="bi bi-box-arrow-up-right me-1"></i>' + esc(bTarget.label + bMultiSuffix) + '</button>') : '')
      + '</div>'
      + '</div>';
  }

  function runAiSummary(forceRefresh) {
    var cid = state.convId;
    if (!cid) return Promise.resolve();
    var btn = document.getElementById('waAiSummaryBtn');
    var bodyEl = document.getElementById('waAiSummaryBody');
    var metaEl = document.getElementById('waAiSummaryMeta');
    var formWrap = document.getElementById('waAiFormWrap');
    var tabsEl = document.getElementById('waAiModeTabs');
    var actRow = document.getElementById('waAiActionRow');
    var hintEl = document.getElementById('waAiEmptyHint');
    var errEl = document.getElementById('waAiErrBox');
    if (errEl) {
      errEl.textContent = '';
      errEl.classList.add('d-none');
    }

    var contentMid = state.lastContentMsgId || state.lastMsgId || 0;
    var existing = state.aiSummaryCache && state.aiSummaryCache[String(cid)];
    if (!forceRefresh && existing && existing.last_msg_id > 0 && existing.last_msg_id === contentMid) {
      if (metaEl) {
        metaEl.textContent = formatAiMetaBadge(Object.assign({}, existing, { cached: true, elapsed_ms: 1 }));
        metaEl.classList.remove('d-none');
      }
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-lightning-charge-fill me-1"></i>Perbarui';
      }
      return Promise.resolve();
    }

    if (state.aiSummaryCtrl) {
      try { state.aiSummaryCtrl.abort(); } catch (e) {}
    }
    var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    state.aiSummaryCtrl = ctrl;
    var mySeq = ++state.aiSummarySeq;

    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Memproses...';
    }
    if (hintEl) hintEl.textContent = 'Mengekstrak chat ke form & ringkasan...';

    var fetchOpts = {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: new URLSearchParams({ csrf_token: CSRF, conv_id: String(cid), force: forceRefresh ? '1' : '0' }).toString()
    };
    if (ctrl) fetchOpts.signal = ctrl.signal;

    return fetch(AI_SUMMARY_URL, fetchOpts)
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (mySeq !== state.aiSummarySeq || cid !== state.convId) return;
        if (btn) {
          btn.disabled = false;
          btn.innerHTML = '<i class="bi bi-lightning-charge-fill me-1"></i>Perbarui';
        }
        if (!d || !d.ok) {
          var errMsg = (d && d.error) ? d.error : 'Gagal meringkas percakapan.';
          if (errEl) {
            errEl.textContent = errMsg;
            errEl.classList.remove('d-none');
          } else if (hintEl) {
            hintEl.classList.remove('text-muted');
            hintEl.classList.add('text-danger');
            hintEl.textContent = errMsg;
          }
          return;
        }
        if (hintEl) hintEl.classList.add('d-none');
        var formsList = normalizeAiFormsFromResponse(d);
        var cacheEntry = {
          summary: String(d.summary || ''),
          form: formsList[0],
          forms: formsList,
          activeFormIdx: 0,
          source: String(d.source || 'fallback'),
          cached: Boolean(d.cached),
          elapsed_ms: Number(d.elapsed_ms || 0),
          msg_count: Number(d.msg_count || 0),
          last_msg_id: Number(d.last_msg_id || contentMid || 0),
          generated_at: String(d.generated_at || ''),
          tab: (state.aiSummaryCache[String(cid)] && state.aiSummaryCache[String(cid)].tab) || 'form'
        };
        state.aiSummaryCache[String(cid)] = cacheEntry;
        applyAiSummaryFormToDom(cacheEntry.form);
        var pillsEl = document.getElementById('waAiFormPills');
        if (pillsEl) {
          var pHtml = renderAiFormPillsHtml(cacheEntry.forms, 0);
          pillsEl.innerHTML = pHtml;
          pillsEl.classList.toggle('d-none', !pHtml || cacheEntry.tab === 'summary');
        }
        if (bodyEl) {
          bodyEl.classList.remove('text-danger', 'text-muted');
          bodyEl.innerHTML = formatWaText(cacheEntry.summary, { isNote: false });
        }
        if (metaEl) {
          metaEl.textContent = formatAiMetaBadge(cacheEntry);
          metaEl.classList.remove('d-none');
        }
        if (tabsEl) tabsEl.classList.remove('d-none');
        if (actRow) actRow.classList.remove('d-none');
        var showForm = cacheEntry.tab !== 'summary';
        if (formWrap) formWrap.classList.toggle('d-none', !showForm);
        if (bodyEl) bodyEl.classList.toggle('d-none', showForm);
      })
      .catch(function (err) {
        if ((err && err.name === 'AbortError') || mySeq !== state.aiSummarySeq || cid !== state.convId) return;
        if (btn) {
          btn.disabled = false;
          btn.innerHTML = '<i class="bi bi-lightning-charge-fill me-1"></i>' + (existing ? 'Perbarui' : 'Ringkas &amp; Isi Form');
        }
        if (errEl) {
          errEl.textContent = 'Gagal terhubung ke layanan AI.';
          errEl.classList.remove('d-none');
        }
      });
  }

  function bindAiSummaryHandlers() {
    var btn = document.getElementById('waAiSummaryBtn');
    var chatPhoneBtn = document.getElementById('waAiSummaryChatPhoneBtn');
    var copyBtn = document.getElementById('waAiSummaryCopyBtn');
    var toChatBtn = document.getElementById('waAiSummaryToChatBtn');
    var saveBtn = document.getElementById('waAiSummarySaveNoteBtn');
    var bookBtn = document.getElementById('waAiSummaryBookingBtn');
    var formWrap = document.getElementById('waAiFormWrap');
    var bodyEl = document.getElementById('waAiSummaryBody');
    var tabsEl = document.getElementById('waAiModeTabs');

    if (btn) {
      btn.addEventListener('click', function () {
        var hasCached = Boolean(state.aiSummaryCache && state.aiSummaryCache[String(state.convId)]);
        runAiSummary(hasCached);
      });
    }
    if (chatPhoneBtn) {
      chatPhoneBtn.addEventListener('click', function () {
        var f = readAiSummaryForm();
        if (!f || !normalizeWaPhone62(f.phone)) {
          showJumpToast('Masukkan nomor WhatsApp yang valid terlebih dahulu (contoh: 0812xxxx / 62812xxxx).', 2600);
          return;
        }
        openChatByPhone(f.phone, f.customer_name || '');
      });
    }
    var pillsEl = document.getElementById('waAiFormPills');
    if (tabsEl) {
      tabsEl.querySelectorAll('.wa-ai-tab-btn').forEach(function (tb) {
        tb.addEventListener('click', function () {
          var nextTab = tb.getAttribute('data-ai-tab') || 'form';
          if (state.aiSummaryCache && state.aiSummaryCache[String(state.convId)]) {
            state.aiSummaryCache[String(state.convId)].tab = nextTab;
          }
          tabsEl.querySelectorAll('.wa-ai-tab-btn').forEach(function (b) {
            b.classList.toggle('active', b === tb);
          });
          if (pillsEl) {
            pillsEl.classList.toggle('d-none', nextTab !== 'form' || !pillsEl.innerHTML.trim());
          }
          if (formWrap) formWrap.classList.toggle('d-none', nextTab !== 'form');
          if (bodyEl) bodyEl.classList.toggle('d-none', nextTab !== 'summary');
        });
      });
    }
    if (pillsEl) {
      pillsEl.addEventListener('click', function (ev) {
        var pill = ev.target && ev.target.closest ? ev.target.closest('[data-ai-fidx]') : null;
        if (!pill) return;
        var c = state.convId && state.aiSummaryCache && state.aiSummaryCache[String(state.convId)];
        if (!c || !Array.isArray(c.forms) || !c.forms.length) return;
        syncActiveAiFormToCache();
        var nextIdx = Math.max(0, Math.min(c.forms.length - 1, Number(pill.getAttribute('data-ai-fidx') || 0)));
        c.activeFormIdx = nextIdx;
        c.form = c.forms[nextIdx];
        pillsEl.innerHTML = renderAiFormPillsHtml(c.forms, nextIdx);
        applyAiSummaryFormToDom(c.form);
      });
    }
    if (formWrap) {
      formWrap.addEventListener('input', function () {
        syncActiveAiFormToCache();
        syncAiBookingBtnLabel();
      });
      formWrap.addEventListener('change', function () {
        syncActiveAiFormToCache();
        syncAiBookingBtnLabel();
      });
    }
    if (copyBtn) {
      copyBtn.addEventListener('click', function () {
        var c = state.aiSummaryCache && state.aiSummaryCache[String(state.convId)];
        var txt = (c && c.tab === 'summary' && c.summary) ? c.summary : formatAllAiFormsAsText(c);
        if (!txt) return;
        copyTextToClipboard(txt).then(function (ok) {
          if (!ok) return;
          copyBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Tersalin';
          showJumpToast('Form & ringkasan disalin', 1800);
          setTimeout(function () {
            copyBtn.innerHTML = '<i class="bi bi-copy me-1"></i>Salin';
          }, 1600);
        });
      });
    }
    if (toChatBtn && elMsgInput) {
      toChatBtn.addEventListener('click', function () {
        var c = state.aiSummaryCache && state.aiSummaryCache[String(state.convId)];
        var txt = formatAllAiFormsAsText(c);
        if (!txt) return;
        elMsgInput.value = txt;
        elMsgInput.dispatchEvent(new Event('input'));
        elMsgInput.focus();
        showJumpToast('Form dimasukkan ke kolom pesan', 1800);
      });
    }
    if (saveBtn) {
      saveBtn.addEventListener('click', function () {
        var cid = state.convId;
        var c = state.aiSummaryCache && state.aiSummaryCache[String(cid)];
        if (!cid || !c || saveBtn.disabled) return;
        saveBtn.disabled = true;
        var noteBody = '[Form Ringkasan AI]\n' + formatAllAiFormsAsText(c) + (c.summary ? ('\n\n' + c.summary) : '');
        var fd = new FormData();
        fd.append('csrf_token', CSRF);
        fd.append('conv_id', String(cid));
        fd.append('is_note', '1');
        fd.append('body', noteBody);
        fetch(SEND_URL, { method: 'POST', body: fd })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            saveBtn.disabled = false;
            if (!res || !res.ok) {
              alert((res && res.error) || 'Gagal menyimpan catatan ringkasan.');
              return;
            }
            showJumpToast('Form & ringkasan disimpan ke Catatan Internal', 2200);
            pollNow(false, false, true);
          })
          .catch(function () {
            saveBtn.disabled = false;
          });
      });
    }
    if (bookBtn) {
      bookBtn.addEventListener('click', function () {
        var f = readAiSummaryForm();
        var target = aiBookingTypeFromForm(f);
        if (!target) return;
        var formTxt = formatAiFormAsText(f);
        try {
          sessionStorage.setItem('vst_wa_ai_prefill', formTxt);
        } catch (e) {}
        if (target.type === 'tour') {
          copyTextToClipboard(formTxt);
          showJumpToast('Form disalin — tempel ke form Paket Wisata', 2400);
        }
        window.open(APP + '/pages/' + target.type + '/bookings/form.php?from_wa=1', '_blank');
      });
    }
  }

  window.__vstWaDebug = Object.assign(window.__vstWaDebug || {}, {
    renderBubbleHtml: renderBubbleHtml,
    renderReactionsBarHtml: renderReactionsBarHtml,
    hydrateBubbleWamid: hydrateBubbleWamid,
    markBubbleRevoked: markBubbleRevoked,
    jumpToWaMessage: jumpToWaMessage,
    jumpToMessageId: jumpToMessageId,
    buildAiSummaryCardHtml: buildAiSummaryCardHtml,
    applyActiveConvHeader: applyActiveConvHeader,
    loadGroupParticipants: loadGroupParticipants,
    refreshMentionLabelsInDom: refreshMentionLabelsInDom,
    setGroupParticipants: setParticipantList,
    getState: function () { return state; }
  });

  function renderCrm(crm) {
    if (!crm) return;
    var canReplyCur = CAN_REPLY_GLOBAL && (!state.activeConv || Number(state.activeConv.can_reply || 0) === 1);
    if (crm.is_group) {
      elCrmBody.innerHTML = buildAiSummaryCardHtml(state.convId, canReplyCur)
        + '<div class="alert alert-light border py-2 px-3 small">'
        + '<i class="bi bi-people-fill text-primary me-1"></i><strong>Grup WhatsApp Kerja</strong>'
        + '<div class="text-muted mt-1">Riwayat grup tampil terpusat di website bersama nama masing-masing pengirim.</div></div>';
      bindAiSummaryHandlers();
      return;
    }

    var aiBtns = '';
    if (CAN_TRAVEL_FORM || CAN_RENTAL_FORM || CAN_TOUR_FORM) {
      aiBtns = '<div class="d-grid gap-1 mb-3">'
        + (CAN_TRAVEL_FORM ? '<button type="button" class="btn btn-sm btn-outline-primary wa-ai-extract" data-type="travel"><i class="bi bi-stars me-1"></i>Ekstrak ke Booking Travel (AI)</button>' : '')
        + (CAN_RENTAL_FORM ? '<button type="button" class="btn btn-sm btn-outline-secondary wa-ai-extract" data-type="rental"><i class="bi bi-stars me-1"></i>Ekstrak ke Booking Rental (AI)</button>' : '')
        + (CAN_TOUR_FORM ? '<a href="' + esc(APP + '/pages/tour/bookings/form.php') + '" target="_blank" class="btn btn-sm btn-outline-success"><i class="bi bi-compass me-1"></i>Buat Booking Paket Wisata</a>' : '')
        + '</div>';
    }

    var pax = crm.passenger;
    var html = buildAiSummaryCardHtml(state.convId, canReplyCur) + aiBtns;
    if (!pax) {
      html += '<div class="alert alert-warning py-2 px-2 small mb-2">'
        + 'Nomor ini belum tertaut ke data Penumpang VSudoTrans.'
        + '<div class="mt-2"><a href="' + esc(APP + '/pages/transport/passengers/form.php') + '" target="_blank" class="btn btn-sm btn-success py-0 px-2"><i class="bi bi-person-plus me-1"></i>Tambah Penumpang</a></div>'
        + '</div>';
    } else {
      var paxPhoneRaw = String(pax.phone_number || '');
      var paxPhone62 = normalizeWaPhone62(paxPhoneRaw);
      var paxPhoneHtml = paxPhone62
        ? '<a href="#" class="wa-phone-link" data-wa-phone="' + esc(paxPhone62) + '" data-wa-name="' + esc(pax.name || '') + '" title="Buka chat WhatsApp ' + esc(paxPhone62) + '"><i class="bi bi-whatsapp me-1" style="font-size:.82em"></i>' + esc(paxPhoneRaw) + '</a>'
        : esc(paxPhoneRaw);
      html += '<div class="card border mb-3"><div class="card-body p-2">'
        + '<div class="fw-bold">' + esc(pax.name) + '</div>'
        + '<div class="text-muted small">' + esc(pax.code || '') + (paxPhoneRaw ? (' · ' + paxPhoneHtml) : '') + '</div>'
        + (pax.note ? '<div class="text-muted small mt-1">' + esc(pax.note) + '</div>' : '')
        + '</div></div>';
    }

    var bks = crm.bookings || [];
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
          + '<button type="button" class="btn btn-sm btn-danger py-0 px-2 wa-send-pdf" data-btype="' + esc(b.type) + '" data-bid="' + b.id + '"' + disAttr + '><i class="bi bi-file-earmark-pdf me-1"></i>Kirim PDF</button>'
          + (b.remaining > 0.01 && b.status !== 'cancelled'
              ? (b.can_qris
                  ? '<button type="button" class="btn btn-sm btn-outline-warning py-0 px-2 wa-send-qris" data-btype="' + esc(b.type) + '" data-bid="' + b.id + '"' + disAttr + '><i class="bi bi-qr-code me-1"></i>Kirim QRIS</button>'
                  : '<button type="button" class="btn btn-sm btn-outline-warning py-0 px-2 wa-insert-tpl" data-tpl="' + esc(b.tpl_bill) + '"' + disAttr + '><i class="bi bi-receipt me-1"></i>Tagihan</button>')
              : '')
          + '<button type="button" class="btn btn-sm btn-outline-info py-0 px-2 wa-insert-tpl" data-tpl="' + esc(b.tpl_driver) + '"' + disAttr + '><i class="bi bi-person-vcard me-1"></i>' + (b.type === 'tour' ? 'Info Trip' : 'Info Sopir') + '</button>'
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
    elCrmBody.querySelectorAll('.wa-send-qris').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (btn.disabled || !state.convId) return;
        var origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.textContent = 'Mengirim QRIS...';
        postAction({
          action: 'send_booking_qris',
          conv_id: state.convId,
          booking_type: btn.getAttribute('data-btype'),
          booking_id: Number(btn.getAttribute('data-bid'))
        }).then(function (r) {
          btn.disabled = false;
          btn.innerHTML = origHtml;
          if (!r.ok) {
            alert(r.error || 'Gagal mengirim Tagihan & Twibbon QRIS');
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
    bindAiSummaryHandlers();
  }

  function applyActiveConvHeader(conv) {
    state.activeConv = conv;
    if (!conv) {
      elChatHdr.classList.add('d-none');
      elHermesNotice.classList.add('d-none');
      elMsgScroll.classList.add('d-none');
      elCompWrap.classList.add('d-none');
      elEmpty.classList.remove('d-none');
      syncMentionButtonVisibility();
      return;
    }
    elEmpty.classList.add('d-none');
    elChatHdr.classList.remove('d-none');
    elMsgScroll.classList.remove('d-none');
    elCompWrap.classList.remove('d-none');
    syncMentionButtonVisibility();

    var hdrDisp = conv.contact_name || conv.phone || conv.remote_jid;
    document.getElementById('waHdrName').textContent = hdrDisp;
    document.getElementById('waHdrSess').textContent = conv.session_label || '';
    document.getElementById('waHdrSub').textContent = conv.is_group == 1 ? 'Grup WhatsApp' : (conv.phone || conv.remote_jid);
    var hdrAv = document.getElementById('waHdrAvatar');
    hdrAv.textContent = avatarInitials(hdrDisp, Number(conv.is_group) === 1);
    hdrAv.setAttribute('style', avatarPalette(hdrDisp, Number(conv.is_group) === 1));

    if (conv.session_type === 'bot_hermes') {
      elHermesNotice.classList.remove('d-none');
    } else {
      elHermesNotice.classList.add('d-none');
    }

    elAssignSel.value = String(conv.assigned_user_id || 0);
    if (conv.status === 'resolved') {
      elResolveBtn.className = 'btn btn-sm btn-outline-warning py-1 px-2';
      elResolveBtn.innerHTML = '<i class="bi bi-arrow-counterclockwise me-1"></i><span>Buka Lagi</span>';
    } else {
      elResolveBtn.className = 'btn btn-sm btn-outline-success py-1 px-2';
      elResolveBtn.innerHTML = '<i class="bi bi-check2-circle me-1"></i><span>Selesai</span>';
    }

    var canReply = CAN_REPLY_GLOBAL && Number(conv.can_reply || 0) === 1;
    elAssignSel.disabled = !canReply;
    elResolveBtn.disabled = !canReply;
    if (elPinBtn) {
      var pinned = Number(conv.is_pinned) === 1;
      elPinBtn.disabled = !canReply;
      elPinBtn.classList.toggle('is-active', pinned);
      elPinBtn.innerHTML = pinned ? '<i class="bi bi-pin-angle-fill text-warning"></i>' : '<i class="bi bi-pin-angle"></i>';
      elPinBtn.title = pinned ? 'Lepas Sematan (Unpin)' : 'Sematkan / Pin Chat ke Atas';
    }
    if (elMarkUnreadBtn) {
      elMarkUnreadBtn.disabled = !canReply;
    }
    if (elCompBox) elCompBox.classList.toggle('d-none', !canReply);
    elReadonlyWarn.classList.toggle('d-none', canReply);

    if (elHdrTags) {
      var curTags = String(conv.tags || '').split(',').filter(Boolean);
      var tagHtml = '';
      curTags.forEach(function (tg) {
        tagHtml += '<span class="wa-tag-pill">' + esc(tg)
          + (canReply ? '<button type="button" class="btn-close ms-1 wa-tag-remove" style="font-size:.5rem" data-tag="' + esc(tg) + '" aria-label="Hapus tag"></button>' : '')
          + '</span>';
      });
      if (canReply) {
        tagHtml += '<button type="button" class="wa-ghost-btn py-0 px-1 border rounded-pill" id="waTagPopBtn" style="font-size:.67rem" title="Kelola Tag">+ Tag</button>';
        var popRows = '';
        state.presetTags.forEach(function (tg) {
          var on = curTags.indexOf(tg) !== -1;
          popRows += '<button type="button" class="btn btn-sm w-100 text-start d-flex align-items-center justify-content-between rounded-2 py-1 px-2 wa-tag-toggle '
            + (on ? 'bg-warning-subtle fw-semibold' : '') + '" data-tag="' + esc(tg) + '">'
            + '<span class="small">' + esc(tg) + '</span>'
            + (on ? '<i class="bi bi-check2 text-success"></i>' : '')
            + '</button>';
        });
        tagHtml += '<div class="wa-tag-pop d-none" id="waTagPop">' + popRows + '</div>';
      }
      elHdrTags.innerHTML = tagHtml;

      var saveTags = function (nextTags) {
        postAction({ action: 'set_tags', conv_id: state.convId, tags: nextTags }).then(function (r) {
          if (r.ok && state.activeConv) {
            state.activeConv.tags = r.tags || '';
            applyActiveConvHeader(state.activeConv);
            pollNow(false, false, false);
          }
        });
      };
      var tagPopBtn = document.getElementById('waTagPopBtn');
      var tagPop = document.getElementById('waTagPop');
      if (tagPopBtn && tagPop) {
        tagPopBtn.addEventListener('click', function (ev) {
          ev.stopPropagation();
          tagPop.classList.toggle('d-none');
        });
        tagPop.addEventListener('click', function (ev) { ev.stopPropagation(); });
      }
      elHdrTags.querySelectorAll('.wa-tag-remove').forEach(function (rb) {
        rb.addEventListener('click', function (ev) {
          ev.stopPropagation();
          var t = rb.getAttribute('data-tag');
          saveTags(curTags.filter(function (x) { return x !== t; }));
        });
      });
      elHdrTags.querySelectorAll('.wa-tag-toggle').forEach(function (tb) {
        tb.addEventListener('click', function () {
          var t = tb.getAttribute('data-tag');
          var next = curTags.slice();
          var idx = next.indexOf(t);
          if (idx === -1) next.push(t);
          else next.splice(idx, 1);
          saveTags(next);
        });
      });
    }
  }

  function selectConversation(cid, preserveFollowup) {
    state.convId = cid;
    state.lastMsgId = 0;
    state.lastContentMsgId = 0;
    state.firstMsgId = 0;
    state.hasOlder = false;
    state.quotedWamid = '';
    state.msgBodyMap = {};
    state.pendingMentions = [];
    state.reactBusy = {};
    if (state.aiSummaryCtrl) { try { state.aiSummaryCtrl.abort(); } catch (e) {} state.aiSummaryCtrl = null; }
    if (state.chatSearchCtrl) { try { state.chatSearchCtrl.abort(); } catch (e) {} state.chatSearchCtrl = null; }
    if (state.aiFollowupCtrl) { try { state.aiFollowupCtrl.abort(); } catch (e) {} state.aiFollowupCtrl = null; }
    state.aiSummarySeq++;
    state.chatSearchSeq++;
    state.aiFollowupSeq++;
    if (!preserveFollowup) {
      state.activeFollowupId = 0;
      if (elFollowupBanner) elFollowupBanner.classList.add('d-none');
    }
    state.fwdSearchSeq++;
    state.catalogSeq++;
    setParticipantList([]);
    renderMentionChips();
    closeMentionPop();
    var rPop = document.getElementById('waReactPop');
    if (rPop) rPop.classList.add('d-none');
    state.reactTargetMsgId = 0;
    var csBar = document.getElementById('waChatSearchBar');
    var csIn = document.getElementById('waChatSearchInput');
    var csRes = document.getElementById('waChatSearchResults');
    var csCnt = document.getElementById('waChatSearchCount');
    state.chatSearchOpen = false;
    state.chatSearchMatches = [];
    state.chatSearchIdx = -1;
    if (csBar) csBar.classList.add('d-none');
    if (csIn) csIn.value = '';
    if (csRes) { csRes.classList.add('d-none'); csRes.innerHTML = ''; }
    if (csCnt) csCnt.textContent = '0/0';
    elQuoteBar.classList.add('d-none');
    elQuoteBar.removeAttribute('data-jump-wamid');
    clearPendingMediaFile();
    showJumpToast('');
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
        var nextSessions = d.sessions || [];
        var nextBySess = {};
        var bumpedSessions = [];
        nextSessions.forEach(function (s) {
          var sidStr = String(s.id);
          var curU = Number(s.unread_total || 0);
          nextBySess[sidStr] = curU;
          if (state.prevUnreadBySession !== null && curU > Number(state.prevUnreadBySession[sidStr] || 0)) {
            bumpedSessions.push(s);
          }
        });
        if (bumpedSessions.length) {
          var chosenSess = null;
          for (var bi = 0; bi < bumpedSessions.length; bi++) {
            if ((bumpedSessions[bi].notif_sound || 'wa_web') !== 'mute') {
              chosenSess = bumpedSessions[bi];
              break;
            }
          }
          if (chosenSess) {
            playNotifSound(chosenSess.notif_sound || 'wa_web', false);
          }
          var topLbl = bumpedSessions[0].label || 'VSudoTrans';
          notifyDesktop('Inbox WA — ' + topLbl, 'Ada ' + newUnread + ' chat belum dibaca');
        } else if (state.prevUnread !== null && newUnread > state.prevUnread) {
          playNotifSound('wa_web', false);
          notifyDesktop('Inbox WhatsApp VSudoTrans', 'Ada ' + newUnread + ' chat belum dibaca');
        }
        state.prevUnread = newUnread;
        state.prevUnreadBySession = nextBySess;
        state.sessions = nextSessions;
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
          var prevIsGroup = state.activeConv ? Number(state.activeConv.is_group) : -1;
          applyActiveConvHeader(d.active_conv);
          if (Number(d.active_conv.is_group) === 1 && (includeCrm || prevIsGroup !== 1)) {
            loadGroupParticipants(Number(d.active_conv.id), true);
          }
        }
        if (d.crm) {
          renderCrm(d.crm);
        }

        var ackUpdates = d.ack_updates || [];
        if (ackUpdates.length) {
          ackUpdates.forEach(function (ak) {
            var row = elMsgContainer.querySelector('[data-mid="' + ak.id + '"]');
            if (!row) return;
            hydrateBubbleWamid(ak.id, ak.wa_message_id);
            var slot = row.querySelector('.wa-ack-slot');
            if (slot) slot.innerHTML = ackIcon(ak.ack_status);
            var errSlot = row.querySelector('.wa-err-slot');
            if (errSlot) {
              errSlot.innerHTML = ak.error_msg ? ('<div class="text-danger small mt-1">' + esc(ak.error_msg) + '</div>') : '';
            }
          });
        }

        var revokedIds = d.revoked_ids || [];
        if (revokedIds.length) {
          revokedIds.forEach(function (rid) {
            markBubbleRevoked(rid);
          });
        }

        var reactionUpdates = d.reaction_updates || [];
        if (reactionUpdates.length) {
          reactionUpdates.forEach(function (ru) {
            var row = elMsgContainer.querySelector('[data-mid="' + ru.id + '"]');
            if (!row || row.getAttribute('data-deleted') === '1') return;
            var rSlot = row.querySelector('.wa-react-slot');
            if (rSlot) {
              rSlot.innerHTML = renderReactionsBarHtml(ru.id, ru.reactions || []);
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
            var bodyStr = String(m.body || '');
            var isAiSummaryNote = (m.msg_type === 'note' && (bodyStr.indexOf('[Ringkasan AI]') === 0 || bodyStr.indexOf('[Form Ringkasan AI]') === 0));
            if (m.msg_type !== 'deleted' && !isAiSummaryNote && m.id > state.lastContentMsgId) {
              state.lastContentMsgId = m.id;
            }
          });
          if (isInitial && msgs.length) {
            state.firstMsgId = msgs[0].id;
          }
          if (frag) {
            elMsgContainer.insertAdjacentHTML('beforeend', frag);
            syncDateDividers();
            hydrateLocCardsInDom();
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
  function loadOlderMessagesBatch() {
    if (!state.convId || !state.firstMsgId || state.isLoadingOlder) {
      return Promise.resolve(false);
    }
    state.isLoadingOlder = true;
    var reqCid = state.convId;
    var params = new URLSearchParams({
      conv_id: String(reqCid),
      before_msg_id: String(state.firstMsgId)
    });
    return fetch(POLL_URL + '?' + params.toString())
      .then(function (r) { return r.json(); })
      .then(function (d) {
        state.isLoadingOlder = false;
        if (!d.ok || reqCid !== state.convId) return false;
        var msgs = d.messages || [];
        var prevH = elMsgScroll.scrollHeight;
        var frag = '';
        msgs.forEach(function (m) {
          if (!elMsgContainer.querySelector('[data-mid="' + m.id + '"]')) {
            frag += renderBubbleHtml(m);
          }
        });
        if (msgs.length) {
          state.firstMsgId = msgs[0].id;
        }
        if (frag) {
          elMsgContainer.insertAdjacentHTML('afterbegin', frag);
          syncDateDividers();
          hydrateLocCardsInDom();
          elMsgScroll.scrollTop = elMsgScroll.scrollHeight - prevH;
        }
        state.hasOlder = Boolean(d.has_older);
        elLoadOlderWrap.classList.toggle('d-none', !state.hasOlder);
        return msgs.length > 0;
      })
      .catch(function () {
        state.isLoadingOlder = false;
        return false;
      });
  }
  document.getElementById('waLoadOlderBtn').addEventListener('click', function () {
    loadOlderMessagesBatch();
  });

  function formatBytesShort(b) {
    var n = Number(b || 0);
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    return (n / 1048576).toFixed(2) + ' MB';
  }

  function clearPendingMediaFile() {
    state.pendingFile = null;
    if (state.pendingPreviewUrl) {
      try { URL.revokeObjectURL(state.pendingPreviewUrl); } catch (e) {}
      state.pendingPreviewUrl = '';
    }
    if (elFileInput) elFileInput.value = '';
    if (elFileChip) elFileChip.classList.add('d-none');
    if (elFileThumb) {
      elFileThumb.classList.add('d-none');
      elFileThumb.removeAttribute('src');
    }
    if (elFileMeta) elFileMeta.textContent = '';
  }

  function setPendingMediaFile(file) {
    if (!file) {
      clearPendingMediaFile();
      return;
    }
    if (file.size > 15 * 1024 * 1024) {
      showJumpToast('Ukuran file melebihi batas maksimal 15 MB.', 3000);
      clearPendingMediaFile();
      return;
    }
    if (state.pendingPreviewUrl) {
      try { URL.revokeObjectURL(state.pendingPreviewUrl); } catch (e) {}
      state.pendingPreviewUrl = '';
    }
    state.pendingFile = file;
    if (elFileName) elFileName.textContent = file.name || 'lampiran';
    if (elFileMeta) elFileMeta.textContent = formatBytesShort(file.size) + (file.type ? (' · ' + file.type) : '');
    if (elFileThumb && file.type && file.type.indexOf('image/') === 0 && window.URL && URL.createObjectURL) {
      state.pendingPreviewUrl = URL.createObjectURL(file);
      elFileThumb.src = state.pendingPreviewUrl;
      elFileThumb.classList.remove('d-none');
    } else if (elFileThumb) {
      elFileThumb.classList.add('d-none');
    }
    if (elFileChip) elFileChip.classList.remove('d-none');
  }

  // Send message / Note
  function sendCurrentMessage() {
    if (state.isSending || !state.convId) return;
    var txt = elMsgInput.value.trim();
    var file = state.pendingFile || (elFileInput.files && elFileInput.files[0]);
    if (!txt && !file) return;

    state.isSending = true;
    var wirePayload = buildOutgoingWirePayload(txt);
    var fd = new FormData();
    fd.append('csrf_token', CSRF);
    fd.append('conv_id', String(state.convId));
    fd.append('body', wirePayload.body);
    fd.append('is_note', state.isNoteMode ? '1' : '0');
    if (wirePayload.mentions.length) fd.append('mentions', JSON.stringify(wirePayload.mentions));
    if (state.quotedWamid) fd.append('quoted_wa_msg_id', state.quotedWamid);
    if (!state.isNoteMode && state.activeFollowupId > 0) fd.append('followup_id', String(state.activeFollowupId));
    if (file && !state.isNoteMode) fd.append('media', file);

    fetch(SEND_URL, { method: 'POST', body: fd })
      .then(function (r) {
        return r.text().then(function (raw) {
          try {
            return JSON.parse(raw);
          } catch (e) {
            return { ok: false, error: 'Respons server tidak valid (HTTP ' + r.status + ')' };
          }
        });
      })
      .then(function (res) {
        state.isSending = false;
        if (!res || !res.ok) {
          alert((res && res.error) ? res.error : 'Gagal mengirim pesan');
          return;
        }
        if (res.message_id && res.wa_message_id) {
          hydrateBubbleWamid(res.message_id, res.wa_message_id);
        }
        elMsgInput.value = '';
        elMsgInput.style.height = 'auto';
        clearPendingMediaFile();
        state.quotedWamid = '';
        state.pendingMentions = [];
        renderMentionChips();
        closeMentionPop();
        elQuoteBar.classList.add('d-none');
        elQuoteBar.removeAttribute('data-jump-wamid');
        elQuickPop.classList.add('d-none');
        if (!state.isNoteMode && state.activeFollowupId > 0) {
          state.activeFollowupId = 0;
          if (elFollowupBanner) elFollowupBanner.classList.add('d-none');
        }
        pollNow(false, false, true);
      })
      .catch(function () {
        state.isSending = false;
        alert('Gagal mengirim pesan (gangguan jaringan/server). Silakan coba lagi.');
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
    if (elMentionPop && !elMentionPop.classList.contains('d-none')) {
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        state.mentionActiveIdx++;
        renderMentionPopList();
        return;
      }
      if (e.key === 'ArrowUp') {
        e.preventDefault();
        state.mentionActiveIdx--;
        renderMentionPopList();
        return;
      }
      if (e.key === 'Enter' || e.key === 'Tab') {
        var cands = state.mentionCandidates || [];
        if (cands.length) {
          e.preventDefault();
          pickMentionCandidate(cands[state.mentionActiveIdx] || cands[0]);
          return;
        }
      }
      if (e.key === 'Escape') {
        e.preventDefault();
        closeMentionPop();
        return;
      }
    }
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
      closeMentionPop();
      showQuickPop(val.slice(1).split(/\s/)[0]);
    } else {
      elQuickPop.classList.add('d-none');
      var mTrg = detectMentionTrigger();
      if (mTrg) {
        openMentionPop(mTrg);
      } else {
        closeMentionPop();
      }
    }
    renderMentionChips();
  });
  if (elMentionPop) {
    elMentionPop.addEventListener('click', function (ev) {
      ev.stopPropagation();
      var btn = ev.target && ev.target.closest ? ev.target.closest('.wa-mention-item') : null;
      if (!btn) return;
      var idx = Number(btn.getAttribute('data-midx'));
      var cand = (state.mentionCandidates || [])[idx];
      if (cand) pickMentionCandidate(cand);
    });
  }
  if (elMentionChips) {
    elMentionChips.addEventListener('click', function (ev) {
      var rm = ev.target && ev.target.closest ? ev.target.closest('.wa-mention-chip-rm') : null;
      if (!rm) return;
      var idx = Number(rm.getAttribute('data-idx'));
      var m = (state.pendingMentions || [])[idx];
      if (m && elMsgInput && m.display) {
        elMsgInput.value = elMsgInput.value.split('@' + m.display + ' ').join('').split('@' + m.display).join('');
      }
      state.pendingMentions.splice(idx, 1);
      renderMentionChips();
      if (elMsgInput) elMsgInput.focus();
    });
  }
  if (elMentionBtn) {
    elMentionBtn.addEventListener('click', function (ev) {
      ev.stopPropagation();
      if (!elMsgInput || !canMentionInComposer()) return;
      if (elMentionPop && !elMentionPop.classList.contains('d-none')) {
        closeMentionPop();
        return;
      }
      var cur = detectMentionTrigger();
      if (cur) {
        openMentionPop(cur);
        elMsgInput.focus();
        return;
      }
      var val = elMsgInput.value;
      var pos = elMsgInput.selectionStart != null ? elMsgInput.selectionStart : val.length;
      var needSpace = pos > 0 && !/[\s(]$/.test(val.slice(0, pos));
      var ins = needSpace ? ' @' : '@';
      elMsgInput.value = val.slice(0, pos) + ins + val.slice(pos);
      var newPos = pos + ins.length;
      elMsgInput.setSelectionRange(newPos, newPos);
      elMsgInput.focus();
      var trg = detectMentionTrigger();
      if (trg) openMentionPop(trg);
    });
  }
  document.getElementById('waQuickBtn').addEventListener('click', function () {
    if (elQuickPop.classList.contains('d-none')) showQuickPop('');
    else elQuickPop.classList.add('d-none');
  });

  if (elFmtToggleBtn && elFmtBar) {
    elFmtToggleBtn.addEventListener('click', function () {
      var show = elFmtBar.classList.contains('d-none');
      elFmtBar.classList.toggle('d-none', !show);
      elFmtToggleBtn.classList.toggle('is-active', show);
      if (elMsgInput) elMsgInput.focus();
    });
  }

  if (elDevTrigger) {
    elDevTrigger.addEventListener('click', function (ev) {
      var clr = ev.target && ev.target.closest ? ev.target.closest('.wa-dev-clear') : null;
      if (clr) {
        ev.stopPropagation();
        state.sessionId = 0;
        setDeviceMenuOpen(false);
        renderSessionsUI();
        pollNow(false, false, false);
        return;
      }
      if (state.sessions.length < 2) return;
      ev.stopPropagation();
      var tp = document.getElementById('waTagPop');
      if (tp) tp.classList.add('d-none');
      setDeviceMenuOpen(!state.deviceMenuOpen);
    });
    elDevTrigger.addEventListener('keydown', function (ev) {
      var clr = ev.target && ev.target.closest ? ev.target.closest('.wa-dev-clear') : null;
      if (clr && (ev.key === 'Enter' || ev.key === ' ')) {
        ev.preventDefault();
        ev.stopPropagation();
        state.sessionId = 0;
        setDeviceMenuOpen(false);
        renderSessionsUI();
        pollNow(false, false, false);
      }
    });
  }
  if (elDevMenu) {
    elDevMenu.addEventListener('click', function (ev) {
      var opt = ev.target && ev.target.closest ? ev.target.closest('.wa-dev-opt') : null;
      if (opt) {
        ev.stopPropagation();
        state.sessionId = Number(opt.getAttribute('data-sid') || 0);
        setDeviceMenuOpen(false);
        renderSessionsUI();
        pollNow(false, false, false);
        return;
      }
      var ftr = ev.target && ev.target.closest ? ev.target.closest('.wa-dev-menu-ftr') : null;
      if (!ftr) ev.stopPropagation();
    });
  }

  document.addEventListener('click', function () {
    var tp = document.getElementById('waTagPop');
    if (tp) tp.classList.add('d-none');
    var rp = document.getElementById('waReactPop');
    if (rp) rp.classList.add('d-none');
    if (state.deviceMenuOpen) setDeviceMenuOpen(false);
    closeMentionPop();
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') {
      var rp = document.getElementById('waReactPop');
      if (rp) rp.classList.add('d-none');
      if (state.deviceMenuOpen) {
        setDeviceMenuOpen(false);
        if (elDevTrigger) elDevTrigger.focus();
      }
    }
  });

  // Note mode, File attach, Quote clear
  document.getElementById('waNoteToggleBtn').addEventListener('click', function () {
    state.isNoteMode = !state.isNoteMode;
    this.classList.toggle('is-active', state.isNoteMode);
    if (elCompBox) elCompBox.classList.toggle('is-note', state.isNoteMode);
    if (elNoteBanner) elNoteBanner.classList.toggle('d-none', !state.isNoteMode);
    syncMentionButtonVisibility();
    closeMentionPop();
    renderMentionChips();
    elMsgInput.placeholder = state.isNoteMode
      ? 'Tulis CATATAN INTERNAL (ketik @ untuk tag tim)...'
      : 'Ketik pesan, /shortcut, atau @tag...';
    elMsgInput.focus();
  });
  document.getElementById('waAttachBtn').addEventListener('click', function () { elFileInput.click(); });
  elFileInput.addEventListener('change', function () {
    var f = elFileInput.files && elFileInput.files[0];
    if (f) {
      setPendingMediaFile(f);
    } else {
      clearPendingMediaFile();
    }
  });
  document.getElementById('waFileClear').addEventListener('click', function () {
    clearPendingMediaFile();
  });

  // A1: Paste screenshot (Ctrl+V) & Drag-and-Drop file di kolom chat
  function handleClipboardPaste(ev) {
    if (!state.convId || state.isNoteMode) return;
    var canReply = state.activeConv && CAN_REPLY_GLOBAL && Number(state.activeConv.can_reply || 0) === 1;
    if (!canReply) return;
    var cd = ev.clipboardData || (ev.originalEvent && ev.originalEvent.clipboardData);
    if (!cd || !cd.items) return;
    for (var i = 0; i < cd.items.length; i++) {
      var item = cd.items[i];
      if (item && item.kind === 'file' && item.type && item.type.indexOf('image/') === 0) {
        var blob = item.getAsFile();
        if (blob) {
          ev.preventDefault();
          var ext = (item.type.split('/')[1] || 'png').replace(/[^a-z0-9]/gi, '') || 'png';
          var fname = 'screenshot_' + Date.now() + '.' + ext;
          var pFile = (typeof File === 'function') ? new File([blob], fname, { type: item.type }) : blob;
          setPendingMediaFile(pFile);
          showJumpToast('Screenshot siap dikirim — tambah caption atau tekan Kirim.', 2400);
          if (elMsgInput) elMsgInput.focus();
          return;
        }
      }
    }
  }
  if (elMsgInput) elMsgInput.addEventListener('paste', handleClipboardPaste);
  if (elColChat) {
    elColChat.addEventListener('paste', handleClipboardPaste);
    var dragDepth = 0;
    elColChat.addEventListener('dragenter', function (ev) {
      if (!state.convId || !ev.dataTransfer || Array.prototype.indexOf.call(ev.dataTransfer.types || [], 'Files') === -1) return;
      ev.preventDefault();
      dragDepth++;
      if (elDropOverlay) elDropOverlay.classList.remove('d-none');
    });
    elColChat.addEventListener('dragover', function (ev) {
      if (!state.convId || !ev.dataTransfer || Array.prototype.indexOf.call(ev.dataTransfer.types || [], 'Files') === -1) return;
      ev.preventDefault();
    });
    elColChat.addEventListener('dragleave', function (ev) {
      dragDepth = Math.max(0, dragDepth - 1);
      if (dragDepth === 0 && elDropOverlay) elDropOverlay.classList.add('d-none');
    });
    elColChat.addEventListener('drop', function (ev) {
      dragDepth = 0;
      if (elDropOverlay) elDropOverlay.classList.add('d-none');
      if (!state.convId) return;
      var files = ev.dataTransfer && ev.dataTransfer.files;
      if (!files || !files.length) return;
      ev.preventDefault();
      var canReply = state.activeConv && CAN_REPLY_GLOBAL && Number(state.activeConv.can_reply || 0) === 1;
      if (!canReply) {
        showJumpToast('Akses Anda pada nomor ini bersifat Pantau Saja.', 2500);
        return;
      }
      if (state.isNoteMode) {
        showJumpToast('Matikan Mode Catatan Internal terlebih dahulu untuk mengirim file.', 2500);
        return;
      }
      setPendingMediaFile(files[0]);
      if (elMsgInput) elMsgInput.focus();
    });
  }
  document.getElementById('waQuoteClear').addEventListener('click', function () {
    state.quotedWamid = '';
    elQuoteBar.classList.add('d-none');
    elQuoteBar.removeAttribute('data-jump-wamid');
  });
  if (elQuotePreviewClick) {
    elQuotePreviewClick.addEventListener('click', function () {
      var targetWamid = state.quotedWamid || elQuoteBar.getAttribute('data-jump-wamid') || '';
      if (targetWamid) jumpToWaMessage(targetWamid);
    });
  }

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

  if (elPinBtn) {
    elPinBtn.addEventListener('click', function () {
      if (!state.convId || !state.activeConv) return;
      var isPin = Number(state.activeConv.is_pinned) === 1;
      postAction({ action: isPin ? 'unpin' : 'pin', conv_id: state.convId }).then(function (r) {
        if (!r || !r.ok) {
          showJumpToast((r && r.error) || 'Gagal mengubah pin chat.', 2400);
          return;
        }
        if (state.activeConv) {
          state.activeConv.is_pinned = Number(r.is_pinned || 0);
          applyActiveConvHeader(state.activeConv);
        }
        showJumpToast(Number(r.is_pinned) === 1 ? 'Percakapan disematkan di atas daftar.' : 'Sematan percakapan dilepas.', 2000);
        pollNow(false, false, false);
      });
    });
  }

  if (elMarkUnreadBtn) {
    elMarkUnreadBtn.addEventListener('click', function () {
      if (!state.convId || !state.activeConv) return;
      var targetCid = state.convId;
      postAction({ action: 'mark_unread', conv_id: targetCid }).then(function (r) {
        if (!r || !r.ok) {
          showJumpToast((r && r.error) || 'Gagal menandai belum dibaca.', 2400);
          return;
        }
        state.convId = 0;
        applyActiveConvHeader(null);
        elGrid.classList.remove('mobile-chat-open');
        document.body.classList.remove('wa-mobile-chat-open');
        pollNow(false, false, false);
      });
    });
  }

  // B4: Modal Preview & Simpan Form Pemesanan Travel dari Bubble Chat WA
  function formatImpRupiah(val) {
    var num = Math.max(0, Math.round(Number(val || 0)));
    if (!num) return '0';
    return String(num).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

  function parseImpRupiah(str) {
    var digits = String(str || '').replace(/[^\d]/g, '');
    return digits ? Number(digits) : 0;
  }

  function syncImpStatusBadge() {
    var stBadge = document.getElementById('waImpStatusBadge');
    if (!stBadge) return;
    var g = state.activeImportGeo || {};
    var okGeo = Boolean(Number(g.pkId || 0) > 0 && Number(g.dlId || 0) > 0);
    var hasNameOrPhone = Boolean(
      (document.getElementById('waImpName') && document.getElementById('waImpName').value.trim()) ||
      (document.getElementById('waImpPhone') && document.getElementById('waImpPhone').value.trim())
    );
    var ready = okGeo && hasNameOrPhone;
    stBadge.textContent = ready ? '✓ Siap Simpan' : 'Perlu Dilengkapi';
    stBadge.className = 'badge ' + (ready ? 'bg-success-subtle text-success-emphasis' : 'bg-warning-subtle text-warning-emphasis');
  }

  function renderImpGeoPill(el, distId, label, isManual) {
    if (!el) return;
    if (Number(distId || 0) > 0 && label) {
      el.innerHTML = '<i class="bi bi-check-circle-fill"></i><span>' + esc(label) + '</span>'
        + (isManual ? '<span class="badge bg-primary-subtle text-primary-emphasis ms-1" style="font-size:.63rem">Manual</span>' : '');
      el.className = 'wa-imp-geo-pill bg-success-subtle text-success-emphasis';
    } else {
      el.innerHTML = '<i class="bi bi-exclamation-circle-fill"></i><span>Kecamatan belum terdeteksi — klik Ubah atau lengkapi alamat</span>';
      el.className = 'wa-imp-geo-pill bg-warning-subtle text-warning-emphasis';
    }
  }

  function syncImpMissingBox() {
    var elMissBox = document.getElementById('waImpMissBox');
    if (!elMissBox) return;
    var g = state.activeImportGeo || {};
    var miss = [];
    if (Number(g.pkId || 0) <= 0) miss.push('Kecamatan titik jemput (klik Ubah atau lengkapi alamat)');
    if (Number(g.dlId || 0) <= 0) miss.push('Kecamatan titik tujuan (klik Ubah atau lengkapi alamat)');
    if (miss.length) {
      elMissBox.textContent = 'Mohon lengkapi dulu sebelum simpan: ' + miss.join('; ');
      elMissBox.classList.remove('d-none');
    } else {
      elMissBox.textContent = '';
      elMissBox.classList.add('d-none');
    }
  }

  function refreshImportGeoLive(forceSide) {
    if (!state.activeImportCtx) return;
    var pkEl = document.getElementById('waImpPickup');
    var dlEl = document.getElementById('waImpDelivery');
    var pkB = document.getElementById('waImpPkBadge');
    var dlB = document.getElementById('waImpDlBadge');
    if (!pkEl || !dlEl) return;
    var g = state.activeImportGeo || { pkId: 0, pkLabel: '', pkManual: false, dlId: 0, dlLabel: '', dlManual: false };
    var updatePk = forceSide === 'pk' || (!forceSide && !g.pkManual);
    var updateDl = forceSide === 'dl' || (!forceSide && !g.dlManual);
    if (!updatePk && !updateDl) return;

    var reqSeq = ++state.importGeoSeq;
    fetch(IMPORT_FORM_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        csrf_token: CSRF,
        action: 'resolve_geo',
        conv_id: state.activeImportCtx.convId,
        msg_id: state.activeImportCtx.msgId,
        pickup_address: pkEl.value.trim(),
        delivery_address: dlEl.value.trim()
      })
    }).then(function (r) { return r.json(); })
      .then(function (d) {
        if (reqSeq !== state.importGeoSeq || !d || !d.ok) return;
        var cur = state.activeImportGeo || { pkId: 0, pkLabel: '', pkManual: false, dlId: 0, dlLabel: '', dlManual: false };
        if (updatePk) {
          cur.pkId = Number(d.pickup_dist_id || 0);
          cur.pkLabel = String(d.pickup_geo_label || '');
          cur.pkManual = false;
          renderImpGeoPill(pkB, cur.pkId, cur.pkLabel, false);
        }
        if (updateDl) {
          cur.dlId = Number(d.delivery_dist_id || 0);
          cur.dlLabel = String(d.delivery_geo_label || '');
          cur.dlManual = false;
          renderImpGeoPill(dlB, cur.dlId, cur.dlLabel, false);
        }
        state.activeImportGeo = cur;
        syncImpMissingBox();
        syncImpStatusBadge();
      }).catch(function () {});
  }

  function runImpDistrictSearch(side) {
    if (!state.activeImportCtx) return;
    var searchEl = document.getElementById(side === 'pk' ? 'waImpPkSearch' : 'waImpDlSearch');
    var resEl = document.getElementById(side === 'pk' ? 'waImpPkResults' : 'waImpDlResults');
    if (!searchEl || !resEl) return;
    var q = searchEl.value.trim();
    if (q.length < 2) {
      resEl.innerHTML = '<div class="text-muted px-1 py-1" style="font-size:.72rem">Ketik minimal 2 huruf nama kecamatan atau kota...</div>';
      return;
    }
    resEl.innerHTML = '<div class="text-muted px-1 py-1" style="font-size:.72rem">Mencari wilayah...</div>';
    var seqKey = side === 'pk' ? 'pkSearchSeq' : 'dlSearchSeq';
    var mySeq = Number(state[seqKey] || 0) + 1;
    state[seqKey] = mySeq;

    fetch(IMPORT_FORM_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        csrf_token: CSRF,
        action: 'search_district',
        conv_id: state.activeImportCtx.convId,
        msg_id: state.activeImportCtx.msgId,
        q: q
      })
    }).then(function (r) { return r.json(); })
      .then(function (d) {
        if (mySeq !== state[seqKey] || !d || !d.ok) return;
        var items = Array.isArray(d.items) ? d.items : [];
        if (!items.length) {
          resEl.innerHTML = '<div class="text-muted px-1 py-1" style="font-size:.72rem">Wilayah tidak ditemukan.</div>';
          return;
        }
        var html = '';
        items.forEach(function (it) {
          html += '<button type="button" class="wa-imp-geo-item" data-geo-pick-side="' + side + '" data-dist-id="' + Number(it.id || 0) + '" data-dist-label="' + esc(it.label || '') + '">'
            + '<div class="fw-semibold">' + esc(it.district_name || '') + '</div>'
            + '<div class="text-muted" style="font-size:.69rem">' + esc([it.city_name, it.province_name].filter(Boolean).join(' · ')) + '</div>'
            + '</button>';
        });
        resEl.innerHTML = html;
      }).catch(function () {
        if (mySeq === state[seqKey]) {
          resEl.innerHTML = '<div class="text-danger px-1 py-1" style="font-size:.72rem">Gagal memuat daftar wilayah.</div>';
        }
      });
  }

  function buildImportFormPrefillText() {
    var lines = ['*FORM PESANAN — TRAVEL*'];
    var g = state.activeImportGeo || {};
    var nm = document.getElementById('waImpName') ? document.getElementById('waImpName').value.trim() : '';
    var ph = document.getElementById('waImpPhone') ? document.getElementById('waImpPhone').value.trim() : '';
    var dt = document.getElementById('waImpDate') ? document.getElementById('waImpDate').value.trim() : '';
    var tm = document.getElementById('waImpTime') ? document.getElementById('waImpTime').value.trim() : '';
    var st = document.getElementById('waImpSeats') ? document.getElementById('waImpSeats').value.trim() : '1';
    var pk = document.getElementById('waImpPickup') ? document.getElementById('waImpPickup').value.trim() : '';
    var dl = document.getElementById('waImpDelivery') ? document.getElementById('waImpDelivery').value.trim() : '';
    var pr = document.getElementById('waImpPrice') ? parseImpRupiah(document.getElementById('waImpPrice').value) : 0;
    var nt = document.getElementById('waImpNote') ? document.getElementById('waImpNote').value.trim() : '';
    if (g.pkLabel && pk && pk.toLowerCase().indexOf(g.pkLabel.split(',')[0].trim().toLowerCase()) === -1) {
      pk += ', ' + g.pkLabel;
    }
    if (g.dlLabel && dl && dl.toLowerCase().indexOf(g.dlLabel.split(',')[0].trim().toLowerCase()) === -1) {
      dl += ', ' + g.dlLabel;
    }
    if (nm) lines.push('Nama: ' + nm);
    if (ph) lines.push('No. HP: ' + ph);
    if (dt || tm) lines.push('Tanggal / Jam: ' + [dt, tm].filter(Boolean).join(' '));
    if (st) lines.push('Jumlah: ' + st + ' kursi');
    if (pk) lines.push('Jemput: ' + pk);
    if (dl) lines.push('Tujuan: ' + dl);
    if (pr > 0) lines.push('Tarif: Rp ' + formatImpRupiah(pr));
    if (nt) lines.push('Catatan: ' + nt);
    return lines.join('\n');
  }

  function openImportFormModal(msgId) {
    if (!elImportModalEl || !state.convId || !msgId) return;
    state.activeImportCtx = { convId: state.convId, msgId: msgId, fallbackUrl: APP + '/pages/travel/bookings/form.php' };
    state.activeImportGeo = { pkId: 0, pkLabel: '', pkManual: false, dlId: 0, dlLabel: '', dlManual: false };
    state.importGeoSeq = Number(state.importGeoSeq || 0) + 1;

    var elLoad = document.getElementById('waImpLoading');
    var elErr = document.getElementById('waImpErr');
    var elDupBox = document.getElementById('waImpDupBox');
    var elDupLink = document.getElementById('waImpDupLink');
    var elMissBox = document.getElementById('waImpMissBox');
    var elFields = document.getElementById('waImpFields');
    var elFooter = document.getElementById('waImpFooter');
    var elSuccess = document.getElementById('waImpSuccessBox');
    var elRawDet = document.getElementById('waImpRawDetails');
    var elRawTxt = document.getElementById('waImpRawText');
    var elForceDup = document.getElementById('waImpForceDup');
    var elSubmit = document.getElementById('waImpSubmitBtn');
    var elBadge = document.getElementById('waImpStatusBadge');

    ['waImpPkPicker', 'waImpDlPicker'].forEach(function (pid) {
      var pe = document.getElementById(pid);
      if (pe) pe.classList.add('d-none');
    });
    ['waImpPkSearch', 'waImpDlSearch'].forEach(function (sid) {
      var se = document.getElementById(sid);
      if (se) se.value = '';
    });
    ['waImpPkResults', 'waImpDlResults'].forEach(function (rid) {
      var re = document.getElementById(rid);
      if (re) re.innerHTML = '';
    });

    if (elErr) { elErr.classList.add('d-none'); elErr.textContent = ''; }
    if (elDupBox) elDupBox.classList.add('d-none');
    if (elDupLink) elDupLink.classList.add('d-none');
    if (elMissBox) { elMissBox.classList.add('d-none'); elMissBox.textContent = ''; }
    if (elSuccess) elSuccess.classList.add('d-none');
    if (elFooter) elFooter.classList.remove('d-none');
    if (elRawDet) { elRawDet.classList.add('d-none'); elRawDet.open = false; }
    if (elRawTxt) elRawTxt.textContent = '';
    if (elForceDup) elForceDup.checked = false;
    if (elLoad) elLoad.classList.remove('d-none');
    if (elFields) elFields.classList.add('d-none');
    if (elSubmit) elSubmit.disabled = true;
    if (elBadge) {
      elBadge.textContent = 'Memuat...';
      elBadge.className = 'badge bg-secondary-subtle text-secondary-emphasis';
    }

    if (window.bootstrap) {
      window.bootstrap.Modal.getOrCreateInstance(elImportModalEl).show();
    }

    fetch(IMPORT_FORM_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ csrf_token: CSRF, action: 'preview', conv_id: state.convId, msg_id: msgId })
    }).then(function (r) { return r.json(); })
      .then(function (d) {
        if (elLoad) elLoad.classList.add('d-none');
        if (!d || !d.ok || !d.parsed) {
          if (elBadge) elBadge.classList.add('d-none');
          if (elErr) {
            elErr.textContent = (d && d.error) || 'Gagal membaca format pemesanan.';
            elErr.classList.remove('d-none');
          }
          return;
        }
        var p = d.parsed;
        if (d.fallback_form_url) state.activeImportCtx.fallbackUrl = d.fallback_form_url;
        if (elFields) elFields.classList.remove('d-none');
        if (elSubmit) elSubmit.disabled = false;

        if (d.raw_body && elRawDet && elRawTxt) {
          elRawTxt.textContent = d.raw_body;
          elRawDet.classList.remove('d-none');
        }

        document.getElementById('waImpName').value = p.passenger_name || '';
        document.getElementById('waImpPhone').value = p.passenger_phone || '';
        document.getElementById('waImpDate').value = p.date || '';
        document.getElementById('waImpTime').value = p.time || '08:00';
        document.getElementById('waImpCat').value = ['REG', 'PKT', 'CMB', 'CHC'].indexOf(p.category_code) !== -1 ? p.category_code : 'REG';
        document.getElementById('waImpSeats').value = String(p.seats || 1);
        document.getElementById('waImpPickup').value = p.pickup_address || '';
        document.getElementById('waImpDelivery').value = p.delivery_address || '';
        document.getElementById('waImpPrice').value = formatImpRupiah(p.total_price || 0);
        document.getElementById('waImpNote').value = p.note || '';

        state.activeImportGeo = {
          pkId: Number(p.pickup_dist_id || 0),
          pkLabel: String(p.pickup_geo_label || ''),
          pkManual: false,
          dlId: Number(p.delivery_dist_id || 0),
          dlLabel: String(p.delivery_geo_label || ''),
          dlManual: false
        };
        renderImpGeoPill(document.getElementById('waImpPkBadge'), p.pickup_dist_id, p.pickup_geo_label, false);
        renderImpGeoPill(document.getElementById('waImpDlBadge'), p.delivery_dist_id, p.delivery_geo_label, false);
        syncImpStatusBadge();

        if (d.duplicate && elDupBox) {
          document.getElementById('waImpDupText').innerHTML = '#' + esc(d.duplicate.document_number) + ' (' + esc(d.duplicate.date) + ' ' + esc(d.duplicate.time) + ' · ' + esc(d.duplicate.status) + ')';
          if (elDupLink && d.duplicate.detail_url) {
            elDupLink.href = d.duplicate.detail_url;
            elDupLink.classList.remove('d-none');
          }
          elDupBox.classList.remove('d-none');
        }
        if (Array.isArray(d.missing) && d.missing.length && elMissBox) {
          elMissBox.textContent = 'Mohon lengkapi dulu sebelum simpan: ' + d.missing.join('; ');
          elMissBox.classList.remove('d-none');
        }
      })
      .catch(function () {
        if (elLoad) elLoad.classList.add('d-none');
        if (elBadge) elBadge.classList.add('d-none');
        if (elErr) {
          elErr.textContent = 'Gagal terhubung ke server parsing form.';
          elErr.classList.remove('d-none');
        }
      });
  }

  ['pk', 'dl'].forEach(function (side) {
    var editBtn = document.getElementById(side === 'pk' ? 'waImpPkEditBtn' : 'waImpDlEditBtn');
    var pickerEl = document.getElementById(side === 'pk' ? 'waImpPkPicker' : 'waImpDlPicker');
    var searchEl = document.getElementById(side === 'pk' ? 'waImpPkSearch' : 'waImpDlSearch');
    var resEl = document.getElementById(side === 'pk' ? 'waImpPkResults' : 'waImpDlResults');
    var autoBtn = pickerEl ? pickerEl.querySelector('[data-geo-auto]') : null;
    var sTimer = null;

    if (editBtn && pickerEl) {
      editBtn.addEventListener('click', function () {
        var isHidden = pickerEl.classList.contains('d-none');
        pickerEl.classList.toggle('d-none', !isHidden);
        if (isHidden && searchEl) {
          var g = state.activeImportGeo || {};
          var curLbl = side === 'pk' ? (g.pkLabel || '') : (g.dlLabel || '');
          if (!searchEl.value.trim() && curLbl) {
            searchEl.value = curLbl.split(',')[0].trim();
          }
          searchEl.focus();
          searchEl.select();
          if (searchEl.value.trim().length >= 2) {
            runImpDistrictSearch(side);
          }
        }
      });
    }
    if (searchEl) {
      searchEl.addEventListener('input', function () {
        clearTimeout(sTimer);
        sTimer = setTimeout(function () { runImpDistrictSearch(side); }, 250);
      });
    }
    if (autoBtn && pickerEl) {
      autoBtn.addEventListener('click', function () {
        pickerEl.classList.add('d-none');
        refreshImportGeoLive(side);
      });
    }
    if (resEl && pickerEl) {
      resEl.addEventListener('click', function (ev) {
        var itemBtn = ev.target && ev.target.closest ? ev.target.closest('[data-geo-pick-side]') : null;
        if (!itemBtn) return;
        var distId = Number(itemBtn.getAttribute('data-dist-id') || 0);
        var distLabel = String(itemBtn.getAttribute('data-dist-label') || '');
        var cur = state.activeImportGeo || { pkId: 0, pkLabel: '', pkManual: false, dlId: 0, dlLabel: '', dlManual: false };
        if (side === 'pk') {
          cur.pkId = distId;
          cur.pkLabel = distLabel;
          cur.pkManual = true;
          renderImpGeoPill(document.getElementById('waImpPkBadge'), cur.pkId, cur.pkLabel, true);
        } else {
          cur.dlId = distId;
          cur.dlLabel = distLabel;
          cur.dlManual = true;
          renderImpGeoPill(document.getElementById('waImpDlBadge'), cur.dlId, cur.dlLabel, true);
        }
        state.activeImportGeo = cur;
        pickerEl.classList.add('d-none');
        syncImpMissingBox();
        syncImpStatusBadge();
      });
    }
  });

  var elImpPriceInput = document.getElementById('waImpPrice');
  if (elImpPriceInput) {
    elImpPriceInput.addEventListener('input', function () {
      var rawNum = parseImpRupiah(elImpPriceInput.value);
      elImpPriceInput.value = rawNum > 0 ? formatImpRupiah(rawNum) : '';
    });
    elImpPriceInput.addEventListener('blur', function () {
      elImpPriceInput.value = formatImpRupiah(parseImpRupiah(elImpPriceInput.value));
    });
  }
  var impGeoTimer = null;
  ['waImpPickup', 'waImpDelivery'].forEach(function (id) {
    var elAddr = document.getElementById(id);
    if (!elAddr) return;
    elAddr.addEventListener('input', function () {
      clearTimeout(impGeoTimer);
      impGeoTimer = setTimeout(refreshImportGeoLive, 450);
    });
    elAddr.addEventListener('blur', function () {
      clearTimeout(impGeoTimer);
      refreshImportGeoLive();
    });
  });
  ['waImpName', 'waImpPhone'].forEach(function (id) {
    var elInp = document.getElementById(id);
    if (elInp) elInp.addEventListener('input', syncImpStatusBadge);
  });
  var elImpFallbackBtn = document.getElementById('waImpFallbackBtn');
  if (elImpFallbackBtn) {
    elImpFallbackBtn.addEventListener('click', function () {
      try {
        sessionStorage.setItem('vst_wa_ai_prefill', buildImportFormPrefillText());
      } catch (e) {}
      var baseUrl = (state.activeImportCtx && state.activeImportCtx.fallbackUrl) || (APP + '/pages/travel/bookings/form.php');
      window.open(baseUrl + (baseUrl.indexOf('?') === -1 ? '?' : '&') + 'from_wa=1', '_blank');
    });
  }

  var elImpForm = document.getElementById('waImportFormEl');
  if (elImpForm) {
    elImpForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (!state.activeImportCtx) return;
      var elErr = document.getElementById('waImpErr');
      var elDupBox = document.getElementById('waImpDupBox');
      var elDupLink = document.getElementById('waImpDupLink');
      var elMissBox = document.getElementById('waImpMissBox');
      var elFields = document.getElementById('waImpFields');
      var elFooter = document.getElementById('waImpFooter');
      var elSuccess = document.getElementById('waImpSuccessBox');
      var elSubmit = document.getElementById('waImpSubmitBtn');
      var elBadge = document.getElementById('waImpStatusBadge');

      if (elErr) { elErr.classList.add('d-none'); elErr.textContent = ''; }
      if (elSubmit) elSubmit.disabled = true;

      var paxName = document.getElementById('waImpName').value.trim();
      var depDate = document.getElementById('waImpDate').value.trim();
      var depTime = document.getElementById('waImpTime').value.trim();
      var pkAddr = document.getElementById('waImpPickup').value.trim();
      var dlAddr = document.getElementById('waImpDelivery').value.trim();
      var priceNum = parseImpRupiah(document.getElementById('waImpPrice').value);
      var geoState = state.activeImportGeo || {};

      fetch(IMPORT_FORM_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          csrf_token: CSRF,
          action: 'commit',
          conv_id: state.activeImportCtx.convId,
          msg_id: state.activeImportCtx.msgId,
          passenger_name: paxName,
          passenger_phone: document.getElementById('waImpPhone').value.trim(),
          date: depDate,
          time: depTime,
          category_code: document.getElementById('waImpCat').value,
          seats: Number(document.getElementById('waImpSeats').value || 1),
          pickup_address: pkAddr,
          delivery_address: dlAddr,
          pickup_district_id: Number(geoState.pkId || 0),
          delivery_district_id: Number(geoState.dlId || 0),
          total_price: priceNum,
          note: document.getElementById('waImpNote').value.trim(),
          force_duplicate: document.getElementById('waImpForceDup').checked ? 1 : 0
        })
      }).then(function (r) {
        return r.text().then(function (t) {
          try { return JSON.parse(t); } catch (e) { return { ok: false, error: 'Respons server tidak valid (HTTP ' + r.status + ')' }; }
        });
      }).then(function (res) {
        if (elSubmit) elSubmit.disabled = false;
        if (!res || !res.ok) {
          if (res && res.duplicate && elDupBox) {
            document.getElementById('waImpDupText').innerHTML = '#' + esc(res.duplicate.document_number) + ' (' + esc(res.duplicate.date) + ' ' + esc(res.duplicate.time) + ')';
            if (elDupLink && res.duplicate.detail_url) {
              elDupLink.href = res.duplicate.detail_url;
              elDupLink.classList.remove('d-none');
            }
            elDupBox.classList.remove('d-none');
          }
          if (elErr) {
            elErr.textContent = (res && res.error) || 'Gagal menyimpan booking.';
            elErr.classList.remove('d-none');
          }
          return;
        }

        if (elDupBox) elDupBox.classList.add('d-none');
        if (elMissBox) elMissBox.classList.add('d-none');
        if (elFields) elFields.classList.add('d-none');
        if (elFooter) elFooter.classList.add('d-none');
        if (elBadge) {
          elBadge.textContent = 'Tersimpan';
          elBadge.className = 'badge bg-success-subtle text-success-emphasis';
        }
        if (elSuccess) {
          var elDoc = document.getElementById('waImpSuccDoc');
          var elMeta = document.getElementById('waImpSuccMeta');
          var elDet = document.getElementById('waImpSuccDetailBtn');
          if (elDoc) elDoc.textContent = '#' + String(res.document_number || '');
          if (elMeta) elMeta.textContent = [paxName, depDate + ' ' + depTime, priceNum > 0 ? ('Rp ' + formatImpRupiah(priceNum)) : ''].filter(Boolean).join(' · ');
          if (elDet && res.detail_url) {
            elDet.href = res.detail_url;
            elDet.classList.remove('d-none');
          } else if (elDet) {
            elDet.classList.add('d-none');
          }
          elSuccess.classList.remove('d-none');
        }
        pollNow(false, true, false);
        showJumpToast('Booking Travel #' + (res.document_number || '') + ' berhasil disimpan!', 3500);
      }).catch(function () {
        if (elSubmit) elSubmit.disabled = false;
        if (elErr) {
          elErr.textContent = 'Koneksi gagal saat menyimpan booking.';
          elErr.classList.remove('d-none');
        }
      });
    });
  }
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
      if (state.soundEnabled) playNotifSound('wa_web', true);
    });
  }
  function renderSoundDeviceList() {
    if (!elSoundDeviceList) return;
    if (!Array.isArray(state.sessions) || !state.sessions.length) {
      elSoundDeviceList.innerHTML = '<div class="text-muted text-center py-3">Belum ada perangkat WhatsApp yang terdaftar.</div>';
      return;
    }
    var presetKeys = Object.keys(WA_SOUND_PRESETS || {});
    var html = '';
    state.sessions.forEach(function (s) {
      var curSnd = (s.notif_sound && WA_SOUND_PRESETS[s.notif_sound]) ? s.notif_sound : 'wa_web';
      var isConn = s.status === 'connected';
      var optHtml = '';
      presetKeys.forEach(function (pk) {
        var meta = WA_SOUND_PRESETS[pk] || {};
        optHtml += '<option value="' + esc(pk) + '"' + (curSnd === pk ? ' selected' : '') + '>' + esc(meta.label || pk) + '</option>';
      });
      html += '<div class="wa-imp-section mb-0">'
        + '<div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">'
        +   '<div class="min-w-0">'
        +     '<div class="fw-semibold d-flex align-items-center gap-2">'
        +       '<span class="wa-dot ' + (isConn ? 'connected' : 'disconnected') + '"></span>'
        +       '<span class="text-truncate">' + esc(s.label || ('Device #' + s.id)) + '</span>'
        +     '</div>'
        +     '<div class="text-muted" style="font-size:.72rem">' + esc(s.phone_number || 'Belum tertaut') + ' &middot; <span data-sound-desc-sid="' + s.id + '">' + esc((WA_SOUND_PRESETS[curSnd] && WA_SOUND_PRESETS[curSnd].desc) || '') + '</span></div>'
        +   '</div>'
        +   '<div class="d-flex align-items-center gap-1 flex-shrink-0">'
        +     '<select class="form-select form-select-sm" style="min-width:190px" data-sound-sid="' + s.id + '"' + (CAN_MANAGE_WA ? '' : ' disabled') + '>' + optHtml + '</select>'
        +     '<button type="button" class="btn btn-sm btn-outline-primary px-2" data-sound-test-sid="' + s.id + '" title="Putar contoh suara nada ini"><i class="bi bi-play-fill"></i> Tes</button>'
        +   '</div>'
        + '</div>'
        + '</div>';
    });
    elSoundDeviceList.innerHTML = html;
  }
  if (elSoundVolRange && elSoundVolLabel) {
    var initPct = Math.round(Number(state.soundVolume || 0.7) * 100);
    elSoundVolRange.value = String(initPct);
    elSoundVolLabel.textContent = initPct + '%';
    elSoundVolRange.addEventListener('input', function () {
      var pct = Math.max(20, Math.min(100, Number(elSoundVolRange.value || 70)));
      state.soundVolume = pct / 100;
      localStorage.setItem('vst_wa_sound_vol', String(state.soundVolume));
      elSoundVolLabel.textContent = pct + '%';
    });
    elSoundVolRange.addEventListener('change', function () {
      playNotifSound('wa_web', true);
    });
  }
  if (elSoundSettingsBtn && elSoundModalEl) {
    elSoundSettingsBtn.addEventListener('click', function () {
      renderSoundDeviceList();
      if (window.bootstrap) {
        window.bootstrap.Modal.getOrCreateInstance(elSoundModalEl).show();
      }
    });
  }
  if (elSoundDeviceList) {
    elSoundDeviceList.addEventListener('click', function (ev) {
      var tBtn = ev.target && ev.target.closest ? ev.target.closest('[data-sound-test-sid]') : null;
      if (!tBtn) return;
      var sid = Number(tBtn.getAttribute('data-sound-test-sid') || 0);
      var sel = elSoundDeviceList.querySelector('select[data-sound-sid="' + sid + '"]');
      var snd = sel ? sel.value : 'wa_web';
      if (snd === 'mute') {
        showJumpToast('Perangkat ini diset Hening (Tanpa Suara).', 1800);
        return;
      }
      playNotifSound(snd, true);
    });
    elSoundDeviceList.addEventListener('change', function (ev) {
      var sel = ev.target && ev.target.closest ? ev.target.closest('select[data-sound-sid]') : null;
      if (!sel) return;
      var sid = Number(sel.getAttribute('data-sound-sid') || 0);
      var snd = sel.value || 'wa_web';
      var descEl = elSoundDeviceList.querySelector('[data-sound-desc-sid="' + sid + '"]');
      if (descEl && WA_SOUND_PRESETS[snd]) {
        descEl.textContent = WA_SOUND_PRESETS[snd].desc || '';
      }
      if (snd !== 'mute') playNotifSound(snd, true);
      if (!CAN_MANAGE_WA || !sid) return;
      sel.disabled = true;
      fetch(ACT_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          csrf_token: CSRF,
          action: 'session_set_sound',
          session_id: sid,
          notif_sound: snd
        })
      }).then(function (r) { return r.json(); })
        .then(function (d) {
          sel.disabled = false;
          if (!d || !d.ok) {
            showJumpToast((d && d.error) || 'Gagal menyimpan nada perangkat.', 2400);
            return;
          }
          state.sessions.forEach(function (s) {
            if (Number(s.id) === sid) s.notif_sound = d.notif_sound || snd;
          });
          showJumpToast('Nada notifikasi perangkat disimpan!', 1800);
        })
        .catch(function () {
          sel.disabled = false;
          showJumpToast('Koneksi gagal saat menyimpan nada perangkat.', 2400);
        });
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
  var crmToggleBtn = document.getElementById('waToggleCrmBtn');
  function applyDesktopCrmState() {
    var openPref = localStorage.getItem('vst_wa_crm_open') !== '0';
    elGrid.classList.toggle('crm-collapsed', !openPref);
    if (crmToggleBtn && window.innerWidth >= 1200) {
      crmToggleBtn.classList.toggle('is-active', openPref);
    }
  }
  applyDesktopCrmState();

  document.getElementById('waBackMobile').addEventListener('click', function () {
    elGrid.classList.remove('mobile-chat-open');
    document.body.classList.remove('wa-mobile-chat-open');
  });
  if (crmToggleBtn) {
    crmToggleBtn.addEventListener('click', function () {
      if (window.innerWidth >= 1200) {
        var nextOpen = elGrid.classList.contains('crm-collapsed');
        elGrid.classList.toggle('crm-collapsed', !nextOpen);
        localStorage.setItem('vst_wa_crm_open', nextOpen ? '1' : '0');
        crmToggleBtn.classList.toggle('is-active', nextOpen);
      } else {
        elCrmPanel.classList.toggle('show-mobile');
      }
    });
  }
  document.getElementById('waCloseCrmMobile').addEventListener('click', function () {
    if (window.innerWidth >= 1200) {
      elGrid.classList.add('crm-collapsed');
      localStorage.setItem('vst_wa_crm_open', '0');
      if (crmToggleBtn) crmToggleBtn.classList.remove('is-active');
    } else {
      elCrmPanel.classList.remove('show-mobile');
    }
  });

  // Hapus Pesan (Inbox Saja vs Hapus untuk Semua di WhatsApp)
  var elDelModalEl = document.getElementById('waDeleteModal');
  var elDelPreview = document.getElementById('waDelPreview');
  var elDelHint = document.getElementById('waDelHint');
  var elDelErr = document.getElementById('waDelErr');
  var elDelEveryoneBtn = document.getElementById('waDelEveryoneBtn');
  var elDelLocalBtn = document.getElementById('waDelLocalBtn');
  var pendingDelMid = 0;

  function setDelButtonsDisabled(dis) {
    if (elDelEveryoneBtn) elDelEveryoneBtn.disabled = dis;
    if (elDelLocalBtn) elDelLocalBtn.disabled = dis;
  }

  function executeDeleteMessage(scope) {
    if (!pendingDelMid || !state.convId) return;
    var reqMid = pendingDelMid;
    var reqCid = state.convId;
    if (elDelErr) {
      elDelErr.textContent = '';
      elDelErr.classList.add('d-none');
    }
    setDelButtonsDisabled(true);
    fetch(ACT_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        csrf_token: CSRF,
        action: 'delete_message',
        conv_id: reqCid,
        message_id: reqMid,
        scope: scope
      })
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        setDelButtonsDisabled(false);
        if (!d.ok) {
          if (elDelErr) {
            elDelErr.textContent = d.error || 'Gagal menghapus pesan.';
            elDelErr.classList.remove('d-none');
          }
          return;
        }
        if (window.bootstrap && elDelModalEl) {
          var inst = window.bootstrap.Modal.getInstance(elDelModalEl);
          if (inst) inst.hide();
        }
        if (reqCid !== state.convId) return;
        if (scope === 'for_everyone') {
          markBubbleRevoked(reqMid);
        } else {
          var row = elMsgContainer.querySelector('[data-mid="' + reqMid + '"]');
          if (row) row.remove();
          var firstRow = elMsgContainer.querySelector('.wa-bubble-row');
          state.firstMsgId = firstRow ? Number(firstRow.getAttribute('data-mid') || 0) : 0;
          syncDateDividers();
        }
        pollNow(false, false, false);
      })
      .catch(function () {
        setDelButtonsDisabled(false);
        if (elDelErr) {
          elDelErr.textContent = 'Koneksi ke server terganggu saat menghapus pesan.';
          elDelErr.classList.remove('d-none');
        }
      });
  }

  if (elMsgContainer) {
    elMsgContainer.addEventListener('click', function (e) {
      var delBtn = e.target.closest('.wa-btn-delete');
      if (!delBtn) return;
      var row = delBtn.closest('.wa-bubble-row');
      if (!row) return;
      pendingDelMid = Number(delBtn.getAttribute('data-mid') || row.getAttribute('data-mid') || 0);
      if (!pendingDelMid) return;
      var dir = row.getAttribute('data-dir') || 'in';
      var typ = row.getAttribute('data-type') || 'text';
      var wamid = (row.getAttribute('data-wamid') || '').trim();
      var preview = row.getAttribute('data-qtxt') || 'Pesan';
      var canRevokeAll = (dir === 'out' && typ !== 'note' && typ !== 'deleted' && wamid !== '');

      if (elDelPreview) elDelPreview.textContent = preview;
      if (elDelErr) {
        elDelErr.textContent = '';
        elDelErr.classList.add('d-none');
      }
      setDelButtonsDisabled(false);
      if (elDelEveryoneBtn) elDelEveryoneBtn.classList.toggle('d-none', !canRevokeAll);
      if (elDelLocalBtn) {
        elDelLocalBtn.className = canRevokeAll ? 'btn btn-sm btn-outline-danger' : 'btn btn-sm btn-danger';
        elDelLocalBtn.innerHTML = canRevokeAll
          ? '<i class="bi bi-trash me-1"></i>Hapus dari Inbox Saja'
          : '<i class="bi bi-trash me-1"></i>Hapus dari Inbox';
      }
      if (elDelHint) {
        elDelHint.textContent = canRevokeAll
          ? 'Pilih "Hapus untuk Semua" untuk menarik pesan di HP pelanggan, atau hapus hanya dari tampilan Inbox ini.'
          : 'Pesan ini hanya dapat dihapus dari riwayat Inbox VSudoTrans (tidak menarik pesan di HP pelanggan).';
      }
      if (window.bootstrap && elDelModalEl) {
        window.bootstrap.Modal.getOrCreateInstance(elDelModalEl).show();
      }
    });
  }
  if (elDelEveryoneBtn) {
    elDelEveryoneBtn.addEventListener('click', function () {
      executeDeleteMessage('for_everyone');
    });
  }
  if (elDelLocalBtn) {
    elDelLocalBtn.addEventListener('click', function () {
      executeDeleteMessage('local');
    });
  }

  // =========================================================
  // 6 Fitur Produktivitas CS: Forward, React, Catalog, Start Chat, In-Chat Search, AI Summary
  // =========================================================
  function hideBsModal(el) {
    if (!el || !window.bootstrap || !window.bootstrap.Modal) return;
    var inst = window.bootstrap.Modal.getOrCreateInstance(el);
    if (inst._isTransitioning) {
      el.addEventListener('shown.bs.modal', function () {
        inst.hide();
      }, { once: true });
    } else {
      inst.hide();
    }
  }

  // #2 Reaksi Emoji Pesan
  var elReactPop = document.getElementById('waReactPop');
  function closeReactPop() {
    if (elReactPop) elReactPop.classList.add('d-none');
    state.reactTargetMsgId = 0;
  }
  function sendMessageReaction(msgId, emoji) {
    var reqMid = Number(msgId || 0);
    var reqCid = state.convId;
    if (!reqMid || !reqCid) return;
    if (state.reactBusy && state.reactBusy[reqMid]) return;
    if (!state.reactBusy) state.reactBusy = {};
    state.reactBusy[reqMid] = true;
    postAction({
      action: 'react_message',
      conv_id: reqCid,
      message_id: reqMid,
      emoji: String(emoji || '')
    }).then(function (r) {
      if (!r || !r.ok) {
        showJumpToast((r && r.error) || 'Gagal mengirim reaksi emoji.', 2600);
        return;
      }
      if (reqCid !== state.convId || !elMsgContainer) return;
      var row = elMsgContainer.querySelector('[data-mid="' + reqMid + '"]');
      if (row) {
        var rSlot = row.querySelector('.wa-react-slot');
        if (rSlot) rSlot.innerHTML = renderReactionsBarHtml(reqMid, r.reactions || []);
      }
      showJumpToast(emoji ? ('Reaksi ' + emoji + ' terkirim') : 'Reaksi dihapus', 1600);
    }).catch(function () {
      showJumpToast('Koneksi terganggu saat mengirim reaksi.', 2400);
    }).finally(function () {
      if (state.reactBusy) delete state.reactBusy[reqMid];
    });
  }
  if (elReactPop) {
    elReactPop.addEventListener('click', function (ev) {
      ev.stopPropagation();
      var emBtn = ev.target && ev.target.closest ? ev.target.closest('.wa-react-emoji-btn') : null;
      if (!emBtn || !state.reactTargetMsgId) return;
      var mid = state.reactTargetMsgId;
      var emoji = emBtn.getAttribute('data-emoji') || '';
      closeReactPop();
      sendMessageReaction(mid, emoji);
    });
  }
  if (elMsgScroll) {
    elMsgScroll.addEventListener('scroll', closeReactPop);
  }

  // #1 Forward Pesan
  var elFwdModalEl = document.getElementById('waForwardModal');
  var elFwdPreview = document.getElementById('waFwdPreview');
  var elFwdNote = document.getElementById('waFwdNote');
  var elFwdSearch = document.getElementById('waFwdSearch');
  var elFwdList = document.getElementById('waFwdList');
  var elFwdErr = document.getElementById('waFwdErr');
  var fwdSending = false;

  function renderForwardTargets(sourceList, isLoading) {
    if (!elFwdList) return;
    var q = (elFwdSearch ? elFwdSearch.value : '').trim().toLowerCase();
    var raw = Array.isArray(sourceList) ? sourceList : (state.conversations || []);
    var list = raw.filter(function (c) {
      if (!c || Number(c.id) === state.convId) return false;
      if (Number(c.can_reply === undefined ? 1 : c.can_reply) === 0) return false;
      if (!q) return true;
      var hay = ((c.contact_name || '') + ' ' + (c.phone || '') + ' ' + (c.session_label || '')).toLowerCase();
      return hay.indexOf(q) !== -1;
    });
    if (!list.length) {
      elFwdList.innerHTML = isLoading
        ? '<div class="text-center text-muted small py-3"><span class="spinner-border spinner-border-sm me-1"></span>Mencari daftar chat tujuan...</div>'
        : '<div class="text-center text-muted small py-3">Tidak ada chat atau grup tujuan yang cocok.</div>';
      return;
    }
    var h = '';
    list.slice(0, 60).forEach(function (c) {
      var nm = c.contact_name || c.phone || c.remote_jid;
      var isGrp = Number(c.is_group) === 1;
      h += '<button type="button" class="btn btn-sm w-100 text-start border-0 border-bottom rounded-0 px-2 py-2 d-flex justify-content-between align-items-center wa-fwd-target" data-cid="' + c.id + '" data-name="' + esc(nm) + '">'
        + '<span class="min-w-0 text-truncate">'
        +   '<i class="bi ' + (isGrp ? 'bi-people-fill text-primary' : 'bi-person-circle text-success') + ' me-2"></i>'
        +   '<strong class="small">' + esc(nm) + '</strong>'
        +   (c.phone ? (' <span class="text-muted small">(' + esc(c.phone) + ')</span>') : '')
        + '</span>'
        + '<span class="badge bg-body-secondary text-body-secondary border ms-2 flex-shrink-0">' + esc(c.session_label || '') + '</span>'
        + '</button>';
    });
    elFwdList.innerHTML = h;
  }
  function loadForwardTargets() {
    var q = (elFwdSearch ? elFwdSearch.value : '').trim();
    renderForwardTargets(state.conversations, true);
    var mySeq = ++state.fwdSearchSeq;
    var params = new URLSearchParams({
      filter: 'all',
      session_id: '0',
      conv_id: '0',
      include_meta: '0',
      include_crm: '0',
      mark_seen: '0',
      q: q
    });
    fetch(POLL_URL + '?' + params.toString())
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (mySeq !== state.fwdSearchSeq) return;
        if (d && d.ok && Array.isArray(d.conversations)) {
          renderForwardTargets(d.conversations, false);
        }
      })
      .catch(function () {
        if (mySeq === state.fwdSearchSeq) renderForwardTargets(state.conversations, false);
      });
  }
  if (elFwdSearch) {
    elFwdSearch.addEventListener('input', function () {
      renderForwardTargets(state.conversations, true);
      clearTimeout(state.fwdSearchTimer);
      state.fwdSearchTimer = setTimeout(loadForwardTargets, 220);
    });
  }
  if (elFwdList) {
    elFwdList.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('.wa-fwd-target') : null;
      if (!btn || fwdSending || !state.forwardMsgId || !state.convId) return;
      var targetCid = Number(btn.getAttribute('data-cid') || 0);
      var targetName = btn.getAttribute('data-name') || 'Chat tujuan';
      if (!targetCid) return;
      fwdSending = true;
      if (elFwdErr) { elFwdErr.textContent = ''; elFwdErr.classList.add('d-none'); }
      var origHtml = btn.innerHTML;
      btn.disabled = true;
      btn.innerHTML = '<span class="small"><span class="spinner-border spinner-border-sm me-1"></span>Meneruskan ke ' + esc(targetName) + '...</span>';
      postAction({
        action: 'forward_message',
        conv_id: state.convId,
        message_id: state.forwardMsgId,
        target_conv_id: targetCid,
        note_prefix: elFwdNote ? elFwdNote.value.trim() : ''
      }).then(function (r) {
        fwdSending = false;
        btn.disabled = false;
        btn.innerHTML = origHtml;
        if (!r || !r.ok) {
          if (elFwdErr) {
            elFwdErr.textContent = (r && r.error) || 'Gagal meneruskan pesan.';
            elFwdErr.classList.remove('d-none');
          }
          return;
        }
        hideBsModal(elFwdModalEl);
        showJumpToast('Pesan diteruskan ke ' + targetName, 2800);
        pollNow(false, false, false);
      }).catch(function () {
        fwdSending = false;
        btn.disabled = false;
        btn.innerHTML = origHtml;
        if (elFwdErr) {
          elFwdErr.textContent = 'Koneksi ke server terganggu saat meneruskan pesan.';
          elFwdErr.classList.remove('d-none');
        }
      });
    });
  }

  // Delegasi klik Bubble untuk React Button, Reaction Pill, dan Forward Button
  if (elMsgContainer) {
    elMsgContainer.addEventListener('click', function (ev) {
      var reactBtn = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-react') : null;
      if (reactBtn) {
        ev.stopPropagation();
        var rRow = reactBtn.closest('.wa-bubble-row');
        var mid = Number(reactBtn.getAttribute('data-mid') || (rRow ? rRow.getAttribute('data-mid') : 0) || 0);
        if (!mid || !elReactPop) return;
        if (state.reactTargetMsgId === mid && !elReactPop.classList.contains('d-none')) {
          closeReactPop();
          return;
        }
        state.reactTargetMsgId = mid;
        elReactPop.classList.remove('d-none');
        var rect = reactBtn.getBoundingClientRect();
        var popW = elReactPop.offsetWidth || 230;
        var popH = elReactPop.offsetHeight || 42;
        var left = Math.min(Math.max(8, rect.left - popW / 2 + rect.width / 2), window.innerWidth - popW - 8);
        var top = rect.top - popH - 8;
        if (top < 8) top = rect.bottom + 8;
        elReactPop.style.left = Math.round(left) + 'px';
        elReactPop.style.top = Math.round(top) + 'px';
        return;
      }

      var pill = ev.target && ev.target.closest ? ev.target.closest('.wa-react-pill') : null;
      if (pill) {
        ev.stopPropagation();
        if (!CAN_REPLY_GLOBAL || (state.activeConv && Number(state.activeConv.can_reply || 0) === 0)) return;
        var pMid = Number(pill.getAttribute('data-mid') || 0);
        var pEmoji = pill.getAttribute('data-emoji') || '';
        if (!pMid) return;
        var nextEmoji = pill.classList.contains('mine') ? '' : pEmoji;
        sendMessageReaction(pMid, nextEmoji);
        return;
      }

      var fwdBtn = ev.target && ev.target.closest ? ev.target.closest('.wa-btn-forward') : null;
      if (fwdBtn) {
        var fRow = fwdBtn.closest('.wa-bubble-row');
        var fMid = Number(fwdBtn.getAttribute('data-mid') || (fRow ? fRow.getAttribute('data-mid') : 0) || 0);
        if (!fMid) return;
        state.forwardMsgId = fMid;
        if (elFwdPreview) elFwdPreview.textContent = (fRow && fRow.getAttribute('data-qtxt')) || 'Pesan WhatsApp';
        if (elFwdNote) elFwdNote.value = '';
        if (elFwdSearch) elFwdSearch.value = '';
        if (elFwdErr) { elFwdErr.textContent = ''; elFwdErr.classList.add('d-none'); }
        loadForwardTargets();
        if (window.bootstrap && elFwdModalEl) {
          window.bootstrap.Modal.getOrCreateInstance(elFwdModalEl).show();
        }
      }
    });
  }

  // #3 Katalog Live DB (Tarif Travel, Paket Wisata, Armada / Bus)
  var elCatalogBtn = document.getElementById('waCatalogBtn');
  var elCatalogModalEl = document.getElementById('waCatalogModal');
  var elCatalogSearch = document.getElementById('waCatalogSearch');
  var elCatalogList = document.getElementById('waCatalogList');

  function renderCatalogItems() {
    if (!elCatalogList) return;
    if (!state.catalogCache) {
      elCatalogList.innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-1"></span>Memuat katalog database...</div>';
      return;
    }
    var cat = state.catalogCat || 'travel';
    var items = Array.isArray(state.catalogCache[cat]) ? state.catalogCache[cat] : [];
    var q = (elCatalogSearch ? elCatalogSearch.value : '').trim().toLowerCase();
    if (q) {
      items = items.filter(function (it) {
        return ((it.title || '') + ' ' + (it.subtitle || '') + ' ' + (it.snippet || '')).toLowerCase().indexOf(q) !== -1;
      });
    }
    if (!items.length) {
      elCatalogList.innerHTML = '<div class="text-center text-muted py-4">Tidak ada item katalog yang cocok pada kategori ini.</div>';
      return;
    }
    var out = '';
    items.forEach(function (it, idx) {
      out += '<div class="border rounded p-2 d-flex justify-content-between align-items-start gap-2 bg-body-tertiary">'
        + '<div class="min-w-0 flex-grow-1">'
        +   '<div class="fw-semibold">' + esc(it.title || '') + '</div>'
        +   '<div class="text-muted small mb-1">' + esc(it.subtitle || '') + '</div>'
        +   '<div class="small text-body-secondary text-truncate">' + esc(String(it.snippet || '').replace(/\s+/g, ' ')) + '</div>'
        + '</div>'
        + '<button type="button" class="btn btn-sm btn-primary flex-shrink-0 wa-cat-pick" data-idx="' + idx + '" data-cat="' + esc(cat) + '"><i class="bi bi-plus-circle me-1"></i>Sisipkan</button>'
        + '</div>';
    });
    elCatalogList.innerHTML = out;
    elCatalogList.querySelectorAll('.wa-cat-pick').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var cName = btn.getAttribute('data-cat') || 'travel';
        var qFilter = (elCatalogSearch ? elCatalogSearch.value : '').trim().toLowerCase();
        var arr = Array.isArray(state.catalogCache[cName]) ? state.catalogCache[cName] : [];
        if (qFilter) {
          arr = arr.filter(function (it) {
            return ((it.title || '') + ' ' + (it.subtitle || '') + ' ' + (it.snippet || '')).toLowerCase().indexOf(qFilter) !== -1;
          });
        }
        var picked = arr[Number(btn.getAttribute('data-idx') || 0)];
        if (!picked || !picked.snippet || !elMsgInput) return;
        var cur = elMsgInput.value || '';
        elMsgInput.value = cur.trim() ? (cur.replace(/\s+$/, '') + '\n\n' + picked.snippet) : picked.snippet;
        elMsgInput.dispatchEvent(new Event('input'));
        hideBsModal(elCatalogModalEl);
        elMsgInput.focus();
      });
    });
  }

  if (elCatalogBtn && elCatalogModalEl) {
    elCatalogBtn.addEventListener('click', function () {
      if (elCatalogSearch) elCatalogSearch.value = '';
      if (window.bootstrap) {
        window.bootstrap.Modal.getOrCreateInstance(elCatalogModalEl).show();
      }
      var curCid = state.convId || 0;
      var compKey = String((state.activeConv && state.activeConv.company_id) || 'default');
      var cachedCat = state.catalogByCompany && state.catalogByCompany[compKey];
      if (cachedCat && (Date.now() - cachedCat.ts) < 120000) {
        state.catalogCache = cachedCat.data;
        renderCatalogItems();
        return;
      }
      var myCatSeq = ++state.catalogSeq;
      state.catalogCache = null;
      renderCatalogItems();
      fetch(CATALOG_URL + '?conv_id=' + encodeURIComponent(String(curCid)))
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (myCatSeq !== state.catalogSeq) return;
          if (!d || !d.ok) {
            if (elCatalogList) elCatalogList.innerHTML = '<div class="alert alert-danger py-2 px-3 small mb-0">' + esc((d && d.error) || 'Gagal memuat katalog.') + '</div>';
            return;
          }
          if (!state.catalogByCompany) state.catalogByCompany = {};
          state.catalogByCompany[compKey] = { data: d, ts: Date.now() };
          if (d.company_id) state.catalogByCompany[String(d.company_id)] = { data: d, ts: Date.now() };
          state.catalogCache = d;
          renderCatalogItems();
        })
        .catch(function () {
          if (myCatSeq === state.catalogSeq && elCatalogList) {
            elCatalogList.innerHTML = '<div class="alert alert-danger py-2 px-3 small mb-0">Gagal menghubungi server katalog.</div>';
          }
        });
    });
    elCatalogModalEl.querySelectorAll('[data-wa-cat]').forEach(function (tabBtn) {
      tabBtn.addEventListener('click', function () {
        state.catalogCat = tabBtn.getAttribute('data-wa-cat') || 'travel';
        elCatalogModalEl.querySelectorAll('[data-wa-cat]').forEach(function (b) {
          b.classList.toggle('active', b === tabBtn);
        });
        renderCatalogItems();
      });
    });
    if (elCatalogSearch) {
      elCatalogSearch.addEventListener('input', renderCatalogItems);
    }
  }

  // #4 Mulai Chat WhatsApp Baru (+ Chat)
  var elNewChatBtn = document.getElementById('waNewChatBtn');
  var elNewChatModalEl = document.getElementById('waNewChatModal');
  var elNewChatForm = document.getElementById('waNewChatForm');
  var elNewChatSess = document.getElementById('waNewChatSess');
  var elNewChatPhone = document.getElementById('waNewChatPhone');
  var elNewChatName = document.getElementById('waNewChatName');
  var elNewChatMsg = document.getElementById('waNewChatMsg');
  var elNewChatErr = document.getElementById('waNewChatErr');
  var elNewChatSubmit = document.getElementById('waNewChatSubmit');

  function openNewChatModal(prefillPhone, prefillName) {
    if (!elNewChatModalEl) return;
    if (elNewChatErr) { elNewChatErr.textContent = ''; elNewChatErr.classList.add('d-none'); }
    if (elNewChatPhone) elNewChatPhone.value = prefillPhone ? String(prefillPhone) : '';
    if (elNewChatName) elNewChatName.value = prefillName ? String(prefillName) : '';
    if (elNewChatMsg) elNewChatMsg.value = '';
    if (elNewChatSess) {
      var opts = '';
      var writableSess = (state.sessions || []).filter(function (s) {
        return Number(s.access_can_reply === undefined ? 1 : s.access_can_reply) === 1;
      });
      var defaultSid = state.sessionId > 0 ? state.sessionId : 0;
      if (!writableSess.some(function (s) { return Number(s.id) === defaultSid; })) {
        defaultSid = 0;
      }
      if (!defaultSid && writableSess.length) {
        var pref = writableSess.find(function (s) { return s.status === 'connected' && s.session_type !== 'bot_hermes'; })
          || writableSess.find(function (s) { return s.status === 'connected'; })
          || writableSess[0];
        if (pref) defaultSid = Number(pref.id || 0);
      }
      writableSess.forEach(function (s) {
        var sid = Number(s.id || 0);
        opts += '<option value="' + sid + '"' + (sid === defaultSid ? ' selected' : '') + '>'
          + esc(s.label || ('Perangkat #' + sid))
          + (s.phone_number ? (' (' + esc(s.phone_number) + ')') : '')
          + (s.status === 'connected' ? ' — Terhubung' : (' — ' + esc(s.status || 'Offline')))
          + '</option>';
      });
      elNewChatSess.innerHTML = opts || '<option value="0">Tidak ada perangkat WA dengan akses kirim</option>';
      if (elNewChatSubmit) elNewChatSubmit.disabled = (writableSess.length === 0);
      if (!writableSess.length && elNewChatErr) {
        elNewChatErr.textContent = 'Anda belum memiliki akses kirim pada perangkat WhatsApp mana pun.';
        elNewChatErr.classList.remove('d-none');
      }
    }
    if (window.bootstrap) {
      window.bootstrap.Modal.getOrCreateInstance(elNewChatModalEl).show();
    }
    setTimeout(function () {
      var targetEl = (prefillPhone && elNewChatMsg) ? elNewChatMsg : elNewChatPhone;
      if (targetEl) targetEl.focus();
    }, 180);
  }

  function openChatByPhone(rawPhone, contactName) {
    var p62 = normalizeWaPhone62(rawPhone);
    if (!p62) {
      showJumpToast('Format nomor WhatsApp tidak valid.', 2400);
      return;
    }

    var allConvs = Array.isArray(state.conversations) ? state.conversations : [];
    var matchedConvs = allConvs.filter(function (c) {
      return Number(c.is_group) !== 1 && normalizeWaPhone62(c.phone || '') === p62;
    });

    if (matchedConvs.length) {
      var curSessId = (state.activeConv && Number(state.activeConv.session_id)) || Number(state.sessionId || 0);
      var activeCompId = (state.activeConv && Number(state.activeConv.company_id)) || 0;
      var targetConv = (curSessId > 0 && matchedConvs.find(function (c) { return Number(c.session_id) === curSessId; }))
        || (activeCompId > 0 && matchedConvs.find(function (c) { return Number(c.company_id) === activeCompId; }))
        || matchedConvs[0];
      if (targetConv && Number(targetConv.id) > 0) {
        if (Number(targetConv.id) === Number(state.convId)) {
          showJumpToast('Anda sudah berada di ruang chat nomor ini.', 2200);
          if (elMsgInput) elMsgInput.focus();
          return;
        }
        selectConversation(Number(targetConv.id));
        setTimeout(function () { if (elMsgInput) elMsgInput.focus(); }, 250);
        return;
      }
    }

    if (!CAN_REPLY_GLOBAL) {
      showJumpToast('Akun Anda tidak memiliki izin mengirim / memulai chat WhatsApp baru.', 2800);
      return;
    }

    var sessList = Array.isArray(state.sessions) ? state.sessions : [];
    var isWritableCs = function (s) {
      return s && Number(s.access_can_reply === undefined ? 1 : s.access_can_reply) === 1 && s.session_type !== 'bot_hermes';
    };
    var chosenSid = 0;

    if (state.activeConv && Number(state.activeConv.session_id) > 0) {
      var actSessObj = sessList.find(function (s) { return Number(s.id) === Number(state.activeConv.session_id); });
      if (isWritableCs(actSessObj)) {
        chosenSid = Number(actSessObj.id);
      }
    }
    if (!chosenSid && state.sessionId > 0) {
      var filtSessObj = sessList.find(function (s) { return Number(s.id) === Number(state.sessionId); });
      if (isWritableCs(filtSessObj)) {
        chosenSid = Number(filtSessObj.id);
      }
    }
    if (!chosenSid) {
      var compFilter = (state.activeConv && Number(state.activeConv.company_id)) || 0;
      var writableCs = sessList.filter(function (s) {
        return isWritableCs(s) && (!compFilter || Number(s.company_id) === compFilter);
      });
      if (writableCs.length === 1) {
        chosenSid = Number(writableCs[0].id);
      } else {
        openNewChatModal(p62, contactName || '');
        return;
      }
    }

    if (state.isOpeningPhoneChat) return;
    state.isOpeningPhoneChat = true;
    showJumpToast('Membuka ruang chat ' + p62 + '...', 2500);

    postAction({
      action: 'start_chat',
      session_id: chosenSid,
      phone: p62,
      contact_name: contactName || '',
      body: ''
    }).then(function (r) {
      state.isOpeningPhoneChat = false;
      if (!r || !r.ok || !r.conv_id) {
        showJumpToast((r && r.error) ? r.error : 'Gagal membuka chat untuk nomor tersebut.', 3000);
        return;
      }
      selectConversation(Number(r.conv_id));
      setTimeout(function () { if (elMsgInput) elMsgInput.focus(); }, 250);
    }).catch(function () {
      state.isOpeningPhoneChat = false;
      showJumpToast('Koneksi server terganggu saat membuka ruang chat.', 3000);
    });
  }

  if (elGrid) {
    elGrid.addEventListener('click', function (ev) {
      var phoneEl = ev.target && ev.target.closest ? ev.target.closest('.wa-phone-link') : null;
      if (!phoneEl) return;
      ev.preventDefault();
      ev.stopPropagation();
      openChatByPhone(phoneEl.getAttribute('data-wa-phone') || phoneEl.textContent || '', phoneEl.getAttribute('data-wa-name') || '');
    });
  }

  if (elNewChatBtn && elNewChatModalEl) {
    elNewChatBtn.addEventListener('click', function () {
      openNewChatModal('', '');
    });
  }
  if (elNewChatForm) {
    elNewChatForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var sid = Number(elNewChatSess ? elNewChatSess.value : 0);
      var phone = (elNewChatPhone ? elNewChatPhone.value : '').trim();
      var cname = (elNewChatName ? elNewChatName.value : '').trim();
      var body = (elNewChatMsg ? elNewChatMsg.value : '').trim();
      if (!sid || !phone) {
        if (elNewChatErr) {
          elNewChatErr.textContent = 'Pilih perangkat WA dan masukkan nomor HP tujuan.';
          elNewChatErr.classList.remove('d-none');
        }
        return;
      }
      if (elNewChatErr) { elNewChatErr.textContent = ''; elNewChatErr.classList.add('d-none'); }
      if (elNewChatSubmit) elNewChatSubmit.disabled = true;
      postAction({
        action: 'start_chat',
        session_id: sid,
        phone: phone,
        contact_name: cname,
        body: body
      }).then(function (r) {
        if (elNewChatSubmit) elNewChatSubmit.disabled = false;
        if (!r || !r.ok || !r.conv_id) {
          if (elNewChatErr) {
            elNewChatErr.textContent = (r && r.error) || 'Gagal membuka chat WhatsApp baru.';
            elNewChatErr.classList.remove('d-none');
          }
          return;
        }
        hideBsModal(elNewChatModalEl);
        selectConversation(Number(r.conv_id));
        if (r.warning) showJumpToast(r.warning, 3200);
      }).catch(function () {
        if (elNewChatSubmit) elNewChatSubmit.disabled = false;
        if (elNewChatErr) {
          elNewChatErr.textContent = 'Koneksi server terganggu saat memulai chat.';
          elNewChatErr.classList.remove('d-none');
        }
      });
    });
  }

  // #5 Cari Pesan di Dalam Chat (In-Chat Search)
  var elChatSearchBtn = document.getElementById('waChatSearchBtn');
  var elChatSearchBar = document.getElementById('waChatSearchBar');
  var elChatSearchInput = document.getElementById('waChatSearchInput');
  var elChatSearchCount = document.getElementById('waChatSearchCount');
  var elChatSearchPrev = document.getElementById('waChatSearchPrev');
  var elChatSearchNext = document.getElementById('waChatSearchNext');
  var elChatSearchClose = document.getElementById('waChatSearchClose');
  var elChatSearchResults = document.getElementById('waChatSearchResults');
  var chatSearchTimer = null;

  function renderChatSearchMatches() {
    var list = state.chatSearchMatches || [];
    if (elChatSearchCount) {
      if (!elChatSearchInput || elChatSearchInput.value.trim().length < 2) {
        elChatSearchCount.classList.add('d-none');
      } else {
        elChatSearchCount.classList.remove('d-none');
        elChatSearchCount.textContent = list.length ? ((state.chatSearchIdx + 1) + '/' + list.length) : '0 hasil';
      }
    }
    if (!elChatSearchResults) return;
    if (!list.length) {
      elChatSearchResults.classList.add('d-none');
      elChatSearchResults.innerHTML = '';
      return;
    }
    var h = '';
    list.forEach(function (m, i) {
      var actCls = i === state.chatSearchIdx ? ' bg-primary-subtle fw-semibold' : '';
      var who = m.msg_type === 'note' ? 'Catatan' : (m.direction === 'out' ? 'CS' : (m.participant_name || 'Pelanggan'));
      h += '<button type="button" class="btn btn-sm w-100 text-start border-0 border-bottom rounded-0 px-2 py-1 wa-cs-item' + actCls + '" data-idx="' + i + '">'
        + '<div class="d-flex justify-content-between align-items-center" style="font-size:.72rem">'
        +   '<span class="text-primary">' + esc(who) + '</span>'
        +   '<span class="text-muted">' + esc(fmtTime(m.wa_timestamp)) + '</span>'
        + '</div>'
        + '<div class="text-truncate small">' + esc(String(m.body || '').replace(/\s+/g, ' ')) + '</div>'
        + '</button>';
    });
    elChatSearchResults.innerHTML = h;
    elChatSearchResults.classList.remove('d-none');
  }

  function stepChatSearch(delta) {
    var list = state.chatSearchMatches || [];
    if (!list.length) return;
    var nextIdx = state.chatSearchIdx + delta;
    if (nextIdx < 0) nextIdx = list.length - 1;
    if (nextIdx >= list.length) nextIdx = 0;
    state.chatSearchIdx = nextIdx;
    renderChatSearchMatches();
    jumpToMessageId(list[nextIdx].id);
  }

  function runInChatSearch() {
    var cid = state.convId;
    var q = (elChatSearchInput ? elChatSearchInput.value : '').trim();
    if (state.chatSearchCtrl) {
      try { state.chatSearchCtrl.abort(); } catch (e) {}
      state.chatSearchCtrl = null;
    }
    var mySeq = ++state.chatSearchSeq;
    if (!cid || q.length < 2) {
      state.chatSearchMatches = [];
      state.chatSearchIdx = -1;
      renderChatSearchMatches();
      return;
    }
    var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    state.chatSearchCtrl = ctrl;
    fetch(SEARCH_URL + '?conv_id=' + encodeURIComponent(String(cid)) + '&q=' + encodeURIComponent(q), ctrl ? { signal: ctrl.signal } : {})
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (mySeq !== state.chatSearchSeq || cid !== state.convId) return;
        state.chatSearchMatches = (d && d.ok && Array.isArray(d.matches)) ? d.matches : [];
        state.chatSearchIdx = state.chatSearchMatches.length ? 0 : -1;
        renderChatSearchMatches();
        if (state.chatSearchIdx === 0) {
          jumpToMessageId(state.chatSearchMatches[0].id);
        }
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
      });
  }

  function closeInChatSearch() {
    state.chatSearchOpen = false;
    state.chatSearchSeq++;
    if (state.chatSearchCtrl) {
      try { state.chatSearchCtrl.abort(); } catch (e) {}
      state.chatSearchCtrl = null;
    }
    if (elChatSearchBar) elChatSearchBar.classList.add('d-none');
    state.chatSearchMatches = [];
    state.chatSearchIdx = -1;
    if (elChatSearchInput) elChatSearchInput.value = '';
    renderChatSearchMatches();
  }

  if (elChatSearchBtn && elChatSearchBar) {
    elChatSearchBtn.addEventListener('click', function () {
      var show = elChatSearchBar.classList.contains('d-none');
      if (show) {
        state.chatSearchOpen = true;
        elChatSearchBar.classList.remove('d-none');
        if (elChatSearchInput) elChatSearchInput.focus();
      } else {
        closeInChatSearch();
      }
    });
  }
  if (elChatSearchClose && elChatSearchBar) {
    elChatSearchClose.addEventListener('click', closeInChatSearch);
  }
  if (elChatSearchInput) {
    elChatSearchInput.addEventListener('input', function () {
      clearTimeout(chatSearchTimer);
      chatSearchTimer = setTimeout(runInChatSearch, 280);
    });
    elChatSearchInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') {
        ev.preventDefault();
        closeInChatSearch();
        return;
      }
      if (ev.key === 'Enter') {
        ev.preventDefault();
        if (state.chatSearchMatches.length) stepChatSearch(ev.shiftKey ? -1 : 1);
        else runInChatSearch();
      }
    });
  }
  if (elChatSearchPrev) elChatSearchPrev.addEventListener('click', function () { stepChatSearch(-1); });
  if (elChatSearchNext) elChatSearchNext.addEventListener('click', function () { stepChatSearch(1); });
  if (elChatSearchResults) {
    elChatSearchResults.addEventListener('click', function (ev) {
      var item = ev.target && ev.target.closest ? ev.target.closest('.wa-cs-item') : null;
      if (!item) return;
      var idx = Number(item.getAttribute('data-idx') || 0);
      var m = (state.chatSearchMatches || [])[idx];
      if (!m) return;
      state.chatSearchIdx = idx;
      renderChatSearchMatches();
      jumpToMessageId(m.id);
    });
  }

  // #6 Shortcut Header: Ringkas Chat (AI) + Buka Panel CRM
  var elAiSummaryHdrBtn = document.getElementById('waAiSummaryHdrBtn');
  if (elAiSummaryHdrBtn) {
    elAiSummaryHdrBtn.addEventListener('click', function () {
      if (!state.convId) return;
      if (window.innerWidth >= 1200) {
        if (elGrid.classList.contains('crm-collapsed')) {
          elGrid.classList.remove('crm-collapsed');
          localStorage.setItem('vst_wa_crm_open', '1');
          if (crmToggleBtn) crmToggleBtn.classList.add('is-active');
        }
      } else if (elCrmPanel) {
        elCrmPanel.classList.add('show-mobile');
      }
      runAiSummary(false);
    });
  }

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
            if (dWs && dWs.event === 'history_sync' && state.convId > 0) {
              state.lastMsgId = 0;
              state.firstMsgId = 0;
              state.msgBodyMap = {};
              elMsgContainer.innerHTML = '';
            }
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

  var elFollowupBannerClose = document.getElementById('waFollowupBannerClose');
  if (elFollowupBannerClose && elFollowupBanner) {
    elFollowupBannerClose.addEventListener('click', function () {
      elFollowupBanner.classList.add('d-none');
    });
  }

  if (elAiFollowupBtn) {
    elAiFollowupBtn.addEventListener('click', function () {
      if (!state.convId || state.isNoteMode) return;
      if (state.activeConv && Number(state.activeConv.is_group) === 1) {
        showJumpToast('Draft Follow-Up AI hanya untuk chat 1-on-1 pelanggan.');
        return;
      }
      if (state.aiFollowupCtrl) { try { state.aiFollowupCtrl.abort(); } catch (e) {} }
      var mySeq = ++state.aiFollowupSeq;
      var reqCid = state.convId;
      var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
      state.aiFollowupCtrl = ctrl;

      var origHtml = elAiFollowupBtn.innerHTML;
      elAiFollowupBtn.disabled = true;
      elAiFollowupBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

      fetch(AI_FOLLOWUP_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        signal: ctrl ? ctrl.signal : undefined,
        body: JSON.stringify({ csrf_token: CSRF, conv_id: reqCid })
      }).then(function (r) { return r.json(); })
        .then(function (d) {
          if (mySeq !== state.aiFollowupSeq || reqCid !== state.convId) return;
          elAiFollowupBtn.disabled = false;
          elAiFollowupBtn.innerHTML = origHtml;
          if (!d || !d.ok || !d.draft) {
            showJumpToast((d && d.error) ? d.error : 'Gagal menyusun draft follow-up.');
            return;
          }
          elMsgInput.value = String(d.draft);
          elMsgInput.dispatchEvent(new Event('input'));
          elMsgInput.focus();
          if (elFollowupBanner) elFollowupBanner.classList.remove('d-none');
          showJumpToast(d.source === 'ai' ? 'Draft Follow-Up AI siap di kolom ketik.' : 'Draft Follow-Up personal siap di kolom ketik.');
        })
        .catch(function (err) {
          if (err && err.name === 'AbortError') return;
          if (mySeq !== state.aiFollowupSeq) return;
          elAiFollowupBtn.disabled = false;
          elAiFollowupBtn.innerHTML = origHtml;
          showJumpToast('Gagal menghubungi layanan AI Follow-Up.');
        });
    });
  }

  pollNow(true, false, false).then(function () {
    schedulePoll();
    connectWebSocket();
    try {
      var sp = new URLSearchParams(window.location.search || '');
      var deepConvId = Number(sp.get('conv_id') || 0);
      var deepFuId = Number(sp.get('followup_id') || 0);
      if (deepConvId > 0) {
        if (deepFuId > 0) state.activeFollowupId = deepFuId;
        var draftKey = 'vst_wa_followup_draft_' + String(deepConvId);
        var savedDraft = sessionStorage.getItem(draftKey) || '';
        if (savedDraft) sessionStorage.removeItem(draftKey);
        selectConversation(deepConvId, deepFuId > 0);
        if (savedDraft && elMsgInput) {
          elMsgInput.value = savedDraft;
          elMsgInput.dispatchEvent(new Event('input'));
          elMsgInput.focus();
          if (elFollowupBanner) elFollowupBanner.classList.remove('d-none');
        }
        if (window.history && window.history.replaceState) {
          window.history.replaceState({}, document.title, window.location.pathname);
        }
      }
    } catch (e) {}
  });
})();
</script>
