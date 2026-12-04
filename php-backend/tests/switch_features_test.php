<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Switch features, against a mock Switch, over SQLite:
 *  - Switch's extra statuses (SCHEDULED, BLOCKED, REVERSED) on ordinary orders
 *  - refund addresses: our own fee wallet on the deposit's chain
 * Run with: php tests/switch_features_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_switch_features_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1'] as $flag) {
    file_put_contents($tmp . '/data/' . $flag, 'test');
}
$mockState = $tmp . '/switch.json';
file_put_contents($mockState, '{"status":"down"}');

$mockPort = random_int(20000, 30000);
$appPort = random_int(30001, 40000);
$wallets = [
    'DEVELOPER_RECIPIENT' => '0x1111111111111111111111111111111111111111',
    'DEVELOPER_RECIPIENT_EVM' => '0x2222222222222222222222222222222222222222',
    'DEVELOPER_RECIPIENT_SVM' => '5aWo9RQk5Npp27hFdWGDgu25j6BAcKGjPiZkK3apArqj',
    'DEVELOPER_RECIPIENT_TRON' => 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE',
];
foreach ($wallets + [
    'VELCRO_TEST_BASE' => $tmp,
    'SWITCH_MOCK_STATE' => $mockState,
    'SWITCH_BASE_URL' => "http://127.0.0.1:{$mockPort}",
    'SWITCH_SERVICE_KEY' => 'test',
    'ADMIN_PASSWORD' => 'correct-horse',
    'PAJ_API_KEY' => '',
    'HOSTFI_CLIENT_ID' => '',
    'MAILHIVE_API_KEY' => '',
] as $k => $v) {
    putenv("{$k}={$v}");
}

// The helpers run in this process too (refund-address checks), against the same SQLite file.
define('BASE_PATH', $tmp);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db.php';

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT, country TEXT, currency TEXT, asset TEXT, channel TEXT,
    amount REAL, rate REAL, fee_total REAL, fee_platform REAL, fee_developer REAL, source_amount REAL, source_currency TEXT, destination_amount REAL, destination_currency TEXT,
    deposit_address TEXT, deposit_bank_name TEXT, deposit_account_number TEXT, deposit_account_name TEXT, deposit_note TEXT, beneficiary TEXT, wallet_address TEXT, hash TEXT,
    explorer_url TEXT, callback_url TEXT, meta TEXT, email TEXT, referrer_code TEXT, referral_fee_percent REAL, receipt_sent_at TEXT, reminder_sent_at TEXT,
    merchant_id INTEGER, store_customer_id INTEGER, merchant_markup_percent REAL, velcro_fee_percent REAL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$pdo->sqliteCreateFunction('NOW', fn () => gmdate('Y-m-d H:i:s'), 0);
(new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);

$sell = static function (string $ref, string $status) use ($pdo): void {
    $pdo->prepare("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, rate, destination_amount, destination_currency,
        deposit_address, beneficiary, email, created_at) VALUES (?, 'OFFRAMP', ?, 'NG', 'NGN', 'tron:usdt', 'BANK', 20, 1500, 30000, 'NGN',
        'TXmockDepositAddress1111111111111111', '{\"bank_code\":\"100033\",\"account_number\":\"9000000000\",\"holder_name\":\"Test Customer\"}', 'customer@example.com', ?)")
        ->execute([$ref, $status, gmdate('Y-m-d H:i:s')]);
};
$statusOf = static fn (string $ref) => $pdo->query('SELECT status FROM transactions WHERE reference = ' . $pdo->quote($ref))->fetchColumn();
$audits = static fn (string $action) => (int) $pdo->query('SELECT COUNT(*) FROM audit_logs WHERE action = ' . $pdo->quote($action))->fetchColumn();

$log = $tmp . '/server.log';
$serve = static fn (int $port, string $router) => proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
$mock = $serve($mockPort, __DIR__ . '/support/switch_features_mock.php');
$app = $serve($appPort, __DIR__ . '/support/switch_features_router.php');
foreach ([$mockPort, $appPort] as $port) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

function t_call(int $port, string $method, string $path, ?array $body = null, string $auth = ''): array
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
function t_check(bool $ok, string $msg): void
{
    global $failed;
    echo ($ok ? '✅' : '❌') . " {$msg}\n";
    $failed += $ok ? 0 : 1;
}
$switch = static fn (array $s) => t_call($GLOBALS['mockPort'], 'POST', '/__test/set', $s);
$api = static fn (string $method, string $path, ?array $body = null, string $auth = '') => t_call($GLOBALS['appPort'], $method, $path, $body, $auth);

