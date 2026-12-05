<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Swaps before Switch has enabled them on our access key: customers see "coming soon", nothing reaches
 * Switch on their behalf, the cron asks again every 30 minutes, and swaps open by themselves once it says yes.
 * Against a mock Switch, over SQLite. Run with: php tests/swap_access_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_swap_access_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
file_put_contents($tmp . '/data/.swap_schema_v1', 'test');
$mockState = $tmp . '/switch.json';
file_put_contents($mockState, '{"access":"closed"}');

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

function sa_call(int $port, string $method, string $path, ?array $body = null, string $auth = ''): array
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
function sa_check(bool $ok, string $msg): void
{
    global $failed;
    echo ($ok ? '✅' : '❌') . " {$msg}\n";
    $failed += $ok ? 0 : 1;
}
$switch = static fn (array $s) => sa_call($GLOBALS['mockPort'], 'POST', '/__test/set', $s);
$asked = static fn () => (int) (sa_call($GLOBALS['mockPort'], 'GET', '/__test/count')[1]['count'] ?? -1);
$api = static fn (string $method, string $path, ?array $body = null, string $auth = '') => sa_call($GLOBALS['appPort'], $method, $path, $body, $auth);
$ageCheck = static function (int $seconds) use ($tmp): void {
    $f = $tmp . '/data/.swap_access.json';
    $d = json_decode((string) file_get_contents($f), true);
    $d['checked'] = time() - $seconds;
    file_put_contents($f, json_encode($d));
};
$quote = ['from_asset' => 'ethereum:usdc', 'to_asset' => 'bsc:usdc', 'amount' => 1000];

try {
    [, $login] = $api('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $auth = 'Bearer ' . ($login['token'] ?? '');
    $api('POST', '/api/admin/swaps/settings', ['enabled' => true], $auth);

    [, $cfg] = $api('GET', '/api/swap/config');
    sa_check(($cfg['data']['enabled'] ?? null) === true && ($cfg['data']['coming_soon'] ?? null) === false, 'before Switch has said anything, swaps are offered as normal');

    [$code, $q] = $api('POST', '/api/swap/quote', $quote);
    sa_check($code === 403 && ($q['coming_soon'] ?? false) === true, 'when Switch refuses our key, the customer is told swaps are coming soon');
    sa_check(!str_contains(strtolower((string) ($q['message'] ?? '')), 'switch') && !str_contains(strtolower((string) ($q['message'] ?? '')), 'access key'), "the customer never sees Switch's wording");
    sa_check($audits('SWAP_QUOTE_FAILED') === 1 && $audits('SWAP_ACCESS_CLOSED') === 1, "Switch's answer is kept in the audit log");

    [, $cfg] = $api('GET', '/api/swap/config');
    sa_check(($cfg['data']['enabled'] ?? null) === false && ($cfg['data']['coming_soon'] ?? null) === true, 'the Swap tab then shows coming soon');

    $before = $asked();
    [$code, $q] = $api('POST', '/api/swap/quote', $quote);
    [$code2, $s] = $api('POST', '/api/swap/initiate', $quote + ['wallet_address' => '0x3333333333333333333333333333333333333333', 'email' => 'customer@example.com']);
    sa_check($code === 403 && $code2 === 403 && ($s['coming_soon'] ?? false) === true, 'quotes and new swaps are turned away while it is coming soon');
    sa_check($asked() === $before, 'and nothing is sent to Switch for them');
    sa_check((int) $pdo->query('SELECT COUNT(*) FROM swaps')->fetchColumn() === 0, 'no swap is recorded');

    swapPollOpen();
    sa_check($asked() === $before, 'the cron does not ask Switch again within 30 minutes');

    $ageCheck(1801);
    swapPollOpen();
    sa_check($asked() === $before + 1 && swapAccess()['ok'] === false, 'after 30 minutes the cron asks once more, and it is still coming soon');
    sa_check(time() - swapAccess()['checked'] < 5, 'the next check is 30 minutes from that one');

    [$code] = $api('GET', '/api/admin/swaps');
    sa_check($code === 401, "the admin's view needs the admin login");
    [, $adm] = $api('GET', '/api/admin/swaps', null, $auth);
    sa_check(($adm['switch_access']['state'] ?? '') === 'closed' && str_contains((string) ($adm['switch_access']['reason'] ?? ''), 'not enabled for SWAP'), "the admin sees that Switch hasn't enabled swaps, and Switch's words");

    $switch(['access' => 'open']);
    [$code] = $api('POST', '/api/admin/swaps/check-access');
    sa_check($code === 401, '"Check now" needs the admin login');
    [, $chk] = $api('POST', '/api/admin/swaps/check-access', [], $auth);
    sa_check(($chk['switch_access']['state'] ?? '') === 'open' && $audits('SWAP_ACCESS_OPEN') === 1, '"Check now" finds that Switch has opened swaps');
    [, $cfg] = $api('GET', '/api/swap/config');
    [$code, $q] = $api('POST', '/api/swap/quote', $quote);
    sa_check(($cfg['data']['enabled'] ?? null) === true && $code === 200 && ($q['data']['receive'] ?? 0) > 0, 'swaps are then live and priced again');

    // Switch closes it again, then the cron finds it open by itself.
    $switch(['access' => 'closed']);
    $api('POST', '/api/swap/quote', $quote);
    sa_check(swapAccess()['ok'] === false, 'a later refusal puts swaps back to coming soon');
    $switch(['access' => 'open']);
    $ageCheck(1801);
    swapPollOpen();
    [, $cfg] = $api('GET', '/api/swap/config');
    sa_check(swapAccess()['ok'] === true && ($cfg['data']['enabled'] ?? null) === true, 'the cron opens swaps by itself once Switch says yes');

    // A refusal about the pair or amount means the key itself is allowed.
    $switch(['access' => 'closed']);
    $api('POST', '/api/swap/quote', $quote);
    $switch(['access' => 'pair_error']);
    $ageCheck(1801);
    swapPollOpen();
    sa_check(swapAccess()['ok'] === true, 'Switch objecting to a pair or amount counts as swaps being open');
    [$code, $q] = $api('POST', '/api/swap/quote', $quote);
    sa_check($code === 502 && str_contains((string) ($q['message'] ?? ''), 'too small'), 'and the customer is told the amount is too small, in our words');

    $api('POST', '/api/admin/swaps/settings', ['enabled' => false], $auth);
    [, $cfg] = $api('GET', '/api/swap/config');
    sa_check(($cfg['data']['enabled'] ?? null) === false && ($cfg['data']['coming_soon'] ?? null) === false, 'with swaps off in the admin, the tab is hidden, not coming soon');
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

echo $failed ? "{$failed} swap access checks failed.\n" : "All swap access checks passed.\n";
exit($failed ? 1 : 0);
