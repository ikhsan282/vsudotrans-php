<?php
/**
 * Watchdog Koneksi WA Omnichannel (Cron tiap 5 menit di VPS):
 * - Sinkron status terbaru dari wa-gateway (/sessions) ke DB
 * - Jika ada session aktif terputus >= 5 menit & belum di-alert dalam 60 menit terakhir,
 *   kirim alert WA otomatis ke Owner lewat session lain yang sedang connected.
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

// 1. Sinkronkan status live dari wa-gateway
$gwSess = wa_omni_gateway_request('GET', '/sessions', null, 5);
if ($gwSess['ok'] && is_array($gwSess['data'])) {
    foreach ($gwSess['data'] as $sKey => $st) {
        $status = (string) ($st['status'] ?? 'disconnected');
        $phone  = !empty($st['phone_number']) ? wa_omni_jid_to_phone((string) $st['phone_number']) : '';
        $err    = isset($st['last_error']) ? substr((string) $st['last_error'], 0, 500) : null;
        if ($status === 'connected') {
            $up = $db->prepare('UPDATE wa_sessions SET status = ?, last_error = NULL, disconnected_at = NULL, last_alerted_at = NULL,
                phone_number = COALESCE(NULLIF(?, \'\'), phone_number), last_seen_at = NOW() WHERE session_key = ?');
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

// 2. Cek per perusahaan yang mengaktifkan Alert Owner
$rsCfg = $db->query("SELECT company_id, owner_alert_phone FROM wa_omni_settings WHERE alert_disconnect_enabled = 1 AND owner_alert_phone <> ''");
if (!$rsCfg) {
    exit(0);
}

$alertsSent = 0;
while ($cfg = $rsCfg->fetch_assoc()) {
    $cid        = (int) $cfg['company_id'];
    $ownerPhone = (string) $cfg['owner_alert_phone'];

    // Cari nomor yang terputus >= 5 menit dan belum di-alert 60 menit terakhir
    $stD = $db->prepare("SELECT id, label, session_key, phone_number, last_error, disconnected_at
        FROM wa_sessions
        WHERE company_id = ? AND is_active = 1 AND status <> 'connected'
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

    // Cari session connected milik perusahaan ini untuk mengirim notifikasi
    $stOk = $db->prepare("SELECT session_key, label FROM wa_sessions
        WHERE company_id = ? AND is_active = 1 AND status = 'connected'
        ORDER BY FIELD(session_type, 'cs_hq', 'cs_branch', 'bot_hermes'), id ASC LIMIT 1");
    $stOk->bind_param('i', $cid);
    $stOk->execute();
    $senderSess = $stOk->get_result()->fetch_assoc();
    $stOk->close();

    if (!$senderSess) {
        echo "[watchdog] Company #{$cid}: " . count($broken) . " nomor putus, tidak ada session lain yg online untuk kirim WA.\n";
        continue;
    }

    $lines = [];
    $brokenIds = [];
    foreach ($broken as $b) {
        $brokenIds[] = (int) $b['id'];
        $lines[] = "- *{$b['label']}* (" . ($b['phone_number'] ?: $b['session_key']) . ') sejak ' . substr((string) $b['disconnected_at'], 11, 5);
    }

    $msg = "*Peringatan Koneksi WhatsApp*\n"
        . "Perangkat WA berikut terputus > 5 menit:\n"
        . implode("\n", $lines) . "\n\n"
        . "Segera cek / scan ulang QR di: " . APP_URL . "/pages/wa/sessions.php";

    $res = wa_omni_send_by_phone($cid, $ownerPhone, $msg, (string) $senderSess['session_key'], [
        'sender_type' => 'system',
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
    }
}

echo "[watchdog] Selesai. Alerts terkirim: {$alertsSent}\n";
