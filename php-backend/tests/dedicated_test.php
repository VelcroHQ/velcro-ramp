<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Dedicated addresses, against a mock Switch, over SQLite: the admin switch, verified-email access,
 * the bank name check, the permanent address (asked twice and kept only if both match), networks that
 * don't keep an address being hidden, one owner per bank account, no clash with payment links, payments
 * from Switch webhooks and the cron's missed-webhook check.
 * Run with: php tests/dedicated_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_dedicated_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1', '.hostfi_pool_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1', '.payment_links_schema_v1',
          '.payment_link_payments_schema_v1', '.dedicated_schema_v1'] as $flag) {
    file_put_contents($tmp . '/data/' . $flag, 'test');
}
$appKey = bin2hex(random_bytes(32));
file_put_contents($tmp . '/data/.app_key', $appKey);

$mockPort = random_int(20000, 30000);
$appPort = random_int(30001, 40000);
$feeWallet = '9wFFyRfZBsuAha4YcuxcXLKwMxJR43S7fPfQLusDBzvT'; // a well-formed Solana address
putenv('VELCRO_TEST_BASE=' . $tmp);
putenv("SWITCH_BASE_URL=http://127.0.0.1:{$mockPort}");
putenv('SWITCH_SERVICE_KEY=test');
putenv('ADMIN_PASSWORD=correct-horse');
putenv('PAJ_API_KEY=');
putenv('HOSTFI_CLIENT_ID=');
putenv('MAILHIVE_API_KEY=');
// The chain readers (deposit watcher, and the balance check before a confirm) talk to the mock, never a real chain.
putenv("SOLANA_RPC_URL=http://127.0.0.1:{$mockPort}/solana");
putenv("TRONGRID_URL=http://127.0.0.1:{$mockPort}/tron");
foreach (['ethereum', 'bsc', 'polygon', 'arbitrum', 'base'] as $evmChain) {
    putenv('EVM_RPC_' . strtoupper($evmChain) . "=http://127.0.0.1:{$mockPort}/evm/{$evmChain}");
}
// Coins waiting on the Solana USDT address, so confirming a deposit there reaches Switch.
file_put_contents($tmp . '/chain_state.json', json_encode(['balances' => ['SoLStatic0123456789' => ['Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB' => 100]]]));
putenv("DEVELOPER_RECIPIENT_SVM={$feeWallet}");

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE dedicated_addresses (id INTEGER PRIMARY KEY, email TEXT NOT NULL, label TEXT, asset TEXT NOT NULL, bank_code TEXT NOT NULL, bank_name TEXT NOT NULL,
    account_number TEXT NOT NULL, account_name TEXT NOT NULL, address TEXT NOT NULL, provider_ref TEXT, created_at TEXT, updated_at TEXT,
    UNIQUE (bank_code, account_number, asset))');
$pdo->exec("CREATE TABLE dedicated_address_payments (id INTEGER PRIMARY KEY, address_id INTEGER NOT NULL, switch_reference TEXT NOT NULL, tx_hash TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL, asset TEXT, amount REAL, amount_usd REAL, fiat_amount REAL, fiat_currency TEXT, rate REAL, created_at TEXT, updated_at TEXT,
    UNIQUE (switch_reference, tx_hash))");
$pdo->exec("CREATE TABLE payment_links (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, email TEXT NOT NULL, display_name TEXT NOT NULL, asset TEXT NOT NULL,
    bank_code TEXT NOT NULL, bank_name TEXT NOT NULL, account_number TEXT NOT NULL, account_name TEXT NOT NULL, address TEXT, provider_ref TEXT,
    status TEXT NOT NULL DEFAULT 'SETTING_UP', created_at TEXT, updated_at TEXT, retired_at TEXT)");
$pdo->exec("CREATE TABLE payment_link_payments (id INTEGER PRIMARY KEY, link_id INTEGER NOT NULL, switch_reference TEXT NOT NULL, tx_hash TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL, asset TEXT, amount REAL, amount_usd REAL, fiat_amount REAL, fiat_currency TEXT, rate REAL, created_at TEXT, updated_at TEXT,
    UNIQUE (switch_reference, tx_hash))");
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT, email TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

