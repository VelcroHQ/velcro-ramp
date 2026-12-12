<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

// ─── Response Helpers ───

/**
 * Send a JSON response and exit.
 *
 * @param array<string,mixed> $data
 */
function jsonResponse(array $data, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Standard success response wrapper.
 *
 * @param mixed $data
 */
function successResponse(mixed $data, string $message = 'Success'): array
{
    return [
        'success' => true,
        'message' => $message,
        'timestamp' => gmdate('c'),
        'data' => $data,
    ];
}

/**
 * Standard error response wrapper.
 */
function errorResponse(string $message, int $status = 400): array
{
    return [
        'success' => false,
        'message' => $message,
        'timestamp' => gmdate('c'),
        'status' => $status,
    ];
}

/**
 * Message safe to show the public: provider errors pass through (e.g. "amount below minimum"),
 * database errors are logged and hidden.
 */
/**
 * What a customer may see for $e. Only our own validation messages (InvalidArgumentException) pass
 * through. Provider and database errors can name our providers or expose their internals
 * (e.g. "\"payer\" is required"), so they are logged and replaced with a generic line.
 */
function publicError(Throwable $e): string
{
    if ($e instanceof InvalidArgumentException) {
        return $e->getMessage();
    }
    error_log('[hidden from customer] ' . get_class($e) . ': ' . $e->getMessage());
    return 'Something went wrong on our side. Please try again shortly.';
}

// ─── CORS ───
function handleCors(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = false;
    if (in_array('*', CORS_ORIGINS, true)) {
        header('Access-Control-Allow-Origin: *');
    } elseif ($origin !== '') {
        if (in_array($origin, CORS_ORIGINS, true)) {
            $allowed = true;
        } elseif (preg_match('#^https?://([a-z0-9-]+\.)*usevelcro\.com(:\d+)?$#i', $origin)) {
            $allowed = true;
        } elseif (preg_match('#^https?://localhost(:\d+)?$#i', $origin)) {
            $allowed = true;
        }
        if ($allowed) {
            header("Access-Control-Allow-Origin: {$origin}");
            header('Access-Control-Allow-Credentials: true');
        }
    }
    header('Access-Control-Allow-Methods: GET, POST, PATCH, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

// ─── Request Helpers ───

/**
 * Get the parsed JSON body or an empty array.
 *
 * @return array<string,mixed>
 */
function getJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Get a value from the JSON body.
 */
function body(array $body, string $key, mixed $default = null): mixed
{
    return $body[$key] ?? $default;
}

/**
 * Get a query parameter.
 */
function query(string $key, mixed $default = null): mixed
{
    return $_GET[$key] ?? $default;
}

/**
 * Get client IP.
 */
function clientIp(): string
{
    // Hostinger's CDN connects from a private address (10.x) and puts the visitor in X-Real-IP, or last in
    // X-Forwarded-For. Those headers are only believed when the connection itself came from such a proxy,
    // so a visitor connecting directly can't pick their own IP.
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $fromProxy = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE); // 10/8, 172.16/12, 192.168/16
    if ($fromProxy) {
        $xff = array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        foreach ([trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? '')), (string) end($xff)] as $real) {
            if (filter_var($real, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $real;
            }
        }
    }
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
}

/**
 * Stricter than FILTER_VALIDATE_EMAIL, which accepts quotes and other characters
 * that break out of HTML/JS when the email is rendered in the dashboards.
 */
function isValidEmail(string $email): bool
{
    return (bool) preg_match('/^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}$/i', $email);
}

const BLOCKED_EMAIL_DOMAINS = [
    'fldubai.com', 'flydubai.com', 'fldubai.net', 'fldubai.org',
    'tempmail.com', 'temp-mail.org', '10minutemail.com', 'guerrillamail.com',
    'mailinator.com', 'yopmail.com', 'trashmail.com', 'sharklasers.com',
    'getairmail.com', 'throwawaymail.com', 'maildrop.cc', 'dispostable.com',
    'crazymailing.com', 'mohmal.com', 'mytemp.email', 'generator.email',
    'emailondeck.com', 'fakemailgenerator.com', 'inboxkitten.com',
    'armyspy.com', 'cuvox.de', 'dayrep.com', 'einrot.com', 'fleckens.hu',
    'gustr.com', 'jourrapide.com', 'rhyta.com', 'superrito.com', 'teleworm.us',
    'nada.ltd', 'burnermail.io', 'dropmail.me', 'getnada.com', 'tempail.com',
    'fakeinbox.com', 'mailcatch.com', 'trashmail.net', 'mytempmail.com',
    '10minutemail.net', '10minemail.com', '20minutemail.com', 'temp-mail.io', 'tempmail.net', 'tempmailo.com',
    'tempmail.dev', 'tempmail.plus', 'tempr.email', 'tmpmail.org', 'tmpmail.net', 'tmail.ws', 'tmpeml.com',
    'guerrillamail.net', 'guerrillamail.org', 'guerrillamail.biz', 'guerrillamail.de', 'guerrillamailblock.com',
    'grr.la', 'pokemail.net', 'spam4.me', 'mailinator.net', 'mailinator2.com', 'yopmail.net', 'yopmail.fr',
    'trashmail.de', 'trashmail.me', 'trashmail.io', 'wegwerfmail.de', 'discard.email', 'discardmail.com',
    'spambox.us', 'mailnesia.com', 'mintemail.com', 'moakt.com', 'moakt.cc', '1secmail.com', '1secmail.net',
    '1secmail.org', 'esiix.com', 'wwjmp.com', 'xojxe.com', 'yoggm.com', 'emlpro.com', 'emltmp.com', 'emlhub.com',
    'minuteinbox.com', 'mailpoof.com', 'tempinbox.com', 'mail-temp.com', 'harakirimail.com', 'mailforspam.com',
    'byom.de', 'mvrht.net', 'emailfake.com', 'email-fake.com', 'fakemail.net', 'linshiyouxiang.net',
];

// Providers real customers use. Never treated as disposable, whatever a list or a DNS answer says.
const SHARED_EMAIL_PROVIDERS = ['gmail.com', 'googlemail.com', 'yahoo.com', 'ymail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
    'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com', 'mail.com', 'gmx.com', 'gmx.net', 'yandex.com', 'zoho.com', 'usevelcro.com'];

function isSharedEmailDomain(string $domain): bool
{
    $domain = strtolower($domain);
    return in_array($domain, SHARED_EMAIL_PROVIDERS, true) || (bool) preg_match('/^(yahoo|hotmail|outlook|live)\.[a-z.]+$/', $domain);
}

const DISPOSABLE_LIST_URL = 'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf';

/** Throwaway-inbox domains as a set: the weekly copy in data/ if there is one, else the list shipped here, plus BLOCKED_EMAIL_DOMAINS. */
function disposableDomains(): array
{
    static $set = null;
    if ($set !== null) {
        return $set;
    }
    $fresh = BASE_PATH . '/data/disposable_email_domains.txt';
    $file = is_file($fresh) && filesize($fresh) > 20000 ? $fresh : __DIR__ . '/disposable_email_domains.txt';
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $domains = array_filter(array_map(static fn ($l) => strtolower(trim($l)), $lines), static fn ($l) => $l !== '' && $l[0] !== '#');
    $set = array_fill_keys(array_merge($domains, BLOCKED_EMAIL_DOMAINS), true);
    foreach (SHARED_EMAIL_PROVIDERS as $d) {
        unset($set[$d]); // a bad entry upstream must never block Gmail & co
    }
    return $set;
}

/** The domain or any parent of it (x.mailinator.com) is a throwaway-inbox service. */
function isDisposableDomain(string $domain): bool
{
    $set = disposableDomains();
    $parts = explode('.', strtolower(trim($domain, '. ')));
    for ($i = 0, $n = count($parts); $i < $n - 1; $i++) {
        if (isset($set[implode('.', array_slice($parts, $i))])) {
            return true;
        }
    }
    return false;
}

/**
 * Can this domain receive mail, and whose servers handle it? Returns 'ok', 'no_mail' (no MX and no
 * address, or a "null MX"), 'disposable_mx' (mail goes to a throwaway service, which catches its brand
 * new domains before any list has them) or 'unknown' (DNS isn't answering: never block on that).
 * $mx and $hasAddress replace the DNS lookups in tests. Answers are cached a day per domain.
 */
function emailDomainMailStatus(string $domain, ?callable $mx = null, ?callable $hasAddress = null): string
{
    $domain = strtolower(trim($domain, '. '));
    if (isSharedEmailDomain($domain)) {
        return 'ok';
    }
    $live = $mx === null;
    $cache = BASE_PATH . '/data/email_dns/' . md5($domain) . '.txt';
    if ($live && is_file($cache) && time() - filemtime($cache) < 86400) {
        return trim((string) @file_get_contents($cache)) ?: 'unknown';
    }
    $mx ??= static function (string $d): ?array {
        $hosts = [];
        return @getmxrr($d, $hosts) ? $hosts : null;
    };
    $hasAddress ??= static fn (string $d): bool => @checkdnsrr($d, 'A') || @checkdnsrr($d, 'AAAA');
    if ($live) {
        static $dnsWorks = null;
        $dnsWorks ??= (bool) @checkdnsrr('gmail.com', 'MX');
        if (!$dnsWorks) {
            return 'unknown';
        }
    }
    $hosts = $mx($domain);
    if ($hosts) {
        $hosts = array_map(static fn ($h) => strtolower(rtrim((string) $h, '.')), $hosts);
        $status = 'ok';
        if ($hosts === [''] || $hosts === ['localhost']) {
            $status = 'no_mail'; // "null MX": the domain says it takes no mail
        }
        foreach ($hosts as $h) {
            if ($h !== '' && isDisposableDomain($h)) {
                $status = 'disposable_mx';
            }
        }
    } else {
        $status = $hasAddress($domain) ? 'ok' : 'no_mail'; // no MX: mail falls back to the A record
    }
    if ($live) {
        @mkdir(dirname($cache), 0755, true);
        @file_put_contents($cache, $status);
    }
    return $status;
}

/** Weekly (from cron): fetch the public list into data/. A bad or short download keeps the old copy. */
function refreshDisposableDomains(bool $force = false): string
{
    $dest = BASE_PATH . '/data/disposable_email_domains.txt';
    if (!$force && is_file($dest) && time() - filemtime($dest) < 7 * 86400) {
        return 'fresh';
    }
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'velcro-ramp']]);
    $body = @file_get_contents(DISPOSABLE_LIST_URL, false, $ctx);
    $lines = $body === false ? [] : array_filter(array_map('trim', explode("\n", $body)), static fn ($l) => (bool) preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/', $l));
    if (count($lines) < 3000) {
        @touch($dest); // try again next week rather than every minute
        return 'failed';
    }
    @file_put_contents($dest, implode("\n", $lines) . "\n");
    return 'updated (' . count($lines) . ' domains)';
}

/** Velcro's own addresses (admin@, support@ …): customers and merchants can't use them. */
function isVelcroEmail(string $email): bool
{
    $domain = strtolower((string) substr((string) strrchr(trim($email), '@'), 1));
    return $domain === 'usevelcro.com' || str_ends_with($domain, '.usevelcro.com');
}

/** One of the admin's blocklists (Settings → Blocked customers), e.g. 'blocked_wallets'. */
function adminBlocklist(string $key): array
{
    try {
        return array_values(array_filter(array_map('strval', (array) (loadSettings()[$key] ?? []))));
    } catch (Throwable $e) {
        return [];
    }
}

const BLOCKED_CUSTOMER_MESSAGE = "We can't take this order. If you think that's a mistake, contact support@usevelcro.com.";
const MAX_OPEN_ORDERS = 3; // unpaid orders one email or wallet can have at once
const STABLECOINS = ['USDT', 'USDC', 'CUSD', 'PYUSD', 'DAI', 'USDE', 'FDUSD', 'TUSD', 'USDS', 'USDG'];

