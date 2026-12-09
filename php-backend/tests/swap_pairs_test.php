<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Swap pairs Switch refuses: the cron asks Switch to price each pair, customers are only offered pairs that
 * priced, and a pair comes back by itself once Switch prices it again. Against a mock Switch, over SQLite.
 * Run with: php tests/swap_pairs_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_swap_pairs_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
file_put_contents($tmp . '/data/.swap_schema_v1', 'test');
$mockState = $tmp . '/switch.json';
// Like Switch in December 2026: nothing from USDT on TRON, not Base USDC to Solana USDC, and BNB USDT to TRON fails.
$tronPairs = [];
foreach (['ethereum:usdt', 'ethereum:usdc', 'bsc:usdt', 'bsc:usdc', 'solana:usdt', 'solana:usdc', 'base:usdc', 'polygon:usdt', 'polygon:usdc', 'arbitrum:usdt', 'arbitrum:usdc', 'optimism:usdc', 'avalanche:usdc'] as $to) {
    $tronPairs[] = 'tron:usdt>' . $to;
}
file_put_contents($mockState, json_encode(['access' => 'open', 'refuse' => array_merge($tronPairs, ['base:usdc>solana:usdc']), 'fail' => ['bsc:usdt>tron:usdt']]));

$mockPort = random_int(20000, 30000);
$appPort = random_int(30001, 40000);
foreach ([
    'VELCRO_TEST_BASE' => $tmp,
    'SWITCH_MOCK_STATE' => $mockState,
    'SWITCH_BASE_URL' => "http://127.0.0.1:{$mockPort}",
    'SWITCH_SERVICE_KEY' => 'test',
    'ADMIN_PASSWORD' => 'correct-horse',
    'DEVELOPER_RECIPIENT' => '0x1111111111111111111111111111111111111111',
    'DEVELOPER_RECIPIENT_EVM' => '0x2222222222222222222222222222222222222222',
    'DEVELOPER_RECIPIENT_SVM' => '5aWo9RQk5Npp27hFdWGDgu25j6BAcKGjPiZkK3apArqj',
    'DEVELOPER_RECIPIENT_TRON' => 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE',
    'PAJ_API_KEY' => '',
    'HOSTFI_CLIENT_ID' => '',
    'MAILHIVE_API_KEY' => '',
] as $k => $v) {
    putenv("{$k}={$v}");
}

// The cron's check runs in this process, against the same files and SQLite database.
define('BASE_PATH', $tmp);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../router.php';
require_once __DIR__ . '/../routes/swap.php';

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE swaps (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, status TEXT, email TEXT, from_asset TEXT, to_asset TEXT, amount REAL,
    destination_amount REAL, fee_percent REAL, fee_developer REAL, rate REAL, deposit_address TEXT, wallet_address TEXT, refund_address TEXT, hash TEXT,
    explorer_url TEXT, meta TEXT, ip TEXT, receipt_sent_at TEXT, checked_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT, email TEXT, wallet_address TEXT, status TEXT, created_at TEXT)');
$pdo->sqliteCreateFunction('NOW', fn () => gmdate('Y-m-d H:i:s'), 0);
(new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);
$audits = static fn (string $action) => (int) $pdo->query('SELECT COUNT(*) FROM audit_logs WHERE action = ' . $pdo->quote($action))->fetchColumn();

$log = $tmp . '/server.log';
$serve = static fn (int $port, string $router) => proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
$mock = $serve($mockPort, __DIR__ . '/support/swap_access_mock.php');
$app = $serve($appPort, __DIR__ . '/support/swap_access_router.php');
foreach ([$mockPort, $appPort] as $port) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

function sp_call(int $port, string $method, string $path, ?array $body = null, string $auth = ''): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\n" . ($auth !== '' ? "Authorization: {$auth}\r\n" : ''),
        'content' => $body === null ? '' : json_encode($body),
        'ignore_errors' => true,
        'timeout' => 60,
    ]]);
    $raw = file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    preg_match('/\d{3}/', $http_response_header[0] ?? '', $m);
    return [(int) ($m[0] ?? 0), json_decode((string) $raw, true) ?? []];
}