$log = $tmp . '/server.log';
$serve = static fn (int $port, string $router) => proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
$mock = $serve($mockPort, __DIR__ . '/support/switch_lookup_mock.php');
$app = $serve($appPort, __DIR__ . '/support/security_router.php');
foreach ([$mockPort, $appPort] as $port) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

// The cron job runs in this process, on the same SQLite file.
define('BASE_PATH', $tmp);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../switch_api.php';
require_once __DIR__ . '/../routes/dedicated_addresses.php';
$pdo->sqliteCreateFunction('NOW', fn () => gmdate('Y-m-d H:i:s'), 0);
ini_set('error_log', $tmp . '/cli.log'); // config.php sets its own; keep the cron's mail noise out of the output
(new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);

function call(int $port, string $method, string $path, ?array $body = null, array $headers = []): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\n" . implode('', array_map(static fn ($k, $v) => "{$k}: {$v}\r\n", array_keys($headers), $headers)),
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

$tokenFor = static function (string $email) use ($appKey): string {
    $payload = $email . '|' . (time() + 3600);
    return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . hash_hmac('sha256', $payload, $appKey);
};
$app_ = static fn (string $method, string $path, ?array $body = null, array $headers = []) => call($GLOBALS['appPort'], $method, $path, $body, $headers);
$ada = 'ada.dedicated@gmail.com';
$adaAuth = ['X-Ref-Token' => $tokenFor($ada)];
$bob = 'bob.dedicated@gmail.com';
$bobAuth = ['X-Ref-Token' => $tokenFor($bob)];
$new = static fn (string $asset, array $extra = []) => array_merge([
    'email' => $GLOBALS['ada'], 'asset' => $asset, 'bank_code' => '058', 'bank_name' => 'Guaranty Trust Bank', 'account_number' => '0123456789',
], $extra);
$audits = static fn (string $action) => (int) $GLOBALS['pdo']->query('SELECT COUNT(*) FROM audit_logs WHERE action = ' . $GLOBALS['pdo']->quote($action))->fetchColumn();
$initiates = static fn () => json_decode((string) @file_get_contents($tmp . '/switch_initiates.json'), true) ?: [];
$rowCount = static fn () => (int) $GLOBALS['pdo']->query('SELECT COUNT(*) FROM dedicated_addresses')->fetchColumn();
$switchKnows = static fn (array $byRef, array $byAddr = []) => file_put_contents($tmp . '/switch_payments.json', json_encode(['by_reference' => $byRef, 'by_address' => $byAddr]));
$payment = static fn (string $ref, string $status, string $address, string $asset, string $hash, float $amount, ?float $ngn) => [
    'status' => $status, 'type' => 'OFFRAMP', 'reference' => $ref, 'rate' => 1500,
    'source' => ['amount' => $amount, 'amount_usd' => $amount, 'currency' => strtoupper(explode(':', $asset)[1]), 'network' => 'SOLANA'],
    'destination' => ['amount' => $ngn, 'currency' => 'NGN', 'network' => 'FIAT'],
    'deposit' => ['amount' => 10, 'address' => $address, 'asset' => $asset],
    'meta' => $hash !== '' ? ['hash' => $hash] : (object) [],
];
$hook = static fn (array $payload) => call($GLOBALS['appPort'], 'POST', '/webhook/switch', $payload);

