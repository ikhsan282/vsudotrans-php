<?php
/**
 * Streaming media WA chat yang tersimpan lokal (`storage/wa_media/`) atau redirect SAS Azure Blob
 * dengan proteksi RBAC (`wa.view`) dan pengecekan akses session.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

$msgId = (int) ($_GET['msg_id'] ?? 0);
if ($msgId <= 0) {
    http_response_code(404);
    exit;
}

wa_omni_ensure_schema();
$st = db()->prepare('SELECT id, company_id, session_id, media_driver, media_blob_path, media_mime, media_name FROM wa_messages WHERE id = ? LIMIT 1');
$st->bind_param('i', $msgId);
$st->execute();
$msg = $st->get_result()->fetch_assoc();
$st->close();

if (!$msg || empty($msg['media_blob_path'])) {
    http_response_code(404);
    exit;
}

try {
    wa_omni_assert_session_access((int) $msg['session_id'], false);
} catch (Throwable $e) {
    http_response_code(403);
    exit;
}

$driver = (string) ($msg['media_driver'] ?? 'azure');
$path   = (string) $msg['media_blob_path'];

if ($driver === 'azure') {
    $sasUrl = azure_blob_url($path, 60);
    if ($sasUrl !== '') {
        header('Location: ' . $sasUrl, true, 302);
        exit;
    }
}

$baseDir = realpath(dirname(__DIR__, 2) . '/storage/wa_media');
$relClean = ltrim(str_replace(['\\', '..'], ['/', ''], $path), '/');
$fullPath = $baseDir ? realpath($baseDir . '/' . $relClean) : false;

if (!$baseDir || !$fullPath || !str_starts_with($fullPath, $baseDir) || !is_file($fullPath)) {
    http_response_code(404);
    exit;
}

$mime = (string) ($msg['media_mime'] ?? 'application/octet-stream');
$name = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) ($msg['media_name'] ?? 'media'));
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
header('Content-Length: ' . filesize($fullPath));
$disp = (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'], true)
    || str_starts_with($mime, 'audio/')
    || str_starts_with($mime, 'video/')) ? 'inline' : 'attachment';
header('Content-Disposition: ' . $disp . '; filename="' . $name . '"');
readfile($fullPath);