$failed = 0;
function sp_check(bool $ok, string $msg): void
{
    global $failed;
    echo ($ok ? '✅' : '❌') . " {$msg}\n";
    $failed += $ok ? 0 : 1;
}
$switch = static function (array $changes) use ($mockState): void {
    $s = json_decode((string) file_get_contents($mockState), true);
    file_put_contents($mockState, json_encode(array_merge($s, $changes)));
};
$asked = static fn () => count(array_filter(explode("\n", (string) @file_get_contents($mockState . '.log'))));
$api = static fn (string $method, string $path, ?array $body = null, string $auth = '') => sp_call($GLOBALS['appPort'], $method, $path, $body, $auth);
$routes = static fn () => $api('GET', '/api/swap/config')[1]['data']['routes'] ?? [];
$offered = static fn (string $from, string $to) => in_array($to, $routes()[$from] ?? [], true);
// Makes a pair's last check look $seconds old, so the next run asks about it again.
$age = static function (string $pair, int $seconds) use ($tmp): void {
    $f = $tmp . '/data/swap_pairs.json';
    $d = json_decode((string) file_get_contents($f), true);
    $d[$pair]['checked'] = time() - $seconds;
    file_put_contents($f, json_encode($d));
};
$quote = static fn (string $from, string $to) => $api('POST', '/api/swap/quote', ['from_asset' => $from, 'to_asset' => $to, 'amount' => 50]);