try {
    // ── Off by default ──
    [, $res] = $app_('GET', '/api/dedicated-addresses/config');
    check(($res['data']['enabled'] ?? null) === false && count($res['data']['assets'] ?? []) === 12, 'config: off by default, offers USDT and USDC on 12 networks');
    [$c1] = $app_('GET', '/api/dedicated-addresses?email=' . urlencode($ada), null, $adaAuth);
    [$c2, $r2] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdt'), $adaAuth);
    check($c1 === 403 && $c2 === 403 && str_contains((string) ($r2['message'] ?? ''), 'coming soon'), 'while off: list and create say coming soon');

    // ── Admin turns it on (payment links too, for the clash checks) ──
    [, $login] = $app_('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $admin = ['Authorization' => 'Bearer ' . ($login['token'] ?? '')];
    [$code] = $app_('POST', '/api/admin/dedicated-addresses/settings', ['enabled' => true]);
    check($code === 401, 'admin switch needs the admin login');
    [$code] = $app_('POST', '/api/admin/dedicated-addresses/settings', ['enabled' => true], $admin);
    $app_('POST', '/api/admin/payment-links/settings', ['enabled' => true], $admin);
    [, $cfg] = $app_('GET', '/api/dedicated-addresses/config');
    check($code === 200 && ($cfg['data']['enabled'] ?? null) === true, 'admin turns dedicated addresses on');

    // ── Verified email only, and the form's rules ──
    [$code] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdt'));
    check($code === 401, 'create without the emailed-code token is refused');
    [$code] = $app_('POST', '/api/dedicated-addresses', $new('dogecoin:doge'), $adaAuth);
    check($code === 400, 'a coin or network not offered is refused');
    [$code, $res] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdt', ['account_number' => '0000000000']), $adaAuth);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'verify'), 'a bank account that fails the name check is refused');
    [$code] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdt', ['label' => str_repeat('x', 41)]), $adaAuth);
    check($code === 400, 'a name over 40 characters is refused');
    check($initiates() === [] && $rowCount() === 0, 'nothing is asked of Switch or saved for a refused request');

    // ── Create ──
    [$code, $res] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdt', ['label' => "Ada's Binance"]), $adaAuth);
    $d = $res['data'] ?? [];
    $solAddress = 'SoLStatic0123456789';
    check($code === 200 && ($d['address'] ?? '') === $solAddress && ($d['symbol'] ?? '') === 'USDT' && ($d['network'] ?? '') === 'Solana'
        && ($d['label'] ?? '') === "Ada's Binance" && ($d['account_name'] ?? '') === 'ADA LOVELACE' && ($d['account_last4'] ?? '') === '6789',
        'create: the permanent address, tied to the checked bank account');
    $sent = $initiates();
    check(count($sent) === 2 && ($sent[0]['static'] ?? null) === true && ($sent[1]['static'] ?? null) === true && ($sent[0]['reference'] ?? '') !== ($sent[1]['reference'] ?? '')
        && ($sent[0]['refund_address'] ?? '') === $feeWallet && ($sent[0]['beneficiary']['account_number'] ?? '') === '0123456789',
        'Switch is asked twice for a static address (to prove it stays the same), refunds to our wallet');

    [$code, $res] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdt'), $adaAuth);
    check($code === 200 && ($res['data']['existing'] ?? false) === true && ($res['data']['id'] ?? 0) === ($d['id'] ?? -1) && count($initiates()) === 2 && $rowCount() === 1,
        'asking again for the same account, coin and network returns the same address');

    [, $usdc] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdc'), $adaAuth);
    [, $base] = $app_('POST', '/api/dedicated-addresses', $new('base:usdc'), $adaAuth);
    [, $bsc] = $app_('POST', '/api/dedicated-addresses', $new('bsc:usdt'), $adaAuth);
    check(($usdc['data']['address'] ?? '') === $solAddress && ($base['data']['address'] ?? '') === '0xStatic0123456789' && ($bsc['data']['network'] ?? '') === 'BNB Smart Chain' && $rowCount() === 4,
        'more addresses on other coins and networks for the same account (no limit)');

    [$code, $res] = $app_('POST', '/api/dedicated-addresses', $new('ethereum:usdt', ['email' => $bob]), $bobAuth);
    check($code === 409 && str_contains((string) ($res['message'] ?? ''), 'another Velcro account') && $rowCount() === 4,
        "a bank account linked to one Velcro account can't be claimed by another");

    // ── A network that doesn't keep its address is hidden ──
    $before = count($initiates());
    [$code, $res] = $app_('POST', '/api/dedicated-addresses', $new('tron:usdt'), $adaAuth);
    [, $cfg] = $app_('GET', '/api/dedicated-addresses/config');
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), "can't have a dedicated address") && $rowCount() === 4 && count($initiates()) === $before + 2
        && !in_array('tron:usdt', array_column($cfg['data']['assets'] ?? [], 'code'), true) && $audits('DEDICATED_NETWORK_NOT_FIXED') === 1,
        'Tron gave two different addresses: refused, nothing saved, and Tron is hidden for everyone');
    [$code] = $app_('POST', '/api/admin/dedicated-addresses/settings', ['retry_networks' => true], $admin);
    [, $cfg] = $app_('GET', '/api/dedicated-addresses/config');
    check($code === 200 && in_array('tron:usdt', array_column($cfg['data']['assets'] ?? [], 'code'), true) && ($cfg['data']['enabled'] ?? null) === true,
        'admin can offer hidden networks again (the feature stays on)');

    // ── Switch down ──
    touch($tmp . '/switch_initiate_fail');
    [$code, $res] = $app_('POST', '/api/dedicated-addresses', $new('polygon:usdt'), $adaAuth);
    unlink($tmp . '/switch_initiate_fail');
    check($code === 502 && !str_contains(json_encode($res), 'liquidity') && $rowCount() === 4 && $audits('DEDICATED_ADDRESS_FAILED') === 1,
        "Switch failing: a plain message, nothing saved, Switch's reason in the audit log");

    // ── No clash with payment links (they share Switch's Solana addresses) ──
    $app_('POST', '/api/payment-links', ['email' => $ada, 'slug' => 'ada-shop', 'display_name' => 'Ada', 'asset' => 'solana:usdt', 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123400007'], $adaAuth);
    [$code, $res] = $app_('POST', '/api/dedicated-addresses', $new('solana:usdc', ['account_number' => '0123400007']), $adaAuth);
    [$evm] = $app_('POST', '/api/dedicated-addresses', $new('base:usdc', ['account_number' => '0123400007']), $adaAuth);
    check($code === 409 && str_contains((string) ($res['message'] ?? ''), 'payment link') && $evm === 200,
        'a bank account with a payment link gets no Solana dedicated address (other networks are fine)');
    [$code, $res] = $app_('POST', '/api/payment-links', ['email' => $ada, 'slug' => 'ada-two', 'display_name' => 'Ada', 'asset' => 'solana:usdt', 'bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789'], $adaAuth);
    check($code === 409 && str_contains((string) ($res['message'] ?? ''), 'dedicated'), 'and a bank account with a Solana dedicated address gets no payment link');

    // ── Payments ──
    $switchKnows([]);
    [$code] = $hook(['data' => $payment('forged', 'COMPLETED', $solAddress, 'solana:usdt', 'h0', 900, 1350000)]);
    check($code === 200 && (int) $pdo->query('SELECT COUNT(*) FROM dedicated_address_payments')->fetchColumn() === 0 && $audits('DEDICATED_WEBHOOK_UNVERIFIED') === 1,
        "an unsigned webhook Switch knows nothing about is logged, not recorded");

    $switchKnows([
        'dep-1' => $payment('dep-1', 'COMPLETED', $solAddress, 'solana:usdt', 'h1', 20, 30000),
        'dep-2' => $payment('dep-2', 'PROCESSING', $solAddress, 'solana:usdc', 'h2', 5, null),
    ]);
    $hook(['data' => ['reference' => 'dep-1']]);
    $hook(['data' => ['reference' => 'dep-2']]);
    $byRef = array_column($pdo->query('SELECT * FROM dedicated_address_payments')->fetchAll(), null, 'switch_reference');
    check((int) ($byRef['dep-1']['address_id'] ?? 0) === (int) ($d['id'] ?? -1) && (int) ($byRef['dep-2']['address_id'] ?? 0) === (int) ($usdc['data']['id'] ?? -1),
        'a shared address: USDT is recorded on the USDT address, USDC on the USDC one');
    check($audits('DEDICATED_PAYMENT_COMPLETED') === 1 && ($byRef['dep-1']['status'] ?? '') === 'COMPLETED', 'a completed payment is logged once');

    [, $res] = $app_('GET', '/api/dedicated-addresses?email=' . urlencode($ada), null, $adaAuth);
    $mine = array_column($res['data'] ?? [], null, 'id');
    $p = $mine[$d['id']]['payments'] ?? [];
    check(count($mine) === 5 && ($p['paid_count'] ?? 0) === 1 && (float) ($p['paid_total'] ?? 0) === 30000.0 && ($p['recent'][0]['amount'] ?? '') === '20 USDT'
        && ($mine[$usdc['data']['id']]['payments']['recent'][0]['status'] ?? '') === 'on_the_way',
        'owner sees each address with what it has paid out');
    [, $res] = $app_('GET', '/api/dedicated-addresses?email=' . urlencode($bob), null, $bobAuth);
    check(($res['data'] ?? null) === [], "another customer sees none of them");

    // ── Cron: a payment whose webhook never came ──
    $switchKnows([], ['0xStatic0123456789' => $payment('dep-3', 'COMPLETED', '0xStatic0123456789', 'base:usdc', 'h3', 8, 12000)]);
    $pdo->exec("UPDATE dedicated_addresses SET updated_at = '2000-01-01 00:00:00' WHERE address = '0xStatic0123456789'");
    dedicatedCheckPayments(10);
    $dep3 = $pdo->query("SELECT * FROM dedicated_address_payments WHERE switch_reference = 'dep-3'")->fetch() ?: [];
    check(($dep3['status'] ?? '') === 'COMPLETED' && (int) ($dep3['address_id'] ?? 0) === (int) ($base['data']['id'] ?? -1),
        'cron finds a payment Switch has but no webhook brought (USDC on Base goes to the Base USDC address)');

    // ── A new deposit doesn't ask Switch for a new payment (it would come with a different address) ──
    $solId = (int) ($d['id'] ?? 0);
    $solRef = (string) $pdo->query("SELECT provider_ref FROM dedicated_addresses WHERE id = {$solId}")->fetchColumn();
    usleep(300000);
    $before = count($initiates());
    $switchKnows(['dep-5' => $payment('dep-5', 'PROCESSING', $solAddress, 'solana:usdt', 'h5', 3, null)]);
    $hook(['data' => ['reference' => 'dep-5']]);
    usleep(500000);
    check(count($initiates()) === $before && (string) $pdo->query("SELECT provider_ref FROM dedicated_addresses WHERE id = {$solId}")->fetchColumn() === $solRef,
        "a new deposit leaves the address's own payment reference as it is, and opens nothing at Switch");

    // ── A deposit that didn't show: the owner pastes its hash ──
    $sig = static fn (string $start) => $start . str_repeat('A', 88 - strlen($start)); // Solana signatures are ~88 base58 characters
    $confirms = static fn () => json_decode((string) @file_get_contents($tmp . '/switch_confirms.json'), true) ?: [];
    [$code, $res] = $app_('POST', "/api/dedicated-addresses/{$solId}/confirm", ['email' => $ada, 'hash' => 'not-a-hash'], $adaAuth);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'Solana transaction') && $confirms() === [], 'a hash of the wrong shape is refused before asking Switch');
    [$code] = $app_('POST', "/api/dedicated-addresses/{$solId}/confirm", ['email' => $bob, 'hash' => $sig('5x')], $bobAuth);
    check($code === 404, "someone else can't confirm deposits on this address");
    [$code, $res] = $app_('POST', "/api/dedicated-addresses/{$solId}/confirm", ['email' => $ada, 'hash' => 'https://solscan.io/tx/' . $sig('5x') . '?cluster=mainnet'], $adaAuth);
    $c = $confirms();
    $row = $pdo->query("SELECT * FROM dedicated_address_payments WHERE tx_hash = " . $pdo->quote($sig('5x')))->fetch() ?: [];
    $openRef = (string) ($c[0]['reference'] ?? '');
    check($code === 200 && count($c) === 1 && ($c[0]['hash'] ?? '') === $sig('5x') && $openRef === $solRef && ($row['switch_reference'] ?? '') === $openRef
        && ($row['status'] ?? '') === 'PROCESSING' && (int) ($row['address_id'] ?? 0) === $solId && count($initiates()) === $before,
        "an explorer link works: Switch is asked to credit that transaction to the address's own payment");
    [$code, $res] = $app_('POST', "/api/dedicated-addresses/{$solId}/confirm", ['email' => $ada, 'hash' => $sig('5x')], $adaAuth);
    check($code === 200 && str_contains((string) ($res['data']['message'] ?? ''), 'already') && count($confirms()) === 1, 'the same transaction twice is recognised, not sent again');
    [$code, $res] = $app_('POST', "/api/dedicated-addresses/{$solId}/confirm", ['email' => $ada, 'hash' => $sig('1111')], $adaAuth);
    check($code === 400 && !str_contains(json_encode($res), 'on chain') && $audits('DEDICATED_CONFIRM_REFUSED') === 1,
        "Switch can't find it: a plain message, and Switch's reason in the audit log");
    [$code, $res] = $app_('POST', '/api/dedicated-addresses/' . (int) ($usdc['data']['id'] ?? 0) . '/confirm', ['email' => $ada, 'hash' => $sig('6y')], $adaAuth);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'already been paid out') && count($confirms()) === 2,
        "nothing waiting on the address: the pasted deposit isn't sent (Switch already paid it), so it can't be paid twice");
    [$code, $res] = $app_('POST', "/api/admin/dedicated-addresses/{$solId}/confirm", ['hash' => $sig('3z')], $admin);
    check($code === 200 && count($confirms()) === 3 && $audits('DEDICATED_DEPOSIT_CONFIRMED') === 2, 'the admin can confirm a deposit too');

    // ── The deposit watcher: transfers on-chain that Switch never credited ──
    require_once __DIR__ . '/../deposit_watch.php';
    $pdo->exec("CREATE TABLE chain_deposits (id INTEGER PRIMARY KEY, chain TEXT NOT NULL, tx_hash TEXT NOT NULL, address TEXT NOT NULL, kind TEXT NOT NULL,
        target_id INTEGER NOT NULL, asset TEXT NOT NULL, amount REAL, sent_at TEXT, state TEXT NOT NULL DEFAULT 'SEEN', attempts INTEGER NOT NULL DEFAULT 0,
        last_error TEXT, created_at TEXT, updated_at TEXT, UNIQUE (chain, tx_hash, address))");
    file_put_contents($tmp . '/data/.chain_deposits_schema_v1', 'test');
    putenv("SOLANA_RPC_URL=http://127.0.0.1:{$mockPort}/solana");
    putenv("TRONGRID_URL=http://127.0.0.1:{$mockPort}/tron");
    foreach (['ethereum', 'bsc', 'polygon', 'arbitrum', 'base'] as $c) {
        putenv('EVM_RPC_' . strtoupper($c) . "=http://127.0.0.1:{$mockPort}/evm/{$c}");
    }
    // A Tron address (Switch gives Tron a new address each time in the mock, so this one is put in directly) and a
    // real-shaped Base address: confirming on them can't open a fresh payment, so the one already held is used.
    $tronAddr = 'TStaticAdaTron00000000000000000000';
    $pdo->exec("INSERT INTO dedicated_addresses (email, asset, bank_code, bank_name, account_number, account_name, address, provider_ref, created_at, updated_at)
        VALUES ('{$ada}', 'tron:usdt', '058', 'Guaranty Trust Bank', '0123456789', 'ADA LOVELACE', '{$tronAddr}', 'tron-ref-1', datetime('now'), datetime('now'))");
    $baseAddr = '0x1111111111111111111111111111111111111111';
    $pdo->exec("UPDATE dedicated_addresses SET address = '{$baseAddr}', provider_ref = 'base-ref-1' WHERE id = " . (int) ($base['data']['id'] ?? 0));
    $tronTx = str_repeat('ab', 32);
    $baseTx = '0x' . str_repeat('cd', 32);
    $sweptTx = '0x' . str_repeat('ef', 32);
    $pad = static fn (string $a) => '0x' . str_pad(substr(strtolower($a), 2), 64, '0', STR_PAD_LEFT);
    file_put_contents($tmp . '/chain_state.json', json_encode([
        'solana' => [$solAddress => ['Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB' => [
            ['sig' => 'h1', 'delta' => 20, 'time' => time() - 3600],          // credited already (dep-1)
            ['sig' => $sig('8b'), 'delta' => 2.5, 'time' => time() - 3600],   // left behind
            ['sig' => $sig('9c'), 'delta' => 0.0002, 'time' => time() - 3600], // dust
        ]]],
        'balances' => [$solAddress => ['Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB' => 2.5]],
        'tron' => [$tronAddr => [['transaction_id' => $tronTx, 'to' => $tronAddr, 'value' => '5000000', 'block_timestamp' => (time() - 3600) * 1000, 'token_info' => ['decimals' => 6]]]],
        'tron_balances' => [$tronAddr => ['TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t' => '5000000']],
        // Base: 3 USDC waiting, and a 7 USDC deposit Switch already swept (credited without telling us).
        'evm' => ['base' => ['latest' => 5000, 'balances' => [strtolower($baseAddr) => 3000000], 'logs' => [[
            'blockNumber' => 4990, 'address' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913',
            'topics' => [WATCH_TRANSFER_TOPIC, $pad('0x2222222222222222222222222222222222222222'), $pad($baseAddr)],
            'data' => '0x' . str_pad(dechex(3000000), 64, '0', STR_PAD_LEFT), 'transactionHash' => $baseTx,
        ], [
            'blockNumber' => 4991, 'address' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913',
            'topics' => [WATCH_TRANSFER_TOPIC, $pad('0x2222222222222222222222222222222222222222'), $pad($baseAddr)],
            'data' => '0x' . str_pad(dechex(7000000), 64, '0', STR_PAD_LEFT), 'transactionHash' => $sweptTx,
        ]]]],
    ]));
    $states = static fn () => array_column($GLOBALS['pdo']->query('SELECT tx_hash, state FROM chain_deposits')->fetchAll(), 'state', 'tx_hash');
    // Switch's history has the 7 USDC payment it credited on its own.
    $swiped = $payment('dep-auto', 'COMPLETED', $baseAddr, 'base:usdc', $sweptTx, 7, 10500);
    file_put_contents($tmp . '/switch_payments.json', json_encode(['by_reference' => [], 'by_address' => [], 'history' => [$swiped]]));
    $confirmsBefore = count($confirms());

    $first = watchPermanentDeposits(60);
    $st = $states();
    check(($st['h1'] ?? '') === 'RECORDED' && ($st[$sig('8b')] ?? '') === 'SEEN' && ($st[$tronTx] ?? '') === 'SEEN' && ($st[$baseTx] ?? '') === 'SEEN'
        && !isset($st[$sig('9c')]) && count($confirms()) === $confirmsBefore,
        'watcher, first look: credited deposits are recognised, new ones wait for Switch, dust is ignored, nothing is sent yet');

    $pdo->exec("UPDATE chain_deposits SET created_at = '2000-01-01 00:00:00' WHERE state = 'SEEN'");
    $second = watchPermanentDeposits(60);
    $st = $states();
    $sent = array_column(array_slice($confirms(), $confirmsBefore), 'reference', 'hash');
    check(($st[$sig('8b')] ?? '') === 'CONFIRMED' && ($st[$tronTx] ?? '') === 'CONFIRMED' && ($st[$baseTx] ?? '') === 'CONFIRMED' && count($sent) === 3,
        'watcher, a few minutes later: Solana, Tron and Base deposits Switch left behind are sent to be credited');
    check(($st[$sweptTx] ?? '') === 'RECORDED' && !isset($sent[$sweptTx]) && $audits('DEPOSIT_WATCH_ALREADY_SWEPT') === 1,
        "a deposit whose coins already left the address (Switch paid it without telling us) is never sent again");
    $auto = $pdo->query('SELECT * FROM dedicated_address_payments WHERE tx_hash = ' . $pdo->quote($sweptTx))->fetch() ?: [];
    check(($auto['status'] ?? '') === 'COMPLETED' && (float) ($auto['fiat_amount'] ?? 0) === 10500.0 && (int) ($auto['address_id'] ?? 0) === (int) ($base['data']['id'] ?? -1),
        "and Switch's own record of that payment is added to the owner's history");
    check(($sent[$tronTx] ?? '') === 'tron-ref-1' && ($sent[$baseTx] ?? '') === 'base-ref-1' && ($sent[$sig('8b')] ?? '') === $solRef,
        "each deposit is confirmed against its own address's payment");
    $placeholder = $pdo->query('SELECT status FROM dedicated_address_payments WHERE tx_hash = ' . $pdo->quote($baseTx))->fetchColumn();
    check($placeholder === 'PROCESSING' && $audits('DEPOSIT_WATCH_CONFIRMED') === 3, 'the owner sees them on the way, and each is in the audit log');

    $third = watchPermanentDeposits(60);
    check(count($confirms()) === $confirmsBefore + 3 && !isset($third['confirmed']), 'nothing is sent twice on the next run');

    // ── A placeholder that never settled (5 Dec: "0 USDC · On the way" beside a deposit Switch had paid) ──
    $stuckHash = $sig('7q');
    $old = date('Y-m-d H:i:s', time() - 3 * 3600);
    $pdo->exec("INSERT INTO dedicated_address_payments (address_id, switch_reference, tx_hash, status, asset, amount, created_at, updated_at)
        VALUES ({$solId}, '{$solRef}', '{$stuckHash}', 'PROCESSING', 'solana:usdt', NULL, '{$old}', '{$old}')");
    // ...and one whose deposit Switch's history doesn't list, though Switch's record of the same amount is there.
    $leftHash = $sig('4r');
    $pdo->exec("INSERT INTO dedicated_address_payments (address_id, switch_reference, tx_hash, status, asset, amount, created_at, updated_at)
        VALUES ({$solId}, '{$solRef}', '{$leftHash}', 'PROCESSING', 'solana:usdt', NULL, '{$old}', '{$old}')");
    $pdo->exec("INSERT INTO chain_deposits (chain, tx_hash, address, kind, target_id, asset, amount, state, created_at, updated_at)
        VALUES ('solana', '{$leftHash}', '{$solAddress}', 'dedicated', {$solId}, 'solana:usdt', 3.25, 'CONFIRMED', '{$old}', '{$old}')");
    $pdo->exec("INSERT INTO dedicated_address_payments (address_id, switch_reference, tx_hash, status, asset, amount, fiat_amount, fiat_currency, created_at, updated_at)
        VALUES ({$solId}, 'auto-325', '', 'COMPLETED', 'solana:usdt', 3.25, 4800, 'NGN', '{$old}', '{$old}')");
    file_put_contents($tmp . '/switch_payments.json', json_encode(['by_reference' => [], 'by_address' => [],
        'history' => [$payment('auto-14', 'COMPLETED', $solAddress, 'solana:usdt', $stuckHash, 1.40029, 2010.5)]]));
    watchPermanentDeposits(60);
    $stuck = $pdo->query('SELECT * FROM dedicated_address_payments WHERE tx_hash = ' . $pdo->quote($stuckHash))->fetchAll();
    check(count($stuck) === 1 && $stuck[0]['status'] === 'COMPLETED' && $stuck[0]['switch_reference'] === 'auto-14'
        && (float) $stuck[0]['amount'] === 1.40029 && (float) $stuck[0]['fiat_amount'] === 2010.5,
        "a stuck placeholder settles from Switch's own record of the same deposit (matched by hash, under Switch's reference)");
    $left = (int) $pdo->query('SELECT COUNT(*) FROM dedicated_address_payments WHERE tx_hash = ' . $pdo->quote($leftHash))->fetchColumn();
    check($left === 0 && $audits('PAYMENT_PLACEHOLDER_REMOVED') === 1, "a leftover placeholder beside Switch's paid record of the same amount is removed");

    // ── Admin ──
    [$code, $res] = $app_('GET', '/api/admin/dedicated-addresses', null, $admin);
    $all = array_column($res['addresses'] ?? [], null, 'id');
    check($code === 200 && count($all) === 6 && ($all[$d['id']]['email'] ?? '') === $ada && ($all[$d['id']]['paid_count'] ?? 0) === 3 && ($res['hidden_networks'] ?? null) === [],
        'admin sees every address with its owner and what it has paid out');

    // ── Off again ──
    $app_('POST', '/api/admin/dedicated-addresses/settings', ['enabled' => false], $admin);
    [$c1] = $app_('GET', '/api/dedicated-addresses?email=' . urlencode($ada), null, $adaAuth);
    check($c1 === 403, 'switched off again: the customer endpoints say coming soon');
    $switchKnows(['dep-4' => $payment('dep-4', 'COMPLETED', $solAddress, 'solana:usdt', 'h4', 1, 1500)]);
    $hook(['data' => ['reference' => 'dep-4']]);
    check((bool) $pdo->query("SELECT COUNT(*) FROM dedicated_address_payments WHERE switch_reference = 'dep-4'")->fetchColumn(), 'payments are still recorded while the feature is off');
} finally {
    ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'); // the paid email at shutdown has no mail server here
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, null);
    $pdo = null;
    foreach ([$mock, $app] as $p) {
        proc_terminate($p);
    }
    usleep(200000);
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/data/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), glob($tmp . '/data/ratelimit/*') ?: []);
    @rmdir($tmp . '/data/ratelimit');
    @rmdir($tmp . '/data');
    @rmdir($tmp);
}

echo $failed ? "{$failed} dedicated address checks failed.\n" : "All dedicated address checks passed.\n";
exit($failed ? 1 : 0);
