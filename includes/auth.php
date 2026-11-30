<?php
/**
 * Autentikasi, RBAC, dan tenant scoping (multi-company).
 *
 * Model:
 *  - users.company_id  = perusahaan aktif user (NULL = lintas perusahaan, hanya Super Admin)
 *  - user_companies    = daftar perusahaan yang boleh diakses user
 *  - role_permissions  = izin dasar dari role; user_permissions = tambahan per user
 */

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function auth_check(): void
{
    if (empty($_SESSION['user_id'])) {
        remember_try_auto_login();
    }
    if (empty($_SESSION['user_id'])) {
        redirect('pages/auth/login.php');
    }
}

function require_login(): void
{
    auth_check();
}

function is_super_admin(): bool
{
    return ($_SESSION['role_name'] ?? '') === 'Super Admin';
}

/** Perusahaan aktif user saat ini; NULL = lintas perusahaan (Super Admin). */
function active_company_id(): ?int
{
    $id = $_SESSION['company_id'] ?? null;
    return $id === null ? null : (int) $id;
}

/** Label perusahaan aktif user saat ini (Kode - Nama). */
function active_company_name(): string
{
    $cid = active_company_id();
    if ($cid === null) {
        return 'Semua Perusahaan';
    }
    $comps = accessible_companies();
    foreach ($comps as $c) {
        if ((int) $c['id'] === $cid) {
            return (!empty($c['code']) ? $c['code'] . ' - ' : '') . ($c['name'] ?? '');
        }
    }
    return '';
}

/** Izin user: dari role + override per user. Super Admin selalu lolos. */
function can(string $permission): bool
{
    if (is_super_admin()) {
        return true;
    }
    return in_array($permission, $_SESSION['permissions'] ?? [], true);
}

function require_permission(string $permission): void
{
    auth_check();
    if (!can($permission)) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
}

/**
 * Pastikan record milik perusahaan aktif. Dipanggil sebelum membaca/mengubah
 * satu baris (detail, edit, delete). Super Admin melewati pengecekan.
 */
function assert_company_access(?int $record_company_id): void
{
    if (is_super_admin()) {
        return;
    }
    if ($record_company_id === null || $record_company_id !== active_company_id()) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
}

/** Klausa WHERE untuk scoping list. Mengembalikan [sql, types, params]. */
function company_scope(string $column = 'company_id'): array
{
    if (is_super_admin()) {
        return ['1=1', '', []];
    }
    $cid = active_company_id();
    if ($cid === null) {
        return ['1=0', '', []]; // user tanpa perusahaan: tidak melihat apa pun
    }
    return ["{$column} = ?", 'i', [$cid]];
}

function _establish_user_session(array $user): void
{
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    $_SESSION['user_id']     = (int) $user['id'];
    $_SESSION['username']    = $user['username'];
    $_SESSION['user']        = ['id' => (int) $user['id'], 'name' => $user['full_name']];
    $_SESSION['role_name']   = $user['role_name'];
    $_SESSION['company_id']  = $user['company_id'] !== null ? (int) $user['company_id'] : null;
    $_SESSION['permissions'] = load_permissions((int) $user['id'], $user['role_name']);
    $_SESSION['csrf_token']  = bin2hex(random_bytes(32));

    db()->query('UPDATE users SET last_login = NOW() WHERE id = ' . (int) $user['id']);
}

/**
 * Login: cek throttle, verifikasi password, muat izin & perusahaan ke session.
 * Mengembalikan null jika berhasil, atau pesan error.
 */
function login_user(string $username, string $password, bool $remember = false): ?string
{
    $username = strtolower(trim($username));
    $username = substr($username, 0, 100);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    if (login_is_locked($ip, $username)) {
        return 'Terlalu banyak percobaan gagal. Coba lagi beberapa menit lagi.';
    }

    $db = db();
    $stmt = $db->prepare('SELECT u.id, u.username, u.password, u.full_name, u.is_active, u.company_id, r.name AS role_name
                          FROM users u JOIN roles r ON r.id = u.role_id WHERE u.username = ? LIMIT 1');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user || !password_verify($password, $user['password']) || !$user['is_active']) {
        record_login_attempt($ip, $username, false);
        return 'Username atau password salah.';
    }

    record_login_attempt($ip, $username, true);
    clear_login_attempts($ip, $username);

    _establish_user_session($user);
    if ($remember) {
        remember_issue_token((int) $user['id']);
    } else {
        remember_clear_current_token();
    }

    audit('login', 'Login berhasil');
    return null;
}

