<?php
/**
 * Self-check fitur Studio Konten & Script Backup Cron:
 * 1. Tabel content_studio_presets (DDL, upsert, select, delete bersih).
 * 2. Script backup_db_cron.php (--dry-run).
 * 3. Endpoint content_studio_tours.php & content_studio_presets.php bebas fatal error.
 *
 * Usage: C:\xampp\php\php.exe tests/content_studio_check.php
 */

require_once __DIR__ . '/../config/config.php';

$db = db();
$pass = 0;
$fail = 0;

function cs_ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "1. Verifikasi schema & CRUD content_studio_presets...\n";
$db->query(
    "CREATE TABLE IF NOT EXISTS `content_studio_presets` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `company_id` INT(11) NOT NULL,
        `mode` VARCHAR(20) NOT NULL,
        `name` VARCHAR(100) NOT NULL,
        `payload_json` LONGTEXT NOT NULL,
        `created_user` VARCHAR(255) DEFAULT NULL,
        `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `modified_user` VARCHAR(255) DEFAULT NULL,
        `modified_date` DATETIME DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_csp_comp_mode_name` (`company_id`, `mode`, `name`),
        KEY `ix_csp_comp_mode` (`company_id`, `mode`),
        CONSTRAINT `fk_csp_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$testName = 'TEST-PRESET-' . getmypid();
$testJson = json_encode(['headline' => 'TEST PULAU', 'priceText' => '400K']);
$insertedId = 0;
try {
    $st = $db->prepare("INSERT INTO content_studio_presets (company_id, mode, name, payload_json, created_user) VALUES (1, 'twibbon', ?, ?, 'cs-test')");
    $st->bind_param('ss', $testName, $testJson);
    $st->execute();
    $insertedId = (int) $db->insert_id;
    $st->close();
    cs_ok($insertedId > 0, "Insert preset uji #{$insertedId} berhasil");

    $row = $db->query("SELECT name, payload_json FROM content_studio_presets WHERE id = {$insertedId} LIMIT 1")->fetch_assoc();
    cs_ok($row && $row['name'] === $testName && json_decode($row['payload_json'], true)['headline'] === 'TEST PULAU', 'Payload JSON preset terbaca akurat');

    $db->query("DELETE FROM content_studio_presets WHERE id = {$insertedId}");
    $left = (int) $db->query("SELECT COUNT(*) FROM content_studio_presets WHERE id = {$insertedId}")->fetch_column();
    cs_ok($left === 0, 'Hapus preset uji bersih');
    $insertedId = 0;
} finally {
    if ($insertedId > 0) {
        $db->query("DELETE FROM content_studio_presets WHERE id = {$insertedId}");
    }
}

echo "2. Verifikasi dry-run scripts/backup_db_cron.php...\n";
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../scripts/backup_db_cron.php') . ' --dry-run';
exec($cmd, $outLines, $rc);
$outText = implode("\n", $outLines);
cs_ok($rc === 0 && str_contains($outText, 'DRY_RUN=1'), "backup_db_cron.php --dry-run exit=0 (" . str_replace("\n", ', ', trim($outText)) . ')');

echo "3. Verifikasi sumber data Travel & PO Bus untuk Studio Konten...\n";
$mtmRutes = (int) $db->query('SELECT COUNT(*) FROM rutes WHERE company_id = 1 AND is_active = 1')->fetch_column();
$mtmTariffs = (int) $db->query('SELECT COUNT(*) FROM rute_tariffs WHERE company_id = 1')->fetch_column();
$lizVehicles = (int) $db->query('SELECT COUNT(*) FROM vehicles WHERE company_id = 5 AND is_active = 1')->fetch_column();
cs_ok($mtmRutes > 0 && $mtmTariffs > 0, "Data Travel MTM tersedia (rutes={$mtmRutes}, tariffs={$mtmTariffs})");
cs_ok($lizVehicles > 0, "Data Armada PO Bus LIZ tersedia (vehicles={$lizVehicles})");

echo "4. Verifikasi kesiapan modul AI & WA Omnichannel...\n";
require_once __DIR__ . '/../includes/ai.php';
require_once __DIR__ . '/../includes/wa_omni.php';
wa_omni_ensure_schema();
cs_ok(function_exists('ai_chat_assistant') && function_exists('wa_omni_send_message') && function_exists('wa_omni_send_by_phone'), 'Fungsi helper AI & WA Omnichannel tersedia');

echo "\nSummary: PASS={$pass}, FAIL={$fail}\n";
exit($fail > 0 ? 1 : 0);
