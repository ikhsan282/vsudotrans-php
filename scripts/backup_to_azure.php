<?php
/**
 * Upload file backup DB (.sql.gz) ke Azure Blob Storage (container private `vsudotrans`).
 * Hanya dapat dijalankan via CLI (cron harian VPS).
 *
 * Usage: php scripts/backup_to_azure.php /var/backups/vsudotrans/vsudotrans_2026-11-29.sql.gz
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/azure_blob.php';

$filePath = (string) ($argv[1] ?? '');
if ($filePath === '' || !is_file($filePath) || !is_readable($filePath)) {
    fwrite(STDERR, "[backup_to_azure] File tidak ditemukan: {$filePath}\n");
    exit(1);
}

if (!azure_blob_is_enabled()) {
    fwrite(STDERR, "[backup_to_azure] BLOB_STORAGE_CONNECTION_STRING belum dikonfigurasi, skip Azure upload.\n");
    exit(0);
}

$raw = file_get_contents($filePath);
if ($raw === false || $raw === '') {
    fwrite(STDERR, "[backup_to_azure] Gagal membaca file backup.\n");
    exit(1);
}

$base = basename($filePath);
$ym   = date('Y-m');
$blobPath = "global/db-backups/{$ym}/{$base}";

azure_blob_ensure_container();
$ok = azure_blob_put($blobPath, $raw, 'application/gzip');
if (!$ok) {
    fwrite(STDERR, "[backup_to_azure] Gagal mengunggah {$blobPath} ke Azure Blob.\n");
    exit(1);
}

echo "[backup_to_azure] OK uploaded {$blobPath} (" . strlen($raw) . " bytes)\n";
exit(0);
