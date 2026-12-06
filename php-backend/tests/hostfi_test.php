<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * HostFi sell pipeline against a mock HostFi (tests/support/hostfi_mock.php) and the real routes
 * over SQLite: address → verified deposit → swap → payout → completed, plus every safety rule.
 * Run with: php tests/hostfi_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_hostfi_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
$mockState = $tmp . '/mock.json';
file_put_contents($mockState, '');
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1', '.hostfi_pool_schema_v1', '.merchant_schema_v1', '.store_schema_v1', '.store_schema_v2'] as $flag) {
    file_put_contents($tmp . '/data/' . $flag, 'test'); // MySQL DDL; tables built below instead
}
// The ready-address stock is off except in its own tests, so other tests see one address request per sell.
file_put_contents($tmp . '/data/settings.json', json_encode(['hostfi_pool_size' => 0]));
$setPool = static function (int $n) use ($tmp): void {
    $file = $tmp . '/data/settings.json';
    $s = json_decode((string) @file_get_contents($file), true) ?: [];
    $s['hostfi_pool_size'] = $n;
    file_put_contents($file, json_encode($s));
};

$mockPort = random_int(20000, 30000);
$appPort = random_int(30001, 40000);
putenv('VELCRO_TEST_BASE=' . $tmp);
putenv('HOSTFI_MOCK_STATE=' . $mockState);
putenv("HOSTFI_BASE_URL=http://127.0.0.1:{$mockPort}");
putenv('HOSTFI_CLIENT_ID=test-client');
putenv('HOSTFI_CLIENT_SECRET=test-secret');
putenv('HOSTFI_WEBHOOK_SECRET=hook-secret');
putenv('HOSTFI_FUNDS_WAIT_SECONDS=0'); // the wait for HostFi to release swapped funds
putenv('ADMIN_PASSWORD=correct-horse');
putenv('PAJ_API_KEY=');
putenv("SWITCH_BASE_URL=http://127.0.0.1:{$mockPort}");
putenv('DEVELOPER_RECIPIENT=0x' . str_repeat('cd', 20));

