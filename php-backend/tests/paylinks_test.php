<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Payment links, against a mock Switch, over SQLite: the admin switch, verified-email access, link
 * rules, the bank name check, the permanent address from Switch (static), the public page (no bank
 * details), payments recorded from Switch webhooks (only Switch's own data or signed ones), the cron's
 * retry and missed-webhook check, and retiring.
 * Run with: php tests/paylinks_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_paylinks_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1', '.hostfi_pool_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1', '.payment_links_schema_v1',
          '.payment_link_payments_schema_v1'] as $flag) {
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

// The cron jobs run in this process, on the same SQLite file.
define('BASE_PATH', $tmp);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../switch_api.php';
require_once __DIR__ . '/../routes/payment_links.php';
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

// Same token the app issues after the emailed code (routes/referrals.php issueReferralToken).
$tokenFor = static function (string $email) use ($appKey): string {
    $payload = $email . '|' . (time() + 3600);
    return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . hash_hmac('sha256', $payload, $appKey);
};
$app_ = static fn (string $method, string $path, ?array $body = null, array $headers = []) => call($GLOBALS['appPort'], $method, $path, $body, $headers);
$resetLimits = static fn () => array_map('unlink', glob($tmp . '/data/ratelimit/*') ?: []);
$ada = 'ada.paylinks@gmail.com';
$adaAuth = ['X-Ref-Token' => $tokenFor($ada)];
$link = static fn (string $slug, array $extra = []) => array_merge([
    'email' => $GLOBALS['ada'], 'slug' => $slug, 'display_name' => 'Ada Lovelace', 'asset' => 'solana:usdt',
    'bank_code' => '058', 'bank_name' => 'Guaranty Trust Bank', 'account_number' => '0123456789',
], $extra);
$audits = static fn (string $action) => (int) $GLOBALS['pdo']->query("SELECT COUNT(*) FROM audit_logs WHERE action = " . $GLOBALS['pdo']->quote($action))->fetchColumn();
$initiates = static fn () => json_decode((string) @file_get_contents($tmp . '/switch_initiates.json'), true) ?: [];
$linkRow = static fn (string $slug) => $GLOBALS['pdo']->query('SELECT * FROM payment_links WHERE slug = ' . $GLOBALS['pdo']->quote($slug))->fetch() ?: [];
$paymentRows = static fn () => $GLOBALS['pdo']->query('SELECT * FROM payment_link_payments ORDER BY id')->fetchAll();
// What Switch's status API answers, by reference and by deposit address.
$switchKnows = static fn (array $byRef, array $byAddr = []) => file_put_contents($tmp . '/switch_payments.json', json_encode(['by_reference' => $byRef, 'by_address' => $byAddr]));
$payment = static fn (string $ref, string $status, string $address, string $hash, float $amount, ?float $ngn) => [
    'status' => $status, 'type' => 'OFFRAMP', 'reference' => $ref, 'rate' => 1500,
    'source' => ['amount' => $amount, 'amount_usd' => $amount, 'currency' => 'USDT', 'network' => 'SOLANA'],
    'destination' => ['amount' => $ngn, 'currency' => 'NGN', 'network' => 'FIAT'],
    'deposit' => ['amount' => 10, 'address' => $address, 'asset' => 'solana:usdt'],
    'meta' => $hash !== '' ? ['hash' => $hash] : (object) [],
];
$hook = static fn (array $payload, ?string $signature = null) => call($GLOBALS['appPort'], 'POST', '/webhook/switch', $payload, $signature === null ? [] : ['X-Switch-Signature' => $signature]);
$sign = static fn (array $payload) => hash_hmac('sha256', json_encode($payload), 'test');

try {
    // ── Off by default: "coming soon" everywhere ──
    [, $res] = $app_('GET', '/api/payment-links/config');
    check(($res['data']['enabled'] ?? null) === false && count($res['data']['assets'] ?? []) === 2, 'config: off by default, offers USDT and USDC on Solana');
    [$c1] = $app_('GET', '/api/payment-links?email=' . urlencode($ada), null, $adaAuth);
    [$c2] = $app_('POST', '/api/payment-links', $link('ada'), $adaAuth);
    [$c3, $r3] = $app_('GET', '/api/pay/ada');
    check($c1 === 403 && $c2 === 403 && $c3 === 403 && str_contains((string) ($r3['message'] ?? ''), 'coming soon'), 'while off: list, create and the pay page all say coming soon');

    // ── Admin turns it on ──
    [, $login] = $app_('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $admin = ['Authorization' => 'Bearer ' . ($login['token'] ?? '')];
    [$code] = $app_('POST', '/api/admin/payment-links/settings', ['enabled' => true]);
    check($code === 401, 'admin switch needs the admin login');
    [$code, $res] = $app_('POST', '/api/admin/payment-links/settings', ['enabled' => true], $admin);
    [, $cfg] = $app_('GET', '/api/payment-links/config');
    check($code === 200 && ($cfg['data']['enabled'] ?? null) === true, 'admin turns payment links on');

    // ── Verified email only ──
    [$code] = $app_('POST', '/api/payment-links', $link('ada'));
    check($code === 401, 'create without the emailed-code token is refused');
    [$code] = $app_('POST', '/api/payment-links', $link('ada'), ['X-Ref-Token' => $tokenFor('someone.else@gmail.com')]);
    check($code === 401, "another email's token can't create links for this email");

    // ── Link rules ──
    [$code] = $app_('POST', '/api/payment-links', $link('a'), $adaAuth);
    check($code === 400, 'link name too short is refused');
    [$code] = $app_('POST', '/api/payment-links', $link('Ada Shop!'), $adaAuth);
    check($code === 400, 'link name with spaces or symbols is refused');
    [$code] = $app_('POST', '/api/payment-links', $link('admin'), $adaAuth);
    check($code === 400, 'reserved link name is refused');
    [$code] = $app_('POST', '/api/payment-links', $link('ada', ['asset' => 'base:usdc']), $adaAuth);
    check($code === 400, 'coin not offered for links is refused');
    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada', ['account_number' => '0000000000']), $adaAuth);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), 'verify'), 'bank account that fails the name check is refused');
    check($initiates() === [], 'nothing is asked of Switch for a refused link');

    // ── Create: the permanent address comes from Switch straight away ──
    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada'), $adaAuth);
    $d = $res['data'] ?? [];
    $adaAddress = 'SoLStatic0123456789';
    check($code === 200 && ($d['status'] ?? '') === 'ACTIVE' && ($d['address'] ?? '') === $adaAddress && ($d['account_name'] ?? '') === 'ADA LOVELACE'
        && ($d['account_last4'] ?? '') === '6789' && ($d['url'] ?? '') === 'https://ramp.usevelcro.com/pay/ada',
        'create: link is active with its permanent address and the bank name from Switch');
    $sent = $initiates()[0] ?? [];
    check(($sent['static'] ?? null) === true && ($sent['country'] ?? '') === 'NG' && ($sent['currency'] ?? '') === 'NGN' && ($sent['channel'] ?? '') === 'BANK'
        && ($sent['asset'] ?? '') === 'solana:usdt' && ($sent['beneficiary']['account_number'] ?? '') === '0123456789' && ($sent['beneficiary']['bank_code'] ?? '') === '058'
        && ($sent['beneficiary']['holder_name'] ?? '') === 'ADA LOVELACE' && ($sent['refund_address'] ?? '') === $feeWallet && ($sent['developer_recipient'] ?? '') === $feeWallet,
        'Switch is asked for a static address for that bank account, with our wallet for refunds and the fee');
    check($audits('PAYMENT_LINK_ACTIVE') === 1, 'the new address is written to the audit log');
    [$code] = $app_('POST', '/api/payment-links', $link('ada'), $adaAuth);
    check($code === 409, 'the same link name twice is refused');
    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada-two'), $adaAuth);
    check($code === 409 && str_contains((string) ($res['message'] ?? ''), 'already has a payment link'), 'a second live link for the same bank account is refused (Switch would give the same address)');

    [$code, $res] = $app_('GET', '/api/payment-links?email=' . urlencode($ada), null, $adaAuth);
    check($code === 200 && count($res['data'] ?? []) === 1 && ($res['data'][0]['slug'] ?? '') === 'ada' && ($res['data'][0]['payments']['paid_count'] ?? null) === 0,
        'owner sees their link, with no payments yet');

    [$code, $res] = $app_('GET', '/api/pay/ada');
    $pub = $res['data'] ?? [];
    $leaks = array_intersect(array_keys($pub), ['account_number', 'account_name', 'account_last4', 'bank_name', 'bank_code', 'email', 'payments']);
    check($code === 200 && ($pub['display_name'] ?? '') === 'Ada Lovelace' && ($pub['symbol'] ?? '') === 'USDT' && ($pub['address'] ?? '') === $adaAddress && $leaks === [],
        'public pay page: name, coin and address only, no bank details, email or payments');

    // ── Switch down: the link waits, the cron finishes it ──
    touch($tmp . '/switch_initiate_fail');
    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada-wait', ['account_number' => '0123400001']), $adaAuth);
    $msg = json_encode($res);
    check($code === 200 && ($res['data']['status'] ?? '') === 'SETTING_UP' && array_key_exists('address', $res['data'] ?? []) && $res['data']['address'] === null && !str_contains($msg, 'liquidity'),
        'Switch failing: the link is saved and waits for its address, without Switch\'s error');
    check($audits('PAYMENT_LINK_ADDRESS_FAILED') === 1, "Switch's reason goes to the audit log");
    [, $res] = $app_('GET', '/api/pay/ada-wait');
    check(($res['data']['status'] ?? '') === 'SETTING_UP' && array_key_exists('address', $res['data'] ?? []) && $res['data']['address'] === null, 'its pay page says it is not ready yet');
    unlink($tmp . '/switch_initiate_fail');
    check(paymentLinksFinishSetup() === 0 && ($linkRow('ada-wait')['status'] ?? '') === 'SETTING_UP', 'cron waits five minutes before trying again');
    $pdo->exec("UPDATE payment_links SET updated_at = '2000-01-01 00:00:00' WHERE slug = 'ada-wait'");
    check(paymentLinksFinishSetup() === 1 && ($linkRow('ada-wait')['status'] ?? '') === 'ACTIVE' && ($linkRow('ada-wait')['address'] ?? '') === 'SoLStatic0123400001',
        'cron: the waiting link gets its address once Switch is back');

    // ── Five active links at most ──
    $resetLimits(); // the 10-creations-an-hour limit is real; these steps would hit it
    foreach (['ada-3' => '0123400003', 'ada-4' => '0123400004', 'ada-5' => '0123400005'] as $s => $acct) {
        $app_('POST', '/api/payment-links', $link($s, ['account_number' => $acct]), $adaAuth);
    }
    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada-6', ['account_number' => '0123400006']), $adaAuth);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), '5 active'), 'a sixth active link is refused');

    // ── Payments arrive as Switch webhooks ──
    $provider = (string) ($linkRow('ada')['provider_ref'] ?? '');
    $switchKnows([$provider => $payment($provider, 'AWAITING_DEPOSIT', $adaAddress, '', 10, null)]);
    [$code] = $hook(['data' => ['reference' => $provider, 'status' => 'AWAITING_DEPOSIT']]);
    check($code === 200 && $paymentRows() === [], "Switch's note about the new address isn't a payment");

    $switchKnows([]);
    [$code] = $hook(['data' => $payment('forged-1', 'COMPLETED', $adaAddress, 'fakehash', 5000, 7500000)]);
    check($code === 200 && $paymentRows() === [] && $audits('PAYMENT_LINK_WEBHOOK_UNVERIFIED') === 1,
        "an unsigned webhook Switch knows nothing about is logged, not recorded");
    $forged = $payment('forged-2', 'COMPLETED', $adaAddress, 'fakehash', 5000, 7500000);
    [$code] = $hook(['data' => $forged], 'not-the-signature');
    check($code === 401 && $paymentRows() === [], 'a webhook with a wrong signature is rejected');

    $switchKnows(['dep-1' => $payment('dep-1', 'PROCESSING', $adaAddress, 'hash-1', 25, 37500)]);
    [$code] = $hook(['data' => ['reference' => 'dep-1', 'status' => 'COMPLETED']]);
    $rows = $paymentRows();
    check($code === 200 && count($rows) === 1 && $rows[0]['status'] === 'PROCESSING' && (float) $rows[0]['amount'] === 25.0 && $rows[0]['tx_hash'] === 'hash-1'
        && (int) $rows[0]['link_id'] === (int) $linkRow('ada')['id'],
        "a payment is recorded from Switch's own data (the webhook's claim of COMPLETED is ignored)");

    $switchKnows(['dep-1' => $payment('dep-1', 'COMPLETED', $adaAddress, 'hash-1', 25, 37450)]);
    $hook(['data' => ['reference' => 'dep-1']]);
    $hook(['data' => ['reference' => 'dep-1']]); // Switch retries
    $rows = $paymentRows();
    check(count($rows) === 1 && $rows[0]['status'] === 'COMPLETED' && (float) $rows[0]['fiat_amount'] === 37450.0 && $audits('PAYMENT_LINK_PAYMENT_COMPLETED') === 1,
        'completed once: a retried webhook adds nothing and logs nothing twice');

    $switchKnows(['dep-1' => $payment('dep-1', 'PROCESSING', $adaAddress, 'hash-1', 25, 37450)]);
    $hook(['data' => ['reference' => 'dep-1']]);
    check(($paymentRows()[0]['status'] ?? '') === 'COMPLETED', 'a late webhook never moves a payment backwards');

    $switchKnows(['dep-1' => $payment('dep-1', 'COMPLETED', $adaAddress, 'hash-2', 10, 15000)]);
    $hook(['data' => ['reference' => 'dep-1']]);
    check(count($paymentRows()) === 2, 'a second deposit under the same reference is a separate payment (told apart by its hash)');

    $switchKnows([]);
    $signed = ['data' => $payment('dep-2', 'FAILED', $adaAddress, 'hash-3', 3, null)];
    [$code] = $hook($signed, $sign($signed));
    $last = $paymentRows()[2] ?? [];
    check($code === 200 && ($last['status'] ?? '') === 'FAILED' && $audits('PAYMENT_LINK_PAYMENT_FAILED') === 1,
        "a signed webhook is recorded even before Switch's status API has it");

    [, $res] = $app_('GET', '/api/payment-links?email=' . urlencode($ada), null, $adaAuth);
    $mine = array_column($res['data'] ?? [], null, 'slug');
    $p = $mine['ada']['payments'] ?? [];
    check(($p['paid_count'] ?? 0) === 2 && (float) ($p['paid_total'] ?? 0) === 52450.0 && count($p['recent'] ?? []) === 3
        && ($p['recent'][0]['status'] ?? '') === 'failed' && ($p['recent'][0]['amount'] ?? '') === '3 USDT' && ($p['recent'][1]['status'] ?? '') === 'paid',
        'owner sees what reached their bank, and the latest payments');
    check(($mine['ada-wait']['payments']['paid_count'] ?? null) === 0 && ($mine['ada-wait']['payments']['recent'] ?? null) === [], "other links show only their own payments");

    // ── Cron: a payment whose webhook never came ──
    $switchKnows([], [$adaAddress => $payment('dep-4', 'COMPLETED', $adaAddress, 'hash-4', 7, 10500)]);
    $pdo->exec("UPDATE payment_links SET updated_at = '2000-01-01 00:00:00' WHERE slug = 'ada'");
    paymentLinksCheckPayments(10);
    $dep4 = $pdo->query("SELECT * FROM payment_link_payments WHERE switch_reference = 'dep-4'")->fetch() ?: [];
    check(($dep4['status'] ?? '') === 'COMPLETED' && (int) ($dep4['link_id'] ?? 0) === (int) $linkRow('ada')['id'], 'cron finds a payment Switch has but no webhook brought');

    // ── A deposit that didn't show: the owner pastes its hash ──
    $confirms = static fn () => json_decode((string) @file_get_contents($tmp . '/switch_confirms.json'), true) ?: [];
    $sigHash = '4v' . str_repeat('B', 86);
    [$code] = $app_('POST', '/api/payment-links/ada/confirm', ['email' => $ada, 'hash' => '0xabc'], $adaAuth);
    check($code === 400 && $confirms() === [], 'payment link: a hash of the wrong shape is refused');
    [$code, $res] = $app_('POST', '/api/payment-links/ada/confirm', ['email' => $ada, 'hash' => $sigHash], $adaAuth);
    $c = $confirms();
    $row = $pdo->query('SELECT * FROM payment_link_payments WHERE tx_hash = ' . $pdo->quote($sigHash))->fetch() ?: [];
    check($code === 200 && count($c) === 1 && ($c[0]['hash'] ?? '') === $sigHash && ($c[0]['reference'] ?? '') === (string) ($linkRow('ada')['provider_ref'] ?? '-') && ($row['switch_reference'] ?? '') === ($c[0]['reference'] ?? '-') && ($row['status'] ?? '') === 'PROCESSING',
        "payment link: Switch is asked to credit the pasted transaction to the link's own payment");
    [$code] = $app_('POST', '/api/payment-links/ada/confirm', ['email' => 'someone.else@gmail.com', 'hash' => $sigHash], ['X-Ref-Token' => $tokenFor('someone.else@gmail.com')]);
    check($code === 404, "payment link: someone else can't confirm deposits on it");

    // ── Retire ──
    [$code] = $app_('POST', '/api/payment-links/ada/retire', ['email' => 'someone.else@gmail.com'], ['X-Ref-Token' => $tokenFor('someone.else@gmail.com')]);
    check($code === 404, "someone else can't retire this link");
    [$code] = $app_('POST', '/api/payment-links/ada/retire', ['email' => $ada], $adaAuth);
    [$pubCode] = $app_('GET', '/api/pay/ada');
    check($code === 200 && $pubCode === 404, 'owner retires the link; its page stops working');
    $switchKnows(['dep-5' => $payment('dep-5', 'COMPLETED', $adaAddress, 'hash-5', 4, 6000)]);
    $hook(['data' => ['reference' => 'dep-5']]);
    $dep5 = $pdo->query("SELECT * FROM payment_link_payments WHERE switch_reference = 'dep-5'")->fetch() ?: [];
    check((int) ($dep5['link_id'] ?? 0) === (int) $linkRow('ada')['id'], 'a payment still sent to a retired address is recorded on that link');

    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada-again'), $adaAuth);
    check($code === 200 && ($res['data']['address'] ?? '') === $adaAddress, 'after retiring, the bank account can have a link again (Switch gives the same address back)');
    $switchKnows(['dep-6' => $payment('dep-6', 'PROCESSING', $adaAddress, 'hash-6', 2, null)]);
    $hook(['data' => ['reference' => 'dep-6']]);
    $dep6 = $pdo->query("SELECT * FROM payment_link_payments WHERE switch_reference = 'dep-6'")->fetch() ?: [];
    check((int) ($dep6['link_id'] ?? 0) === (int) $linkRow('ada-again')['id'], 'new payments to that address go to the live link, not the retired one');

    // ── Admin list ──
    [$code, $res] = $app_('GET', '/api/admin/payment-links', null, $admin);
    $all = array_column($res['links'] ?? [], null, 'slug');
    check($code === 200 && ($res['enabled'] ?? null) === true && count($all) === 6 && ($all['ada']['email'] ?? '') === $ada
        && ($all['ada']['paid_count'] ?? 0) === 4 && ($all['ada']['address_any'] ?? '') === $adaAddress,
        'admin sees every link with its owner, address and what it has paid out');
    $logged = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action IN ('PAYMENT_LINK_CREATED', 'PAYMENT_LINK_RETIRED', 'PAYMENT_LINKS_ENABLED')")->fetchColumn();
    check($logged === 8, 'creating, retiring and switching on are written to the audit log');

    // ── Off again ──
    $app_('POST', '/api/admin/payment-links/settings', ['enabled' => false], $admin);
    [$c1] = $app_('GET', '/api/payment-links?email=' . urlencode($ada), null, $adaAuth);
    [$c2] = $app_('GET', '/api/pay/ada-3');
    check($c1 === 403 && $c2 === 403, 'switched off again: everything says coming soon');
    $switchKnows(['dep-7' => $payment('dep-7', 'COMPLETED', 'SoLStatic0123400003', 'hash-7', 1, 1500)]);
    $hook(['data' => ['reference' => 'dep-7']]);
    check((bool) $pdo->query("SELECT COUNT(*) FROM payment_link_payments WHERE switch_reference = 'dep-7'")->fetchColumn(), 'payments are still recorded while the feature is off');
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

echo $failed ? "{$failed} payment link checks failed.\n" : "All payment link checks passed.\n";
exit($failed ? 1 : 0);
