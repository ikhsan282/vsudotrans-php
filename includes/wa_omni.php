<?php
/**
 * VSudoTrans — Omnichannel WhatsApp Web Service
 *
 * Fitur utama:
 * - Multi-session (1 Pusat, N Cabang, 1 Bot Hermes Pola B Linked Device Mirror)
 * - Akses berbasis checklist per nomor (wa_session_agents, tanpa toggle backup)
 * - Dukungan penuh Chat Grup (@g.us) & penggabungan @lid Multi-Device
 * - Penyimpanan media via Azure Blob Storage (dengan SHA-256 deduplikasi & fallback lokal privat)
 * - SLA > 5 menit & Laporan Performa CS
 * - Fase 2 WebSocket short-lived auth token + AI Chat-to-Booking extraction helper
 */

require_once __DIR__ . '/wa.php';
require_once __DIR__ . '/azure_blob.php';

/** Ensure seluruh tabel & permission modul WA Omnichannel tersedia (idempoten). */
function wa_omni_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['_vst_schema_wa_omni_v7'])) {
        $done = true;
        return;
    }

    $db = db();
    $chk = $db->query("SHOW TABLES LIKE 'wa_omni_settings'");
    $hasTables = $chk && $chk->num_rows > 0;
    if ($chk) {
        $chk->close();
    }

    $chkPerm = $db->query("SELECT 1 FROM permissions WHERE name = 'wa.manage' LIMIT 1");
    $hasPerms = $chkPerm && $chkPerm->num_rows > 0;
    if ($chkPerm) {
        $chkPerm->close();
    }

    if (!$hasTables) {
        $ddls = [
            "CREATE TABLE IF NOT EXISTS `wa_sessions` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `branch_id` INT(11) DEFAULT NULL,
              `session_key` VARCHAR(64) NOT NULL,
              `label` VARCHAR(100) NOT NULL,
              `session_type` VARCHAR(20) NOT NULL DEFAULT 'cs_branch',
              `phone_number` VARCHAR(32) DEFAULT NULL,
              `status` VARCHAR(24) NOT NULL DEFAULT 'disconnected',
              `qr_code` MEDIUMTEXT DEFAULT NULL,
              `pairing_code` VARCHAR(32) DEFAULT NULL,
              `last_error` VARCHAR(500) DEFAULT NULL,
              `disconnected_at` DATETIME DEFAULT NULL,
              `last_alerted_at` DATETIME DEFAULT NULL,
              `last_connected_at` DATETIME DEFAULT NULL,
              `last_seen_at` DATETIME DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `notif_sound` VARCHAR(32) NOT NULL DEFAULT 'wa_web',
              `created_user` VARCHAR(100) DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `modified_user` VARCHAR(100) DEFAULT NULL,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_was_key` (`session_key`),
              KEY `ix_was_company` (`company_id`, `is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `wa_session_agents` (
              `session_id` INT(11) NOT NULL,
              `user_id` INT(11) NOT NULL,
              `can_reply` TINYINT(1) NOT NULL DEFAULT 1,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`session_id`, `user_id`),
              KEY `ix_wasa_user` (`user_id`),
              CONSTRAINT `fk_wasa_session` FOREIGN KEY (`session_id`) REFERENCES `wa_sessions` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `wa_conversations` (
              `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `session_id` INT(11) NOT NULL,
              `remote_jid` VARCHAR(120) NOT NULL,
              `lid_jid` VARCHAR(120) DEFAULT NULL,
              `is_group` TINYINT(1) NOT NULL DEFAULT 0,
              `phone` VARCHAR(32) NOT NULL DEFAULT '',
              `contact_name` VARCHAR(160) NOT NULL DEFAULT '',
              `passenger_id` INT(11) DEFAULT NULL,
              `assigned_user_id` INT(11) DEFAULT NULL,
              `status` VARCHAR(20) NOT NULL DEFAULT 'open',
              `tags` VARCHAR(255) NOT NULL DEFAULT '',
              `unread_count` INT(11) NOT NULL DEFAULT 0,
              `last_inbound_at` DATETIME DEFAULT NULL,
              `last_outbound_at` DATETIME DEFAULT NULL,
              `last_message_at` DATETIME DEFAULT NULL,
              `last_message_preview` VARCHAR(300) NOT NULL DEFAULT '',
              `last_sender_type` VARCHAR(24) NOT NULL DEFAULT '',
              `viewing_user_id` INT(11) DEFAULT NULL,
              `viewing_at` DATETIME DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_wac_session_jid` (`session_id`, `remote_jid`),
              KEY `ix_wac_company_last` (`company_id`, `last_message_at`),
              KEY `ix_wac_session_lid` (`session_id`, `lid_jid`),
              KEY `ix_wac_phone` (`company_id`, `phone`),
              KEY `ix_wac_sla` (`company_id`, `status`, `last_inbound_at`, `last_outbound_at`),
              KEY `ix_wac_assigned` (`company_id`, `assigned_user_id`, `status`),
              CONSTRAINT `fk_wac_session` FOREIGN KEY (`session_id`) REFERENCES `wa_sessions` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `wa_messages` (
              `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `session_id` INT(11) NOT NULL,
              `conversation_id` BIGINT(20) NOT NULL,
              `wa_message_id` VARCHAR(128) DEFAULT NULL,
              `direction` VARCHAR(8) NOT NULL DEFAULT 'in',
              `sender_type` VARCHAR(24) NOT NULL DEFAULT 'customer',
              `sender_user_id` INT(11) DEFAULT NULL,
              `sender_name` VARCHAR(120) DEFAULT NULL,
              `participant_jid` VARCHAR(120) DEFAULT NULL,
              `participant_name` VARCHAR(120) DEFAULT NULL,
              `msg_type` VARCHAR(24) NOT NULL DEFAULT 'text',
              `body` TEXT DEFAULT NULL,
              `media_driver` VARCHAR(16) DEFAULT NULL,
              `media_blob_path` VARCHAR(255) DEFAULT NULL,
              `media_mime` VARCHAR(100) DEFAULT NULL,
              `media_name` VARCHAR(180) DEFAULT NULL,
              `media_size` INT(11) DEFAULT NULL,
              `quoted_wa_msg_id` VARCHAR(128) DEFAULT NULL,
              `quoted_body` VARCHAR(240) DEFAULT NULL,
              `ack_status` VARCHAR(16) NOT NULL DEFAULT 'sent',
              `error_msg` VARCHAR(500) DEFAULT NULL,
              `reactions_json` TEXT DEFAULT NULL,
              `first_response_sec` INT(11) DEFAULT NULL,
              `wa_timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_wam_session_wamid` (`session_id`, `wa_message_id`),
              KEY `ix_wam_conv_id` (`conversation_id`, `id`),
              KEY `ix_wam_conv_ts` (`conversation_id`, `wa_timestamp`, `id`),
              KEY `ix_wam_company_created` (`company_id`, `created_date`),
              KEY `ix_wam_agent_sla` (`company_id`, `sender_user_id`, `created_date`),
              CONSTRAINT `fk_wam_conv` FOREIGN KEY (`conversation_id`) REFERENCES `wa_conversations` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `wa_media_blobs` (
              `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `sha256` CHAR(64) NOT NULL,
              `mime_type` VARCHAR(100) NOT NULL,
              `byte_size` INT(11) NOT NULL,
              `storage_driver` VARCHAR(16) NOT NULL DEFAULT 'azure',
              `storage_path` VARCHAR(255) NOT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_wamb_company_sha` (`company_id`, `sha256`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `wa_quick_replies` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `shortcut` VARCHAR(40) NOT NULL,
              `title` VARCHAR(100) NOT NULL,
              `body` TEXT NOT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `notif_sound` VARCHAR(32) NOT NULL DEFAULT 'wa_web',
              `created_user` VARCHAR(100) DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_waqr_comp_short` (`company_id`, `shortcut`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `wa_omni_settings` (
              `company_id` INT(11) NOT NULL,
              `owner_alert_phone` VARCHAR(32) NOT NULL DEFAULT '',
              `alert_disconnect_enabled` TINYINT(1) NOT NULL DEFAULT 0,
              `telegram_bot_token` VARCHAR(160) NOT NULL DEFAULT '',
              `telegram_chat_id` VARCHAR(64) NOT NULL DEFAULT '',
              `alert_telegram_enabled` TINYINT(1) NOT NULL DEFAULT 0,
              `alert_webhook_url` VARCHAR(255) NOT NULL DEFAULT '',
              `daily_digest_enabled` TINYINT(1) NOT NULL DEFAULT 0,
              `daily_digest_hour` TINYINT(2) NOT NULL DEFAULT 20,
              `last_digest_sent_date` DATE DEFAULT NULL,
              `last_gateway_alert_at` DATETIME DEFAULT NULL,
              `last_auto_refresh_at` DATETIME DEFAULT NULL,
              `reminder_h1_enabled` TINYINT(1) NOT NULL DEFAULT 0,
              `reminder_h1_template` VARCHAR(2000) DEFAULT NULL,
              `reminder_session_key` VARCHAR(64) NOT NULL DEFAULT '',
              `modified_user` VARCHAR(100) DEFAULT NULL,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`company_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($ddls as $sql) {
            $db->query($sql);
        }

        // Upgrade idempoten bila tabel v1 sudah ada sebelumnya
        $colS = $db->query("SHOW COLUMNS FROM `wa_sessions` LIKE 'disconnected_at'");
        if ($colS && $colS->num_rows === 0) {
            $db->query("ALTER TABLE `wa_sessions`
                ADD COLUMN `disconnected_at` DATETIME DEFAULT NULL AFTER `last_error`,
                ADD COLUMN `last_alerted_at` DATETIME DEFAULT NULL AFTER `disconnected_at`");
        }
        if ($colS) {
            $colS->close();
        }
        $colC = $db->query("SHOW COLUMNS FROM `wa_conversations` LIKE 'tags'");
        if ($colC && $colC->num_rows === 0) {
            $db->query("ALTER TABLE `wa_conversations` ADD COLUMN `tags` VARCHAR(255) NOT NULL DEFAULT '' AFTER `status`");
        }
        if ($colC) {
            $colC->close();
        }
    }

    $colQrBody = $db->query("SHOW COLUMNS FROM `wa_quick_replies` LIKE 'body'");
    if ($colQrBody) {
        $qrMeta = $colQrBody->fetch_assoc();
        $colQrBody->close();
        if ($qrMeta && stripos((string) ($qrMeta['Type'] ?? ''), 'varchar') === 0) {
            $db->query("ALTER TABLE `wa_quick_replies` MODIFY COLUMN `body` TEXT NOT NULL");
        }
    }

    $ixTs = $db->query("SHOW INDEX FROM `wa_messages` WHERE Key_name = 'ix_wam_conv_ts'");
    if ($ixTs && $ixTs->num_rows === 0) {
        $db->query("ALTER TABLE `wa_messages` ADD KEY `ix_wam_conv_ts` (`conversation_id`, `wa_timestamp`, `id`)");
    }
    if ($ixTs) {
        $ixTs->close();
    }

    // Upgrade kolom alert cadangan Telegram/Webhook, Daily Digest & auto-refresh watchdog pada wa_omni_settings
    $settingsCols = [
        'telegram_bot_token'    => "VARCHAR(160) NOT NULL DEFAULT '' AFTER `alert_disconnect_enabled`",
        'telegram_chat_id'      => "VARCHAR(64) NOT NULL DEFAULT '' AFTER `telegram_bot_token`",
        'alert_telegram_enabled' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `telegram_chat_id`",
        'alert_webhook_url'     => "VARCHAR(255) NOT NULL DEFAULT '' AFTER `alert_telegram_enabled`",
        'daily_digest_enabled'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `alert_webhook_url`",
        'daily_digest_hour'     => "TINYINT(2) NOT NULL DEFAULT 20 AFTER `daily_digest_enabled`",
        'last_digest_sent_date' => "DATE DEFAULT NULL AFTER `daily_digest_hour`",
        'last_gateway_alert_at' => "DATETIME DEFAULT NULL AFTER `last_digest_sent_date`",
        'last_auto_refresh_at'  => "DATETIME DEFAULT NULL AFTER `last_gateway_alert_at`",
    ];
    $existingSetCols = [];
    if ($rsSetCols = $db->query("SHOW COLUMNS FROM `wa_omni_settings`")) {
        while ($cRow = $rsSetCols->fetch_assoc()) {
            $existingSetCols[(string) ($cRow['Field'] ?? '')] = true;
        }
        $rsSetCols->close();
    }
    foreach ($settingsCols as $cName => $cDef) {
        if (empty($existingSetCols[$cName])) {
            $db->query("ALTER TABLE `wa_omni_settings` ADD COLUMN `{$cName}` {$cDef}");
        }
    }

    if (!$hasPerms) {
        $db->query("INSERT IGNORE INTO permissions (name, description, module) VALUES
            ('wa.view',   'Lihat Inbox WhatsApp Omnichannel & SLA', 'wa'),
            ('wa.reply',  'Balas chat & kelola status percakapan WA', 'wa'),
            ('wa.manage', 'Kelola perangkat WA, QR Code, akses CS & quick reply', 'wa')");
        $db->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.module = 'wa' WHERE r.id = 1");
        $db->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.module = 'wa' WHERE r.id = 2");
        $db->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.name IN ('wa.view','wa.reply') WHERE r.id = 4");
    }

    $colReact = $db->query("SHOW COLUMNS FROM `wa_messages` LIKE 'reactions_json'");
    if ($colReact && $colReact->num_rows === 0) {
        $db->query("ALTER TABLE `wa_messages` ADD COLUMN `reactions_json` TEXT DEFAULT NULL AFTER `error_msg`");
    }
    if ($colReact) {
        $colReact->close();
    }

    $colPin = $db->query("SHOW COLUMNS FROM `wa_conversations` LIKE 'is_pinned'");
    if ($colPin && $colPin->num_rows === 0) {
        $db->query("ALTER TABLE `wa_conversations`
            ADD COLUMN `is_pinned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`,
            ADD COLUMN `pinned_at` DATETIME DEFAULT NULL AFTER `is_pinned`");
    }
    if ($colPin) {
        $colPin->close();
    }

    $colSnd = $db->query("SHOW COLUMNS FROM `wa_sessions` LIKE 'notif_sound'");
    if ($colSnd && $colSnd->num_rows === 0) {
        $db->query("ALTER TABLE `wa_sessions` ADD COLUMN `notif_sound` VARCHAR(32) NOT NULL DEFAULT 'wa_web' AFTER `is_active`");
    }
    if ($colSnd) {
        $colSnd->close();
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_vst_schema_wa_omni_v7'] = 1;
        // Refresh permission array di session bila baru ditambahkan agar halaman langsung bisa diakses
        if (!empty($_SESSION['user_id']) && !empty($_SESSION['role_name']) && function_exists('load_permissions')) {
            $_SESSION['permissions'] = load_permissions((int) $_SESSION['user_id'], (string) $_SESSION['role_name']);
        }
    }
    $done = true;
}

/** Label tipe session WA. */
function wa_omni_session_types(): array
{
    return [
        'cs_hq'      => 'Admin Pusat (CS)',
        'cs_branch'  => 'Admin Cabang (CS)',
        'bot_hermes' => 'WA Bot Hermes (Pola B Mirror)',
    ];
}

/** Secret bersama PHP <-> Node.js wa-gateway (ambil WA_GATEWAY_SECRET atau fallback terderivasi aman). */
function wa_omni_secret(): string
{
    $s = defined('WA_GATEWAY_SECRET') ? trim((string) WA_GATEWAY_SECRET) : '';
    if ($s !== '') {
        return $s;
    }
    if (function_exists('vsudo_app_secret')) {
        return vsudo_app_secret('wa-gateway');
    }
    return hash_hmac('sha256', 'wa-gateway', DB_NAME . '|' . APP_URL);
}

/** Tanda tangani payload JSON + timestamp (ms/sec). */
function wa_omni_sign(string $rawBody, string $timestamp): string
{
    return hash_hmac('sha256', $timestamp . "\n" . $rawBody, wa_omni_secret());
}

/** Verifikasi signature HMAC dari gateway ke webhook PHP (window +/- 300 detik). */
function wa_omni_verify_sig(array $headers, string $rawBody): bool
{
    $norm = [];
    foreach ($headers as $k => $v) {
        $norm[strtolower((string) $k)] = is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
    }
    $ts  = trim($norm['x-wa-timestamp'] ?? ($norm['http_x_wa_timestamp'] ?? ''));
    $sig = trim($norm['x-wa-signature'] ?? ($norm['http_x_wa_signature'] ?? ''));
    if ($ts === '' || $sig === '' || !ctype_digit($ts)) {
        return false;
    }
    if (abs(time() - (int) $ts) > 300) {
        return false;
    }
    $expected = wa_omni_sign($rawBody, $ts);
    return hash_equals($expected, strtolower($sig));
}

/** Token HMAC jangka pendek (5 menit) untuk koneksi browser ke WebSocket wa-gateway (/ws). */
function wa_omni_ws_token(int $userId, ?int $companyId, array $sessionKeys): array
{
    $exp = time() + 300;
    $payload = json_encode([
        'uid'  => $userId,
        'cid'  => $companyId,
        'keys' => array_values(array_unique(array_filter(array_map('strval', $sessionKeys)))),
        'exp'  => $exp,
    ], JSON_UNESCAPED_SLASHES);
    $b64 = rtrim(strtr(base64_encode((string) $payload), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $b64, wa_omni_secret());
    return [
        'token'      => $b64 . '.' . $sig,
        'expires_at' => $exp,
    ];
}

/**
 * Kirim request HTTP terotentikasi HMAC ke service Node.js wa-gateway.
 * Tidak pernah throw; return ['ok' => bool, 'status' => int, 'data' => array, 'error' => string].
 */
function wa_omni_gateway_request(string $method, string $path, ?array $body = null, int $timeout = 8): array
{
    $base = defined('WA_GATEWAY_URL') ? rtrim((string) WA_GATEWAY_URL, '/') : 'http://127.0.0.1:3005';
    $url  = $base . '/' . ltrim($path, '/');
    $json = $body !== null ? (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    $ts   = (string) time();
    $sig  = wa_omni_sign($json, $ts);

    $headers = [
        'Accept: application/json',
        'X-Wa-Timestamp: ' . $ts,
        'X-Wa-Signature: ' . $sig,
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method'        => strtoupper($method),
            'header'        => implode("\r\n", $headers) . "\r\n",
            'content'       => $json,
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = (int) (explode(' ', (string) ($http_response_header[0] ?? ''))[1] ?? 0);
        $err  = $resp === false ? 'Gagal menghubungi WA Gateway' : '';
    }

    if ($resp === false || $code === 0) {
        return ['ok' => false, 'status' => 0, 'data' => [], 'error' => $err ?: 'WA Gateway tidak merespons (' . $base . ').'];
    }
    $decoded = json_decode((string) $resp, true);
    if (!is_array($decoded)) {
        $decoded = [];
    }
    $ok = $code >= 200 && $code < 300 && ($decoded['ok'] ?? true);
    return [
        'ok'     => $ok,
        'status' => $code,
        'data'   => $decoded['data'] ?? $decoded,
        'error'  => $ok ? '' : (string) ($decoded['error'] ?? $decoded['message'] ?? ('HTTP ' . $code)),
    ];
}

/**
 * Ambil daftar nomor WA (`wa_sessions`) yang boleh diakses user.
 * - Super Admin & user `wa.manage`: melihat semua session perusahaan (`can_reply` mengikuti `can('wa.reply')`).
 * - CS lain: ketat hanya session yang dicentang di `wa_session_agents`.
 */
function wa_omni_user_sessions(int $userId, ?int $companyId, bool $activeOnly = true): array
{
    wa_omni_ensure_schema();
    $db = db();
    $isSup = is_super_admin() || can('wa.manage');

    $where = [];
    $types = '';
    $params = [];

    if ($companyId !== null && $companyId > 0) {
        $where[]  = 'ws.company_id = ?';
        $types   .= 'i';
        $params[] = $companyId;
    } elseif (!is_super_admin()) {
        return [];
    }

    if ($activeOnly) {
        $where[] = 'ws.is_active = 1';
    }

    if ($isSup) {
        $wSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
        $sql = "SELECT ws.*, b.name AS branch_name, c.code AS company_code, c.name AS company_name,
                       1 AS access_can_reply
                  FROM wa_sessions ws
                  LEFT JOIN branches b ON b.id = ws.branch_id
                  LEFT JOIN companies c ON c.id = ws.company_id
                  {$wSql}
                 ORDER BY FIELD(ws.session_type, 'cs_hq', 'cs_branch', 'bot_hermes'), ws.id ASC";
    } else {
        $wSql = $where ? (' AND ' . implode(' AND ', $where)) : '';
        $sql = "SELECT ws.*, b.name AS branch_name, c.code AS company_code, c.name AS company_name,
                       wsa.can_reply AS access_can_reply
                  FROM wa_sessions ws
                  INNER JOIN wa_session_agents wsa ON wsa.session_id = ws.id AND wsa.user_id = ?
                  LEFT JOIN branches b ON b.id = ws.branch_id
                  LEFT JOIN companies c ON c.id = ws.company_id
                  WHERE 1=1 {$wSql}
                 ORDER BY FIELD(ws.session_type, 'cs_hq', 'cs_branch', 'bot_hermes'), ws.id ASC";
        $types  = 'i' . $types;
        array_unshift($params, $userId);
    }

    $st = $db->prepare($sql);
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $presets = wa_omni_sound_presets();
    $canReplyPerm = can('wa.reply');
    foreach ($rows as &$r) {
        $r['id']               = (int) $r['id'];
        $r['company_id']       = (int) $r['company_id'];
        $r['branch_id']        = $r['branch_id'] !== null ? (int) $r['branch_id'] : null;
        $r['is_active']        = (int) $r['is_active'];
        $r['access_can_reply'] = ($canReplyPerm && (int) $r['access_can_reply'] === 1) ? 1 : 0;
        $snd                   = trim((string) ($r['notif_sound'] ?? 'wa_web'));
        $r['notif_sound']      = array_key_exists($snd, $presets) ? $snd : 'wa_web';
    }
    unset($r);
    return $rows;
}

/**
 * Daftar preset nada notifikasi bawaan untuk Inbox WhatsApp (seragam untuk semua CS per perangkat).
 *
 * @return array<string,array{label:string,desc:string}>
 */
function wa_omni_sound_presets(): array
{
    return [
        'wa_web'    => ['label' => 'WhatsApp Web (Default)', 'desc' => 'Dua ketuk lembut khas WhatsApp Web'],
        'wa_pop'    => ['label' => 'Pop Lembut', 'desc' => 'Satu ketuk bubble halus, nyaman untuk chat ramai'],
        'chime'     => ['label' => 'Chime Kristal', 'desc' => 'Arpeggio tinggi lembut berkilau'],
        'ding_dong' => ['label' => 'Ding-Dong', 'desc' => 'Dua nada turun klasik, mudah dibedakan'],
        'bell'      => ['label' => 'Bell Ringan', 'desc' => 'Denting bel bersih bernuansa prioritas'],
        'marimba'   => ['label' => 'Marimba 3-Nada', 'desc' => 'Tiga ketuk ceria untuk nomor utama/VIP'],
        'soft_ping' => ['label' => 'Soft Ping', 'desc' => 'Ping modern singkat dan sangat halus'],
        'mute'      => ['label' => 'Hening (Tanpa Suara)', 'desc' => 'Nonaktifkan bunyi khusus perangkat ini'],
    ];
}

/** Map [session_id => row] untuk pengecekan akses O(1). */
function wa_omni_user_session_map(int $userId, ?int $companyId, bool $activeOnly = true): array
{
    $map = [];
    foreach (wa_omni_user_sessions($userId, $companyId, $activeOnly) as $s) {
        $map[(int) $s['id']] = $s;
    }
    return $map;
}

/** Pastikan user berhak mengakses session tertentu (dan opsional wajib can_reply). */
function wa_omni_assert_session_access(int $sessionId, bool $needReply = false): array
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    $cid = active_company_id();
    $map = wa_omni_user_session_map($uid, $cid, false);
    if (!isset($map[$sessionId])) {
        throw new RuntimeException('Anda tidak memiliki akses ke nomor WhatsApp ini.');
    }
    $sess = $map[$sessionId];
    if ($needReply && (int) $sess['access_can_reply'] !== 1) {
        throw new RuntimeException('Akses Anda pada nomor WhatsApp ini hanya Pantau Saja (tidak dapat membalas).');
    }
    return $sess;
}

/** Normalisasi JID WA menjadi nomor 628... bila berupa JID telepon standar (@s.whatsapp.net / @c.us). */
function wa_omni_jid_to_phone(string $jid): string
{
    $jid = trim($jid);
    if ($jid === '' || str_ends_with($jid, '@g.us') || str_ends_with($jid, '@lid') || $jid === 'status@broadcast') {
        return '';
    }
    $local = explode('@', $jid)[0] ?? '';
    $local = explode(':', $local)[0] ?? ''; // buang device suffix :0 / :12
    $digits = preg_replace('/\D+/', '', $local);
    if ($digits === '') {
        return '';
    }
    return normalize_phone_62($digits) ?? $digits;
}

/** MIME type yang diizinkan disimpan (cegah upload aktif HTML/SVG/PHP). */
function wa_omni_allowed_mime(string $mime): ?string
{
    $base = strtolower(trim(explode(';', $mime)[0] ?? ''));
    $map = [
        'image/jpeg'      => 'jpg',
        'image/jpg'       => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'image/gif'       => 'gif',
        'application/pdf' => 'pdf',
        'audio/ogg'       => 'ogg',
        'audio/mpeg'      => 'mp3',
        'audio/mp4'       => 'm4a',
        'audio/aac'       => 'aac',
        'audio/wav'       => 'wav',
        'audio/webm'      => 'webm',
        'video/mp4'       => 'mp4',
        'video/3gpp'      => '3gp',
        'text/plain'      => 'txt',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];
    return $map[$base] ?? null;
}

/**
 * Simpan media chat ke Azure Blob Storage (prioritas) atau disk lokal privat (`storage/wa_media/`)
 * dengan optimasi resize ringan (jika ext GD tersedia) & deduplikasi SHA-256 per company.
 *
 * @return array{driver:string, path:string, mime:string, size:int, sha256:string}|null
 */
function wa_omni_store_media(int $companyId, string $binaryData, string $mimeType, string $origName = ''): ?array
{
    wa_omni_ensure_schema();
    if ($binaryData === '' || strlen($binaryData) > 15 * 1024 * 1024) {
        return null;
    }
    $cleanMime = strtolower(trim(explode(';', $mimeType)[0] ?? ''));
    if ($cleanMime === 'image/jpg') {
        $cleanMime = 'image/jpeg';
    }
    $ext = wa_omni_allowed_mime($cleanMime);
    if ($ext === null) {
        return null;
    }

    // Kompres gambar besar bila GD tersedia & aman (hemat Azure Blob & kuota)
    if (extension_loaded('gd') && in_array($cleanMime, ['image/jpeg', 'image/png'], true) && strlen($binaryData) > 250 * 1024) {
        $img = @imagecreatefromstring($binaryData);
        if ($img !== false) {
            $w = imagesx($img);
            $h = imagesy($img);
            $maxDim = 1600;
            if ($w > $maxDim || $h > $maxDim) {
                $ratio = min($maxDim / $w, $maxDim / $h);
                $nw = max(1, (int) round($w * $ratio));
                $nh = max(1, (int) round($h * $ratio));
                $dst = imagecreatetruecolor($nw, $nh);
                if ($cleanMime === 'image/png') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                }
                imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($img);
                $img = $dst;
            }
            ob_start();
            if ($cleanMime === 'image/png') {
                imagepng($img, null, 7);
            } else {
                imagejpeg($img, null, 82);
            }
            $reencoded = (string) ob_get_clean();
            imagedestroy($img);
            if ($reencoded !== '' && strlen($reencoded) < strlen($binaryData)) {
                $binaryData = $reencoded;
            }
        }
    }

    $sha256 = hash('sha256', $binaryData);
    $size   = strlen($binaryData);
    $db     = db();

    // Cek deduplikasi SHA-256 pada perusahaan ini
    $chk = $db->prepare('SELECT storage_driver, storage_path, mime_type, byte_size FROM wa_media_blobs WHERE company_id = ? AND sha256 = ? LIMIT 1');
    $chk->bind_param('is', $companyId, $sha256);
    $chk->execute();
    $ex = $chk->get_result()->fetch_assoc();
    $chk->close();
    if ($ex && !empty($ex['storage_path'])) {
        return [
            'driver' => (string) $ex['storage_driver'],
            'path'   => (string) $ex['storage_path'],
            'mime'   => (string) $ex['mime_type'],
            'size'   => (int) $ex['byte_size'],
            'sha256' => $sha256,
            'binary' => $binaryData,
        ];
    }

    $driver = '';
    $path   = '';
    $slug   = substr($sha256, 0, 16);

    if (azure_blob_is_enabled()) {
        $prefix   = azure_blob_company_prefix($companyId);
        $blobPath = $prefix . '/wa/media/' . date('Y-m') . '/' . $slug . '.' . $ext;
        if (azure_blob_put($blobPath, $binaryData, $cleanMime)) {
            $driver = 'azure';
            $path   = $blobPath;
        }
    }

    if ($path === '') {
        $relPath  = $companyId . '/' . date('Y-m') . '/' . $slug . '.' . $ext;
        $fullPath = dirname(__DIR__) . '/storage/wa_media/' . $relPath;
        $dir      = dirname($fullPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        if (@file_put_contents($fullPath, $binaryData) === false) {
            return null;
        }
        $driver = 'local';
        $path   = $relPath;
    }

    $ins = $db->prepare('INSERT IGNORE INTO wa_media_blobs (company_id, sha256, mime_type, byte_size, storage_driver, storage_path)
        VALUES (?, ?, ?, ?, ?, ?)');
    $ins->bind_param('ississ', $companyId, $sha256, $cleanMime, $size, $driver, $path);
    $ins->execute();
    $ins->close();

    return [
        'driver' => $driver,
        'path'   => $path,
        'mime'   => $cleanMime,
        'size'   => $size,
        'sha256' => $sha256,
        'binary' => $binaryData,
    ];
}

/** URL media untuk UI inbox (SAS Azure Blob atau endpoint privat `api/wa/media.php`). */
function wa_omni_media_url(array $msg): string
{
    $path = trim((string) ($msg['media_blob_path'] ?? ''));
    if ($path === '') {
        return '';
    }
    $driver = (string) ($msg['media_driver'] ?? 'azure');
    if ($driver === 'local') {
        return APP_URL . '/api/wa/media.php?msg_id=' . (int) ($msg['id'] ?? 0);
    }
    $url = azure_blob_url($path, 60);
    if ($url !== '') {
        return $url;
    }
    // Fallback bila env Azure dimatikan sementara
    return APP_URL . '/api/wa/media.php?msg_id=' . (int) ($msg['id'] ?? 0);
}

/** Cari passenger_id perusahaan berdasar nomor telepon 628... */
function wa_omni_match_passenger(int $companyId, string $phone62): ?int
{
    if ($companyId <= 0 || $phone62 === '' || strlen($phone62) < 8) {
        return null;
    }
    $db = db();
    $zero = str_starts_with($phone62, '62') ? ('0' . substr($phone62, 2)) : $phone62;
    $plus = '+' . $phone62;
    $st = $db->prepare('SELECT id FROM passengers WHERE company_id = ? AND phone_number IN (?, ?, ?) ORDER BY id DESC LIMIT 1');
    $st->bind_param('isss', $companyId, $phone62, $zero, $plus);
    $st->execute();
    $pid = $st->get_result()->fetch_column();
    $st->close();
    return $pid ? (int) $pid : null;
}

/** Ringkasan singkat preview chat untuk kolom kiri inbox. */
function wa_omni_preview_text(string $msgType, ?string $body, ?string $mediaName = null): string
{
    if ($msgType === 'deleted') {
        return 'Pesan ini telah dihapus';
    }
    $b = trim(preg_replace('/\s+/', ' ', (string) $body));
    $prefix = match ($msgType) {
        'image'    => '[Foto] ',
        'document' => '[Dokumen' . ($mediaName ? ' ' . $mediaName : '') . '] ',
        'audio'    => '[Voice/Audio] ',
        'video'    => '[Video] ',
        'location' => '[Lokasi] ',
        'sticker'  => '[Stiker] ',
        'note'     => '[Catatan Internal] ',
        'deleted'  => 'Pesan ini telah dihapus',
        default    => '',
    };
    $txt = $prefix . $b;
    if ($txt === '') {
        $txt = '[Pesan]';
    }
    return mb_substr($txt, 0, 280, 'UTF-8');
}

/** Hitung ulang preview & timestamp terakhir conversation setelah pesan dihapus / di-revoke. */
function wa_omni_recompute_conv_summary(int $convId): void
{
    if ($convId <= 0) {
        return;
    }
    $db = db();

    $stLast = $db->prepare('SELECT msg_type, body, media_name, sender_type, wa_timestamp FROM wa_messages WHERE conversation_id = ? ORDER BY wa_timestamp DESC, id DESC LIMIT 1');
    $stLast->bind_param('i', $convId);
    $stLast->execute();
    $lastRow = $stLast->get_result()->fetch_assoc();
    $stLast->close();

    $stIn = $db->prepare("SELECT MAX(wa_timestamp) FROM wa_messages WHERE conversation_id = ? AND direction = 'in'");
    $stIn->bind_param('i', $convId);
    $stIn->execute();
    $lastIn = $stIn->get_result()->fetch_column() ?: null;
    $stIn->close();

    $stOut = $db->prepare("SELECT MAX(wa_timestamp) FROM wa_messages WHERE conversation_id = ? AND direction = 'out' AND msg_type <> 'note'");
    $stOut->bind_param('i', $convId);
    $stOut->execute();
    $lastOut = $stOut->get_result()->fetch_column() ?: null;
    $stOut->close();

    if (!$lastRow) {
        $up = $db->prepare("UPDATE wa_conversations SET last_message_at = NULL, last_message_preview = '', last_sender_type = NULL, last_inbound_at = NULL, last_outbound_at = NULL, modified_date = NOW() WHERE id = ?");
        $up->bind_param('i', $convId);
        $up->execute();
        $up->close();
        return;
    }

    $lastAt  = (string) $lastRow['wa_timestamp'];
    $preview = wa_omni_preview_text((string) $lastRow['msg_type'], (string) ($lastRow['body'] ?? ''), $lastRow['media_name'] ?? null);
    $sType   = (string) ($lastRow['sender_type'] ?? 'customer');
    $inStr   = $lastIn !== null ? (string) $lastIn : null;
    $outStr  = $lastOut !== null ? (string) $lastOut : null;

    $up = $db->prepare('UPDATE wa_conversations
        SET last_message_at = ?, last_message_preview = ?, last_sender_type = ?, last_inbound_at = ?, last_outbound_at = ?, modified_date = NOW()
        WHERE id = ?');
    $up->bind_param('sssssi', $lastAt, $preview, $sType, $inStr, $outStr, $convId);
    $up->execute();
    $up->close();
}

/** Rank monotonic status centang pesan keluar. */
function wa_omni_ack_rank(string $ack): int
{
    return match ($ack) {
        'failed'    => 0,
        'pending'   => 1,
        'sent'      => 2,
        'delivered' => 3,
        'read'      => 4,
        default     => 1,
    };
}

/**
 * Konversi & gabungkan percakapan lama `@lid` ke JID telepon asli + nama kontak / penumpang.
 * Aman terhadap duplicate `(session_id, remote_jid)` dan menjaga riwayat pesan saat penggabungan.
 *
 * @param array<int, array<string, mixed>> $items
 * @return array{updated:int, merged:int}
 */
function wa_omni_resolve_lid_conversations(int $companyId, int $sessionId, array $items): array
{
    $db = db();
    $updated = 0;
    $merged  = 0;
    if ($sessionId <= 0 || !$items) {
        return ['updated' => 0, 'merged' => 0];
    }

    $items = array_slice($items, 0, 250);
    $stFindLid = $db->prepare('SELECT * FROM wa_conversations
        WHERE session_id = ? AND is_group = 0 AND (remote_jid = ? OR lid_jid = ?)
        ORDER BY id ASC LIMIT 1');
    $stFindCanon = $db->prepare('SELECT * FROM wa_conversations
        WHERE session_id = ? AND is_group = 0 AND remote_jid = ? AND id <> ?
        ORDER BY id ASC LIMIT 1');
    $stUpConv = $db->prepare('UPDATE wa_conversations
        SET remote_jid = ?, lid_jid = ?, phone = ?, contact_name = ?, passenger_id = ?, modified_date = NOW()
        WHERE id = ?');
    $stUpName = $db->prepare('UPDATE wa_conversations
        SET contact_name = ?, modified_date = NOW()
        WHERE id = ?');
    $stMoveMsgs = $db->prepare('UPDATE wa_messages SET conversation_id = ? WHERE conversation_id = ?');
    $stUpCanon = $db->prepare('UPDATE wa_conversations
        SET lid_jid = COALESCE(NULLIF(lid_jid, ""), ?),
            phone = COALESCE(NULLIF(phone, ""), ?),
            contact_name = ?,
            passenger_id = COALESCE(passenger_id, ?),
            tags = ?,
            unread_count = unread_count + ?,
            modified_date = NOW()
        WHERE id = ?');
    $stDelLid = $db->prepare('DELETE FROM wa_conversations WHERE id = ?');

    $isGenericName = static function (string $name, string $phone): bool {
        $n = trim($name);
        if ($n === '' || $n === $phone || str_ends_with($n, '@lid') || str_ends_with($n, '@s.whatsapp.net')) {
            return true;
        }
        return (bool) preg_match('/^\+?\d{7,}$/', $n);
    };

    try {
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $lid = trim((string) preg_replace('/:\d+@/', '@', (string) ($it['lid_jid'] ?? '')));
            if ($lid === '' || !str_ends_with($lid, '@lid')) {
                continue;
            }
            $phoneJid = trim((string) preg_replace('/:\d+@/', '@', (string) ($it['phone_jid'] ?? '')));
            $phone62  = $phoneJid !== '' ? wa_omni_jid_to_phone($phoneJid) : '';
            $canonJid = $phone62 !== '' ? ($phone62 . '@s.whatsapp.net') : '';
            $rawName  = mb_substr(trim((string) ($it['name'] ?? '')), 0, 160, 'UTF-8');
            $cleanName = $isGenericName($rawName, $phone62) ? '' : $rawName;

            $stFindLid->bind_param('iss', $sessionId, $lid, $lid);
            $stFindLid->execute();
            $lidRow = $stFindLid->get_result()->fetch_assoc();
            if (!$lidRow) {
                continue;
            }
            $lidConvId = (int) $lidRow['id'];
            $curName   = (string) ($lidRow['contact_name'] ?? '');
            $curPhone  = (string) ($lidRow['phone'] ?? '');
            $curPax    = !empty($lidRow['passenger_id']) ? (int) $lidRow['passenger_id'] : null;

            if ($canonJid === '') {
                if ($cleanName !== '' && $isGenericName($curName, $curPhone)) {
                    $stUpName->bind_param('si', $cleanName, $lidConvId);
                    $stUpName->execute();
                    $updated++;
                }
                continue;
            }

            $paxId = $curPax ?? wa_omni_match_passenger($companyId, $phone62);
            $paxName = '';
            if ($cleanName === '' && $paxId) {
                $pSt = $db->prepare('SELECT name FROM passengers WHERE id = ? LIMIT 1');
                $pSt->bind_param('i', $paxId);
                $pSt->execute();
                $paxName = mb_substr(trim((string) ($pSt->get_result()->fetch_column() ?: '')), 0, 160, 'UTF-8');
                $pSt->close();
            }

            $stFindCanon->bind_param('isi', $sessionId, $canonJid, $lidConvId);
            $stFindCanon->execute();
            $canonRow = $stFindCanon->get_result()->fetch_assoc();

            if (!$canonRow) {
                $nextName = $curName;
                if ($isGenericName($curName, $curPhone)) {
                    $nextName = $cleanName !== '' ? $cleanName : ($paxName !== '' ? $paxName : $phone62);
                }
                $stUpConv->bind_param('ssssii', $canonJid, $lid, $phone62, $nextName, $paxId, $lidConvId);
                $stUpConv->execute();
                $updated++;
            } else {
                $canonId    = (int) $canonRow['id'];
                $canonName  = (string) ($canonRow['contact_name'] ?? '');
                $canonPhone = (string) ($canonRow['phone'] ?? '');
                $nextName   = $canonName;
                if ($isGenericName($canonName, $canonPhone)) {
                    $nextName = $cleanName !== ''
                        ? $cleanName
                        : (!$isGenericName($curName, $curPhone) ? $curName : ($paxName !== '' ? $paxName : $phone62));
                }
                $mergedTagsArr = array_values(array_unique(array_filter(array_merge(
                    explode(',', (string) ($canonRow['tags'] ?? '')),
                    explode(',', (string) ($lidRow['tags'] ?? ''))
                ))));
                $mergedTags = mb_substr(implode(',', array_slice($mergedTagsArr, 0, 8)), 0, 255, 'UTF-8');
                $addUnread  = max(0, (int) ($lidRow['unread_count'] ?? 0));

                $db->begin_transaction();
                try {
                    $stMoveMsgs->bind_param('ii', $canonId, $lidConvId);
                    $stMoveMsgs->execute();
                    $stUpCanon->bind_param('sssisii', $lid, $phone62, $nextName, $paxId, $mergedTags, $addUnread, $canonId);
                    $stUpCanon->execute();
                    $stDelLid->bind_param('i', $lidConvId);
                    $stDelLid->execute();
                    $db->commit();
                    wa_omni_recompute_conv_summary($canonId);
                    $merged++;
                } catch (Throwable $ex) {
                    $db->rollback();
                    throw $ex;
                }
            }
        }
    } finally {
        $stFindLid->close();
        $stFindCanon->close();
        $stUpConv->close();
        $stUpName->close();
        $stMoveMsgs->close();
        $stUpCanon->close();
        $stDelLid->close();
    }

    return ['updated' => $updated, 'merged' => $merged];
}

/**
 * Proses event webhook dari `wa-gateway` (`connection`, `message`, `ack`, `group_subject`).
 *
 * @return array<string, mixed>
 */
function wa_omni_ingest_webhook(array $event): array
{
    wa_omni_ensure_schema();
    $db         = db();
    $type       = trim((string) ($event['event'] ?? ''));
    $sessionKey = trim((string) ($event['session_key'] ?? ''));
    if ($type === '' || $sessionKey === '') {
        return ['ok' => false, 'error' => 'event atau session_key kosong'];
    }

    $st = $db->prepare('SELECT * FROM wa_sessions WHERE session_key = ? LIMIT 1');
    $st->bind_param('s', $sessionKey);
    $st->execute();
    $sess = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$sess) {
        return ['ok' => false, 'error' => 'session tidak ditemukan'];
    }
    $sid = (int) $sess['id'];
    $cid = (int) $sess['company_id'];

    if ($type === 'connection') {
        $status = trim((string) ($event['status'] ?? 'disconnected'));
        if (!in_array($status, ['disconnected', 'connecting', 'qr', 'connected'], true)) {
            $status = 'disconnected';
        }
        $qr      = isset($event['qr_code']) ? (string) $event['qr_code'] : null;
        $pairing = isset($event['pairing_code']) ? substr((string) $event['pairing_code'], 0, 32) : null;
        $phone   = isset($event['phone_number']) ? wa_omni_jid_to_phone((string) $event['phone_number']) : '';
        if ($phone === '' && !empty($event['phone_number'])) {
            $phone = preg_replace('/\D+/', '', (string) $event['phone_number']);
        }
        $errMsg = isset($event['error']) ? substr((string) $event['error'], 0, 500) : null;

        if ($status === 'connected') {
            $up = $db->prepare('UPDATE wa_sessions
                SET status = ?, qr_code = NULL, pairing_code = NULL, last_error = NULL,
                    disconnected_at = NULL, last_alerted_at = NULL,
                    phone_number = COALESCE(NULLIF(?, \'\'), phone_number),
                    last_connected_at = NOW(), last_seen_at = NOW()
                WHERE id = ?');
            $up->bind_param('ssi', $status, $phone, $sid);
        } elseif ($status === 'disconnected') {
            $up = $db->prepare('UPDATE wa_sessions
                SET status = ?, qr_code = ?, pairing_code = ?, last_error = ?,
                    disconnected_at = COALESCE(disconnected_at, NOW()), last_seen_at = NOW()
                WHERE id = ?');
            $up->bind_param('ssssi', $status, $qr, $pairing, $errMsg, $sid);
        } else {
            $up = $db->prepare('UPDATE wa_sessions
                SET status = ?, qr_code = ?, pairing_code = ?, last_error = ?, last_seen_at = NOW()
                WHERE id = ?');
            $up->bind_param('ssssi', $status, $qr, $pairing, $errMsg, $sid);
        }
        $up->execute();
        $up->close();
        return ['ok' => true, 'event' => 'connection', 'status' => $status];
    }

    if ($type === 'ack') {
        $wamid = trim((string) ($event['wa_message_id'] ?? ''));
        $ack   = trim((string) ($event['ack_status'] ?? 'sent'));
        if ($wamid === '' || !in_array($ack, ['pending', 'sent', 'delivered', 'read', 'failed'], true)) {
            return ['ok' => false, 'error' => 'ack tidak valid'];
        }
        $chk = $db->prepare('SELECT id, ack_status FROM wa_messages WHERE session_id = ? AND wa_message_id = ? LIMIT 1');
        $chk->bind_param('is', $sid, $wamid);
        $chk->execute();
        $msgRow = $chk->get_result()->fetch_assoc();
        $chk->close();
        if (!$msgRow) {
            return ['ok' => true, 'ignored' => 'unknown_wamid'];
        }
        if (wa_omni_ack_rank($ack) > wa_omni_ack_rank((string) $msgRow['ack_status']) || $ack === 'failed') {
            $up = $db->prepare('UPDATE wa_messages SET ack_status = ? WHERE id = ?');
            $mid = (int) $msgRow['id'];
            $up->bind_param('si', $ack, $mid);
            $up->execute();
            $up->close();
        }
        return ['ok' => true, 'event' => 'ack'];
    }

    if ($type === 'group_subject') {
        $gjid = trim((string) ($event['remote_jid'] ?? ''));
        $subj = mb_substr(trim((string) ($event['subject'] ?? '')), 0, 160, 'UTF-8');
        if (str_ends_with($gjid, '@g.us') && $subj !== '') {
            $up = $db->prepare('UPDATE wa_conversations SET contact_name = ?, modified_date = NOW() WHERE session_id = ? AND remote_jid = ?');
            $up->bind_param('sis', $subj, $sid, $gjid);
            $up->execute();
            $up->close();
        }
        return ['ok' => true, 'event' => 'group_subject'];
    }

    if ($type === 'revoke') {
        $wamid = trim((string) ($event['wa_message_id'] ?? ''));
        if ($wamid === '') {
            return ['ok' => false, 'error' => 'wa_message_id kosong'];
        }
        $chk = $db->prepare('SELECT id, conversation_id FROM wa_messages WHERE session_id = ? AND wa_message_id = ? LIMIT 1');
        $chk->bind_param('is', $sid, $wamid);
        $chk->execute();
        $msgRow = $chk->get_result()->fetch_assoc();
        $chk->close();
        if (!$msgRow) {
            return ['ok' => true, 'ignored' => 'unknown_wamid'];
        }
        $mid = (int) $msgRow['id'];
        $upR = $db->prepare("UPDATE wa_messages
            SET msg_type = 'deleted', body = '', media_driver = NULL, media_blob_path = NULL,
                media_mime = NULL, media_name = NULL, media_size = NULL,
                quoted_wa_msg_id = NULL, quoted_body = NULL, error_msg = NULL, reactions_json = NULL
            WHERE id = ?");
        $upR->bind_param('i', $mid);
        $upR->execute();
        $upR->close();
        wa_omni_recompute_conv_summary((int) $msgRow['conversation_id']);
        return ['ok' => true, 'event' => 'revoke', 'message_id' => $mid];
    }

    if ($type === 'reaction') {
        $wamid = trim((string) ($event['target_wa_msg_id'] ?? ''));
        if ($wamid === '') {
            return ['ok' => false, 'error' => 'target_wa_msg_id kosong'];
        }
        $chk = $db->prepare("SELECT id FROM wa_messages WHERE session_id = ? AND wa_message_id = ? AND msg_type <> 'deleted' LIMIT 1");
        $chk->bind_param('is', $sid, $wamid);
        $chk->execute();
        $mid = (int) ($chk->get_result()->fetch_column() ?: 0);
        $chk->close();
        if ($mid <= 0) {
            return ['ok' => true, 'ignored' => 'unknown_reaction_target'];
        }
        $fromMe    = !empty($event['from_me']);
        $senderKey = $fromMe
            ? 'self'
            : (trim((string) ($event['participant_jid'] ?? '')) ?: trim((string) ($event['remote_jid'] ?? 'customer')));
        $senderName = $fromMe ? 'Anda' : mb_substr(trim((string) ($event['push_name'] ?? '')), 0, 60, 'UTF-8');
        $emoji      = mb_substr(trim((string) ($event['emoji'] ?? '')), 0, 16, 'UTF-8');
        $list       = wa_omni_apply_reaction_to_msg($mid, $senderKey, $emoji, $fromMe, $senderName);
        return ['ok' => true, 'event' => 'reaction', 'message_id' => $mid, 'reactions' => $list];
    }

    if ($type === 'lid_sync') {
        $lidItems = is_array($event['items'] ?? null) ? $event['items'] : [];
        $resLid   = wa_omni_resolve_lid_conversations($cid, $sid, $lidItems);
        return [
            'ok'      => true,
            'event'   => 'lid_sync',
            'updated' => $resLid['updated'],
            'merged'  => $resLid['merged'],
        ];
    }

    if ($type === 'history_batch') {
        $rawItems = is_array($event['items'] ?? null) ? $event['items'] : [];
        if (count($rawItems) > 250) {
            $rawItems = array_slice($rawItems, 0, 250);
        }
        $inserted = 0;
        $skipped  = 0;
        $nowUnix  = time();

        $stDup = $db->prepare('SELECT id FROM wa_messages WHERE session_id = ? AND wa_message_id = ? LIMIT 1');
        $stCg  = $db->prepare('SELECT * FROM wa_conversations WHERE session_id = ? AND remote_jid = ? LIMIT 1');
        $stCd  = $db->prepare("SELECT * FROM wa_conversations
            WHERE session_id = ?
              AND (remote_jid = ?
                   OR (? <> '' AND lid_jid = ?)
                   OR (? <> '' AND phone = ?))
            ORDER BY id ASC LIMIT 1");
        $stInsC = $db->prepare('INSERT INTO wa_conversations
            (company_id, session_id, remote_jid, lid_jid, is_group, phone, contact_name, passenger_id, status, unread_count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)');
        $stChkDupJid = $db->prepare('SELECT id FROM wa_conversations WHERE session_id = ? AND remote_jid = ? AND id <> ? LIMIT 1');
        $stUpMeta = $db->prepare('UPDATE wa_conversations
            SET remote_jid = ?, lid_jid = ?, phone = ?, contact_name = ?, passenger_id = ?
            WHERE id = ?');
        $stInsM = $db->prepare('INSERT IGNORE INTO wa_messages
            (company_id, session_id, conversation_id, wa_message_id, direction, sender_type, sender_user_id, sender_name,
             participant_jid, participant_name, msg_type, body, media_driver, media_blob_path, media_mime, media_name, media_size,
             quoted_wa_msg_id, quoted_body, ack_status, first_response_sec, wa_timestamp, created_date)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, NULL, ?, ?, ?, NULL, ?, ?)');
        $stUpConv = $db->prepare("UPDATE wa_conversations
            SET last_inbound_at = IF(? = 0, GREATEST(COALESCE(last_inbound_at, '1970-01-01'), ?), last_inbound_at),
                last_outbound_at = IF(? = 1, GREATEST(COALESCE(last_outbound_at, '1970-01-01'), ?), last_outbound_at),
                last_message_preview = IF(last_message_at IS NULL OR ? >= last_message_at, ?, last_message_preview),
                last_sender_type = IF(last_message_at IS NULL OR ? >= last_message_at, ?, last_sender_type),
                last_message_at = GREATEST(COALESCE(last_message_at, '1970-01-01'), ?),
                modified_date = NOW()
            WHERE id = ?");

        $db->begin_transaction();
        try {
            $convCache = [];
            foreach ($rawItems as $it) {
                if (!is_array($it)) {
                    $skipped++;
                    continue;
                }
                $rJid    = trim((string) ($it['remote_jid'] ?? ''));
                $rJidAlt = trim((string) ($it['remote_jid_alt'] ?? ''));
                if ($rJid === '' || $rJid === 'status@broadcast' || str_ends_with($rJid, '@broadcast') || str_ends_with($rJid, '@newsletter')) {
                    $skipped++;
                    continue;
                }

                $wamid = trim((string) ($it['wa_message_id'] ?? ''));
                if ($wamid !== '') {
                    $stDup->bind_param('is', $sid, $wamid);
                    $stDup->execute();
                    $hasDup = $stDup->get_result()->num_rows > 0;
                    if ($hasDup) {
                        $skipped++;
                        continue;
                    }
                }

                $isGroup = str_ends_with($rJid, '@g.us') ? 1 : 0;
                $fromMe  = !empty($it['from_me']);
                $dir     = $fromMe ? 'out' : 'in';

                $phone = '';
                $lidJid = null;
                $canonicalJid = $rJid;
                if ($isGroup === 0) {
                    foreach (array_filter([$rJid, $rJidAlt]) as $cj) {
                        if (str_ends_with($cj, '@lid')) {
                            $lidJid = $cj;
                        }
                        if ($phone === '') {
                            $p = wa_omni_jid_to_phone($cj);
                            if ($p !== '') {
                                $phone = $p;
                            }
                        }
                    }
                    if ($phone !== '') {
                        $canonicalJid = $phone . '@s.whatsapp.net';
                    }
                }

                if ($fromMe) {
                    $senderType = ((string) ($sess['session_type'] ?? '') === 'bot_hermes') ? 'bot_hermes' : 'phone_device';
                    $senderName = $senderType === 'bot_hermes' ? 'Bot Hermes' : 'Via HP';
                } else {
                    $senderType = 'customer';
                    $senderName = mb_substr(trim((string) ($it['push_name'] ?? $it['contact_name'] ?? '')), 0, 120, 'UTF-8');
                    if ($senderName === '') {
                        $senderName = $phone !== '' ? $phone : $rJid;
                    }
                }

                $partJid  = $isGroup ? trim((string) ($it['participant_jid'] ?? '')) : null;
                $partName = $isGroup ? mb_substr(trim((string) ($it['participant_name'] ?? $it['push_name'] ?? '')), 0, 120, 'UTF-8') : null;
                if ($isGroup && ($partName === '' || $partName === null) && $partJid) {
                    $partName = wa_omni_jid_to_phone($partJid) ?: $partJid;
                }

                $candName = $isGroup
                    ? mb_substr(trim((string) ($it['group_subject'] ?? '')), 0, 160, 'UTF-8')
                    : mb_substr(trim((string) ($it['contact_name'] ?? (!$fromMe ? ($it['push_name'] ?? '') : ''))), 0, 160, 'UTF-8');
                $contactName = $candName !== ''
                    ? $candName
                    : ($isGroup ? ('Grup ' . explode('@', $rJid)[0]) : ($phone !== '' ? $phone : $rJid));

                $msgTsUnix = !empty($it['timestamp']) ? (int) $it['timestamp'] : $nowUnix;
                if ($msgTsUnix < 1500000000) {
                    $msgTsUnix = $nowUnix;
                }
                $msgTsStr = date('Y-m-d H:i:s', $msgTsUnix);

                $cacheKey = $isGroup ? $canonicalJid : ($canonicalJid . '|' . ($lidJid ?? '') . '|' . $phone);
                $conv = $convCache[$cacheKey] ?? null;
                if ($conv === null) {
                    if ($isGroup) {
                        $stCg->bind_param('is', $sid, $canonicalJid);
                        $stCg->execute();
                        $conv = $stCg->get_result()->fetch_assoc() ?: null;
                    } else {
                        $lidSearch = $lidJid ?? '';
                        $stCd->bind_param('isssss', $sid, $canonicalJid, $lidSearch, $lidSearch, $phone, $phone);
                        $stCd->execute();
                        $conv = $stCd->get_result()->fetch_assoc() ?: null;
                    }
                }

                $paxId = $conv ? ($conv['passenger_id'] ? (int) $conv['passenger_id'] : null) : null;
                if (!$isGroup && $paxId === null && $phone !== '') {
                    $paxId = wa_omni_match_passenger($cid, $phone);
                }

                if (!$conv) {
                    $initStatus = ($msgTsUnix < ($nowUnix - 86400)) ? 'resolved' : 'open';
                    $stInsC->bind_param('iississis', $cid, $sid, $canonicalJid, $lidJid, $isGroup, $phone, $contactName, $paxId, $initStatus);
                    $stInsC->execute();
                    $convId = (int) $db->insert_id;
                    $conv = [
                        'id'           => $convId,
                        'remote_jid'   => $canonicalJid,
                        'lid_jid'      => $lidJid,
                        'phone'        => $phone,
                        'contact_name' => $contactName,
                        'passenger_id' => $paxId,
                    ];
                } else {
                    $convId = (int) $conv['id'];
                    $newName = (string) ($conv['contact_name'] ?? '');
                    if ($isGroup && $candName !== '') {
                        $newName = $candName;
                    } elseif (!$isGroup && $candName !== '' && ($newName === '' || $newName === $phone || str_ends_with($newName, '@lid') || ctype_digit(str_replace('+', '', $newName)))) {
                        $newName = $candName;
                    }
                    $updJid = (string) $conv['remote_jid'];
                    if (!$isGroup && $phone !== '' && str_ends_with($updJid, '@lid') && $canonicalJid !== $updJid) {
                        $stChkDupJid->bind_param('isi', $sid, $canonicalJid, $convId);
                        $stChkDupJid->execute();
                        if ($stChkDupJid->get_result()->num_rows === 0) {
                            $updJid = $canonicalJid;
                        }
                    }
                    $updLid = $lidJid ?: ($conv['lid_jid'] ?: null);
                    $updPh  = $phone !== '' ? $phone : (string) $conv['phone'];
                    if ($updJid !== $conv['remote_jid'] || $updLid !== $conv['lid_jid'] || $updPh !== $conv['phone'] || $newName !== $conv['contact_name'] || $paxId !== ($conv['passenger_id'] ? (int) $conv['passenger_id'] : null)) {
                        $stUpMeta->bind_param('ssssii', $updJid, $updLid, $updPh, $newName, $paxId, $convId);
                        $stUpMeta->execute();
                        $conv['remote_jid']   = $updJid;
                        $conv['lid_jid']      = $updLid;
                        $conv['phone']        = $updPh;
                        $conv['contact_name'] = $newName;
                        $conv['passenger_id'] = $paxId;
                    }
                }
                $convCache[$cacheKey] = $conv;

                $msgType = trim((string) ($it['msg_type'] ?? 'text'));
                if (!in_array($msgType, ['text', 'image', 'document', 'audio', 'video', 'location', 'sticker', 'note'], true)) {
                    $msgType = 'text';
                }
                $body       = isset($it['body']) ? (string) $it['body'] : '';
                $mediaName  = !empty($it['media_name']) ? mb_substr((string) $it['media_name'], 0, 180, 'UTF-8') : null;
                $quotedId   = !empty($it['quoted_wa_msg_id']) ? substr((string) $it['quoted_wa_msg_id'], 0, 128) : null;
                $quotedBody = !empty($it['quoted_body']) ? mb_substr((string) $it['quoted_body'], 0, 240, 'UTF-8') : null;
                $ack        = $fromMe ? 'read' : 'delivered';
                $nullUserId = null;
                $wamidDb    = $wamid !== '' ? $wamid : null;

                $stInsM->bind_param(
                    'iiisssisssssssssss',
                    $cid,
                    $sid,
                    $convId,
                    $wamidDb,
                    $dir,
                    $senderType,
                    $nullUserId,
                    $senderName,
                    $partJid,
                    $partName,
                    $msgType,
                    $body,
                    $mediaName,
                    $quotedId,
                    $quotedBody,
                    $ack,
                    $msgTsStr,
                    $msgTsStr
                );
                $stInsM->execute();
                if ($stInsM->affected_rows === 0) {
                    $skipped++;
                    continue;
                }
                $inserted++;

                $isOutInt = $fromMe ? 1 : 0;
                $preview  = wa_omni_preview_text($msgType, $body, $mediaName);
                $stUpConv->bind_param(
                    'isissssssi',
                    $isOutInt,
                    $msgTsStr,
                    $isOutInt,
                    $msgTsStr,
                    $msgTsStr,
                    $preview,
                    $msgTsStr,
                    $senderType,
                    $msgTsStr,
                    $convId
                );
                $stUpConv->execute();
            }
            $db->commit();
        } catch (Throwable $ex) {
            $db->rollback();
            throw $ex;
        } finally {
            $stDup->close();
            $stCg->close();
            $stCd->close();
            $stInsC->close();
            $stChkDupJid->close();
            $stUpMeta->close();
            $stInsM->close();
            $stUpConv->close();
        }

        $db->query("UPDATE wa_sessions SET last_seen_at = NOW() WHERE id = {$sid}");
        return ['ok' => true, 'event' => 'history_batch', 'inserted' => $inserted, 'skipped' => $skipped];
    }

    if ($type !== 'message') {
        return ['ok' => false, 'error' => 'event tidak dikenal'];
    }

    $remoteJid    = trim((string) ($event['remote_jid'] ?? ''));
    $remoteJidAlt = trim((string) ($event['remote_jid_alt'] ?? ''));
    if ($remoteJid === '' || $remoteJid === 'status@broadcast' || str_ends_with($remoteJid, '@broadcast')) {
        return ['ok' => true, 'ignored' => 'broadcast'];
    }

    $wamid = trim((string) ($event['wa_message_id'] ?? ''));
    if ($wamid !== '') {
        // Anti-duplikat (termasuk pesan keluar dari website yang dipantulkan kembali oleh event Baileys)
        $dup = $db->prepare('SELECT id, ack_status FROM wa_messages WHERE session_id = ? AND wa_message_id = ? LIMIT 1');
        $dup->bind_param('is', $sid, $wamid);
        $dup->execute();
        $existingMsg = $dup->get_result()->fetch_assoc();
        $dup->close();
        if ($existingMsg) {
            return ['ok' => true, 'dedup' => true, 'message_id' => (int) $existingMsg['id']];
        }
    }

    $isGroup = str_ends_with($remoteJid, '@g.us') ? 1 : 0;
    $fromMe  = !empty($event['from_me']);
    $dir     = $fromMe ? 'out' : 'in';

    $phone = '';
    $lidJid = null;
    $canonicalJid = $remoteJid;

    if ($isGroup === 0) {
        $cands = array_filter([$remoteJid, $remoteJidAlt]);
        foreach ($cands as $cj) {
            if (str_ends_with($cj, '@lid')) {
                $lidJid = $cj;
            }
            if ($phone === '') {
                $p = wa_omni_jid_to_phone($cj);
                if ($p !== '') {
                    $phone = $p;
                }
            }
        }
        if ($phone !== '') {
            $canonicalJid = $phone . '@s.whatsapp.net';
        }
    }

    // Pola B & Mirror HP: bedakan Bot Hermes vs Via HP vs Pelanggan
    if ($fromMe) {
        $senderType = ((string) ($sess['session_type'] ?? '') === 'bot_hermes') ? 'bot_hermes' : 'phone_device';
        $senderName = $senderType === 'bot_hermes' ? 'Bot Hermes' : 'Via HP';
    } else {
        $senderType = 'customer';
        $senderName = mb_substr(trim((string) ($event['push_name'] ?? '')), 0, 120, 'UTF-8');
        if ($senderName === '') {
            $senderName = $phone !== '' ? $phone : $remoteJid;
        }
    }

    $partJid  = $isGroup ? trim((string) ($event['participant_jid'] ?? '')) : null;
    $partName = $isGroup ? mb_substr(trim((string) ($event['participant_name'] ?? $event['push_name'] ?? '')), 0, 120, 'UTF-8') : null;
    if ($isGroup && ($partName === '' || $partName === null) && $partJid) {
        $partName = wa_omni_jid_to_phone($partJid) ?: $partJid;
    }

    $contactName = $isGroup
        ? mb_substr(trim((string) ($event['group_subject'] ?? '')), 0, 160, 'UTF-8')
        : (!$fromMe ? mb_substr(trim((string) ($event['push_name'] ?? '')), 0, 160, 'UTF-8') : '');
    if ($contactName === '') {
        $contactName = $isGroup ? ('Grup ' . explode('@', $remoteJid)[0]) : ($phone !== '' ? $phone : $remoteJid);
    }

    // Cari atau buat conversation (gabungkan @lid + @s.whatsapp.net bila sama)
    if ($isGroup) {
        $stC = $db->prepare('SELECT * FROM wa_conversations WHERE session_id = ? AND remote_jid = ? LIMIT 1');
        $stC->bind_param('is', $sid, $canonicalJid);
    } else {
        $lidSearch = $lidJid ?? '';
        $stC = $db->prepare("SELECT * FROM wa_conversations
            WHERE session_id = ?
              AND (remote_jid = ?
                   OR (? <> '' AND lid_jid = ?)
                   OR (? <> '' AND phone = ?))
            ORDER BY id ASC LIMIT 1");
        $stC->bind_param('isssss', $sid, $canonicalJid, $lidSearch, $lidSearch, $phone, $phone);
    }
    $stC->execute();
    $conv = $stC->get_result()->fetch_assoc();
    $stC->close();

    $msgTsUnix = !empty($event['timestamp']) ? (int) $event['timestamp'] : time();
    if ($msgTsUnix < 1500000000) {
        $msgTsUnix = time();
    }
    $msgTsStr = date('Y-m-d H:i:s', $msgTsUnix);

    $paxId = $conv ? ($conv['passenger_id'] ? (int) $conv['passenger_id'] : null) : null;
    if (!$isGroup && $paxId === null && $phone !== '') {
        $paxId = wa_omni_match_passenger($cid, $phone);
    }

    if (!$conv) {
        $insC = $db->prepare('INSERT INTO wa_conversations
            (company_id, session_id, remote_jid, lid_jid, is_group, phone, contact_name, passenger_id, status, unread_count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'open\', 0)');
        $insC->bind_param('iississi', $cid, $sid, $canonicalJid, $lidJid, $isGroup, $phone, $contactName, $paxId);
        $insC->execute();
        $convId = (int) $db->insert_id;
        $insC->close();
        $conv = [
            'id'              => $convId,
            'last_inbound_at' => null,
            'last_outbound_at'=> null,
            'contact_name'    => $contactName,
            'unread_count'    => 0,
            'status'          => 'open',
        ];
    } else {
        $convId = (int) $conv['id'];
        // Perkaya data kontak / @lid / passenger_id bila sebelumnya baru tersimpan @lid
        $newName = (string) ($conv['contact_name'] ?? '');
        if ($isGroup && !empty($event['group_subject'])) {
            $newName = mb_substr(trim((string) $event['group_subject']), 0, 160, 'UTF-8');
        } elseif (!$isGroup && !$fromMe && !empty($event['push_name']) && ($newName === '' || $newName === $phone || str_ends_with($newName, '@lid') || ctype_digit(str_replace('+', '', $newName)))) {
            $newName = mb_substr(trim((string) $event['push_name']), 0, 160, 'UTF-8');
        }
        $updJid = (string) $conv['remote_jid'];
        if (!$isGroup && $phone !== '' && str_ends_with($updJid, '@lid') && $canonicalJid !== $updJid) {
            $chkDup = $db->prepare('SELECT id FROM wa_conversations WHERE session_id = ? AND remote_jid = ? AND id <> ? LIMIT 1');
            $chkDup->bind_param('isi', $sid, $canonicalJid, $convId);
            $chkDup->execute();
            $hasExistingCanonical = $chkDup->get_result()->num_rows > 0;
            $chkDup->close();
            if (!$hasExistingCanonical) {
                $updJid = $canonicalJid;
            }
        }
        $updLid = $lidJid ?: ($conv['lid_jid'] ?: null);
        $updPh  = $phone !== '' ? $phone : (string) $conv['phone'];

        if ($updJid !== $conv['remote_jid'] || $updLid !== $conv['lid_jid'] || $updPh !== $conv['phone'] || $newName !== $conv['contact_name'] || $paxId !== ($conv['passenger_id'] ? (int) $conv['passenger_id'] : null)) {
            $upMeta = $db->prepare('UPDATE wa_conversations
                SET remote_jid = ?, lid_jid = ?, phone = ?, contact_name = ?, passenger_id = ?
                WHERE id = ?');
            $upMeta->bind_param('ssssii', $updJid, $updLid, $updPh, $newName, $paxId, $convId);
            $upMeta->execute();
            $upMeta->close();
        }
    }

    $msgType = trim((string) ($event['msg_type'] ?? 'text'));
    if (!in_array($msgType, ['text', 'image', 'document', 'audio', 'video', 'location', 'sticker', 'note'], true)) {
        $msgType = 'text';
    }
    $body       = isset($event['body']) ? (string) $event['body'] : '';
    $quotedId   = !empty($event['quoted_wa_msg_id']) ? substr((string) $event['quoted_wa_msg_id'], 0, 128) : null;
    $quotedBody = !empty($event['quoted_body']) ? mb_substr((string) $event['quoted_body'], 0, 240, 'UTF-8') : null;
    if ($quotedId !== null && ($quotedBody === null || trim($quotedBody) === '')) {
        $qRefSt = $db->prepare('SELECT msg_type, body, media_name FROM wa_messages WHERE conversation_id = ? AND wa_message_id = ? LIMIT 1');
        $qRefSt->bind_param('is', $convId, $quotedId);
        $qRefSt->execute();
        $qRefRow = $qRefSt->get_result()->fetch_assoc();
        $qRefSt->close();
        if ($qRefRow) {
            $quotedBody = mb_substr(
                wa_omni_preview_text((string) $qRefRow['msg_type'], (string) $qRefRow['body'], $qRefRow['media_name'] ?? null),
                0,
                240,
                'UTF-8'
            );
        }
    }

    // Simpan media (jika gateway melampirkan base64 valid)
    $mediaDriver = null;
    $mediaPath   = null;
    $mediaMime   = null;
    $mediaName   = !empty($event['media_name']) ? mb_substr((string) $event['media_name'], 0, 180, 'UTF-8') : null;
    $mediaSize   = null;
    if (!empty($event['media_base64']) && !empty($event['media_mime'])) {
        $rawBin = base64_decode((string) $event['media_base64'], true);
        if ($rawBin !== false && $rawBin !== '') {
            $stored = wa_omni_store_media($cid, $rawBin, (string) $event['media_mime'], (string) ($mediaName ?? ''));
            if ($stored) {
                $mediaDriver = $stored['driver'];
                $mediaPath   = $stored['path'];
                $mediaMime   = $stored['mime'];
                $mediaSize   = $stored['size'];
            }
        }
    }

    // Hitung first_response_sec bila ini balasan pertama setelah pesan inbound belum terbalas
    $firstRespSec = null;
    $lastIn  = $conv['last_inbound_at'] ?? null;
    $lastOut = $conv['last_outbound_at'] ?? null;
    if ($fromMe && $lastIn !== null && ($lastOut === null || $lastIn > $lastOut)) {
        $diff = strtotime($msgTsStr) - strtotime($lastIn);
        $firstRespSec = max(0, min(86400 * 30, $diff));
    }

    $ack = $fromMe ? 'sent' : 'delivered';
    $nullUserId = null;
    $wamidDb = $wamid !== '' ? $wamid : null;

    $insM = $db->prepare('INSERT INTO wa_messages
        (company_id, session_id, conversation_id, wa_message_id, direction, sender_type, sender_user_id, sender_name,
         participant_jid, participant_name, msg_type, body, media_driver, media_blob_path, media_mime, media_name, media_size,
         quoted_wa_msg_id, quoted_body, ack_status, first_response_sec, wa_timestamp)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insM->bind_param(
        'iiisssisssssssssisssis',
        $cid,
        $sid,
        $convId,
        $wamidDb,
        $dir,
        $senderType,
        $nullUserId,
        $senderName,
        $partJid,
        $partName,
        $msgType,
        $body,
        $mediaDriver,
        $mediaPath,
        $mediaMime,
        $mediaName,
        $mediaSize,
        $quotedId,
        $quotedBody,
        $ack,
        $firstRespSec,
        $msgTsStr
    );
    $insM->execute();
    $msgId = (int) $db->insert_id;
    $insM->close();

    $preview = wa_omni_preview_text($msgType, $body, $mediaName);
    if ($fromMe) {
        $upC = $db->prepare("UPDATE wa_conversations
            SET last_outbound_at = GREATEST(COALESCE(last_outbound_at, '1970-01-01'), ?),
                last_message_preview = IF(last_message_at IS NULL OR ? >= last_message_at, ?, last_message_preview),
                last_sender_type = IF(last_message_at IS NULL OR ? >= last_message_at, ?, last_sender_type),
                last_message_at = GREATEST(COALESCE(last_message_at, '1970-01-01'), ?),
                unread_count = 0, modified_date = NOW()
            WHERE id = ?");
        $upC->bind_param('ssssssi', $msgTsStr, $msgTsStr, $preview, $msgTsStr, $senderType, $msgTsStr, $convId);
    } else {
        $upC = $db->prepare("UPDATE wa_conversations
            SET status = 'open',
                unread_count = unread_count + 1,
                last_inbound_at = GREATEST(COALESCE(last_inbound_at, '1970-01-01'), ?),
                last_message_preview = IF(last_message_at IS NULL OR ? >= last_message_at, ?, last_message_preview),
                last_sender_type = IF(last_message_at IS NULL OR ? >= last_message_at, 'customer', last_sender_type),
                last_message_at = GREATEST(COALESCE(last_message_at, '1970-01-01'), ?),
                modified_date = NOW()
            WHERE id = ?");
        $upC->bind_param('sssssi', $msgTsStr, $msgTsStr, $preview, $msgTsStr, $msgTsStr, $convId);
    }
    $upC->execute();
    $upC->close();

    // Update heartbeat session
    $db->query("UPDATE wa_sessions SET last_seen_at = NOW() WHERE id = {$sid}");

    return ['ok' => true, 'event' => 'message', 'conversation_id' => $convId, 'message_id' => $msgId];
}

/**
 * Kirim pesan atau Catatan Internal dari Inbox Web ke conversation_id.
 * Otomatis auto-assign CS bila belum ada, hitung first_response_sec, simpan Azure Blob, & teruskan ke wa-gateway.
 *
 * @param array{msg_type?:string, quoted_wa_msg_id?:?string, media_binary?:?string, media_mime?:?string, media_name?:?string, sender_type?:string, sender_name?:string} $opts
 * @return array{ok:bool, message_id?:int, error?:string}
 */
function wa_omni_send_message(int $convId, ?int $userId, string $body, array $opts = []): array
{
    wa_omni_ensure_schema();
    $db = db();

    $st = $db->prepare('SELECT wc.*, ws.session_key, ws.session_type, ws.company_id AS s_company_id
        FROM wa_conversations wc
        JOIN wa_sessions ws ON ws.id = wc.session_id
        WHERE wc.id = ? LIMIT 1');
    $st->bind_param('i', $convId);
    $st->execute();
    $conv = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$conv) {
        return ['ok' => false, 'error' => 'Percakapan tidak ditemukan.'];
    }

    $cid        = (int) $conv['company_id'];
    $sid        = (int) $conv['session_id'];
    $sessionKey = (string) $conv['session_key'];
    $isNote     = !empty($opts['is_note']) || (($opts['msg_type'] ?? '') === 'note');
    $bodyClean  = trim($body);
    $senderType = (string) ($opts['sender_type'] ?? 'agent');
    $senderName = trim((string) ($opts['sender_name'] ?? ''));

    if ($senderName === '' && $userId !== null && $userId > 0) {
        $uSt = $db->prepare('SELECT full_name, username FROM users WHERE id = ? LIMIT 1');
        $uSt->bind_param('i', $userId);
        $uSt->execute();
        $uRow = $uSt->get_result()->fetch_assoc();
        $uSt->close();
        $senderName = trim((string) ($uRow['full_name'] ?? $uRow['username'] ?? 'CS'));
    }
    if ($senderName === '') {
        $senderName = $senderType === 'system' ? 'Sistem' : 'Admin';
    }
    $senderName = mb_substr($senderName, 0, 120, 'UTF-8');

    // Simpan media bila ada
    $mediaDriver = null;
    $mediaPath   = null;
    $mediaMime   = null;
    $mediaName   = !empty($opts['media_name']) ? mb_substr((string) $opts['media_name'], 0, 180, 'UTF-8') : null;
    $mediaSize   = null;
    $mediaBinB64 = null;
    $msgType     = $isNote ? 'note' : 'text';

    if (!$isNote && !empty($opts['media_binary']) && !empty($opts['media_mime'])) {
        $bin    = (string) $opts['media_binary'];
        $stored = wa_omni_store_media($cid, $bin, (string) $opts['media_mime'], (string) ($mediaName ?? ''));
        if (!$stored) {
            return ['ok' => false, 'error' => 'Format file tidak didukung atau ukuran melebihi 15 MB.'];
        }
        $mediaDriver = $stored['driver'];
        $mediaPath   = $stored['path'];
        $mediaMime   = $stored['mime'];
        $mediaSize   = $stored['size'];
        $mediaBinB64 = base64_encode((string) ($stored['binary'] ?? $bin));
        if (str_starts_with($mediaMime, 'image/')) {
            $msgType = 'image';
        } elseif (str_starts_with($mediaMime, 'audio/')) {
            $msgType = 'audio';
        } elseif (str_starts_with($mediaMime, 'video/')) {
            $msgType = 'video';
        } else {
            $msgType = 'document';
        }
    }

    if ($bodyClean === '' && $mediaPath === null) {
        return ['ok' => false, 'error' => 'Pesan atau lampiran wajib diisi.'];
    }

    $quotedId          = !empty($opts['quoted_wa_msg_id']) ? substr(trim((string) $opts['quoted_wa_msg_id']), 0, 128) : null;
    $quotedBody        = null;
    $quotedFromMe      = false;
    $quotedParticipant = '';
    if ($quotedId !== null) {
        $qSt = $db->prepare('SELECT direction, participant_jid, body, msg_type, media_name FROM wa_messages WHERE conversation_id = ? AND wa_message_id = ? LIMIT 1');
        $qSt->bind_param('is', $convId, $quotedId);
        $qSt->execute();
        $qRow = $qSt->get_result()->fetch_assoc();
        $qSt->close();
        if ($qRow) {
            $quotedBody        = mb_substr(wa_omni_preview_text((string) $qRow['msg_type'], (string) $qRow['body'], $qRow['media_name'] ?? null), 0, 240, 'UTF-8');
            $quotedFromMe      = (($qRow['direction'] ?? '') === 'out');
            $quotedParticipant = trim((string) ($qRow['participant_jid'] ?? ''));
        }
    }

    // Jika note internal, langsung simpan tanpa dikirim ke wa-gateway
    $nowStr = date('Y-m-d H:i:s');
    $firstRespSec = null;
    if (!$isNote) {
        $lastIn  = $conv['last_inbound_at'] ?? null;
        $lastOut = $conv['last_outbound_at'] ?? null;
        if ($lastIn !== null && ($lastOut === null || $lastIn > $lastOut)) {
            $firstRespSec = max(0, min(86400 * 30, time() - strtotime($lastIn)));
        }
    }

    $ackInit = $isNote ? 'read' : 'pending';
    $dir     = 'out';
    $uidBind = ($userId !== null && $userId > 0) ? $userId : null;
    $nullStr = null;

    $ins = $db->prepare('INSERT INTO wa_messages
        (company_id, session_id, conversation_id, wa_message_id, direction, sender_type, sender_user_id, sender_name,
         msg_type, body, media_driver, media_blob_path, media_mime, media_name, media_size,
         quoted_wa_msg_id, quoted_body, ack_status, first_response_sec, wa_timestamp)
        VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $ins->bind_param(
        'iiississsssssisssis',
        $cid,
        $sid,
        $convId,
        $dir,
        $senderType,
        $uidBind,
        $senderName,
        $msgType,
        $bodyClean,
        $mediaDriver,
        $mediaPath,
        $mediaMime,
        $mediaName,
        $mediaSize,
        $quotedId,
        $quotedBody,
        $ackInit,
        $firstRespSec,
        $nowStr
    );
    $ins->execute();
    $msgId = (int) $db->insert_id;
    $ins->close();

    if ($isNote) {
        $preview = wa_omni_preview_text('note', $bodyClean);
        $up = $db->prepare('UPDATE wa_conversations SET last_message_at = ?, last_message_preview = ?, last_sender_type = \'system\', modified_date = NOW() WHERE id = ?');
        $up->bind_param('ssi', $nowStr, $preview, $convId);
        $up->execute();
        $up->close();
        return ['ok' => true, 'message_id' => $msgId];
    }

    // Kirim lewat wa-gateway (prioritaskan @lid pada chat 1-on-1 agar cocok dengan sesi Signal E2E modern)
    $canonicalTo = (string) $conv['remote_jid'];
    $targetTo    = $canonicalTo;
    $lidJid      = trim((string) ($conv['lid_jid'] ?? ''));
    if (empty($conv['is_group']) && $lidJid !== '' && str_ends_with($lidJid, '@lid')) {
        $targetTo = $lidJid;
    }
    $gwPayload = [
        'session_key' => $sessionKey,
        'to'          => $targetTo,
        'msg_type'    => $msgType,
        'body'        => $bodyClean,
    ];
    if ($targetTo !== $canonicalTo && $canonicalTo !== '') {
        $gwPayload['fallback_to'] = $canonicalTo;
    }
    if ($quotedId !== null) {
        $gwPayload['quoted_wa_msg_id'] = $quotedId;
        $gwPayload['quoted_from_me']   = $quotedFromMe;
        $gwPayload['quoted_body']      = (string) ($quotedBody ?? '');
        if ($quotedParticipant !== '') {
            $gwPayload['quoted_participant'] = $quotedParticipant;
        }
    }
    if ($mediaBinB64 !== null) {
        $gwPayload['media_base64'] = $mediaBinB64;
        $gwPayload['media_mime']   = $mediaMime;
        $gwPayload['media_name']   = $mediaName ?: ('file.' . (wa_omni_allowed_mime((string) $mediaMime) ?? 'bin'));
    }
    $mentions = wa_omni_sanitize_mentions($opts['mentions'] ?? []);
    if ($mentions) {
        $gwPayload['mentions'] = $mentions;
    }

    $gwRes = wa_omni_gateway_request('POST', '/send', $gwPayload, $mediaBinB64 !== null ? 45 : 15);
    if (!$gwRes['ok']) {
        $err = substr((string) ($gwRes['error'] ?: 'Gagal mengirim via gateway'), 0, 500);
        $upErr = $db->prepare("UPDATE wa_messages SET ack_status = 'failed', error_msg = ? WHERE id = ?");
        $upErr->bind_param('si', $err, $msgId);
        $upErr->execute();
        $upErr->close();
        return ['ok' => false, 'message_id' => $msgId, 'error' => $err];
    }

    $returnedWamid = trim((string) ($gwRes['data']['wa_message_id'] ?? ''));
    $wamidSet = $returnedWamid !== '' ? $returnedWamid : null;
    $upOk = $db->prepare("UPDATE wa_messages SET ack_status = 'sent', wa_message_id = ? WHERE id = ?");
    $upOk->bind_param('si', $wamidSet, $msgId);
    $upOk->execute();
    $upOk->close();

    // Update conversation: reset unread, auto-assign jika masih kosong & dikirim oleh agent manusia
    $preview = wa_omni_preview_text($msgType, $bodyClean, $mediaName);
    $assignId = $conv['assigned_user_id'] ? (int) $conv['assigned_user_id'] : (($senderType === 'agent' && $uidBind) ? $uidBind : null);
    $upC = $db->prepare('UPDATE wa_conversations
        SET unread_count = 0,
            assigned_user_id = ?,
            last_outbound_at = ?,
            last_message_at  = ?,
            last_message_preview = ?,
            last_sender_type = ?,
            modified_date = NOW()
        WHERE id = ?');
    $upC->bind_param('issssi', $assignId, $nowStr, $nowStr, $preview, $senderType, $convId);
    $upC->execute();
    $upC->close();

    try {
        require_once __DIR__ . '/wa_followup_service.php';
        wa_followup_on_cs_outbound($cid, $convId, (int) ($userId ?? 0), (int) ($opts['followup_id'] ?? 0));
    } catch (Throwable $e) {
        error_log('[wa_followup] send_message hook: ' . $e->getMessage());
    }

    return ['ok' => true, 'message_id' => $msgId, 'wa_message_id' => $wamidSet];
}

/**
 * Validasi & normalisasi daftar JID mention (`@s.whatsapp.net` / `@lid`) dari array atau JSON string.
 *
 * @param mixed $raw
 * @return string[]
 */
function wa_omni_sanitize_mentions($raw): array
{
    if (is_string($raw)) {
        $trim = trim($raw);
        if ($trim === '') {
            return [];
        }
        $decoded = json_decode($trim, true);
        $arr = is_array($decoded) ? $decoded : [$trim];
    } elseif (is_array($raw)) {
        $arr = $raw;
    } else {
        return [];
    }

    $seen = [];
    $out  = [];
    foreach ($arr as $item) {
        $jid = trim((string) $item);
        $jid = preg_replace('/:\d+@/', '@', $jid) ?? $jid;
        if ($jid === '' || isset($seen[$jid])) {
            continue;
        }
        if (!preg_match('/^[^@\s]{3,80}@(s\.whatsapp\.net|lid)$/', $jid)) {
            continue;
        }
        $seen[$jid] = true;
        $out[]      = $jid;
        if (count($out) >= 100) {
            break;
        }
    }
    return $out;
}

/**
 * Ambil daftar anggota grup WA (live dari wa-gateway + fallback riwayat pengirim di DB + pengayaan nama karyawan/kontak).
 *
 * @return array{ok:bool, is_group:bool, source?:string, participants:array<int, array<string, mixed>>}
 */
function wa_omni_group_participants(int $convId, bool $forceRefresh = false): array
{
    wa_omni_ensure_schema();
    if ($convId <= 0) {
        return ['ok' => true, 'is_group' => false, 'participants' => []];
    }

    $db = db();
    $stC = $db->prepare('SELECT wc.id, wc.company_id, wc.session_id, wc.remote_jid, wc.is_group, ws.session_key, ws.status AS session_status
        FROM wa_conversations wc
        JOIN wa_sessions ws ON ws.id = wc.session_id
        WHERE wc.id = ? LIMIT 1');
    $stC->bind_param('i', $convId);
    $stC->execute();
    $conv = $stC->get_result()->fetch_assoc();
    $stC->close();

    if (!$conv || (int) $conv['is_group'] !== 1) {
        return ['ok' => true, 'is_group' => false, 'participants' => []];
    }

    $cid        = (int) $conv['company_id'];
    $sid        = (int) $conv['session_id'];
    $groupJid   = (string) $conv['remote_jid'];
    $sessionKey = (string) $conv['session_key'];
    $byJid      = [];
    $source     = 'history';

    $isGenericName = static function (string $name, string $phone, string $token): bool {
        $n = trim($name);
        if ($n === '' || $n === $phone || $n === $token || str_contains($n, '@')) {
            return true;
        }
        return (bool) preg_match('/^\+?\d{7,18}$/', preg_replace('/[\s\-().]+/', '', $n));
    };

    $upsertMember = static function (array $row) use (&$byJid, $isGenericName): void {
        $jid = trim((string) ($row['jid'] ?? ''));
        $jid = preg_replace('/:\d+@/', '@', $jid) ?? $jid;
        if ($jid === '' || str_ends_with($jid, '@g.us') || !str_contains($jid, '@')) {
            return;
        }
        $token = explode('@', $jid)[0] ?? '';
        $phone = trim((string) ($row['phone'] ?? ''));
        if ($phone === '' && str_ends_with($jid, '@s.whatsapp.net')) {
            $phone = wa_omni_jid_to_phone($jid);
        } elseif ($phone !== '') {
            $phone = normalize_phone_62($phone) ?? preg_replace('/\D+/', '', $phone);
        }
        $name = trim((string) ($row['name'] ?? ''));
        $role = trim((string) ($row['role'] ?? ''));
        $admin = trim((string) ($row['admin'] ?? ''));
        $isSelf = !empty($row['is_self']);

        // Gabungkan entri bila sudah ada dengan nomor telepon sama
        $targetKey = $jid;
        if (!isset($byJid[$targetKey]) && $phone !== '') {
            foreach ($byJid as $existingKey => $ex) {
                if (($ex['phone'] ?? '') === $phone) {
                    $targetKey = $existingKey;
                    break;
                }
            }
        }

        if (!isset($byJid[$targetKey])) {
            $byJid[$targetKey] = [
                'jid'     => $jid,
                'token'   => $token,
                'phone'   => $phone,
                'name'    => $name,
                'role'    => $role,
                'admin'   => $admin,
                'is_self' => $isSelf,
            ];
            return;
        }

        // Pertahankan JID live dari groupMetadata jika entri lama berasal dari history
        if (!empty($row['from_gateway'])) {
            $byJid[$targetKey]['jid']   = $jid;
            $byJid[$targetKey]['token'] = $token;
        }
        if ($byJid[$targetKey]['phone'] === '' && $phone !== '') {
            $byJid[$targetKey]['phone'] = $phone;
        }
        if ($name !== '' && ($byJid[$targetKey]['name'] === '' || $isGenericName($byJid[$targetKey]['name'], $phone, $token)) && !$isGenericName($name, $phone, $token)) {
            $byJid[$targetKey]['name'] = $name;
        } elseif ($byJid[$targetKey]['name'] === '' && $name !== '') {
            $byJid[$targetKey]['name'] = $name;
        }
        if ($byJid[$targetKey]['role'] === '' && $role !== '') {
            $byJid[$targetKey]['role'] = $role;
        }
        if ($byJid[$targetKey]['admin'] === '' && $admin !== '') {
            $byJid[$targetKey]['admin'] = $admin;
        }
        if ($isSelf) {
            $byJid[$targetKey]['is_self'] = true;
        }
    };

    // 1. Ambil metadata anggota aktif dari wa-gateway bila terhubung
    if ($sessionKey !== '' && ($conv['session_status'] ?? '') === 'connected' && str_ends_with($groupJid, '@g.us')) {
        $gwRes = wa_omni_gateway_request('POST', '/groups/participants', [
            'session_key'   => $sessionKey,
            'group_jid'     => $groupJid,
            'force_refresh' => $forceRefresh,
        ], 6);
        if (!empty($gwRes['ok']) && is_array($gwRes['data']['participants'] ?? null)) {
            $source = 'gateway';
            foreach ($gwRes['data']['participants'] as $gp) {
                if (!is_array($gp)) {
                    continue;
                }
                $gp['from_gateway'] = true;
                $upsertMember($gp);
            }
        }
    }

    // 2. Gabungkan dari riwayat pengirim di tabel wa_messages untuk grup ini
    $stHist = $db->prepare("SELECT participant_jid, MAX(NULLIF(TRIM(participant_name), '')) AS participant_name
        FROM wa_messages
        WHERE conversation_id = ? AND participant_jid IS NOT NULL AND participant_jid <> ''
        GROUP BY participant_jid
        ORDER BY MAX(id) DESC
        LIMIT 120");
    $stHist->bind_param('i', $convId);
    $stHist->execute();
    $histRows = $stHist->get_result()->fetch_all(MYSQLI_ASSOC);
    $stHist->close();
    foreach ($histRows as $hr) {
        $upsertMember([
            'jid'  => (string) $hr['participant_jid'],
            'name' => (string) ($hr['participant_name'] ?? ''),
        ]);
    }

    // 3. Kumpulkan peta nama berdasarkan nomor telepon dari CRM (wa_conversations 1-on-1, employees, passengers)
    $phoneNames = [];
    $phoneRoles = [];
    $jidNames   = [];

    $stConv = $db->prepare('SELECT remote_jid, lid_jid, phone, contact_name FROM wa_conversations WHERE session_id = ? AND is_group = 0 AND contact_name <> \'\'');
    $stConv->bind_param('i', $sid);
    $stConv->execute();
    $cRows = $stConv->get_result()->fetch_all(MYSQLI_ASSOC);
    $stConv->close();
    foreach ($cRows as $cr) {
        $cn = trim((string) $cr['contact_name']);
        $ph = normalize_phone_62((string) $cr['phone']) ?? preg_replace('/\D+/', '', (string) $cr['phone']);
        if ($cn !== '' && !$isGenericName($cn, $ph, (string) $cr['remote_jid'])) {
            if ($ph !== '') {
                $phoneNames[$ph] = $cn;
            }
            if (!empty($cr['remote_jid'])) {
                $jidNames[(string) $cr['remote_jid']] = $cn;
            }
            if (!empty($cr['lid_jid'])) {
                $jidNames[(string) $cr['lid_jid']] = $cn;
            }
        }
    }

    if ($cid > 0) {
        $stEmp = $db->prepare("SELECT name, phone_number, COALESCE(NULLIF(TRIM(job_position), ''), NULLIF(TRIM(job_title), ''), 'Karyawan') AS role_label
            FROM employees
            WHERE company_id = ? AND phone_number IS NOT NULL AND phone_number <> '' AND status = 'active'");
        $stEmp->bind_param('i', $cid);
        $stEmp->execute();
        foreach ($stEmp->get_result()->fetch_all(MYSQLI_ASSOC) as $er) {
            $ph = normalize_phone_62((string) $er['phone_number']) ?? '';
            if ($ph !== '') {
                $phoneNames[$ph] = trim((string) $er['name']);
                $phoneRoles[$ph] = trim((string) $er['role_label']);
            }
        }
        $stEmp->close();

        $stPax = $db->prepare("SELECT name, phone_number FROM passengers WHERE company_id = ? AND phone_number IS NOT NULL AND phone_number <> ''");
        $stPax->bind_param('i', $cid);
        $stPax->execute();
        foreach ($stPax->get_result()->fetch_all(MYSQLI_ASSOC) as $pr) {
            $ph = normalize_phone_62((string) $pr['phone_number']) ?? '';
            $pn = trim((string) $pr['name']);
            if ($ph !== '' && $pn !== '' && !isset($phoneNames[$ph])) {
                $phoneNames[$ph] = $pn;
                $phoneRoles[$ph] = 'Penumpang';
            }
        }
        $stPax->close();
    }

    $participants = [];
    foreach ($byJid as $item) {
        $jid   = $item['jid'];
        $token = $item['token'];
        $phone = $item['phone'];
        $name  = $item['name'];
        $role  = $item['role'];

        if (($name === '' || $isGenericName($name, $phone, $token)) && isset($jidNames[$jid])) {
            $name = $jidNames[$jid];
        }
        if (($name === '' || $isGenericName($name, $phone, $token)) && $phone !== '' && isset($phoneNames[$phone])) {
            $name = $phoneNames[$phone];
        }
        if ($role === '' && $phone !== '' && isset($phoneRoles[$phone])) {
            $role = $phoneRoles[$phone];
        }
        if ($role === '' && $item['admin'] !== '') {
            $role = $item['admin'] === 'superadmin' ? 'Owner Grup' : 'Admin Grup';
        }

        $display = ($name !== '' && !$isGenericName($name, $phone, $token))
            ? $name
            : ($phone !== '' ? $phone : $token);

        $participants[] = [
            'jid'     => $jid,
            'token'   => $token,
            'phone'   => $phone,
            'name'    => $display,
            'role'    => $role,
            'admin'   => $item['admin'],
            'is_self' => $item['is_self'],
        ];
    }

    usort($participants, static function (array $a, array $b): int {
        if ($a['is_self'] !== $b['is_self']) {
            return $a['is_self'] ? 1 : -1;
        }
        $aAdm = $a['admin'] !== '' ? 0 : 1;
        $bAdm = $b['admin'] !== '' ? 0 : 1;
        if ($aAdm !== $bAdm) {
            return $aAdm - $bAdm;
        }
        return strcasecmp($a['name'], $b['name']);
    });

    return [
        'ok'           => true,
        'is_group'     => true,
        'source'       => $source,
        'participants' => array_slice($participants, 0, 150),
    ];
}

/**
 * Decode kolom JSON reaksi menjadi array terstruktur yang bersih.
 *
 * @return array<int, array{emoji:string, sender:string, from_me:bool, name:string}>
 */
function wa_omni_decode_reactions(?string $json): array
{
    $raw = trim((string) $json);
    if ($raw === '') {
        return [];
    }
    $arr = json_decode($raw, true);
    if (!is_array($arr)) {
        return [];
    }
    $out = [];
    foreach ($arr as $it) {
        if (!is_array($it)) {
            continue;
        }
        $emoji = trim((string) ($it['emoji'] ?? ''));
        $sender = trim((string) ($it['sender'] ?? ''));
        if ($emoji === '' || $sender === '') {
            continue;
        }
        $out[] = [
            'emoji'   => mb_substr($emoji, 0, 16, 'UTF-8'),
            'sender'  => mb_substr($sender, 0, 120, 'UTF-8'),
            'from_me' => !empty($it['from_me']),
            'name'    => mb_substr(trim((string) ($it['name'] ?? '')), 0, 60, 'UTF-8'),
        ];
    }
    return $out;
}

/**
 * Terapkan / hapus reaksi emoji pengirim tertentu pada pesan di `wa_messages.reactions_json`.
 *
 * @return array<int, array{emoji:string, sender:string, from_me:bool, name:string}>
 */
function wa_omni_apply_reaction_to_msg(int $msgId, string $senderKey, string $emoji, bool $fromMe, string $senderName = ''): array
{
    $db = db();
    $filtered = [];
    $cleanEmoji = trim($emoji);
    $db->begin_transaction();
    try {
        $st = $db->prepare('SELECT reactions_json FROM wa_messages WHERE id = ? LIMIT 1 FOR UPDATE');
        $st->bind_param('i', $msgId);
        $st->execute();
        $curJson = $st->get_result()->fetch_column();
        $st->close();

        $list = wa_omni_decode_reactions(is_string($curJson) ? $curJson : null);
        foreach ($list as $it) {
            if (($it['sender'] ?? '') !== $senderKey) {
                $filtered[] = $it;
            }
        }
        if ($cleanEmoji !== '') {
            $filtered[] = [
                'emoji'   => mb_substr($cleanEmoji, 0, 16, 'UTF-8'),
                'sender'  => mb_substr($senderKey, 0, 120, 'UTF-8'),
                'from_me' => $fromMe,
                'name'    => mb_substr(trim($senderName), 0, 60, 'UTF-8'),
            ];
        }
        if (count($filtered) > 40) {
            $filtered = array_slice($filtered, -40);
        }

        // Simpan '[]' saat kosong agar poll delta (`reactions_json IS NOT NULL`) menyiarkan penghapusan reaksi.
        $nextJson = (string) json_encode($filtered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $up = $db->prepare('UPDATE wa_messages SET reactions_json = ? WHERE id = ?');
        $up->bind_param('si', $nextJson, $msgId);
        $up->execute();
        $up->close();

        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }

    return $filtered;
}

/**
 * Kirim reaksi emoji ke WhatsApp lewat gateway & simpan di Inbox.
 *
 * @return array{ok:bool, message_id?:int, reactions?:array, error?:string}
 */
function wa_omni_react_message(int $convId, int $msgId, int $userId, string $emoji): array
{
    wa_omni_ensure_schema();
    $db = db();
    $stC = $db->prepare('SELECT wc.*, ws.session_key, ws.status AS session_status
        FROM wa_conversations wc
        JOIN wa_sessions ws ON ws.id = wc.session_id
        WHERE wc.id = ? LIMIT 1');
    $stC->bind_param('i', $convId);
    $stC->execute();
    $conv = $stC->get_result()->fetch_assoc();
    $stC->close();
    if (!$conv) {
        return ['ok' => false, 'error' => 'Percakapan tidak ditemukan.'];
    }

    $stM = $db->prepare('SELECT * FROM wa_messages WHERE id = ? AND conversation_id = ? LIMIT 1');
    $stM->bind_param('ii', $msgId, $convId);
    $stM->execute();
    $msg = $stM->get_result()->fetch_assoc();
    $stM->close();
    if (!$msg) {
        return ['ok' => false, 'error' => 'Pesan tidak ditemukan.'];
    }
    if (($msg['msg_type'] ?? '') === 'deleted' || ($msg['msg_type'] ?? '') === 'note') {
        return ['ok' => false, 'error' => 'Pesan ini tidak mendukung reaksi WhatsApp.'];
    }
    $wamid = trim((string) ($msg['wa_message_id'] ?? ''));
    if ($wamid === '') {
        return ['ok' => false, 'error' => 'ID pesan WhatsApp belum tercatat untuk pesan ini.'];
    }
    if (($conv['session_status'] ?? '') !== 'connected') {
        return ['ok' => false, 'error' => 'Perangkat WA belum terhubung untuk mengirim reaksi.'];
    }

    $canonicalTo = (string) $conv['remote_jid'];
    $targetTo    = $canonicalTo;
    $lidJid      = trim((string) ($conv['lid_jid'] ?? ''));
    if (empty($conv['is_group']) && $lidJid !== '' && str_ends_with($lidJid, '@lid')) {
        $targetTo = $lidJid;
    }

    $cleanEmoji = mb_substr(trim($emoji), 0, 16, 'UTF-8');
    $gwPayload = [
        'session_key'   => (string) $conv['session_key'],
        'to'            => $targetTo,
        'wa_message_id' => $wamid,
        'from_me'       => (($msg['direction'] ?? '') === 'out'),
        'participant'   => trim((string) ($msg['participant_jid'] ?? '')),
        'emoji'         => $cleanEmoji,
    ];
    if ($targetTo !== $canonicalTo && $canonicalTo !== '') {
        $gwPayload['fallback_to'] = $canonicalTo;
    }

    $gwRes = wa_omni_gateway_request('POST', '/react', $gwPayload, 10);
    if (empty($gwRes['ok'])) {
        return ['ok' => false, 'error' => (string) ($gwRes['error'] ?? 'Gagal mengirim reaksi ke WhatsApp.')];
    }

    $list = wa_omni_apply_reaction_to_msg($msgId, 'self', $cleanEmoji, true, 'Anda');
    return ['ok' => true, 'message_id' => $msgId, 'reactions' => $list];
}

/**
 * Baca binary media yang tersimpan (lokal `storage/wa_media/` atau Azure Blob) untuk keperluan Forward.
 *
 * @return array{binary:string, mime:string, name:string}|null
 */
function wa_omni_load_stored_media(array $msg): ?array
{
    $relPath = trim((string) ($msg['media_blob_path'] ?? ''));
    if ($relPath === '') {
        return null;
    }
    $driver = (string) ($msg['media_driver'] ?? 'azure');
    $mime   = trim((string) ($msg['media_mime'] ?? 'application/octet-stream'));
    $name   = trim((string) ($msg['media_name'] ?? 'lampiran'));

    if ($driver === 'azure') {
        $sasUrl = azure_blob_url($relPath, 15);
        if ($sasUrl !== '' && function_exists('curl_init')) {
            $ch = curl_init($sasUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
            ]);
            $bin  = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($bin) && $code >= 200 && $code < 300 && strlen($bin) > 0 && strlen($bin) <= 15 * 1024 * 1024) {
                return ['binary' => $bin, 'mime' => $mime, 'name' => $name];
            }
        }
    }

    $baseDir  = realpath(dirname(__DIR__) . '/storage/wa_media');
    $relClean = ltrim(str_replace(['\\', '..'], ['/', ''], $relPath), '/');
    $fullPath = $baseDir ? realpath($baseDir . '/' . $relClean) : false;
    if ($baseDir && $fullPath && str_starts_with($fullPath, $baseDir) && is_file($fullPath)) {
        $bin = @file_get_contents($fullPath);
        if (is_string($bin) && strlen($bin) > 0 && strlen($bin) <= 15 * 1024 * 1024) {
            return ['binary' => $bin, 'mime' => $mime, 'name' => $name];
        }
    }
    return null;
}

/**
 * Teruskan pesan (teks, lokasi, atau media tersimpan) ke percakapan / grup tujuan di Inbox Omnichannel.
 *
 * @return array{ok:bool, message_id?:int, wa_message_id?:?string, target_conv_id?:int, error?:string}
 */
function wa_omni_forward_message(int $srcConvId, int $msgId, int $targetConvId, int $userId, string $notePrefix = ''): array
{
    wa_omni_ensure_schema();
    if ($msgId <= 0 || $targetConvId <= 0) {
        return ['ok' => false, 'error' => 'Parameter forward tidak valid.'];
    }
    $db = db();
    $stM = $db->prepare('SELECT * FROM wa_messages WHERE id = ? AND conversation_id = ? LIMIT 1');
    $stM->bind_param('ii', $msgId, $srcConvId);
    $stM->execute();
    $src = $stM->get_result()->fetch_assoc();
    $stM->close();

    if (!$src) {
        return ['ok' => false, 'error' => 'Pesan sumber tidak ditemukan.'];
    }
    if (($src['msg_type'] ?? '') === 'deleted') {
        return ['ok' => false, 'error' => 'Pesan yang sudah dihapus tidak dapat diteruskan.'];
    }

    $prefixClean = trim($notePrefix);
    $srcBody     = trim((string) ($src['body'] ?? ''));
    $opts        = [];
    $media       = wa_omni_load_stored_media($src);
    if ($media !== null) {
        $opts['media_binary'] = $media['binary'];
        $opts['media_mime']   = $media['mime'];
        $opts['media_name']   = $media['name'];
    } elseif (!empty($src['media_blob_path']) && $srcBody === '') {
        return ['ok' => false, 'error' => 'Lampiran media gagal dibaca untuk diteruskan.'];
    }

    $parts = [];
    if ($prefixClean !== '') {
        $parts[] = $prefixClean;
    }
    if ($srcBody !== '') {
        $parts[] = $srcBody;
    }
    $fwdBody = implode("\n", $parts);
    if ($fwdBody === '' && empty($opts['media_binary'])) {
        return ['ok' => false, 'error' => 'Isi pesan kosong untuk diteruskan.'];
    }

    $res = wa_omni_send_message($targetConvId, $userId, $fwdBody, $opts);
    $res['target_conv_id'] = $targetConvId;
    return $res;
}

/**
 * Mulai / buka percakapan WA 1-on-1 berdasarkan nomor HP & perangkat WA terpilih, opsional langsung kirim pesan pertama.
 *
 * @return array{ok:bool, conv_id?:int, sent?:array, error?:string}
 */
function wa_omni_start_chat(int $sessionId, string $phone, int $userId, string $contactName = '', string $initialBody = ''): array
{
    wa_omni_ensure_schema();
    $phone62 = normalize_phone_62($phone) ?? preg_replace('/\D+/', '', $phone);
    if ($phone62 === '' || strlen($phone62) < 9 || strlen($phone62) > 16) {
        return ['ok' => false, 'error' => 'Nomor WhatsApp tujuan tidak valid (contoh: 0812xxxx / 62812xxxx).'];
    }

    $db = db();
    $stS = $db->prepare('SELECT id, company_id FROM wa_sessions WHERE id = ? AND is_active = 1 LIMIT 1');
    $stS->bind_param('i', $sessionId);
    $stS->execute();
    $sess = $stS->get_result()->fetch_assoc();
    $stS->close();
    if (!$sess) {
        return ['ok' => false, 'error' => 'Perangkat WhatsApp tidak ditemukan atau nonaktif.'];
    }

    $cid       = (int) $sess['company_id'];
    $remoteJid = $phone62 . '@s.whatsapp.net';

    $stC = $db->prepare('SELECT id, contact_name FROM wa_conversations WHERE session_id = ? AND (remote_jid = ? OR phone = ?) LIMIT 1');
    $stC->bind_param('iss', $sessionId, $remoteJid, $phone62);
    $stC->execute();
    $existingConv = $stC->get_result()->fetch_assoc();
    $convId = (int) ($existingConv['id'] ?? 0);
    $stC->close();

    if ($convId > 0) {
        $cnameInput = mb_substr(trim($contactName), 0, 160, 'UTF-8');
        $curName    = trim((string) ($existingConv['contact_name'] ?? ''));
        if ($cnameInput !== '' && ($curName === '' || $curName === $phone62 || preg_match('/^\+?\d{8,}$/', $curName))) {
            $upN = $db->prepare('UPDATE wa_conversations SET contact_name = ?, modified_date = NOW() WHERE id = ?');
            $upN->bind_param('si', $cnameInput, $convId);
            $upN->execute();
            $upN->close();
        }
    } else {
        $paxId = wa_omni_match_passenger($cid, $phone62);
        $cname = mb_substr(trim($contactName), 0, 160, 'UTF-8');
        if ($cname === '' && $paxId) {
            $pSt = $db->prepare('SELECT name FROM passengers WHERE id = ? LIMIT 1');
            $pSt->bind_param('i', $paxId);
            $pSt->execute();
            $cname = mb_substr(trim((string) ($pSt->get_result()->fetch_column() ?: '')), 0, 160, 'UTF-8');
            $pSt->close();
        }
        if ($cname === '') {
            $cname = $phone62;
        }
        $insC = $db->prepare("INSERT INTO wa_conversations
            (company_id, session_id, remote_jid, is_group, phone, contact_name, passenger_id, status, unread_count)
            VALUES (?, ?, ?, 0, ?, ?, ?, 'open', 0)");
        $insC->bind_param('iisssi', $cid, $sessionId, $remoteJid, $phone62, $cname, $paxId);
        $insC->execute();
        $convId = (int) $db->insert_id;
        $insC->close();
    }

    $out = ['ok' => true, 'conv_id' => $convId];
    $cleanBody = trim($initialBody);
    if ($cleanBody !== '') {
        $sendRes = wa_omni_send_message($convId, $userId, $cleanBody);
        $out['sent'] = $sendRes;
        if (empty($sendRes['ok'])) {
            $out['warning'] = (string) ($sendRes['error'] ?? 'Chat dibuat, namun pesan pertama gagal dikirim.');
        }
    }
    return $out;
}

/**
 * Hapus pesan dari Inbox (`local`) atau tarik / hapus untuk semua di WhatsApp (`for_everyone`).
 *
 * @return array{ok:bool, scope?:string, message_id?:int, error?:string}
 */
function wa_omni_delete_message(int $convId, int $msgId, int $userId, string $scope = 'local'): array
{
    wa_omni_ensure_schema();
    if (!in_array($scope, ['local', 'for_everyone'], true)) {
        return ['ok' => false, 'error' => 'Mode hapus pesan tidak valid.'];
    }
    $db = db();

    $stC = $db->prepare('SELECT wc.*, ws.session_key, ws.status AS session_status
        FROM wa_conversations wc
        JOIN wa_sessions ws ON ws.id = wc.session_id
        WHERE wc.id = ? LIMIT 1');
    $stC->bind_param('i', $convId);
    $stC->execute();
    $conv = $stC->get_result()->fetch_assoc();
    $stC->close();
    if (!$conv) {
        return ['ok' => false, 'error' => 'Percakapan tidak ditemukan.'];
    }

    $stM = $db->prepare('SELECT * FROM wa_messages WHERE id = ? AND conversation_id = ? LIMIT 1');
    $stM->bind_param('ii', $msgId, $convId);
    $stM->execute();
    $msg = $stM->get_result()->fetch_assoc();
    $stM->close();
    if (!$msg) {
        return ['ok' => false, 'error' => 'Pesan tidak ditemukan pada percakapan ini.'];
    }

    if ($scope === 'for_everyone') {
        if ((string) ($msg['direction'] ?? '') !== 'out' || (string) ($msg['msg_type'] ?? '') === 'note' || (string) ($msg['msg_type'] ?? '') === 'deleted') {
            return ['ok' => false, 'error' => 'Hanya pesan keluar WhatsApp aktif yang bisa dihapus untuk semua peserta.'];
        }
        $wamid = trim((string) ($msg['wa_message_id'] ?? ''));
        if ($wamid === '') {
            return ['ok' => false, 'error' => 'Pesan ini belum memiliki ID WhatsApp untuk ditarik.'];
        }

        $canonicalTo = (string) $conv['remote_jid'];
        $targetTo    = $canonicalTo;
        $lidJid      = trim((string) ($conv['lid_jid'] ?? ''));
        if (empty($conv['is_group']) && $lidJid !== '' && str_ends_with($lidJid, '@lid')) {
            $targetTo = $lidJid;
        }
        $gwPayload = [
            'session_key'   => (string) $conv['session_key'],
            'to'            => $targetTo,
            'wa_message_id' => $wamid,
            'from_me'       => true,
        ];
        if ($targetTo !== $canonicalTo && $canonicalTo !== '') {
            $gwPayload['fallback_to'] = $canonicalTo;
        }
        if (!empty($conv['is_group']) && !empty($msg['participant_jid'])) {
            $gwPayload['participant'] = (string) $msg['participant_jid'];
        }

        $gwRes = wa_omni_gateway_request('POST', '/delete', $gwPayload, 15);
        if (empty($gwRes['ok'])) {
            return ['ok' => false, 'error' => (string) ($gwRes['error'] ?: 'Gagal menghapus pesan di WhatsApp.')];
        }

        $upR = $db->prepare("UPDATE wa_messages
            SET msg_type = 'deleted', body = '', media_driver = NULL, media_blob_path = NULL,
                media_mime = NULL, media_name = NULL, media_size = NULL,
                quoted_wa_msg_id = NULL, quoted_body = NULL, error_msg = NULL, reactions_json = NULL
            WHERE id = ? AND conversation_id = ?");
        $upR->bind_param('ii', $msgId, $convId);
        $upR->execute();
        $upR->close();

        wa_omni_recompute_conv_summary($convId);
        audit('wa.message.revoke', "Hapus untuk semua pesan #{$msgId} ({$wamid}) di conv #{$convId}");
        return ['ok' => true, 'scope' => 'for_everyone', 'message_id' => $msgId];
    }

    $del = $db->prepare('DELETE FROM wa_messages WHERE id = ? AND conversation_id = ?');
    $del->bind_param('ii', $msgId, $convId);
    $del->execute();
    $del->close();

    wa_omni_recompute_conv_summary($convId);
    audit('wa.message.delete_local', "Hapus pesan #{$msgId} dari inbox conv #{$convId}");
    return ['ok' => true, 'scope' => 'local', 'message_id' => $msgId];
}

/**
 * Kirim pesan berdasarkan nomor HP (dipakai `includes/wa.php` untuk notifikasi booking/tiket).
 * Otomatis mencatat percakapan ke Inbox Omnichannel.
 */
function wa_omni_send_by_phone(int $companyId, string $phone, string $body, ?string $sessionKey = null, array $opts = []): array
{
    wa_omni_ensure_schema();
    $phone62 = wa_phone_normalize($phone);
    if ($phone62 === '') {
        return ['ok' => false, 'error' => 'Nomor tujuan tidak valid'];
    }
    $db = db();

    if ($sessionKey !== null && $sessionKey !== '') {
        $st = $db->prepare('SELECT * FROM wa_sessions WHERE company_id = ? AND session_key = ? AND is_active = 1 LIMIT 1');
        $st->bind_param('is', $companyId, $sessionKey);
    } else {
        // Prioritaskan session connected tipe cs_hq / cs_branch
        $st = $db->prepare("SELECT * FROM wa_sessions
            WHERE company_id = ? AND is_active = 1 AND session_type <> 'bot_hermes'
            ORDER BY (status = 'connected') DESC, FIELD(session_type, 'cs_hq', 'cs_branch'), id ASC LIMIT 1");
        $st->bind_param('i', $companyId);
    }
    $st->execute();
    $sess = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$sess) {
        return ['ok' => false, 'error' => 'Belum ada session WA aktif untuk perusahaan #' . $companyId];
    }

    $sid       = (int) $sess['id'];
    $remoteJid = $phone62 . '@s.whatsapp.net';
    $stC = $db->prepare('SELECT id FROM wa_conversations WHERE session_id = ? AND (remote_jid = ? OR phone = ?) LIMIT 1');
    $stC->bind_param('iss', $sid, $remoteJid, $phone62);
    $stC->execute();
    $convId = (int) ($stC->get_result()->fetch_column() ?: 0);
    $stC->close();

    if ($convId <= 0) {
        $paxId = wa_omni_match_passenger($companyId, $phone62);
        $cname = $phone62;
        if ($paxId) {
            $pSt = $db->prepare('SELECT name FROM passengers WHERE id = ? LIMIT 1');
            $pSt->bind_param('i', $paxId);
            $pSt->execute();
            $pName = trim((string) ($pSt->get_result()->fetch_column() ?: ''));
            $pSt->close();
            if ($pName !== '') {
                $cname = $pName;
            }
        }
        $insC = $db->prepare('INSERT INTO wa_conversations
            (company_id, session_id, remote_jid, is_group, phone, contact_name, passenger_id, status, unread_count)
            VALUES (?, ?, ?, 0, ?, ?, ?, \'open\', 0)');
        $insC->bind_param('iisssi', $companyId, $sid, $remoteJid, $phone62, $cname, $paxId);
        $insC->execute();
        $convId = (int) $db->insert_id;
        $insC->close();
    }

    return wa_omni_send_message($convId, $_SESSION['user_id'] ?? null, $body, array_merge([
        'sender_type' => 'system',
        'sender_name' => 'Notifikasi Sistem',
    ], $opts));
}

/**
 * Ambil konteks CRM VSudoTrans (data penumpang + 8 booking terakhir + link E-Tiket/QRIS + info sopir)
 * untuk ditampilkan pada kolom kanan Inbox Omnichannel.
 */
function wa_omni_crm_context(int $convId, int $companyId): array
{
    $db = db();
    $st = $db->prepare('SELECT * FROM wa_conversations WHERE id = ? AND company_id = ? LIMIT 1');
    $st->bind_param('ii', $convId, $companyId);
    $st->execute();
    $conv = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$conv) {
        return ['is_group' => 0, 'passenger' => null, 'bookings' => []];
    }

    if ((int) $conv['is_group'] === 1) {
        return ['is_group' => 1, 'passenger' => null, 'bookings' => []];
    }

    $paxId = $conv['passenger_id'] ? (int) $conv['passenger_id'] : null;
    if ($paxId === null && !empty($conv['phone'])) {
        $paxId = wa_omni_match_passenger($companyId, (string) $conv['phone']);
        if ($paxId !== null) {
            $u = $db->prepare('UPDATE wa_conversations SET passenger_id = ? WHERE id = ?');
            $u->bind_param('ii', $paxId, $convId);
            $u->execute();
            $u->close();
        }
    }

    if ($paxId === null) {
        return ['is_group' => 0, 'passenger' => null, 'bookings' => []];
    }

    $pSt = $db->prepare('SELECT id, code, name, phone_number, email, note FROM passengers WHERE id = ? AND company_id = ? LIMIT 1');
    $pSt->bind_param('ii', $paxId, $companyId);
    $pSt->execute();
    $pax = $pSt->get_result()->fetch_assoc();
    $pSt->close();
    if (!$pax) {
        return ['is_group' => 0, 'passenger' => null, 'bookings' => []];
    }

    $cSt = $db->prepare('SELECT code, name, website FROM companies WHERE id = ? LIMIT 1');
    $cSt->bind_param('i', $companyId);
    $cSt->execute();
    $compRow  = $cSt->get_result()->fetch_assoc() ?: [];
    $compCode = (string) ($compRow['code'] ?? '');
    $compName = trim((string) ($compRow['name'] ?? '')) ?: APP_NAME;
    $compWeb  = trim((string) ($compRow['website'] ?? ''));
    $cSt->close();

    require_once __DIR__ . '/payment_gateway.php';
    $hasActiveQris = gateway_active_channel($companyId) !== null;

    $hasTourTbl = false;
    $chkTourTbl = $db->query("SHOW TABLES LIKE 'tour_bookings'");
    if ($chkTourTbl && $chkTourTbl->num_rows > 0) {
        $hasTourTbl = true;
    }
    if ($chkTourTbl) {
        $chkTourTbl->close();
    }

    $tourUnion = $hasTourTbl
        ? " UNION ALL
        SELECT 'tour' AS btype, tb.id, tb.document_number, tb.date AS sort_date, tb.date, tb.end_date, tb.time,
               COALESCE(NULLIF(tb.meeting_point, ''), tb.pickup_address, '-') AS pickup_address, tb.total_price, tb.total_payment,
               COALESCE((SELECT bsh.to_status FROM booking_status_history bsh
                          WHERE bsh.booking_type = 'tour' AND bsh.booking_id = tb.id
                          ORDER BY bsh.id DESC LIMIT 1), 'draft') AS current_status,
               COALESCE(NULLIF(tb.meeting_point, ''), 'Start Point') AS asal,
               COALESCE(NULLIF(tp.destination, ''), tp.name) AS tujuan,
               tp.name AS city_from, '' AS city_to,
               v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
               COALESCE(NULLIF(tb.guide_name, ''), e.name, '') AS driver_name,
               COALESCE(NULLIF(tb.guide_phone, ''), e.phone_number, '') AS driver_phone
          FROM tour_bookings tb
          JOIN tour_packages tp ON tp.id = tb.package_id
          LEFT JOIN vehicles v ON v.id = tb.vehicle_id
          LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
          LEFT JOIN model_units mu ON mu.id = v.model_unit_id
          LEFT JOIN employees e ON e.id = tb.driver_id
         WHERE tb.company_id = ?
           AND (tb.passenger_id = ? OR EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_type = 'tour' AND bp.booking_id = tb.id AND bp.passenger_id = ?))"
        : '';

    $sql = "SELECT * FROM (
        SELECT 'travel' AS btype, b.id, b.document_number, b.date AS sort_date, b.date, NULL AS end_date, b.time,
               b.pickup_address, b.total_price, b.total_payment,
               COALESCE((SELECT bsh.to_status FROM booking_status_history bsh
                          WHERE bsh.booking_type = 'travel' AND bsh.booking_id = b.id
                          ORDER BY bsh.id DESC LIMIT 1), 'draft') AS current_status,
               d1.name AS asal, d2.name AS tujuan,
               cp1.name AS city_from, cp2.name AS city_to,
               v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
               (SELECT e.name FROM trip_assignments ta JOIN employees e ON e.id = ta.employee_id
                 WHERE ta.booking_type = 'travel' AND ta.booking_id = b.id ORDER BY ta.id DESC LIMIT 1) AS driver_name,
               (SELECT e.phone_number FROM trip_assignments ta JOIN employees e ON e.id = ta.employee_id
                 WHERE ta.booking_type = 'travel' AND ta.booking_id = b.id ORDER BY ta.id DESC LIMIT 1) AS driver_phone
          FROM travel_ticket_bookings b
          LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
          LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
          LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
          LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
          LEFT JOIN vehicles v ON v.id = b.vehicle_id
          LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
          LEFT JOIN model_units mu ON mu.id = v.model_unit_id
         WHERE b.company_id = ?
           AND (b.passenger_id = ? OR EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_type = 'travel' AND bp.booking_id = b.id AND bp.passenger_id = ?))
        UNION ALL
        SELECT 'rental' AS btype, b.id, b.document_number, b.start_date AS sort_date, b.start_date AS date, b.end_date, b.time,
               b.pickup_address, b.total_price, b.total_payment,
               COALESCE((SELECT bsh.to_status FROM booking_status_history bsh
                          WHERE bsh.booking_type = 'rental' AND bsh.booking_id = b.id
                          ORDER BY bsh.id DESC LIMIT 1), 'draft') AS current_status,
               d1.name AS asal, d2.name AS tujuan,
               cp1.name AS city_from, cp2.name AS city_to,
               v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
               (SELECT e.name FROM trip_assignments ta JOIN employees e ON e.id = ta.employee_id
                 WHERE ta.booking_type = 'rental' AND ta.booking_id = b.id ORDER BY ta.id DESC LIMIT 1) AS driver_name,
               (SELECT e.phone_number FROM trip_assignments ta JOIN employees e ON e.id = ta.employee_id
                 WHERE ta.booking_type = 'rental' AND ta.booking_id = b.id ORDER BY ta.id DESC LIMIT 1) AS driver_phone
          FROM rental_car_bookings b
          LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
          LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
          LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
          LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
          LEFT JOIN vehicles v ON v.id = b.vehicle_id
          LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
          LEFT JOIN model_units mu ON mu.id = v.model_unit_id
         WHERE b.company_id = ?
           AND (b.passenger_id = ? OR EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_type = 'rental' AND bp.booking_id = b.id AND bp.passenger_id = ?)){$tourUnion}
    ) u
    ORDER BY sort_date DESC, id DESC
    LIMIT 8";

    $bSt = $db->prepare($sql);
    if ($hasTourTbl) {
        $bSt->bind_param('iiiiiiiii', $companyId, $paxId, $paxId, $companyId, $paxId, $paxId, $companyId, $paxId, $paxId);
    } else {
        $bSt->bind_param('iiiiii', $companyId, $paxId, $paxId, $companyId, $paxId, $paxId);
    }
    $bSt->execute();
    $rawBookings = $bSt->get_result()->fetch_all(MYSQLI_ASSOC);
    $bSt->close();

    $bookings = [];
    foreach ($rawBookings as $rb) {
        $doc    = (string) $rb['document_number'];
        $btype  = (string) $rb['btype'];
        $bid    = (int) $rb['id'];
        $price  = (float) $rb['total_price'];
        $paid   = (float) $rb['total_payment'];
        $rem    = max(0.0, $price - $paid);
        $verUrl = APP_URL . '/verifikasi.php?no=' . rawurlencode($doc) . ($compCode !== '' ? ('&company=' . rawurlencode($compCode)) : '');
        $qrisUrl = ($rem > 0.01 && ($rb['current_status'] ?? '') !== 'cancelled')
            ? (APP_URL . '/pages/finance/invoices/gateway_pay.php?no=' . rawurlencode($doc))
            : '';
        $detSlug = match ($btype) {
            'rental' => 'rental',
            'tour'   => 'tour',
            default  => 'travel',
        };
        $detUrl = APP_URL . '/pages/' . $detSlug . '/bookings/detail.php?id=' . $bid;

        $tglLbl = !empty($rb['end_date']) && $rb['end_date'] !== $rb['date']
            ? (tanggal_indo((string) $rb['date']) . ' s/d ' . tanggal_indo((string) $rb['end_date']))
            : tanggal_indo((string) $rb['date']);
        $jamLbl   = !empty($rb['time']) ? substr((string) $rb['time'], 0, 5) : '-';
        $asalLbl  = trim((string) ($rb['asal'] ?: ($rb['city_from'] ?: '-')));
        $tujLbl   = trim((string) ($rb['tujuan'] ?: ($rb['city_to'] ?: '-')));
        $routeLbl = $asalLbl . ' -> ' . $tujLbl;

        $bName = trim((string) ($rb['brand_name'] ?? ''));
        $mName = trim((string) ($rb['model_name'] ?? ''));
        if ($bName !== '' && $mName !== '') {
            $vUnit = (stripos($mName, $bName) === 0) ? $mName : ($bName . ' ' . $mName);
        } else {
            $vUnit = $bName ?: $mName;
        }
        $vPlat = trim((string) ($rb['vehicle_number'] ?? ''));
        $armadaLbl = trim($vUnit . ($vPlat !== '' ? ($vUnit !== '' ? " ({$vPlat})" : $vPlat) : ''));
        if ($armadaLbl === '') {
            $armadaLbl = 'Menunggu konfirmasi armada';
        }
        $driverName  = trim((string) ($rb['driver_name'] ?? ''));
        $driverPhone = trim((string) ($rb['driver_phone'] ?? ''));
        $pickupFull  = implode(', ', array_filter([
            trim((string) ($rb['pickup_address'] ?? '')),
            trim((string) ($rb['asal'] ?? '')),
            trim((string) ($rb['city_from'] ?? '')),
        ])) ?: '-';

        $publicVerUrl = $compWeb !== ''
            ? (rtrim($compWeb, '/') . '/verifikasi?no=' . rawurlencode($doc))
            : '';

        $tplTicket = "*E-Tiket {$compName} ({$doc})*\n"
            . "Nama: {$pax['name']}\n"
            . "Rute: {$routeLbl}\n"
            . "Jadwal: {$tglLbl} pukul {$jamLbl} WIB\n"
            . "Status Pembayaran: " . ($rem <= 0.01 ? 'Lunas' : ('Kurang ' . rupiah($rem)))
            . ($publicVerUrl !== '' ? "\nCek E-Tiket: {$publicVerUrl}" : '');

        if ($rem > 0.01) {
            $tplBill = "*TAGIHAN PEMBAYARAN*\n"
                . "*{$compName}*\n\n"
                . "Halo Kak *{$pax['name']}*, berikut rincian tagihan perjalanan Anda:\n"
                . "• No. Resi : *{$doc}*\n"
                . "• Rute : {$routeLbl}\n"
                . "• Jadwal : {$tglLbl}, {$jamLbl} WIB\n"
                . "• Total Tagihan : " . rupiah($price) . "\n"
                . "• Sudah Dibayar : " . rupiah($paid) . "\n"
                . "• Sisa Tagihan : *" . rupiah($rem) . "*\n\n"
                . "Silakan lakukan pembayaran sesuai nominal di atas.\n"
                . "_Pembayaran terverifikasi otomatis oleh sistem._";
        } else {
            $tplBill = "*STATUS TAGIHAN LUNAS*\n"
                . "*{$compName}*\n\n"
                . "• No. Resi : *{$doc}*\n"
                . "• Total Dibayar : *" . rupiah($paid) . "*\n"
                . "• Status : *LUNAS*";
        }

        $tplDriver = "*INFO PENJEMPUTAN & DRIVER*\n"
            . "*{$compName}*\n\n"
            . "Halo Kak *{$pax['name']}*, berikut informasi penjemputan untuk perjalanan Anda:\n"
            . "• No. Resi : *{$doc}*\n"
            . "• Jadwal : {$tglLbl}, *{$jamLbl} WIB*\n"
            . "• Rute : {$routeLbl}\n"
            . "• Titik Jemput : {$pickupFull}\n\n"
            . "*Detail Armada & Driver*\n"
            . "• Nama Driver : " . ($driverName !== '' ? "*{$driverName}*" : '_Menunggu penugasan_') . "\n"
            . ($driverPhone !== '' ? "• No. HP Driver : {$driverPhone}\n" : '')
            . "• Armada : *{$armadaLbl}*\n\n"
            . "_Mohon pastikan nomor HP aktif & siap 15–30 menit sebelum jadwal keberangkatan._";

        $bookings[] = [
            'id'              => $bid,
            'type'            => $btype,
            'document_number' => $doc,
            'date_label'      => $tglLbl,
            'time_label'      => $jamLbl,
            'route'           => $routeLbl,
            'total_price'     => $price,
            'total_payment'   => $paid,
            'remaining'       => $rem,
            'can_qris'        => ($rem > 0.01 && ($rb['current_status'] ?? '') !== 'cancelled' && $hasActiveQris),
            'status'          => (string) ($rb['current_status'] ?? 'draft'),
            'vehicle_number'  => $vPlat,
            'driver_name'     => $driverName,
            'driver_phone'    => $driverPhone,
            'detail_url'      => $detUrl,
            'verifikasi_url'  => $verUrl,
            'qris_url'        => $qrisUrl,
            'tpl_ticket'      => $tplTicket,
            'tpl_bill'        => $tplBill,
            'tpl_driver'      => $tplDriver,
        ];
    }

    return [
        'is_group'  => 0,
        'passenger' => $pax,
        'bookings'  => $bookings,
    ];
}

/**
 * Laporan SLA & Performa CS (Fase 2).
 *
 * @return array{summary:array<string,mixed>, sessions:array<int,array<string,mixed>>, agents:array<int,array<string,mixed>>}
 */
function wa_omni_sla_report(int $companyId, string $fromYmd, string $toYmd, array $sessionIds = []): array
{
    wa_omni_ensure_schema();
    $db = db();
    $fromDt = $fromYmd . ' 00:00:00';
    $toDt   = date('Y-m-d', strtotime($toYmd . ' +1 day')) . ' 00:00:00';

    $sessFilter  = '';
    $wsFilter    = '';
    $sTypes      = 'iss';
    $sParams     = [$companyId, $fromDt, $toDt];
    $wsTypes     = 'ssi';
    $wsParams    = [$fromDt, $toDt, $companyId];
    if ($sessionIds) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn($v) => $v > 0)));
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sessFilter = " AND m.session_id IN ({$ph})";
            $wsFilter   = " AND ws.id IN ({$ph})";
            $idTypes    = str_repeat('i', count($ids));
            $sTypes    .= $idTypes;
            $sParams    = array_merge($sParams, $ids);
            $wsTypes   .= $idTypes;
            $wsParams   = array_merge($wsParams, $ids);
        }
    }

    // Ringkasan global pesan & response time
    $sqlSum = "SELECT
        COUNT(CASE WHEN m.direction = 'in' THEN 1 END) AS msg_in,
        COUNT(CASE WHEN m.direction = 'out' AND m.msg_type <> 'note' THEN 1 END) AS msg_out,
        COUNT(CASE WHEN m.sender_type = 'agent' AND m.msg_type <> 'note' THEN 1 END) AS msg_agent,
        COUNT(CASE WHEN m.sender_type = 'bot_hermes' THEN 1 END) AS msg_bot,
        COUNT(CASE WHEN m.sender_type = 'phone_device' THEN 1 END) AS msg_phone,
        COUNT(CASE WHEN m.first_response_sec IS NOT NULL THEN 1 END) AS resp_count,
        COUNT(CASE WHEN m.first_response_sec IS NOT NULL AND m.first_response_sec <= 300 THEN 1 END) AS resp_sla_ok,
        ROUND(AVG(m.first_response_sec), 1) AS avg_resp_sec,
        COUNT(DISTINCT m.conversation_id) AS active_convs
      FROM wa_messages m
      WHERE m.company_id = ? AND m.wa_timestamp >= ? AND m.wa_timestamp < ? {$sessFilter}";
    $st = $db->prepare($sqlSum);
    $st->bind_param($sTypes, ...$sParams);
    $st->execute();
    $sum = $st->get_result()->fetch_assoc() ?: [];
    $st->close();

    $respCnt = (int) ($sum['resp_count'] ?? 0);
    $slaOk   = (int) ($sum['resp_sla_ok'] ?? 0);
    $sum['sla_pct'] = $respCnt > 0 ? round(($slaOk / $respCnt) * 100, 1) : null;

    // Breakdown per Session (4 nomor)
    $sqlSess = "SELECT ws.id, ws.label, ws.session_type, ws.phone_number, ws.status,
        COUNT(CASE WHEN m.direction = 'in' THEN 1 END) AS msg_in,
        COUNT(CASE WHEN m.direction = 'out' AND m.msg_type <> 'note' THEN 1 END) AS msg_out,
        COUNT(CASE WHEN m.sender_type = 'agent' AND m.msg_type <> 'note' THEN 1 END) AS msg_agent,
        COUNT(CASE WHEN m.sender_type = 'bot_hermes' THEN 1 END) AS msg_bot,
        COUNT(CASE WHEN m.sender_type = 'phone_device' THEN 1 END) AS msg_phone,
        COUNT(CASE WHEN m.first_response_sec IS NOT NULL THEN 1 END) AS resp_count,
        COUNT(CASE WHEN m.first_response_sec IS NOT NULL AND m.first_response_sec <= 300 THEN 1 END) AS resp_sla_ok,
        ROUND(AVG(m.first_response_sec), 1) AS avg_resp_sec
      FROM wa_sessions ws
      LEFT JOIN wa_messages m
        ON m.session_id = ws.id AND m.wa_timestamp >= ? AND m.wa_timestamp < ?
      WHERE ws.company_id = ? {$wsFilter}
      GROUP BY ws.id, ws.label, ws.session_type, ws.phone_number, ws.status
      ORDER BY FIELD(ws.session_type, 'cs_hq', 'cs_branch', 'bot_hermes'), ws.id ASC";
    $stS = $db->prepare($sqlSess);
    $stS->bind_param($wsTypes, ...$wsParams);
    $stS->execute();
    $sessRows = $stS->get_result()->fetch_all(MYSQLI_ASSOC);
    $stS->close();
    foreach ($sessRows as &$sr) {
        $rc = (int) ($sr['resp_count'] ?? 0);
        $ok = (int) ($sr['resp_sla_ok'] ?? 0);
        $sr['sla_pct'] = $rc > 0 ? round(($ok / $rc) * 100, 1) : null;
    }
    unset($sr);

    // Breakdown per Agent CS (termasuk membalas di nomor cabang lain / backup)
    $sqlAg = "SELECT u.id AS user_id, u.full_name, u.username,
        COUNT(*) AS total_replies,
        COUNT(DISTINCT m.conversation_id) AS convs_handled,
        COUNT(DISTINCT m.session_id) AS sessions_handled,
        COUNT(CASE WHEN ws.session_type = 'cs_branch' THEN 1 END) AS branch_replies,
        COUNT(CASE WHEN m.first_response_sec IS NOT NULL THEN 1 END) AS resp_count,
        COUNT(CASE WHEN m.first_response_sec IS NOT NULL AND m.first_response_sec <= 300 THEN 1 END) AS resp_sla_ok,
        ROUND(AVG(m.first_response_sec), 1) AS avg_resp_sec
      FROM wa_messages m
      JOIN users u ON u.id = m.sender_user_id
      JOIN wa_sessions ws ON ws.id = m.session_id
      WHERE m.company_id = ? AND m.wa_timestamp >= ? AND m.wa_timestamp < ?
        AND m.direction = 'out' AND m.sender_type = 'agent' AND m.msg_type <> 'note' {$sessFilter}
      GROUP BY u.id, u.full_name, u.username
      ORDER BY total_replies DESC, u.full_name ASC";
    $stA = $db->prepare($sqlAg);
    $stA->bind_param($sTypes, ...$sParams);
    $stA->execute();
    $agRows = $stA->get_result()->fetch_all(MYSQLI_ASSOC);
    $stA->close();
    foreach ($agRows as &$ar) {
        $rc = (int) ($ar['resp_count'] ?? 0);
        $ok = (int) ($ar['resp_sla_ok'] ?? 0);
        $ar['sla_pct'] = $rc > 0 ? round(($ok / $rc) * 100, 1) : null;
    }
    unset($ar);

    return [
        'summary'  => $sum,
        'sessions' => $sessRows,
        'agents'   => $agRows,
    ];
}

/** Preset tag percakapan WA Omnichannel. */
function wa_omni_preset_tags(): array
{
    return ['Hot Lead', 'Sudah DP', 'VIP', 'Komplain', 'Follow Up', 'Cancel'];
}

/** Masking token rahasia agar tidak pernah ditampilkan polos di UI. */
function wa_omni_mask_secret(string $secret): string
{
    $secret = trim($secret);
    if ($secret === '') {
        return '';
    }
    $len = strlen($secret);
    if ($len <= 4) {
        return str_repeat('•', $len);
    }
    return '••••' . substr($secret, -4);
}

/** Ambil pengaturan alert putus koneksi & ringkasan harian WA Omnichannel per perusahaan. */
function wa_omni_settings_get(int $companyId): array
{
    wa_omni_ensure_schema();
    $st = db()->prepare('SELECT * FROM wa_omni_settings WHERE company_id = ? LIMIT 1');
    $st->bind_param('i', $companyId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    $tgToken = (string) ($row['telegram_bot_token'] ?? '');
    return [
        'company_id'                => $companyId,
        'owner_alert_phone'         => (string) ($row['owner_alert_phone'] ?? ''),
        'alert_disconnect_enabled'  => (int) ($row['alert_disconnect_enabled'] ?? 0),
        'telegram_bot_token'        => $tgToken,
        'telegram_bot_token_masked' => wa_omni_mask_secret($tgToken),
        'has_telegram_token'        => $tgToken !== '',
        'telegram_chat_id'          => (string) ($row['telegram_chat_id'] ?? ''),
        'alert_telegram_enabled'    => (int) ($row['alert_telegram_enabled'] ?? 0),
        'alert_webhook_url'         => (string) ($row['alert_webhook_url'] ?? ''),
        'daily_digest_enabled'      => (int) ($row['daily_digest_enabled'] ?? 0),
        'daily_digest_hour'         => max(0, min(23, (int) ($row['daily_digest_hour'] ?? 20))),
        'last_digest_sent_date'     => $row['last_digest_sent_date'] ?? null,
        'last_gateway_alert_at'     => $row['last_gateway_alert_at'] ?? null,
        'last_auto_refresh_at'      => $row['last_auto_refresh_at'] ?? null,
    ];
}

/** Simpan pengaturan alert putus koneksi & ringkasan harian WA Omnichannel per perusahaan. */
function wa_omni_settings_save(int $companyId, array $in, ?string $user = null): void
{
    wa_omni_ensure_schema();
    $existing = wa_omni_settings_get($companyId);

    $phone = trim((string) ($in['owner_alert_phone'] ?? ''));
    if ($phone !== '') {
        $norm  = normalize_phone_62($phone);
        $phone = $norm ?: preg_replace('/\D+/', '', $phone);
    }
    $alertEn = !empty($in['alert_disconnect_enabled']) ? 1 : 0;

    $rawToken = trim((string) ($in['telegram_bot_token'] ?? ''));
    if (!empty($in['clear_telegram_token'])) {
        $tgToken = '';
    } elseif ($rawToken !== '') {
        $tgToken = substr($rawToken, 0, 160);
    } else {
        $tgToken = (string) ($existing['telegram_bot_token'] ?? '');
    }

    $tgChatId = preg_replace('/[^0-9-]/', '', trim((string) ($in['telegram_chat_id'] ?? '')));
    $tgChatId = substr((string) $tgChatId, 0, 64);
    $tgEn     = !empty($in['alert_telegram_enabled']) ? 1 : 0;

    $webhookUrl = trim((string) ($in['alert_webhook_url'] ?? ''));
    if ($webhookUrl !== '') {
        $scheme = strtolower((string) parse_url($webhookUrl, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || filter_var($webhookUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('URL Webhook Alert harus valid dan diawali http:// atau https://.');
        }
        $webhookUrl = substr($webhookUrl, 0, 255);
    }

    $digestEn   = !empty($in['daily_digest_enabled']) ? 1 : 0;
    $digestHour = max(0, min(23, (int) ($in['daily_digest_hour'] ?? 20)));

    $st = db()->prepare("INSERT INTO wa_omni_settings
        (company_id, owner_alert_phone, alert_disconnect_enabled,
         telegram_bot_token, telegram_chat_id, alert_telegram_enabled, alert_webhook_url,
         daily_digest_enabled, daily_digest_hour,
         reminder_h1_enabled, reminder_h1_template, reminder_session_key, modified_user, modified_date)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, '', ?, NOW())
        ON DUPLICATE KEY UPDATE
            owner_alert_phone = VALUES(owner_alert_phone),
            alert_disconnect_enabled = VALUES(alert_disconnect_enabled),
            telegram_bot_token = VALUES(telegram_bot_token),
            telegram_chat_id = VALUES(telegram_chat_id),
            alert_telegram_enabled = VALUES(alert_telegram_enabled),
            alert_webhook_url = VALUES(alert_webhook_url),
            daily_digest_enabled = VALUES(daily_digest_enabled),
            daily_digest_hour = VALUES(daily_digest_hour),
            reminder_h1_enabled = 0,
            modified_user = VALUES(modified_user),
            modified_date = NOW()");
    $st->bind_param(
        'isissisiis',
        $companyId,
        $phone,
        $alertEn,
        $tgToken,
        $tgChatId,
        $tgEn,
        $webhookUrl,
        $digestEn,
        $digestHour,
        $user
    );
    $st->execute();
    $st->close();
}

/**
 * Bangun dokumen PDF E-Tiket resmi (menyatu dengan desain `tiket.php?no=...&print=1`)
 * untuk dikirim langsung ke chat WhatsApp.
 *
 * @return array{ok:bool, pdf_binary?:string, filename?:string, caption?:string, error?:string}
 */
function wa_omni_build_ticket_pdf(string $btype, int $bookingId, int $companyId): array
{
    require_once __DIR__ . '/pdf.php';
    require_once __DIR__ . '/ticket_render.php';

    if (!pdf_supported()) {
        return ['ok' => false, 'error' => 'Ekstensi Dompdf tidak tersedia di server.'];
    }

    $ctx = ticket_fetch_by_id($btype, $bookingId, $companyId);
    if (!$ctx) {
        return ['ok' => false, 'error' => 'Booking tidak ditemukan.'];
    }

    $row     = $ctx['row'];
    $doc     = (string) $row['document_number'];
    $tglLbl  = ($ctx['type'] === 'rental') ? (string) $ctx['periodeDisplay'] : tanggal_indo((string) $row['date']);
    $jamLbl  = $ctx['timeShort'] !== '' ? ($ctx['timeShort'] . ' WIB') : '-';
    $paxName = trim((string) ($row['passenger_name'] ?? '')) ?: '-';
    $verUrl  = (string) $ctx['ver_link'];

    try {
        $html   = ($ctx['type'] === 'tour')
            ? tour_render_voucher_pdf_html($ctx)
            : ticket_render_official_pdf_html($ctx);
        $pdfBin = pdf_render($html, 'A4', 'portrait');
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Gagal render PDF: ' . $e->getMessage()];
    }

    $safeDoc   = preg_replace('/[^a-zA-Z0-9_-]/', '-', $doc);
    $compWeb   = trim((string) ($row['website'] ?? ''));
    $docTitle  = ($ctx['type'] === 'tour') ? 'Voucher Wisata Resmi' : 'E-Tiket Resmi';
    $caption = "*{$docTitle} — {$row['company_name']}*\n"
        . "No. Resi : *{$doc}*\n"
        . (!empty($row['package_name']) ? "Paket : {$row['package_name']}\n" : '')
        . "Penumpang : {$paxName}\n"
        . "Jadwal : {$tglLbl}, {$jamLbl}\n\n"
        . "Silakan simpan dokumen PDF terlampir sebagai bukti resmi perjalanan Anda."
        . ($compWeb !== '' ? "\nCek keaslian: {$verUrl}" : '');

    return [
        'ok'         => true,
        'pdf_binary' => $pdfBin,
        'filename'   => ($ctx['type'] === 'tour' ? 'Voucher-Wisata-' : 'E-Tiket-') . $safeDoc . '.pdf',
        'caption'    => $caption,
    ];
}

/**
 * Format label rute pada caption QRIS WA: prioritaskan nama kota (`city_from -> city_to`),
 * fallback ke `dist_from -> dist_to` (mis. untuk Tour) lalu '-'.
 */
function wa_omni_qris_route_label(array $row): string
{
    $from = trim((string) ($row['city_from'] ?? ''));
    if ($from === '') {
        $from = trim((string) ($row['dist_from'] ?? ''));
    }
    $to = trim((string) ($row['city_to'] ?? ''));
    if ($to === '') {
        $to = trim((string) ($row['dist_to'] ?? ''));
    }
    return ($from !== '' ? $from : '-') . ' -> ' . ($to !== '' ? $to : '-');
}

/**
 * Bangun gambar Twibbon QRIS Dinamis + caption tagihan rapi untuk dikirim ke chat WhatsApp.
 * Memakai ulang order PENDING aktif yang masih berlaku atau membuat order QRIS dinamis baru.
 *
 * @return array{ok:bool, image_binary?:string, image_mime?:string, filename?:string, caption?:string, order_id?:string, total_amount?:float, code?:string, error?:string}
 */
function wa_omni_build_qris_payment(string $btype, int $bookingId, int $companyId, string $actor = 'wa-inbox'): array
{
    require_once __DIR__ . '/ticket_render.php';
    require_once __DIR__ . '/payment_gateway.php';
    require_once __DIR__ . '/qris_twibbon.php';

    $ctx = ticket_fetch_by_id($btype, $bookingId, $companyId);
    if (!$ctx) {
        return ['ok' => false, 'error' => 'Booking tidak ditemukan.'];
    }

    $row = $ctx['row'];
    $doc = (string) $row['document_number'];
    $db  = db();

    $invId = (int) ($row['invoice_id'] ?? 0);
    if ($invId <= 0) {
        $stInv = $db->prepare('SELECT id FROM invoices WHERE document_number = ? OR (booking_type = ? AND booking_id = ?) LIMIT 1');
        $stInv->bind_param('ssi', $doc, $ctx['type'], $bookingId);
        $stInv->execute();
        $invId = (int) ($stInv->get_result()->fetch_column() ?: 0);
        $stInv->close();
    }
    if ($invId <= 0) {
        return ['ok' => false, 'error' => 'Invoice untuk booking ini belum diterbitkan.'];
    }

    $inv = invoice_find($invId);
    if (!$inv || ($inv['status'] ?? '') === 'cancelled') {
        return ['ok' => false, 'error' => 'Tagihan tidak ditemukan atau sudah dibatalkan.'];
    }

    $invTotal  = (float) $inv['total'];
    $paid      = (float) $inv['paid_total'];
    $remaining = max(0.0, round($invTotal - $paid, 2));
    if ($remaining <= 0.01) {
        return ['ok' => false, 'error' => 'Tagihan booking ini sudah lunas.'];
    }

    $channel = gateway_active_channel($companyId);
    if (!$channel) {
        return ['ok' => false, 'code' => 'no_channel', 'error' => 'Channel QRIS Otomatis belum diaktifkan untuk perusahaan ini.'];
    }

    $activeProvider = (string) $channel['provider'];
    $order = gateway_pending_for_invoice($invId, $activeProvider);
    if ($order && !empty($order['expired_at']) && strtotime((string) $order['expired_at']) <= time()) {
        gateway_mark_expired((string) $order['order_id']);
        $order = null;
    }

    $fee    = gateway_fee($channel, $remaining);
    $charge = gateway_charge_total($channel, $remaining);

    if (!$order) {
        $orderId = gateway_make_order_id($invId);
        $res = gateway_create($channel, $orderId, $charge, 'Tiket ' . $doc);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => 'Gagal membuat QRIS Dinamis: ' . (string) ($res['error'] ?? 'Unknown error')];
        }
        gateway_store_order($companyId, (int) $channel['id'], $orderId, $inv, $charge, $res['data'], 'wa', $actor);
        $order = gateway_find_order($orderId);
        if (!$order) {
            return ['ok' => false, 'error' => 'Order QRIS gagal disimpan.'];
        }
    }

    $total      = (float) $order['total_amount'];
    $uniqueCode = max(0.0, round($total - $charge, 2));
    $payloadArr = !empty($order['payload']) ? (json_decode((string) $order['payload'], true) ?: []) : [];
    $qrisString = trim((string) ($payloadArr['qris_string'] ?? ''));
    $qrisImgUrl = $qrisString !== ''
        ? gq_qr_url($qrisString)
        : trim((string) ($order['qris_url'] ?? ($payloadArr['qris_url'] ?? '')));

    $expTs        = !empty($order['expired_at']) ? strtotime((string) $order['expired_at']) : (time() + 900);
    $expiredLabel = $expTs ? (date('d M Y, H:i', $expTs) . ' WIB') : '15 menit';

    $paxName  = trim((string) ($row['passenger_name'] ?? '')) ?: '-';
    $compName = trim((string) ($row['company_name'] ?? '')) ?: APP_NAME;
    $routeLbl = wa_omni_qris_route_label($row);
    $tglLbl   = ($ctx['type'] === 'rental') ? (string) $ctx['periodeDisplay'] : tanggal_indo((string) $row['date']);
    $jamLbl   = $ctx['timeShort'] !== '' ? ($ctx['timeShort'] . ' WIB') : '-';

    $twibbon = qris_build_twibbon_image([
        'qris_string'     => $qrisString,
        'qris_url'        => $qrisImgUrl,
        'company_name'    => $compName,
        'company_code'    => (string) ($row['company_code'] ?? ''),
        'company_logo'    => (string) ($row['logo'] ?? ''),
        'document_number' => $doc,
        'invoice_no'      => (string) ($inv['invoice_no'] ?? ''),
        'passenger_name'  => $paxName,
        'total_amount'    => $total,
        'unique_code'     => $uniqueCode,
        'expired_label'   => $expiredLabel,
        'channel_name'    => (string) ($channel['name'] ?? 'QRIS Dinamis'),
    ]);
    if (!$twibbon || empty($twibbon['binary'])) {
        return ['ok' => false, 'error' => 'Gagal merender gambar Twibbon QRIS.'];
    }

    $caption = "*TAGIHAN PEMBAYARAN QRIS*\n"
        . "*{$compName}*\n\n"
        . "Halo Kak *{$paxName}*, silakan selesaikan pembayaran untuk booking Anda:\n"
        . "• No. Resi : *{$doc}*\n"
        . "• Rute : {$routeLbl}\n"
        . "• Jadwal : {$tglLbl}, {$jamLbl}\n\n"
        . "*Rincian Pembayaran*\n"
        . "• Pokok Tagihan : " . rupiah($remaining) . "\n"
        . ($fee > 0.01 ? "• Biaya Layanan QRIS : " . rupiah($fee) . "\n" : '')
        . ($uniqueCode > 0.01 ? "• Kode Unik Verifikasi : +" . rupiah($uniqueCode) . "\n" : '')
        . "• Total Bayar Tepat : *" . rupiah($total) . "*\n\n"
        . "Silakan scan gambar QRIS di atas via *GoPay / OVO / DANA / ShopeePay / m-Banking* (nominal terisi otomatis).\n"
        . "Berlaku sampai: *{$expiredLabel}*\n\n"
        . "_Pembayaran terverifikasi otomatis oleh sistem._";

    $safeDoc = preg_replace('/[^a-zA-Z0-9_-]/', '-', $doc);
    return [
        'ok'           => true,
        'image_binary' => $twibbon['binary'],
        'image_mime'   => $twibbon['mime'],
        'filename'     => 'QRIS-' . $safeDoc . '.png',
        'caption'      => $caption,
        'order_id'     => (string) $order['order_id'],
        'total_amount' => $total,
    ];
}

/** Helper POST JSON ringkas (curl dengan fallback stream) untuk kanal alert eksternal. */
function wa_omni_http_post_json(string $url, array $payload, int $timeout = 8): array
{
    $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => implode("\r\n", $headers) . "\r\n",
            'content'       => $json,
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = (int) (explode(' ', (string) ($http_response_header[0] ?? ''))[1] ?? 0);
        $err  = $resp === false ? 'Koneksi gagal' : '';
    }

    if ($resp === false || $code === 0) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $err ?: 'Tidak ada respons HTTP'];
    }
    $ok = $code >= 200 && $code < 300;
    return [
        'ok'     => $ok,
        'status' => $code,
        'body'   => (string) $resp,
        'error'  => $ok ? '' : ('HTTP ' . $code),
    ];
}

/** Kirim pesan teks melalui Bot API Telegram sebagai kanal alert cadangan di luar WA. */
function wa_omni_send_telegram(string $botToken, string $chatId, string $text, int $timeout = 8): array
{
    $botToken = trim($botToken);
    $chatId   = trim($chatId);
    if ($botToken === '' || $chatId === '') {
        return ['ok' => false, 'error' => 'Token bot atau Chat ID Telegram belum diisi.'];
    }
    $url = 'https://api.telegram.org/bot' . rawurlencode($botToken) . '/sendMessage';
    // Token Telegram mengandung ":" yang harus dipertahankan pada segmen /bot<token>
    $url = str_replace('%3A', ':', $url);
    $res = wa_omni_http_post_json($url, [
        'chat_id'                  => $chatId,
        'text'                     => $text,
        'disable_web_page_preview' => true,
    ], $timeout);
    $dec = json_decode($res['body'] ?? '', true);
    if (!$res['ok'] || (is_array($dec) && array_key_exists('ok', $dec) && empty($dec['ok']))) {
        $desc = is_array($dec) ? (string) ($dec['description'] ?? '') : '';
        return ['ok' => false, 'error' => $desc !== '' ? $desc : ($res['error'] ?: 'Gagal mengirim ke Telegram.')];
    }
    return ['ok' => true, 'error' => ''];
}

/** Kirim payload JSON notifikasi ke endpoint Webhook (Discord/Slack/n8n/Custom). */
function wa_omni_send_alert_webhook(string $url, array $payload, int $timeout = 8): array
{
    $url = trim($url);
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if ($url === '' || !in_array($scheme, ['http', 'https'], true)) {
        return ['ok' => false, 'error' => 'URL Webhook tidak valid.'];
    }
    $res = wa_omni_http_post_json($url, $payload, $timeout);
    return ['ok' => $res['ok'], 'error' => $res['error']];
}

/**
 * Kirim notifikasi ke Owner melalui semua kanal aktif secara berurutan (WA + Telegram + Webhook).
 *
 * @return array{ok:bool, sent_count:int, channels:array<string, array{ok:bool, skipped?:bool, error?:string}>}
 */
function wa_omni_dispatch_owner_alert(int $companyId, string $message, array $meta = []): array
{
    $cfg = wa_omni_settings_get($companyId);
    $channels = [];
    $sentCount = 0;

    // 1. WhatsApp (jika nomor Owner terisi & minimal 1 session company ini online)
    if ($cfg['owner_alert_phone'] !== '') {
        $stOk = db()->prepare("SELECT session_key FROM wa_sessions
            WHERE company_id = ? AND is_active = 1 AND status = 'connected'
            ORDER BY FIELD(session_type, 'cs_hq', 'cs_branch', 'bot_hermes'), id ASC LIMIT 1");
        $stOk->bind_param('i', $companyId);
        $stOk->execute();
        $senderKey = (string) ($stOk->get_result()->fetch_column() ?: '');
        $stOk->close();

        if ($senderKey !== '') {
            $waRes = wa_omni_send_by_phone($companyId, $cfg['owner_alert_phone'], $message, $senderKey, [
                'sender_type' => 'system',
                'sender_name' => (string) ($meta['sender_name'] ?? 'Sistem VSudoTrans'),
            ]);
            $ok = !empty($waRes['ok']);
            $channels['whatsapp'] = ['ok' => $ok, 'error' => $ok ? '' : (string) ($waRes['error'] ?? 'Gagal kirim WA')];
            if ($ok) {
                $sentCount++;
            }
        } else {
            $channels['whatsapp'] = ['ok' => false, 'skipped' => true, 'error' => 'Tidak ada perangkat WA yang terhubung.'];
        }
    }

    // 2. Telegram Bot (jalur cadangan di luar WA)
    if (!empty($cfg['alert_telegram_enabled']) && $cfg['telegram_bot_token'] !== '' && $cfg['telegram_chat_id'] !== '') {
        $tgText = preg_replace('/\*([^*\n]+)\*/', '$1', $message);
        $tgRes  = wa_omni_send_telegram($cfg['telegram_bot_token'], $cfg['telegram_chat_id'], (string) $tgText);
        $channels['telegram'] = $tgRes;
        if (!empty($tgRes['ok'])) {
            $sentCount++;
        }
    }

    // 3. Webhook Eksternal
    if ($cfg['alert_webhook_url'] !== '') {
        $plain = (string) preg_replace('/\*([^*\n]+)\*/', '$1', $message);
        $whRes = wa_omni_send_alert_webhook($cfg['alert_webhook_url'], [
            'event'      => (string) ($meta['event'] ?? 'owner_alert'),
            'company_id' => $companyId,
            'timestamp'  => date('c'),
            'text'       => $plain,
            'content'    => $plain,
            'details'    => $meta,
        ]);
        $channels['webhook'] = $whRes;
        if (!empty($whRes['ok'])) {
            $sentCount++;
        }
    }

    return [
        'ok'         => $sentCount > 0,
        'sent_count' => $sentCount,
        'channels'   => $channels,
    ];
}