/**
 * The admin's order limits (Settings → Fees and limits), checked on the server too: the site checks
 * them first, but the API can be called directly. $buyNgn is the naira paid for a Nigerian bank-to-
 * crypto order; $sellUsd the dollar value of a crypto-to-bank order when it's known. Ends the request
 * when an amount is outside the limits.
 */
function enforceOrderLimits(?float $buyNgn, ?float $sellUsd, bool $checkSellMin = true): void
{
    $s = loadSettings();
    if ($buyNgn !== null) {
        $max = (float) ($s['buy_max_limit'] ?? 1000000);
        if ($buyNgn > $max) {
            jsonResponse(errorResponse('The maximum per order is ₦' . number_format($max) . '.'), 400);
        }
    }
    if ($sellUsd !== null) {
        $min = (float) ($s['sell_min_limit'] ?? 1);
        $max = (float) ($s['sell_max_limit'] ?? 10000);
        if ($sellUsd > $max) {
            jsonResponse(errorResponse('The maximum per order is $' . number_format($max) . '.'), 400);
        }
        if ($checkSellMin && $sellUsd > 0 && $sellUsd < $min) {
            jsonResponse(errorResponse('The minimum per order is $' . rtrim(rtrim(number_format($min, 2), '0'), '.') . '.'), 400);
        }
    }
}

/**
 * Checks before a new order is created. Ends the request when the email is Velcro's own, the email,
 * wallet or bank account is on the admin's blocklist, or the customer already has MAX_OPEN_ORDERS
 * unpaid orders from the last 3 hours (scammers open many to show victims "Velcro" payment details).
 * Blocked attempts go to the audit log.
 */
function screenNewOrder(string $email, ?string $wallet = null, ?string $account = null): void
{
    $email = strtolower(trim($email));
    $wallet = trim((string) $wallet);
    $wallet = str_starts_with(strtolower($wallet), '0x') ? strtolower($wallet) : $wallet;
    $account = preg_replace('/\D/', '', (string) $account);

    if ($email !== '' && isVelcroEmail($email)) {
        auditLog('ORDER_BLOCKED', ['reason' => 'velcro_email', 'email' => $email, 'wallet' => $wallet ?: null]);
        jsonResponse(errorResponse('Use your own email address. Velcro addresses can\'t place orders.'), 400);
    }
    $hit = ($wallet !== '' && in_array($wallet, adminBlocklist('blocked_wallets'), true)) ? 'wallet'
        : (($account !== '' && in_array($account, adminBlocklist('blocked_accounts'), true)) ? 'account' : null);
    if ($hit) {
        auditLog('ORDER_BLOCKED', ['reason' => "blocked_{$hit}", 'email' => $email ?: null, 'wallet' => $wallet ?: null, 'account' => $account ?: null]);
        jsonResponse(errorResponse(BLOCKED_CUSTOMER_MESSAGE), 403);
    }

    if ($email === '' && $wallet === '') {
        return;
    }
    try {
        $now = strtotime((string) (Database::safeSelect('SELECT NOW() AS now', [], [])[0]['now'] ?? '')) ?: time();
        $where = [];
        $params = [];
        if ($email !== '') {
            $where[] = 'LOWER(`email`) = :email';
            $params['email'] = $email;
        }
        if ($wallet !== '') {
            $where[] = '`wallet_address` = :wallet';
            $params['wallet'] = $wallet;
        }
        $rows = Database::safeSelect(
            "SELECT `created_at` FROM `transactions` WHERE `status` IN ('AWAITING_DEPOSIT', 'PENDING', 'INITIATED') AND (" . implode(' OR ', $where) . ') ORDER BY `id` DESC LIMIT 20',
            $params,
            []
        );
    } catch (Throwable $e) {
        return; // never block a real order because this check failed
    }
    $recent = array_filter($rows, static fn ($r) => (strtotime((string) $r['created_at']) ?: 0) >= $now - 3 * 3600);
    if (count($recent) >= MAX_OPEN_ORDERS) {
        auditLog('ORDER_BLOCKED', ['reason' => 'too_many_unpaid', 'email' => $email ?: null, 'wallet' => $wallet ?: null, 'open' => count($recent)]);
        jsonResponse(errorResponse('You already have ' . MAX_OPEN_ORDERS . ' unpaid orders. Pay one, or wait for them to expire, before starting another.'), 429);
    }
}

/**
 * Validates an email address and checks for disposable domains, spam catch-alls,
 * and bot username patterns (e.g. velcro123172@fldubai.com).
 * Returns an error string if blocked, or null if allowed.
 */
function isSuspiciousEmail(string $email): ?string
{
    $email = strtolower(trim($email));
    if (!isValidEmail($email)) {
        return 'Enter a valid email address';
    }
    $parts = explode('@', $email, 2);
    $user = $parts[0] ?? '';
    $domain = $parts[1] ?? '';

    // Bot pattern: velcro123172@... or brand/bot prefix with trailing digits
    if (preg_match('/^(velcro|ramp|bot|fake|test)\d{3,}@/i', $email) && !str_ends_with($domain, 'usevelcro.com')) {
        return 'Automated and temporary email addresses are not permitted';
    }

    // Emails the admin blocked (Settings → Blocked customers).
    if (in_array($email, array_map('strtolower', adminBlocklist('blocked_emails')), true)) {
        auditLog('EMAIL_BLOCKED', ['email' => $email, 'path' => (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)]);
        return BLOCKED_CUSTOMER_MESSAGE;
    }

    $disposable = 'Disposable and temporary email addresses are not permitted. Please use a permanent email address (e.g. Gmail, Outlook, Yahoo, or your custom domain).';

    // Domains the admin blocked, including their subdomains.
    foreach (array_map('strtolower', adminBlocklist('blocked_email_domains')) as $blocked) {
        if ($domain === $blocked || str_ends_with($domain, '.' . $blocked)) {
            return $disposable;
        }
    }

    // Throwaway-inbox services: the public list (10,000+ domains, refreshed weekly) and ours.
    if (isDisposableDomain($domain)) {
        auditLog('FAKE_EMAIL_BLOCKED', ['email' => $email, 'reason' => 'disposable_list']);
        return $disposable;
    }

    // DNS: domains that can't receive mail (made up, or typos like gmial.con) and new domains whose
    // mail goes to a throwaway service. Off in the test harness unless a test asks for it.
    if (!getenv('VELCRO_TEST_BASE') || getenv('EMAIL_DNS_CHECK') === '1') {
        $mail = emailDomainMailStatus($domain);
        if ($mail === 'disposable_mx') {
            auditLog('FAKE_EMAIL_BLOCKED', ['email' => $email, 'reason' => 'disposable_mail_server']);
            return $disposable;
        }
        if ($mail === 'no_mail') {
            auditLog('FAKE_EMAIL_BLOCKED', ['email' => $email, 'reason' => 'domain_takes_no_mail']);
            return "That email address can't receive mail. Check it for typos, or use another address.";
        }
    }

    return null;
}

// ─── Admin Auth ───

/**
 * Checks the admin password. After 10 failures from one IP, every attempt
 * (even a correct one) is rejected until the 15-minute window rolls over.
 */
function verifyAdminPassword(string $input): bool
{
    $clean = preg_replace('/^Bearer\s+/i', '', trim($input));
    if ($clean === '') {
        return false;
    }
    $rlKey = 'admin_fail_' . clientIp();
    if (ADMIN_PASSWORD_HASH === '' || !rateLimitCheck($rlKey, 10, 900, true)) {
        return false;
    }
    // ADMIN_PASSWORD may be a password_hash() value ($2y$ / $argon2) or a legacy sha256 hex digest.
    $ok = str_starts_with(ADMIN_PASSWORD_HASH, '$')
        ? password_verify($clean, ADMIN_PASSWORD_HASH)
        : hash_equals(ADMIN_PASSWORD_HASH, hash('sha256', $clean));
    if ($ok) {
        return true;
    }
    rateLimitCheck($rlKey, 10, 900);
    return false;
}

const ADMIN_TOKEN_TTL = 12 * 3600;

/**
 * Short-lived admin session token, so the dashboard never has to keep the password.
 * Signed over the password hash: changing ADMIN_PASSWORD logs every session out.
 */
function issueAdminToken(): array
{
    $exp = time() + ADMIN_TOKEN_TTL;
    $sig = hash_hmac('sha256', 'admin|' . $exp . '|' . ADMIN_PASSWORD_HASH, appKey());
    return ['token' => "adm1.{$exp}.{$sig}", 'expires_at' => $exp];
}

function verifyAdminToken(string $input): bool
{
    $clean = preg_replace('/^Bearer\s+/i', '', trim($input));
    if (ADMIN_PASSWORD_HASH === '' || !preg_match('/^adm1\.(\d+)\.([a-f0-9]{64})$/', $clean, $m)) {
        return false;
    }
    if ((int) $m[1] < time()) {
        return false;
    }
    $expected = hash_hmac('sha256', 'admin|' . $m[1] . '|' . ADMIN_PASSWORD_HASH, appKey());
    return hash_equals($expected, $m[2]);
}

function checkAdminIpAllowed(string $ip): bool
{
    $s = loadSettings();
    $allowed = trim((string) ($s['admin_allowed_ips'] ?? ''));
    if ($allowed === '') {
        return true;
    }
    $list = array_filter(array_map('trim', explode(',', $allowed)));
    if (empty($list)) {
        return true;
    }
    return in_array($ip, $list, true);
}

function appKey(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $file = BASE_PATH . '/data/.app_key';
    if (!is_file($file)) {
        $fp = @fopen($file, 'x'); // 'x' fails if another request created it first
        if ($fp) {
            fwrite($fp, bin2hex(random_bytes(32)));
            fclose($fp);
        }
    }
    $key = trim((string) @file_get_contents($file));
    if (strlen($key) < 32) {
        throw new RuntimeException('Signing key unavailable');
    }
    return $key;
}

function requireAdminAuth(): void
{
    $ip = clientIp();
    if (!checkAdminIpAllowed($ip)) {
        auditLog('ADMIN_IP_BLOCKED', ['ip' => $ip, 'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown']);
        jsonResponse(['error' => 'Forbidden'], 403);
    }
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ''; // never from the URL: URLs end up in server logs
    if ($auth === '' && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        $auth = $headers['Authorization'] ?? '';
    }
    if (!verifyAdminToken($auth) && !verifyAdminPassword($auth)) {
        auditLog('ADMIN_AUTH_FAIL', ['ip' => $ip, 'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown']);
        jsonResponse(['error' => 'Unauthorized'], 401);
    }
}

/** Runs $fn once the response has been sent (emails and other slow work the visitor shouldn't wait on). */
function runAfterResponse(callable $fn, string $label = 'Background task'): void
{
    register_shutdown_function(static function () use ($fn, $label): void {
        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            $fn();
        } catch (Throwable $e) {
            error_log("[{$label}] failed: " . $e->getMessage());
        }
    });
}

// ─── Audit Logging ───

