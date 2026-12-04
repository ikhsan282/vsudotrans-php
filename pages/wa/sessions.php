<?php
/**
 * Pengaturan Perangkat WhatsApp (4+ Nomor Multi-Session), Scan QR / Pairing Code,
 * Checklist Akses User per Nomor WA, dan Template Balasan Cepat (Quick Replies).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.manage');
require_once __DIR__ . '/../../includes/wa_omni.php';

wa_omni_ensure_schema();
$db = db();

// Tentukan perusahaan aktif untuk pengelolaan device
$activeCid = active_company_id();
if (is_super_admin() && $activeCid === null) {
    $cid = (int) ($_POST['company_id'] ?? $_GET['company_id'] ?? 0);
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

$returnQs = (is_super_admin() && $activeCid === null) ? ('?company_id=' . $cid) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAct = trim((string) ($_POST['form_action'] ?? ''));

    try {
        if ($postAct === 'seed_default_4') {
            $defaults = [
                ['key' => 'cmp' . $cid . '_pusat',   'label' => 'Admin Pusat',       'type' => 'cs_hq'],
                ['key' => 'cmp' . $cid . '_cabang1', 'label' => 'Admin Cabang 1',    'type' => 'cs_branch'],
                ['key' => 'cmp' . $cid . '_cabang2', 'label' => 'Admin Cabang 2',    'type' => 'cs_branch'],
                ['key' => 'cmp' . $cid . '_hermes',  'label' => 'CS Bot Hermes',     'type' => 'bot_hermes'],
            ];
            $ins = $db->prepare('INSERT IGNORE INTO wa_sessions (company_id, session_key, label, session_type, created_user) VALUES (?, ?, ?, ?, ?)');
            $uname = (string) ($_SESSION['username'] ?? 'admin');
            foreach ($defaults as $d) {
                $ins->bind_param('issss', $cid, $d['key'], $d['label'], $d['type'], $uname);
                $ins->execute();
            }
            $ins->close();
            audit('wa.session.seed', "Buat template 4 nomor WA pada company #{$cid}");
            flash('success', 'Template 4 nomor WA berhasil ditambahkan (Pusat, Cabang 1, Cabang 2, Bot Hermes).');
            redirect('pages/wa/sessions.php' . $returnQs);
        }

        if ($postAct === 'save_session') {
            $sid      = (int) ($_POST['session_id'] ?? 0);
            $label    = trim((string) ($_POST['label'] ?? ''));
            $sType    = trim((string) ($_POST['session_type'] ?? 'cs_branch'));
            $branchId = (int) ($_POST['branch_id'] ?? 0);
            $sKeyRaw  = trim((string) ($_POST['session_key'] ?? ''));
            $nSound   = trim((string) ($_POST['notif_sound'] ?? 'wa_web'));
            if (!array_key_exists($nSound, wa_omni_sound_presets())) {
                $nSound = 'wa_web';
            }
            $isActive = !empty($_POST['is_active']) ? 1 : 0;

            if ($label === '') {
                throw new InvalidArgumentException('Nama / Label nomor WA wajib diisi.');
            }
            if (!array_key_exists($sType, wa_omni_session_types())) {
                $sType = 'cs_branch';
            }
            $brVal = $branchId > 0 ? $branchId : null;
            if ($brVal !== null) {
                $chkB = $db->prepare('SELECT 1 FROM branches WHERE id = ? AND company_id = ? LIMIT 1');
                $chkB->bind_param('ii', $brVal, $cid);
                $chkB->execute();
                if ($chkB->get_result()->num_rows === 0) {
                    $brVal = null;
                }
                $chkB->close();
            }
            $uname = (string) ($_SESSION['username'] ?? 'admin');

            if ($sid > 0) {
                $chkS = $db->prepare('SELECT company_id FROM wa_sessions WHERE id = ? LIMIT 1');
                $chkS->bind_param('i', $sid);
                $chkS->execute();
                $ownCid = (int) ($chkS->get_result()->fetch_column() ?: 0);
                $chkS->close();
                if ($ownCid !== $cid) {
                    throw new RuntimeException('Session tidak ditemukan pada perusahaan ini.');
                }
                $up = $db->prepare('UPDATE wa_sessions SET label = ?, session_type = ?, branch_id = ?, is_active = ?, notif_sound = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
                $up->bind_param('ssiissii', $label, $sType, $brVal, $isActive, $nSound, $uname, $sid, $cid);
                $up->execute();
                $up->close();
                flash('success', "Perangkat \"{$label}\" berhasil diperbarui.");
            } else {
                $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $sKeyRaw !== '' ? $sKeyRaw : $label));
                $slug = trim($slug, '_');
                if ($slug === '') {
                    $slug = 'wa_' . time();
                }
                $sKey = substr('cmp' . $cid . '_' . preg_replace('/^cmp\d+_/', '', $slug), 0, 58);
                // Pastikan unik
                $chkK = $db->prepare('SELECT 1 FROM wa_sessions WHERE session_key = ? LIMIT 1');
                $chkK->bind_param('s', $sKey);
                $chkK->execute();
                if ($chkK->get_result()->num_rows > 0) {
                    $sKey .= '_' . substr(bin2hex(random_bytes(2)), 0, 4);
                }
                $chkK->close();

                $ins = $db->prepare('INSERT INTO wa_sessions (company_id, branch_id, session_key, label, session_type, is_active, notif_sound, created_user) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $ins->bind_param('iisssiss', $cid, $brVal, $sKey, $label, $sType, $isActive, $nSound, $uname);
                $ins->execute();
                $ins->close();
                audit('wa.session.create', "Tambah device WA {$label} ({$sKey})");
                flash('success', "Perangkat \"{$label}\" berhasil ditambahkan. Klik Hubungkan / Scan QR untuk menautkan WhatsApp.");
            }
            redirect('pages/wa/sessions.php' . $returnQs);
        }

        if ($postAct === 'delete_session') {
            $sid = (int) ($_POST['session_id'] ?? 0);
            $stS = $db->prepare('SELECT session_key, label, company_id FROM wa_sessions WHERE id = ? LIMIT 1');
            $stS->bind_param('i', $sid);
            $stS->execute();
            $rowS = $stS->get_result()->fetch_assoc();
            $stS->close();
            if (!$rowS || (int) $rowS['company_id'] !== $cid) {
                throw new RuntimeException('Session tidak ditemukan.');
            }
            wa_omni_gateway_request('POST', '/sessions/logout', ['session_key' => $rowS['session_key']], 6);
            $del = $db->prepare('DELETE FROM wa_sessions WHERE id = ? AND company_id = ?');
            $del->bind_param('ii', $sid, $cid);
            $del->execute();
            $del->close();
            audit('wa.session.delete', "Hapus device WA {$rowS['label']} ({$rowS['session_key']})");
            flash('success', 'Perangkat & riwayat chat sesi tersebut telah dihapus.');
            redirect('pages/wa/sessions.php' . $returnQs);
        }

        if ($postAct === 'save_agents') {
            $sid = (int) ($_POST['session_id'] ?? 0);
            $stS = $db->prepare('SELECT label, company_id FROM wa_sessions WHERE id = ? LIMIT 1');
            $stS->bind_param('i', $sid);
            $stS->execute();
            $rowS = $stS->get_result()->fetch_assoc();
            $stS->close();
            if (!$rowS || (int) $rowS['company_id'] !== $cid) {
                throw new RuntimeException('Session tidak ditemukan.');
            }

            $checkedUids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['agent_uids'] ?? [])))));
            $replyModes  = (array) ($_POST['agent_can_reply'] ?? []);

            $db->begin_transaction();
            try {
                $del = $db->prepare('DELETE FROM wa_session_agents WHERE session_id = ?');
                $del->bind_param('i', $sid);
                $del->execute();
                $del->close();

                $ins = $db->prepare('INSERT INTO wa_session_agents (session_id, user_id, can_reply) VALUES (?, ?, ?)');
                foreach ($checkedUids as $auid) {
                    $chkU = $db->prepare('SELECT 1 FROM users u
                        LEFT JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id = ?
                        WHERE u.id = ? AND u.is_active = 1 AND (u.company_id = ? OR uc.company_id IS NOT NULL OR u.company_id IS NULL)
                        LIMIT 1');
                    $chkU->bind_param('iii', $cid, $auid, $cid);
                    $chkU->execute();
                    $validU = $chkU->get_result()->num_rows > 0;
                    $chkU->close();
                    if (!$validU) {
                        continue;
                    }
                    $cr = ((int) ($replyModes[$auid] ?? 1)) === 1 ? 1 : 0;
                    $ins->bind_param('iii', $sid, $auid, $cr);
                    $ins->execute();
                }
                $ins->close();
                $db->commit();
            } catch (Throwable $ex) {
                $db->rollback();
                throw $ex;
            }
            audit('wa.session.agents', "Update akses CS untuk device {$rowS['label']} (" . count($checkedUids) . ' user)');
            flash('success', "Checklist akses CS untuk \"{$rowS['label']}\" disimpan.");
            redirect('pages/wa/sessions.php' . $returnQs);
        }

        if ($postAct === 'save_qr_tpl') {
            $qrid     = (int) ($_POST['qr_id'] ?? 0);
            $shortcut = strtolower(ltrim(trim((string) ($_POST['shortcut'] ?? '')), '/'));
            $shortcut = preg_replace('/[^a-z0-9_-]/', '', $shortcut);
            $title    = trim((string) ($_POST['title'] ?? ''));
            $body     = trim((string) ($_POST['body'] ?? ''));
            if ($shortcut === '' || $title === '' || $body === '') {
                throw new InvalidArgumentException('Shortcut, judul, dan isi template wajib diisi.');
            }
            $uname = (string) ($_SESSION['username'] ?? 'admin');
            if ($qrid > 0) {
                $up = $db->prepare('UPDATE wa_quick_replies SET shortcut = ?, title = ?, body = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
                $up->bind_param('sssii', $shortcut, $title, $body, $qrid, $cid);
                $up->execute();
                $up->close();
            } else {
                $ins = $db->prepare('INSERT INTO wa_quick_replies (company_id, shortcut, title, body, created_user) VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body), modified_date = NOW()');
                $ins->bind_param('issss', $cid, $shortcut, $title, $body, $uname);
                $ins->execute();
                $ins->close();
            }
            flash('success', "Quick Reply /{$shortcut} disimpan.");
            redirect('pages/wa/sessions.php' . ($returnQs !== '' ? $returnQs . '&tab=quick' : '?tab=quick'));
        }

        if ($postAct === 'delete_qr_tpl') {
            $qrid = (int) ($_POST['qr_id'] ?? 0);
            $del = $db->prepare('DELETE FROM wa_quick_replies WHERE id = ? AND company_id = ?');
            $del->bind_param('ii', $qrid, $cid);
            $del->execute();
            $del->close();
            flash('success', 'Quick Reply dihapus.');
            redirect('pages/wa/sessions.php' . ($returnQs !== '' ? $returnQs . '&tab=quick' : '?tab=quick'));
        }

        if ($postAct === 'save_automation') {
            wa_omni_settings_save($cid, $_POST, $_SESSION['username'] ?? null);
            audit('wa.automation.save', "Perbarui setelan alert & ringkasan harian company #{$cid}");
            flash('success', 'Pengaturan Alert Koneksi & Ringkasan Harian berhasil disimpan.');
            redirect('pages/wa/sessions.php' . ($returnQs !== '' ? $returnQs . '&tab=automation' : '?tab=automation'));
        }

        if ($postAct === 'test_owner_alert') {
            $res = wa_omni_dispatch_owner_alert($cid, "*Tes Alert VSudoTrans*\nJika Anda menerima pesan ini, kanal notifikasi Owner pada company #{$cid} berfungsi normal (" . date('d/m/Y H:i:s') . ' WIB).', [
                'event'       => 'test_alert',
                'sender_name' => 'Tes Alert',
            ]);
            $parts = [];
            foreach (($res['channels'] ?? []) as $ch => $st) {
                $parts[] = strtoupper((string) $ch) . ': ' . (!empty($st['ok']) ? 'OK' : (!empty($st['skipped']) ? 'Lewati (' . ($st['error'] ?? '-') . ')' : 'Gagal (' . ($st['error'] ?? '-') . ')'));
            }
            if (!$parts) {
                flash('error', 'Belum ada kanal alert (WhatsApp Owner / Telegram / Webhook) yang dikonfigurasi.');
            } elseif (!empty($res['ok'])) {
                flash('success', 'Tes alert terkirim — ' . implode(' | ', $parts));
            } else {
                flash('error', 'Tes alert gagal di semua kanal — ' . implode(' | ', $parts));
            }
            redirect('pages/wa/sessions.php' . ($returnQs !== '' ? $returnQs . '&tab=automation' : '?tab=automation'));
        }

        if ($postAct === 'send_daily_digest_now') {
            require_once __DIR__ . '/../../includes/daily_digest_service.php';
            $res = daily_digest_send_for_company($cid, null, false);
            $parts = [];
            foreach (($res['channels'] ?? []) as $ch => $st) {
                $parts[] = strtoupper((string) $ch) . ': ' . (!empty($st['ok']) ? 'OK' : (!empty($st['skipped']) ? 'Lewati (' . ($st['error'] ?? '-') . ')' : 'Gagal (' . ($st['error'] ?? '-') . ')'));
            }
            if (!$parts) {
                flash('error', 'Belum ada kanal tujuan (WhatsApp Owner / Telegram / Webhook) yang aktif untuk mengirim Ringkasan Harian.');
            } elseif (!empty($res['ok'])) {
                audit('wa.digest.manual', "Kirim ringkasan harian manual pada company #{$cid}");
                flash('success', 'Ringkasan Harian terkirim — ' . implode(' | ', $parts));
            } else {
                flash('error', 'Gagal mengirim Ringkasan Harian — ' . implode(' | ', $parts));
            }
            redirect('pages/wa/sessions.php' . ($returnQs !== '' ? $returnQs . '&tab=automation' : '?tab=automation'));
        }

        if ($postAct === 'refresh_wa_version') {
            $stKeys = $db->prepare('SELECT session_key FROM wa_sessions WHERE company_id = ? AND is_active = 1');
            $stKeys->bind_param('i', $cid);
            $stKeys->execute();
            $keys = array_values(array_filter(array_map(
                static fn($r) => (string) ($r['session_key'] ?? ''),
                $stKeys->get_result()->fetch_all(MYSQLI_ASSOC)
            )));
            $stKeys->close();

            $res = wa_omni_gateway_request('POST', '/version/refresh', [
                'reconnect_disconnected' => true,
                'session_keys'           => $keys,
            ], 15);
            if (!$res['ok']) {
                throw new RuntimeException($res['error'] ?: 'Gagal memperbarui versi WA Web di gateway.');
            }
            $data   = (array) ($res['data'] ?? []);
            $ver    = (string) ($data['wa_version'] ?? '-');
            $src    = (string) ($data['wa_version_source'] ?? '-');
            $reconn = is_array($data['reconnected'] ?? null) ? $data['reconnected'] : [];
            $reconnCnt = count($reconn);
            audit('wa.version.refresh', "Refresh versi WA Web -> {$ver} ({$src}), reconnect {$reconnCnt} session pada company #{$cid}");
            flash('success', "Versi WA Web diperbarui ke v{$ver} ({$src}). " . ($reconnCnt > 0 ? "Menyambungkan ulang {$reconnCnt} perangkat..." : 'Semua perangkat aktif tetap terhubung.'));
            redirect('pages/wa/sessions.php' . $returnQs);
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        redirect('pages/wa/sessions.php' . $returnQs);
    }
}

// Cek status gateway node.js
$gwHealth = wa_omni_gateway_request('GET', '/health', null, 3);
if ($gwHealth['ok']) {
    // Sinkronkan status terbaru dari gateway secara pasif saat membuka halaman
    $gwSess = wa_omni_gateway_request('GET', '/sessions', null, 3);
    if ($gwSess['ok'] && is_array($gwSess['data'])) {
        foreach ($gwSess['data'] as $sKey => $st) {
            $status = (string) ($st['status'] ?? 'disconnected');
            $qr     = isset($st['qr_code']) ? (string) $st['qr_code'] : null;
            $pair   = isset($st['pairing_code']) ? (string) $st['pairing_code'] : null;
            $phone  = !empty($st['phone_number']) ? wa_omni_jid_to_phone((string) $st['phone_number']) : '';
            $err    = isset($st['last_error']) ? substr((string) $st['last_error'], 0, 500) : null;
            $up = $db->prepare('UPDATE wa_sessions SET status = ?, qr_code = ?, pairing_code = ?, last_error = ?,
                phone_number = COALESCE(NULLIF(?, \'\'), phone_number), last_seen_at = NOW() WHERE session_key = ? AND company_id = ?');
            $up->bind_param('ssssssi', $status, $qr, $pair, $err, $phone, $sKey, $cid);
            $up->execute();
            $up->close();
        }
    }
}

// Ambil seluruh session milik perusahaan ini
$stS = $db->prepare('SELECT ws.*, b.name AS branch_name
    FROM wa_sessions ws
    LEFT JOIN branches b ON b.id = ws.branch_id
    WHERE ws.company_id = ?
    ORDER BY FIELD(ws.session_type, "cs_hq", "cs_branch", "bot_hermes"), ws.id ASC');
$stS->bind_param('i', $cid);
$stS->execute();
$sessions = $stS->get_result()->fetch_all(MYSQLI_ASSOC);
$stS->close();

// Ambil daftar mapping agent per session
$agentMap = [];
$stA = $db->prepare('SELECT wsa.session_id, wsa.user_id, wsa.can_reply, u.full_name, u.username, r.name AS role_name
    FROM wa_session_agents wsa
    JOIN wa_sessions ws ON ws.id = wsa.session_id
    JOIN users u ON u.id = wsa.user_id
    JOIN roles r ON r.id = u.role_id
    WHERE ws.company_id = ?
    ORDER BY u.full_name ASC');
$stA->bind_param('i', $cid);
$stA->execute();
foreach ($stA->get_result()->fetch_all(MYSQLI_ASSOC) as $ar) {
    $agentMap[(int) $ar['session_id']][(int) $ar['user_id']] = $ar;
}
$stA->close();

// Daftar seluruh user aktif perusahaan & cabang (termasuk user multi-perusahaan via user_companies)
$stU = $db->prepare('SELECT DISTINCT u.id, u.full_name, u.username, r.name AS role_name, u.company_id
    FROM users u
    JOIN roles r ON r.id = u.role_id
    LEFT JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id = ?
    WHERE u.is_active = 1 AND (u.company_id = ? OR uc.company_id IS NOT NULL OR u.company_id IS NULL)
    ORDER BY (r.name = "Super Admin") DESC, u.full_name ASC');
$stU->bind_param('ii', $cid, $cid);
$stU->execute();
$companyUsers = $stU->get_result()->fetch_all(MYSQLI_ASSOC);
$stU->close();

$stB = $db->prepare('SELECT id, name FROM branches WHERE company_id = ? ORDER BY name ASC');
$stB->bind_param('i', $cid);
$stB->execute();
$branches = $stB->get_result()->fetch_all(MYSQLI_ASSOC);
$stB->close();

require_once __DIR__ . '/../../includes/wa_followup_service.php';
wa_followup_seed_quick_replies($cid);
$stQr = $db->prepare('SELECT * FROM wa_quick_replies WHERE company_id = ? ORDER BY shortcut ASC');
$stQr->bind_param('i', $cid);
$stQr->execute();
$quickReplies = $stQr->get_result()->fetch_all(MYSQLI_ASSOC);
$stQr->close();

$has405Error = false;
foreach ($sessions as $srCheck) {
    if (($srCheck['status'] ?? '') !== 'connected' && str_contains((string) ($srCheck['last_error'] ?? ''), '405')) {
        $has405Error = true;
        break;
    }
}
$gwWaVersion = $gwHealth['ok'] ? trim((string) ($gwHealth['data']['wa_version'] ?? '')) : '';

$omniCfg = wa_omni_settings_get($cid);
$tab = (string) ($_GET['tab'] ?? 'devices');
$active = 'wa_sessions';
$title  = 'Perangkat & Akses WhatsApp';
require __DIR__ . '/../../includes/header.php';
?>
<main class="p-3 p-lg-4 w-100 flex-grow-1">
    <?php
        $hdrBadges = [
            ['text' => count($sessions) . ' Nomor Terdaftar', 'class' => 'bg-light text-secondary border'],
            [
                'text'  => $gwHealth['ok'] ? 'WA Gateway Online' : 'WA Gateway Offline',
                'class' => $gwHealth['ok'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle',
            ],
        ];
        if ($gwWaVersion !== '') {
            $hdrBadges[] = ['text' => 'WA Web v' . $gwWaVersion, 'class' => 'bg-light text-secondary border'];
        }
    ?>
    <?= ui_page_header(
        'Perangkat & Akses WhatsApp',
        ['Dashboard' => 'pages/dashboard/index.php', 'WhatsApp Omnichannel' => 'pages/wa/inbox.php', 'Perangkat & Akses' => null],
        $hdrBadges,
        [
            ['label' => 'Buka Inbox WA', 'icon' => 'chat-dots', 'href' => 'pages/wa/inbox.php', 'class' => 'btn btn-sm btn-outline-success'],
        ]
    ) ?>

    <?php if (is_super_admin() && $activeCid === null): ?>
        <form method="get" class="mb-3 d-flex align-items-center gap-2">
            <label class="small text-muted mb-0" for="waCompanySelect">Perusahaan:</label>
            <select name="company_id" id="waCompanySelect" class="form-select form-select-sm" style="max-width:260px" onchange="this.form.submit()">
                <?php foreach (accessible_companies() as $co): ?>
                    <option value="<?= (int) $co['id'] ?>"<?= $cid === (int) $co['id'] ? ' selected' : '' ?>><?= e(($co['code'] ?? '') . ' - ' . ($co['name'] ?? '')) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>

    <?php if (!$gwHealth['ok']): ?>
        <div class="alert alert-warning small py-2 mb-3">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>
            <strong>WA Gateway (Node.js) belum menyala</strong> di <code><?= e(WA_GATEWAY_URL) ?></code>.
            Kamu tetap bisa menyiapkan 4 nomor & checklist akses user sekarang; nanti setelah <code>cd wa-gateway &amp;&amp; npm start</code> (atau PM2 di VPS Tencent) dijalankan, langsung klik <strong>Scan QR / Hubungkan</strong>.
        </div>
    <?php elseif ($has405Error): ?>
        <div class="alert alert-warning small py-2 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div>
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <strong>Koneksi WA ditolak server WhatsApp (kode 405).</strong>
                Biasanya terjadi saat WhatsApp menaikkan versi protokol web. Klik tombol di kanan untuk memperbarui versi WA Web dan menyambungkan ulang perangkat yang terputus.
            </div>
            <form method="post" class="d-inline flex-shrink-0">
                <?= csrf_field() ?>
                <input type="hidden" name="company_id" value="<?= $cid ?>">
                <input type="hidden" name="form_action" value="refresh_wa_version">
                <button type="submit" class="btn btn-sm btn-warning fw-semibold">
                    <i class="bi bi-arrow-clockwise me-1"></i>Refresh Versi WA Web &amp; Sambungkan Ulang
                </button>
            </form>
        </div>
    <?php endif; ?>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link<?= ($tab !== 'quick' && $tab !== 'automation') ? ' active' : '' ?>" href="sessions.php<?= e($returnQs) ?>">
                <i class="bi bi-phone me-1"></i>Perangkat WA &amp; Akses CS (<?= count($sessions) ?>)
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link<?= $tab === 'quick' ? ' active' : '' ?>" href="sessions.php<?= e($returnQs !== '' ? $returnQs . '&tab=quick' : '?tab=quick') ?>">
                <i class="bi bi-lightning-charge me-1"></i>Balasan Cepat / Shortcut (<?= count($quickReplies) ?>)
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link<?= $tab === 'automation' ? ' active' : '' ?>" href="sessions.php<?= e($returnQs !== '' ? $returnQs . '&tab=automation' : '?tab=automation') ?>">
                <i class="bi bi-bell me-1"></i>Alert &amp; Ringkasan
            </a>
        </li>
    </ul>

    <?php if ($tab === 'automation'): ?>
        <div class="card shadow-sm border-0" style="max-width:820px">
            <div class="card-header bg-body fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span><i class="bi bi-bell-fill text-warning me-2"></i>Alert Putus Koneksi &amp; Ringkasan Harian Owner</span>
                <?php if (!empty($omniCfg['last_digest_sent_date'])): ?>
                    <span class="badge bg-body-secondary text-body-secondary border fw-normal">Ringkasan terakhir: <?= e((string) $omniCfg['last_digest_sent_date']) ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="company_id" value="<?= $cid ?>">
                    <input type="hidden" name="form_action" value="save_automation">

                    <h6 class="fw-bold mb-2">1. Alert WhatsApp (Saat Ada Perangkat Lain Masih Online)</h6>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold" for="inpOwnerAlertPhone">Nomor WhatsApp Owner (Tujuan Alert &amp; Ringkasan)</label>
                        <input type="text" class="form-control form-control-sm" id="inpOwnerAlertPhone" name="owner_alert_phone"
                               value="<?= e($omniCfg['owner_alert_phone']) ?>" placeholder="6281234567890">
                        <div class="form-text small">Jika salah satu perangkat WA tertaut terputus &gt; 5 menit, VPS mengirim alert lewat nomor lain yang masih aktif (maksimal 1x/jam per nomor), serta otomatis me-refresh versi WA jika terkena kode 405.</div>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" name="alert_disconnect_enabled" id="chkAlertDisc" value="1"<?= $omniCfg['alert_disconnect_enabled'] ? ' checked' : '' ?>>
                        <label class="form-check-label small" for="chkAlertDisc">Aktifkan Alert Otomatis Putus Koneksi (termasuk auto-recovery kode 405)</label>
                    </div>

                    <hr class="my-3">
                    <h6 class="fw-bold mb-1">2. Alert Cadangan di Luar WhatsApp (Wajib jika semua nomor WA putus)</h6>
                    <div class="small text-muted mb-2">Ketika seluruh nomor WA terputus bersamaan atau WA Gateway mati, notifikasi tetap masuk melalui Telegram Bot / Webhook.</div>
                    <div class="row g-2 mb-2">
                        <div class="col-md-7">
                            <label class="form-label small fw-semibold" for="inpTgToken">Token Bot Telegram</label>
                            <input type="password" class="form-control form-control-sm" id="inpTgToken" name="telegram_bot_token"
                                   value="" autocomplete="new-password"
                                   placeholder="<?= $omniCfg['has_telegram_token'] ? ('Tersimpan (' . e($omniCfg['telegram_bot_token_masked']) . ') — kosongkan jika tetap') : 'Contoh: 123456789:ABCdef...' ?>">
                            <?php if ($omniCfg['has_telegram_token']): ?>
                                <div class="form-check mt-1">
                                    <input class="form-check-input" type="checkbox" name="clear_telegram_token" id="chkClearTg" value="1">
                                    <label class="form-check-label small text-danger" for="chkClearTg">Hapus token tersimpan</label>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-semibold" for="inpTgChatId">Telegram Chat ID Tujuan</label>
                            <input type="text" class="form-control form-control-sm" id="inpTgChatId" name="telegram_chat_id"
                                   value="<?= e($omniCfg['telegram_chat_id']) ?>" placeholder="Mis. 123456789 atau -100...">
                        </div>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" name="alert_telegram_enabled" id="chkAlertTg" value="1"<?= $omniCfg['alert_telegram_enabled'] ? ' checked' : '' ?>>
                        <label class="form-check-label small" for="chkAlertTg">Aktifkan Pengiriman via Telegram Bot</label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="inpAlertWebhook">URL Webhook Alert Cadangan (Opsional — Slack / Discord / n8n)</label>
                        <input type="url" class="form-control form-control-sm" id="inpAlertWebhook" name="alert_webhook_url"
                               value="<?= e($omniCfg['alert_webhook_url']) ?>" placeholder="https://...">
                    </div>

                    <hr class="my-3">
                    <h6 class="fw-bold mb-1">3. Ringkasan Harian Otomatis (Daily Digest)</h6>
                    <div class="small text-muted mb-2">Mengirim rekap booking hari ini &amp; besok, keberangkatan belum lunas, trip tanpa armada/sopir, arus kas, dan status perangkat WA ke kanal aktif di atas.</div>
                    <div class="row g-2 align-items-center mb-3">
                        <div class="col-md-7">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="daily_digest_enabled" id="chkDailyDigest" value="1"<?= $omniCfg['daily_digest_enabled'] ? ' checked' : '' ?>>
                                <label class="form-check-label small" for="chkDailyDigest">Kirim Ringkasan Harian Otomatis ke Owner</label>
                            </div>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-semibold mb-1" for="selDigestHour">Jam Kirim (WIB)</label>
                            <select class="form-select form-select-sm" id="selDigestHour" name="daily_digest_hour">
                                <?php for ($hr = 6; $hr <= 22; $hr++): ?>
                                    <option value="<?= $hr ?>"<?= (int) $omniCfg['daily_digest_hour'] === $hr ? ' selected' : '' ?>><?= sprintf('%02d:00 WIB', $hr) ?></option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Simpan Pengaturan</button>
                </form>
            </div>
            <div class="card-footer bg-body-tertiary d-flex flex-wrap gap-2 justify-content-between align-items-center">
                <span class="small text-muted">Uji pengiriman langsung tanpa menunggu cron:</span>
                <div class="d-flex flex-wrap gap-2">
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="company_id" value="<?= $cid ?>">
                        <input type="hidden" name="form_action" value="test_owner_alert">
                        <button type="submit" class="btn btn-sm btn-outline-warning">
                            <i class="bi bi-broadcast me-1"></i>Kirim Tes Alert
                        </button>
                    </form>
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="company_id" value="<?= $cid ?>">
                        <input type="hidden" name="form_action" value="send_daily_digest_now">
                        <button type="submit" class="btn btn-sm btn-outline-success">
                            <i class="bi bi-send-check me-1"></i>Kirim Ringkasan Harian Sekarang
                        </button>
                    </form>
                </div>
            </div>
        </div>
    <?php elseif ($tab === 'quick'): ?>
        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-body fw-semibold">Tambah / Ubah Template Balasan Cepat</div>
                    <div class="card-body">
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="company_id" value="<?= $cid ?>">
                            <input type="hidden" name="form_action" value="save_qr_tpl">
                            <input type="hidden" name="qr_id" id="qrEditId" value="0">
                            <div class="mb-2">
                                <label class="form-label small fw-semibold" for="qrEditShortcut">Kata Kunci Shortcut</label>
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text">/</span>
                                    <input type="text" class="form-control" name="shortcut" id="qrEditShortcut" placeholder="harga / jadwal / rekening" required>
                                </div>
                                <div class="form-text small">Ketik <code>/katakunci</code> di kolom chat Inbox untuk langsung menyisipkan teks ini.</div>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-semibold" for="qrEditTitle">Judul Singkat</label>
                                <input type="text" class="form-control form-control-sm" name="title" id="qrEditTitle" placeholder="Mis. Daftar Tarif Travel Bandung" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold" for="qrEditBody">Isi Pesan Template</label>
                                <textarea class="form-control form-control-sm" name="body" id="qrEditBody" rows="5" required placeholder="Halo Kak, berikut informasi jadwal keberangkatan..."></textarea>
                            </div>
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Simpan Template</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnResetQr">Reset</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card shadow-sm border-0">
                    <div class="card-header bg-body fw-semibold">Daftar Quick Replies</div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0 align-middle">
                            <thead><tr><th>Shortcut</th><th>Judul &amp; Isi</th><th class="text-end">Aksi</th></tr></thead>
                            <tbody>
                            <?php foreach ($quickReplies as $qr): ?>
                                <tr>
                                    <td><code>/<?= e($qr['shortcut']) ?></code></td>
                                    <td>
                                        <div class="fw-semibold small"><?= e($qr['title']) ?></div>
                                        <div class="text-muted small text-truncate" style="max-width:340px"><?= e($qr['body']) ?></div>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 btn-edit-qr"
                                                data-id="<?= (int) $qr['id'] ?>"
                                                data-shortcut="<?= e($qr['shortcut']) ?>"
                                                data-title="<?= e($qr['title']) ?>"
                                                data-body="<?= e($qr['body']) ?>">Edit</button>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Hapus template ini?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="company_id" value="<?= $cid ?>">
                                            <input type="hidden" name="form_action" value="delete_qr_tpl">
                                            <input type="hidden" name="qr_id" value="<?= (int) $qr['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Hapus</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$quickReplies): ?>
                                <tr><td colspan="3" class="text-center text-muted py-4">Belum ada template balasan cepat.</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="small text-muted">
                <strong>Tanpa Toggle Backup:</strong> cukup centang user CS yang diberi akses pada masing-masing nomor WA (mis. Admin Pusat dicentang di nomor Pusat + Cabang agar bisa langsung membantu saat admin cabang berhalangan).
            </div>
            <div class="d-flex gap-2">
                <?php if (!$sessions): ?>
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="company_id" value="<?= $cid ?>">
                        <input type="hidden" name="form_action" value="seed_default_4">
                        <button type="submit" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-magic me-1"></i>Buat Template 4 Nomor (Pusat, 2 Cabang, Hermes)
                        </button>
                    </form>
                <?php endif; ?>
                <?php if ($gwHealth['ok']): ?>
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="company_id" value="<?= $cid ?>">
                        <input type="hidden" name="form_action" value="refresh_wa_version">
                        <button type="submit" class="btn btn-sm btn-outline-secondary" title="Ambil versi WA Web terbaru &amp; sambungkan ulang perangkat yang terputus">
                            <i class="bi bi-arrow-clockwise me-1"></i>Refresh Versi WA
                        </button>
                    </form>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-primary" id="btnAddSession" data-bs-toggle="modal" data-bs-target="#modalSession">
                    <i class="bi bi-plus-lg me-1"></i>Tambah Nomor WA
                </button>
            </div>
        </div>

        <div class="row g-3">
            <?php foreach ($sessions as $s):
                $sid = (int) $s['id'];
                $stColor = match ($s['status']) {
                    'connected'  => 'success',
                    'qr'         => 'warning',
                    'connecting' => 'info',
                    default      => 'secondary',
                };
                $stLabel = match ($s['status']) {
                    'connected'  => 'Terhubung',
                    'qr'         => 'Siap Scan QR',
                    'connecting' => 'Menghubungkan',
                    default      => 'Terputus',
                };
                $typeLbl = wa_omni_session_types()[$s['session_type']] ?? $s['session_type'];
                $assigned = $agentMap[$sid] ?? [];
            ?>
            <div class="col-12 col-md-6 col-xl-4">
                <div class="card shadow-sm border-0 h-100">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <div>
                                <div class="fw-bold d-flex align-items-center gap-2">
                                    <span><?= e($s['label']) ?></span>
                                    <?php if (!$s['is_active']): ?>
                                        <span class="badge bg-secondary-subtle text-secondary">Nonaktif</span>
                                    <?php endif; ?>
                                </div>
                                <div class="small text-muted">
                                    <?= e($typeLbl) ?>
                                    <?php if (!empty($s['branch_name'])): ?> · Cabang <?= e($s['branch_name']) ?><?php endif; ?>
                                </div>
                            </div>
                            <span class="badge text-bg-<?= e($stColor) ?>"><?= e($stLabel) ?></span>
                        </div>

                        <div class="small mb-2">
                            <div><span class="text-muted">Nomor WA:</span> <strong><?= e($s['phone_number'] ?: 'Belum tertaut') ?></strong></div>
                            <div><span class="text-muted">Session Key:</span> <code><?= e($s['session_key']) ?></code></div>
                        </div>

                        <?php if (($s['session_type'] ?? '') === 'bot_hermes'): ?>
                            <div class="alert alert-info py-1 px-2 small mb-2">
                                <i class="bi bi-robot me-1"></i><strong>Pola B (Mirror):</strong> Bot Hermes tetap berjalan di koneksi utamanya; tautkan nomor ini sebagai Perangkat Tertaut ke-2 untuk pantau &amp; ikut balas.
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($s['last_error'])): ?>
                            <div class="text-danger small mb-2"><i class="bi bi-info-circle me-1"></i><?= e($s['last_error']) ?></div>
                        <?php endif; ?>

                        <div class="border-top pt-2 mt-1 mb-3 flex-grow-1">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="small fw-semibold text-muted">CS Berhak Akses:</span>
                                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none btn-edit-agents"
                                        data-sid="<?= $sid ?>" data-label="<?= e($s['label']) ?>">
                                    <i class="bi bi-people me-1"></i>Atur Akses
                                </button>
                            </div>
                            <div class="d-flex flex-wrap gap-1">
                                <span class="badge bg-primary-subtle text-primary-emphasis border">Owner / Supervisor</span>
                                <?php foreach ($assigned as $ag): ?>
                                    <span class="badge <?= (int) $ag['can_reply'] === 1 ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary' ?> border">
                                        <?= e($ag['full_name']) ?><?= (int) $ag['can_reply'] === 1 ? '' : ' (Pantau)' ?>
                                    </span>
                                <?php endforeach; ?>
                                <?php if (!$assigned): ?>
                                    <span class="small text-muted">Belum ada CS cabang/pusat tambahan dicentang.</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2 mt-auto">
                            <?php if ($s['status'] !== 'connected'): ?>
                                <button type="button" class="btn btn-sm btn-success btn-open-qr"
                                        data-sid="<?= $sid ?>"
                                        data-skey="<?= e($s['session_key']) ?>"
                                        data-label="<?= e($s['label']) ?>"
                                        data-qr="<?= e((string) ($s['qr_code'] ?? '')) ?>"
                                        data-pairing="<?= e((string) ($s['pairing_code'] ?? '')) ?>">
                                    <i class="bi bi-qr-code-scan me-1"></i>Scan QR / Hubungkan
                                </button>
                            <?php else: ?>
                                <button type="button" class="btn btn-sm btn-outline-warning btn-logout-wa" data-sid="<?= $sid ?>">
                                    <i class="bi bi-box-arrow-right me-1"></i>Putuskan
                                </button>
                            <?php endif; ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-edit-session"
                                    data-sid="<?= $sid ?>"
                                    data-label="<?= e($s['label']) ?>"
                                    data-type="<?= e($s['session_type']) ?>"
                                    data-branch="<?= (int) ($s['branch_id'] ?? 0) ?>"
                                    data-sound="<?= e($s['notif_sound'] ?? 'wa_web') ?>"
                                    data-active="<?= (int) $s['is_active'] ?>">
                                Edit
                            </button>
                            <form method="post" class="d-inline ms-auto" onsubmit="return confirm('Hapus perangkat WA & seluruh riwayat chat pada nomor ini?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="company_id" value="<?= $cid ?>">
                                <input type="hidden" name="form_action" value="delete_session">
                                <input type="hidden" name="session_id" value="<?= $sid ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Modal Tambah / Edit Session WA -->
    <div class="modal fade" id="modalSession" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="company_id" value="<?= $cid ?>">
                    <input type="hidden" name="form_action" value="save_session">
                    <input type="hidden" name="session_id" id="msSid" value="0">
                    <div class="modal-header">
                        <h5 class="modal-title fs-6 fw-semibold" id="msTitle">Tambah Nomor WhatsApp</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-2">
                            <label class="form-label small fw-semibold" for="msLabel">Nama / Label Nomor</label>
                            <input type="text" class="form-control form-control-sm" name="label" id="msLabel" required placeholder="Mis. Admin Pusat / Cabang Bandung / CS Bot Hermes">
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold" for="msType">Tipe Peran Nomor</label>
                            <select class="form-select form-select-sm" name="session_type" id="msType">
                                <?php foreach (wa_omni_session_types() as $k => $v): ?>
                                    <option value="<?= e($k) ?>"><?= e($v) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold" for="msBranch">Cabang Terkait (Opsional)</label>
                            <select class="form-select form-select-sm" name="branch_id" id="msBranch">
                                <option value="0">— Tidak terikat cabang —</option>
                                <?php foreach ($branches as $br): ?>
                                    <option value="<?= (int) $br['id'] ?>"><?= e($br['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold" for="msSound">Nada Notifikasi Chat Masuk</label>
                            <div class="input-group input-group-sm">
                                <select class="form-select form-select-sm" name="notif_sound" id="msSound">
                                    <?php foreach (wa_omni_sound_presets() as $sk => $sp): ?>
                                        <option value="<?= e($sk) ?>"><?= e($sp['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn btn-outline-primary" id="btnTestMsSound" title="Dengarkan contoh nada ini">
                                    <i class="bi bi-play-fill"></i> Tes
                                </button>
                            </div>
                            <div class="form-text small" id="msSoundDesc"></div>
                        </div>
                        <div class="form-check form-switch mt-3">
                            <input class="form-check-input" type="checkbox" name="is_active" id="msActive" value="1" checked>
                            <label class="form-check-label small" for="msActive">Session Aktif</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-sm btn-primary">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Checklist Akses CS per Nomor WA -->
    <div class="modal fade" id="modalAgents" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="company_id" value="<?= $cid ?>">
                    <input type="hidden" name="form_action" value="save_agents">
                    <input type="hidden" name="session_id" id="maSid" value="0">
                    <div class="modal-header">
                        <h5 class="modal-title fs-6 fw-semibold">Checklist Akses CS: <span id="maLabel"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted mb-2">
                            Centang CS yang boleh mengakses nomor WA ini. <strong>Owner / Admin dengan izin Kelola WA</strong> otomatis selalu dapat mengakses semua nomor perusahaan.
                        </p>
                        <div class="table-responsive" style="max-height:360px">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th style="width:36px">Akses</th><th>Nama User</th><th>Role</th><th>Hak Balas</th></tr></thead>
                                <tbody>
                                <?php foreach ($companyUsers as $u): $uidRow = (int) $u['id']; ?>
                                    <tr>
                                        <td>
                                            <input class="form-check-input ma-check" type="checkbox" name="agent_uids[]" value="<?= $uidRow ?>" id="maU<?= $uidRow ?>">
                                        </td>
                                        <td>
                                            <label class="fw-semibold small mb-0" for="maU<?= $uidRow ?>"><?= e($u['full_name']) ?></label>
                                            <div class="text-muted" style="font-size:.72rem">@<?= e($u['username']) ?></div>
                                        </td>
                                        <td class="small"><?= e($u['role_name']) ?></td>
                                        <td>
                                            <select class="form-select form-select-sm ma-reply" name="agent_can_reply[<?= $uidRow ?>]" id="maR<?= $uidRow ?>" style="max-width:170px">
                                                <option value="1">Lihat &amp; Balas</option>
                                                <option value="0">Pantau Saja (Read-only)</option>
                                            </select>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-sm btn-primary">Simpan Akses</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Scan QR / Pairing Code -->
    <div class="modal fade" id="modalQr" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fs-6 fw-semibold">Tautkan WhatsApp: <span id="mqLabel"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center">
                    <div id="mqStatus" class="small text-muted mb-2">Meminta QR Code ke WA Gateway...</div>
                    <div id="mqQrBox" class="p-3 bg-white border rounded d-inline-block mb-3 d-none">
                        <img id="mqQrImg" alt="QR WhatsApp" style="width:260px;height:260px">
                    </div>
                    <div id="mqPairBox" class="alert alert-success py-2 d-none">
                        <div class="small">Kode Pairing 8-Digit (masukkan di HP &rarr; Perangkat Tertaut &rarr; Tautkan dengan Nomor Telepon):</div>
                        <div class="fs-4 fw-bold font-monospace mt-1" id="mqPairCode"></div>
                    </div>
                    <div class="border-top pt-3 text-start">
                        <label class="small fw-semibold mb-1 d-block" for="mqPhoneInput">Alternatif tanpa kamera: Minta Pairing Code</label>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" id="mqPhoneInput" placeholder="Nomor WA yg ditautkan, mis. 628123456789">
                            <button type="button" class="btn btn-outline-primary" id="mqReqPairBtn">Minta Kode</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
<script src="<?= e(APP_URL) ?>/assets/js/wa_notif_sound.js?v=1"></script>
<script>
(function () {
  var csrf = <?= json_encode(csrf_token()) ?>;
  var actionUrl = <?= json_encode(APP_URL . '/api/wa/action.php') ?>;
  var pollUrl = <?= json_encode(APP_URL . '/api/wa/poll.php') ?>;
  var agentMapData = <?= json_encode($agentMap) ?>;
  var WA_SOUND_PRESETS = <?= json_encode(wa_omni_sound_presets(), JSON_UNESCAPED_UNICODE) ?>;

  function postAction(payload) {
    payload.csrf_token = csrf;
    return fetch(actionUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (r) { return r.json(); });
  }

  // Quick Reply editor
  document.querySelectorAll('.btn-edit-qr').forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.getElementById('qrEditId').value = btn.getAttribute('data-id');
      document.getElementById('qrEditShortcut').value = btn.getAttribute('data-shortcut');
      document.getElementById('qrEditTitle').value = btn.getAttribute('data-title');
      document.getElementById('qrEditBody').value = btn.getAttribute('data-body');
    });
  });
  var btnResetQr = document.getElementById('btnResetQr');
  if (btnResetQr) {
    btnResetQr.addEventListener('click', function () {
      document.getElementById('qrEditId').value = '0';
      document.getElementById('qrEditShortcut').value = '';
      document.getElementById('qrEditTitle').value = '';
      document.getElementById('qrEditBody').value = '';
    });
  }

  // Session Create/Edit modal + live preview nada notifikasi
  var elMsSound = document.getElementById('msSound');
  var elMsSoundDesc = document.getElementById('msSoundDesc');
  var elBtnTestMsSound = document.getElementById('btnTestMsSound');
  function syncMsSoundDesc() {
    if (!elMsSound || !elMsSoundDesc) return;
    var k = elMsSound.value || 'wa_web';
    elMsSoundDesc.textContent = (WA_SOUND_PRESETS[k] && WA_SOUND_PRESETS[k].desc) || '';
  }
  if (elMsSound) {
    syncMsSoundDesc();
    elMsSound.addEventListener('change', function () {
      syncMsSoundDesc();
      if (elMsSound.value !== 'mute' && window.vstPlayWaNotifSound) {
        window.vstPlayWaNotifSound(elMsSound.value, 0.75);
      }
    });
  }
  if (elBtnTestMsSound && elMsSound) {
    elBtnTestMsSound.addEventListener('click', function () {
      var k = elMsSound.value || 'wa_web';
      if (k !== 'mute' && window.vstPlayWaNotifSound) {
        window.vstPlayWaNotifSound(k, 0.75);
      }
    });
  }

  var btnAdd = document.getElementById('btnAddSession');
  if (btnAdd) {
    btnAdd.addEventListener('click', function () {
      document.getElementById('msSid').value = '0';
      document.getElementById('msTitle').textContent = 'Tambah Nomor WhatsApp';
      document.getElementById('msLabel').value = '';
      document.getElementById('msType').value = 'cs_branch';
      document.getElementById('msBranch').value = '0';
      document.getElementById('msSound').value = 'wa_web';
      document.getElementById('msActive').checked = true;
      syncMsSoundDesc();
    });
  }
  document.querySelectorAll('.btn-edit-session').forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.getElementById('msSid').value = btn.getAttribute('data-sid');
      document.getElementById('msTitle').textContent = 'Ubah Perangkat WA';
      document.getElementById('msLabel').value = btn.getAttribute('data-label') || '';
      document.getElementById('msType').value = btn.getAttribute('data-type') || 'cs_branch';
      document.getElementById('msBranch').value = btn.getAttribute('data-branch') || '0';
      document.getElementById('msSound').value = btn.getAttribute('data-sound') || 'wa_web';
      document.getElementById('msActive').checked = btn.getAttribute('data-active') === '1';
      syncMsSoundDesc();
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalSession')).show();
    });
  });

  // Agent checklist modal
  document.querySelectorAll('.btn-edit-agents').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var sid = btn.getAttribute('data-sid');
      document.getElementById('maSid').value = sid;
      document.getElementById('maLabel').textContent = btn.getAttribute('data-label') || '';
      var map = agentMapData[sid] || {};
      document.querySelectorAll('.ma-check').forEach(function (chk) {
        var uid = chk.value;
        var row = map[uid];
        chk.checked = !!row;
        var sel = document.getElementById('maR' + uid);
        if (sel) sel.value = row ? String(row.can_reply) : '1';
      });
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalAgents')).show();
    });
  });

  // QR Scan Modal + Polling
  var qrTimer = null;
  var activeQrSid = 0;
  var activeQrKey = '';
  function showQrState(status, qrData, pairCode, errText) {
    var stEl = document.getElementById('mqStatus');
    var box = document.getElementById('mqQrBox');
    var img = document.getElementById('mqQrImg');
    var pBox = document.getElementById('mqPairBox');
    var pCode = document.getElementById('mqPairCode');

    if (status === 'connected') {
      stEl.innerHTML = '<span class="text-success fw-bold">Berhasil Terhubung! Memuat ulang...</span>';
      box.classList.add('d-none');
      setTimeout(function () { window.location.reload(); }, 900);
      return;
    }
    if (qrData) {
      img.src = qrData;
      box.classList.remove('d-none');
      stEl.textContent = 'Scan QR ini lewat WhatsApp di HP > Perangkat Tertaut > Tautkan Perangkat.';
    } else {
      img.removeAttribute('src');
      box.classList.add('d-none');
      stEl.textContent = errText || ('Status: ' + status + ' — menunggu QR Code dari WA Gateway...');
    }
    if (pairCode) {
      pCode.textContent = pairCode;
      pBox.classList.remove('d-none');
    } else {
      pBox.classList.add('d-none');
    }
  }

  document.querySelectorAll('.btn-open-qr').forEach(function (btn) {
    btn.addEventListener('click', function () {
      activeQrSid = Number(btn.getAttribute('data-sid'));
      activeQrKey = btn.getAttribute('data-skey') || '';
      document.getElementById('mqLabel').textContent = btn.getAttribute('data-label') || '';
      showQrState('connecting', btn.getAttribute('data-qr') || '', btn.getAttribute('data-pairing') || '', '');
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalQr')).show();
      postAction({ action: 'session_start', session_id: activeQrSid }).then(function (res) {
        if (!res.ok) {
          showQrState('disconnected', '', '', res.error || 'WA Gateway tidak merespons');
          return;
        }
        var d = res.data || {};
        showQrState(d.status || 'connecting', d.qr_code || '', '', '');
      });
      if (qrTimer) clearInterval(qrTimer);
      qrTimer = setInterval(function () {
        postAction({ action: 'session_sync' }).then(function (r) {
          if (!r.ok || !r.gateway || !r.gateway.data) return;
          var item = activeQrKey ? r.gateway.data[activeQrKey] : null;
          if (!item) return;
          if (item.status === 'connected') {
            clearInterval(qrTimer);
            qrTimer = null;
            showQrState('connected', '', '', '');
          } else {
            showQrState(item.status || 'disconnected', item.qr_code || '', item.pairing_code || '', item.last_error || '');
          }
        });
      }, 2500);
    });
  });

  var modalQrEl = document.getElementById('modalQr');
  if (modalQrEl) {
    modalQrEl.addEventListener('hidden.bs.modal', function () {
      if (qrTimer) { clearInterval(qrTimer); qrTimer = null; }
    });
  }

  var reqPairBtn = document.getElementById('mqReqPairBtn');
  if (reqPairBtn) {
    reqPairBtn.addEventListener('click', function () {
      var phone = document.getElementById('mqPhoneInput').value.trim();
      if (!activeQrSid || !phone) return;
      reqPairBtn.disabled = true;
      postAction({ action: 'session_pairing', session_id: activeQrSid, phone_number: phone }).then(function (res) {
        reqPairBtn.disabled = false;
        if (res.ok && res.data && res.data.pairing_code) {
          showQrState('qr', '', res.data.pairing_code, '');
        } else {
          showQrState('disconnected', '', '', res.error || 'Gagal meminta pairing code');
        }
      });
    });
  }

  document.querySelectorAll('.btn-logout-wa').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!confirm('Putuskan koneksi WhatsApp perangkat ini?')) return;
      postAction({ action: 'session_logout', session_id: Number(btn.getAttribute('data-sid')) }).then(function () {
        window.location.reload();
      });
    });
  });
})();
</script>
