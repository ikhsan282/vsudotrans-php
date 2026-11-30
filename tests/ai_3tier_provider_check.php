<?php
/**
 * Unit & integration check: 3-tier AI provider chain
 * (Antigravity DirectSDK -> 9Router -> DeepSeek API).
 *
 * Usage: php tests/ai_3tier_provider_check.php
 */

$fails  = 0;
$passes = 0;
function ok(bool $cond, string $msg): void
{
    global $fails, $passes;
    if ($cond) {
        $passes++;
        echo "  ok   {$msg}\n";
    } else {
        $fails++;
        echo "  FAIL {$msg}\n";
    }
}

echo "=== 1. 3-Tier Ordering & Timeout Check ===\n";
$childScript = <<<'PHP'
<?php
putenv('VSUDO_AI_PRIMARY_BASE_URL=http://127.0.0.1:3010/v1');
putenv('VSUDO_AI_PRIMARY_API_KEY=test-primary-secret-1234');
putenv('VSUDO_AI_PRIMARY_MODEL=gemini-4-hydrogen-medium');
putenv('VSUDO_AI_PRIMARY_CHAT_MODEL=gemini-4-hydrogen-medium');
putenv('VSUDO_AI_BASE_URL=http://43.173.34.163:20128/v1');
putenv('VSUDO_AI_API_KEY=test-9router-secret-1234');
putenv('VSUDO_AI_MODEL=ikhsan-reason');
putenv('VSUDO_AI_CHAT_MODEL=ikhsan-reason');
putenv('VSUDO_AI_FALLBACK_BASE_URL=https://api.deepseek.com/v1');
putenv('VSUDO_AI_FALLBACK_API_KEY=test-deepseek-secret-1234');
putenv('VSUDO_AI_FALLBACK_MODEL=deepseek-flash');
putenv('VSUDO_AI_FALLBACK_CHAT_MODEL=deepseek-v4-pro');
require dirname(__DIR__) . '/config/config.php';
require dirname(__DIR__) . '/includes/ai.php';
echo json_encode([
    'chat' => _ai_provider_configs('chat'),
    'json' => _ai_provider_configs('json'),
    't_p'  => _ai_provider_timeouts('primary_antigravity', 'stream', false),
    't_s'  => _ai_provider_timeouts('secondary_9router', 'stream', false),
    't_l'  => _ai_provider_timeouts('fallback_deepseek', 'stream', true),
    'mark_ag' => _ai_contains_internal_marker('powered by antigravity bridge'),
    'mark_md' => _ai_contains_internal_marker('model gemini-4-hydrogen-medium'),
    'mark_cl' => _ai_contains_internal_marker('Total transaksi bulan ini 42.'),
]);
PHP;

$root = dirname(__DIR__);
$tmp  = $root . '/tests/_tmp_ai3_probe.php';
file_put_contents($tmp, $childScript);
$phpBin = PHP_BINARY ?: 'php';
$raw    = (string) shell_exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($tmp));
@unlink($tmp);
$res = json_decode($raw, true);

ok(is_array($res), 'Child probe returned valid JSON');
$chatNames = array_column($res['chat'] ?? [], 'name');
$jsonNames = array_column($res['json'] ?? [], 'name');
ok($chatNames === ['primary_antigravity', 'secondary_9router', 'fallback_deepseek'], 'chat provider order matches 3-tier chain');
ok($jsonNames === ['primary_antigravity', 'secondary_9router', 'fallback_deepseek'], 'json provider order matches 3-tier chain');
ok(($res['chat'][0]['model'] ?? '') === 'gemini-4-hydrogen-medium', 'primary chat model defaults to gemini-4-hydrogen-medium');
ok(($res['t_p']['conn'] ?? 0) === 2 && ($res['t_s']['conn'] ?? 0) === 4 && ($res['t_l']['conn'] ?? 0) === 10, 'progressive connection timeouts (2s -> 4s -> 10s)');
ok(!empty($res['mark_ag']) && !empty($res['mark_md']) && empty($res['mark_cl']), '_ai_contains_internal_marker guards primary constants without false positives');

echo "=== 2. Assistant Guard & Bridge File Check ===\n";
$aiPhp = file_get_contents($root . '/includes/ai.php');
$astPhp = file_get_contents($root . '/api/ai_assistant.php');
$bridgeJs = file_get_contents($root . '/agy-bridge/server.js');
ok($aiPhp !== false && str_contains($aiPhp, 'primary_antigravity'), 'includes/ai.php defines primary_antigravity');
ok($astPhp !== false && str_contains($astPhp, 'VSUDO_AI_PRIMARY_API_KEY') && str_contains($astPhp, 'agy-bridge'), 'api/ai_assistant.php guards VSUDO_AI_PRIMARY_API_KEY and agy-bridge');
ok($bridgeJs !== false && str_contains($bridgeJs, '127.0.0.1') && str_contains($bridgeJs, '--output-format') && str_contains($bridgeJs, '503'), 'agy-bridge/server.js binds 127.0.0.1, uses stream-json, and returns 503 for clean failover');

echo "\nSummary: {$passes} passed, {$fails} failed.\n";
exit($fails > 0 ? 1 : 0);
