<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Automatic emails: the feature series sent three times a week, over SQLite.
 * Run with: php tests/email_series_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_email_series_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
$appPort = random_int(40001, 50000);
foreach (['VELCRO_TEST_BASE' => $tmp, 'ADMIN_PASSWORD' => 'correct-horse', 'MAILHIVE_API_KEY' => '', 'PAJ_API_KEY' => '', 'HOSTFI_CLIENT_ID' => ''] as $k => $v) {
    putenv("{$k}={$v}");
}

define('BASE_PATH', $tmp);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../router.php';
require_once __DIR__ . '/../db.php';

$pdo = new PDO('sqlite:' . $tmp . '/test.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', fn () => gmdate('Y-m-d H:i:s'), 0);
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT, type TEXT, status TEXT, email TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE otps (otp_key TEXT PRIMARY KEY, code TEXT, expires_at INTEGER, attempts INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE email_campaigns (id INTEGER PRIMARY KEY, subject TEXT, preheader TEXT, title TEXT, body TEXT, image_url TEXT, cta_label TEXT, cta_url TEXT, status TEXT DEFAULT \'SENDING\', created_at TEXT DEFAULT CURRENT_TIMESTAMP, finished_at TEXT)');
$pdo->exec('CREATE TABLE email_campaign_recipients (id INTEGER PRIMARY KEY, campaign_id INTEGER, email TEXT, status TEXT DEFAULT \'PENDING\', sent_at TEXT, UNIQUE (campaign_id, email))');
$pdo->exec('CREATE TABLE email_unsubscribes (email TEXT PRIMARY KEY, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE email_subscribers (id INTEGER PRIMARY KEY, email TEXT UNIQUE, name TEXT, source TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
(new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);

require_once __DIR__ . '/../poll_helpers.php';
require_once __DIR__ . '/../email_series.php';

foreach (['ada@example.com', 'tunde@example.com', 'throwaway@mailinator.com', 'team@usevelcro.com', 'gone@example.com'] as $e) {
    $pdo->prepare("INSERT INTO email_subscribers (email, source) VALUES (?, 'manual_upload')")->execute([$e]);
}
$pdo->exec("INSERT INTO transactions (reference, type, status, email) VALUES ('t1', 'OFFRAMP', 'COMPLETED', 'customer@example.com')");
$pdo->exec("INSERT INTO email_unsubscribes (email) VALUES ('gone@example.com')");

$log = $tmp . '/server.log';
$app = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", __DIR__ . '/support/email_series_router.php'], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $appPort); $i++) {
    usleep(100000);
}

function es_call(string $method, string $path, ?array $body = null, string $auth = ''): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\n" . ($auth !== '' ? "Authorization: {$auth}\r\n" : ''),
        'content' => $body === null ? '' : json_encode($body),
        'ignore_errors' => true,
        'timeout' => 60,
    ]]);
    $raw = file_get_contents("http://127.0.0.1:{$GLOBALS['appPort']}{$path}", false, $ctx);
    preg_match('/\d{3}/', $http_response_header[0] ?? '', $m);
    return [(int) ($m[0] ?? 0), json_decode((string) $raw, true) ?? []];
}

$failed = 0;
function es_check(bool $ok, string $msg): void
{
    global $failed;
    echo ($ok ? '✅' : '❌') . " {$msg}\n";
    $failed += $ok ? 0 : 1;
}

// Lagos is UTC+1. 7 Dec 2026 is a Monday.
$lagos = static fn (int $day, int $hour, int $minute = 0) => gmmktime($hour - 1, $minute, 0, 12, $day, 2026);
$campaigns = static fn () => (int) $pdo->query('SELECT COUNT(*) FROM email_campaigns')->fetchColumn();
$lastCampaign = static fn () => $pdo->query('SELECT * FROM email_campaigns ORDER BY id DESC LIMIT 1')->fetch() ?: [];
$recipientsOf = static fn (int $id) => $pdo->query('SELECT email FROM email_campaign_recipients WHERE campaign_id = ' . $id . ' ORDER BY email')->fetchAll(PDO::FETCH_COLUMN);
$reloadSettings = static function (): void {
    // loadSettings() may cache; the file is the truth
};

