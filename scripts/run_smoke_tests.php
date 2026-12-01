<?php
/**
 * Runner Smoke Test Terpadu VSudoTrans (PHP Lint + Suite Uji Inti PHP + Unit Test Node WA Gateway).
 * Usage: C:\xampp\php\php.exe scripts/run_smoke_tests.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

$root = dirname(__DIR__);
$php  = PHP_BINARY;

$lintTargets = [
    'includes/functions.php',
    'includes/ai.php',
    'includes/booking_ai_parse.php',
    'includes/ai_panel.php',
    'includes/wa_omni.php',
    'includes/daily_digest_service.php',
    'api/wa/ai_extract.php',
    'pages/dashboard/index.php',
    'pages/dashboard/_ops.php',
    'pages/reports/_query.php',
    'pages/reports/bookings.php',
    'pages/wa/inbox.php',
    'pages/wa/sessions.php',
    'scripts/wa_disconnect_watchdog.php',
    'scripts/daily_digest.php',
];

echo "=== 1. PHP SYNTAX LINT ===\n";
$lintFails = 0;
foreach ($lintTargets as $rel) {
    $full = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    $cmd  = escapeshellarg($php) . ' -l ' . escapeshellarg($full) . ' 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0) {
        $lintFails++;
        echo "  [FAIL] {$rel}: " . implode(' | ', $out) . "\n";
    } else {
        echo "  [PASS] {$rel}\n";
    }
    $out = [];
}

$suites = [
    'ai_3tier_provider_check.php',
    'booking_ai_parse_check.php',
    'ops_hardening_check.php',
    'wa_omnichannel_check.php',
    'wa_check.php',
    'booking_cancel_cash_sync_check.php',
    'reports_audit_check.php',
    'reports_check.php',
    'reports_finance_check.php',
    'reports_operations_check.php',
    'dispatch_report_check.php',
    'paket3_commission_lock_check.php',
    'tour_module_check.php',
    'finance_points_123_check.php',
    'incomes_check.php',
    'calendar_check.php',
];

echo "\n=== 2. PHP INTEGRATION SUITES ===\n";
$results = [];
$failCount = $lintFails;

foreach ($suites as $script) {
    $path = $root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . $script;
    $t0   = microtime(true);
    $cmd  = escapeshellarg($php) . ' ' . escapeshellarg($path) . ' 2>&1';
    exec($cmd, $lines, $code);
    $sec  = round(microtime(true) - $t0, 2);
    $ok   = ($code === 0);
    if (!$ok) {
        $failCount++;
    }
    $tail = trim((string) (end($lines) ?: ''));
    $results[] = [
        'name' => $script,
        'ok'   => $ok,
        'sec'  => $sec,
        'tail' => $tail,
        'log'  => implode("\n", array_slice($lines, -20)),
    ];
    echo sprintf("  [%s] %-36s (%5.2fs) %s\n", $ok ? 'PASS' : 'FAIL', $script, $sec, $tail);
    if (!$ok) {
        echo "    --- tail output ---\n    " . str_replace("\n", "\n    ", $results[count($results) - 1]['log']) . "\n";
    }
    $lines = [];
}

echo "\n=== 3. NODE WA GATEWAY CHECK & TESTS ===\n";
$gwDir = $root . DIRECTORY_SEPARATOR . 'wa-gateway';
$nodeOk = false;
$t0 = microtime(true);
exec('cd /d ' . escapeshellarg($gwDir) . ' && npm run check && npm test 2>&1', $nodeOut, $nodeCode);
if ($nodeCode !== 0 && DIRECTORY_SEPARATOR !== '\\') {
    $nodeOut = [];
    exec('cd ' . escapeshellarg($gwDir) . ' && npm run check && npm test 2>&1', $nodeOut, $nodeCode);
}
$sec = round(microtime(true) - $t0, 2);
$nodeOk = ($nodeCode === 0);
if (!$nodeOk) {
    $failCount++;
}
echo sprintf("  [%s] %-36s (%5.2fs)\n", $nodeOk ? 'PASS' : 'FAIL', 'wa-gateway (npm check + test)', $sec);
if (!$nodeOk) {
    echo "    " . implode("\n    ", array_slice($nodeOut, -20)) . "\n";
}

echo "\n=== SUMMARY ===\n";
$totalSuites = count($suites) + 1;
$passedSuites = ($nodeOk ? 1 : 0) + count(array_filter($results, static fn($r) => $r['ok']));
echo "Lint failures : {$lintFails}\n";
echo "Suites passed : {$passedSuites}/{$totalSuites}\n";

exit($failCount > 0 ? 1 : 0);
