<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Anti-fraud checks on the real routes over SQLite: Velcro's own emails, the admin blocklists
 * (emails, domains, wallets, bank accounts), throwaway inboxes and the unpaid-order cap.
 * Every blocked case stops before any provider is called, so no mock provider is needed.
 * Run with: php tests/fraud_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_fraud_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1'] as $flag) {
    file_put_contents($tmp . '/data/' . $flag, 'test');
}
$appPort = random_int(30001, 40000);
putenv('VELCRO_TEST_BASE=' . $tmp);
putenv('SWITCH_BASE_URL=http://127.0.0.1:9'); // never reached: every case here is refused first
putenv('ADMIN_PASSWORD=correct-horse');
putenv('PAJ_API_KEY=');
putenv('HOSTFI_CLIENT_ID=');
putenv('MAILHIVE_API_KEY=');

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT, country TEXT, currency TEXT, asset TEXT, channel TEXT,
    amount REAL, rate REAL, destination_amount REAL, beneficiary TEXT, wallet_address TEXT, hash TEXT, meta TEXT, email TEXT, receipt_sent_at TEXT, deposit_account_number TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE merchants (id INTEGER PRIMARY KEY, email TEXT UNIQUE, slug TEXT, status TEXT)');
$pdo->exec('CREATE TABLE merchant_accounts (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, password_hash TEXT, google_sub TEXT, name TEXT, token_version INTEGER DEFAULT 1, last_login_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

$log = $tmp . '/server.log';
$app = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", __DIR__ . '/support/security_router.php'], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $appPort); $i++) {
    usleep(100000);
}