$appKey = str_repeat('k', 64);
file_put_contents($tmp . '/data/.app_key', $appKey); // so the test can sign email-verification tokens
// Same shape as issueReferralToken(): base64url(email|expiry) . '.' . hmac.
$refToken = static function (string $email) use ($appKey): string {
    $payload = $email . '|' . (time() + 3600);
    return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . hash_hmac('sha256', $payload, $appKey);
};

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
// Velcro Merchant: one approved store, its customers, and sign-up codes.
$pdo->exec("CREATE TABLE merchants (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, slug TEXT UNIQUE, status TEXT NOT NULL DEFAULT 'DRAFT', business_name TEXT, business_type TEXT,
    registration_number TEXT, contact_name TEXT, phone TEXT, website TEXT, monthly_volume TEXT, description TEXT, brand TEXT, pricing TEXT, terms_accepted_at TEXT, terms_ip TEXT,
    review_note TEXT, reviewed_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("INSERT INTO merchants (id, email, slug, status, business_name, brand, pricing) VALUES (1, 'shop@example.com', 'shop1', 'APPROVED', 'Shop One Ltd',
    '{\"name\":\"Shop One\",\"color\":\"#0e7c66\"}', '{\"BTC\":{\"buy\":1,\"sell\":1,\"buy_on\":true,\"sell_on\":true},\"ETH\":{\"buy\":1,\"sell\":1,\"buy_on\":false,\"sell_on\":true},\"USDT\":{\"buy\":2,\"sell\":1,\"buy_on\":true,\"sell_on\":false}}')");
$pdo->exec('CREATE TABLE store_customers (id INTEGER PRIMARY KEY, merchant_id INTEGER NOT NULL, email TEXT NOT NULL, password_hash TEXT, google_sub TEXT, name TEXT,
    token_version INTEGER NOT NULL DEFAULT 1, last_login_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (merchant_id, email), UNIQUE (merchant_id, google_sub))');
$pdo->exec('CREATE TABLE merchant_accounts (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, password_hash TEXT, google_sub TEXT UNIQUE, name TEXT, token_version INTEGER NOT NULL DEFAULT 1, last_login_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT, country TEXT, currency TEXT, asset TEXT, channel TEXT,
    amount REAL, rate REAL, fee_total REAL, fee_platform REAL, fee_developer REAL, source_amount REAL, source_currency TEXT, destination_amount REAL, destination_currency TEXT,
    deposit_address TEXT, deposit_bank_name TEXT, deposit_account_number TEXT, deposit_account_name TEXT, deposit_note TEXT, beneficiary TEXT, wallet_address TEXT, hash TEXT,
    explorer_url TEXT, callback_url TEXT, meta TEXT, email TEXT, referrer_code TEXT, referral_fee_percent REAL, receipt_sent_at TEXT,
    merchant_id INTEGER, store_customer_id INTEGER, merchant_markup_percent REAL, velcro_fee_percent REAL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE hostfi_deposits (id INTEGER PRIMARY KEY, deposit_ref TEXT NOT NULL UNIQUE, order_ref TEXT, address TEXT, currency TEXT, network TEXT, amount REAL, tx_hash TEXT,
    status TEXT DEFAULT \'RECEIVED\', ngn_amount REAL, payout_amount REAL, swap_ref TEXT, swap_pair_ref TEXT, payout_ref TEXT, payout_client_ref TEXT, payout_attempts INTEGER DEFAULT 0, note TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec("CREATE TABLE hostfi_buys (id INTEGER PRIMARY KEY, payment_ref TEXT NOT NULL UNIQUE, order_ref TEXT, ngn_amount REAL, paid_ngn REAL, currency TEXT, network TEXT, wallet TEXT,
    status TEXT DEFAULT 'RECEIVED', swap_ngn REAL, coin_amount REAL, fee_coin REAL, send_amount REAL, swap_ref TEXT, swap_pair_ref TEXT, send_ref TEXT, send_client_ref TEXT,
    send_attempts INTEGER DEFAULT 0, tx_hash TEXT, note TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE hostfi_address_pool (id INTEGER PRIMARY KEY, custom_id TEXT NOT NULL UNIQUE, hostfi_id TEXT, currency TEXT NOT NULL, network TEXT NOT NULL, address TEXT, memo TEXT,
    status TEXT NOT NULL DEFAULT 'GENERATING', order_ref TEXT, created_at TEXT, ready_at TEXT, assigned_at TEXT)");
$pdo->exec('CREATE TABLE referrers (id INTEGER PRIMARY KEY, email TEXT UNIQUE, code TEXT UNIQUE, fee_percent REAL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT)');

$log = $tmp . '/server.log';
$serve = static fn (int $port, string $router) => proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
$mock = $serve($mockPort, __DIR__ . '/support/hostfi_mock.php');
$app = $serve($appPort, __DIR__ . '/support/security_router.php');
foreach ([$mockPort, $appPort] as $port) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

function call(int $port, string $method, string $path, ?array $body = null, string $auth = '', string $extraHeaders = ''): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\n" . ($auth !== '' ? "Authorization: {$auth}\r\n" : '') . $extraHeaders,
        'content' => $body === null ? '' : json_encode($body),
        'ignore_errors' => true,
        'timeout' => 30,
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
function near(float $a, float $b, float $eps = 0.01): bool
{
    return abs($a - $b) < $eps;
}

// Webhook calls carry the secret HostFi echoes from the subscription, like the real thing.
$app_ = static fn (string $method, string $path, ?array $body = null, string $auth = '') => call($GLOBALS['appPort'], $method, $path, $body, $auth, str_starts_with($path, '/webhook/') ? "x-auth-secret: hook-secret\r\n" : '');
$mock_ = static fn (string $path, array $body = []) => call($GLOBALS['mockPort'], 'POST', $path, $body)[1];
$deposit = static fn (string $ref) => $pdo->query("SELECT * FROM hostfi_deposits WHERE deposit_ref = " . $pdo->quote($ref))->fetch();
$resetLimits = static fn () => array_map('unlink', glob($tmp . '/data/ratelimit/*') ?: []);
$order = static fn (string $ref) => $pdo->query("SELECT * FROM transactions WHERE reference = " . $pdo->quote($ref))->fetch();
$state = static fn () => $mock_('/__test/state');
$hook = static fn (string $ref, string $address, string $currency = 'BTC', float $amount = 0.001) => $app_('POST', '/webhook/hostfi', [
    'event' => 'CRYPTO_DEPOSIT',
    'data' => ['reference' => $ref, 'amount' => ['currency' => $currency, 'value' => $amount], 'metadata' => [['name' => 'address', 'value' => $address]]],
]);
$sellBtc = static fn (float $amount = 0.001, bool $pendingOk = false) => $app_('POST', '/api/hostfi/sell', [
    'asset' => 'BTC', 'network' => 'BTC', 'amount' => $amount, 'bankCode' => '100004', 'bankName' => 'OPay', 'accountNumber' => '0123456789', 'email' => 'ada@example.com',
] + ($pendingOk ? ['pending_ok' => true] : []));

try {
    // ── Catalogue and settings ──
    [, $res] = $app_('GET', '/api/settings');
    check(($res['data']['hostfi_assets'] ?? null) === ['BTC', 'ETH'], 'settings: BTC and ETH on by default, SOL/USDT/USDC off');
    check((int) ($res['data']['sell_timer_minutes']['BTC'] ?? 0) === 120, 'settings: BTC timer is 2 hours');

    [, $res] = $app_('GET', '/api/hostfi/assets');
    $btc = array_values(array_filter($res['data'] ?? [], fn ($a) => $a['symbol'] === 'BTC'))[0] ?? [];
    check(count($res['data'] ?? []) === 2 && ($btc['networks'][0]['code'] ?? '') === 'BTC' && ($btc['networks'][0]['chain'] ?? '') === 'bitcoin', 'assets: BTC on the bitcoin network, ETH listed');
    check(near((float) ($btc['ngn_per_unit'] ?? 0), 150000000 * 0.995, 1) && near((float) ($btc['usd_per_unit'] ?? 0), 100000, 1), 'assets: live-format HostFi rate (single object, string) read, 0.5% fee taken off');
    check(near((float) ($btc['ngn_per_unit_gross'] ?? 0), 150000000, 1), "assets: HostFi's own rate (before our fee) is returned for display");

    [$code, $res] = $app_('POST', '/api/hostfi/resolve', ['bankCode' => '100004', 'bankName' => 'OPay', 'accountNumber' => '0123456789']);
    check($code === 200 && ($res['data']['accountName'] ?? '') === 'ADA LOVELACE', 'resolve: account name comes from HostFi lookup');
    [$code] = $app_('POST', '/api/hostfi/resolve', ['bankCode' => '999999', 'bankName' => 'Nope Bank', 'accountNumber' => '0123456789']);
    check($code === 400, 'resolve: bank HostFi does not support is rejected');

    // ── Order creation guards ──
    [$code] = $app_('POST', '/api/hostfi/sell', ['asset' => 'SOL', 'network' => 'SOL', 'amount' => 1, 'bankCode' => '100004', 'accountNumber' => '0123456789']);
    check($code === 400, 'sell: SOL rejected while its HostFi toggle is off');
    [$code] = $sellBtc(1);
    check($code === 400, 'sell: $100,000 of BTC rejected by the $10,000 sell limit');
    [$code] = $app_('POST', '/api/hostfi/sell', ['asset' => 'BTC', 'network' => 'ERC20', 'amount' => 0.001, 'bankCode' => '100004', 'accountNumber' => '0123456789']);
    check($code === 400, 'sell: network the coin cannot be received on is rejected');

    // ── Happy path ──
    [$code, $res] = $sellBtc();
    $ref = (string) ($res['data']['reference'] ?? '');
    $addr = (string) ($res['data']['address'] ?? '');
    $row = $order($ref);
    $meta = json_decode((string) $row['meta'], true);
    check($code === 200 && $addr === 'ADDR_' . $ref && ($res['data']['expires_in'] ?? 0) === 7200, 'sell: fresh address per order (customId = order ref), 2-hour window');
    check($row['channel'] === 'HOSTFI' && $row['asset'] === 'bitcoin:btc' && $row['status'] === 'AWAITING_DEPOSIT', 'sell: order stored as a HOSTFI bitcoin:btc sell');
    check(($meta['hostfi']['bank']['bankId'] ?? '') === 'NG::100004' && ($meta['hostfi']['bank']['accountName'] ?? '') === 'ADA LOVELACE', 'sell: payout bank (HostFi id + verified name) bound to the order');

    $forgedBody = ['event' => 'CRYPTO_DEPOSIT', 'data' => ['reference' => 'forged-0']];
    [$noSecret] = call($appPort, 'POST', '/webhook/hostfi', $forgedBody);
    [$badSecret] = call($appPort, 'POST', '/webhook/hostfi', $forgedBody, '', "x-auth-secret: wrong\r\n");
    check($noSecret === 401 && $badSecret === 401, 'webhook: missing or wrong x-auth-secret is refused (401)');

    [, $res] = $hook('forged-1', $addr);
    check(($res['verified'] ?? null) === false && !$deposit('forged-1') && count($state()['swaps']) === 0, 'webhook: deposit HostFi does not know about is ignored (no swap)');

    $mock_('/__test/deposit', ['reference' => 'dep-1', 'address' => $addr, 'currency' => 'BTC', 'amount' => 0.001, 'network' => 'BTC']);
    $hook('dep-1', $addr, 'BTC', 5.0); // payload amount lies; HostFi's record (0.001) must win
    $d = $deposit('dep-1');
    $st = $state();
    check($d && $d['status'] === 'PAYOUT_PENDING' && near((float) $d['amount'], 0.001, 1e-9), 'deposit: verified with HostFi, amount taken from HostFi not the payload');
    check(count($st['swaps']) === 1 && near((float) $st['swaps'][0]['value'], 0.001, 1e-9), 'deposit: swapped exactly the received BTC to NGN');
    $payout = array_values($st['payouts'])[0] ?? [];
    check(count($st['payouts']) === 1 && near((float) ($payout['amount']['value'] ?? 0), 149200) && ($payout['recipient']['bankId'] ?? '') === 'NG::100004', 'deposit: ₦149,200 (₦150,000 − 0.5% − ₦50 payout fee) paid to the order\'s bank');
    check($order($ref)['status'] === 'PROCESSING', 'order: PROCESSING while the payout is in flight');

    $hook('dep-1', $addr);
    $st = $state();
    check(count($st['swaps']) === 1 && count($st['payouts']) === 1, 'webhook delivered twice: still one swap and one payout');

    $mock_('/__test/set', ['payout_overrides' => [$d['payout_client_ref'] => 'WITHDRAWAL_SUCCESS']]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_WITHDRAWAL', 'data' => ['clientReference' => $d['payout_client_ref'], 'status' => 'WITHDRAWAL_SUCCESS']]);
    $row = $order($ref);
    check($deposit('dep-1')['status'] === 'PAID' && $row['status'] === 'COMPLETED', 'payout webhook: deposit PAID, order COMPLETED');
    // The audit log says whose each HostFi notice is: this site (Velcro Ramp) or the other product on the account (Main Velcro).
    $lastHook = static fn (string $action) => json_decode((string) $pdo->query("SELECT details FROM audit_logs WHERE action = '{$action}' ORDER BY id DESC LIMIT 1")->fetchColumn(), true) ?: [];
    check(($lastHook('HOSTFI_WEBHOOK')['product'] ?? '') === 'Velcro Ramp', "a payout notice for one of this site's sells is logged as Velcro Ramp's");
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_WITHDRAWAL', 'data' => ['reference' => 'main-velcro-payout', 'clientReference' => 'not-ours-123', 'status' => 'WITHDRAWAL_SUCCESS']]);
    $other = $lastHook('HOSTFI_WEBHOOK_MAIN_VELCRO');
    check(($other['product'] ?? '') === 'Main Velcro' && ($other['reference'] ?? '') === 'main-velcro-payout', "a payout notice that isn't this site's is logged as Main Velcro's");
    $app_('POST', '/webhook/hostfi', ['event' => 'ASSET_SWAP', 'data' => ['transactions' => [['type' => 'CREDIT', 'reference' => 'someone-elses-swap']]]]);
    check(($lastHook('HOSTFI_WEBHOOK_MAIN_VELCRO')['event'] ?? '') === 'ASSET_SWAP', "a swap that isn't this site's is logged as Main Velcro's");
    check(near((float) $row['destination_amount'], 149200) && near((float) $row['amount'], 0.001, 1e-9) && $row['hash'] === 'tx-dep-1', 'order: real amounts and on-chain hash recorded');
    [, $res] = $app_('GET', '/api/transactions/' . $ref);
    check(($res['data']['status'] ?? '') === 'COMPLETED', 'status endpoint serves HostFi orders without asking Switch');

    // ── Safety rules ──
    $mock_('/__test/deposit', ['reference' => 'dep-2', 'address' => $addr, 'currency' => 'BTC', 'amount' => 0.002]);
    $hook('dep-2', $addr);
    check($deposit('dep-2')['status'] === 'REVIEW' && count($state()['swaps']) === 1 && $order($ref)['status'] === 'COMPLETED', 'repeat deposit to a paid order: held for review, order stays COMPLETED');

    [, $login] = $app_('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $admin = 'Bearer ' . ($login['token'] ?? '');
    [, $res] = $app_('GET', '/api/admin/hostfi', null, $admin);
    check(($res['deposits'][0]['deposit_ref'] ?? '') === 'dep-2' && ($res['environment'] ?? '') === 'live', 'admin: review queue lists the held deposit first');
    [$code] = $app_('POST', '/api/admin/hostfi/deposits/' . $deposit('dep-2')['id'] . '/retry', null, $admin);
    $st = $state();
    check($code === 200 && count($st['swaps']) === 2 && count($st['payouts']) === 2 && $deposit('dep-2')['status'] === 'PAYOUT_PENDING', 'admin "Approve & pay": held deposit swapped and paid out');

    [, $res] = $app_('POST', '/api/hostfi/sell', ['asset' => 'ETH', 'network' => 'ERC20', 'amount' => 0.01, 'bankCode' => '000013', 'bankName' => 'GTBank', 'accountNumber' => '0123456789']);
    $ethAddr = (string) ($res['data']['address'] ?? '');
    $mock_('/__test/deposit', ['reference' => 'dep-3', 'address' => $ethAddr, 'currency' => 'USDT', 'amount' => 20]);
    $hook('dep-3', $ethAddr, 'USDT', 20);
    check($deposit('dep-3')['status'] === 'REVIEW' && str_contains((string) $deposit('dep-3')['note'], 'USDT'), 'wrong coin sent to an ETH order: held for review');

    [, $res] = $sellBtc();
    $lateRef = (string) $res['data']['reference'];
    $app_('POST', '/api/cancel', ['reference' => $lateRef]);
    check($order($lateRef)['status'] === 'CANCELLED', 'user pressed "Start over": order CANCELLED');
    $mock_('/__test/deposit', ['reference' => 'dep-4', 'address' => $res['data']['address'], 'currency' => 'BTC', 'amount' => 0.001]);
    $hook('dep-4', $res['data']['address']);
    check($deposit('dep-4')['status'] === 'PAYOUT_PENDING' && $order($lateRef)['status'] === 'PROCESSING', 'late deposit to a cancelled order: still paid to that order\'s bank');

    // HostFi may temporarily hold naira from a swap; keep it retryable without losing the payout.
    $mock_('/__test/set', ['held' => ['NGN' => 1000]]);
    [, $res] = $sellBtc();
    $mock_('/__test/deposit', ['reference' => 'dep-held', 'address' => $res['data']['address'], 'currency' => 'BTC', 'amount' => 0.001]);
    $hook('dep-held', $res['data']['address']);
    check($deposit('dep-held')['status'] === 'SWAPPED' && str_contains((string) $deposit('dep-held')['note'], 'briefly holding'),
        'naira still held after the swap: payout remains SWAPPED for automatic retry, not marked failed');
    $mock_('/__test/set', ['held' => []]);

    // ── Payouts: never paid twice, re-payout only once HostFi confirms the last one failed ──
    $retry = static fn (array $d) => $app_('POST', '/api/admin/hostfi/deposits/' . $d['id'] . '/retry', null, $admin);
    $mock_('/__test/set', ['fail_payouts' => true]);
    [, $res] = $sellBtc();
    $mock_('/__test/deposit', ['reference' => 'dep-5', 'address' => $res['data']['address'], 'currency' => 'BTC', 'amount' => 0.001]);
    $hook('dep-5', $res['data']['address']);
    check($deposit('dep-5')['status'] === 'PAYOUT_UNCERTAIN' && (int) $deposit('dep-5')['payout_attempts'] === 1, 'payout request errors: PAYOUT_UNCERTAIN (not retried blind), swap kept');
    $mock_('/__test/set', ['fail_payouts' => false]);
    $payoutsBefore = count($state()['payouts']);
    [$code] = $retry($deposit('dep-5'));
    check($code === 400 && $deposit('dep-5')['status'] === 'PAYOUT_UNCERTAIN' && count($state()['payouts']) === $payoutsBefore,
        'retry right after an errored request: refused, nothing sent (HostFi could still create the first one)');
    $pdo->exec("UPDATE hostfi_deposits SET updated_at = '" . gmdate('Y-m-d H:i:s', time() - 700) . "' WHERE deposit_ref = 'dep-5'");
    $retry($deposit('dep-5'));
    check($deposit('dep-5')['status'] === 'PAYOUT_PENDING' && count($state()['swaps']) === 5 && count($state()['payouts']) === $payoutsBefore + 1, 'admin retry after HostFi has no record of attempt 1: one new payout, no second swap');

    $d5 = $deposit('dep-5');
    $mock_('/__test/set', ['payout_overrides' => [$d5['payout_client_ref'] => 'WITHDRAWAL_FAILED']]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_WITHDRAWAL', 'data' => ['clientReference' => $d5['payout_client_ref']]]);
    $payoutsBefore = count($state()['payouts']);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_WITHDRAWAL', 'data' => ['clientReference' => $d5['payout_client_ref']]]);
    $app_('GET', '/api/transactions/' . $d5['order_ref']);
    check($deposit('dep-5')['status'] === 'PAYOUT_FAILED' && count($state()['payouts']) === $payoutsBefore, 'payout failure webhook: PAYOUT_FAILED, nothing re-sent automatically');
    $retry($deposit('dep-5'));
    $d5 = $deposit('dep-5');
    $payouts = array_values($state()['payouts']);
    check($d5['status'] === 'PAYOUT_PENDING' && (int) $d5['payout_attempts'] === 3 && count($payouts) === $payoutsBefore + 1 && near((float) end($payouts)['amount']['value'], 149200), 'admin re-payout after a confirmed failure: same ₦149,200, new attempt reference');

    // HostFi actually paid, but we think it failed (e.g. a lost webhook): retry must not pay again.
    $mock_('/__test/set', ['payout_overrides' => [$d5['payout_client_ref'] => 'WITHDRAWAL_SUCCESS']]);
    $pdo->exec("UPDATE hostfi_deposits SET status = 'PAYOUT_FAILED' WHERE id = " . (int) $d5['id']);
    $payoutsBefore = count($state()['payouts']);
    [, $res] = $retry($deposit('dep-5'));
    check(($res['outcome'] ?? '') === 'already_paid' && $deposit('dep-5')['status'] === 'PAID' && count($state()['payouts']) === $payoutsBefore, 'retry when HostFi shows the last payout succeeded: marked PAID, nothing re-sent');

    // ── Swaps HostFi finishes later: payout waits for the swap webhook ──
    $mock_('/__test/set', ['swap_status' => 'PENDING']);
    [, $res] = $sellBtc();
    $mock_('/__test/deposit', ['reference' => 'dep-6', 'address' => $res['data']['address'], 'currency' => 'BTC', 'amount' => 0.001]);
    $payoutsBefore = count($state()['payouts']);
    $hook('dep-6', $res['data']['address']);
    $d6 = $deposit('dep-6');
    check($d6['status'] === 'SWAP_PENDING' && count($state()['payouts']) === $payoutsBefore, 'pending swap: no payout until HostFi confirms the swap');
    $swapHook = ['transactions' => [['reference' => $d6['swap_ref'], 'swapPairReference' => $d6['swap_pair_ref'], 'type' => 'CREDIT', 'status' => 'SUCCESS', 'amount' => ['currency' => 'NGN', 'value' => 9999999]]]];
    $app_('POST', '/webhook/hostfi', $swapHook);
    check($deposit('dep-6')['status'] === 'SWAP_PENDING' && count($state()['payouts']) === $payoutsBefore, 'swap webhook claiming SUCCESS is ignored while HostFi still shows the swap pending');
    $mock_('/__test/set', ['swap_overrides' => [$d6['swap_ref'] => 'SUCCESS'], 'swap_status' => 'SUCCESS']);
    $app_('POST', '/webhook/hostfi', $swapHook);
    $paid = array_values(array_filter($state()['payouts'], fn ($p) => str_starts_with($p['clientReference'], $d6['order_ref'])));
    check($deposit('dep-6')['status'] === 'PAYOUT_PENDING' && count($paid) === 1 && near((float) $paid[0]['amount']['value'], 149200), "swap webhook after HostFi confirms: paid from HostFi's ₦150,000, not the payload's ₦9,999,999");

    // ── Customer view and customer retry (History / order screen) ──
    $ref6 = $d6['order_ref'];
    $mock_('/__test/set', ['payout_overrides' => [$deposit('dep-6')['payout_client_ref'] => 'WITHDRAWAL_FAILED']]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_WITHDRAWAL', 'data' => ['clientReference' => $deposit('dep-6')['payout_client_ref']]]);
    [, $res] = $app_('GET', '/api/transactions/' . $ref6);
    $prog = $res['data']['hostfi_progress'][0] ?? [];
    check(($prog['converted'] ?? '') === 'done' && ($prog['payout'] ?? '') === 'failed' && ($prog['can_retry'] ?? false) === true, 'order progress shows received → converted → payout failed, retry offered');
    check(!str_contains(json_encode($res['data']['hostfi_progress']), '0123456789') && !isset($prog['payout_client_ref']), 'progress exposes no bank account or internal payout references');
    [$code, $res] = $app_('GET', '/api/transactions?email=ada@example.com');
    check($code === 401 && empty($res['data']), 'History by email alone is refused (needs the emailed code)');
    [$code] = call($appPort, 'GET', '/api/transactions?email=ada@example.com', null, '', 'X-Ref-Token: ' . $refToken('someone.else@example.com') . "
");
    check($code === 401, "another email's verification token cannot open this history");
    [$code] = call($appPort, 'GET', '/api/transactions?email=ada@example.com', null, '', 'X-Ref-Token: ' . substr($refToken('ada@example.com'), 0, -2) . "xx
");
    check($code === 401, 'a tampered token is refused');
    [$code, $res] = call($appPort, 'GET', '/api/transactions?email=ADA@example.com', null, '', 'X-Ref-Token: ' . $refToken('ada@example.com') . "
");
    check($code === 200, 'verified email sees its history (email case ignored)');
    $listed = array_values(array_filter($res['data'] ?? [], fn ($t) => $t['reference'] === $ref6))[0] ?? [];
    check(($listed['hostfi_progress'][0]['payout'] ?? '') === 'failed', 'History list carries the same progress');

    $payoutsBefore = count($state()['payouts']);
    // Someone tries to redirect the retry to another account: those fields are ignored.
    [$code, $res] = $app_('POST', '/api/hostfi/orders/' . $ref6 . '/retry', ['accountNumber' => '9999999999', 'bankCode' => '000013', 'amount' => 5000000]);
    $payouts = array_values($state()['payouts']);
    $new = end($payouts);
    check($code === 200 && count($payouts) === $payoutsBefore + 1 && ($res['data']['progress'][0]['payout'] ?? '') === 'pending', 'customer retry: payout re-sent, progress back to pending');
    check(($new['recipient']['accountNumber'] ?? '') === '0123456789' && ($new['recipient']['bankId'] ?? '') === 'NG::100004' && near((float) $new['amount']['value'], 149200), "customer retry pays the order's own bank and amount; other account/amount in the request ignored");
    [$code] = $app_('POST', '/api/hostfi/orders/' . $ref6 . '/retry');
    check($code === 429 && count($state()['payouts']) === $payoutsBefore + 1, 'second retry within 5 minutes is refused');
    [$code] = $app_('POST', '/api/hostfi/orders/' . $ref . '/retry');
    check($code === 400 || $code === 429, 'retry on an order with no failed payout does nothing');

    // ── Status checks never move money ──
    [, $res] = $sellBtc();
    $pdo->exec("INSERT INTO hostfi_deposits (deposit_ref, order_ref, address, currency, amount, status) VALUES ('dep-7', " . $pdo->quote($res['data']['reference']) . ", 'x', 'BTC', 0.001, 'RECEIVED')");
    $swapsBefore = count($state()['swaps']);
    $app_('GET', '/api/transactions/' . $res['data']['reference']);
    check($deposit('dep-7')['status'] === 'RECEIVED' && count($state()['swaps']) === $swapsBefore, 'status endpoint is read-only: no swap or payout triggered');

    // ── Address made in the background: the first reply has none, so it is read back ──
    $mock_('/__test/set', ['async_addresses' => true]);
    $resetLimits();
    [$code, $res] = $sellBtc();
    $asyncRef = (string) ($res['data']['reference'] ?? '');
    $sent = end($state()['address_requests']);
    check($code === 200 && ($res['data']['address'] ?? '') === 'ADDR_' . $asyncRef && $order($asyncRef)['deposit_address'] === 'ADDR_' . $asyncRef,
        'address made in the background: sell reads it back and still issues it');
    check(($sent['async'] ?? null) === false, 'address request asks HostFi for the address now (async: false)');
    $mock_('/__test/set', ['async_addresses' => false]);
    $resetLimits();

    // ── Address still being generated, page can't wait (older store pages): clear error, order cancelled ──
    $mock_('/__test/set', ['empty_addresses' => true]);
    [$code, $res] = $sellBtc();
    $lastSell = $pdo->query("SELECT reference, status FROM transactions WHERE channel = 'HOSTFI' AND type = 'OFFRAMP' ORDER BY id DESC LIMIT 1")->fetch();
    $failEntry = json_decode((string) $pdo->query("SELECT details FROM audit_logs WHERE action = 'HOSTFI_SELL_FAILED' ORDER BY id DESC LIMIT 1")->fetchColumn(), true) ?: [];
    check($code >= 400 && ($res['message'] ?? '') === 'Could not create your deposit address. Please try again.'
        && ($lastSell['status'] ?? '') === 'CANCELLED' && str_contains((string) ($failEntry['error'] ?? ''), 'still generating'),
        'address not ready, page cannot wait: customer gets our own error, the half-made order is cancelled');
    $resetLimits();

    // ── Address still being generated after the wait: the order is kept and the page waits for it ──
    [$code, $res] = $sellBtc(0.001, true);
    $pendingRef = (string) ($res['data']['reference'] ?? '');
    check($code === 200 && ($res['data']['pending'] ?? false) === true && array_key_exists('address', $res['data'] ?? []) && $res['data']['address'] === null
        && $pendingRef !== '' && (string) ($order($pendingRef)['deposit_address'] ?? '') === '',
        'address not ready in time: order saved, customer told it is being created');
    [, $poll] = $app_('GET', "/api/hostfi/orders/{$pendingRef}/address");
    check(($poll['data']['pending'] ?? false) === true, 'address poll: still pending while HostFi has no address');
    $mock_('/__test/set', ['empty_addresses' => false]);

    // ── ADDRESS_GENERATED webhook: confirmed against HostFi's record, the waiting order gets it ──
    $mock_('/__test/set', ['identifier_lookup' => true]);
    $app_('POST', '/webhook/hostfi', ['event' => 'ADDRESS_GENERATED', 'data' => ['id' => 'job-' . $pendingRef, 'identifier' => $pendingRef, 'address' => 'ADDR_' . $pendingRef]]);
    check($order($pendingRef)['deposit_address'] === 'ADDR_' . $pendingRef, 'ADDRESS_GENERATED webhook: the waiting order gets its address');
    [, $poll] = $app_('GET', "/api/hostfi/orders/{$pendingRef}/address");
    check(($poll['data']['pending'] ?? true) === false && ($poll['data']['address'] ?? '') === 'ADDR_' . $pendingRef,
        'address poll: returns the address once it is ready');
    $app_('POST', '/webhook/hostfi', ['event' => 'ADDRESS_GENERATED', 'data' => ['id' => 'job-' . $pendingRef, 'identifier' => $pendingRef, 'address' => 'ATTACKER_ADDR']]);
    check($order($pendingRef)['deposit_address'] === 'ADDR_' . $pendingRef, 'ADDRESS_GENERATED webhook: never replaces an address already given');
    $mock_('/__test/set', ['identifier_lookup' => false]);
    $resetLimits();

    // ── No webhook arrives: the address poll asks HostFi itself ──
    $mock_('/__test/set', ['empty_addresses' => true]);
    [, $res] = $sellBtc(0.001, true);
    $pollRef = (string) ($res['data']['reference'] ?? '');
    $mock_('/__test/set', ['empty_addresses' => false, 'identifier_lookup' => true]);
    [, $poll] = $app_('GET', "/api/hostfi/orders/{$pollRef}/address");
    check($pollRef !== '' && ($poll['data']['address'] ?? '') === 'ADDR_' . $pollRef && $order($pollRef)['deposit_address'] === 'ADDR_' . $pollRef,
        'no webhook: the address poll fetches it from HostFi and saves it');
    $mock_('/__test/set', ['identifier_lookup' => false]);
    // Close these two unpaid test orders, or the 3-unpaid-orders guard refuses the orders below.
    $pdo->exec("UPDATE transactions SET status = 'CANCELLED' WHERE reference IN (" . $pdo->quote($pendingRef) . ', ' . $pdo->quote($pollRef) . ')');
    $resetLimits();

    // ── HostFi's real slow path: id only, no lookup works, ADDRESS_CREATED webhook without our customId ──
    $mock_('/__test/set', ['async_no_lookup' => true]);
    [, $res] = $sellBtc(0.001, true);
    $slowRef = (string) ($res['data']['reference'] ?? '');
    $mock_('/__test/set', ['async_no_lookup' => false]);
    $app_('POST', '/webhook/hostfi', ['event' => 'ADDRESS_CREATED', 'data' => ['id' => 'job-' . $slowRef, 'address' => 'SLOW_' . $slowRef, 'currency' => 'BTC', 'network' => 'BTC']]);
    $hookLog = $pdo->query("SELECT details FROM audit_logs WHERE action = 'HOSTFI_ADDRESS_WEBHOOK' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check($slowRef !== '' && ($res['data']['pending'] ?? false) === true && $order($slowRef)['deposit_address'] === 'SLOW_' . $slowRef && str_contains((string) $hookLog, 'SLOW_'),
        'ADDRESS_CREATED webhook without our customId: order found by HostFi id, address saved, webhook body logged');
    $pdo->exec("UPDATE transactions SET status = 'CANCELLED' WHERE reference = " . $pdo->quote($slowRef));
    $resetLimits();

    // ── HostFi's id can't be looked up ("Sub address not found"), our customId can ──
    $mock_('/__test/set', ['identifier_lookup' => true]);
    [$code, $res] = $sellBtc();
    $idRef = (string) ($res['data']['reference'] ?? '');
    check($code === 200 && ($res['data']['address'] ?? '') === 'ADDR_' . $idRef,
        'address lookup by HostFi id fails: read back by our customId and still issued');
    $mock_('/__test/set', ['identifier_lookup' => false]);
    $resetLimits();

    // ── HostFi refuses the create call itself: Audit Logs say so, with HostFi's words ──
    $mock_('/__test/set', ['refuse_addresses' => true]);
    [$code, $res] = $sellBtc();
    $failEntry = json_decode((string) $pdo->query("SELECT details FROM audit_logs WHERE action = 'HOSTFI_SELL_FAILED' ORDER BY id DESC LIMIT 1")->fetchColumn(), true) ?: [];
    $err = (string) ($failEntry['error'] ?? '');
    check($code >= 400 && str_contains($err, 'refused to create the address (POST') && str_contains($err, 'Sub address not found'),
        'create refused: Audit Logs name the failing call and HostFi\'s error');
    $mock_('/__test/set', ['refuse_addresses' => false]);
    $resetLimits();

    // ── Any amount: no amount on the order, the payout follows what arrives ──
    [$code, $res] = $app_('POST', '/api/hostfi/sell', ['asset' => 'BTC', 'network' => 'BTC', 'bankCode' => '100004', 'bankName' => 'OPay', 'accountNumber' => '0123456789']);
    $openRef = (string) ($res['data']['reference'] ?? '');
    check($code === 200 && $openRef !== '' && array_key_exists('estimate_ngn', $res['data']) && $res['data']['estimate_ngn'] === null, 'sell with no amount: address issued, no estimate');
    $payoutsBefore = count($state()['payouts']);
    $mock_('/__test/deposit', ['reference' => 'dep-open', 'address' => $res['data']['address'], 'currency' => 'BTC', 'amount' => 0.002]);
    $hook('dep-open', $res['data']['address'], 'BTC', 0.002);
    $paid = array_values(array_slice($state()['payouts'], $payoutsBefore));
    check(count($paid) === 1 && near((float) $paid[0]['amount']['value'], 298450) && near((float) $order($openRef)['amount'], 0.002, 1e-9),
        'no-amount order: 0.002 BTC arrives, ₦298,450 paid (₦300,000 − 0.5% − ₦50), order records 0.002 BTC');

    // ── Buys: naira in, SOL out (mock: 1 SOL = ₦300,000; network fee 0.003 SOL, min 0.006) ──
    $resetLimits(); // this file makes more orders than one IP may in 10 minutes
    $mock_('/__test/set', ['payout_status' => 'WITHDRAWAL_PENDING', 'fail_payouts' => false]);
    $solWallet = '7xKXtg2CW87d97TXJSDpbD5jBkheTqA83TZRuJosgAsU';
    $buy = static fn (string $ref) => $pdo->query("SELECT * FROM hostfi_buys WHERE payment_ref = " . $pdo->quote($ref))->fetch();
    [, $res] = $app_('GET', '/api/settings');
    check(($res['data']['hostfi_buy_assets'] ?? null) === [], 'buys: HostFi buys off until switched on');
    [$code] = $app_('POST', '/api/admin/settings', ['routes' => ['buy:hostfi:SOL' => true]], $admin);
    [, $res] = $app_('GET', '/api/settings');
    check($code === 200 && ($res['data']['hostfi_buy_assets'] ?? null) === ['SOL'], 'admin switch: SOL buys on through HostFi');
    [, $res] = $app_('GET', '/api/hostfi/buy-assets');
    $solBuy = $res['data'][0] ?? [];
    check(($solBuy['symbol'] ?? '') === 'SOL' && ($solBuy['networks'][0]['code'] ?? '') === 'SOL' && near((float) ($solBuy['networks'][0]['fee'] ?? 0), 0.003, 1e-9)
        && near((float) ($solBuy['coin_per_ngn'] ?? 0), 0.995 / 300000, 1e-12), 'buy-assets: SOL, its network fee, and coins per naira after our 0.5%');
    [$code] = $app_('POST', '/api/hostfi/buy', ['asset' => 'BTC', 'network' => 'BTC', 'wallet' => 'bc1qw4pgwsc7d9f9w55xjzqgtpnevrzp0x72j5hc6v', 'amount' => 30000]);
    check($code === 400, 'buy: coin that is switched off is refused');
    [$code] = $app_('POST', '/api/hostfi/buy', ['asset' => 'SOL', 'network' => 'SOL', 'wallet' => '0x12345', 'amount' => 30000]);
    check($code === 400, 'buy: invalid wallet address refused');
    [$code, $res] = $app_('POST', '/api/hostfi/buy', ['asset' => 'SOL', 'network' => 'SOL', 'wallet' => $solWallet, 'amount' => 500]);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'Minimum'), 'buy: amount too small to cover the network fee is refused with the minimum');
    [$code, $res] = $app_('POST', '/api/hostfi/buy', ['asset' => 'SOL', 'network' => 'SOL', 'wallet' => $solWallet, 'amount' => 30000, 'email' => 'ada@example.com']);
    $buyRef = (string) ($res['data']['reference'] ?? '');
    $acctNo = (string) ($res['data']['account_number'] ?? '');
    check($code === 200 && $buyRef !== '' && strlen($acctNo) === 10 && near((float) ($res['data']['estimate'] ?? 0), 0.09633416, 1e-9) && $order($buyRef)['type'] === 'ONRAMP',
        "buy: naira account issued; estimate 0.09633416 SOL (₦30,000 − HostFi's ₦50 − 0.5% → 0.0993342 − 0.003 fee)");

    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_DEPOSIT', 'data' => ['reference' => 'pay-fake', 'amount' => ['currency' => 'NGN', 'value' => 9999999]]]);
    check($pdo->query("SELECT COUNT(*) FROM hostfi_buys")->fetchColumn() == 0, 'fiat webhook HostFi does not confirm: nothing recorded, nothing swapped');

    $before = $state();
    $mock_('/__test/deposit', ['reference' => 'pay-1', 'currency' => 'NGN', 'amount' => 30000, 'customId' => $buyRef]);
    $hook2 = static fn () => $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_DEPOSIT', 'data' => ['reference' => 'pay-1', 'amount' => ['currency' => 'NGN', 'value' => 9999999]]]);
    $hook2();
    $st = $state();
    $swap = end($st['swaps']);
    $sent = array_values(array_slice($st['payouts'], count($before['payouts'])));
    check(($swap['from'] ?? '') === 'NGN' && near((float) $swap['value'], 29850) && near((float) $swap['ngn'], 0.0995, 1e-9),
        "buy payment: HostFi's ₦30,000 (not the payload's) recorded; ₦29,850 swapped to 0.0995 SOL, our 0.5% kept in naira");
    check(count($sent) === 1 && near((float) $sent[0]['amount']['value'], 0.09649999, 1e-9) && ($sent[0]['recipient']['accountNumber'] ?? '') === $solWallet
        && ($sent[0]['recipient']['network'] ?? '') === 'SOL' && ($sent[0]['amount']['currency'] ?? '') === 'SOL', 'buy: 0.0965 SOL (swap − network fee) sent to the order\'s wallet on SOL');
    check($buy('pay-1')['status'] === 'SEND_PENDING' && $order($buyRef)['status'] === 'PROCESSING', 'buy: send pending, order PROCESSING');
    $hook2();
    $st2 = $state();
    check(count($st2['swaps']) === count($st['swaps']) && count($st2['payouts']) === count($st['payouts']), 'fiat webhook delivered twice: still one swap and one send');

    $app_('POST', '/webhook/hostfi', ['event' => 'CRYPTO_WITHDRAWAL', 'data' => ['clientReference' => $buy('pay-1')['send_client_ref'], 'status' => 'WITHDRAWAL_IN_PROGRESS']]);
    check($buy('pay-1')['status'] === 'SEND_PENDING', 'crypto payout webhook "in progress": still sending');
    // Like live HostFi: its API still says pending when the (secret-carrying) success webhook arrives.
    $app_('POST', '/webhook/hostfi', ['event' => 'CRYPTO_WITHDRAWAL', 'data' => ['clientReference' => $buy('pay-1')['send_client_ref'], 'status' => 'WITHDRAWAL_SUCCESS']]);
    $o = $order($buyRef);
    check($buy('pay-1')['status'] === 'SENT' && $o['status'] === 'COMPLETED' && near((float) $o['destination_amount'], 0.09649999, 1e-9) && near((float) $o['amount'], 30000)
        && str_starts_with((string) $o['hash'], 'chain-tx-'), 'crypto payout webhook: SENT, order COMPLETED with naira paid, SOL sent and on-chain hash');
    [, $res] = $app_('GET', '/api/transactions/' . $buyRef);
    $prog = $res['data']['hostfi_progress'][0] ?? [];
    check(($prog['kind'] ?? '') === 'buy' && ($prog['payout'] ?? '') === 'done' && near((float) ($prog['payout_amount'] ?? 0), 0.09649999, 1e-9) && !isset($prog['wallet']),
        'buy progress: paid → converted → sent, in the sell shape');

    // A second order, paid without our customId: matched by the account it was paid into.
    [, $res] = $app_('POST', '/api/hostfi/buy', ['asset' => 'SOL', 'network' => 'SOL', 'wallet' => $solWallet, 'amount' => 30000]);
    $buyRef2 = (string) $res['data']['reference'];
    $mock_('/__test/set', ['fail_payouts' => false, 'payout_status' => 'WITHDRAWAL_FAILED']);
    $mock_('/__test/deposit', ['reference' => 'pay-2', 'currency' => 'NGN', 'amount' => 30000, 'recipientAccountNumber' => $res['data']['account_number']]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_DEPOSIT', 'data' => ['reference' => 'pay-2']]);
    check($buy('pay-2')['order_ref'] === $buyRef2 && $buy('pay-2')['status'] === 'SEND_FAILED', 'payment matched by its account number; HostFi send failed → SEND_FAILED, nothing re-sent');
    [, $res] = $app_('GET', '/api/transactions/' . $buyRef2);
    check(($res['data']['hostfi_progress'][0]['can_retry'] ?? false) === true, 'buy progress offers a retry after a failed send');
    $mock_('/__test/set', ['payout_status' => 'WITHDRAWAL_PENDING']);
    $countBefore = count($state()['payouts']);
    [$code] = $app_('POST', '/api/hostfi/orders/' . $buyRef2 . '/retry', ['wallet' => 'AttackerWa11etAddressXXXXXXXXXXXXXXXXXXXXXX', 'amount' => 99]);
    $last = array_values($state()['payouts']);
    $last = end($last);
    check($code === 200 && count($state()['payouts']) === $countBefore + 1 && ($last['recipient']['accountNumber'] ?? '') === $solWallet && near((float) $last['amount']['value'], 0.09649999, 1e-9)
        && $buy('pay-2')['status'] === 'SEND_PENDING' && count($state()['swaps']) === count($st2['swaps']) + 1,
        "customer retry: same 0.0965 SOL re-sent to the order's own wallet, no second swap; wallet/amount in the request ignored");

    // A payment too small to send after the network fee is held, not swapped.
    [, $res] = $app_('POST', '/api/hostfi/buy', ['asset' => 'SOL', 'network' => 'SOL', 'wallet' => $solWallet, 'amount' => 30000]);
    $swapsBefore = count($state()['swaps']);
    $mock_('/__test/deposit', ['reference' => 'pay-3', 'currency' => 'NGN', 'amount' => 500, 'customId' => $res['data']['reference']]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_DEPOSIT', 'data' => ['reference' => 'pay-3']]);
    check($buy('pay-3')['status'] === 'REVIEW' && count($state()['swaps']) === $swapsBefore, '₦500 payment: too small after the network fee, held for review, nothing swapped');

    // HostFi keeps ₦50 of the transfer: the customer is shown the ₦5,000 they sent, ₦4,950 is converted.
    [, $res] = $app_('POST', '/api/hostfi/buy', ['asset' => 'SOL', 'network' => 'SOL', 'wallet' => $solWallet, 'amount' => 5000]);
    $buyRefFee = (string) $res['data']['reference'];
    $mock_('/__test/deposit', ['reference' => 'pay-fee', 'currency' => 'NGN', 'amount' => 4950, 'fee' => 50, 'customId' => $buyRefFee]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_DEPOSIT', 'data' => ['reference' => 'pay-fee']]);
    $swaps = $state()['swaps'];
    [, $res] = $app_('GET', '/api/transactions/' . $buyRefFee);
    check(near((float) $buy('pay-fee')['paid_ngn'], 5000) && near((float) $buy('pay-fee')['ngn_amount'], 4950) && near((float) end($swaps)['value'], 4925.25)
        && near((float) $order($buyRefFee)['amount'], 5000) && near((float) ($res['data']['hostfi_progress'][0]['amount'] ?? 0), 5000),
        "HostFi's ₦50 receiving fee: order and progress show the ₦5,000 sent; ₦4,950 − 0.5% = ₦4,925.25 converted");
    $pdo->exec("UPDATE hostfi_buys SET paid_ngn = NULL WHERE payment_ref = 'pay-fee'");
    $app_('GET', '/api/transactions/' . $buyRefFee);
    $app_('POST', '/webhook/hostfi', ['event' => 'CRYPTO_WITHDRAWAL', 'data' => ['clientReference' => $buy('pay-fee')['send_client_ref']]]);
    check(near((float) $buy('pay-fee')['paid_ngn'], 5000), 'payment recorded before the fee was stored: fee read back from HostFi');

    // HostFi holds freshly swapped coin for a few minutes; the send waits, then goes by itself.
    [, $res] = $app_('POST', '/api/hostfi/buy', ['asset' => 'SOL', 'network' => 'SOL', 'wallet' => $solWallet, 'amount' => 30000]);
    $buyRef4 = (string) $res['data']['reference'];
    $mock_('/__test/set', ['held' => ['SOL' => 1000]]);
    $payoutsBefore = count($state()['payouts']);
    $mock_('/__test/deposit', ['reference' => 'pay-4', 'currency' => 'NGN', 'amount' => 30000, 'customId' => $buyRef4]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_DEPOSIT', 'data' => ['reference' => 'pay-4']]);
    check($buy('pay-4')['status'] === 'SEND_WAITING' && count($state()['payouts']) === $payoutsBefore && $order($buyRef4)['status'] === 'PROCESSING',
        'coin held by HostFi: send refused for funds → SEND_WAITING, nothing sent, order still processing');
    [, $res] = $app_('GET', '/api/transactions/' . $buyRef4);
    check(($res['data']['hostfi_progress'][0]['payout'] ?? '') === 'pending' && $buy('pay-4')['status'] === 'SEND_WAITING' && count($state()['payouts']) === $payoutsBefore,
        'order viewed while still held: shows sending, nothing sent');
    $mock_('/__test/set', ['held' => []]);
    $app_('GET', '/api/transactions/' . $buyRef4);
    $last = array_values($state()['payouts']);
    $last = end($last);
    check($buy('pay-4')['status'] === 'SEND_PENDING' && count($state()['payouts']) === $payoutsBefore + 1
        && ($last['recipient']['accountNumber'] ?? '') === $solWallet && near((float) $last['amount']['value'], 0.09649999, 1e-9),
        "coin released: the next check sends the same 0.0965 SOL to the order's wallet");
    $app_('GET', '/api/transactions/' . $buyRef4);
    check(count($state()['payouts']) === $payoutsBefore + 1, 'viewing again never sends twice');

    // HostFi says SUCCESS while the transaction isn't confirmed on chain (a made-up signature the
    // network doesn't know): the customer sees "sent" with an explorer link, not "confirmed".
    $sig = str_repeat('5Kq', 29);
    $mock_('/__test/set', ['tx_ids' => [$buy('pay-4')['send_client_ref'] => $sig], 'payout_overrides' => [$buy('pay-4')['send_client_ref'] => 'WITHDRAWAL_SUCCESS']]);
    $app_('POST', '/webhook/hostfi', ['event' => 'CRYPTO_WITHDRAWAL', 'data' => ['clientReference' => $buy('pay-4')['send_client_ref'], 'status' => 'WITHDRAWAL_SUCCESS']]);
    [, $res] = $app_('GET', '/api/transactions/' . $buyRef4);
    $p4 = $res['data']['hostfi_progress'][0] ?? [];
    check($buy('pay-4')['status'] === 'SEND_PENDING' && ($p4['payout'] ?? '') === 'sent' && ($p4['explorer_url'] ?? '') === 'https://solscan.io/tx/' . $sig
        && $order($buyRef4)['status'] === 'PROCESSING', 'HostFi success but not confirmed on chain: shown as sent with explorer link, order not completed yet');

    // Customer pastes their deposit hash on a HostFi sell (HostFi sometimes misses deposits): kept on the order, nothing moves.
    [, $res] = $sellBtc();
    $hashRef = (string) $res['data']['reference'];
    $payoutsBefore = count($state()['payouts']);
    [$code] = $app_('POST', '/api/confirm', ['reference' => $hashRef, 'hash' => 'not a hash']);
    check($code === 400, 'deposit hash report: junk refused');
    $txHash = str_repeat('ab12', 16);
    [$code, $res] = $app_('POST', '/api/confirm', ['reference' => $hashRef, 'hash' => $txHash]);
    $meta = json_decode((string) $order($hashRef)['meta'], true);
    check($code === 200 && str_contains((string) ($res['message'] ?? ''), 'passed your transaction') && ($meta['hostfi']['reported_hashes'][0]['hash'] ?? '') === $txHash
        && $order($hashRef)['status'] === 'AWAITING_DEPOSIT' && count($state()['payouts']) === $payoutsBefore,
        'deposit hash report: stored on the order for the admin, order and money untouched');

    // ── A store order (Velcro Merchant): BTC through HostFi with the merchant's 1% on top of our 0.5% ──
    $shopper = 'shopper@example.com';
    $pdo->prepare('INSERT INTO otps (otp_key, code, expires_at, attempts) VALUES (?, ?, ?, 0)')
        ->execute(['stsu1:' . substr(hash('sha256', $shopper), 0, 40), '123456', (int) (microtime(true) * 1000) + 300000]);
    [, $res] = $app_('POST', '/api/store/shop1/auth/signup', ['email' => $shopper, 'otp' => '123456', 'password' => 'Shopper123']);
    $shopToken = (string) ($res['data']['token'] ?? '');
    $btcWallet = 'bc1qw4pgwsc7d9f9w55xjzqgtpnevrzp0x72j5hc6v';
    $storeBuy = ['store' => 'shop1', 'asset' => 'BTC', 'network' => 'BTC', 'wallet' => $btcWallet, 'amount' => 30000];
    [$c] = $app_('POST', '/api/hostfi/buy', $storeBuy);
    check($c === 401, 'store order: needs the store customer to be signed in');
    $shopCall = static fn (array $body) => call($GLOBALS['appPort'], 'POST', '/api/hostfi/buy', $body, '', "X-Store-Token: {$shopToken}\r\n");
    [$c] = $shopCall(['asset' => 'SOL', 'network' => 'SOL', 'wallet' => $solWallet] + $storeBuy);
    [$c2] = $shopCall(['asset' => 'ETH', 'network' => 'ERC20', 'wallet' => '0x' . str_repeat('ab', 20)] + $storeBuy);
    check($c === 400 && $c2 === 400, 'store order: SOL refused (PAJ coin on stores), ETH refused (store switched ETH buys off)');
    [$c, $res] = $shopCall($storeBuy);
    $storeRef = (string) ($res['data']['reference'] ?? '');
    $so = $order($storeRef);
    $soMeta = json_decode((string) ($so['meta'] ?? ''), true) ?: [];
    check($c === 200 && (int) $so['merchant_id'] === 1 && (int) $so['store_customer_id'] > 0 && (float) $so['merchant_markup_percent'] == 1.0 && (float) $so['velcro_fee_percent'] == 0.5
        && $so['email'] === $shopper && (float) ($soMeta['hostfi']['fee_percent'] ?? 0) == 1.5,
        'store order: tagged with store, customer, 1% markup and 0.5% Velcro fee; customer email used; 1.5% kept on the order');
    $swapsBefore = count($state()['swaps']);
    $mock_('/__test/deposit', ['reference' => 'pay-store', 'currency' => 'NGN', 'amount' => 30000, 'customId' => $storeRef]);
    $app_('POST', '/webhook/hostfi', ['event' => 'FIAT_DEPOSIT', 'data' => ['reference' => 'pay-store']]);
    $sw = array_values($state()['swaps']);
    check(count($sw) === $swapsBefore + 1 && near((float) end($sw)['value'], 29550), "store payment: ₦30,000 − (0.5% + 1%) = ₦29,550 swapped; the ₦450 stays with Velcro (₦300 owed to the store)");
    [, $res] = call($GLOBALS['appPort'], 'GET', '/api/store/shop1/me', null, '', "X-Store-Token: {$shopToken}\r\n");
    check(($res['data']['orders'][0]['reference'] ?? '') === $storeRef, "store customer sees the order in their orders");

    // ── A store stablecoin buy through Switch: our fee plus the store's 2% go to Switch as one developer fee ──
    $resetLimits();
    $usdtBuy = ['store' => 'shop1', 'direction' => 'ONRAMP', 'amount' => 30000, 'country' => 'NG', 'currency' => 'NGN', 'channel' => 'BANK', 'asset' => 'tron:usdt', 'wallet_address' => 'T' . str_repeat('L', 33)];
    [$c] = $app_('POST', '/api/initiate', $usdtBuy);
    check($c === 401, 'store Switch order: needs the store customer to be signed in');
    [$c, $res] = call($GLOBALS['appPort'], 'POST', '/api/initiate', $usdtBuy, '', "X-Store-Token: {$shopToken}\r\n");
    $swRef = (string) ($res['data']['velcro_reference'] ?? '');
    $sent = end($state()['switch_orders']);
    $so = $order($swRef);
    $platform = (float) $sent['developer_fee'] - 2;
    check($c === 200 && $swRef !== '' && $platform > 0 && (int) $so['merchant_id'] === 1 && (float) $so['merchant_markup_percent'] == 2.0
        && near((float) $so['velcro_fee_percent'], $platform) && $so['email'] === $shopper && near((float) $so['destination_amount'], 20 * (1 - (float) $sent['developer_fee'] / 100)),
        'store Switch order: developer fee = our fee + 2% markup, tagged with the store, customer email used, the amount shown is after both');
    [, $res] = call($GLOBALS['appPort'], 'GET', '/api/store/shop1/me', null, '', "X-Store-Token: {$shopToken}\r\n");
    check(in_array($swRef, array_column($res['data']['orders'] ?? [], 'reference'), true), 'store customer sees the Switch order in their orders');

    // ── A store sell through HostFi: the customer is paid after our 0.5% and the store's 1% ──
    $resetLimits();
    $storeSell = ['store' => 'shop1', 'asset' => 'BTC', 'network' => 'BTC', 'amount' => 0.001, 'bankCode' => '100004', 'bankName' => 'OPay', 'accountNumber' => '0123456789'];
    [$c] = $app_('POST', '/api/hostfi/sell', $storeSell);
    check($c === 401, 'store sell: needs the store customer to be signed in');
    [$c, $res] = call($GLOBALS['appPort'], 'POST', '/api/hostfi/sell', $storeSell, '', "X-Store-Token: {$shopToken}\r\n");
    $sellRef = (string) ($res['data']['reference'] ?? '');
    $sellAddr = (string) ($res['data']['address'] ?? '');
    $so = $order($sellRef);
    check($c === 200 && (int) $so['merchant_id'] === 1 && (float) $so['merchant_markup_percent'] == 1.0 && $so['email'] === $shopper
        && near((float) ($res['data']['estimate_ngn'] ?? 0), 147700), 'store sell: tagged with the store and customer; quote ₦147,700 (₦150,000 − 1.5% − ₦50)');
    $mock_('/__test/deposit', ['reference' => 'dep-store', 'address' => $sellAddr, 'currency' => 'BTC', 'amount' => 0.001, 'network' => 'BTC']);
    $hook('dep-store', $sellAddr);
    $paid = array_values(array_filter($state()['payouts'], fn ($p) => $p['clientReference'] === $deposit('dep-store')['payout_client_ref']))[0] ?? [];
    check(near((float) ($paid['amount']['value'] ?? 0), 147700), 'store sell payout: ₦147,700 sent; the ₦2,250 fee stays with Velcro (₦1,500 owed to the store)');

    // ── Route switches for the other providers ──
    $resetLimits();
    $app_('POST', '/api/admin/settings', ['routes' => ['buy:switch:USDT' => false]], $admin);
    [$code, $res] = $app_('POST', '/api/initiate', ['direction' => 'ONRAMP', 'amount' => 5000, 'country' => 'NG', 'asset' => 'base:usdt']);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'not available'), 'Switch USDT buy switched off: order refused by the server');
    [, $res] = $app_('GET', '/api/settings');
    check(in_array('buy:switch:USDT', $res['data']['routes_off'] ?? [], true), 'settings: switched-off Switch route listed for the site to hide');
    [$code] = $app_('POST', '/api/admin/settings', ['routes' => ['buy:bogus:USDT' => true]], $admin);
    check($code === 400, 'admin: unknown route key rejected');
    [, $res] = $app_('GET', '/api/admin/routes', null, $admin);
    $find = static fn (string $side, string $prov, string $sym) => array_values(array_filter($res['routes'] ?? [], fn ($r) => $r['side'] === $side && $r['provider'] === $prov && $r['symbol'] === $sym))[0]['enabled'] ?? null;
    check($find('buy', 'hostfi', 'SOL') === true && $find('buy', 'hostfi', 'BTC') === false && $find('sell', 'hostfi', 'BTC') === true && $find('buy', 'paj', 'SOL') === true,
        'admin routes grid: every provider/side/coin with its current switch');

    // ── Admin toggles ──
    $app_('POST', '/api/admin/settings', ['hostfi_assets' => ['SOL' => true, 'BTC' => false]], $admin);
    [, $res] = $app_('GET', '/api/settings');
    check(($res['data']['hostfi_assets'] ?? null) === ['ETH', 'SOL'], 'admin toggles: BTC killed, SOL moved to HostFi');
    [$code] = $sellBtc();
    check($code === 400, 'BTC kill switch blocks new BTC sells');
    [$code] = $app_('POST', '/api/admin/settings', ['sell_timer_minutes' => ['BTC' => 5]], $admin);
    check($code === 400, 'sell timer below 15 minutes is rejected');

    // ── Ready-made address stock (last, so its deposits and top-ups can't shift earlier counts) ──
    $app_('POST', '/api/admin/settings', ['hostfi_assets' => ['BTC' => true, 'SOL' => false]], $admin);
    $pdo->exec("UPDATE transactions SET status = 'CANCELLED' WHERE status = 'AWAITING_DEPOSIT'"); // unpaid-orders guard
    $resetLimits();
    $setPool(2);
    [, $res] = $sellBtc(); // stock empty: HostFi is asked directly, then the stock is topped up
    $firstRef = (string) ($res['data']['reference'] ?? '');
    usleep(1500000); // the top-up runs after the response
    $readyBy = static fn (string $cur) => (int) $pdo->query("SELECT COUNT(*) FROM hostfi_address_pool WHERE status = 'READY' AND currency = " . $pdo->quote($cur))->fetchColumn();
    check(($res['data']['address'] ?? '') === 'ADDR_' . $firstRef && $readyBy('BTC') === 2 && $readyBy('ETH') === 2,
        'address stock: empty at first (address asked for directly), then topped up to 2 per coin and network');
    $stock = $pdo->query("SELECT address, custom_id FROM hostfi_address_pool WHERE currency = 'BTC' AND status = 'READY' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $requestsBefore = count($state()['address_requests']);
    [, $res] = $sellBtc();
    $stockRef = (string) ($res['data']['reference'] ?? '');
    $row = $pdo->query('SELECT status, order_ref FROM hostfi_address_pool WHERE custom_id = ' . $pdo->quote((string) $stock['custom_id']))->fetch(PDO::FETCH_ASSOC);
    check(($res['data']['address'] ?? '') === $stock['address'] && ($res['data']['pending'] ?? true) === false
        && ($row['status'] ?? '') === 'ASSIGNED' && ($row['order_ref'] ?? '') === $stockRef && $order($stockRef)['deposit_address'] === $stock['address'],
        'address stock: a sell gets a ready address instantly, tied to that order only');
    usleep(1500000);
    check($readyBy('BTC') === 2 && count($state()['address_requests']) === $requestsBefore + 1, 'address stock: the address used is replaced straight after the sell');

    $mock_('/__test/deposit', ['reference' => 'dep-stock', 'address' => $stock['address'], 'currency' => 'BTC', 'amount' => 0.001, 'network' => 'BTC']);
    $hook('dep-stock', (string) $stock['address']);
    $dep = $pdo->query("SELECT order_ref FROM hostfi_deposits WHERE deposit_ref = 'dep-stock'")->fetch(PDO::FETCH_ASSOC);
    check(($dep['order_ref'] ?? '') === $stockRef, 'address stock: a deposit to a stock address is credited to the order it was given to');

    $mock_('/__test/set', ['async_no_lookup' => true]);
    $setPool(3);
    $sellBtc(); // takes a ready address; the top-up's new requests are made by HostFi in the background
    usleep(1500000);
    $mock_('/__test/set', ['async_no_lookup' => false]);
    $gen = $pdo->query("SELECT custom_id, hostfi_id FROM hostfi_address_pool WHERE status = 'GENERATING' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    $app_('POST', '/webhook/hostfi', ['event' => 'ADDRESS_CREATED', 'data' => ['id' => $gen['hostfi_id'] ?? '', 'identifier' => $gen['custom_id'] ?? '', 'address' => 'LATE_' . ($gen['custom_id'] ?? '')]]);
    $late = $pdo->query('SELECT status, address FROM hostfi_address_pool WHERE custom_id = ' . $pdo->quote((string) ($gen['custom_id'] ?? '')))->fetch(PDO::FETCH_ASSOC) ?: [];
    check($gen !== [] && ($late['status'] ?? '') === 'READY' && ($late['address'] ?? '') === 'LATE_' . $gen['custom_id'],
        'address stock: an address HostFi finishes later is marked ready by the ADDRESS_CREATED webhook');
    $setPool(0);
} finally {
    proc_terminate($app);
    proc_terminate($mock);
}

echo $failed === 0 ? "\nAll HostFi checks passed.\n" : "\n{$failed} HostFi check(s) FAILED. Server log: {$log}\n";
exit($failed === 0 ? 0 : 1);
