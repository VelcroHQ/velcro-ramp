<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Payments to dedicated (permanent) addresses and payment links appear in the customer's order history and
 * the admin's Orders, next to ordinary orders. Over SQLite, through the real routes.
 * Run with: php tests/order_lists_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_order_lists_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1',
          '.dedicated_schema_v1', '.payment_links_schema_v1', '.payment_link_payments_schema_v1'] as $flag) {
    file_put_contents($tmp . '/data/' . $flag, 'test');
}
$appPort = random_int(30001, 40000);
foreach ([
    'VELCRO_TEST_BASE' => $tmp,
    'SWITCH_BASE_URL' => 'http://127.0.0.1:9', // nothing should reach Switch
    'SWITCH_SERVICE_KEY' => 'test',
    'ADMIN_PASSWORD' => 'correct-horse',
    'PAJ_API_KEY' => '',
    'HOSTFI_CLIENT_ID' => '',
    'MAILHIVE_API_KEY' => '',
] as $k => $v) {
    putenv("{$k}={$v}");
}

define('BASE_PATH', $tmp);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../router.php';
require_once __DIR__ . '/../routes/referrals.php'; // issueReferralToken(), as if the customer verified their email

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT, country TEXT, currency TEXT, asset TEXT, channel TEXT,
    amount REAL, rate REAL, fee_total REAL, fee_platform REAL, fee_developer REAL, source_amount REAL, source_currency TEXT, destination_amount REAL, destination_currency TEXT,
    deposit_address TEXT, deposit_bank_name TEXT, deposit_account_number TEXT, deposit_account_name TEXT, deposit_note TEXT, beneficiary TEXT, wallet_address TEXT, hash TEXT,
    explorer_url TEXT, callback_url TEXT, meta TEXT, email TEXT, referrer_code TEXT, referral_fee_percent REAL, receipt_sent_at TEXT, reminder_sent_at TEXT,
    merchant_id INTEGER, store_customer_id INTEGER, merchant_markup_percent REAL, velcro_fee_percent REAL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE dedicated_addresses (id INTEGER PRIMARY KEY, email TEXT, label TEXT, asset TEXT, bank_code TEXT, bank_name TEXT, account_number TEXT, account_name TEXT,
    address TEXT, provider_ref TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE dedicated_address_payments (id INTEGER PRIMARY KEY, address_id INTEGER, switch_reference TEXT, tx_hash TEXT DEFAULT \'\', status TEXT, asset TEXT,
    amount REAL, amount_usd REAL, fiat_amount REAL, fiat_currency TEXT, rate REAL, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE payment_links (id INTEGER PRIMARY KEY, slug TEXT, email TEXT, display_name TEXT, asset TEXT, bank_code TEXT, bank_name TEXT, account_number TEXT,
    account_name TEXT, address TEXT, provider_ref TEXT, status TEXT, created_at TEXT, updated_at TEXT, retired_at TEXT)');
$pdo->exec('CREATE TABLE payment_link_payments (id INTEGER PRIMARY KEY, link_id INTEGER, switch_reference TEXT, tx_hash TEXT DEFAULT \'\', status TEXT, asset TEXT,
    amount REAL, amount_usd REAL, fiat_amount REAL, fiat_currency TEXT, rate REAL, created_at TEXT, updated_at TEXT)');
$pdo->sqliteCreateFunction('NOW', fn () => gmdate('Y-m-d H:i:s'), 0);
(new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);

// The owner: one ordinary sell, two payments to their permanent address (Switch reused the reference), one to their payment link.
$pdo->exec("INSERT INTO transactions (reference, type, status, country, currency, asset, channel, amount, destination_amount, destination_currency, deposit_address, beneficiary, email, created_at)
    VALUES ('ord-1', 'OFFRAMP', 'COMPLETED', 'NG', 'NGN', 'tron:usdt', 'BANK', 20, 30000, 'NGN', 'TXordinary', '{\"bank_code\":\"100004\",\"account_number\":\"9000000000\"}', 'owner@example.com', '2026-12-05 10:00:00')");
$pdo->exec("INSERT INTO dedicated_addresses (id, email, label, asset, bank_code, bank_name, account_number, account_name, address, created_at)
    VALUES (1, 'Owner@Example.com', 'Salary', 'solana:usdc', '100004', 'OPay', '8123456789', 'ADA OWNER', 'So1PermanentAddress111111111111111111111', '2026-12-01 09:00:00')");
$pdo->exec("INSERT INTO dedicated_address_payments (id, address_id, switch_reference, tx_hash, status, asset, amount, fiat_amount, fiat_currency, rate, created_at, updated_at)
    VALUES (1, 1, 'SW-REUSED', 'hashA', 'COMPLETED', 'solana:usdc', 50, 75000, 'NGN', 1500, '2026-12-05 11:00:00', '2026-12-05 11:01:00')");
$pdo->exec("INSERT INTO dedicated_address_payments (id, address_id, switch_reference, tx_hash, status, asset, amount, fiat_amount, fiat_currency, rate, created_at, updated_at)
    VALUES (2, 1, 'SW-REUSED', '', 'PROCESSING', 'solana:usdc', NULL, NULL, NULL, NULL, '2026-12-05 12:00:00', '2026-12-05 12:00:00')");
$pdo->exec("INSERT INTO payment_links (id, slug, email, display_name, asset, bank_code, bank_name, account_number, account_name, address, status, created_at)
    VALUES (1, 'ada', 'owner@example.com', 'Ada Shop', 'base:usdc', '000013', 'GTBank', '0123456789', 'ADA OWNER', '0xLinkAddress', 'ACTIVE', '2026-12-01 09:00:00')");
$pdo->exec("INSERT INTO payment_link_payments (id, link_id, switch_reference, tx_hash, status, asset, amount, fiat_amount, fiat_currency, rate, created_at, updated_at)
    VALUES (1, 1, 'SW-LINK', 'hashL', 'FAILED', 'base:usdc', 10, NULL, 'NGN', NULL, '2026-12-05 09:00:00', '2026-12-05 09:05:00')");
// Someone else's permanent address.
$pdo->exec("INSERT INTO dedicated_addresses (id, email, label, asset, bank_code, bank_name, account_number, account_name, address, created_at)
    VALUES (2, 'other@example.com', NULL, 'tron:usdt', '000014', 'Access Bank', '1111111111', 'OTHER PERSON', 'TOtherAddress', '2026-12-01 09:00:00')");
$pdo->exec("INSERT INTO dedicated_address_payments (id, address_id, switch_reference, tx_hash, status, asset, amount, fiat_amount, fiat_currency, rate, created_at, updated_at)
    VALUES (3, 2, 'SW-OTHER', 'hashO', 'COMPLETED', 'tron:usdt', 5, 7500, 'NGN', 1500, '2026-12-05 08:00:00', '2026-12-05 08:00:00')");

$log = $tmp . '/server.log';
$app = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", __DIR__ . '/support/order_lists_router.php'], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $appPort); $i++) {
    usleep(100000);
}

function ol_call(int $port, string $method, string $path, ?array $body = null, array $headers = []): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\n" . implode('', array_map(static fn ($k, $v) => "{$k}: {$v}\r\n", array_keys($headers), $headers)),
        'content' => $body === null ? '' : json_encode($body),
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $raw = file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    preg_match('/\d{3}/', $http_response_header[0] ?? '', $m);
    return [(int) ($m[0] ?? 0), json_decode((string) $raw, true) ?? []];
}

$failed = 0;
function ol_check(bool $ok, string $msg): void
{
    global $failed;
    echo ($ok ? '✅' : '❌') . " {$msg}\n";
    $failed += $ok ? 0 : 1;
}
$api = static fn (string $method, string $path, ?array $body = null, array $headers = []) => ol_call($GLOBALS['appPort'], $method, $path, $body, $headers);

try {
    $tok = ['X-Ref-Token' => issueReferralToken('owner@example.com')];
    [$code] = $api('GET', '/api/transactions?email=owner%40example.com');
    ol_check($code === 401, 'order history still needs the emailed-code login');

    [$code, $h] = $api('GET', '/api/transactions?email=owner%40example.com', null, $tok);
    $rows = $h['data'] ?? [];
    $refs = array_column($rows, 'reference');
    ol_check($code === 200 && count($rows) === 4, 'the owner sees their ordinary sell plus their 3 permanent-address and payment-link payments');
    ol_check($refs === ['SW-REUSED-2', 'SW-REUSED', 'ord-1', 'SW-LINK'], 'newest first, mixed in by date');
    ol_check(count(array_unique($refs)) === count($refs), 'a reference Switch reused is made unique, so each payment opens on its own');
    $paid = $rows[1];
    ol_check($paid['source'] === 'dedicated' && $paid['type'] === 'OFFRAMP' && $paid['status'] === 'COMPLETED' && (float) $paid['destination_amount'] === 75000.0 && (float) $paid['amount'] === 50.0,
        'a paid permanent-address payment shows as a completed sell with the coin sent and the naira paid');
    ol_check($paid['source_label'] === 'Salary' && $paid['deposit_address'] === 'So1PermanentAddress111111111111111111111' && $paid['hash'] === 'hashA', "it carries the address's name, the address and the deposit hash");
    ol_check(($paid['beneficiary']['account_number'] ?? '') === '******6789' && ($paid['beneficiary']['bank_name'] ?? '') === 'OPay', 'the bank account shows only its last 4 digits');
    ol_check(!array_key_exists('email', $paid), "the customer's list doesn't repeat their email");
    ol_check($rows[0]['amount'] === null && $rows[0]['destination_amount'] === null && $rows[0]['status'] === 'PROCESSING', 'a payment still on its way has no amounts yet');
    ol_check($rows[3]['source'] === 'payment_link' && $rows[3]['source_label'] === 'Ada Shop' && $rows[3]['status'] === 'FAILED', 'a payment to their payment link is listed with the link name');
    ol_check(!in_array('SW-OTHER', $refs, true), "someone else's payments never appear");

    [, $h] = $api('GET', '/api/transactions?email=owner%40example.com&type=ONRAMP', null, $tok);
    ol_check(($h['data'] ?? null) === [], 'a "bank to crypto" filter leaves them out');
    [, $h] = $api('GET', '/api/transactions?email=owner%40example.com&status=COMPLETED', null, $tok);
    ol_check(array_column($h['data'] ?? [], 'reference') === ['SW-REUSED', 'ord-1'], 'a status filter applies to them too');
    [, $h] = $api('GET', '/api/transactions?email=owner%40example.com&offset=50', null, $tok);
    ol_check(($h['data'] ?? null) === [], 'they are only added to the first page');

    [, $login] = $api('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $auth = ['Authorization' => 'Bearer ' . ($login['token'] ?? '')];
    [$code] = $api('GET', '/api/admin/transactions');
    ol_check($code === 401, "the admin's Orders still need the admin login");
    [$code, $all] = $api('GET', '/api/admin/transactions', null, $auth);
    $refs = array_column(is_array($all) ? $all : [], 'reference');
    ol_check($code === 200 && count($refs) === 5 && in_array('SW-OTHER', $refs, true), "the admin's Orders list every customer's permanent-address and link payments");
    $other = array_values(array_filter($all, static fn ($r) => $r['reference'] === 'SW-OTHER'))[0] ?? [];
    ol_check(($other['email'] ?? '') === 'other@example.com' && ($other['beneficiary']['account_number'] ?? '') === '1111111111', 'the admin sees the owner and the whole account number');
    ol_check(($other['channel'] ?? '') === 'DEDICATED' && ($all[0]['reference'] ?? '') === 'SW-REUSED-2', 'marked as a permanent-address payment, newest first');
} finally {
    $pdo = null;
    (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, null);
    proc_terminate($app);
    usleep(200000);
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/data/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    @rmdir($tmp . '/data');
    @rmdir($tmp);
}

echo $failed ? "{$failed} order list checks failed.\n" : "All order list checks passed.\n";
exit($failed ? 1 : 0);