try {
    // ─── Refund addresses ───
    t_check(refundAddressForAsset('tron:usdt') === $wallets['DEVELOPER_RECIPIENT_TRON'], 'a TRON deposit is refunded to our TRON fee wallet');
    t_check(refundAddressForAsset('solana:usdc') === $wallets['DEVELOPER_RECIPIENT_SVM'], 'a Solana deposit is refunded to our Solana fee wallet');
    t_check(refundAddressForAsset('base:usdc') === $wallets['DEVELOPER_RECIPIENT_EVM'], 'a Base deposit is refunded to our EVM fee wallet');
    t_check(refundAddressForAsset('plasma:usdt') === $wallets['DEVELOPER_RECIPIENT_EVM'], 'newer EVM chains (Plasma) use the EVM wallet too');
    t_check(refundAddressForAsset('bitcoin:btc') === '', 'no refund address for a chain we hold no wallet on');
    t_check(getDeveloperRecipientForAsset('linea:usdt') === $wallets['DEVELOPER_RECIPIENT_EVM'], 'the fee wallet for Linea is the EVM one');
    t_check(isAddressForFamily($wallets['DEVELOPER_RECIPIENT_TRON'], 'tron') && !isAddressForFamily($wallets['DEVELOPER_RECIPIENT_EVM'], 'tron'), 'a 0x address is never given as a TRON refund address');

    // ─── Switch's extra statuses ───
    t_check(in_array('SCHEDULED', POLLABLE_STATUSES, true) && in_array('BLOCKED', POLLABLE_STATUSES, true), 'delayed and held orders keep being checked');
    t_check(in_array('REVERSED', FINAL_STATUSES, true) && !in_array('REVERSED', POLLABLE_STATUSES, true), 'a reversed order counts as finished');

    [, $login] = $api('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $auth = 'Bearer ' . ($login['token'] ?? '');

    $sell('delayed', 'PROCESSING');
    $switch(['statuses' => ['delayed' => 'SCHEDULED']]);
    $api('POST', '/api/admin/refresh-status/delayed', null, $auth);
    t_check($statusOf('delayed') === 'SCHEDULED', 'a payout delayed by Switch is saved as SCHEDULED');
    t_check($audits('ORDER_NEEDS_ATTENTION') === 0, 'a delayed payout is not flagged to the admin');

    $sell('held', 'PROCESSING');
    $switch(['statuses' => ['delayed' => 'SCHEDULED', 'held' => 'BLOCKED']]);
    $api('POST', '/api/admin/refresh-status/held', null, $auth);
    t_check($statusOf('held') === 'BLOCKED' && $audits('ORDER_NEEDS_ATTENTION') === 1, 'a compliance hold is saved and flagged once');
    $api('POST', '/api/admin/refresh-status/held', null, $auth);
    t_check($audits('ORDER_NEEDS_ATTENTION') === 1, 'checking a held order again does not flag it twice');

    $sell('bounced', 'PROCESSING');
    $switch(['statuses' => ['delayed' => 'SCHEDULED', 'held' => 'BLOCKED', 'bounced' => 'REVERSED']]);
    $api('POST', '/api/admin/refresh-status/bounced', null, $auth);
    t_check($statusOf('bounced') === 'REVERSED' && $audits('ORDER_NEEDS_ATTENTION') === 2, 'a reversed payout is saved and flagged');

    [, $stats] = $api('GET', '/api/admin/stats', null, $auth);
    t_check(($stats['attention']['held_orders'] ?? null) === 2, 'the dashboard counts the held and reversed orders');

    // A reversed order can still be re-checked by hand (the provider may pay it again).
    $switch(['statuses' => ['delayed' => 'SCHEDULED', 'held' => 'BLOCKED', 'bounced' => 'COMPLETED']]);
    $api('POST', '/api/admin/refresh-status/bounced', null, $auth);
    t_check($statusOf('bounced') === 'COMPLETED', 'the admin can re-check a reversed order and see it paid');

    // The customer's own status check.
    $switch(['statuses' => ['delayed' => 'COMPLETED', 'held' => 'BLOCKED', 'bounced' => 'COMPLETED']]);
    [, $res] = $api('GET', '/api/status?reference=held');
    t_check(($res['data']['status'] ?? null) === 'BLOCKED', 'the customer status check reports the hold (and sends clean JSON)');
    [, $res] = $api('GET', '/api/status?reference=delayed');
    t_check(($res['data']['status'] ?? null) === 'COMPLETED' && $statusOf('delayed') === 'COMPLETED', 'a delayed order is completed by the customer status check');

    // Manual status: the admin can mark an order reversed.
    $sell('manual', 'PROCESSING');
    $api('POST', '/api/admin/transactions/resolve', ['reference' => 'manual', 'status' => 'REVERSED'], $auth);
    t_check($statusOf('manual') === 'REVERSED', 'the admin can set an order to Reversed by hand');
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

echo $failed ? "{$failed} Switch feature checks failed.\n" : "All Switch feature checks passed.\n";
exit($failed ? 1 : 0);