try {
    [, $login] = $api('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $auth = 'Bearer ' . ($login['token'] ?? '');

    sp_check(swapProbePairs(500, 0) === 0 && $asked() === 0, 'with swaps off in the admin, the cron asks Switch about nothing');
    $api('POST', '/api/admin/swaps/settings', ['enabled' => true], $auth);

    [, $cfg] = $api('GET', '/api/swap/config');
    $d = $cfg['data'] ?? [];
    sp_check(($d['enabled'] ?? null) === true && count($d['routes'] ?? []) === 14 && count($d['routes']['tron:usdt'] ?? []) === 13,
        'before any pair is checked, every pair is offered');
    sp_check(($d['default'] ?? null) === ['from' => 'tron:usdt', 'to' => 'base:usdc'], 'and the form opens on USDT TRON to USDC Base');

    $n = swapProbePairs(12, 0);
    sp_check($n === 12 && count(swapPairsState()) === 12, 'one cron run asks Switch about 12 pairs');
    swapProbePairs(500, 0);
    sp_check(count(swapPairsState()) === 182, 'the rest are asked about on later runs: 182 pairs in all');

    sp_check(!isset($routes()['tron:usdt']), 'USDT on TRON, which Switch refuses to swap, is no longer offered to send');
    sp_check(!$offered('base:usdc', 'solana:usdc') && $offered('base:usdc', 'ethereum:usdc'), 'a single refused pair is left out, and the coin keeps its other pairs');
    sp_check(!$offered('bsc:usdt', 'tron:usdt'), 'a pair Switch fails on (error 500) the first time it is checked is left out too');
    sp_check($offered('ethereum:usdc', 'tron:usdt'), 'TRON can still be received where Switch prices it');
    [, $cfg] = $api('GET', '/api/swap/config');
    sp_check(($cfg['data']['default'] ?? null) === ['from' => 'bsc:usdt', 'to' => 'base:usdc'], 'the form opens on the first well-known pair that works instead');

    [$code] = $api('GET', '/api/admin/swaps');
    sp_check($code === 401, "the admin's pair list needs the admin login");
    [, $adm] = $api('GET', '/api/admin/swaps', null, $auth);
    $p = $adm['pairs'] ?? [];
    $reasons = array_column($p['refused'] ?? [], 'reason');
    sp_check(($p['total'] ?? 0) === 182 && ($p['working'] ?? 0) === 167 && count($p['refused'] ?? []) === 15 && ($p['unchecked'] ?? -1) === 0,
        'the admin sees 167 of 182 pairs working and 15 refused');
    sp_check(in_array('Swap corridor not supported', $reasons, true) && ($p['refused'][0]['from'] ?? '') !== '' && !str_contains((string) ($p['refused'][0]['from'] ?? ''), ':'),
        "with Switch's reason and readable names, to send to Switch");

    $before = $asked();
    sp_check(swapProbePairs(500, 0) === 0 && $asked() === $before, 'right after a full check, nothing is due');

    // Switch fixes a pair: it comes back on the next check of refused pairs (every 2 hours).
    $switch(['refuse' => $tronPairs]);
    $age('base:usdc>solana:usdc', 2 * 3600 + 1);
    swapProbePairs(500, 0);
    sp_check($asked() === $before + 1 && $offered('base:usdc', 'solana:usdc'), 'a pair Switch prices again comes back by itself (refused pairs are rechecked every 2 hours)');
    sp_check($audits('SWAP_PAIR_WORKS') === 1, 'and the audit log says so');

    // One hiccup on a working pair doesn't hide it; two in a row do.
    $switch(['fail' => ['bsc:usdt>tron:usdt', 'ethereum:usdc>base:usdc']]);
    $age('ethereum:usdc>base:usdc', 6 * 3600 + 1);
    swapProbePairs(500, 0);
    sp_check($offered('ethereum:usdc', 'base:usdc'), 'one Switch error on a working pair does not hide it');
    $age('ethereum:usdc>base:usdc', 6 * 3600 + 1);
    swapProbePairs(500, 0);
    sp_check(!$offered('ethereum:usdc', 'base:usdc') && $audits('SWAP_PAIR_REFUSED') === 1, 'a second error in a row does, and the audit log says so');

    // Customers' own quotes update the list straight away.
    $switch(['refuse' => array_values(array_diff($tronPairs, ['tron:usdt>base:usdc'])), 'fail' => []]);
    [$code, $q] = $quote('tron:usdt', 'base:usdc');
    sp_check($code === 200 && ($q['data']['receive'] ?? 0) > 0 && $offered('tron:usdt', 'base:usdc'), 'a refused pair that prices for a customer is offered again at once');
    $switch(['refuse' => array_merge($tronPairs, ['polygon:usdc>base:usdc'])]);
    [$code, $q] = $quote('polygon:usdc', 'base:usdc');
    sp_check($code === 502 && str_contains((string) ($q['message'] ?? ''), "can't be swapped") && !str_contains(strtolower((string) ($q['message'] ?? '')), 'corridor'),
        "a pair Switch refuses a customer gets our words, not Switch's");
    sp_check(!$offered('polygon:usdc', 'base:usdc'), 'and it drops out of the list at once');

    // A Switch outage tells us nothing: no pair is hidden for it.
    proc_terminate($mock);
    usleep(300000);
    $age('solana:usdt>solana:usdc', 6 * 3600 + 1);
    swapProbePairs(500, 0);
    sp_check($offered('solana:usdt', 'solana:usdc'), 'when Switch does not answer at all, nothing is hidden');
    $mock = $serve($mockPort, __DIR__ . '/support/swap_access_mock.php');
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mockPort); $i++) {
        usleep(100000);
    }

    // Every pair refused: the tab says coming soon rather than offering nothing.
    $all = [];
    foreach (swapAllPairs() as [$from, $to]) {
        $all[swapPairKey($from, $to)] = ['ok' => false, 'checked' => time(), 'reason' => 'Swap corridor not supported', 'fails' => 1];
    }
    file_put_contents($tmp . '/data/swap_pairs.json', json_encode($all));
    [, $cfg] = $api('GET', '/api/swap/config');
    sp_check(($cfg['data']['enabled'] ?? null) === false && ($cfg['data']['coming_soon'] ?? null) === true
        && array_key_exists('default', $cfg['data'] ?? []) && $cfg['data']['default'] === null && ($cfg['data']['routes'] ?? null) === [],
        'if Switch refuses every pair, customers see swaps as coming soon');

    $switch(['access' => 'closed']);
    $age('tron:usdt>base:usdc', 2 * 3600 + 1);
    $before = $asked();
    swapProbePairs(500, 0);
    sp_check(swapAccess()['ok'] === false && $asked() === $before + 1, 'if Switch closes swaps on our key, the check stops at the first refusal');
    $before = $asked();
    sp_check(swapProbePairs(500, 0) === 0 && $asked() === $before, 'and pairs are not checked while swaps are closed');
} finally {
    $pdo = null;
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, null);
    foreach ([$mock, $app] as $p) {
        proc_terminate($p);
    }
    usleep(200000);
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/data/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    @rmdir($tmp . '/data');
    @rmdir($tmp);
}

echo $failed ? "{$failed} swap pair checks failed.\n" : "All swap pair checks passed.\n";
exit($failed ? 1 : 0);
