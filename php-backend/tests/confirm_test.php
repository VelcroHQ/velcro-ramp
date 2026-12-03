<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * "I've paid" / admin confirm on a Switch sell, against a mock Switch, over SQLite.
 * Covers the order that emailed a customer a "paid" receipt after they sent the wrong coin:
 * the confirm reply ("SUCCESSFUL") must never mark an order completed, only Switch's status lookup can.
 * Run with: php tests/confirm_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_confirm_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1'] as $flag) {
    file_put_contents($tmp . '/data/' . $flag, 'test');
}
$mockState = $tmp . '/switch.json';
file_put_contents($mockState, '{"status":"down"}');

$mockPort = random_int(20000, 30000);
$appPort = random_int(30001, 40000);
putenv('VELCRO_TEST_BASE=' . $tmp);
putenv('SWITCH_MOCK_STATE=' . $mockState);
putenv("SWITCH_BASE_URL=http://127.0.0.1:{$mockPort}");
putenv('SWITCH_SERVICE_KEY=test');
putenv('ADMIN_PASSWORD=correct-horse');
putenv('PAJ_API_KEY=');
putenv('HOSTFI_CLIENT_ID=');
putenv('MAILHIVE_API_KEY=');

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT, country TEXT, currency TEXT, asset TEXT, channel TEXT,
    amount REAL, rate REAL, fee_total REAL, fee_platform REAL, fee_developer REAL, source_amount REAL, source_currency TEXT, destination_amount REAL, destination_currency TEXT,
    deposit_address TEXT, deposit_bank_name TEXT, deposit_account_number TEXT, deposit_account_name TEXT, deposit_note TEXT, beneficiary TEXT, wallet_address TEXT, hash TEXT,
    explorer_url TEXT, callback_url TEXT, meta TEXT, email TEXT, referrer_code TEXT, referral_fee_percent REAL, receipt_sent_at TEXT, reminder_sent_at TEXT,
    merchant_id INTEGER, store_customer_id INTEGER, merchant_markup_percent REAL, velcro_fee_percent REAL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$sell = static function (string $ref, string $status, ?string $receiptAt = null) use ($pdo): void {
    $pdo->prepare("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, rate, destination_amount, destination_currency,
        deposit_address, beneficiary, email, receipt_sent_at) VALUES (?, 'OFFRAMP', ?, 'NG', 'NGN', 'solana:usdt', 'BANK', 4, 1428.48, 5713.92, 'NGN',
        '5aWo9RQk5Npp27hFdWGDgu25j6BAcKGjPiZkK3apArqj', '{\"bank_code\":\"100033\",\"account_number\":\"9000000000\",\"holder_name\":\"Test Customer\"}', 'customer@example.com', ?)")
        ->execute([$ref, $status, $receiptAt]);
};
$status = static fn (string $ref) => $pdo->query('SELECT status FROM transactions WHERE reference = ' . $pdo->quote($ref))->fetchColumn();

$log = $tmp . '/server.log';
$serve = static fn (int $port, string $router) => proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
$mock = $serve($mockPort, __DIR__ . '/support/switch_confirm_mock.php');
$app = $serve($appPort, __DIR__ . '/support/security_router.php');
foreach ([$mockPort, $appPort] as $port) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

function call(int $port, string $method, string $path, ?array $body = null, string $auth = ''): array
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
function check(bool $ok, string $msg): void
{
    global $failed;
    echo ($ok ? '✅' : '❌') . " {$msg}\n";
    $failed += $ok ? 0 : 1;
}
$switch = static fn (string $s) => call($GLOBALS['mockPort'], 'POST', '/__test/set', ['status' => $s]);
$app_ = static fn (string $method, string $path, ?array $body = null, string $auth = '') => call($GLOBALS['appPort'], $method, $path, $body, $auth);

try {
    // The customer sent the wrong coin. Switch accepts the confirm, but its status lookup is down.
    $sell('wrong-coin', 'AWAITING_DEPOSIT');
    $switch('down');
    [$code, $res] = $app_('POST', '/api/confirm', ['reference' => 'wrong-coin', 'hash' => '5BWua5GKD7pjSWUAHdDm6bjPiawQn73gk7t6stdKUSHdR3W5mi82ngs96MW']);
    check($code === 200, 'confirm with a hash is accepted');
    check($status('wrong-coin') === 'AWAITING_DEPOSIT', 'the confirm reply ("SUCCESSFUL") does not mark the order completed when the status lookup is down');
    check((string) $pdo->query("SELECT hash FROM transactions WHERE reference = 'wrong-coin'")->fetchColumn() !== '', 'the hash is still saved');

    // Switch later says what really happened.
    $switch('EXPIRED');
    $app_('POST', '/api/confirm', ['reference' => 'wrong-coin']);
    check($status('wrong-coin') === 'EXPIRED', "Switch's status lookup sets the status (expired)");

    $sell('paid', 'AWAITING_DEPOSIT');
    $switch('COMPLETED');
    $app_('POST', '/api/confirm', ['reference' => 'paid']);
    check($status('paid') === 'COMPLETED', "Switch's status lookup can complete an order");

    // A completed order that Switch later reports differently: Switch's word stands, and it's recorded.
    $sell('reversed', 'COMPLETED', gmdate('Y-m-d H:i:s'));
    $switch('EXPIRED');
    $app_('POST', '/api/confirm', ['reference' => 'reversed']);
    $logged = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'ORDER_COMPLETION_REVERSED' AND details LIKE '%reversed%'")->fetchColumn();
    check($status('reversed') === 'EXPIRED' && $logged === 1, 'a completed order moved back by Switch is written to the audit log');

    // Admin: receipts only for completed orders; the dashboard flags receipts sent for unfinished orders.
    [, $login] = $app_('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $auth = 'Bearer ' . ($login['token'] ?? '');
    [$code, $res] = $app_('POST', '/api/admin/transactions/send-receipt', ['reference' => 'wrong-coin'], $auth);
    check($code === 400 && str_contains((string) ($res['error'] ?? ''), 'Only completed orders'), 'admin cannot send a receipt for an expired order');
    [, $stats] = $app_('GET', '/api/admin/stats', null, $auth);
    check(($stats['attention']['receipt_mismatch'] ?? null) === 1, 'dashboard counts the order whose customer got a receipt but is not completed');
} finally {
    $pdo = null; // release test.db so it can be deleted
    foreach ([$mock, $app] as $p) {
        proc_terminate($p);
    }
    usleep(200000);
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/data/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    @rmdir($tmp . '/data');
    @rmdir($tmp);
}

echo $failed ? "{$failed} confirm checks failed.\n" : "All confirm checks passed.\n";
exit($failed ? 1 : 0);