function auditLog(string $action, array $details = []): void
{
    try {
        Database::insert('audit_logs', [
            'action' => $action,
            'ip' => $details['ip'] ?? clientIp(),
            'user_agent' => $details['userAgent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'),
            'details' => jsonEncodeNullable($details),
        ]);
    } catch (Throwable $e) {
        error_log('Audit log failed: ' . $e->getMessage());
    }

    // Also keep a file-based rotated log for shared-hosting convenience
    rotateFileLog(AUDIT_LOG_FILE, 5 * 1024 * 1024);
    $entry = [
        'timestamp' => gmdate('c'),
        'action' => $action,
        'ip' => $details['ip'] ?? clientIp(),
        'userAgent' => $details['userAgent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'),
    ] + $details;
    @file_put_contents(AUDIT_LOG_FILE, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
}

function rotateFileLog(string $path, int $maxBytes): void
{
    if (!file_exists($path)) {
        return;
    }
    if (filesize($path) >= $maxBytes) {
        @rename($path, $path . '.' . time() . '.old');
    }
}

// ─── Settings ───

/**
 * Load settings from file, merged with defaults.
 *
 * @return array<string,mixed>
 */
function loadSettings(): array
{
    $defaults = defaultSettings();
    $file = SETTINGS_FILE;
    if (!file_exists($file)) {
        return $defaults;
    }
    $content = @file_get_contents($file);
    if ($content === false || $content === '') {
        return $defaults;
    }
    $data = json_decode($content, true);
    if (!is_array($data)) {
        return $defaults;
    }
    return array_merge($defaults, $data);
}

function saveSettings(array $settings): bool
{
    $dir = dirname(SETTINGS_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $written = @file_put_contents(SETTINGS_FILE, json_encode($settings, JSON_PRETTY_PRINT), LOCK_EX);
    return $written !== false;
}

// ─── Route switches: one on/off per side × provider × coin, set in admin ───

const ROUTE_SIDES = ['buy', 'sell'];
const ROUTE_PROVIDERS = ['switch', 'paj', 'hostfi'];
// Coins HostFi can handle on each side. Switch's list comes from its API, PAJ's from PajApiClient::ASSETS.
const HOSTFI_ROUTE_COINS = ['buy' => ['BTC', 'ETH', 'SOL'], 'sell' => ['BTC', 'ETH', 'SOL', 'USDT', 'USDC']];

function routeKey(string $side, string $provider, string $symbol): string
{
    return strtolower($side) . ':' . strtolower($provider) . ':' . strtoupper($symbol);
}

/**
 * Whether a coin can be bought or sold through a provider. An admin switch wins; without one,
 * Switch and PAJ coins are on and HostFi buys are off. The older single-purpose settings
 * (PAJ USDT/USDC, HostFi sell coins) still give the starting value until the switch is touched.
 */
function routeEnabled(string $side, string $provider, string $symbol, ?array $settings = null): bool
{
    $s = $settings ?? loadSettings();
    $key = routeKey($side, $provider, $symbol);
    $routes = (array) ($s['routes'] ?? []);
    if (array_key_exists($key, $routes)) {
        return (bool) $routes[$key];
    }
    $sym = strtoupper($symbol);
    return match (strtolower($provider)) {
        'hostfi' => strtolower($side) === 'sell' && !empty(((array) ($s['hostfi_assets'] ?? []))[$sym]),
        'paj' => in_array($sym, ['USDT', 'USDC'], true) ? !empty($s['paj_' . strtolower($sym) . '_enabled']) : true,
        default => true,
    };
}

/** Whether a liquidity provider actually offers this asset on the given side. */
function providerSupportsCoin(string $provider, string $side, string $symbol): bool
{
    $sym = strtoupper(trim($symbol));
    $prov = strtolower(trim($provider));
    $s = strtolower(trim($side));
    if ($prov === 'hostfi') {
        return in_array($sym, HOSTFI_ROUTE_COINS[$s] ?? [], true);
    }
    if ($prov === 'paj') {
        return in_array($sym, ['SOL', 'USDT', 'USDC', 'JUP', 'BONK', 'WIF', 'PYTH'], true);
    }
    if ($prov === 'switch') {
        $cache = json_decode((string) @file_get_contents(BASE_PATH . '/data/switch_assets_cache.json'), true) ?: [];
        $list = $cache[$s === 'sell' ? 'offramp' : 'onramp'] ?? null;
        if (is_array($list) && !empty($list)) {
            return array_key_exists($sym, $list);
        }
        return in_array($sym, ['USDT', 'USDC', 'BTC', 'ETH', 'SOL'], true);
    }
    return false;
}

/** Whether any configured provider has this coin enabled on the given side (buy or sell). */
function isCoinRouteEnabled(string $side, string $symbol, ?array $settings = null): bool
{
    $s = $settings ?? loadSettings();
    $sym = strtoupper(trim($symbol));
    foreach (ROUTE_PROVIDERS as $prov) {
        if (providerSupportsCoin($prov, $side, $sym) && routeEnabled($side, $prov, $sym, $s)) {
            return true;
        }
    }
    return false;
}

/** Whether a coin is enabled on at least one side (buy or sell) across any provider. */
function isCoinGloballyEnabled(string $symbol, ?array $settings = null): bool
{
    $s = $settings ?? loadSettings();
    return isCoinRouteEnabled('buy', $symbol, $s) || isCoinRouteEnabled('sell', $symbol, $s);
}

/** All routes that are off, as "side:provider:SYM" keys, for the site to hide. */
function routesOff(): array
{
    $s = loadSettings();
    $off = [];
    foreach ((array) ($s['routes'] ?? []) as $key => $on) {
        if (!$on) {
            $off[] = (string) $key;
        }
    }
    foreach (ROUTE_SIDES as $side) {
        foreach (['USDT', 'USDC'] as $sym) {
            if (!routeEnabled($side, 'paj', $sym, $s)) {
                $off[] = routeKey($side, 'paj', $sym);
            }
        }
    }
    return array_values(array_unique($off));
}

/** Refuse an order on a route that is switched off. */
function requireRouteEnabled(string $side, string $provider, string $symbol): void
{
    if ($symbol === '' || !routeEnabled($side, $provider, $symbol)) {
        jsonResponse(errorResponse(strtoupper($symbol) . ' is not available ' . ($side === 'buy' ? 'for bank to crypto' : 'for crypto to bank') . ' right now'), 400);
    }
}

function getPlatformFee(): float
{
    $settings = loadSettings();
    $fee = (float) ($settings['platform_fee'] ?? DEVELOPER_FEE);
    return is_nan($fee) ? DEVELOPER_FEE : $fee;
}

function getPajFee(): float
{
    $settings = loadSettings();
    $fee = (float) ($settings['paj_fee'] ?? $settings['platform_fee'] ?? DEVELOPER_FEE);
    return is_nan($fee) ? DEVELOPER_FEE : $fee;
}

function getPajRateMargin(): float
{
    $settings = loadSettings();
    $margin = (float) ($settings['paj_rate_margin'] ?? 0.0);
    return is_nan($margin) ? 0.0 : $margin;
}

/**
 * Live USD/NGN onramp (buy) and offramp (sell) rates from Switch or PAJ, or defaults.
 *
 * @return array{buy: float, sell: float}
 */
function getLiveUsdNgnRates(): array
{
    static $rates = null;
    if ($rates !== null) {
        return $rates;
    }
    $buy = null;
    $sell = null;

    // 1. Try Switch stablecoin rates (cached or live)
    try {
        $assets = json_decode((string) @file_get_contents(BASE_PATH . '/data/switch_assets_cache.json'), true) ?: [];
        if (class_exists('SwitchApiClient') && function_exists('switchApi')) {
            foreach (['ONRAMP' => 'onramp', 'OFFRAMP' => 'offramp'] as $dir => $key) {
                $chains = (array) ($assets[$key]['USDT']['chains'] ?? []);
                $chain = array_values(array_intersect(['solana', 'base', 'tron', 'bsc', 'polygon', 'ethereum'], $chains))[0] ?? ($chains[0] ?? 'solana');
                try {
                    $res = switchApi()->getRate(['direction' => $dir, 'country' => 'NG', 'currency' => 'NGN', 'channel' => 'BANK', 'asset' => $chain . ':usdt']);
                    $rate = (float) ($res['data']['rate'] ?? 0);
                    if ($rate > 0) {
                        $dir === 'ONRAMP' ? $buy = $rate : $sell = $rate;
                    }
                } catch (Throwable $e) {
                }
            }
        }
    } catch (Throwable $e) {
    }

    // 2. Try PAJ if Switch didn't provide both
    if (($buy === null || $sell === null) && class_exists('PajApiClient') && function_exists('pajApi')) {
        try {
            $r = pajApi()->getPajRate();
            $on = (float) ($r['onramp']['rate'] ?? 0);
            $off = (float) ($r['offramp']['rate'] ?? 0);
            if ($buy === null && $on > 0) {
                $buy = $on;
            }
            if ($sell === null && $off > 0) {
                $sell = $off;
            }
        } catch (Throwable $e) {
        }
    }

    // 3. Fallbacks
    $buy = $buy ?: ($sell ? $sell * 1.02 : 1400.0);
    $sell = $sell ?: ($buy ? $buy * 0.98 : 1370.0);

    return $rates = ['buy' => round($buy, 2), 'sell' => round($sell, 2)];
}

/**
 * Live USD price of a crypto token (USDT/USDC = 1.0, BTC/ETH/SOL via CoinGecko).
 */
function getCryptoUsdPrice(string $symbol): float
{
    $symbol = strtoupper($symbol);
    if (in_array($symbol, ['USDT', 'USDC'], true)) {
        return 1.0;
    }
    static $prices = null;
    if ($prices === null) {
        $prices = [];
        try {
            $ids = 'bitcoin,ethereum,solana';
            $res = httpRequest('GET', "https://api.coingecko.com/api/v3/simple/price?ids={$ids}&vs_currencies=usd", [
                'headers' => ['Accept: application/json', 'User-Agent: VelcroRamp/1.0'],
                'timeout' => 5,
            ]);
            if (is_array($res)) {
                $prices['BTC'] = (float) ($res['bitcoin']['usd'] ?? 0);
                $prices['ETH'] = (float) ($res['ethereum']['usd'] ?? 0);
                $prices['SOL'] = (float) ($res['solana']['usd'] ?? 0);
            }
        } catch (Throwable $e) {
            error_log('Crypto USD price fetch failed: ' . $e->getMessage());
        }
    }
    return (float) ($prices[$symbol] ?? 0.0);
}

// Every EVM chain Switch lists: one 0x wallet works on all of them.
const EVM_NETWORKS = ['ethereum', 'polygon', 'arbitrum', 'optimism', 'base', 'bnb', 'bsc', 'avalanche', 'gnosis', 'monad',
    'plasma', 'linea', 'mantle', 'hyperevm', 'berachain', 'sonic'];

/** 'evm', 'svm' (Solana), 'tron', or '' for a chain we don't hold a wallet family for. Takes "base:usdc" or "base". */
function chainFamily(?string $assetOrNetwork): string
{
    $network = strtolower(trim(explode(':', (string) $assetOrNetwork)[0] ?? ''));
    return match (true) {
        in_array($network, ['solana', 'svm'], true) => 'svm',
        $network === 'tron' => 'tron',
        in_array($network, EVM_NETWORKS, true) => 'evm',
        default => '',
    };
}

/** Whether an address has the right shape for its chain family. */
function isAddressForFamily(string $address, string $family): bool
{
    return match ($family) {
        'evm' => (bool) preg_match('/^0x[0-9a-fA-F]{40}$/', $address),
        'tron' => (bool) preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address),
        'svm' => (bool) preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address),
        default => false,
    };
}

/** A transaction hash from what a customer pasted: the hash itself, or an explorer link to it. */
function txHashFromInput(string $input): string
{
    $input = trim($input);
    if (preg_match('~(?:/tx/|/transaction/)([A-Za-z0-9]+)~', $input, $m)) {
        return $m[1];
    }
    return $input;
}

/** Whether a transaction hash has the right shape for its chain family. */
function isTxHashForFamily(string $hash, string $family): bool
{
    return match ($family) {
        'evm' => (bool) preg_match('/^0x[0-9a-fA-F]{64}$/', $hash),
        'tron' => (bool) preg_match('/^[0-9a-fA-F]{64}$/', $hash),
        'svm' => (bool) preg_match('/^[1-9A-HJ-NP-Za-km-z]{80,90}$/', $hash),
        default => false,
    };
}