function call(int $port, string $method, string $path, ?array $body = null, string $auth = ''): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\n" . ($auth !== '' ? "Authorization: {$auth}\r\n" : ''),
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
$app_ = static fn (string $method, string $path, ?array $body = null, string $auth = '') => call($GLOBALS['appPort'], $method, $path, $body, $auth);
$buy = static fn (string $email, string $wallet = '7xKXtg2CW87d97TXJSDpbD5jBkheTqA83TZRuJosgAsU') => $app_('POST', '/api/initiate', [
    'direction' => 'ONRAMP', 'amount' => 500000, 'country' => 'NG', 'asset' => 'solana:usdt', 'email' => $email,
    'beneficiary' => ['wallet_address' => $wallet],
]);
$sell = static fn (string $email, string $account) => $app_('POST', '/api/initiate', [
    'direction' => 'OFFRAMP', 'amount' => 50, 'country' => 'NG', 'asset' => 'solana:usdt', 'email' => $email,
    'beneficiary' => ['account_number' => $account, 'bank_code' => '100004', 'holder_name' => 'Test'],
]);
$blocked = static fn (string $reason) => (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'ORDER_BLOCKED' AND details LIKE " . $pdo->quote('%' . $reason . '%'))->fetchColumn();

try {
    // The scammer from the admin screenshot.
    [$code, $res] = $buy('admin@usevelcro.com');
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'own email'), "an order as admin@usevelcro.com is refused ({$code})");
    check($blocked('velcro_email') === 1, 'and it shows in the audit log');
    [$code] = $buy('ops@pay.usevelcro.com');
    check($code === 400, 'subdomains of usevelcro.com are refused too');

    // Throwaway inboxes, including subdomains of a listed one.
    [$code, $res] = $buy('someone@1secmail.com');
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'Disposable'), 'a temporary inbox (1secmail.com) is refused');
    [$code] = $buy('someone@inbox.mailinator.com');
    check($code === 400, 'a subdomain of a temporary inbox is refused');

    // Admin blocklists, through the real settings endpoint.
    [, $login] = $app_('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $auth = 'Bearer ' . ($login['token'] ?? '');
    [$code, $res] = $app_('POST', '/api/admin/settings', ['blocked_email_domains' => ['gmail.com']], $auth);
    check($code === 400 && str_contains((string) ($res['error'] ?? ''), "can't be blocked"), 'gmail.com cannot be blocked as a whole domain');
    [$code] = $app_('POST', '/api/admin/settings', ['blocked_wallets' => ['not a wallet!']], $auth);
    check($code === 400, 'a malformed wallet is rejected');
    [$code, $res] = $app_('POST', '/api/admin/settings', [
        'blocked_emails' => ['Scammer@Gmail.com', ' scammer@gmail.com '],
        'blocked_email_domains' => ['@fraudmail.xyz'],
        'blocked_wallets' => ['0xAbC0000000000000000000000000000000000001', 'HN7cABqLq46Es1jh92dQQisAq662SmxELLLsHHe4YWrH'],
        'blocked_accounts' => ['0123456789'],
    ], $auth);
    check($code === 200 && ($res['blocked_emails'] ?? null) === ['scammer@gmail.com'] && ($res['blocked_email_domains'] ?? null) === ['fraudmail.xyz']
        && in_array('0xabc0000000000000000000000000000000000001', $res['blocked_wallets'] ?? [], true), 'blocklists are saved cleaned up (lowercase, no duplicates, no @)');

    [$code, $res] = $buy('SCAMMER@gmail.com');
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'support@usevelcro.com'), 'a blocked email is refused, case-insensitively');
    [$code] = $buy('anyone@fraudmail.xyz');
    check($code === 400, 'an email at a blocked domain is refused');
    [$code] = $buy('honest@gmail.com', '0xABC0000000000000000000000000000000000001');
    check($code === 403 && $blocked('blocked_wallet') === 1, 'a buy to a blocked wallet is refused, whatever the email (0x case ignored)');
    [$code] = $sell('honest@gmail.com', '0123456789');
    check($code === 403 && $blocked('blocked_account') === 1, 'a sell paying a blocked bank account is refused');
    [$code, $res] = $app_('POST', '/api/merchant/auth/signup/code', ['email' => 'scammer@gmail.com']);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'support@usevelcro.com'), 'a blocked email cannot get a sign-up code either');
    [$code] = $app_('POST', '/api/merchant/auth/signup/code', ['email' => 'owner@fraudmail.xyz']);
    check($code === 400, 'nor can anyone at a blocked domain');

    // Unblocking a customer also unblocks every wallet and bank account on their orders.
    $evm = '0xDeF0000000000000000000000000000000000002';
    $sol = '9xQeWvG816bUx9EPjHmaT23yvVM2ZWbrrpZb9PusVFin';
    $order = static fn (string $ref, string $type, string $email, array $ben) => $pdo->prepare("INSERT INTO transactions (reference, type, status, email, beneficiary, created_at) VALUES (?, ?, 'COMPLETED', ?, ?, '2026-01-01 00:00:00')")
        ->execute([$ref, $type, $email, json_encode($ben)]);
    $order('ub-buy-sol', 'ONRAMP', 'Regular@gmail.com', ['wallet_address' => $sol]);
    $order('ub-buy-evm', 'ONRAMP', 'regular@gmail.com', ['wallet_address' => $evm]);
    $order('ub-sell', 'OFFRAMP', 'regular@gmail.com', ['account_number' => '2233445566']);
    $order('ub-sell-old', 'OFFRAMP', 'regular@gmail.com', ['accountNumber' => '0122334455']);
    $order('ub-shared', 'OFFRAMP', 'regular@gmail.com', ['account_number' => '5566778899']);
    $order('ub-thief', 'OFFRAMP', 'thief@gmail.com', ['account_number' => '5566778899']);
    $lists = static fn () => array_intersect_key(json_decode((string) file_get_contents($GLOBALS['tmp'] . '/data/settings.json'), true) ?: [], array_flip(['blocked_emails', 'blocked_wallets', 'blocked_accounts']));
    $save = static fn (array $l) => $app_('POST', '/api/admin/settings', $l, $auth);
    $all = [
        'blocked_emails' => ['regular@gmail.com', 'thief@gmail.com'], 'blocked_email_domains' => [],
        'blocked_wallets' => [$sol, $evm, 'HN7cABqLq46Es1jh92dQQisAq662SmxELLLsHHe4YWrH'],
        'blocked_accounts' => ['2233445566', '0122334455', '5566778899', '0123456789'],
    ];
    [, $res] = $save($all);
    check(($res['blocked_accounts'] ?? null) === ['2233445566', '0122334455', '5566778899', '0123456789'], 'account numbers are kept as text, whether or not they start with 0');
    [$code] = $buy('regular@gmail.com', $sol);
    [$code2] = $sell('regular@gmail.com', '2233445566');
    check($code === 400 && $code2 === 400, 'the blocked customer cannot buy or sell');

    [$code] = $app_('POST', '/api/admin/customers/unblock', ['reference' => 'ub-sell']);
    check($code === 401 && $lists()['blocked_emails'] === $all['blocked_emails'], 'unblocking needs the admin login');
    [$code] = $app_('POST', '/api/admin/customers/unblock', ['reference' => 'nope'], $auth);
    check($code === 404, 'an unknown order is refused');

    [$code, $res] = $app_('POST', '/api/admin/customers/unblock', ['reference' => 'ub-sell'], $auth);
    $u = $res['unblocked'] ?? [];
    check($code === 200 && $lists()['blocked_emails'] === ['thief@gmail.com'] && count($u['wallets'] ?? []) === 2 && ($u['accounts'] ?? null) === ['2233445566', '0122334455'],
        "unblocking from one order frees the customer's email, both wallets and both bank accounts");
    check($lists()['blocked_wallets'] === ['HN7cABqLq46Es1jh92dQQisAq662SmxELLLsHHe4YWrH'] && in_array('0123456789', $lists()['blocked_accounts'], true), "other people's wallets and accounts stay blocked");
    check(in_array('5566778899', $lists()['blocked_accounts'], true) && ($u['kept'] ?? null) === [['value' => '5566778899', 'email' => 'thief@gmail.com']],
        'an account a still-blocked customer also used stays blocked, and the admin is told which and why');
    $hits = [$buy('regular@gmail.com', $sol)[0], $buy('regular@gmail.com', $evm)[0], $sell('regular@gmail.com', '2233445566')[0], $sell('regular@gmail.com', '0122334455')[0]];
    check(!array_intersect($hits, [400, 403, 429]), 'and the customer can place orders again with all of them (' . implode(', ', $hits) . ': past the blocklist, to the provider)');
    check((int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'CUSTOMER_UNBLOCKED' AND details LIKE '%regular@gmail.com%'")->fetchColumn() === 1, 'the audit log records it');

    // Someone whose email was taken off the list before this existed, leaving the rest blocked.
    $save(['blocked_emails' => ['thief@gmail.com'], 'blocked_wallets' => [$sol, $evm], 'blocked_accounts' => ['2233445566']]);
    $app_('POST', '/api/admin/customers/unblock', ['reference' => 'ub-buy-evm'], $auth);
    check($lists()['blocked_wallets'] === [] && $lists()['blocked_accounts'] === [], 'a customer left half-blocked (email already removed) is fully freed from any of their orders');

    // The Settings box: deleting the email and saving does the same.
    $save($all);
    $other = '4Nd1mYQzvgQm9QfTdGkWnM7z8bHnZq3KpXyR2sVtUw5a';
    [$code, $res] = $save(['blocked_emails' => ['thief@gmail.com'], 'blocked_wallets' => [...$all['blocked_wallets'], $other], 'blocked_accounts' => $all['blocked_accounts']]);
    check($code === 200 && count($res['unblocked']['wallets'] ?? []) === 2 && count($res['unblocked']['accounts'] ?? []) === 2 && !in_array($sol, $lists()['blocked_wallets'], true),
        'deleting the email in Settings also frees their wallets and accounts');
    check(in_array($other, $lists()['blocked_wallets'], true), 'a wallet added in the same save is still added');
    $save($all);
    [, $res] = $save(['blocked_emails' => ['thief@gmail.com'], 'blocked_wallets' => [$sol, $evm, $sol], 'blocked_accounts' => ['2233445566'], 'blocked_email_domains' => ['fraudmail.xyz']]);
    check(isset($res['unblocked']) && $lists()['blocked_accounts'] === [], 'saving other lists at the same time does not get in the way');
    $order('ub-domain', 'OFFRAMP', 'boss@fraudmail.xyz', ['account_number' => '6677889900']);
    $save(['blocked_emails' => ['boss@fraudmail.xyz'], 'blocked_accounts' => ['6677889900'], 'blocked_email_domains' => []]);
    [, $res] = $save(['blocked_emails' => [], 'blocked_accounts' => ['6677889900'], 'blocked_email_domains' => ['fraudmail.xyz']]);
    check(!isset($res['unblocked']) && $lists()['blocked_accounts'] === ['6677889900'], 'swapping an email for its whole domain is not unblocking: the account stays blocked');
    $save(['blocked_emails' => [], 'blocked_wallets' => [], 'blocked_accounts' => [], 'blocked_email_domains' => []]);
    array_map('unlink', glob($tmp . '/data/ratelimit/order_initiate_*') ?: []); // the orders above count towards the 15-per-10-minutes limit

    // Unpaid-order cap: three open orders in the last 3 hours, the fourth is refused.
    foreach ([1, 2, 3] as $i) {
        $pdo->prepare("INSERT INTO transactions (reference, type, status, email, wallet_address, created_at) VALUES (?, 'ONRAMP', 'AWAITING_DEPOSIT', 'busy@gmail.com', 'w', ?)")
            ->execute(["open-{$i}", gmdate('Y-m-d H:i:s', time() - 600 * $i)]);
    }
    [$code, $res] = $buy('busy@gmail.com', 'BPFLoaderUpgradeab1e11111111111111111111111');
    check($code === 429 && str_contains((string) ($res['message'] ?? ''), 'unpaid orders'), 'a 4th unpaid order within 3 hours is refused');
    $pdo->exec("UPDATE transactions SET created_at = '" . gmdate('Y-m-d H:i:s', time() - 4 * 3600) . "' WHERE reference = 'open-1'");
    [$code] = $buy('busy@gmail.com', 'BPFLoaderUpgradeab1e11111111111111111111111');
    check($code !== 429, 'once one of them is older than 3 hours, a new order is allowed again');

    // The big public list catches services our short list never had.
    [$code] = $buy('someone@0-mail.com');
    check($code === 400, 'a domain only on the public disposable list (0-mail.com) is refused');
    [$code] = $buy('real.person@gmail.com', 'H8UekPGwePSmQ3ttuYGPU1szyFfjZR4N53rymSFwpLPm');
    check($code !== 400, 'a normal Gmail address still gets through');

    // The admin's limits hold even when the API is called directly (defaults: ₦1,000,000 buy, $1–$10,000 sell).
    [$code, $res] = $app_('POST', '/api/initiate', ['direction' => 'ONRAMP', 'amount' => 2500000, 'country' => 'NG', 'asset' => 'solana:usdt',
        'email' => 'big.buyer@gmail.com', 'beneficiary' => ['wallet_address' => 'Bv1qN7a9oP6s5kM3jH2gF8dS4aZ1xC7vB9nM5qW3eR2t']]);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), '₦1,000,000'), 'a ₦2,500,000 buy is refused by the server (largest buy ₦1,000,000)');
    [$code, $res] = $app_('POST', '/api/initiate', ['direction' => 'OFFRAMP', 'amount' => 25000, 'country' => 'NG', 'asset' => 'solana:usdt',
        'email' => 'big.seller@gmail.com', 'beneficiary' => ['account_number' => '2233445566', 'bank_code' => '100004', 'holder_name' => 'Test']]);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), '$10,000'), 'a 25,000 USDT sell is refused by the server (largest sell $10,000)');
    [$code, $res] = $app_('POST', '/api/initiate', ['direction' => 'OFFRAMP', 'amount' => 0.5, 'country' => 'NG', 'asset' => 'solana:usdc',
        'email' => 'tiny.seller@gmail.com', 'beneficiary' => ['account_number' => '3344556677', 'bank_code' => '100004', 'holder_name' => 'Test']]);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'minimum'), 'a 0.5 USDC sell is refused (smallest sell $1)');
    [$code, $res] = $app_('POST', '/api/initiate', ['direction' => 'ONRAMP', 'amount' => 900000, 'country' => 'NG', 'asset' => 'solana:usdt',
        'email' => 'normal.buyer@gmail.com', 'beneficiary' => ['wallet_address' => 'Cw2rO8b0pQ7t6lN4kI3hG9eT5bA2yD8wC0oN6rX4fS3u']]);
    check(!str_contains((string) ($res['message'] ?? ''), 'per order'), 'a ₦900,000 buy is within the limit');

    // Merchant sign-up with Velcro's own address.
    [$code, $res] = $app_('POST', '/api/merchant/auth/signup/code', ['email' => 'support@usevelcro.com']);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'own business email'), 'a merchant cannot sign up as support@usevelcro.com');
} finally {
    $pdo = null;
    proc_terminate($app);
    usleep(200000);
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/data/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), glob($tmp . '/data/ratelimit/*') ?: []);
    @rmdir($tmp . '/data/ratelimit');
    @rmdir($tmp . '/data');
    @rmdir($tmp);
}

