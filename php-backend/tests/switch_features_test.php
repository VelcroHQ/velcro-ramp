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
 *  - stablecoin swaps (quote, start, status, webhook, admin)
 *  - saved payout accounts for a verified email
 *  - admin Switch tools: missed status updates and reconciliation
 *  - Switch's live payout limits and times per country (coverage)
 *  - Refunds: customers who sent money but weren't paid
 *  - the sell-deposit watcher: coins Switch missed on one-time addresses are sent to be credited
 * Run with: php tests/switch_features_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_switch_features_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1', '.swap_schema_v1', '.refund_schema_v1', '.order_watch_schema_v1'] as $flag) {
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
    'SOLANA_RPC_URL' => "http://127.0.0.1:{$mockPort}/solana",
    'TRONGRID_URL' => "http://127.0.0.1:{$mockPort}/tron",
    'EVM_RPC_BASE' => "http://127.0.0.1:{$mockPort}/evm",
] as $k => $v) {
    putenv("{$k}={$v}");
}

// The helpers run in this process too (refund-address checks), against the same SQLite file.
define('BASE_PATH', $tmp);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../router.php';
require_once __DIR__ . '/../routes/referrals.php'; // issueReferralToken(), as if the customer verified their email
require_once __DIR__ . '/../routes/swap.php'; // the cron's swap check runs in this process
require_once __DIR__ . '/../order_watch.php'; // and so does the sell-deposit watcher

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT, country TEXT, currency TEXT, asset TEXT, channel TEXT,
    amount REAL, rate REAL, fee_total REAL, fee_platform REAL, fee_developer REAL, source_amount REAL, source_currency TEXT, destination_amount REAL, destination_currency TEXT,
    deposit_address TEXT, deposit_bank_name TEXT, deposit_account_number TEXT, deposit_account_name TEXT, deposit_note TEXT, beneficiary TEXT, wallet_address TEXT, hash TEXT,
    explorer_url TEXT, callback_url TEXT, meta TEXT, email TEXT, referrer_code TEXT, referral_fee_percent REAL, receipt_sent_at TEXT, reminder_sent_at TEXT,
    merchant_id INTEGER, store_customer_id INTEGER, merchant_markup_percent REAL, velcro_fee_percent REAL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE order_deposit_watch (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, state TEXT DEFAULT \'WATCHING\', balance REAL, tx_hash TEXT, attempts INTEGER DEFAULT 0,
    last_error TEXT, first_seen_at TEXT, last_try_at TEXT, checked_at TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE refund_cases (id INTEGER PRIMARY KEY, case_key TEXT UNIQUE, decision TEXT, return_hash TEXT, note TEXT, decided_at TEXT)');
$pdo->exec('CREATE TABLE swaps (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, status TEXT, email TEXT, from_asset TEXT, to_asset TEXT, amount REAL,
    destination_amount REAL, fee_percent REAL, fee_developer REAL, rate REAL, deposit_address TEXT, wallet_address TEXT, refund_address TEXT, hash TEXT,
    explorer_url TEXT, meta TEXT, ip TEXT, receipt_sent_at TEXT, checked_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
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

    // ─── Swaps ───
    $mockLog = static fn () => t_call($GLOBALS['mockPort'], 'GET', '/__test/log')[1];
    $swapStatus = static fn (string $ref) => $pdo->query('SELECT status FROM swaps WHERE reference = ' . $pdo->quote($ref))->fetchColumn();
    [, $cfg] = $api('GET', '/api/swap/config');
    t_check(($cfg['data']['enabled'] ?? null) === false && count($cfg['data']['assets'] ?? []) > 5, 'swaps start switched off, with the coin list ready');
    [$code] = $api('POST', '/api/swap/quote', ['from_asset' => 'tron:usdt', 'to_asset' => 'base:usdc', 'amount' => 100]);
    t_check($code === 403, 'no swap prices while swaps are off');
    [$code, $res] = $api('POST', '/api/admin/swaps/settings', ['enabled' => true, 'min' => 10, 'max' => 5000], $auth);
    t_check($code === 200 && ($res['enabled'] ?? null) === true, 'the admin switches swaps on');
    [$code] = $api('POST', '/api/admin/swaps/settings', ['enabled' => true, 'min' => 100, 'max' => 50], $auth);
    t_check($code === 400, 'a minimum above the maximum is refused');

    [$code, $q] = $api('POST', '/api/swap/quote', ['from_asset' => 'tron:usdt', 'to_asset' => 'base:usdc', 'amount' => 100]);
    $switchDest = round(100 * 0.999 - 0.2, 6);
    t_check($code === 200 && ($q['data']['receive'] ?? 0) > 0 && ($q['data']['receive'] ?? 0) < $switchDest, 'a quote shows what the customer gets after our fee');
    [$code] = $api('POST', '/api/swap/quote', ['from_asset' => 'tron:usdt', 'to_asset' => 'tron:usdt', 'amount' => 100]);
    t_check($code === 400, 'swapping a coin for itself is refused');
    [$code, $res] = $api('POST', '/api/swap/quote', ['from_asset' => 'tron:usdt', 'to_asset' => 'base:usdc', 'amount' => 5]);
    t_check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'minimum'), 'below the minimum is refused with a plain message');

    $wallet = '0x3333333333333333333333333333333333333333';
    $start = ['from_asset' => 'tron:usdt', 'to_asset' => 'base:usdc', 'amount' => 50, 'wallet_address' => $wallet, 'email' => 'swapper@example.com'];
    [$code] = $api('POST', '/api/swap/initiate', ['wallet_address' => $wallets['DEVELOPER_RECIPIENT_TRON']] + $start);
    t_check($code === 400, 'a TRON wallet is refused for coins sent on Base');
    [$code] = $api('POST', '/api/swap/initiate', ['wallet_address' => $wallets['DEVELOPER_RECIPIENT_EVM']] + $start);
    t_check($code === 400, "our own fee wallet can't be used as a customer's wallet");
    [$code, $res] = $api('POST', '/api/swap/initiate', $start);
    $ref = (string) ($res['data']['reference'] ?? '');
    t_check($code === 200 && ($res['data']['deposit_address'] ?? '') !== '' && $swapStatus($ref) === 'AWAITING_DEPOSIT', 'a swap starts and shows its deposit address');
    $sent = array_values(array_filter($mockLog(), static fn ($r) => $r['path'] === '/swap/initiate'));
    $body = end($sent)['body'] ?? [];
    t_check(($body['refund_address'] ?? '') === $wallets['DEVELOPER_RECIPIENT_TRON'] && ($body['developer_recipient'] ?? '') === $wallets['DEVELOPER_RECIPIENT_TRON'],
        'the fee and any refund go to our TRON wallet when the customer sends on TRON');
    t_check(($body['beneficiary']['wallet_address'] ?? '') === $wallet && ($body['reference'] ?? '') === $ref, "Switch is told the customer's wallet and our reference");
    t_check(!isset($res['data']['email']), "the customer's swap page doesn't carry their email");

    $switch(['statuses' => [$ref => 'PROCESSING'], 'type' => 'SWAP']);
    [, $st] = $api('GET', '/api/swap/status?reference=' . $ref);
    t_check(($st['data']['status'] ?? null) === 'PROCESSING', 'the swap page sees the deposit arrive');

    // A status update is only a hint: the status is read back from Switch.
    $api('POST', '/webhook/switch/swap', ['data' => ['reference' => $ref, 'status' => 'COMPLETED']]);
    t_check($swapStatus($ref) === 'PROCESSING', 'a status update claiming "completed" is not trusted on its own');
    $switch(['statuses' => [$ref => 'COMPLETED'], 'payment' => ['destination' => ['amount' => 49.4, 'currency' => 'USDC'], 'meta' => ['hash' => '0xabc', 'explorer_url' => 'https://basescan.org/tx/0xabc']]]);
    $api('POST', '/webhook/switch/swap', ['data' => ['reference' => $ref, 'status' => 'COMPLETED']]);
    $row = $pdo->query('SELECT * FROM swaps WHERE reference = ' . $pdo->quote($ref))->fetch();
    t_check($row['status'] === 'COMPLETED' && (float) $row['destination_amount'] === 49.4 && $row['explorer_url'] !== null, 'the status update completes the swap once Switch confirms it');

    for ($i = 0; $i < 3; $i++) {
        $api('POST', '/api/swap/initiate', ['amount' => 20 + $i] + $start);
    }
    [$code] = $api('POST', '/api/swap/initiate', ['amount' => 30] + $start);
    t_check($code === 429, 'a fourth unpaid swap from one email is refused');
    $held = (string) $pdo->query("SELECT reference FROM swaps WHERE status = 'AWAITING_DEPOSIT' LIMIT 1")->fetchColumn();
    $switch(['statuses' => [$held => 'BLOCKED'], 'payment' => []]);
    $api('POST', '/api/admin/swaps/' . $held . '/refresh', null, $auth);
    t_check($swapStatus($held) === 'BLOCKED' && $audits('SWAP_NEEDS_ATTENTION') === 1, 'a held swap is flagged to the admin');
    [, $list] = $api('GET', '/api/admin/swaps', null, $auth);
    t_check(($list['totals']['completed'] ?? null) === 1 && ($list['totals']['attention'] ?? null) === 1 && count($list['swaps'] ?? []) === 4, 'the admin sees every swap with totals');
    $pdo->exec("UPDATE swaps SET created_at = '2020-01-01 00:00:00' WHERE status = 'AWAITING_DEPOSIT'");
    $switch(['statuses' => [$held => 'BLOCKED'], 'status' => 'AWAITING_DEPOSIT']);
    swapPollOpen(); // the cron
    t_check((int) $pdo->query("SELECT COUNT(*) FROM swaps WHERE status = 'AWAITING_DEPOSIT'")->fetchColumn() === 2, 'the cron only checks swaps from the last 3 days');
    $old = $pdo->query("SELECT * FROM swaps WHERE status = 'AWAITING_DEPOSIT' LIMIT 1")->fetch();
    swapRefresh($old);
    t_check($swapStatus($old['reference']) === 'EXPIRED', 'an unpaid swap past its window expires');

    // ─── Saved payout accounts ───
    $pdo->prepare("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, beneficiary, email) VALUES (?, 'OFFRAMP', 'COMPLETED', 'NG', 'NGN', 'tron:usdt', 'BANK', 10, ?, 'saver@example.com')")
        ->execute(['saved-1', json_encode(['holder_name' => 'ADA SAVER', 'account_number' => '8012345678', 'bank_code' => '100004'])]);
    $pdo->prepare("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, beneficiary, email) VALUES (?, 'OFFRAMP', 'COMPLETED', 'NG', 'NGN', 'tron:usdt', 'BANK', 10, ?, 'saver@example.com')")
        ->execute(['saved-2', json_encode(['holder_name' => 'ADA SAVER', 'account_number' => '8012345678', 'bank_code' => '100004'])]);
    $pdo->prepare("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, beneficiary, email) VALUES (?, 'OFFRAMP', 'FAILED', 'NG', 'NGN', 'tron:usdt', 'BANK', 10, ?, 'saver@example.com')")
        ->execute(['saved-3', json_encode(['holder_name' => 'WRONG', 'account_number' => '9999999999', 'bank_code' => '000013'])]);
    [$code] = $api('GET', '/api/saved-accounts?email=saver@example.com');
    t_check($code === 401, 'saved accounts need a verified email');
    $tok = issueReferralToken('saver@example.com');
    $ctx = stream_context_create(['http' => ['header' => "X-Ref-Token: {$tok}
", 'ignore_errors' => true]]);
    $saved = json_decode((string) file_get_contents("http://127.0.0.1:{$appPort}/api/saved-accounts?email=saver@example.com", false, $ctx), true);
    $accs = $saved['data']['accounts'] ?? [];
    t_check(count($accs) === 1 && $accs[0]['number'] === '8012345678' && $accs[0]['name'] === 'ADA SAVER', 'one saved account per bank account, from paid orders only');
    $ctx = stream_context_create(['http' => ['header' => "X-Ref-Token: {$tok}
", 'ignore_errors' => true]]);
    $other = json_decode((string) file_get_contents("http://127.0.0.1:{$appPort}/api/saved-accounts?email=customer@example.com", false, $ctx), true);
    t_check(empty($other['data']['accounts']), "one verified email can't read another's accounts");

    // ─── Admin: missed status updates ───
    $switch(['webhooks' => [
        ['reference' => 'wh_1', 'url' => 'https://x/webhook/switch', 'type' => 'OFFRAMP', 'status' => 'FAILED', 'retry_count' => 3, 'error' => 'timeout',
            'request' => ['data' => ['reference' => 'held', 'status' => 'COMPLETED']], 'response' => ['http_status' => 504], 'created_at' => '2026-12-01T10:00:00Z'],
        ['reference' => 'wh_2', 'url' => 'https://x/webhook/switch', 'type' => 'OFFRAMP', 'status' => 'SUCCESSFUL', 'retry_count' => 0, 'error' => null,
            'request' => ['data' => ['reference' => 'manual', 'status' => 'REVERSED']], 'response' => ['http_status' => 200], 'created_at' => '2026-12-01T11:00:00Z'],
    ]]);
    [$code, $wh] = $api('GET', '/api/admin/switch/webhooks?status=FAILED', null, $auth);
    $item = $wh['items'][0] ?? [];
    t_check($code === 200 && count($wh['items'] ?? []) === 1 && $item['payment_reference'] === 'held' && $item['our_status'] === 'BLOCKED' && $item['out_of_sync'] === true,
        "a failed status update is matched to our order and flagged when our record disagrees");
    t_check(($item['http_status'] ?? null) === 504, "the admin sees what our server answered");
    $uuidRef = '5f0e8a52-1111-4222-8333-944444444444';
    $sell($uuidRef, 'PROCESSING');
    $switch(['statuses' => [$uuidRef => 'COMPLETED'], 'type' => 'OFFRAMP']);
    [$code, $rs] = $api('POST', '/api/admin/switch/webhooks/resend', ['reference' => $uuidRef], $auth);
    t_check($code === 200 && ($rs['resent'] ?? null) === true && ($rs['our_status'] ?? null) === 'COMPLETED' && $statusOf($uuidRef) === 'COMPLETED',
        'resending asks Switch again and re-reads the order straight away');
    [$code] = $api('GET', '/api/admin/switch/webhooks', null, '');
    t_check($code === 401, 'the Switch tools need the admin login');

    // ─── Admin: reconciliation ───
    $today = gmdate('Y-m-d');
    $switch(['summary' => ['payment_summary' => ['payment_volume' => 1234.5, 'no_of_payment' => 7, 'fee_collected' => 6.17],
        'status_breakdown' => ['total' => 1234.5, 'breakdown' => ['completed' => ['amount' => 1234.5, 'count' => 5, 'percentage' => 71]]]],
        'fees' => 3.21,
        'history' => [
            ['reference' => $uuidRef, 'status' => 'COMPLETED', 'type' => 'OFFRAMP', 'source' => ['amount_usd' => 20], 'created_at' => $today],
            ['reference' => 'delayed', 'status' => 'FAILED', 'type' => 'OFFRAMP', 'source' => ['amount_usd' => 20], 'created_at' => $today],
            ['reference' => 'not-ours', 'status' => 'COMPLETED', 'type' => 'OFFRAMP', 'source' => ['amount_usd' => 99], 'created_at' => $today],
        ]]);
    [$code, $rc] = $api('GET', "/api/admin/switch/reconcile?start={$today}&end={$today}", null, $auth);
    $diffs = [];
    foreach ($rc['differences'] ?? [] as $d) {
        $diffs[$d['reference']] = $d;
    }
    t_check($code === 200 && ($rc['switch']['volume_usd'] ?? null) === 1234.5 && ($rc['switch']['payments'] ?? null) === 7 && ($rc['fees_to_withdraw'] ?? null) === 3.21,
        "Switch's own totals and the fees waiting to withdraw are shown");
    t_check(($rc['velcro']['completed'] ?? 0) >= 2 && ($rc['checked'] ?? 0) === 3, "Velcro's totals for the same dates sit next to them");
    t_check(!isset($diffs[$uuidRef]), 'a payment both sides agree on is not listed');
    t_check(($diffs['delayed']['switch_status'] ?? '') === 'FAILED' && ($diffs['delayed']['note'] ?? '') === 'Velcro says paid; Switch does not', 'a payment we think is paid but Switch says failed is listed');
    t_check(isset($diffs['not-ours']) && $diffs['not-ours']['our_status'] === null, "a Switch payment Velcro doesn't know is listed");
    t_check(isset($diffs['bounced']) && ($diffs['bounced']['note'] ?? '') === 'Switch has no record of it on these dates', "a paid Velcro order missing from Switch's list is listed");

    // ─── Live payout limits and times per country ───
    $switch(['coverage' => [
        ['country' => 'NG', 'currency' => ['NGN'], 'continent' => 'AFRICA', 'default_channel' => 'BANK', 'channel' => ['BANK'], 'direction' => ['ONRAMP', 'OFFRAMP'],
            'settlement_time' => ['BANK' => '30-120 seconds'], 'payout_limit' => ['BANK' => ['min' => '$1', 'max' => '$100,000'], 'note' => 'This represents the maximum USD value allowed per transaction.']],
        ['country' => 'ZA', 'currency' => ['ZAR'], 'continent' => 'AFRICA', 'default_channel' => 'BANK', 'channel' => ['BANK'], 'direction' => ['OFFRAMP'],
            'settlement_time' => ['BANK' => '5-10 minutes'], 'payout_limit' => ['BANK' => ['min' => '$100', 'max' => '$5,000']]],
        ['country' => 'GH', 'currency' => ['GHS'], 'continent' => 'AFRICA', 'default_channel' => 'MOBILEMONEY', 'channel' => ['MOBILEMONEY'], 'direction' => ['ONRAMP', 'OFFRAMP'],
            'settlement_time' => ['MOBILEMONEY' => '5-10 minutes'], 'payout_limit' => ['MOBILEMONEY' => ['min' => '$10', 'max' => '$100,000']]],
    ]]);
    t_check(refreshSwitchCoverage(true) === 3, "the cron saves Switch's coverage for each country");
    t_check(refreshSwitchCoverage() === 0, 'and leaves it alone for 6 hours');
    [, $st] = $api('GET', '/api/settings');
    $za = $st['data']['country_limits']['ZA']['BANK'] ?? [];
    t_check(($za['min'] ?? null) === 100 && ($za['max'] ?? null) === 5000 && ($za['time'] ?? '') === '5-10 minutes', "the site gets each country's minimum, maximum and payout time");
    t_check(($st['data']['country_limits']['GH']['MOBILEMONEY']['min'] ?? null) === 10, 'mobile money countries are keyed by their channel');

    $settingsFile = $tmp . '/data/settings.json';
    $s = json_decode((string) @file_get_contents($settingsFile), true) ?: [];
    $s['enabled_countries'] = ['NG' => true, 'ZA' => true];
    file_put_contents($settingsFile, json_encode($s));
    $zaSell = ['direction' => 'OFFRAMP', 'country' => 'ZA', 'asset' => 'tron:usdt', 'channel' => 'BANK', 'email' => 'za-seller@example.com',
        'beneficiary' => ['holder_type' => 'INDIVIDUAL', 'holder_name' => 'Thabo Test', 'account_number' => '62001234567', 'bank_code' => '250655']];
    [$code, $res] = $api('POST', '/api/initiate', ['amount' => 50] + $zaSell);
    t_check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'minimum for payouts in ZAR is $100'), "a sell under the country's live minimum is refused in plain words");
    [$code, $res] = $api('POST', '/api/initiate', ['amount' => 6000] + $zaSell);
    t_check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'maximum for payouts in ZAR is $5,000'), "a sell over the country's live maximum is refused");
    [$code, $res] = $api('POST', '/api/initiate', ['amount' => 150] + $zaSell);
    t_check(!str_contains((string) ($res['message'] ?? ''), 'for payouts in ZAR'), 'a sell inside the limits gets past the check');

    // ─── Admin: look up a deposit address ───
    $addr = 'JDHWqf1C5RxVUzExaLmL3DtugkNyQTYCikjpiJwPYK5j';
    $pdo->exec('CREATE TABLE dedicated_addresses (id INTEGER PRIMARY KEY, email TEXT, label TEXT, asset TEXT, bank_code TEXT, bank_name TEXT, account_number TEXT, account_name TEXT, address TEXT, provider_ref TEXT, created_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE dedicated_address_payments (id INTEGER PRIMARY KEY, address_id INTEGER, switch_reference TEXT, tx_hash TEXT, status TEXT, asset TEXT, amount REAL, amount_usd REAL, fiat_amount REAL, fiat_currency TEXT, rate REAL, created_at TEXT, updated_at TEXT)');
    $pdo->prepare("INSERT INTO dedicated_addresses (id, email, asset, bank_code, bank_name, account_number, account_name, address, provider_ref, created_at) VALUES (1, 'owner@example.com', 'solana:usdc', '100004', 'OPay', '8012345678', 'ADA OWNER', ?, 'ref-a', '2026-12-04 18:40:00')")->execute([$addr]);
    $pdo->exec("INSERT INTO dedicated_address_payments (address_id, switch_reference, tx_hash, status, asset, amount, fiat_amount, fiat_currency, created_at) VALUES (1, 'ref-a', '21FDwhMx', 'COMPLETED', 'solana:usdc', 1.000161, 1450, 'NGN', '2026-12-04 18:43:00')");
    $pay = static fn (string $ref, string $st, string $address, ?float $recv, string $hash, string $at) => ['reference' => $ref, 'status' => $st, 'type' => 'OFFRAMP',
        'deposit' => ['address' => $address, 'asset' => 'solana:usdc', 'amount' => 1], 'source' => ['amount' => $recv, 'currency' => 'USDC'], 'destination' => ['amount' => 1450, 'currency' => 'NGN'],
        'beneficiary' => 'ADA OWNER', 'meta' => ['hash' => $hash], 'created_at' => $at];
    $switch(['history' => [
        $pay('ref-a', 'COMPLETED', $addr, 1.000161, '21FDwhMx', '2026-12-04T18:40:00Z'),
        $pay('ref-other', 'COMPLETED', '9xOtherAddress11111111111111111111111111111', 2.0, 'zzz', '2026-12-04T19:00:00Z'),
        $pay('ref-b', 'AWAITING_DEPOSIT', '3kBUwEEG9drC7HyFRXEdWM28X7Cnj56FiKQY2yUrHvc3', null, '', '2026-12-05T04:15:00Z'),
    ], 'by_address' => [$addr => $pay('ref-a', 'COMPLETED', $addr, 1.000161, '21FDwhMx', '2026-12-04T18:40:00Z')]]);
    [$code, $lk] = $api('GET', '/api/admin/switch/address?address=' . $addr, null, $auth);
    t_check($code === 200 && count($lk['payments'] ?? []) === 1 && ($lk['payments'][0]['reference'] ?? '') === 'ref-a' && ($lk['history_scanned'] ?? 0) === 3,
        "the lookup finds Switch's payments on the address, even when Switch's search doesn't match addresses");
    t_check(($lk['latest']['status'] ?? '') === 'COMPLETED' && ($lk['latest']['received'] ?? null) === 1.000161, "it shows Switch's latest payment on the address");
    t_check(($lk['velcro']['dedicated'][0]['account_number'] ?? '') === '••5678' && count($lk['velcro']['dedicated_payments'] ?? []) === 1,
        "it shows Velcro's own records for the address, with the account number shortened");
    t_check(($lk['velcro']['chain_deposits'] ?? null) === [], "a missing on-chain watcher table doesn't break it");
    [$code] = $api('GET', '/api/admin/switch/address?address=bad!', null, $auth);
    t_check($code === 400, 'a malformed address is refused');
    [$code] = $api('GET', '/api/admin/switch/address?address=' . $addr);
    t_check($code === 401, 'the lookup needs the admin login');

    $switch(['coverage' => 'down']);
    t_check(refreshSwitchCoverage(true) === 0 && ((json_decode((string) file_get_contents($tmp . '/data/switch_coverage.json'), true)['countries']['ZA'] ?? null) !== null),
        'when Switch is down the last saved limits stay in use');

    // ─── Refunds: customers who sent money but weren't paid ───
    $openRefunds = static fn () => $api('GET', '/api/admin/refunds', null, $auth)[1];
    $before = (int) ($openRefunds()['open'] ?? -1);
    t_check($before === 0, 'no refund cases before any money is stuck');
    $now = gmdate('Y-m-d H:i:s');
    $ins = $pdo->prepare("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, hash, beneficiary, email, created_at) VALUES (?, 'OFFRAMP', ?, 'NG', 'NGN', 'tron:usdt', ?, 25, ?, ?, 'stuck@example.com', ?)");
    $ben = json_encode(['holder_name' => 'STUCK CUSTOMER', 'account_number' => '0123456789', 'bank_code' => '100004']);
    $ins->execute(['rf-sell', 'EXPIRED', 'BANK', 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6abcd', $ben, $now]);
    $ins->execute(['rf-nohash', 'EXPIRED', 'BANK', '', $ben, $now]);
    $ins->execute(['rf-hostfi', 'FAILED', 'HOSTFI', 'ffff1111ffff1111ffff1111ffff1111ffff1111ffff1111ffff1111ffff1111', $ben, $now]);
    $pdo->prepare("INSERT INTO swaps (reference, status, email, from_asset, to_asset, amount, wallet_address, hash, created_at) VALUES (?, ?, 'swapper@example.com', 'tron:usdt', 'base:usdc', 40, '0x3333333333333333333333333333333333333333', ?, ?)")
        ->execute(['7a7a7a7a-0000-4000-8000-000000000001', 'FAILED', 'b1b2b3b4b5b6b1b2b3b4b5b6b1b2b3b4b5b6b1b2b3b4b5b6b1b2b3b4b5b6b1b2', $now]);
    $pdo->prepare("INSERT INTO swaps (reference, status, email, from_asset, to_asset, amount, wallet_address, hash, meta, created_at) VALUES (?, 'FAILED', 'swapper@example.com', 'tron:usdt', 'base:usdc', 40, '0x3333333333333333333333333333333333333333', NULL, ?, ?)")
        ->execute(['7a7a7a7a-0000-4000-8000-000000000002', json_encode(['start_error' => 'Access key not enabled for SWAP']), $now]);
    $pdo->exec('CREATE TABLE chain_deposits (id INTEGER PRIMARY KEY, chain TEXT, tx_hash TEXT, address TEXT, kind TEXT, target_id INTEGER, asset TEXT, amount REAL, sent_at TEXT, state TEXT, attempts INTEGER DEFAULT 0, last_error TEXT, created_at TEXT, updated_at TEXT)');
    $old = gmdate('Y-m-d H:i:s', time() - 3 * 3600);
    $chainIns = $pdo->prepare("INSERT INTO chain_deposits (chain, tx_hash, address, kind, target_id, asset, amount, sent_at, state, last_error, created_at, updated_at) VALUES ('solana', ?, ?, 'dedicated', 1, 'solana:usdc', ?, ?, ?, ?, ?, ?)");
    $chainIns->execute(['321T9g89aopu2hBaER8QMTnmg4c28XzdCdFibH24UPKBSmjVBPz7E1reDPDf6qh3BCe1vVMxriVWeFwP8Pg5EXrH', $addr, 1.000191, '2026-12-04 18:42:53', 'GAVE_UP', 'Payment already completed', $old, $old]);
    $chainIns->execute(['ConfirmedButNeverSwept1111111111111111111111111111111111111111111111111111111111111', $addr, 2.5, $old, 'CONFIRMED', null, $old, $old]);
    $chainIns->execute(['ConfirmedAndPaid22222222222222222222222222222222222222222222222222222222222222222', $addr, 3.0, $old, 'CONFIRMED', null, $old, $old]);
    $chainIns->execute(['JustSeen333333333333333333333333333333333333333333333333333333333333333333333333333', $addr, 4.0, $now, 'SEEN', null, $now, $now]);
    $pdo->exec("INSERT INTO dedicated_address_payments (address_id, switch_reference, tx_hash, status, asset, amount, created_at) VALUES (1, 'ref-c', 'ConfirmedAndPaid22222222222222222222222222222222222222222222222222222222222222222', 'COMPLETED', 'solana:usdc', 3.0, '$old')");

    $r = $openRefunds();
    $byKey = array_column($r['cases'] ?? [], null, 'key');
    t_check(($r['open'] ?? 0) === 4, 'four customers are owed money back (sell, swap, a deposit never credited, one never collected)');
    $sellCase = $byKey['order:rf-sell'] ?? [];
    t_check(($sellCase['email'] ?? '') === 'stuck@example.com' && ($sellCase['payout'] ?? '') === 'STUCK CUSTOMER · 0123456789' && str_contains((string) ($sellCase['where'] ?? ''), $wallets['DEVELOPER_RECIPIENT_TRON']),
        "a failed sell with a deposit shows the customer, their bank account and that the refund comes to our TRON wallet");
    t_check(!isset($byKey['order:rf-nohash']) && !isset($byKey['order:rf-hostfi']), 'orders with no deposit, and HostFi orders, are not listed');
    t_check(isset($byKey['swap:7a7a7a7a-0000-4000-8000-000000000001']) && !isset($byKey['swap:7a7a7a7a-0000-4000-8000-000000000002']), 'a failed swap with a deposit is listed; one Switch refused before any coins moved is not');
    $chainCases = array_values(array_filter($r['cases'] ?? [], static fn ($c) => $c['kind'] === 'chain'));
    $chainStatuses = array_column($chainCases, 'status');
    sort($chainStatuses);
    t_check($chainStatuses === ['NOT_COLLECTED', 'NOT_CREDITED'] && ($chainCases[0]['email'] ?? '') === 'owner@example.com',
        'permanent-address deposits Switch never credited or collected are listed with the owner; paid and fresh ones are not');
    [, $stats] = $api('GET', '/api/admin/stats', null, $auth);
    t_check(($stats['attention']['refunds'] ?? null) === 4, 'the dashboard counts the customers owed money');

    [$code] = $api('POST', '/api/admin/refunds/decide', ['key' => 'order:rf-sell', 'decision' => 'RETURNED'], $auth);
    t_check($code === 400, 'marking returned needs the refund hash');
    [$code] = $api('POST', '/api/admin/refunds/decide', ['key' => 'order:rf-sell', 'decision' => 'NOT_OWED'], $auth);
    t_check($code === 400, 'marking not owed needs a reason');
    [$code] = $api('POST', '/api/admin/refunds/decide', ['key' => 'order:not-a-case', 'decision' => 'NOT_OWED', 'note' => 'test'], $auth);
    t_check($code === 404, 'an unknown case is refused');
    [$code] = $api('POST', '/api/admin/refunds/decide', ['key' => 'order:rf-sell', 'decision' => 'RETURNED', 'return_hash' => 'TrefundHash1234567890abcdef', 'note' => 'sent to their Binance'], $auth);
    $r = $openRefunds();
    t_check($code === 200 && ($r['open'] ?? 0) === 3 && !isset(array_column($r['cases'], null, 'key')['order:rf-sell']), 'a returned refund leaves the open list');
    $all = $api('GET', '/api/admin/refunds?show=all', null, $auth)[1];
    $done = array_column($all['cases'] ?? [], null, 'key')['order:rf-sell'] ?? [];
    t_check(($done['decision'] ?? '') === 'RETURNED' && ($done['return_hash'] ?? '') === 'TrefundHash1234567890abcdef', 'handled cases keep the refund hash and note');
    $api('POST', '/api/admin/refunds/decide', ['key' => 'order:rf-sell', 'decision' => 'OPEN'], $auth);
    t_check((int) ($openRefunds()['open'] ?? 0) === 4, 'a case can be reopened');
    t_check($audits('REFUND_RETURNED') === 1 && $audits('REFUND_OPEN') === 1, 'refund decisions are written to the audit log');
    [$code] = $api('GET', '/api/admin/refunds');
    t_check($code === 401, 'the Refunds page needs the admin login');

    // ─── Sells: coins Switch missed on one-time addresses are sent to be credited ───
    $solAddr = 'So1anaDepositAddr1111111111111111111111111';
    $tronAddr = 'TJRabPrwbZy45sbavfcjinPJC18kjpRTv8';
    $baseAddr = '0x4444444444444444444444444444444444444444';
    $sellAt = static function (string $ref, string $status, string $asset, string $addr, int $ageSeconds, string $channel = 'BANK') use ($pdo): void {
        $pdo->prepare("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, deposit_address, beneficiary, email, created_at)
            VALUES (?, 'OFFRAMP', ?, 'NG', 'NGN', ?, ?, 25, ?, '{\"holder_name\":\"LATE PAYER\",\"account_number\":\"0123456789\",\"bank_code\":\"100004\"}', 'late@example.com', ?)")
            ->execute([$ref, $status, $asset, $channel, $addr, date('Y-m-d H:i:s', time() - $ageSeconds)]);
    };
    $sellAt('ow-sol', 'AWAITING_DEPOSIT', 'solana:usdc', $solAddr, 600);
    $sellAt('ow-tron', 'EXPIRED', 'tron:usdt', $tronAddr, 3 * 3600);
    $sellAt('ow-base', 'AWAITING_DEPOSIT', 'base:usdc', $baseAddr, 1200);
    $sellAt('ow-old', 'EXPIRED', 'solana:usdc', $solAddr, 2 * 86400);
    $sellAt('ow-hostfi', 'EXPIRED', 'tron:usdt', $tronAddr, 3600, 'HOSTFI');
    $sellAt('ow-fresh', 'AWAITING_DEPOSIT', 'solana:usdc', $solAddr, 60);
    $sellAt('ow-perm', 'AWAITING_DEPOSIT', 'solana:usdc', $addr, 900); // a sell handed the account's dedicated address
    $tronHash = str_repeat('ab', 32);
    $switch(['type' => 'OFFRAMP', 'payment' => [], 'statuses' => ['ow-sol' => 'AWAITING_DEPOSIT', 'ow-tron' => 'EXPIRED', 'ow-base' => 'AWAITING_DEPOSIT'], 'confirm_credits' => [],
        'chain' => [$solAddr => ['balance' => 25, 'hash' => 'SoLDepositHash1111111111111111111111111111111111111111111111111111111111111111111'], $tronAddr => ['balance' => 30, 'hash' => $tronHash], $baseAddr => ['balance' => 0]]]);
    $watchState = static fn (string $ref) => $pdo->query('SELECT * FROM order_deposit_watch WHERE reference = ' . $pdo->quote($ref))->fetch() ?: [];
    $confirms = static fn () => array_values(array_filter($mockLog(), static fn ($r) => $r['path'] === '/payment/confirm' && str_starts_with((string) ($r['body']['reference'] ?? ''), 'ow-')));

    $run = watchOrderDeposits(30);
    t_check($run['checked'] === 3 && $run['seen'] === 2, 'the watcher looks at unfinished Switch sells from the last day, five minutes after they start');
    t_check(($watchState('ow-sol')['state'] ?? '') === 'SEEN' && $pdo->query("SELECT hash FROM transactions WHERE reference = 'ow-sol'")->fetchColumn() === 'SoLDepositHash1111111111111111111111111111111111111111111111111111111111111111111',
        'coins sitting on a sell address are noticed and their hash is saved on the order');
    t_check(!$watchState('ow-old') && !$watchState('ow-hostfi') && !$watchState('ow-fresh'), 'older, HostFi and brand-new orders are left alone');
    t_check(!$watchState('ow-perm'), "a sell on a dedicated address is left to the permanent-address watcher");
    t_check(($watchState('ow-base')['state'] ?? '') === 'WATCHING', 'an empty address is just watched');
    t_check($confirms() === [], 'Switch first gets five minutes to credit the deposit by itself');
    t_check(watchOrderDeposits(30)['checked'] === 0, 'each address is looked at at most every 10 minutes');

    $pdo->exec("UPDATE order_deposit_watch SET first_seen_at = '" . date('Y-m-d H:i:s', time() - 400) . "', checked_at = '" . date('Y-m-d H:i:s', time() - 700) . "'");
    $switch(['confirm_credits' => ['ow-sol']]);
    $run = watchOrderDeposits(30);
    $sent = $confirms();
    $solSent = array_values(array_filter($sent, static fn ($r) => $r['body']['reference'] === 'ow-sol'))[0] ?? [];
    t_check($run['confirmed'] === 2 && ($solSent['body']['hash'] ?? '') === 'SoLDepositHash1111111111111111111111111111111111111111111111111111111111111111111',
        'after five minutes the deposit is sent to Switch to be credited, with its hash');
    t_check($statusOf('ow-sol') === 'PROCESSING' && ($watchState('ow-sol')['state'] ?? '') === 'CREDITED' && $audits('ORDER_DEPOSIT_CREDITED') === 1, 'when Switch credits it, the order moves on by itself');
    t_check($statusOf('ow-tron') === 'EXPIRED' && (int) ($watchState('ow-tron')['attempts'] ?? 0) === 1, 'a deposit Switch still ignores waits for another try');

    $pdo->exec("UPDATE order_deposit_watch SET checked_at = '" . date('Y-m-d H:i:s', time() - 700) . "' WHERE reference = 'ow-tron'");
    watchOrderDeposits(30);
    t_check((int) ($watchState('ow-tron')['attempts'] ?? 0) === 1, 'tries are half an hour apart');
    $pdo->exec("UPDATE order_deposit_watch SET attempts = 3, last_try_at = '" . date('Y-m-d H:i:s', time() - 2000) . "', checked_at = '" . date('Y-m-d H:i:s', time() - 700) . "' WHERE reference = 'ow-tron'");
    $run = watchOrderDeposits(30);
    t_check($run['gave_up'] === 1 && ($watchState('ow-tron')['state'] ?? '') === 'GAVE_UP' && $audits('ORDER_DEPOSIT_NOT_CREDITED') === 1, 'after three tries the admin is alerted');
    $rf = array_column($openRefunds()['cases'] ?? [], null, 'key');
    t_check(isset($rf['order:ow-tron']) && ($rf['order:ow-tron']['hash'] ?? '') === $tronHash, 'and the customer shows on the Refunds page with their deposit');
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
