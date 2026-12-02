<?php
/**
 * CRUD Preset Studio Konten per perusahaan & mode (`content_studio_presets`),
 * agar konfigurasi teks/tema/jadwal bisa disinkronkan antar perangkat dan dipakai ulang.
 */
require_once __DIR__ . '/../../config/config.php';
require_login();

header('Content-Type: application/json; charset=UTF-8');

function cs_presets_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->query(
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
}

function cs_presets_list(int $companyId, string $mode = ''): array
{
    cs_presets_ensure_schema();
    if ($companyId <= 0) {
        return [];
    }
    $db = db();
    if ($mode !== '') {
        $st = $db->prepare(
            'SELECT id, mode, name, payload_json, created_user, modified_date, created_date
               FROM content_studio_presets
              WHERE company_id = ? AND mode = ?
              ORDER BY COALESCE(modified_date, created_date) DESC, id DESC'
        );
        $st->bind_param('is', $companyId, $mode);
    } else {
        $st = $db->prepare(
            'SELECT id, mode, name, payload_json, created_user, modified_date, created_date
               FROM content_studio_presets
              WHERE company_id = ?
              ORDER BY mode ASC, COALESCE(modified_date, created_date) DESC, id DESC'
        );
        $st->bind_param('i', $companyId);
    }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $out = [];
    foreach ($rows as $r) {
        $decoded = json_decode((string) $r['payload_json'], true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $out[] = [
            'id'            => (int) $r['id'],
            'mode'          => (string) $r['mode'],
            'name'          => (string) $r['name'],
            'payload'       => $decoded,
            'created_user'  => (string) ($r['created_user'] ?? ''),
            'modified_date' => (string) ($r['modified_date'] ?: $r['created_date']),
        ];
    }
    return $out;
}

$reqCid = (int) ($_REQUEST['company_id'] ?? 0);
if (is_super_admin() && $reqCid > 0) {
    $cid = $reqCid;
} else {
    $cid = (int) (active_company_id() ?? 0);
}
if ($cid <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Perusahaan aktif belum dipilih.']);
    exit;
}
assert_company_access($cid);

$modeRaw = trim((string) ($_REQUEST['mode'] ?? ''));
$mode    = in_array($modeRaw, ['twibbon', 'rekap', 'schedule', 'carousel'], true) ? $modeRaw : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    cs_presets_ensure_schema();
    $action = trim((string) ($_POST['action'] ?? 'save'));
    $db     = db();
    $user   = trim((string) (current_user()['name'] ?? current_user()['username'] ?? 'admin'));

    if ($action === 'delete') {
        $delId = (int) ($_POST['id'] ?? 0);
        if ($delId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ID preset tidak valid.']);
            exit;
        }
        $st = $db->prepare('DELETE FROM content_studio_presets WHERE id = ? AND company_id = ?');
        $st->bind_param('ii', $delId, $cid);
        $st->execute();
        $st->close();
        echo json_encode(['ok' => true, 'presets' => cs_presets_list($cid, $mode)]);
        exit;
    }

    if ($mode === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Mode Studio Konten tidak valid.']);
        exit;
    }
    $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 100, 'UTF-8');
    if ($name === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Nama preset wajib diisi.']);
        exit;
    }
    $payloadRaw = (string) ($_POST['payload_json'] ?? '');
    if (strlen($payloadRaw) > 65536) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Ukuran preset melebihi batas 64 KB.']);
        exit;
    }
    $decoded = json_decode($payloadRaw, true);
    if (!is_array($decoded)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Payload preset bukan JSON yang valid.']);
        exit;
    }
    $cleanJson = json_encode($decoded, JSON_UNESCAPED_UNICODE);

    $chk = $db->prepare('SELECT id FROM content_studio_presets WHERE company_id = ? AND mode = ? AND name = ? LIMIT 1');
    $chk->bind_param('iss', $cid, $mode, $name);
    $chk->execute();
    $exId = (int) ($chk->get_result()->fetch_column() ?: 0);
    $chk->close();

    if ($exId > 0) {
        $st = $db->prepare('UPDATE content_studio_presets SET payload_json = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?');
        $st->bind_param('ssii', $cleanJson, $user, $exId, $cid);
        $st->execute();
        $st->close();
        $savedId = $exId;
    } else {
        $st = $db->prepare('INSERT INTO content_studio_presets (company_id, mode, name, payload_json, created_user) VALUES (?, ?, ?, ?, ?)');
        $st->bind_param('issss', $cid, $mode, $name, $cleanJson, $user);
        $st->execute();
        $savedId = (int) $db->insert_id;
        $st->close();
    }

    echo json_encode([
        'ok'      => true,
        'id'      => $savedId,
        'presets' => cs_presets_list($cid, $mode),
    ]);
    exit;
}

echo json_encode([
    'ok'      => true,
    'presets' => cs_presets_list($cid, $mode),
]);