try {
    es_check(count(EMAIL_SERIES) === 72 && count(array_unique(array_column(EMAIL_SERIES, 'key'))) === 72, 'the series has 72 emails with distinct names');
    $bad = array_filter(EMAIL_SERIES, static fn ($e) => preg_match('/switch|hostfi|paj\b/i', $e['subject'] . $e['body'] . $e['preheader'])
        || mb_strlen($e['subject']) > 150 || mb_strlen($e['title']) > 150 || mb_strlen($e['preheader']) > 200 || mb_strlen($e['cta_label']) > 60 || !preg_match('#^https://#', $e['cta_url']));
    es_check($bad === [], 'no email names a payment partner, and every one fits the campaign limits');

    $noPicture = array_filter(EMAIL_SERIES, static fn ($e) => !str_contains((string) (emailSeriesFill($e)['image_url'] ?? ''), '/email-assets/series/' . $e['key'] . '.jpg?v='));
    es_check($noPicture === [], 'every email has its own header picture');
    [$tipHtml, $tipText] = renderCampaign(EMAIL_SERIES[0], 'ada@example.com');
    es_check(CAMPAIGN_FROM_NAME === 'Bolu from Velcro', 'the emails come from "Bolu from Velcro"');
    es_check(str_contains($tipHtml, 'Drag this email to your Primary tab') && str_contains($tipText, 'Drag this email to your Primary tab'),
        'each email asks Gmail readers to drag it to Primary (in the picture version and the plain-text one)');
    es_check(emailSeriesTick($lagos(7, 10, 5)) === 0 && $campaigns() === 0, 'nothing is sent while the series is off');

    [$code] = es_call('POST', '/api/admin/email-series/settings', ['enabled' => true, 'days' => [1, 3, 5], 'hour' => 10, 'audience' => 'all']);
    es_check($code === 401, 'changing the series needs the admin login');
    [, $login] = es_call('POST', '/api/admin/login', ['password' => 'correct-horse']);
    $auth = 'Bearer ' . ($login['token'] ?? '');
    [$code] = es_call('POST', '/api/admin/email-series/settings', ['enabled' => true, 'days' => [], 'hour' => 10], $auth);
    es_check($code === 400, 'at least one day is needed');
    [$code] = es_call('POST', '/api/admin/email-series/settings', ['enabled' => true, 'days' => [1, 3, 5], 'hour' => 10, 'audience' => 'all'], $auth);
    es_check($code === 200 && emailSeriesSettings()['enabled'] === true, 'the admin turns the series on (Mon, Wed, Fri at 10:00)');

    es_check(emailSeriesTick($lagos(7, 9, 50)) === 0, 'nothing before 10:00 Lagos time');
    $id = emailSeriesTick($lagos(7, 10, 5));
    $c = $lastCampaign();
    $to = $recipientsOf($id);
    es_check($id > 0 && $c['subject'] === EMAIL_SERIES[0]['subject'], "Monday after 10:00 the first email is queued as a campaign");
    es_check(str_contains((string) $c['image_url'], '/email-assets/series/how-it-works.jpg'), 'the queued email carries its picture');
    es_check($to === ['ada@example.com', 'customer@example.com', 'tunde@example.com'], 'it goes to customers and uploaded emails, without throwaway inboxes, Velcro addresses or people who unsubscribed');
    es_check(emailSeriesTick($lagos(7, 15, 0)) === 0, 'only one email a day');
    es_check(emailSeriesTick($lagos(8, 11, 0)) === 0, 'nothing on a day that is not chosen');
    emailSeriesTick($lagos(9, 10, 1));
    es_check($lastCampaign()['subject'] === EMAIL_SERIES[1]['subject'], 'Wednesday sends the next email in the series');

    [$code] = es_call('POST', '/api/admin/email-series/email', ['key' => 'networks', 'off' => true], $auth);
    emailSeriesTick($lagos(11, 10, 1));
    es_check($code === 200 && $lastCampaign()['subject'] === EMAIL_SERIES[3]['subject'], 'an email the admin switched off is skipped');

    // The emails about other countries, swaps, dedicated addresses and payment links wait for their feature.
    $s = emailSeriesSettings();
    $countriesAt = array_search('countries', array_column(EMAIL_SERIES, 'key'), true);
    $s['next'] = $countriesAt;
    emailSeriesSave($s);
    emailSeriesTick($lagos(14, 10, 1));
    es_check($lastCampaign()['subject'] === EMAIL_SERIES[$countriesAt + 1]['subject'], 'the other-countries email waits while only Nigeria is on');
    $swapAt = array_search('swaps', array_column(EMAIL_SERIES, 'key'), true);
    es_check(!emailSeriesAvailable(EMAIL_SERIES[$swapAt]), 'the swaps email waits until swaps are live');

    $ref = emailSeriesFind('referrals');
    es_check(str_contains($ref['preheader'], '0.3%') && !str_contains($ref['body'], '{referral_fee}'), "the referral email shows the current referral rate");

    [$code, $list] = es_call('GET', '/api/admin/email-series', null, $auth);
    es_check($code === 200 && count($list['emails'] ?? []) === count(EMAIL_SERIES) && ($list['audience_size'] ?? 0) === 3 && count($list['history'] ?? []) === 4, 'the admin sees the series, the audience size and what was sent');
    [$code, $pv] = es_call('GET', '/api/admin/email-series/preview?key=safety-seed', null, $auth);
    es_check($code === 200 && str_contains((string) ($pv['html'] ?? ''), 'seed phrase'), 'an email can be previewed');

    $before = $campaigns();
    [$code, $now] = es_call('POST', '/api/admin/email-series/send-now', [], $auth);
    es_check($code === 200 && $campaigns() === $before + 1 && emailSeriesSettings()['last_date'] === (new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos')))->format('Y-m-d'),
        "\"Send the next one now\" sends it and counts as today's email");

    [$code] = es_call('POST', '/api/admin/email-series/settings', ['enabled' => false, 'days' => [1, 3, 5], 'hour' => 10], $auth);
    es_check($code === 200 && emailSeriesTick($lagos(16, 10, 5)) === 0, 'turning it off stops the emails');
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

echo $failed ? "{$failed} email series checks failed.\n" : "All email series checks passed.\n";
exit($failed ? 1 : 0);
