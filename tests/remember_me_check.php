<?php
/**
 * Self-check fitur Ingat Saya (Remember Me) pada login.
 * Menguji pembuatan skema `user_remember_tokens`, penerbitan token selector+validator,
 * validasi hash SHA-256, auto-login + rotasi token, penolakan validator palsu, dan revoke.
 */
require_once __DIR__ . '/../config/config.php';

$fail = 0;
function rm_ok(bool $cond, string $label): void
{
    global $fail;
    echo ($cond ? "  OK   " : "  FAIL ") . $label . PHP_EOL;
    if (!$cond) {
        $fail++;
    }
}

$db = db();
remember_ensure_schema();

$tblRes = $db->query("SHOW TABLES LIKE 'user_remember_tokens'");
rm_ok($tblRes && $tblRes->num_rows > 0, 'tabel user_remember_tokens tersedia');

$userRow = $db->query("SELECT id, username FROM users WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetch_assoc();
if (!$userRow) {
    fwrite(STDERR, "Tidak ada user aktif untuk pengujian.\n");
    exit(1);
}
$uid = (int) $userRow['id'];
$cookieName = defined('REMEMBER_COOKIE_NAME') ? REMEMBER_COOKIE_NAME : 'vst_remember';

try {
    // 1. Issue token
    $raw1 = remember_issue_token($uid);
    rm_ok((bool) preg_match('/^[a-f0-9]{16}:[a-f0-9]{64}$/', $raw1), 'token memiliki format selector(16):validator(64) hex');
    [$sel1, $val1] = explode(':', $raw1, 2);
    rm_ok(($_COOKIE[$cookieName] ?? '') === $raw1, 'cookie diset di $_COOKIE');

    $st = $db->prepare('SELECT selector, validator_hash FROM user_remember_tokens WHERE selector = ? LIMIT 1');
    $st->bind_param('s', $sel1);
    $st->execute();
    $row1 = $st->get_result()->fetch_assoc();
    $st->close();

    rm_ok($row1 !== null && $row1['validator_hash'] !== $val1 && hash_equals($row1['validator_hash'], hash('sha256', $val1)),
        'database menyimpan SHA-256 validator_hash, bukan plaintext validator');

    // 2. Simulasikan sesi kosong lalu auto-login
    $_SESSION = [];
    $_COOKIE[$cookieName] = $raw1;
    $autoOk = remember_try_auto_login();
    rm_ok($autoOk === true && (int) ($_SESSION['user_id'] ?? 0) === $uid, 'remember_try_auto_login() memulihkan sesi user');

    // 3. Verifikasi rotasi token
    $raw2 = (string) ($_COOKIE[$cookieName] ?? '');
    rm_ok($raw2 !== '' && $raw2 !== $raw1, 'token dirotasi setelah auto-login');
    [$sel2, $val2] = explode(':', $raw2, 2);

    $stOld = $db->prepare('SELECT COUNT(*) FROM user_remember_tokens WHERE selector = ?');
    $stOld->bind_param('s', $sel1);
    $stOld->execute();
    $oldCnt = (int) $stOld->get_result()->fetch_row()[0];
    $stOld->close();
    rm_ok($oldCnt === 0, 'selector lama dihapus saat rotasi token');

    // 4. Penolakan validator palsu + hapus token dicurigai
    $_SESSION = [];
    $_COOKIE[$cookieName] = $sel2 . ':' . str_repeat('0', 64);
    $tamperOk = remember_try_auto_login();
    rm_ok($tamperOk === false && empty($_SESSION['user_id']) && !isset($_COOKIE[$cookieName]),
        'validator palsu ditolak dan cookie dihapus');

    $stNew = $db->prepare('SELECT COUNT(*) FROM user_remember_tokens WHERE selector = ?');
    $stNew->bind_param('s', $sel2);
    $stNew->execute();
    $newCnt = (int) $stNew->get_result()->fetch_row()[0];
    $stNew->close();
    rm_ok($newCnt === 0, 'selector dibatalkan di DB saat validator tidak cocok');

    // 5. Revoke semua token user
    remember_issue_token($uid);
    remember_revoke_all_for_user($uid);
    $stAll = $db->prepare('SELECT COUNT(*) FROM user_remember_tokens WHERE user_id = ?');
    $stAll->bind_param('i', $uid);
    $stAll->execute();
    $allCnt = (int) $stAll->get_result()->fetch_row()[0];
    $stAll->close();
    rm_ok($allCnt === 0, 'remember_revoke_all_for_user() menghapus seluruh token user');
} finally {
    unset($_COOKIE[$cookieName]);
    $_SESSION = [];
    $stClean = $db->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?');
    $stClean->bind_param('i', $uid);
    $stClean->execute();
    $stClean->close();
}

echo $fail === 0 ? "\nSemua test Ingat Saya lolos.\n" : "\n{$fail} kasus GAGAL.\n";
exit($fail === 0 ? 0 : 1);