function logout_user(): void
{
    audit('logout', 'Logout');
    remember_clear_current_token();
    $_SESSION = [];
    if (ini_get('session.use_cookies') && PHP_SAPI !== 'cli' && !headers_sent()) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

// ---------------------------------------------------------------------
// Ingat Saya (Remember Me): Selector + Hashed Validator (OWASP)
// ---------------------------------------------------------------------

function remember_is_https(): bool
{
    if (($_SERVER['HTTPS'] ?? '') === 'on') {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function remember_ensure_schema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    db()->query("CREATE TABLE IF NOT EXISTS `user_remember_tokens` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `user_id` INT(11) NOT NULL,
        `selector` CHAR(16) NOT NULL,
        `validator_hash` CHAR(64) NOT NULL,
        `user_agent` VARCHAR(255) DEFAULT NULL,
        `expires_at` DATETIME NOT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `last_used_at` DATETIME DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_urt_selector` (`selector`),
        KEY `ix_urt_user` (`user_id`),
        KEY `ix_urt_expires` (`expires_at`),
        CONSTRAINT `fk_urt_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function remember_set_cookie(string $value, int $expires): void
{
    $name = defined('REMEMBER_COOKIE_NAME') ? REMEMBER_COOKIE_NAME : 'vst_remember';
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie($name, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => remember_is_https(),
        ]);
    }
    if ($value === '') {
        unset($_COOKIE[$name]);
    } else {
        $_COOKIE[$name] = $value;
    }
}

function remember_issue_token(int $user_id): string
{
    remember_ensure_schema();
    $db        = db();
    $selector  = bin2hex(random_bytes(8));  // 16 hex
    $validator = bin2hex(random_bytes(32)); // 64 hex
    $hash      = hash('sha256', $validator);
    $ua        = mb_substr(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255);
    $lifetime  = defined('REMEMBER_LIFETIME') ? (int) REMEMBER_LIFETIME : 2592000;
    $expiresTs = time() + $lifetime;
    $expiresAt = date('Y-m-d H:i:s', $expiresTs);

    $db->query('DELETE FROM user_remember_tokens WHERE expires_at < NOW()');
    $st = $db->prepare('INSERT INTO user_remember_tokens (user_id, selector, validator_hash, user_agent, expires_at) VALUES (?, ?, ?, ?, ?)');
    $st->bind_param('issss', $user_id, $selector, $hash, $ua, $expiresAt);
    $st->execute();
    $st->close();

    $token = $selector . ':' . $validator;
    remember_set_cookie($token, $expiresTs);
    return $token;
}

function remember_clear_current_token(): void
{
    $name = defined('REMEMBER_COOKIE_NAME') ? REMEMBER_COOKIE_NAME : 'vst_remember';
    $raw  = (string) ($_COOKIE[$name] ?? '');
    if ($raw !== '' && str_contains($raw, ':')) {
        [$selector] = explode(':', $raw, 2);
        if (preg_match('/^[a-f0-9]{16}$/', $selector)) {
            remember_ensure_schema();
            $st = db()->prepare('DELETE FROM user_remember_tokens WHERE selector = ?');
            $st->bind_param('s', $selector);
            $st->execute();
            $st->close();
        }
    }
    remember_set_cookie('', time() - 3600);
}

function remember_revoke_all_for_user(int $user_id): void
{
    if ($user_id <= 0) {
        return;
    }
    remember_ensure_schema();
    $st = db()->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?');
    $st->bind_param('i', $user_id);
    $st->execute();
    $st->close();
}

function remember_try_auto_login(): bool
{
    if (!empty($_SESSION['user_id'])) {
        return true;
    }
    $name = defined('REMEMBER_COOKIE_NAME') ? REMEMBER_COOKIE_NAME : 'vst_remember';
    $raw  = (string) ($_COOKIE[$name] ?? '');
    if ($raw === '' || !str_contains($raw, ':')) {
        return false;
    }
    [$selector, $validator] = explode(':', $raw, 2);
    if (!preg_match('/^[a-f0-9]{16}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        remember_set_cookie('', time() - 3600);
        return false;
    }

    remember_ensure_schema();
    $db = db();
    $st = $db->prepare('SELECT t.id AS token_id, t.user_id, t.validator_hash, t.expires_at,
                               u.id, u.username, u.full_name, u.is_active, u.company_id, r.name AS role_name
                          FROM user_remember_tokens t
                          JOIN users u ON u.id = t.user_id
                          JOIN roles r ON r.id = u.role_id
                         WHERE t.selector = ?
                         LIMIT 1');
    $st->bind_param('s', $selector);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$row || strtotime((string) $row['expires_at']) <= time() || empty($row['is_active'])) {
        $stDel = $db->prepare('DELETE FROM user_remember_tokens WHERE selector = ?');
        $stDel->bind_param('s', $selector);
        $stDel->execute();
        $stDel->close();
        remember_set_cookie('', time() - 3600);
        return false;
    }

    if (!hash_equals((string) $row['validator_hash'], hash('sha256', $validator))) {
        $stDel = $db->prepare('DELETE FROM user_remember_tokens WHERE selector = ?');
        $stDel->bind_param('s', $selector);
        $stDel->execute();
        $stDel->close();
        remember_set_cookie('', time() - 3600);
        return false;
    }

    // Token valid -> rotasi (hapus token lama, buat session, terbitkan token baru)
    $stDel = $db->prepare('DELETE FROM user_remember_tokens WHERE id = ?');
    $tokenId = (int) $row['token_id'];
    $stDel->bind_param('i', $tokenId);
    $stDel->execute();
    $stDel->close();

    _establish_user_session($row);
    remember_issue_token((int) $row['user_id']);
    audit('login', 'Login otomatis (Ingat saya)');
    return true;
}

/** Izin = izin role + override user. */
function load_permissions(int $user_id, string $role_name): array
{
    $db = db();
    $stmt = $db->prepare('SELECT p.name FROM permissions p
        JOIN role_permissions rp ON rp.permission_id = p.id
        JOIN roles r ON r.id = rp.role_id
        WHERE r.name = ?
        UNION
        SELECT p.name FROM permissions p
        JOIN user_permissions up ON up.permission_id = p.id
        WHERE up.user_id = ?');
    $stmt->bind_param('si', $role_name, $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return array_column($rows, 'name');
}

/** Ganti perusahaan aktif; hanya boleh ke perusahaan yang ada di user_companies. */
function switch_company(int $company_id): bool
{
    if (is_super_admin()) {
        $_SESSION['company_id'] = $company_id;
        return true;
    }
    $stmt = db()->prepare('SELECT 1 FROM user_companies WHERE user_id = ? AND company_id = ?');
    $uid = (int) $_SESSION['user_id'];
    $stmt->bind_param('ii', $uid, $company_id);
    $stmt->execute();
    $ok = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($ok) {
        $_SESSION['company_id'] = $company_id;
    }
    return $ok;
}

/** Perusahaan yang boleh dipilih user (untuk dropdown switcher), di-cache per request/sesi. */
function accessible_companies(bool $force_refresh = false): array
{
    static $req_cache = [];
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    $is_sa = is_super_admin() ? 1 : 0;
    $cache_key = "{$is_sa}:{$uid}";

    if (!$force_refresh && isset($req_cache[$cache_key])) {
        return $req_cache[$cache_key];
    }

    if ($is_sa) {
        $rows = db()->query('SELECT id, code, name, logo FROM companies WHERE is_active = 1 ORDER BY name')->fetch_all(MYSQLI_ASSOC);
    } else {
        $stmt = db()->prepare('SELECT c.id, c.code, c.name, c.logo FROM companies c
            JOIN user_companies uc ON uc.company_id = c.id WHERE uc.user_id = ? AND c.is_active = 1 ORDER BY c.name');
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }

    $req_cache[$cache_key] = $rows;
    return $rows;
}

// ---------------------------------------------------------------------
// Login throttling (per akun + per IP), berbasis waktu MySQL
// ---------------------------------------------------------------------

function login_is_locked(string $ip, string $username): bool
{
    $stmt = db()->prepare('SELECT
        (SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND username = ? AND is_success = 0
            AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)) AS per_account,
        (SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND is_success = 0
            AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)) AS per_ip');
    $window = LOGIN_LOCKOUT_TIME;
    $stmt->bind_param('ssisi', $ip, $username, $window, $ip, $window);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row['per_account'] >= LOGIN_MAX_ATTEMPTS || $row['per_ip'] >= LOGIN_MAX_IP_ATTEMPTS;
}

function record_login_attempt(string $ip, string $username, bool $success): void
{
    $flag = $success ? 1 : 0;
    $stmt = db()->prepare('INSERT INTO login_attempts (ip_address, username, is_success) VALUES (?, ?, ?)');
    $stmt->bind_param('ssi', $ip, $username, $flag);
    $stmt->execute();
    $stmt->close();
    // Auto-purge riwayat login_attempts > 7 hari (menggunakan index ix_attempt_cleanup)
    if (!$success || random_int(1, 10) === 1) {
        db()->query('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
    }
}

function clear_login_attempts(string $ip, string $username): void
{
    $stmt = db()->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND username = ?');
    $stmt->bind_param('ss', $ip, $username);
    $stmt->execute();
    $stmt->close();
}
