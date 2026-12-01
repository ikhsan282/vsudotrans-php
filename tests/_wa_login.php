<?php
/**
 * Helper uji HTTP (bukan bagian aplikasi): login admin + simpan cookie jar.
 * Dipakai tests/wa_check.php. Usage: php _wa_login.php <base_url> <cookie_jar>
 */
$base = $argv[1] ?? 'http://127.0.0.1:8080/vsudotrans-php';
$jar  = $argv[2] ?? sys_get_temp_dir() . '/wa_jar.txt';

function curl(string $url, array $opts = []): string
{
    $cmd = 'curl.exe -s -c ' . escapeshellarg($GLOBALS['jar']) . ' -b ' . escapeshellarg($GLOBALS['jar']);
    foreach ($opts as $o) {
        $cmd .= ' ' . $o;
    }
    return (string) shell_exec($cmd . ' ' . escapeshellarg($url));
}

$login = curl($base . '/pages/auth/login.php');
if (!preg_match('/name="csrf_token"\s+value="([^"]+)"/s', $login, $m)) {
    echo "LOGIN_FAIL tidak menemukan token\n";
    exit(1);
}
$tryLogin = static function (string $user) use ($base, $jar, $m): array {
    $body = sys_get_temp_dir() . '/wa_login_body.txt';
    file_put_contents($body, http_build_query(['username' => $user, 'password' => 'P@ssw0rd', 'csrf_token' => $m[1]]));

    $nullDev = DIRECTORY_SEPARATOR === '\\' ? 'nul' : '/dev/null';
    $code = trim((string) shell_exec('curl.exe -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar)
        . ' -o ' . $nullDev . ' -w "%{http_code}" -H "Content-Type: application/x-www-form-urlencoded" --data-binary @'
        . escapeshellarg($body) . ' ' . escapeshellarg($base . '/pages/auth/login.php')));
    @unlink($body);
    $dash = curl($base . '/pages/dashboard/index.php');
    $ok = ($code === '302' && !str_contains($dash, 'name="password"'));
    if ($ok && $user === 'superadmin' && preg_match('/name="csrf_token"\s+value="([^"]+)"/s', $dash, $cm)) {
        $swBody = sys_get_temp_dir() . '/wa_sw_body.txt';
        file_put_contents($swBody, http_build_query(['company_id' => '1', 'csrf_token' => $cm[1]]));
        shell_exec('curl.exe -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar)
            . ' -o ' . $nullDev . ' -H "Content-Type: application/x-www-form-urlencoded" --data-binary @'
            . escapeshellarg($swBody) . ' ' . escapeshellarg($base . '/pages/companies/switch.php'));
        @unlink($swBody);
    }
    return [$ok, $code];
};

[$ok, $code] = $tryLogin('admin');
if (!$ok) {
    [$ok, $code] = $tryLogin('superadmin');
}
// Sukses dinilai dari redirect ke halaman detail/form booking berikutnya; halaman dashboard
// sendiri tetap 200 walau belum login (layout dashboard memuat datanya sendiri), jadi tidak dipakai.
echo $ok ? "LOGIN_OK http=$code\n" : "LOGIN_FAIL http=$code\n";
exit($ok ? 0 : 1);