function getDeveloperRecipientForAsset(?string $asset): string
{
    if ($asset === null || $asset === '') {
        return DEVELOPER_RECIPIENT;
    }
    return match (chainFamily($asset)) {
        'svm' => DEVELOPER_RECIPIENT_SVM !== '' ? DEVELOPER_RECIPIENT_SVM : DEVELOPER_RECIPIENT,
        'tron' => DEVELOPER_RECIPIENT_TRON !== '' ? DEVELOPER_RECIPIENT_TRON : DEVELOPER_RECIPIENT,
        'evm' => DEVELOPER_RECIPIENT_EVM !== '' ? DEVELOPER_RECIPIENT_EVM : DEVELOPER_RECIPIENT,
        default => DEVELOPER_RECIPIENT,
    };
}

/**
 * Where Switch sends back a deposit that failed or expired (e.g. the wrong coin, or paid too late): our own fee
 * wallet on that chain, so the money isn't lost and the admin can refund the customer. '' when we hold no wallet
 * of the right kind for that chain, so Switch is never given an address that can't receive there.
 */
function refundAddressForAsset(?string $asset): string
{
    $family = chainFamily($asset);
    $address = trim(getDeveloperRecipientForAsset($asset));
    return $family !== '' && isAddressForFamily($address, $family) ? $address : '';
}

// ─── OTP ───

function generateOTP(): string
{
    return str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
}

function storeOTP(string $key, string $code): void
{
    $expires = (int) (microtime(true) * 1000) + (5 * 60 * 1000);
    Database::execute(
        'INSERT INTO `' . OTP_TABLE . '` (`otp_key`, `code`, `expires_at`, `attempts`) ' .
        'VALUES (:key, :code, :expires, 0) ' .
        'ON DUPLICATE KEY UPDATE `code` = :new_code, `expires_at` = :new_expires, `attempts` = 0',
        ['key' => $key, 'code' => $code, 'expires' => $expires, 'new_code' => $code, 'new_expires' => $expires]
    );
}

function verifyOTP(string $key, string $input): array
{
    $row = Database::selectOne(
        'SELECT * FROM `' . OTP_TABLE . '` WHERE `otp_key` = :key',
        ['key' => $key]
    );
    if ($row === null) {
        return ['valid' => false, 'reason' => 'No OTP requested. Click "Get OTP" first.'];
    }
    $now = (int) (microtime(true) * 1000);
    if ((int) $row['expires_at'] < $now) {
        Database::execute('DELETE FROM `' . OTP_TABLE . '` WHERE `otp_key` = :key', ['key' => $key]);
        return ['valid' => false, 'reason' => 'OTP expired. Request a new one.'];
    }
    if ((int) $row['attempts'] >= 3) {
        Database::execute('DELETE FROM `' . OTP_TABLE . '` WHERE `otp_key` = :key', ['key' => $key]);
        return ['valid' => false, 'reason' => 'Too many failed attempts. Request a new OTP.'];
    }
    if ((string) $row['code'] !== trim($input)) {
        Database::execute(
            'UPDATE `' . OTP_TABLE . '` SET `attempts` = `attempts` + 1 WHERE `otp_key` = :key',
            ['key' => $key]
        );
        $remaining = 3 - ((int) $row['attempts'] + 1);
        return ['valid' => false, 'reason' => 'Invalid OTP. ' . $remaining . ' attempts remaining.'];
    }
    Database::execute('DELETE FROM `' . OTP_TABLE . '` WHERE `otp_key` = :key', ['key' => $key]);
    return ['valid' => true];
}

function cleanupExpiredOtps(): void
{
    $now = (int) (microtime(true) * 1000);
    Database::execute('DELETE FROM `' . OTP_TABLE . '` WHERE `expires_at` < :now', ['now' => $now]);
}

// ─── Withdrawal State ───

function getLastWithdrawalTime(): int
{
    $row = Database::selectOne('SELECT `last_withdrawal_at` FROM `withdrawal_states` WHERE `id` = 1');
    return (int) ($row['last_withdrawal_at'] ?? 0);
}

function setLastWithdrawalTime(int $timestamp): void
{
    Database::execute(
        'UPDATE `withdrawal_states` SET `last_withdrawal_at` = :ts WHERE `id` = 1',
        ['ts' => $timestamp]
    );
}

function isWithdrawalAllowed(string $address): bool
{
    if (empty(WITHDRAWAL_ALLOWED_RECIPIENTS)) {
        return true;
    }
    return in_array(strtolower($address), WITHDRAWAL_ALLOWED_RECIPIENTS, true);
}

// ─── Rate Limiting (simple in-memory + APCu fallback) ───

function rateLimitCheck(string $key, int $max = RATE_LIMIT_MAX_REQUESTS, int $window = RATE_LIMIT_WINDOW_SECONDS, bool $peek = false): bool
{
    // Prefer APCu for shared-hosting persistence across requests
    if (extension_loaded('apcu') && ini_get('apc.enabled')) {
        $cacheKey = 'velcro_rl_' . $key;
        $now = time();
        $windowKey = $cacheKey . '_' . (int) ($now / $window);
        $count = (int) apcu_fetch($windowKey);
        if ($count >= $max) {
            return false;
        }
        if (!$peek) {
            apcu_store($windowKey, $count + 1, $window);
        }
        return true;
    }
    // Fallback: file-based rate limit (slower, but works everywhere)
    $dir = BASE_PATH . '/data/ratelimit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $now = time();
    $file = $dir . '/' . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '_' . (int) ($now / $window) . '.json';
    $count = 0;
    if (file_exists($file)) {
        $count = (int) @file_get_contents($file);
    }
    if ($count >= $max) {
        return false;
    }
    if (!$peek) {
        @file_put_contents($file, (string) ($count + 1), LOCK_EX);
    }
    return true;
}

function rateLimitReset(string $key, int $window = RATE_LIMIT_WINDOW_SECONDS): void
{
    if (extension_loaded('apcu') && ini_get('apc.enabled')) {
        $cacheKey = 'velcro_rl_' . $key;
        $windowKey = $cacheKey . '_' . (int) (time() / $window);
        apcu_delete($windowKey);
    }
    $dir = BASE_PATH . '/data/ratelimit';
    $file = $dir . '/' . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '_' . (int) (time() / $window) . '.json';
    if (file_exists($file)) {
        @unlink($file);
    }
}

// ─── Telegram Real-Time Alerts ───

function sendTelegramAlert(string $htmlMessage): bool
{
    $settings = function_exists('loadSettings') ? loadSettings() : (function_exists('getSettings') ? getSettings() : []);
    $token = !empty($settings['telegram_bot_token']) ? trim((string) $settings['telegram_bot_token']) : (defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : '');
    $chatId = !empty($settings['telegram_chat_id']) ? trim((string) $settings['telegram_chat_id']) : (defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : '');
    $enabled = !empty($settings['telegram_alerts_enabled']) || ($token !== '' && $chatId !== '');

    if (!$enabled || $token === '' || $chatId === '') {
        return false;
    }

    try {
        $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
        $payload = json_encode([
            'chat_id' => $chatId,
            'text' => $htmlMessage,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ]);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
        ]);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code === 200;
    } catch (Throwable $e) {
        error_log('Telegram alert failed: ' . $e->getMessage());
        return false;
    }
}

function ensureReminderSchema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $flag = BASE_PATH . '/data/.reminder_schema_v1';
    if (is_file($flag)) {
        $done = true;
        return;
    }
    try {
        Database::execute('ALTER TABLE `transactions` ADD COLUMN `reminder_sent_at` DATETIME NULL DEFAULT NULL AFTER `receipt_sent_at`');
    } catch (Throwable $e) {}
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

// ─── Mail ───

function getEmailConfig(): array
{
    $s = function_exists('loadSettings') ? loadSettings() : [];
    // The server .env key wins over one saved from the admin page, so a key can be rotated in .env alone.
    $envMailhiveKey = defined('MAILHIVE_API_KEY') ? trim((string) MAILHIVE_API_KEY) : '';
    $mailhiveKey = $envMailhiveKey !== '' ? $envMailhiveKey : trim((string) ($s['mailhive_api_key'] ?? ''));
    $mailFrom = trim((string) ($s['mail_from'] ?? (defined('MAIL_FROM') ? MAIL_FROM : '')));
    $smtpHost = trim((string) ($s['smtp_host'] ?? (defined('SMTP_HOST') ? SMTP_HOST : '')));
    $smtpPort = (int) ($s['smtp_port'] ?? (defined('SMTP_PORT') ? SMTP_PORT : 587));
    $smtpUser = trim((string) ($s['smtp_user'] ?? (defined('SMTP_USER') ? SMTP_USER : '')));
    $smtpPass = (string) ($s['smtp_pass'] ?? (defined('SMTP_PASS') ? SMTP_PASS : ''));
    $smtpFrom = trim((string) ($s['smtp_from'] ?? (defined('SMTP_FROM') ? SMTP_FROM : ($smtpUser ?: $mailFrom))));

    return [
        'mailhive_api_key' => $mailhiveKey,
        'mail_from' => $mailFrom,
        'smtp_host' => $smtpHost,
        'smtp_port' => $smtpPort > 0 ? $smtpPort : 587,
        'smtp_user' => $smtpUser,
        'smtp_pass' => $smtpPass,
        'smtp_from' => $smtpFrom,
    ];
}

function mailConfigured(): bool
{
    $c = getEmailConfig();
    return $c['mailhive_api_key'] !== ''
        || ($c['smtp_host'] !== '' && $c['smtp_user'] !== '' && $c['smtp_pass'] !== '')
        || function_exists('mail');
}

/** Sends one email: Mailhive Send API when MAILHIVE_API_KEY is set, SMTP when configured, or PHP mail() fallback. */
function sendEmailTo(string $to, string $subject, string $html, string $text, string $fromName = 'Velcro'): bool
{
    $to = strtolower(trim($to));
    // Sender display name, e.g. "Northline Exchange via Velcro" for a merchant store. No quotes or line breaks.
    $fromName = trim(preg_replace('/["\r\n<>]+/', '', $fromName) ?? '') ?: 'Velcro';
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log("sendEmailTo skipped invalid email: {$to}");
        return false;
    }

    $c = getEmailConfig();
    $mailhiveKey = $c['mailhive_api_key'];
    $mailFrom = $c['mail_from'];
    $smtpHost = $c['smtp_host'];
    $smtpPort = (int) $c['smtp_port'];
    $smtpUser = $c['smtp_user'];
    $smtpPass = $c['smtp_pass'];
    $smtpFrom = $c['smtp_from'] !== '' ? $c['smtp_from'] : ($smtpUser ?: $mailFrom);

    // 1. Try Mailhive Send API when configured
    if ($mailhiveKey !== '') {
        try {
            $from = $mailFrom !== '' ? $mailFrom : 'noreply@usevelcro.com';
            $res = httpRequest('POST', 'https://api.mailhive.africa/v1/send/emails', [
                'headers' => ['Authorization: Bearer ' . $mailhiveKey],
                'body' => ['from' => $fromName . ' <' . $from . '>', 'to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text],
                'timeout' => 15,
            ]);
            $suppressed = array_map('strtolower', (array) ($res['suppressed'] ?? []));
            if (!empty($res['id']) && !in_array($to, $suppressed, true)) {
                error_log("Mailhive sent email to {$to} (id: {$res['id']})");
                return true;
            }
            error_log("Mailhive suppressed or skipped delivery to {$to}: " . json_encode($res));
        } catch (Throwable $e) {
            error_log("Mailhive send failed for {$to}: " . $e->getMessage() . " - falling back to secondary transport");
        }
    }

    // 2. Try SMTP when configured
    if ($smtpHost !== '' && $smtpUser !== '' && $smtpPass !== '') {
        try {
            if (smtpSend($to, $subject, $html, $text, $fromName, [
                'smtp_host' => $smtpHost, 'smtp_port' => $smtpPort, 'smtp_user' => $smtpUser, 'smtp_pass' => $smtpPass, 'smtp_from' => $smtpFrom
            ])) {
                error_log("SMTP sent email to {$to} via {$smtpHost}");
                return true;
            }
            error_log("SMTP send returned false for {$to} - falling back to mail()");
        } catch (Throwable $e) {
            error_log("SMTP send exception for {$to}: " . $e->getMessage() . " - falling back to mail()");
        }
    }

    // 3. Fallback to PHP mail()
    if (function_exists('mail')) {
        $boundary = md5(uniqid((string) time(), true));
        $from = $smtpFrom !== '' ? $smtpFrom : ($mailFrom !== '' ? $mailFrom : 'noreply@usevelcro.com');
        $cleanFrom = filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : 'noreply@usevelcro.com';
        $headers = [
            'From: "' . $fromName . '" <' . $cleanFrom . '>',
            'Reply-To: ' . $cleanFrom,
            'Return-Path: ' . $cleanFrom,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'X-Mailer: Velcro/1.2.0',
            'Auto-Submitted: auto-generated',
        ];
        $body = "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n{$text}\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n"
            . "--{$boundary}--";
        $ok = @mail($to, $subject, $body, implode("\r\n", $headers), '-f' . $cleanFrom);
        if (!$ok) {
            // Retry without the -f flag in case hosting disallows custom envelope parameters
            $ok = @mail($to, $subject, $body, implode("\r\n", $headers));
        }
        if ($ok) {
            error_log("PHP mail() queued email to {$to} with sender {$cleanFrom}");
        } else {
            error_log("PHP mail() failed to queue email to {$to}");
        }
        return (bool) $ok;
    }

    error_log("No email transport succeeded for recipient: {$to}");
    return false;
}