// The automatic checks, in-process, with DNS answers supplied so they run offline too.
define('BASE_PATH', $tmp);
@mkdir($tmp . '/data', 0777, true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
check(count(disposableDomains()) > 9000, 'the shipped disposable list loads (' . count(disposableDomains()) . ' domains)');
check(isDisposableDomain('mailinator.com') && isDisposableDomain('inbox.mailinator.com') && !isDisposableDomain('gmail.com') && !isDisposableDomain('com'),
    'disposable lookup matches the domain and its subdomains, never Gmail or a bare TLD');
$noAddr = static fn (string $d): bool => false;
check(emailDomainMailStatus('brandnew-temp.xyz', static fn ($d) => ['mx1.mailinator.com.'], $noAddr) === 'disposable_mx',
    "a new domain whose mail goes to a throwaway service's servers is caught");
check(emailDomainMailStatus('made-up-domain.xyz', static fn ($d) => null, $noAddr) === 'no_mail', 'a domain with no mail servers and no address is caught');
check(emailDomainMailStatus('nullmx.xyz', static fn ($d) => ['.'], $noAddr) === 'no_mail', 'a domain that publishes "no mail here" (null MX) is caught');
check(emailDomainMailStatus('somecompany.ng', static fn ($d) => ['aspmx.l.google.com.'], $noAddr) === 'ok', 'a company domain on Google Workspace passes');
check(emailDomainMailStatus('smallbiz.com.ng', static fn ($d) => null, static fn ($d) => true) === 'ok', 'no MX but an address record passes (mail falls back to it)');
check(emailDomainMailStatus('gmail.com', static fn ($d) => null, $noAddr) === 'ok', 'Gmail and other big providers always pass, whatever DNS says');

echo $failed ? "{$failed} fraud checks failed.\n" : "All fraud checks passed.\n";
exit($failed ? 1 : 0);
