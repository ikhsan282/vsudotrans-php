<?php
/**
 * Cron Pengirim Ringkasan Harian Owner (jalankan per jam di VPS, mis. `5 * * * *`).
 * Memeriksa perusahaan yang mengaktifkan `daily_digest_enabled`, sudah melewati `daily_digest_hour`,
 * dan belum terkirim pada tanggal hari ini (`last_digest_sent_date`).
 *
 * Options:
 *   --force       Abaikan pengecekan jam & last_digest_sent_date
 *   --dry-run     Cetak ringkasan ke stdout tanpa mengirim pesan atau mengubah DB
 *   --company=ID  Batasi ke company_id tertentu
 *   --date=YYYY-MM-DD  Tanggal ringkasan (default hari ini)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/daily_digest_service.php';

wa_omni_ensure_schema();
$db = db();

$force     = false;
$dryRun    = false;
$onlyCid   = 0;
$targetDay = date('Y-m-d');

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--company=')) {
        $onlyCid = (int) substr($arg, 10);
    } elseif (str_starts_with($arg, '--date=')) {
        $cand = trim((string) substr($arg, 7));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $cand)) {
            $targetDay = $cand;
        }
    }
}

$nowHour = (int) date('G');
$sql = 'SELECT company_id, daily_digest_enabled, daily_digest_hour, last_digest_sent_date
        FROM wa_omni_settings';
if ($onlyCid > 0) {
    $sql .= ' WHERE company_id = ' . $onlyCid;
}
$rs = $db->query($sql);
if (!$rs) {
    exit(0);
}

$sent = 0;
while ($row = $rs->fetch_assoc()) {
    $cid = (int) $row['company_id'];
    if (!$force) {
        if ((int) ($row['daily_digest_enabled'] ?? 0) !== 1) {
            continue;
        }
        if ($nowHour < (int) ($row['daily_digest_hour'] ?? 20)) {
            continue;
        }
        $lastSent = (string) ($row['last_digest_sent_date'] ?? '');
        if ($lastSent !== '' && $lastSent >= $targetDay) {
            continue;
        }
    }

    if ($dryRun) {
        $d = daily_digest_collect($cid, $targetDay);
        echo "=== DRY RUN COMPANY #{$cid} ===\n" . daily_digest_format_text($d) . "\n\n";
        continue;
    }

    $res = daily_digest_send_for_company($cid, $targetDay, true);
    if (!empty($res['ok'])) {
        $sent++;
        echo "[digest] Company #{$cid} terkirim ({$targetDay}).\n";
    } else {
        echo "[digest] Company #{$cid} gagal dikirim (cek nomor WA/Telegram/Webhook).\n";
    }
}
$rs->close();

echo "[digest] Selesai. Terkirim: {$sent}\n";