function sendMail(string $subject, string $html, string $text): array
{
    if (!mailConfigured() || ADMIN_EMAIL === '') {
        return ['sent' => false, 'reason' => 'Email not configured'];
    }
    try {
        $sent = sendEmailTo(ADMIN_EMAIL, $subject, $html, $text);
        if ($sent || MAILHIVE_API_KEY !== '') {
            return ['sent' => $sent];
        }
        $c = getEmailConfig();
        $sender = $c['smtp_from'] ?: ($c['smtp_user'] ?: 'noreply@usevelcro.com');
        $headers = [
            'From: "Velcro Admin" <' . $sender . '>',
            'Reply-To: ' . $sender,
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
        ];
        $sent = mail(ADMIN_EMAIL, $subject, $html, implode("\r\n", $headers));
        return ['sent' => (bool) $sent, 'reason' => $sent ? 'ok' : 'mail() returned false'];
    } catch (Throwable $e) {
        error_log('Email send failed: ' . $e->getMessage());
        return ['sent' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Minimal SMTP client using fsockopen. Supports TLS on port 465/587.
 */
function smtpSend(string $to, string $subject, string $html, string $text, string $fromName = 'Velcro Admin', array $customConfig = []): bool
{
    $c = array_merge(getEmailConfig(), $customConfig);
    $host = $c['smtp_host'];
    $port = (int) $c['smtp_port'];
    $user = $c['smtp_user'];
    $pass = $c['smtp_pass'];
    $from = $c['smtp_from'] !== '' ? $c['smtp_from'] : $user;

    if ($host === '' || $user === '' || $pass === '') {
        error_log('SMTP send skipped: incomplete credentials (host, user or password missing)');
        return false;
    }

    $timeout = 15;
    $isTls = in_array($port, [465, 587], true);
    $prefix = $isTls && $port === 465 ? 'ssl://' : '';

    $fp = @fsockopen($prefix . $host, $port, $errno, $errstr, $timeout);
    if (!$fp) {
        error_log("SMTP connect failed to {$host}:{$port} - {$errstr} ({$errno})");
        return false;
    }

    $read = function () use ($fp): string {
        $data = '';
        while ($line = fgets($fp, 512)) {
            $data .= $line;
            if (substr($line, 3, 1) === ' ') {
                break;
            }
        }
        return $data;
    };
    $cmd = function (string $command) use ($fp, $read): string {
        fwrite($fp, $command . "\r\n");
        return $read();
    };
    $expect = function (string $response, string $expected): bool {
        return str_starts_with($response, $expected);
    };

    $boundary = md5(uniqid((string) time(), true));
    $message = "MIME-Version: 1.0\r\n";
    $message .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
    $message .= "\r\n--{$boundary}\r\n";
    $message .= "Content-Type: text/plain; charset=UTF-8\r\n\r\n{$text}\r\n";
    $message .= "--{$boundary}\r\n";
    $message .= "Content-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n";
    $message .= "--{$boundary}--\r\n";

    $initResp = $read();
    if (!$expect($initResp, '220')) {
        error_log("SMTP unexpected banner from {$host}: " . trim($initResp));
    }
    if (!$expect($cmd('EHLO ' . gethostname()), '250')) {
        fclose($fp);
        error_log("SMTP EHLO rejected by {$host}");
        return false;
    }
    if ($isTls && $port === 587) {
        if (!$expect($cmd('STARTTLS'), '220')) {
            fclose($fp);
            error_log("SMTP STARTTLS rejected by {$host}");
            return false;
        }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            error_log("SMTP TLS handshake failed with {$host}");
            return false;
        }
        if (!$expect($cmd('EHLO ' . gethostname()), '250')) {
            fclose($fp);
            error_log("SMTP post-TLS EHLO rejected by {$host}");
            return false;
        }
    }
    if (!$expect($cmd('AUTH LOGIN'), '334')) {
        fclose($fp);
        error_log("SMTP AUTH LOGIN rejected by {$host}");
        return false;
    }
    if (!$expect($cmd(base64_encode($user)), '334')) {
        fclose($fp);
        error_log("SMTP username rejected by {$host} for user: {$user}");
        return false;
    }
    if (!$expect($cmd(base64_encode($pass)), '235')) {
        fclose($fp);
        error_log("SMTP authentication failed for user: {$user}");
        return false;
    }
    if (!$expect($cmd('MAIL FROM:<' . $from . '>'), '250')) {
        fclose($fp);
        error_log("SMTP MAIL FROM rejected for sender: {$from}");
        return false;
    }
    if (!$expect($cmd('RCPT TO:<' . $to . '>'), '250')) {
        fclose($fp);
        error_log("SMTP RCPT TO rejected for recipient: {$to}");
        return false;
    }
    if (!$expect($cmd('DATA'), '354')) {
        fclose($fp);
        error_log("SMTP DATA command rejected by {$host}");
        return false;
    }

    $cleanFromName = trim(preg_replace('/["\r\n<>]+/', '', $fromName) ?? '') ?: 'Velcro';
    $data = "To: {$to}\r\n";
    $data .= "From: \"{$cleanFromName}\" <{$from}>\r\n";
    $data .= "Reply-To: {$from}\r\n";
    $data .= "Subject: {$subject}\r\n";
    $data .= $message;
    $data .= "\r\n.\r\n";
    $response = $cmd($data);
    $cmd('QUIT');
    fclose($fp);

    $ok = $expect($response, '250');
    if ($ok) {
        error_log("SMTP message accepted by {$host} for {$to}");
    } else {
        error_log("SMTP message rejected by {$host} for {$to}: " . trim($response));
    }
    return $ok;
}

function testEmailDelivery(string $to, array $customConfig = []): array
{
    $to = strtolower(trim($to));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'Invalid destination email address.'];
    }
    $c = array_merge(getEmailConfig(), $customConfig);
    $subject = 'Velcro Test Email - ' . date('Y-m-d H:i:s');
    $html = '<div style="font-family:sans-serif;padding:24px;color:#1e293b;max-width:560px;margin:0 auto;border:1px solid #e2e8f0;border-radius:12px;">'
        . '<h2 style="color:#16a34a;margin-top:0;">Velcro Email Test Successful</h2>'
        . '<p>This test email confirms that your Velcro Ramp email delivery system is functioning properly.</p>'
        . '<p><b>Recipient:</b> ' . htmlspecialchars($to) . '<br>'
        . '<b>Timestamp:</b> ' . gmdate('Y-m-d H:i:s') . ' UTC<br>'
        . '<b>Sender:</b> ' . htmlspecialchars($c['smtp_from'] ?: ($c['smtp_user'] ?: 'Velcro')) . '</p>'
        . '<p style="color:#64748b;font-size:12px;margin-top:30px;border-top:1px solid #e2e8f0;padding-top:12px;">Sent from Velcro Ramp Admin Settings</p></div>';
    $text = "Velcro Email Delivery Test\n\nThis confirms that email delivery is working properly.\nRecipient: {$to}\nTimestamp: " . gmdate('Y-m-d H:i:s') . " UTC";

    // 1. Try Mailhive if set
    if (!empty($c['mailhive_api_key'])) {
        try {
            $from = !empty($c['mail_from']) ? $c['mail_from'] : 'noreply@usevelcro.com';
            $res = httpRequest('POST', 'https://api.mailhive.africa/v1/send/emails', [
                'headers' => ['Authorization: Bearer ' . $c['mailhive_api_key']],
                'body' => ['from' => 'Velcro Admin <' . $from . '>', 'to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text],
                'timeout' => 15,
            ]);
            if (!empty($res['id'])) {
                return ['success' => true, 'transport' => 'Mailhive', 'message' => "Delivered via Mailhive (ID: {$res['id']})"];
            }
            return ['success' => false, 'transport' => 'Mailhive', 'error' => 'Mailhive API returned: ' . json_encode($res)];
        } catch (Throwable $e) {
            return ['success' => false, 'transport' => 'Mailhive', 'error' => 'Mailhive error: ' . $e->getMessage()];
        }
    }

    // 2. Try SMTP if configured
    if (!empty($c['smtp_host']) && !empty($c['smtp_user']) && !empty($c['smtp_pass'])) {
        $sent = smtpSend($to, $subject, $html, $text, 'Velcro Admin', $c);
        if ($sent) {
            return ['success' => true, 'transport' => 'SMTP (' . $c['smtp_host'] . ')', 'message' => "Successfully delivered via SMTP server ({$c['smtp_host']}:{$c['smtp_port']})"];
        }
        return ['success' => false, 'transport' => 'SMTP (' . $c['smtp_host'] . ')', 'error' => "SMTP delivery to {$c['smtp_host']} failed. Check error log or verify credentials/port."];
    }

    // 3. Fallback to PHP mail()
    if (function_exists('mail')) {
        $cleanFrom = filter_var($c['smtp_from'] ?: ($c['mail_from'] ?: 'noreply@usevelcro.com'), FILTER_VALIDATE_EMAIL) ? ($c['smtp_from'] ?: ($c['mail_from'] ?: 'noreply@usevelcro.com')) : 'noreply@usevelcro.com';
        $boundary = md5(uniqid((string) time(), true));
        $headers = [
            'From: "Velcro Admin" <' . $cleanFrom . '>',
            'Reply-To: ' . $cleanFrom,
            'Return-Path: ' . $cleanFrom,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$text}\r\n--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n--{$boundary}--";
        $ok = @mail($to, $subject, $body, implode("\r\n", $headers), '-f' . $cleanFrom);
        if (!$ok) {
            $ok = @mail($to, $subject, $body, implode("\r\n", $headers));
        }
        if ($ok) {
            return ['success' => true, 'transport' => 'PHP mail()', 'message' => "Sent via PHP mail() with sender {$cleanFrom}. Note: shared hosts may delay delivery or deliver to Spam if SPF/DKIM is not configured on the domain."];
        }
        return ['success' => false, 'transport' => 'PHP mail()', 'error' => "PHP mail() returned false. Hosting provider disabled mail() or rejected the sender envelope."];
    }

    return ['success' => false, 'transport' => 'None', 'error' => 'No email transport configured. Please enter your SMTP credentials or Mailhive API key in settings.'];
}

// ─── Webhook Signature Verification ───

/**
 * Verify Switch HMAC-SHA256 webhook signature.
 * Switch computes HMAC-SHA256 of the raw body using the SWITCH_SERVICE_KEY.
 *
 * @param string $rawBody
 * @param ?string $signatureHeader
 * @param string $serviceKey
 */
function verifySwitchWebhook(string $rawBody, ?string $signatureHeader, string $serviceKey): bool
{
    if ($serviceKey === '' || $signatureHeader === null || trim($signatureHeader) === '') {
        return false;
    }
    try {
        $expected = hash_hmac('sha256', $rawBody, $serviceKey);
        return hash_equals($expected, trim($signatureHeader));
    } catch (Throwable $e) {
        error_log('Switch webhook signature verification error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Verify HMAC-SHA256 webhook signature.
 *
 * @param array<string,mixed> $payload
 */
function verifyWebhookSignature(string $secret, array $payload, ?string $signatureHeader, string $algorithm = 'sha256'): bool
{
    if ($secret === '' || $signatureHeader === null || $signatureHeader === '') {
        return false;
    }
    try {
        // Matches the Node implementation:
        // crypto.createHash(alg).update(secret + JSON.stringify(payload)).digest('hex')
        $computed = hash($algorithm, $secret . json_encode($payload));
        return hash_equals($computed, $signatureHeader);
    } catch (Throwable $e) {
        error_log('Webhook signature verification error: ' . $e->getMessage());
        return false;
    }
}

// ─── HTTP Client ───

/**
 * Make an HTTP request using cURL and return decoded JSON.
 *
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function httpRequest(string $method, string $url, array $options = []): array
{
    $headers = $options['headers'] ?? [];
    $body = $options['body'] ?? null;
    $timeout = $options['timeout'] ?? 30;
    $retries = $options['retries'] ?? 0;

    $lastErr = null;
    for ($attempt = 0; $attempt <= $retries; $attempt++) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));

        if ($body !== null) {
            if (is_array($body)) {
                $body = json_encode($body);
                $headers[] = 'Content-Type: application/json';
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            $lastErr = new Exception('cURL error: ' . $err);
            if ($attempt < $retries) {
                usleep((int) (pow(2, $attempt) * 1000000));
                continue;
            }
            throw $lastErr;
        }

        $data = json_decode($response, true);
        if ($data === null && $response !== '') {
            $data = ['raw' => $response];
        }

        if ($status >= 400) {
            $errMsg = $data['message'] ?? $data['error'] ?? "HTTP error: {$status}";
            if (is_array($errMsg)) {
                $errMsg = json_encode($errMsg);
            }
            $lastErr = new Exception((string) $errMsg, $status);
            $isRetryable = $status >= 500 || $status === 0;
            if ($isRetryable && $attempt < $retries) {
                usleep((int) (pow(2, $attempt) * 1000000));
                continue;
            }
            throw $lastErr;
        }

        return $data ?? [];
    }

    throw $lastErr ?? new Exception('Unknown HTTP error');
}

// ─── Status Mapping ───

// Switch's extra statuses: SCHEDULED = payout delayed by Switch's liquidity (still coming);
// BLOCKED = held for a compliance/risk check (Switch may still release it, so it keeps being checked);
// REVERSED = the payout bounced back (finished: the admin has to sort it out with the customer).
const FINAL_STATUSES = ['COMPLETED', 'FAILED', 'CANCELLED', 'EXPIRED', 'REVERSED'];
const POLLABLE_STATUSES = ['PENDING', 'AWAITING_DEPOSIT', 'DETECTED', 'PROCESSING', 'INITIATED', 'CONFIRMED', 'RECEIVED', 'VERIFIED', 'SCHEDULED', 'BLOCKED'];
// Orders the admin has to act on.
const ATTENTION_STATUSES = ['BLOCKED', 'REVERSED'];

const PAJ_STATUS_MAP = [
    'INIT' => 'AWAITING_DEPOSIT',
    'PENDING' => 'AWAITING_DEPOSIT',
    'AWAITING_DEPOSIT' => 'AWAITING_DEPOSIT',
    'PAID' => 'DETECTED',
    'DETECTED' => 'DETECTED',
    'PROCESSING' => 'PROCESSING',
    'COMPLETED' => 'COMPLETED',
    'SUCCESS' => 'COMPLETED',
    'SUCCESSFUL' => 'COMPLETED',
    'DONE' => 'COMPLETED',
    'FAILED' => 'FAILED',
    'CANCELLED' => 'CANCELLED',
    'EXPIRED' => 'EXPIRED',
    'TRANSACTION.COMPLETED' => 'COMPLETED',
    'TRANSACTION.SUCCESSFUL' => 'COMPLETED',
    'TRANSACTION.FAILED' => 'FAILED',
];

function mapPajStatus(?string $raw): string
{
    $s = strtoupper(trim($raw ?? ''));
    return PAJ_STATUS_MAP[$s] ?? $s;
}

/**
 * Calculate accurate USD and NGN volume for any transaction row.
 *
 * @param array<string,mixed> $t
 * @return array{usd: float, ngn: float}
 */
function calculateTxVolumes(array $t): array
{
    $type = strtoupper((string) ($t['type'] ?? ''));
    $channel = strtoupper((string) ($t['channel'] ?? ''));
    $ref = (string) ($t['reference'] ?? '');
    $isPaj = ($channel === 'PAJ' || str_starts_with($ref, 'paj_') || str_starts_with($ref, 'pj_'));
    $currency = strtoupper((string) ($t['currency'] ?? ''));
    $rate = (float) ($t['rate'] ?? 0);
    if ($rate <= 0) {
        $rate = 1500.0;
    }
    $amount = (float) ($t['amount'] ?? 0);
    $destAmount = (float) ($t['destination_amount'] ?? 0);
    $asset = strtoupper((string) ($t['asset'] ?? ''));
    $symbol = str_contains($asset, ':') ? substr($asset, strpos($asset, ':') + 1) : $asset; // Switch assets are "chain:coin"
    $destCurrency = strtoupper((string) ($t['destination_currency'] ?? ''));
    $isDollarAsset = in_array($symbol, ['USDT', 'USDC', 'USD'], true) || in_array($currency, ['USD', 'USDT', 'USDC'], true) || in_array($destCurrency, ['USD', 'USDT', 'USDC'], true);

    $usd = 0.0;
    $ngn = 0.0;

    if ($channel === 'HOSTFI' && $type === 'ONRAMP') {
        // HostFi buy: amount is the naira paid, destination_amount the crypto sent.
        $usdNgn = function_exists('referralUsdNgnRate') ? referralUsdNgnRate() : 1500.0;
        return ['usd' => round($usdNgn > 0 ? $amount / $usdNgn : 0.0, 2), 'ngn' => round($amount, 2)];
    }
    if ($channel === 'HOSTFI') {
        // HostFi sell: amount is the crypto received, destination_amount the naira paid out.
        // `rate` on these rows is naira per coin, so dollar value comes from the USD/NGN rate.
        $ngn = $destAmount;
        $isStable = in_array(explode(':', strtolower($asset))[1] ?? '', ['usdt', 'usdc'], true);
        $usdNgn = function_exists('referralUsdNgnRate') ? referralUsdNgnRate() : 1500.0;
        $usd = $isStable ? $amount : ($usdNgn > 0 ? $destAmount / $usdNgn : 0.0);
        return ['usd' => round($usd, 2), 'ngn' => round($ngn, 2)];
    }

    if ($type === 'ONRAMP') {
        // ONRAMP: User pays in fiat NGN (amount) to buy crypto
        $ngn = $amount;
        if ($isDollarAsset && $destAmount > 0) {
            $usd = $destAmount;
        } else {
            $usd = $amount / $rate;
        }
    } elseif ($type === 'OFFRAMP') {
        // Every sell's `currency` is its payout fiat (NGN), so it can't tell PAJ from Switch.
        if ($isPaj) {
            // PAJ offramp: amount is stored as fiat NGN
            $ngn = $amount;
            $usd = $amount / $rate;
        } else {
            // Switch offramp:
            // destination_amount is NGN payout to user bank
            // amount is crypto/USD sold by user
            if ($destAmount > 0) {
                $ngn = $destAmount;
                $usd = ($isDollarAsset && $amount > 0) ? $amount : ($destAmount / $rate);
            } elseif ($isDollarAsset && $amount > 0) {
                $usd = $amount;
                $ngn = $amount * $rate;
            } else {
                $usd = $amount > 0 ? ($amount / $rate) : 0.0;
                $ngn = $usd * $rate;
            }
        }
    }

    return [
        'usd' => round($usd, 2),
        'ngn' => round($ngn, 2),
    ];
}

/**
 * Get display currency symbol for supported fiat currencies.
 */
function getCurrencySymbol(?string $currency): string
{
    $c = strtoupper(trim((string) ($currency ?: 'NGN')));
    return match ($c) {
        'NGN' => '₦',
        'GHS' => 'GH₵',
        'KES' => 'KSh ',
        'ZAR' => 'R ',
        'XOF' => 'CFA ',
        'XAF' => 'CFA ',
        'EGP' => 'E£ ',
        'MAD' => 'MAD ',
        'UGX' => 'USh ',
        'TZS' => 'TSh ',
        'RWF' => 'RF ',
        'CDF' => 'FC ',
        'ETB' => 'Br ',
        'GMD' => 'D ',
        'GNF' => 'FG ',
        'LRD' => 'L$',
        'MWK' => 'MK ',
        'SLE' => 'Le ',
        'ZMW' => 'ZK ',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        default => ($c !== '' ? "{$c} " : '₦'),
    };
}

/** Fiat currencies an order can be priced or paid out in. Anything else (USDT, SOL, …) is a coin. */
const FIAT_CURRENCIES = ['NGN', 'GHS', 'KES', 'ZAR', 'XOF', 'XAF', 'EGP', 'MAD', 'UGX', 'TZS', 'RWF', 'CDF', 'ETB', 'GMD', 'GNF', 'LRD', 'MWK', 'SLE', 'ZMW', 'USD', 'EUR', 'GBP'];

/**
 * Countries Switch pays out to (sell) and collects from (buy), per its /coverage list.
 * `channels` lists how money moves there, the first being Switch's default. `buy` is false
 * where Switch only pays out. js/rates.js keeps the same list for the country picker.
 */
const SWITCH_COUNTRIES = [
    'NG' => ['currency' => 'NGN', 'channels' => ['BANK'], 'buy' => true],
    'GH' => ['currency' => 'GHS', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'KE' => ['currency' => 'KES', 'channels' => ['MOBILEMONEY', 'BANK'], 'buy' => true],
    'TZ' => ['currency' => 'TZS', 'channels' => ['MOBILEMONEY', 'BANK'], 'buy' => true],
    'UG' => ['currency' => 'UGX', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'RW' => ['currency' => 'RWF', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'CI' => ['currency' => 'XOF', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'SN' => ['currency' => 'XOF', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'BJ' => ['currency' => 'XOF', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'ML' => ['currency' => 'XOF', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'CM' => ['currency' => 'XAF', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'CD' => ['currency' => 'CDF', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'ZM' => ['currency' => 'ZMW', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'MW' => ['currency' => 'MWK', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'SL' => ['currency' => 'SLE', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'LR' => ['currency' => 'LRD', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'GM' => ['currency' => 'GMD', 'channels' => ['MOBILEMONEY'], 'buy' => true],
    'ZA' => ['currency' => 'ZAR', 'channels' => ['BANK'], 'buy' => false],
    'ET' => ['currency' => 'ETB', 'channels' => ['MOBILEMONEY'], 'buy' => false],
    'GA' => ['currency' => 'XAF', 'channels' => ['MOBILEMONEY'], 'buy' => false],
    'GN' => ['currency' => 'GNF', 'channels' => ['MOBILEMONEY'], 'buy' => false],
];

/** The channel to use in a country: the one asked for if Switch supports it there, else its default. */
function switchChannel(?string $country, ?string $requested = null): string
{
    $channels = SWITCH_COUNTRIES[strtoupper(trim((string) $country))]['channels'] ?? ['BANK'];
    $requested = strtoupper(trim((string) $requested));
    return in_array($requested, $channels, true) ? $requested : $channels[0];
}

// ─── Switch coverage: each country's real payout limits and payout time ───
// Saved by the cron (refreshSwitchCoverage) so pages never wait on Switch for it.

const SWITCH_COVERAGE_MAX_AGE = 6 * 3600;

function switchCoverageFile(): string
{
    return BASE_PATH . '/data/switch_coverage.json';
}

/** "$100,000" → 100000.0; null when it isn't an amount. */
function coverageAmount(mixed $v): ?float
{
    $n = preg_replace('/[^0-9.]/', '', (string) $v);
    return $n !== '' && is_numeric($n) ? (float) $n : null;
}

/**
 * Switch's coverage rows → ['NG' => ['BANK' => ['min' => 1.0, 'max' => 100000.0, 'time' => '30-120 seconds']], …].
 * Limits are dollars per order (Switch: "the maximum USD value allowed per transaction").
 */
function parseSwitchCoverage(array $rows): array
{
    $out = [];
    foreach ($rows as $r) {
        $country = strtoupper(trim((string) ($r['country'] ?? '')));
        if (!is_array($r) || !preg_match('/^[A-Z]{2}$/', $country)) {
            continue;
        }
        $limits = is_array($r['payout_limit'] ?? null) ? $r['payout_limit'] : [];
        $times = is_array($r['settlement_time'] ?? null) ? $r['settlement_time'] : [];
        $channels = array_unique(array_merge((array) ($r['channel'] ?? []), array_keys(array_filter($limits, 'is_array'))));
        foreach ($channels as $ch) {
            $ch = strtoupper((string) $ch);
            if (!in_array($ch, ['BANK', 'MOBILEMONEY'], true)) {
                continue;
            }
            $band = is_array($limits[$ch] ?? null) ? $limits[$ch] : [];
            $out[$country][$ch] = [
                'min' => coverageAmount($band['min'] ?? null),
                'max' => coverageAmount($band['max'] ?? null),
                'time' => is_string($times[$ch] ?? null) ? trim($times[$ch]) : null,
            ];
        }
    }
    return $out;
}

/** The saved coverage: ['countries' => […], 'updated_at' => unix time], or empty before the first refresh. */
function switchCoverage(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = json_decode((string) @file_get_contents(switchCoverageFile()), true);
        $cache = is_array($cache) && is_array($cache['countries'] ?? null) ? $cache : ['countries' => [], 'updated_at' => 0];
    }
    return $cache;
}

/** Cron: asks Switch for its coverage when the saved copy is over 6 hours old. Keeps the old copy if Switch fails. Returns countries saved (0 = not refreshed). */
function refreshSwitchCoverage(bool $force = false): int
{
    $saved = json_decode((string) @file_get_contents(switchCoverageFile()), true);
    if (!$force && is_array($saved) && time() - (int) ($saved['updated_at'] ?? 0) < SWITCH_COVERAGE_MAX_AGE) {
        return 0;
    }
    try {
        $countries = parseSwitchCoverage((array) (switchApi()->getCoverage('OFFRAMP')['data'] ?? []));
    } catch (Throwable $e) {
        error_log('[Coverage] refresh failed: ' . $e->getMessage());
        return 0;
    }
    if (!$countries) {
        return 0;
    }
    @file_put_contents(switchCoverageFile(), json_encode(['countries' => $countries, 'updated_at' => time()], JSON_PRETTY_PRINT), LOCK_EX);
    return count($countries);
}

/** Switch's limits and payout time for one country and channel: ['min' => ?float, 'max' => ?float, 'time' => ?string], or null when unknown. */
function switchCountryLimits(string $country, string $channel): ?array
{
    return switchCoverage()['countries'][strtoupper($country)][strtoupper($channel)] ?? null;
}

/** Ends the request when a sell's dollar amount is outside Switch's limits for that country and channel. */
function enforceSwitchCountryLimits(string $country, string $channel, ?float $usd): void
{
    $l = switchCountryLimits($country, $channel);
    if ($usd === null || $usd <= 0 || !$l) {
        return;
    }
    $currency = SWITCH_COUNTRIES[strtoupper($country)]['currency'] ?? strtoupper($country);
    $fmt = static fn (float $v) => '$' . rtrim(rtrim(number_format($v, 2), '0'), '.');
    if ($l['min'] !== null && $usd < $l['min']) {
        jsonResponse(errorResponse("The minimum for payouts in {$currency} is {$fmt($l['min'])}."), 400);
    }
    if ($l['max'] !== null && $usd > $l['max']) {
        jsonResponse(errorResponse("The maximum for payouts in {$currency} is {$fmt($l['max'])}."), 400);
    }
}

function isFiatCurrency($code): bool
{
    return is_string($code) && in_array(strtoupper(trim($code)), FIAT_CURRENCIES, true);
}

/**
 * The fiat side of an order: what a buyer pays in, or what a seller is paid out in.
 * Falls back to the source/destination currency, then NGN, if `currency` holds a coin.
 */
function txFiatCurrency(array $t): string
{
    if (isFiatCurrency($t['currency'] ?? null)) {
        return strtoupper(trim((string) $t['currency']));
    }
    $side = strtoupper((string) ($t['type'] ?? '')) === 'ONRAMP' ? 'source_currency' : 'destination_currency';
    if (isFiatCurrency($t[$side] ?? null)) {
        return strtoupper(trim((string) $t[$side]));
    }
    return 'NGN';
}

/**
 * One-time fix for orders whose `currency` was overwritten with the coin (e.g. USDT) by Switch
 * status updates: buys take the fiat from source_currency, sells from destination_currency, else NGN.
 */
function repairOrderCurrencies(): void
{
    $flag = BASE_PATH . '/data/.currency_repair_v1';
    if (file_exists($flag)) {
        return;
    }
    try {
        $fiat = "'" . implode("','", FIAT_CURRENCIES) . "'";
        $fixed = Database::execute(
            "UPDATE `transactions` SET `currency` = CASE
                WHEN `type` = 'ONRAMP' AND UPPER(`source_currency`) IN ({$fiat}) THEN UPPER(`source_currency`)
                WHEN `type` <> 'ONRAMP' AND UPPER(`destination_currency`) IN ({$fiat}) THEN UPPER(`destination_currency`)
                ELSE 'NGN' END
             WHERE `currency` IS NULL OR UPPER(`currency`) NOT IN ({$fiat})"
        );
        auditLog('ORDER_CURRENCIES_REPAIRED', ['orders_fixed' => $fixed]);
        @file_put_contents($flag, gmdate('c'));
    } catch (Throwable $e) {
        error_log('[Orders] currency repair failed: ' . $e->getMessage());
    }
}

/**
 * Format fiat amount with its appropriate currency symbol.
 */
function formatFiatAmount($amount, ?string $currency = 'NGN'): string
{
    $curr = strtoupper(trim((string) ($currency ?: 'NGN')));
    $symbol = getCurrencySymbol($curr);
    $formatted = number_format((float) $amount, 2);
    return $symbol . $formatted;
}

/**
 * Update a transaction record in the database with authoritative data from Switch.
 * Captures the actual crypto amount deposited (even if different from initial estimate),
 * the actual destination amount (NGN paid to bank or crypto sent to wallet),
 * the exact exchange rate, hash, and status.
 *
 * @param string $reference
 * @param array<string,mixed> $d Switch data payload
 * @return ?array The updated transaction row
 */
function updateSwitchTransactionFromData(string $reference, array $d): ?array
{
    if (empty($d) || empty($d['status'])) {
        return null;
    }

    $rawStatus = (string) $d['status'];
    $normalizedStatus = strtoupper(trim($rawStatus));
    if ($normalizedStatus === 'SUCCESS' || $normalizedStatus === 'SUCCESSFUL') {
        $normalizedStatus = 'COMPLETED';
    }

    $source = $d['source'] ?? [];
    $destination = $d['destination'] ?? [];
    $deposit = $d['deposit'] ?? [];
    $meta = $d['meta'] ?? [];

    if (isset($d['deposit'])) {
        if (isset($d['deposit']['note'])) {
            if (is_array($d['deposit']['note'])) {
                $d['deposit']['note'] = array_map(
                    static fn ($n) => is_string($n) ? str_replace(['30 minutes', '30 minute', '30-minute', '30 mins'], '60 minutes', $n) : $n,
                    $d['deposit']['note']
                );
            } elseif (is_string($d['deposit']['note'])) {
                $d['deposit']['note'] = str_replace(['30 minutes', '30 minute', '30-minute', '30 mins'], '60 minutes', $d['deposit']['note']);
            }
        }
        if (!empty($d['deposit']['expires_at'])) {
            $createdBase = !empty($tx['created_at']) ? strtotime((string) $tx['created_at']) : time();
            $d['deposit']['expires_at'] = gmdate('Y-m-d\TH:i:s.v\Z', $createdBase + 3600);
        }
    }

    $realRate = !empty($d['rate']) ? (float) $d['rate'] : null;
    $hash = $meta['hash'] ?? ($d['hash'] ?? null);
    $explorerUrl = $meta['explorer_url'] ?? ($d['explorer_url'] ?? null);
    $direction = strtoupper((string) ($d['type'] ?? ''));

    // Check existing transaction
    $tx = Database::selectOne(
        'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
        ['ref1' => $reference, 'ref2' => $reference]
    );

    // If still not found, check if $d has reference or id
    if (!$tx && !empty($d['reference'])) {
        $dRef = (string) $d['reference'];
        $tx = Database::selectOne(
            'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
            ['ref1' => $dRef, 'ref2' => $dRef]
        );
    }
    if (!$tx && !empty($d['id'])) {
        $dId = (string) $d['id'];
        $tx = Database::selectOne(
            'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
            ['ref1' => $dId, 'ref2' => $dId]
        );
    }

    // Switch's word wins, but a completed order going back is rare and the customer may already
    // have a receipt, so it's recorded for the admin (the dashboard also flags receipt mismatches).
    if ($tx && strtoupper((string) $tx['status']) === 'COMPLETED' && $normalizedStatus !== 'COMPLETED') {
        auditLog('ORDER_COMPLETION_REVERSED', [
            'reference' => $tx['reference'],
            'new_status' => $normalizedStatus,
            'receipt_sent_at' => $tx['receipt_sent_at'] ?? null,
        ]);
    }

    $isOfframp = ($tx && strtoupper((string)$tx['type']) === 'OFFRAMP') || $direction === 'OFFRAMP';
    // Only ever store a fiat code here. On a buy Switch's destination currency is the coin (USDT),
    // which used to overwrite NGN and label naira amounts as USDT in receipts and the admin.
    $fiatSide = $isOfframp ? ($destination['currency'] ?? null) : ($source['currency'] ?? null);
    $currency = isFiatCurrency($d['currency'] ?? null) ? strtoupper((string) $d['currency'])
        : (isFiatCurrency($fiatSide) ? strtoupper((string) $fiatSide) : null);
    $country = $d['country'] ?? null;
    $switchRef = !empty($d['id']) ? (string)$d['id'] : (!empty($d['reference']) ? (string)$d['reference'] : null);

    if ($isOfframp) {
        // OFFRAMP (Sell crypto for fiat)
        $realCrypto = null;
        if (isset($source['amount']) && (float)$source['amount'] > 0) {
            $realCrypto = (float)$source['amount'];
        } elseif (isset($deposit['amount']) && (float)$deposit['amount'] > 0) {
            $realCrypto = (float)$deposit['amount'];
        }

        $realFiat = isset($destination['amount']) && (float)$destination['amount'] > 0 ? (float)$destination['amount'] : null;

        if (!$realRate && $realCrypto && $realFiat && $realCrypto > 0) {
            $realRate = $realFiat / $realCrypto;
        }

        $srcCurrency = $source['currency'] ?? (!empty($d['asset']) ? (explode(':', (string)$d['asset'])[1] ?? null) : null);
        $dstCurrency = $destination['currency'] ?? ($currency ?? null);

        $params = [
            'status' => $normalizedStatus,
            'real_crypto' => $realCrypto,
            'real_source_amount' => $realCrypto,
            'real_dest_amount' => $realFiat,
            'real_rate' => $realRate,
            'currency' => $currency,
            'country' => $country,
            'src_currency' => $srcCurrency,
            'dst_currency' => $dstCurrency,
            'switch_reference' => $switchRef,
            'hash' => $hash,
            'explorer_url' => $explorerUrl,
            'meta' => jsonEncodeNullable($d),
        ];

        if ($tx && !empty($tx['id'])) {
            $whereSql = 'WHERE `id` = :id';
            $params['id'] = $tx['id'];
        } else {
            $whereSql = 'WHERE `reference` = :ref1 OR `switch_reference` = :ref2';
            $params['ref1'] = $reference;
            $params['ref2'] = $reference;
        }

        Database::safeExecute(
            "UPDATE `transactions` SET 
                `status` = :status,
                `amount` = COALESCE(:real_crypto, `amount`),
                `source_amount` = COALESCE(:real_source_amount, `source_amount`, `amount`),
                `destination_amount` = COALESCE(:real_dest_amount, `destination_amount`),
                `rate` = COALESCE(:real_rate, `rate`),
                `currency` = COALESCE(:currency, `currency`),
                `country` = COALESCE(:country, `country`),
                `source_currency` = COALESCE(:src_currency, `source_currency`),
                `destination_currency` = COALESCE(:dst_currency, `destination_currency`),
                `switch_reference` = COALESCE(`switch_reference`, :switch_reference),
                `hash` = COALESCE(:hash, `hash`),
                `explorer_url` = COALESCE(:explorer_url, `explorer_url`),
                `meta` = :meta,
                `updated_at` = NOW()
            {$whereSql}",
            $params
        );
    } else {
        // ONRAMP (Buy crypto with fiat)
        $storedMeta = $tx['meta'] ?? [];
        if (is_string($storedMeta)) {
            $storedMeta = json_decode($storedMeta, true) ?: [];
        }
        $feePercent = (is_array($storedMeta) && isset($storedMeta['_velcro_onramp_fee_percent']))
            ? (float) $storedMeta['_velcro_onramp_fee_percent']
            : getPlatformFee();

        $d = normalizeSwitchOnrampAmount($d, $feePercent);
        $d['_velcro_onramp_fee_percent'] = $feePercent;
        $destination = $d['destination'] ?? [];
        $feeDev = $d['developer_fee']['amount'] ?? ($d['fee']['developer'] ?? null);

        $realFiat = isset($source['amount']) && (float)$source['amount'] > 0 ? (float)$source['amount'] : null;
        $realCrypto = isset($destination['amount']) && (float)$destination['amount'] > 0 ? (float)$destination['amount'] : null;

        if (!$realRate && $realCrypto && $realFiat && $realCrypto > 0) {
            $realRate = $realFiat / $realCrypto;
        }

        $srcCurrency = $source['currency'] ?? ($currency ?? null);
        $dstCurrency = $destination['currency'] ?? (!empty($d['asset']) ? (explode(':', (string)$d['asset'])[1] ?? null) : null);

        $params = [
            'status' => $normalizedStatus,
            'real_fiat' => $realFiat,
            'real_source_amount' => $realFiat,
            'real_crypto' => $realCrypto,
            'fee_developer' => $feeDev !== null ? (float) $feeDev : null,
            'real_rate' => $realRate,
            'currency' => $currency,
            'country' => $country,
            'src_currency' => $srcCurrency,
            'dst_currency' => $dstCurrency,
            'switch_reference' => $switchRef,
            'hash' => $hash,
            'explorer_url' => $explorerUrl,
            'meta' => jsonEncodeNullable($d),
        ];

        if ($tx && !empty($tx['id'])) {
            $whereSql = 'WHERE `id` = :id';
            $params['id'] = $tx['id'];
        } else {
            $whereSql = 'WHERE `reference` = :ref1 OR `switch_reference` = :ref2';
            $params['ref1'] = $reference;
            $params['ref2'] = $reference;
        }

        Database::safeExecute(
            "UPDATE `transactions` SET 
                `status` = :status,
                `amount` = COALESCE(:real_fiat, `amount`),
                `source_amount` = COALESCE(:real_source_amount, `source_amount`, `amount`),
                `destination_amount` = COALESCE(:real_crypto, `destination_amount`),
                `fee_developer` = COALESCE(:fee_developer, `fee_developer`),
                `rate` = COALESCE(:real_rate, `rate`),
                `currency` = COALESCE(:currency, `currency`),
                `country` = COALESCE(:country, `country`),
                `source_currency` = COALESCE(:src_currency, `source_currency`),
                `destination_currency` = COALESCE(:dst_currency, `destination_currency`),
                `switch_reference` = COALESCE(`switch_reference`, :switch_reference),
                `hash` = COALESCE(:hash, `hash`),
                `explorer_url` = COALESCE(:explorer_url, `explorer_url`),
                `meta` = :meta,
                `updated_at` = NOW()
            {$whereSql}",
            $params
        );
    }

    $finalTx = ($tx && !empty($tx['id']))
        ? Database::selectOne('SELECT * FROM `transactions` WHERE `id` = :id', ['id' => $tx['id']])
        : Database::selectOne('SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2', ['ref1' => $reference, 'ref2' => $reference]);

    if ($finalTx && $normalizedStatus === 'FAILED' && strtoupper((string) ($tx['status'] ?? '')) !== 'FAILED') {
        notifyMerchantOrderIssue($finalTx, 'failed');
    }
    if ($finalTx && in_array($normalizedStatus, ATTENTION_STATUSES, true) && strtoupper((string) ($tx['status'] ?? '')) !== $normalizedStatus) {
        notifyOrderNeedsAttention($finalTx, $normalizedStatus);
    }
    if ($finalTx && $normalizedStatus === 'COMPLETED') {
        if (empty($finalTx['receipt_sent_at'])) {
            sendTransactionReceiptNow($finalTx);
        }
        try {
            $tType = $finalTx['type'];
            $tAmt = number_format((float) ($finalTx['amount'] ?? 0), 2);
            $tDest = number_format((float) ($finalTx['destination_amount'] ?? 0), 4);
            $tAsset = $finalTx['asset'] ?? 'USDT';
            $tCurr = strtoupper((string) ($finalTx['currency'] ?? 'NGN'));
            $currSym = getCurrencySymbol($tCurr);
            $tEmail = !empty($finalTx['email']) ? "\n👤 <b>User:</b> {$finalTx['email']}" : '';
            $tRef = $finalTx['reference'];
            $tProfit = !empty($finalTx['fee_developer']) && (float) $finalTx['fee_developer'] > 0
                ? "\n💰 <b>Platform Fee:</b> " . number_format((float) $finalTx['fee_developer'], 4)
                : '';
            $tHash = !empty($finalTx['hash']) ? "\n🔗 <b>TX:</b> <code>" . substr((string) $finalTx['hash'], 0, 12) . "…</code>" : '';
            
            $flowDesc = ($tType === 'ONRAMP') 
                ? "{$currSym}{$tAmt} {$tCurr} → {$tDest} {$tAsset}"
                : "{$tAmt} {$tAsset} → {$currSym}{$tDest} {$tCurr}";

            sendTelegramAlert("🚀 <b>Velcro Order Completed!</b>\n\n📌 <b>Type:</b> {$tType}\n💵 <b>Amount:</b> {$flowDesc}{$tProfit}{$tEmail}{$tHash}\n🆔 <b>Ref:</b> <code>{$tRef}</code>");
        } catch (Throwable $alertErr) {}
    }

    return $finalTx;
}

/** An order went BLOCKED (compliance hold) or REVERSED (payout bounced): tell the admin, and the store owner for a store order. */
function notifyOrderNeedsAttention(array $t, string $status): void
{
    $what = $status === 'REVERSED' ? 'was reversed' : 'is on hold';
    auditLog('ORDER_NEEDS_ATTENTION', ['reference' => $t['reference'] ?? null, 'status' => $status, 'email' => $t['email'] ?? null]);
    try {
        $why = $status === 'REVERSED'
            ? "The payout bounced back. Check the customer's account details and pay them again or refund them."
            : 'Held for a compliance or risk check. Contact the provider to clear it.';
        $email = !empty($t['email']) ? "\n👤 <b>User:</b> " . htmlspecialchars((string) $t['email']) : '';
        sendTelegramAlert("⚠️ <b>Order {$what}</b>\n\n{$why}{$email}\n🆔 <b>Ref:</b> <code>" . htmlspecialchars((string) ($t['reference'] ?? '')) . '</code>');
    } catch (Throwable $e) {
    }
    if (function_exists('notifyMerchantOrderIssue')) {
        notifyMerchantOrderIssue($t, $what);
    }
}

/** Convert Switch's gross onramp destination to the customer amount once.
 * Keep the fee snapshot in the stored payload so polling uses the order's fee.
 */
function normalizeSwitchOnrampAmount(array $data, float $feePercent): array
{
    if (isset($data['_velcro_onramp_fee_percent'])) {
        return $data;
    }
    if (isset($data['destination']['amount']) && is_numeric($data['destination']['amount'])) {
        $gross = (float) $data['destination']['amount'];
        $factor = $feePercent > 0 && $feePercent < 100 ? 1 - $feePercent / 100 : 1;
        $data['_velcro_onramp_gross_amount'] = $gross;
        $data['_velcro_onramp_fee_percent'] = $feePercent;
        $net = $gross * $factor;
        if ($feePercent > 0 && abs($net - round($net, 2)) < 0.00001) {
            $net = round($net, 2);
        } else {
            $net = round($net, 6);
        }
        $data['destination']['amount'] = $net;
    }
    return $data;
}

function buildExplorerUrl(string $hash, ?string $asset = null): string
{
    $hash = trim($hash);
    if ($hash === '') {
        return '';
    }
    $chain = 'solana';
    if ($asset !== null && $asset !== '') {
        $parts = explode(':', strtolower($asset));
        $chain = $parts[0];
    } elseif (str_starts_with($hash, '0x')) {
        $chain = 'base';
    }

    $map = [
        'solana' => "https://solscan.io/tx/{$hash}",
        'sol' => "https://solscan.io/tx/{$hash}",
        'ethereum' => "https://etherscan.io/tx/{$hash}",
        'eth' => "https://etherscan.io/tx/{$hash}",
        'bsc' => "https://bscscan.com/tx/{$hash}",
        'binance' => "https://bscscan.com/tx/{$hash}",
        'polygon' => "https://polygonscan.com/tx/{$hash}",
        'matic' => "https://polygonscan.com/tx/{$hash}",
        'arbitrum' => "https://arbiscan.io/tx/{$hash}",
        'base' => "https://basescan.org/tx/{$hash}",
        'tron' => "https://tronscan.org/#/transaction/{$hash}",
        'trx' => "https://tronscan.org/#/transaction/{$hash}",
        'optimism' => "https://optimistic.etherscan.io/tx/{$hash}",
        'avalanche' => "https://snowtrace.io/tx/{$hash}",
        'avax' => "https://snowtrace.io/tx/{$hash}",
    ];

    return $map[$chain] ?? (str_starts_with($hash, '0x') ? "https://basescan.org/tx/{$hash}" : "https://solscan.io/tx/{$hash}");
}

require_once __DIR__ . '/emails.php';
