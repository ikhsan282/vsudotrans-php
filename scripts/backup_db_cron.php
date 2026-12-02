<?php
/**
 * Script Cron Backup Otomatis Database VSudoTrans:
 * - Dump database terkompresi (.sql.gz) ke folder rotasi harian.
 * - Fallback otomatis ke pure-PHP `backup_dump_to_stream()` bila `mysqldump` tidak tersedia.
 * - Upload opsional ke Azure Blob (`global/backups/db/<filename>`) bila terkoneksi.
 * - Rotasi otomatis file lokal lebih tua dari --keep-days (melindungi file *pre_liz*).
 *
 * Pemakaian CLI:
 *   php scripts/backup_db_cron.php [--dir=/home/ubuntu/backups] [--keep-days=14] [--no-azure] [--dry-run]
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Script ini hanya boleh dijalankan melalui CLI.\n");
    exit(1);
}

$dir      = '/home/ubuntu/backups';
$keepDays = 14;
$noAzure  = false;
$dryRun   = false;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--dir=')) {
        $dir = rtrim(trim(substr($arg, 6)), "/\\");
    } elseif (str_starts_with($arg, '--keep-days=')) {
        $keepDays = max(1, (int) substr($arg, 12));
    } elseif ($arg === '--no-azure') {
        $noAzure = true;
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    }
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/backup.php';
require_once __DIR__ . '/../includes/azure_blob.php';

$filename = 'vsudotrans_' . date('Ymd_His') . '.sql.gz';
$outFile  = $dir . DIRECTORY_SEPARATOR . $filename;
$hasAzure = azure_blob_config() !== null;

if ($dryRun) {
    echo "DRY_RUN=1\n";
    echo "TARGET_DIR={$dir}\n";
    echo "TARGET_FILE={$outFile}\n";
    echo "KEEP_DAYS={$keepDays}\n";
    echo 'AZURE_CONFIGURED=' . ($hasAzure ? '1' : '0') . "\n";
    exit(0);
}

if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
    fwrite(STDERR, "[ERROR] Gagal membuat folder backup: {$dir}\n");
    exit(1);
}

$usedMethod = 'mysqldump';
$dumpedOk   = false;

// 1. Coba mysqldump + gzip melalui pipe dengan MYSQL_PWD agar kredensial tidak tampak di ps/cmdline
if (function_exists('proc_open')) {
    $cmd = sprintf(
        'mysqldump --single-transaction --routines --triggers --quick -h %s -u %s %s | gzip -6 > %s',
        escapeshellarg(DB_HOST),
        escapeshellarg(DB_USER),
        escapeshellarg(DB_NAME),
        escapeshellarg($outFile)
    );
    $env = $_ENV;
    $env['MYSQL_PWD'] = DB_PASS;
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $spec, $pipes, null, $env);
    if (is_resource($proc)) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $errOut = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        if ($rc === 0 && is_file($outFile) && filesize($outFile) > 10240) {
            $dumpedOk = true;
        } else {
            @unlink($outFile);
            if ($errOut !== '') {
                fwrite(STDERR, "[WARN] mysqldump fallback ke pure-PHP: {$errOut}\n");
            }
        }
    }
}

// 2. Fallback pure-PHP menggunakan includes/backup.php + gzopen
if (!$dumpedOk) {
    $usedMethod = 'php_stream';
    $tmpSql = $outFile . '.tmp.sql';
    $fh = @fopen($tmpSql, 'wb');
    if (!$fh) {
        fwrite(STDERR, "[ERROR] Tidak dapat menulis file sementara: {$tmpSql}\n");
        exit(1);
    }
    try {
        backup_dump_to_stream($fh);
    } finally {
        fclose($fh);
    }

    $in = @fopen($tmpSql, 'rb');
    $gz = @gzopen($outFile, 'wb6');
    if (!$in || !$gz) {
        if ($in) fclose($in);
        if ($gz) gzclose($gz);
        @unlink($tmpSql);
        fwrite(STDERR, "[ERROR] Gagal mengompres backup ke {$outFile}\n");
        exit(1);
    }
    while (!feof($in)) {
        gzwrite($gz, (string) fread($in, 524288));
    }
    fclose($in);
    gzclose($gz);
    @unlink($tmpSql);
}

$bytes = is_file($outFile) ? (int) filesize($outFile) : 0;
if ($bytes <= 10240) {
    @unlink($outFile);
    fwrite(STDERR, "[ERROR] Ukuran file backup terlalu kecil/gagal ({$bytes} bytes).\n");
    exit(1);
}

// 3. Upload opsional ke Azure Blob Storage (maks 64 MB in-memory safety)
$azureStatus = 'skipped';
if (!$noAzure && $hasAzure) {
    if ($bytes <= 67108864) {
        $bin = @file_get_contents($outFile);
        if ($bin !== false && azure_blob_put('global/backups/db/' . $filename, $bin, 'application/gzip')) {
            $azureStatus = 'ok';
        } else {
            $azureStatus = 'failed';
        }
        unset($bin);
    } else {
        $azureStatus = 'skipped_too_large';
    }
}

// 4. Rotasi lokal (hapus vsudotrans_*.sql.gz > $keepDays hari, kecuali pre_liz)
$pruned = 0;
$cutoff = time() - ($keepDays * 86400);
$files  = @glob($dir . DIRECTORY_SEPARATOR . 'vsudotrans_*.sql.gz') ?: [];
foreach ($files as $f) {
    $base = basename($f);
    if ($base === $filename || stripos($base, 'pre_liz') !== false) {
        continue;
    }
    $mt = @filemtime($f);
    if ($mt !== false && $mt < $cutoff && @unlink($f)) {
        $pruned++;
    }
}

echo "METHOD={$usedMethod}\n";
echo "BACKUP_FILE={$outFile}\n";
echo "BACKUP_BYTES={$bytes}\n";
echo "AZURE_UPLOAD={$azureStatus}\n";
echo "PRUNED={$pruned}\n";
exit(0);
