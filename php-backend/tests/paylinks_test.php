<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Payment links, against a mock Switch account check, over SQLite: the admin switch, verified-email
 * access, link-name rules, the bank name check, the public page (no bank details) and retiring.
 * Run with: php tests/paylinks_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_paylinks_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
foreach (['.referral_schema_v1', '.receipt_schema_v1', '.reminder_schema_v1', '.currency_repair_v1', '.hostfi_schema_v1', '.hostfi_buy_schema_v1', '.hostfi_pool_schema_v1',
          '.merchant_schema_v1', '.merchant_domain_schema_v1', '.store_schema_v1', '.store_schema_v2', '.merchant_payouts_v1', '.payment_links_schema_v1'] as $flag) {
    file_put_contents($tmp . '/data/' . $flag, 'test');
}
$appKey = bin2hex(random_bytes(32));
file_put_contents($tmp . '/data/.app_key', $appKey);

$mockPort = random_int(20000, 30000);
$appPort = random_int(30001, 40000);
putenv('VELCRO_TEST_BASE=' . $tmp);
putenv("SWITCH_BASE_URL=http://127.0.0.1:{$mockPort}");
putenv('SWITCH_SERVICE_KEY=test');
putenv('ADMIN_PASSWORD=correct-horse');
putenv('PAJ_API_KEY=');
putenv('HOSTFI_CLIENT_ID=');
putenv('MAILHIVE_API_KEY=');

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE payment_links (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, email TEXT NOT NULL, display_name TEXT NOT NULL, asset TEXT NOT NULL,
    bank_code TEXT NOT NULL, bank_name TEXT NOT NULL, account_number TEXT NOT NULL, account_name TEXT NOT NULL, address TEXT, provider_ref TEXT,
    status TEXT NOT NULL DEFAULT 'SETTING_UP', created_at TEXT, updated_at TEXT, retired_at TEXT)");
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, type TEXT, status TEXT, email TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

$log = $tmp . '/server.log';
$serve = static fn (int $port, string $router) => proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
$mock = $serve($mockPort, __DIR__ . '/support/switch_lookup_mock.php');
$app = $serve($appPort, __DIR__ . '/support/security_router.php');
foreach ([$mockPort, $appPort] as $port) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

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

    // ── Create ──
    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada'), $adaAuth);
    $d = $res['data'] ?? [];
    check($code === 200 && ($d['status'] ?? '') === 'SETTING_UP' && ($d['account_name'] ?? '') === 'ADA LOVELACE' && ($d['account_last4'] ?? '') === '6789'
        && ($d['url'] ?? '') === 'https://ramp.usevelcro.com/pay/ada' && array_key_exists('address', $d) && $d['address'] === null,
        'create: link saved with the bank name from Switch, waiting for its address');
    [$code] = $app_('POST', '/api/payment-links', $link('ada'), $adaAuth);
    check($code === 409, 'the same link name twice is refused');

    [$code, $res] = $app_('GET', '/api/payment-links?email=' . urlencode($ada), null, $adaAuth);
    check($code === 200 && count($res['data'] ?? []) === 1 && ($res['data'][0]['slug'] ?? '') === 'ada', 'owner sees their link');

    [$code, $res] = $app_('GET', '/api/pay/ada');
    $pub = $res['data'] ?? [];
    $leaks = array_intersect(array_keys($pub), ['account_number', 'account_name', 'account_last4', 'bank_name', 'bank_code', 'email']);
    check($code === 200 && ($pub['display_name'] ?? '') === 'Ada Lovelace' && ($pub['symbol'] ?? '') === 'USDT' && ($pub['network'] ?? '') === 'Solana' && $leaks === [],
        'public pay page: name, coin and network only, no bank details or email');

    // ── Five active links at most ──
    $resetLimits(); // the 10-creations-an-hour limit is real; these steps would hit it
    foreach (['ada-2', 'ada-3', 'ada-4', 'ada-5'] as $s) {
        $app_('POST', '/api/payment-links', $link($s), $adaAuth);
    }
    [$code, $res] = $app_('POST', '/api/payment-links', $link('ada-6'), $adaAuth);
    check($code === 400 && str_contains((string) ($res['message'] ?? ''), '5 active'), 'a sixth active link is refused');

    // ── Retire ──
    [$code] = $app_('POST', '/api/payment-links/ada/retire', ['email' => 'someone.else@gmail.com'], ['X-Ref-Token' => $tokenFor('someone.else@gmail.com')]);
    check($code === 404, "someone else can't retire this link");
    [$code] = $app_('POST', '/api/payment-links/ada/retire', ['email' => $ada], $adaAuth);
    [$pubCode] = $app_('GET', '/api/pay/ada');
    check($code === 200 && $pubCode === 404, 'owner retires the link; its page stops working');
    [$code] = $app_('POST', '/api/payment-links', $link('ada-6'), $adaAuth);
    check($code === 200, 'after retiring one, a new link can be created');

    // ── Admin list ──
    [$code, $res] = $app_('GET', '/api/admin/payment-links', null, $admin);
    check($code === 200 && ($res['enabled'] ?? null) === true && count($res['links'] ?? []) === 6 && ($res['links'][0]['email'] ?? '') === $ada,
        'admin sees every link with its owner');
    $logged = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action IN ('PAYMENT_LINK_CREATED', 'PAYMENT_LINK_RETIRED', 'PAYMENT_LINKS_ENABLED')")->fetchColumn();
    check($logged === 8, 'creating, retiring and switching on are written to the audit log');

    // ── Off again ──
    $app_('POST', '/api/admin/payment-links/settings', ['enabled' => false], $admin);
    [$c1] = $app_('GET', '/api/payment-links?email=' . urlencode($ada), null, $adaAuth);
    [$c2] = $app_('GET', '/api/pay/ada-2');
    check($c1 === 403 && $c2 === 403, 'switched off again: everything says coming soon');
} finally {
    $pdo = null;
    foreach ([$mock, $app] as $p) {
        proc_terminate($p);
    }
    usleep(200000);
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    array_map(static fn ($f) => @unlink($f), array_filter(glob($tmp . '/data/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    @rmdir($tmp . '/data');
    @rmdir($tmp);
}

echo $failed ? "{$failed} payment link checks failed.\n" : "All payment link checks passed.\n";
exit($failed ? 1 : 0);
