<?php
/**
 * Watchdog Koneksi WA Omnichannel (Cron tiap 5 menit di VPS):
 * - Cek kesehatan WA Gateway (/health) & sinkron status sesi dari /sessions
 * - Self-healing otomatis bila ada perangkat tertaut terjebak error kode 405 >= 5 menit
 *   (memanggil POST /version/refresh maks 1x per 15 menit per perusahaan)
 * - Jika WA Gateway mati atau ada perangkat tertaut terputus >= 5 menit (maks 1x / 60 menit),
 *   kirim alert ke Owner melalui WA (jika ada nomor lain yg online) + fallback Telegram & Webhook.
 *
 * Usage: php scripts/wa_disconnect_watchdog.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/wa_omni.php';

wa_omni_ensure_schema();
$db = db();

// 1. Cek kesehatan WA Gateway
$gwHealth = wa_omni_gateway_request('GET', '/health', null, 5);
if (empty($gwHealth['ok'])) {
    $errTxt = trim((string) ($gwHealth['error'] ?? 'Tidak merespons'));
    $rsGwAlert = $db->query("SELECT company_id FROM wa_omni_settings
        WHERE alert_disconnect_enabled = 1
          AND (
              (alert_telegram_enabled = 1 AND telegram_bot_token <> '' AND telegram_chat_id <> '')
              OR alert_webhook_url <> ''
          )
          AND (last_gateway_alert_at IS NULL OR last_gateway_alert_at <= DATE_SUB(NOW(), INTERVAL 60 MINUTE))");
    $sentGw = 0;
    if ($rsGwAlert) {
        while ($row = $rsGwAlert->fetch_assoc()) {
            $cid = (int) $row['company_id'];
            $msg = "*Peringatan: WA Gateway Offline*\n"
                . "Service WA Gateway (Node.js) tidak merespons saat pengecekan berkala ({$errTxt}).\n\n"
                . 'Cek PM2 di VPS (`pm2 restart vsudotrans-wa-gateway`) atau buka: ' . APP_URL . '/pages/wa/sessions.php';
            $res = wa_omni_dispatch_owner_alert($cid, $msg, [
                'event'       => 'wa_gateway_offline',
                'error'       => $errTxt,
                'sender_name' => 'Watchdog WA',
            ]);
            if (!empty($res['ok'])) {
                $sentGw++;
                $upGw = $db->prepare('UPDATE wa_omni_settings SET last_gateway_alert_at = NOW() WHERE company_id = ?');
                $upGw->bind_param('i', $cid);
                $upGw->execute();
                $upGw->close();
            }
        }
        $rsGwAlert->close();
    }
    echo "[watchdog] WA Gateway offline ({$errTxt}). Alerts cadangan terkirim: {$sentGw}\n";
    exit(0);
}

$db->query('UPDATE wa_omni_settings SET last_gateway_alert_at = NULL WHERE last_gateway_alert_at IS NOT NULL');

// 2. Sinkronkan status live dari /sessions ke tabel wa_sessions
$gwSess = wa_omni_gateway_request('GET', '/sessions', null, 5);
if ($gwSess['ok'] && is_array($gwSess['data'])) {
    foreach ($gwSess['data'] as $sKey => $st) {
        $status = (string) ($st['status'] ?? 'disconnected');
        $phone  = !empty($st['phone_number']) ? wa_omni_jid_to_phone((string) $st['phone_number']) : '';
        $err    = isset($st['last_error']) ? substr((string) $st['last_error'], 0, 500) : null;
        if ($status === 'connected') {
            $up = $db->prepare("UPDATE wa_sessions SET status = ?, last_error = NULL, disconnected_at = NULL, last_alerted_at = NULL,
                phone_number = COALESCE(NULLIF(?, ''), phone_number), last_seen_at = NOW() WHERE session_key = ?");
            $up->bind_param('sss', $status, $phone, $sKey);
        } elseif ($status === 'disconnected') {
            $up = $db->prepare('UPDATE wa_sessions SET status = ?, last_error = ?, disconnected_at = COALESCE(disconnected_at, NOW()),
                last_seen_at = NOW() WHERE session_key = ?');
            $up->bind_param('sss', $status, $err, $sKey);
        } else {
            $up = $db->prepare('UPDATE wa_sessions SET status = ?, last_error = ?, last_seen_at = NOW() WHERE session_key = ?');
            $up->bind_param('sss', $status, $err, $sKey);
        }
        $up->execute();
        $up->close();
    }
}

// 3. Self-healing kode 405 otomatis (>= 5 menit, jeda minimal 15 menit per perusahaan)
$rs405 = $db->query("SELECT ws.company_id, ws.session_key
    FROM wa_sessions ws
    LEFT JOIN wa_omni_settings s ON s.company_id = ws.company_id
    WHERE ws.is_active = 1
      AND ws.status <> 'connected'
      AND ws.phone_number IS NOT NULL AND ws.phone_number <> ''
      AND ws.last_error LIKE '%405%'
      AND ws.disconnected_at IS NOT NULL
      AND ws.disconnected_at <= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
      AND (s.last_auto_refresh_at IS NULL OR s.last_auto_refresh_at <= DATE_SUB(NOW(), INTERVAL 15 MINUTE))");
$byComp405 = [];
if ($rs405) {
    while ($r405 = $rs405->fetch_assoc()) {
        $byComp405[(int) $r405['company_id']][] = (string) $r405['session_key'];
    }
    $rs405->close();
}
foreach ($byComp405 as $cid405 => $keys405) {
    $refRes = wa_omni_gateway_request('POST', '/version/refresh', [
        'reconnect_disconnected' => true,
        'session_keys'           => array_values(array_unique($keys405)),
    ], 15);
    $insRef = $db->prepare("INSERT INTO wa_omni_settings (company_id, last_auto_refresh_at, modified_user, modified_date)
        VALUES (?, NOW(), 'watchdog', NOW())
        ON DUPLICATE KEY UPDATE last_auto_refresh_at = NOW(), modified_date = NOW()");
    $insRef->bind_param('i', $cid405);
    $insRef->execute();
    $insRef->close();
    $newVer = (string) ($refRes['data']['wa_version'] ?? '-');
    echo "[watchdog] Company #{$cid405} auto-refresh 405 ok=" . (!empty($refRes['ok']) ? '1' : '0') . " ver={$newVer}\n";
}

// 4. Kirim alert ke Owner lewat WA + Telegram + Webhook untuk perangkat tertaut yang putus >= 5 menit
$rsCfg = $db->query("SELECT company_id FROM wa_omni_settings
    WHERE alert_disconnect_enabled = 1
      AND (
          owner_alert_phone <> ''
          OR (alert_telegram_enabled = 1 AND telegram_bot_token <> '' AND telegram_chat_id <> '')
          OR alert_webhook_url <> ''
      )");
if (!$rsCfg) {
    exit(0);
}

$alertsSent = 0;
while ($cfg = $rsCfg->fetch_assoc()) {
    $cid = (int) $cfg['company_id'];

    // Hanya pantau perangkat yang memang pernah ditautkan (phone_number terisi)
    $stD = $db->prepare("SELECT id, label, session_key, phone_number, last_error, disconnected_at
        FROM wa_sessions
        WHERE company_id = ? AND is_active = 1 AND status <> 'connected'
          AND phone_number IS NOT NULL AND phone_number <> ''
          AND disconnected_at IS NOT NULL
          AND disconnected_at <= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
          AND (last_alerted_at IS NULL OR last_alerted_at <= DATE_SUB(NOW(), INTERVAL 60 MINUTE))
        ORDER BY id ASC");
    $stD->bind_param('i', $cid);
    $stD->execute();
    $broken = $stD->get_result()->fetch_all(MYSQLI_ASSOC);
    $stD->close();
    if (!$broken) {
        continue;
    }

    $lines = [];
    $brokenIds = [];
    foreach ($broken as $b) {
        $brokenIds[] = (int) $b['id'];
        $errNote = trim((string) ($b['last_error'] ?? ''));
        $lines[] = "- *{$b['label']}* (" . ($b['phone_number'] ?: $b['session_key']) . ') sejak '
            . substr((string) $b['disconnected_at'], 11, 5)
            . ($errNote !== '' ? " — {$errNote}" : '');
    }

    $msg = "*Peringatan Koneksi WhatsApp*\n"
        . "Perangkat WA berikut terputus > 5 menit:\n"
        . implode("\n", $lines) . "\n\n"
        . 'Cek / pulihkan di: ' . APP_URL . '/pages/wa/sessions.php';

    $res = wa_omni_dispatch_owner_alert($cid, $msg, [
        'event'       => 'wa_disconnect',
        'broken'      => $broken,
        'sender_name' => 'Watchdog WA',
    ]);
    if (!empty($res['ok'])) {
        $alertsSent++;
        $ph = implode(',', array_fill(0, count($brokenIds), '?'));
        $ty = str_repeat('i', count($brokenIds));
        $upA = $db->prepare("UPDATE wa_sessions SET last_alerted_at = NOW() WHERE id IN ({$ph})");
        $upA->bind_param($ty, ...$brokenIds);
        $upA->execute();
        $upA->close();
    } else {
        echo "[watchdog] Company #{$cid}: " . count($broken) . " nomor putus, seluruh kanal alert gagal/tidak aktif.\n";
    }
}
$rsCfg->close();

echo "[watchdog] Selesai. Alerts terkirim: {$alertsSent}\n";
