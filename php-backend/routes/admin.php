<?php

declare(strict_types=1);

require_once __DIR__ . '/../switch_api.php';
require_once __DIR__ . '/../paj_api.php';
require_once __DIR__ . '/../poll_helpers.php';
require_once __DIR__ . '/../emails.php';
require_once __DIR__ . '/hostfi.php';

/**
 * Tags each order with where it was made: the store (name, slug, markup) for orders placed on a
 * merchant store, or null for the main Velcro site. Only orders tagged when they were created count.
 */
function adminTagOrigins(array $rows): array
{
    $ids = array_values(array_unique(array_filter(array_map(
        static fn ($r) => isset($r['velcro_fee_percent']) && $r['velcro_fee_percent'] !== null ? (int) ($r['merchant_id'] ?? 0) : 0,
        $rows
    ))));
    $stores = [];
    if ($ids && function_exists('merchantBrand')) {
        $in = implode(',', array_map('intval', $ids));
        foreach (Database::safeSelect("SELECT * FROM `merchants` WHERE `id` IN ({$in})", [], []) as $m) {
            $stores[(int) $m['id']] = ['id' => (int) $m['id'], 'name' => merchantBrand($m)['name'] ?: (string) $m['business_name'], 'slug' => $m['slug']];
        }
    }
    foreach ($rows as &$r) {
        $mid = isset($r['velcro_fee_percent']) && $r['velcro_fee_percent'] !== null ? (int) ($r['merchant_id'] ?? 0) : 0;
        $r['store'] = $mid && isset($stores[$mid]) ? $stores[$mid] + ['markup_percent' => (float) $r['merchant_markup_percent']] : null;
    }
    unset($r);
    return $rows;
}

/** The store columns exist (they're added the first time a store is used). */
function adminStoreColumns(): string
{
    if (function_exists('ensureStoreOrderColumns')) {
        try {
            ensureStoreOrderColumns();
            return ', `merchant_id`, `store_customer_id`, `merchant_markup_percent`, `velcro_fee_percent`';
        } catch (Throwable $e) {
            error_log('[Admin] store columns unavailable: ' . $e->getMessage());
        }
    }
    return '';
}

// The Orders page loads this many of the newest orders; the dashboard totals cover every order.
const ADMIN_ORDER_LIST_LIMIT = 1000;

/** Which provider moved an order's money: PAJ, HostFi or Switch (same rules as the admin page). */
function adminOrderProvider(array $t): string
{
    $channel = strtoupper((string) ($t['channel'] ?? ''));
    $ref = (string) ($t['reference'] ?? '');
    if ($channel === 'PAJ' || str_starts_with($ref, 'paj_') || str_starts_with($ref, 'pj_')
        || str_contains(strtolower((string) ($t['deposit_bank_name'] ?? '')), 'paj')) {
        return 'PAJ';
    }
    return $channel === 'HOSTFI' ? 'HostFi' : 'Switch';
}

/**
 * Dashboard numbers over every order (not just the latest page the list loads): counts by status and
 * provider, open orders, and completed volume per side, all from calculateTxVolumes().
 */
function adminOrderStats(): array
{
    $rows = Database::safeSelect(
        'SELECT `type`, `status`, `channel`, `reference`, `currency`, `rate`, `amount`, `destination_amount`, `asset`,
                `destination_currency`, `deposit_bank_name`, `email`, `wallet_address`, `fee_developer` FROM `transactions`',
        [],
        []
    );
    $out = [
        'orders' => count($rows), 'completed' => 0, 'open' => 0, 'users' => 0,
        'volume' => ['buy' => ['usd' => 0.0, 'ngn' => 0.0, 'count' => 0], 'sell' => ['usd' => 0.0, 'ngn' => 0.0, 'count' => 0]],
        'by_status' => [], 'by_channel' => ['Switch' => 0, 'PAJ' => 0, 'HostFi' => 0],
        'paj_fees' => 0.0, // PAJ credits our developer fee (USDC) per completed order
    ];
    $users = [];
    foreach ($rows as $t) {
        $status = strtoupper((string) ($t['status'] ?? ''));
        $out['by_status'][$status] = ($out['by_status'][$status] ?? 0) + 1;
        $out['by_channel'][adminOrderProvider($t)]++;
        $who = strtolower(trim((string) ($t['email'] ?: $t['wallet_address'])));
        if ($who !== '') {
            $users[$who] = true;
        }
        if (!in_array($status, FINAL_STATUSES, true)) {
            $out['open']++;
        }
        if ($status !== 'COMPLETED') {
            continue;
        }
        $out['completed']++;
        $side = strtoupper((string) $t['type']) === 'ONRAMP' ? 'buy' : 'sell';
        $v = calculateTxVolumes($t);
        $out['volume'][$side]['usd'] += $v['usd'];
        $out['volume'][$side]['ngn'] += $v['ngn'];
        $out['volume'][$side]['count']++;
        if (adminOrderProvider($t) === 'PAJ') {
            $out['paj_fees'] += (float) ($t['fee_developer'] ?? 0);
        }
    }
    $out['paj_fees'] = round($out['paj_fees'], 2);
    foreach (['buy', 'sell'] as $side) {
        $out['volume'][$side]['usd'] = round($out['volume'][$side]['usd'], 2);
        $out['volume'][$side]['ngn'] = round($out['volume'][$side]['ngn'], 2);
    }
    arsort($out['by_status']);
    $out['users'] = count($users);
    return $out;
}

/** Things waiting on an admin, per section. A missing table (feature never used) counts as 0. */
function adminAttentionCounts(): array
{
    $count = static function (string $sql): int {
        try {
            return (int) (Database::safeSelect($sql, [], [])[0]['n'] ?? 0);
        } catch (Throwable $e) {
            return 0;
        }
    };
    return [
        'merchants' => $count("SELECT COUNT(*) AS n FROM `merchants` WHERE `status` = 'PENDING'"),
        'domains' => $count("SELECT COUNT(*) AS n FROM `merchant_domain_requests` WHERE `status` = 'PENDING'"),
        'merchant_withdrawals' => $count("SELECT COUNT(*) AS n FROM `merchant_withdrawals` WHERE `status` = 'PENDING'"),
        'referral_withdrawals' => $count("SELECT COUNT(*) AS n FROM `referral_withdrawals` WHERE `status` = 'PENDING'"),
        // Same statuses the HostFi page flags.
        'hostfi_deposits' => $count("SELECT COUNT(*) AS n FROM `hostfi_deposits` WHERE `status` IN ('REVIEW', 'PAYOUT_FAILED', 'PAYOUT_UNCERTAIN', 'SWAP_PENDING', 'RECEIVED')"),
        'hostfi_buys' => $count("SELECT COUNT(*) AS n FROM `hostfi_buys` WHERE `status` IN ('REVIEW', 'SEND_FAILED', 'SEND_UNCERTAIN', 'SWAP_PENDING', 'RECEIVED')"),
        // The customer was emailed a "paid" receipt but the order isn't completed: check it and contact them.
        'receipt_mismatch' => $count("SELECT COUNT(*) AS n FROM `transactions` WHERE `receipt_sent_at` IS NOT NULL AND `status` <> 'COMPLETED'"),
        // Held for a compliance check, or the payout bounced: the admin has to step in.
        'held_orders' => $count("SELECT COUNT(*) AS n FROM `transactions` WHERE `status` IN ('" . implode("','", ATTENTION_STATUSES) . "')"),
        // Customers who sent money but weren't paid (Refunds page), until the admin marks each one.
        'refunds' => function_exists('refundOpenCount') ? refundOpenCount() : 0,
        'held_swaps' => $count("SELECT COUNT(*) AS n FROM `swaps` WHERE `status` IN ('" . implode("','", ATTENTION_STATUSES) . "')"), // 0 until the first swap creates the table
    ];
}

// Settings that are passwords or keys: the admin page only learns whether each is set.
const ADMIN_SECRET_SETTINGS = ['smtp_pass', 'mailhive_api_key'];

// Blocklists the admin keeps (Settings → Blocked customers). screenNewOrder() and isSuspiciousEmail() read them.
const ADMIN_BLOCKLISTS = ['blocked_emails' => 'email', 'blocked_email_domains' => 'domain', 'blocked_wallets' => 'wallet', 'blocked_accounts' => 'account'];

/** Big providers that real customers use (and our own domain): never bulk-deleted or blocked as a whole. */
function adminIsSharedEmailDomain(string $domain): bool
{
    return isSharedEmailDomain($domain); // one list, in helpers.php
}

/**
 * Cleans one blocklist: trims, drops blanks and duplicates, lowercases emails and domains (and 0x
 * wallets; Solana/TRON/BTC addresses are case-sensitive). Ends the request on a malformed entry.
 */
function adminCleanBlocklist(string $kind, array $items): array
{
    $out = [];
    foreach ($items as $raw) {
        $v = trim((string) $raw);
        if ($v === '') {
            continue;
        }
        if ($kind === 'email' || $kind === 'domain') {
            $v = strtolower(ltrim($v, '@'));
        }
        if ($kind === 'wallet' && str_starts_with(strtolower($v), '0x')) {
            $v = strtolower($v);
        }
        $ok = match ($kind) {
            'email' => isValidEmail($v),
            'domain' => (bool) preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $v),
            'wallet' => (bool) preg_match('/^[A-Za-z0-9]{20,100}$/', $v),
            'account' => (bool) preg_match('/^[0-9]{6,20}$/', $v),
        };
        if (!$ok) {
            jsonResponse(['success' => false, 'error' => "\"{$v}\" doesn't look like a valid {$kind}."], 400);
        }
        if ($kind === 'domain' && adminIsSharedEmailDomain($v) && $v !== 'usevelcro.com') {
            jsonResponse(['success' => false, 'error' => "{$v} is used by real customers, so it can't be blocked as a whole. Block the single email instead."], 400);
        }
        $out[$v] = true;
    }
    return array_map('strval', array_keys($out)); // PHP turns an all-digit key (an account number) into a number
}

/** Wallets as the blocklist stores them: 0x ones in lowercase, the rest as they are (case matters). */
function adminBlockWallet(mixed $wallet): string
{
    $w = trim((string) $wallet);
    return str_starts_with(strtolower($w), '0x') ? strtolower($w) : $w;
}

/** What "Block this customer" blocks on an order: the wallet a buy pays out to, or the bank account a sell pays into. */
function adminOrderPayout(array $t): array
{
    $json = static fn ($v): array => is_array($v) ? $v : (json_decode((string) ($v ?? ''), true) ?: []);
    $ben = $json($t['beneficiary'] ?? null);
    $meta = $json($t['meta'] ?? null);
    if (strtoupper((string) ($t['type'] ?? '')) === 'ONRAMP') {
        $metaBen = is_array($meta['beneficiary'] ?? null) ? $meta['beneficiary'] : [];
        foreach ([$t['wallet_address'] ?? null, $ben['wallet_address'] ?? null, $metaBen['wallet_address'] ?? null, $meta['recipient'] ?? null] as $w) {
            if (is_string($w) && trim($w) !== '') {
                return ['wallet' => adminBlockWallet($w), 'account' => ''];
            }
        }
        return ['wallet' => '', 'account' => ''];
    }
    $account = $ben['account_number'] ?? ($ben['accountNumber'] ?? '');
    return ['wallet' => '', 'account' => is_scalar($account) ? (string) preg_replace('/\D/', '', (string) $account) : ''];
}

/** Every wallet and bank account on these customers' orders and swaps: [wallet => email], [account => email]. */
function adminCustomerPayouts(array $emails): array
{
    $wallets = [];
    $accounts = [];
    foreach (array_chunk(array_values(array_unique(array_map('strtolower', $emails))), 100) as $chunk) {
        $params = [];
        foreach ($chunk as $i => $email) {
            $params["e{$i}"] = $email;
        }
        $in = ':' . implode(', :', array_keys($params));
        foreach (Database::select("SELECT LOWER(`email`) AS email, `type`, `wallet_address`, `beneficiary`, `meta` FROM `transactions` WHERE LOWER(`email`) IN ({$in})", $params) as $t) {
            $p = adminOrderPayout($t);
            if ($p['wallet'] !== '') {
                $wallets[$p['wallet']] = (string) $t['email'];
            }
            if ($p['account'] !== '') {
                $accounts[$p['account']] = (string) $t['email'];
            }
        }
        foreach (Database::safeSelect("SELECT LOWER(`email`) AS email, `wallet_address` FROM `swaps` WHERE LOWER(`email`) IN ({$in})", $params, []) as $s) {
            $w = adminBlockWallet($s['wallet_address'] ?? '');
            if ($w !== '') {
                $wallets[$w] = (string) $s['email'];
            }
        }
    }
    return [$wallets, $accounts];
}

/** The entry on the blocked-domains list that covers this email, if any. */
function adminBlockedDomainOf(string $email, array $settings): ?string
{
    $domain = strtolower((string) substr((string) strrchr($email, '@'), 1));
    foreach ((array) ($settings['blocked_email_domains'] ?? []) as $blocked) {
        $blocked = strtolower((string) $blocked);
        if ($blocked !== '' && ($domain === $blocked || str_ends_with($domain, '.' . $blocked))) {
            return $blocked;
        }
    }
    return null;
}

/**
 * Takes customers' wallets and bank accounts off the blocklists, so that unblocking someone really lets
 * them order again. $order adds one order's own wallet and account. One that a customer who is still
 * blocked also used stays blocked, and is listed in "kept" with that customer's email.
 *
 * @return array{0: array, 1: array{wallets: string[], accounts: string[], kept: array}} [settings, what changed]
 */
function adminUnblockPayouts(array $settings, array $emails, array $order = []): array
{
    $emails = array_map('strtolower', $emails);
    [$wallets, $accounts] = $emails ? adminCustomerPayouts($emails) : [[], []];
    if (($order['wallet'] ?? '') !== '') {
        $wallets[$order['wallet']] ??= '';
    }
    if (($order['account'] ?? '') !== '') {
        $accounts[$order['account']] ??= '';
    }
    $done = ['wallets' => [], 'accounts' => [], 'kept' => []];
    $others = null; // only looked up when there is something to unblock
    foreach (['wallets' => $wallets, 'accounts' => $accounts] as $what => $theirs) {
        $left = [];
        foreach (array_map('strval', (array) ($settings["blocked_{$what}"] ?? [])) as $value) {
            if (!isset($theirs[$what === 'wallets' ? adminBlockWallet($value) : $value])) {
                $left[] = $value;
                continue;
            }
            $others ??= adminCustomerPayouts(array_diff(array_map('strtolower', array_map('strval', (array) ($settings['blocked_emails'] ?? []))), $emails));
            $usedBy = $others[$what === 'wallets' ? 0 : 1][$what === 'wallets' ? adminBlockWallet($value) : $value] ?? null;
            if ($usedBy !== null) {
                $left[] = $value;
                $done['kept'][] = ['value' => $value, 'email' => $usedBy];
            } else {
                $done[$what][] = $value;
            }
        }
        $settings["blocked_{$what}"] = $left;
    }
    return [$settings, $done];
}

function adminSettingsView(array $s): array
{
    $mail = getEmailConfig();
    foreach (ADMIN_SECRET_SETTINGS as $k) {
        unset($s[$k]);
    }
    $s['smtp_pass_masked'] = $mail['smtp_pass'] !== '' ? '••••••••' : '';
    $s['mailhive_api_key_set'] = $mail['mailhive_api_key'] !== '';
    $s['mailhive_key_from_env'] = trim((string) MAILHIVE_API_KEY) !== '';
    return $s;
}

function registerAdminRoutes(Router $router): void
{
    // Trade the password for a session token once; the dashboard stores only the token.
    $router->post('/api/admin/login', function () {
        $ip = clientIp();
        if (!checkAdminIpAllowed($ip)) {
            auditLog('ADMIN_IP_BLOCKED', ['ip' => $ip, 'source' => 'login']);
            jsonResponse(['error' => 'Forbidden'], 403);
        }
        $rlKey = 'admin_fail_' . $ip;
        if (!rateLimitCheck($rlKey, 10, 900, true)) {
            auditLog('ADMIN_LOCKOUT', ['ip' => $ip, 'source' => 'login_ratelimit']);
            if (rateLimitCheck('alert_lockout_' . $ip, 1, 900)) {
                runAfterResponse(static function () use ($ip): void {
                    $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown device';
                    $subject = "[Security Alert] Admin login locked out for IP {$ip}";
                    $html = "<h2>Velcro Security Alert</h2><p>Multiple failed admin login attempts were detected from IP: <strong>{$ip}</strong></p><p>Device: <code>{$ua}</code></p><p>This IP address has been temporarily blocked for 15 minutes.</p>";
                    sendMail($subject, $html, strip_tags($html));
                }, 'Admin lockout alert email');
            }
            jsonResponse(['error' => 'Too many failed login attempts. Access is locked for 15 minutes.'], 429);
        }
        $password = (string) body(getJsonBody(), 'password', '');
        if (!verifyAdminPassword($password)) {
            auditLog('ADMIN_AUTH_FAIL', ['ip' => $ip, 'source' => 'login']);
            jsonResponse(['error' => 'Unauthorized'], 401);
        }
        rateLimitReset($rlKey, 900);
        auditLog('ADMIN_LOGIN', ['ip' => $ip]);
        jsonResponse(issueAdminToken());
    });

    $router->get('/api/admin/stats', function () {
        requireAdminAuth();
        try {
            $s = adminOrderStats();
            $pajFees = $s['paj_fees'];

            jsonResponse([
                'totalUsers' => $s['users'],
                'allTransactions' => $s['orders'],
                'completedTransactions' => $s['completed'],
                'openTransactions' => $s['open'],
                'totalVolumeUSD' => round($s['volume']['buy']['usd'] + $s['volume']['sell']['usd'], 2),
                'totalVolumeNGN' => round($s['volume']['buy']['ngn'] + $s['volume']['sell']['ngn'], 2),
                'volume' => $s['volume'],
                'byStatus' => $s['by_status'],
                'byChannel' => $s['by_channel'],
                'attention' => adminAttentionCounts(),
                // Stored times carry no zone; the page compares these two to read them correctly.
                'clock' => ['db' => (string) (Database::safeSelect('SELECT NOW() AS now', [], [])[0]['now'] ?? ''), 'utc' => gmdate('Y-m-d H:i:s')],
                'developerFees' => [
                    'amount' => round($pajFees, 2),
                    'currency' => 'USDC',
                    'paj' => round($pajFees, 2),
                ],
            ]);
        } catch (Throwable $e) {
            error_log('/api/admin/stats error: ' . $e->getMessage());
            jsonResponse([
                'totalUsers' => 0,
                'allTransactions' => 0,
                'completedTransactions' => 0,
                'totalVolumeUSD' => 0.0,
                'totalVolumeNGN' => 0.0,
                'developerFees' => ['amount' => 0, 'currency' => 'USDC', 'paj' => 0],
                'error' => $e->getMessage(),
            ]);
        }
    });

    $router->get('/api/admin/config', function () {
        requireAdminAuth();
        jsonResponse([
            'developer_recipient' => DEVELOPER_RECIPIENT,
            'developer_asset' => DEVELOPER_WITHDRAW_ASSET,
            'developer_fee' => DEVELOPER_FEE,
            'switch_base_url' => SWITCH_BASE_URL,
            'withdrawal_allowed_recipients' => WITHDRAWAL_ALLOWED_RECIPIENTS,
            'withdrawal_allowed' => isWithdrawalAllowed(DEVELOPER_RECIPIENT),
        ]);
    });

    $router->get('/api/admin/transactions', function () {
        requireAdminAuth();
        repairOrderCurrencies();
        try {
            $rows = Database::safeSelect('SELECT `id`, `reference`, `switch_reference`, `type`, `status`, `country`, `currency`, `source_currency`, `destination_currency`, `asset`, `channel`, `amount`, `rate`, `destination_amount`, `deposit_address`, `deposit_bank_name`, `deposit_account_number`, `deposit_account_name`, `wallet_address`, `hash`, `explorer_url`, `email`, `receipt_sent_at`, `created_at`, `updated_at`, `beneficiary`' . adminStoreColumns() . ' FROM `transactions` ORDER BY `created_at` DESC LIMIT ' . ADMIN_ORDER_LIST_LIMIT, [], []);
            
            // Build wallet -> email lookup map from known transactions & developer recipient
            $walletToEmail = [];
            if (defined('PAJ_EMAIL') && PAJ_EMAIL !== '') {
                if (defined('DEVELOPER_RECIPIENT_SVM') && DEVELOPER_RECIPIENT_SVM !== '') {
                    $walletToEmail[strtolower(trim(DEVELOPER_RECIPIENT_SVM))] = strtolower(trim(PAJ_EMAIL));
                }
                if (defined('DEVELOPER_RECIPIENT') && DEVELOPER_RECIPIENT !== '') {
                    $walletToEmail[strtolower(trim(DEVELOPER_RECIPIENT))] = strtolower(trim(PAJ_EMAIL));
                }
            }

            foreach ($rows as $r) {
                if (!empty($r['email']) && !empty($r['wallet_address'])) {
                    $walletToEmail[strtolower(trim($r['wallet_address']))] = strtolower(trim($r['email']));
                }
            }

            $needsBackfill = false;
            foreach ($rows as &$row) {
                $row = decodeJsonColumns($row, ['beneficiary']);
                if (empty($row['wallet_address']) && !empty($row['beneficiary'])) {
                    $ben = $row['beneficiary'];
                    $row['wallet_address'] = $ben['wallet_address'] ?? null;
                }
                // Auto-resolve missing email from mapped wallet address
                if (empty($row['email']) && !empty($row['wallet_address'])) {
                    $w = strtolower(trim($row['wallet_address']));
                    if (isset($walletToEmail[$w])) {
                        $row['email'] = $walletToEmail[$w];
                        $needsBackfill = true;
                    }
                }
            }
            unset($row);

            // Persist resolved emails to DB so future queries are instant and consistent
            if ($needsBackfill) {
                try {
                    foreach ($walletToEmail as $wallet => $em) {
                        Database::safeExecute("UPDATE `transactions` SET `email` = :em WHERE LOWER(`wallet_address`) = :w AND (`email` IS NULL OR `email` = '')", [
                            'em' => $em,
                            'w' => $wallet
                        ]);
                    }
                } catch (Throwable $e) {}
            }

            $rows = adminTagOrigins($rows);
            // Payments to permanent addresses and payment links, which are kept in their own tables.
            if (function_exists('permanentAddressOrders')) {
                $rows = mergeOrdersByDate($rows, permanentAddressOrders(null, ADMIN_ORDER_LIST_LIMIT, true), ADMIN_ORDER_LIST_LIMIT);
            }
            jsonResponse($rows);
        } catch (Throwable $e) {
            jsonResponse(['error' => $e->getMessage()], 500);
        }
    });

    $router->get('/api/admin/transactions/export', function () {
        requireAdminAuth();
        try {
            $limit = min(10000, max(1, (int) ($_GET['limit'] ?? 5000)));
            $status = trim((string) ($_GET['status'] ?? ''));
            $type = strtoupper(trim((string) ($_GET['type'] ?? '')));
            
            $where = [];
            $params = [];
            if ($status !== '' && $status !== 'all') {
                $where[] = '`status` = :status';
                $params['status'] = $status;
            }
            if ($type === 'ONRAMP' || $type === 'OFFRAMP') {
                $where[] = '`type` = :type';
                $params['type'] = $type;
            }
            $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
            
            $rows = Database::safeSelect(
                "SELECT `id`, `reference`, `switch_reference`, `type`, `status`, `country`, `currency`, `asset`, `channel`, `amount`, `rate`, `destination_amount`, `fee_developer`, `deposit_bank_name`, `deposit_account_number`, `deposit_address`, `wallet_address`, `hash`, `email`, `created_at`" . adminStoreColumns() . "
                 FROM `transactions` {$whereSql} ORDER BY `created_at` DESC LIMIT {$limit}",
                $params,
                []
            );
            $rows = adminTagOrigins($rows);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="velcro_transactions_' . gmdate('Y-m-d') . '.csv"');
            header('Pragma: no-cache');
            header('Expires: 0');

            $fp = fopen('php://output', 'w');
            fprintf($fp, chr(0xEF) . chr(0xBB) . chr(0xBF));

            fputcsv($fp, [
                'ID', 'Reference', 'Provider Ref', 'Type', 'Status', 'Country', 'Currency', 'Asset', 'Channel',
                'Fiat / Source Amount', 'Rate', 'Destination Amount', 'Developer Fee',
                'Deposit Bank', 'Deposit Account / Address', 'Customer Wallet', 'TX Hash', 'Customer Email', 'Created At',
                'Placed On', 'Store Markup %'
            ]);

            foreach ($rows as $r) {
                fputcsv($fp, [
                    $r['id'],
                    $r['reference'],
                    $r['switch_reference'] ?? '',
                    $r['type'],
                    $r['status'],
                    $r['country'],
                    $r['currency'],
                    $r['asset'],
                    $r['channel'],
                    $r['amount'],
                    $r['rate'] ?? '',
                    $r['destination_amount'] ?? '',
                    $r['fee_developer'] ?? '',
                    $r['deposit_bank_name'] ?? '',
                    $r['deposit_account_number'] ?? ($r['deposit_address'] ?? ''),
                    $r['wallet_address'] ?? '',
                    $r['hash'] ?? '',
                    $r['email'] ?? '',
                    $r['created_at'],
                    $r['store'] ? $r['store']['name'] . ' (/m/' . $r['store']['slug'] . ')' : 'Velcro (main site)',
                    $r['store'] ? $r['store']['markup_percent'] : '',
                ]);
            }
            fclose($fp);
            exit(0);
        } catch (Throwable $e) {
            jsonResponse(['error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/fix-paj-channels', function () {
        requireAdminAuth();
        try {
            $rows = Database::safeSelect('SELECT * FROM `transactions`', [], []);
            $fixed = [];
            foreach ($rows as $tx) {
                $isPaj = ($tx['channel'] === 'PAJ') ||
                         (isset($tx['reference']) && str_starts_with((string)$tx['reference'], 'paj_')) ||
                         (isset($tx['deposit_bank_name']) && str_contains(strtolower((string)$tx['deposit_bank_name']), 'paj'));
                if ($isPaj && $tx['channel'] !== 'PAJ') {
                    Database::safeExecute('UPDATE `transactions` SET `channel` = :channel WHERE `id` = :id', ['channel' => 'PAJ', 'id' => $tx['id']]);
                    $fixed[] = $tx['reference'];
                }
            }
            jsonResponse(['success' => true, 'fixed' => count($fixed), 'references' => $fixed]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/fix-paj-statuses', function () {
        requireAdminAuth();
        try {
            $rows = Database::safeSelect('SELECT * FROM `transactions`', [], []);
            $fixed = [];
            foreach ($rows as $tx) {
                $isPaj = ($tx['channel'] === 'PAJ') ||
                         (isset($tx['reference']) && str_starts_with((string)$tx['reference'], 'paj_')) ||
                         (isset($tx['deposit_bank_name']) && str_contains(strtolower((string)$tx['deposit_bank_name']), 'paj'));
                if ($isPaj) {
                    $mapped = mapPajStatus($tx['status']);
                    if ($mapped && $mapped !== $tx['status']) {
                        Database::safeExecute('UPDATE `transactions` SET `status` = :status WHERE `id` = :id', ['status' => $mapped, 'id' => $tx['id']]);
                        $fixed[] = ['reference' => $tx['reference'], 'before' => $tx['status'], 'after' => $mapped];
                    }
                }
            }
            jsonResponse(['success' => true, 'fixed' => count($fixed), 'changes' => $fixed]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/sync-all-statuses', function () {
        requireAdminAuth();
        try {
            $pendingStatuses = POLLABLE_STATUSES;
            $placeholders = implode(',', array_fill(0, count($pendingStatuses), '?'));
            $rows = Database::safeSelect("SELECT * FROM `transactions` WHERE `status` IN ({$placeholders}) ORDER BY `created_at` DESC LIMIT 100", $pendingStatuses, []);
            $synced = [];
            foreach ($rows as $tx) {
                $ref = $tx['reference'] ?: ($tx['switch_reference'] ?? null);
                if (!$ref) continue;
                try {
                    $beforeStatus = $tx['status'];
                    pollSingleTransaction($tx);
                    $updated = Database::selectOne('SELECT `id`, `reference`, `status`, `amount`, `destination_amount` FROM `transactions` WHERE `id` = :id', ['id' => $tx['id']]);
                    if ($updated && $updated['status'] !== $beforeStatus) {
                        $synced[] = [
                            'reference' => $ref,
                            'before' => $beforeStatus,
                            'after' => $updated['status'],
                            'amount' => $updated['amount'],
                            'destination_amount' => $updated['destination_amount']
                        ];
                    }
                } catch (Throwable $e) {
                    error_log("Failed to sync tx {$ref}: " . $e->getMessage());
                }
            }
            jsonResponse(['success' => true, 'synced_count' => count($synced), 'synced' => $synced]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $router->get('/api/admin/users', function () {
        requireAdminAuth();
        try {
            $rows = Database::safeSelect('SELECT `email`, `wallet_address`, `beneficiary`, `meta`, `status`, `type`, `channel`, `reference`, `asset`, `currency`, `amount`, `rate`, `destination_amount`, `destination_currency`, `created_at` FROM `transactions` ORDER BY `created_at` DESC LIMIT 5000', [], []);
            
            // Build wallet -> email correlation map
            $walletToEmail = [];
            foreach ($rows as $t) {
                $wallet = $t['wallet_address'] ?? '';
                if (empty($wallet)) {
                    $ben = !empty($t['beneficiary']) ? (is_array($t['beneficiary']) ? $t['beneficiary'] : json_decode((string)$t['beneficiary'], true)) : [];
                    $meta = !empty($t['meta']) ? (is_array($t['meta']) ? $t['meta'] : json_decode((string)$t['meta'], true)) : [];
                    $wallet = $ben['wallet_address'] ?? ($meta['beneficiary']['wallet_address'] ?? ($meta['recipient'] ?? ($meta['destination']['address'] ?? '')));
                }
                $email = !empty($t['email']) ? strtolower(trim($t['email'])) : '';
                if (!empty($wallet) && !empty($email)) {
                    $walletToEmail[strtolower(trim($wallet))] = $email;
                }
            }

            $userMap = [];
            foreach ($rows as $t) {
                $wallet = $t['wallet_address'] ?? '';
                if (empty($wallet)) {
                    $ben = !empty($t['beneficiary']) ? (is_array($t['beneficiary']) ? $t['beneficiary'] : json_decode((string)$t['beneficiary'], true)) : [];
                    $meta = !empty($t['meta']) ? (is_array($t['meta']) ? $t['meta'] : json_decode((string)$t['meta'], true)) : [];
                    $wallet = $ben['wallet_address'] ?? ($meta['beneficiary']['wallet_address'] ?? ($meta['recipient'] ?? ($meta['destination']['address'] ?? '')));
                }
                $email = !empty($t['email']) ? strtolower(trim($t['email'])) : '';
                if (empty($email) && !empty($wallet) && isset($walletToEmail[strtolower(trim($wallet))])) {
                    $email = $walletToEmail[strtolower(trim($wallet))];
                }

                $id = $email ?: ($wallet ?: 'unknown');
                if (!isset($userMap[$id])) {
                    $userMap[$id] = [
                        'id' => $id,
                        'email' => $email,
                        'wallet_address' => $wallet,
                        'wallets' => !empty($wallet) ? [$wallet] : [],
                        'total_volume' => 0.0,
                        'total_volume_usd' => 0.0,
                        'total_volume_ngn' => 0.0,
                        'tx_count' => 0,
                        'created_at' => $t['created_at'],
                    ];
                } else {
                    if (empty($userMap[$id]['email']) && !empty($email)) {
                        $userMap[$id]['email'] = $email;
                    }
                    if (!empty($wallet) && !in_array($wallet, $userMap[$id]['wallets'], true)) {
                        $userMap[$id]['wallets'][] = $wallet;
                    }
                    if (empty($userMap[$id]['wallet_address']) && !empty($wallet)) {
                        $userMap[$id]['wallet_address'] = $wallet;
                    }
                }
                if ($t['status'] === 'COMPLETED') {
                    $vols = calculateTxVolumes($t);
                    $userMap[$id]['total_volume_usd'] += $vols['usd'];
                    $userMap[$id]['total_volume_ngn'] += $vols['ngn'];
                    $userMap[$id]['total_volume'] = $userMap[$id]['total_volume_usd'];
                }
                $userMap[$id]['tx_count']++;
                if ($t['created_at'] < $userMap[$id]['created_at']) {
                    $userMap[$id]['created_at'] = $t['created_at'];
                }
            }
            foreach ($userMap as &$u) {
                $u['wallet_count'] = count($u['wallets']);
            }
            unset($u);
            $users = array_values($userMap);
            usort($users, static fn ($a, $b) => $b['total_volume_usd'] <=> $a['total_volume_usd']);
            jsonResponse($users);
        } catch (Throwable $e) {
            jsonResponse(['error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/withdraw/otp', function () {
        requireAdminAuth();
        $ip = clientIp();
        try {
            $otp = generateOTP();
            storeOTP('withdraw', $otp);
            $maskedRecipient = substr(DEVELOPER_RECIPIENT, 0, 6) . '...' . substr(DEVELOPER_RECIPIENT, -6);

            [$emailHtml, $emailText] = renderEmail([
                'preheader' => "Your admin withdrawal code is {$otp}",
                'eyebrow' => 'Admin',
                'title' => 'Fee withdrawal code',
                'intro' => 'Use this code to withdraw platform fees to:',
                'code' => $otp,
                'rows' => [['Recipient', DEVELOPER_RECIPIENT, true]],
                'outro' => 'Expires in 5 minutes. If you did not request this, change your admin password immediately.',
            ]);

            $mailResult = sendMail('Velcro Admin — Withdrawal OTP', $emailHtml, $emailText);
            auditLog('WITHDRAW_OTP_SENT', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'emailSent' => $mailResult['sent']]);

            jsonResponse([
                'success' => true,
                'message' => $mailResult['sent']
                    ? 'OTP sent to your admin email. Check your inbox.'
                    : 'OTP generated. (Email not configured — check server logs for the code.)',
                'emailConfigured' => $mailResult['sent'],
            ]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/withdraw', function () {
        requireAdminAuth();
        $ip = clientIp();
        $body = getJsonBody();
        $asset = body($body, 'asset');
        $otp = (string) body($body, 'otp', '');

        $otpCheck = verifyOTP('withdraw', $otp);
        if (!$otpCheck['valid']) {
            auditLog('WITHDRAW_BLOCKED_OTP', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'reason' => $otpCheck['reason']]);
            jsonResponse(['success' => false, 'error' => $otpCheck['reason']], 403);
        }

        $result = executeWithdrawal($asset ?? DEVELOPER_WITHDRAW_ASSET, $ip, 'manual');
        $statusCode = $result['statusCode'] ?? ($result['success'] ? 200 : 400);
        jsonResponse($result, $statusCode);
    });

    // Every coin each provider can buy or sell, with its switch, for the admin "Coins & providers" grid.
    $router->get('/api/admin/routes', function () {
        requireAdminAuth();
        $settings = loadSettings();
        $coins = ['switch' => ['buy' => [], 'sell' => []], 'paj' => ['buy' => [], 'sell' => []], 'hostfi' => HOSTFI_ROUTE_COINS];
        // Switch's coins come from its asset list, cached by /api/assets.
        $cache = json_decode((string) @file_get_contents(BASE_PATH . '/data/switch_assets_cache.json'), true) ?: [];
        $coins['switch']['buy'] = array_keys((array) ($cache['onramp'] ?? []));
        $coins['switch']['sell'] = array_keys((array) ($cache['offramp'] ?? []));
        if (class_exists('PajApiClient')) {
            $coins['paj']['buy'] = $coins['paj']['sell'] = array_column(PajApiClient::ASSETS, 'symbol');
        }
        $rows = [];
        foreach ($coins as $provider => $sides) {
            foreach ($sides as $side => $symbols) {
                foreach ($symbols as $sym) {
                    $sym = strtoupper((string) $sym);
                    $rows[] = ['side' => $side, 'provider' => $provider, 'symbol' => $sym, 'enabled' => routeEnabled($side, $provider, $sym, $settings)];
                }
            }
        }
        jsonResponse(['success' => true, 'routes' => $rows, 'switch_list_missing' => !$coins['switch']['buy'] && !$coins['switch']['sell'], 'hostfi_configured' => hostfiApi()->isConfigured()]);
    });

    $router->get('/api/admin/settings', function () {
        requireAdminAuth();
        jsonResponse(adminSettingsView(loadSettings()));
    });

    $router->get('/api/admin/debug/last-payload', function () {
        requireAdminAuth();
        try {
            $last = Database::selectOne('SELECT * FROM `transactions` ORDER BY `created_at` DESC LIMIT 1');
            if ($last === null) {
                jsonResponse(['error' => 'No transactions found'], 404);
            }
            $last = decodeJsonColumns($last, ['beneficiary', 'meta']);
            jsonResponse($last);
        } catch (Throwable $e) {
            jsonResponse(['error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/settings', function () {
        requireAdminAuth();
        $ip = clientIp();
        $body = getJsonBody();
        $settings = loadSettings();

        if (isset($body['buy_max_limit'])) {
            $limit = (int) $body['buy_max_limit'];
            if ($limit < 1000 || $limit > 10000000) {
                jsonResponse(['success' => false, 'error' => 'Buy max limit must be between 1,000 and 10,000,000'], 400);
            }
            $settings['buy_max_limit'] = $limit;
        }
        if (isset($body['sell_min_limit'])) {
            $min = (float) $body['sell_min_limit'];
            if ($min < 1 || $min > 100000) {
                jsonResponse(['success' => false, 'error' => 'Sell min limit must be between 1 and 100,000'], 400);
            }
            $settings['sell_min_limit'] = $min;
        }
        if (isset($body['sell_max_limit'])) {
            $max = (float) $body['sell_max_limit'];
            if ($max < 10 || $max > 1000000) {
                jsonResponse(['success' => false, 'error' => 'Sell max limit must be between 10 and 1,000,000'], 400);
            }
            $settings['sell_max_limit'] = $max;
        }
        if (isset($body['platform_fee'])) {
            $fee = (float) $body['platform_fee'];
            if ($fee < 0 || $fee > 10) {
                jsonResponse(['success' => false, 'error' => 'Platform Fee must be between 0 and 10%'], 400);
            }
            $settings['platform_fee'] = $fee;
        }
        if (isset($body['paj_fee'])) {
            $pFee = (float) $body['paj_fee'];
            if ($pFee < 0 || $pFee > 10) {
                jsonResponse(['success' => false, 'error' => 'PAJ Fee must be between 0 and 10%'], 400);
            }
            $settings['paj_fee'] = $pFee;
        }
        if (isset($body['paj_rate_margin'])) {
            $settings['paj_rate_margin'] = (float) $body['paj_rate_margin'];
        }
        if (isset($body['paj_email'])) {
            if (!filter_var($body['paj_email'], FILTER_VALIDATE_EMAIL)) {
                jsonResponse(['success' => false, 'error' => 'Invalid email format'], 400);
            }
            $settings['paj_email'] = $body['paj_email'];
        }
        if (isset($body['paj_usdt_enabled'])) {
            $settings['paj_usdt_enabled'] = (bool) $body['paj_usdt_enabled'];
            $settings['routes']['buy:paj:USDT'] = $settings['routes']['sell:paj:USDT'] = (bool) $body['paj_usdt_enabled'];
        }
        if (isset($body['referral_fee'])) {
            $rFee = (float) $body['referral_fee'];
            if ($rFee < 0 || $rFee > 10) {
                jsonResponse(['success' => false, 'error' => 'Referral fee must be between 0 and 10%'], 400);
            }
            $settings['referral_fee'] = $rFee;
        }
        if (isset($body['telegram_bot_token'])) {
            $settings['telegram_bot_token'] = trim((string) $body['telegram_bot_token']);
        }
        if (isset($body['telegram_chat_id'])) {
            $settings['telegram_chat_id'] = trim((string) $body['telegram_chat_id']);
        }
        if (isset($body['telegram_alerts_enabled'])) {
            $settings['telegram_alerts_enabled'] = (bool) $body['telegram_alerts_enabled'];
        }
        if (isset($body['paj_usdc_enabled'])) {
            $settings['paj_usdc_enabled'] = (bool) $body['paj_usdc_enabled'];
            $settings['routes']['buy:paj:USDC'] = $settings['routes']['sell:paj:USDC'] = (bool) $body['paj_usdc_enabled'];
        }
        if (isset($body['hostfi_assets']) && is_array($body['hostfi_assets'])) {
            $assets = (array) ($settings['hostfi_assets'] ?? []);
            foreach (HOSTFI_SYMBOLS as $sym) {
                if (array_key_exists($sym, $body['hostfi_assets'])) {
                    $assets[$sym] = (bool) $body['hostfi_assets'][$sym];
                    $settings['routes'][routeKey('sell', 'hostfi', $sym)] = $assets[$sym];
                }
            }
            $settings['hostfi_assets'] = $assets;
        }
        // One switch per side × provider × coin, e.g. {"buy:hostfi:SOL": true}.
        if (isset($body['routes']) && is_array($body['routes'])) {
            $routes = (array) ($settings['routes'] ?? []);
            foreach ($body['routes'] as $key => $on) {
                $key = (string) $key;
                if (!preg_match('/^(buy|sell):(switch|paj|hostfi):[A-Z0-9]{2,12}$/', $key)) {
                    jsonResponse(['success' => false, 'error' => "Unknown route {$key}"], 400);
                }
                $routes[$key] = (bool) $on;
            }
            $settings['routes'] = $routes;
        }
        if (isset($body['hostfi_fee'])) {
            $hFee = (float) $body['hostfi_fee'];
            if ($hFee < 0 || $hFee > 10) {
                jsonResponse(['success' => false, 'error' => 'HostFi fee must be between 0 and 10%'], 400);
            }
            $settings['hostfi_fee'] = $hFee;
        }
        if (isset($body['enabled_countries']) && is_array($body['enabled_countries'])) {
            $existing = (array) ($settings['enabled_countries'] ?? defaultSettings()['enabled_countries']);
            foreach ($body['enabled_countries'] as $cc => $on) {
                $cc = strtoupper(trim((string) $cc));
                if (preg_match('/^[A-Z]{2}$/', $cc)) {
                    $existing[$cc] = (bool) $on;
                }
            }
            $existing['NG'] = true; // Nigeria is always locked on
            $settings['enabled_countries'] = $existing;
        }
        if (isset($body['sell_timer_minutes']) && is_array($body['sell_timer_minutes'])) {
            $timers = (array) ($settings['sell_timer_minutes'] ?? []);
            foreach ($body['sell_timer_minutes'] as $key => $mins) {
                $key = $key === 'default' ? 'default' : strtoupper((string) $key);
                $mins = (int) $mins;
                if (!preg_match('/^(default|[A-Z]{2,6})$/', $key) || $mins < 15 || $mins > 360) {
                    jsonResponse(['success' => false, 'error' => 'Sell timers must be between 15 and 360 minutes'], 400);
                }
                $timers[$key] = $mins;
            }
            $settings['sell_timer_minutes'] = $timers;
        }
        if (isset($body['smtp_host'])) {
            $settings['smtp_host'] = trim((string) $body['smtp_host']);
        }
        if (isset($body['smtp_port'])) {
            $settings['smtp_port'] = max(1, min(65535, (int) $body['smtp_port']));
        }
        if (isset($body['smtp_user'])) {
            $settings['smtp_user'] = trim((string) $body['smtp_user']);
        }
        if (isset($body['smtp_pass']) && (string) $body['smtp_pass'] !== '••••••••' && (string) $body['smtp_pass'] !== '') {
            $settings['smtp_pass'] = (string) $body['smtp_pass'];
        }
        if (isset($body['smtp_from'])) {
            $settings['smtp_from'] = trim((string) $body['smtp_from']);
        }
        // The admin page only ever shows dots for the key, so dots or blank mean "keep the saved one".
        if (isset($body['mailhive_api_key']) && !in_array(trim((string) $body['mailhive_api_key']), ['', '••••••••'], true)) {
            $settings['mailhive_api_key'] = trim((string) $body['mailhive_api_key']);
        }
        if (isset($body['mail_from'])) {
            $settings['mail_from'] = trim((string) $body['mail_from']);
        }
        $listsBefore = [];
        foreach (ADMIN_BLOCKLISTS as $key => $kind) {
            $listsBefore[$key] = array_map('strval', (array) ($settings[$key] ?? []));
            if (isset($body[$key]) && is_array($body[$key])) {
                $settings[$key] = adminCleanBlocklist($kind, $body[$key]);
            }
        }
        // An email taken off the list: unblock that customer's wallets and bank accounts too, or they still
        // couldn't order. Not when their whole domain is blocked, and not ones being added in this same save.
        $unblocked = null;
        $freed = array_values(array_filter(
            array_diff($listsBefore['blocked_emails'], (array) ($settings['blocked_emails'] ?? [])),
            static fn (string $email): bool => adminBlockedDomainOf($email, $settings) === null
        ));
        if ($freed) {
            $added = [];
            foreach (['blocked_wallets', 'blocked_accounts'] as $key) {
                $added[$key] = array_diff((array) ($settings[$key] ?? []), $listsBefore[$key]);
            }
            [$settings, $unblocked] = adminUnblockPayouts($settings, $freed);
            foreach (['blocked_wallets' => 'wallets', 'blocked_accounts' => 'accounts'] as $key => $what) {
                $settings[$key] = array_values(array_unique([...$settings[$key], ...$added[$key]]));
                $unblocked[$what] = array_values(array_diff($unblocked[$what], $added[$key]));
            }
        }

        if (saveSettings($settings)) {
            auditLog('SETTINGS_UPDATED', ['ip' => $ip, 'changes' => array_diff_key($body, array_flip(ADMIN_SECRET_SETTINGS))]);
            if ($freed) {
                auditLog('CUSTOMER_UNBLOCKED', ['emails' => $freed] + $unblocked);
            }
            jsonResponse(['success' => true, ...adminSettingsView($settings)] + ($unblocked ? ['unblocked' => $unblocked] : []));
        } else {
            jsonResponse(['success' => false, 'error' => 'Failed to save settings'], 500);
        }
    });

    // "Unblock this customer" on an order: their email, and every wallet and bank account on their orders.
    $router->post('/api/admin/customers/unblock', function () {
        requireAdminAuth();
        $reference = trim((string) body(getJsonBody(), 'reference', ''));
        $t = $reference !== '' ? Database::selectOne('SELECT * FROM `transactions` WHERE `reference` = :r', ['r' => $reference]) : null;
        if (!$t) {
            jsonResponse(['success' => false, 'error' => 'Order not found'], 404);
        }
        $email = strtolower(trim((string) ($t['email'] ?? '')));
        $settings = loadSettings();
        $emails = array_map('strval', (array) ($settings['blocked_emails'] ?? []));
        $settings['blocked_emails'] = array_values(array_filter($emails, static fn (string $e): bool => $email === '' || strtolower($e) !== $email));
        $emailFreed = count($settings['blocked_emails']) < count($emails);
        [$settings, $unblocked] = adminUnblockPayouts($settings, $email !== '' ? [$email] : [], adminOrderPayout($t));
        $unblocked += ['email' => $emailFreed ? $email : null, 'blocked_domain' => $email !== '' ? adminBlockedDomainOf($email, $settings) : null];
        if (!saveSettings($settings)) {
            jsonResponse(['success' => false, 'error' => 'Could not save the blocked list'], 500);
        }
        auditLog('CUSTOMER_UNBLOCKED', ['reference' => $reference, 'emails' => $emailFreed ? [$email] : [], 'wallets' => $unblocked['wallets'],
            'accounts' => $unblocked['accounts'], 'kept' => $unblocked['kept']]);
        jsonResponse(['success' => true, ...adminSettingsView($settings), 'unblocked' => $unblocked]);
    });

    $router->post('/api/admin/telegram/test', function () {
        requireAdminAuth();
        try {
            $body = getJsonBody();
            $token = trim((string) ($body['telegram_bot_token'] ?? ''));
            $chatId = trim((string) ($body['telegram_chat_id'] ?? ''));
            if ($token === '' || $chatId === '') {
                $settings = loadSettings();
                $token = $token ?: (string) ($settings['telegram_bot_token'] ?? '');
                $chatId = $chatId ?: (string) ($settings['telegram_chat_id'] ?? '');
            }
            if ($token === '' || $chatId === '') {
                jsonResponse(['success' => false, 'error' => 'Please provide Bot Token and Chat ID'], 400);
            }
            $testMsg = "🚀 <b>Velcro Ramp Telegram Alerts</b>\n\n✅ Your Telegram notification integration is working perfectly!\nYou will receive real-time alerts whenever a customer completes an onramp or offramp order.";
            $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'chat_id' => $chatId,
                    'text' => $testMsg,
                    'parse_mode' => 'HTML',
                ]),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
            ]);
            $res = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200) {
                jsonResponse(['success' => true, 'message' => 'Test alert sent successfully to Telegram!']);
            } else {
                $err = json_decode((string) $res, true);
                jsonResponse(['success' => false, 'error' => $err['description'] ?? 'Telegram API error: ' . $code], 400);
            }
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/email/test', function () {
        requireAdminAuth();
        try {
            $body = getJsonBody();
            $target = trim((string) ($body['email'] ?? ADMIN_EMAIL));
            if ($target === '') {
                $target = 'shehukamal6@gmail.com';
            }
            $overrides = [];
            if (!empty($body['smtp_host'])) $overrides['smtp_host'] = trim((string) $body['smtp_host']);
            if (!empty($body['smtp_port'])) $overrides['smtp_port'] = (int) $body['smtp_port'];
            if (!empty($body['smtp_user'])) $overrides['smtp_user'] = trim((string) $body['smtp_user']);
            if (!empty($body['smtp_pass']) && (string) $body['smtp_pass'] !== '••••••••') $overrides['smtp_pass'] = (string) $body['smtp_pass'];
            if (!empty($body['smtp_from'])) $overrides['smtp_from'] = trim((string) $body['smtp_from']);
            if (!empty($body['mailhive_api_key']) && trim((string) $body['mailhive_api_key']) !== '••••••••') $overrides['mailhive_api_key'] = trim((string) $body['mailhive_api_key']);
            if (!empty($body['mail_from'])) $overrides['mail_from'] = trim((string) $body['mail_from']);

            $res = testEmailDelivery($target, $overrides);
            jsonResponse($res, $res['success'] ? 200 : 400);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/refresh-status/([a-zA-Z0-9_-]+)', function (string $reference) {
        requireAdminAuth();
        try {
            $tx = Database::selectOne(
                'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
                ['ref1' => $reference, 'ref2' => $reference]
            );
            if ($tx === null) {
                jsonResponse(['success' => false, 'error' => 'Transaction not found'], 404);
            }
            // A reversed order can still be re-checked by hand: the provider may pay it out again.
            if (in_array($tx['status'], FINAL_STATUSES, true) && !in_array($tx['status'], ATTENTION_STATUSES, true)) {
                jsonResponse(['success' => true, 'message' => 'Transaction already in final state', 'status' => $tx['status'], 'transaction' => $tx]);
            }
            pollSingleTransaction($tx);
            $updated = Database::selectOne('SELECT * FROM `transactions` WHERE `id` = :id', ['id' => $tx['id']]);
            jsonResponse(['success' => true, 'status' => $updated['status'], 'previousStatus' => $tx['status'], 'transaction' => $updated]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    // Endpoint called by admin UI but missing in original Node backend
    $router->get('/api/admin/audit', function () {
        requireAdminAuth();
        try {
            $rows = Database::safeSelect('SELECT * FROM `audit_logs` ORDER BY `created_at` DESC LIMIT 500', [], []);
            foreach ($rows as &$row) {
                $row = decodeJsonColumns($row, ['details']);
            }
            jsonResponse($rows);
        } catch (Throwable $e) {
            jsonResponse(['error' => $e->getMessage()], 500);
        }
    });

    // ─── Direct API Tools Endpoints ───

    $router->post('/api/admin/tools/aml-lookup', function () {
        requireAdminAuth();
        $ip = clientIp();
        $body = getJsonBody();
        $type = strtoupper((string) body($body, 'type', 'CRYPTO_WALLET'));

        $payload = ['type' => $type];
        if ($type === 'CRYPTO_WALLET') {
            $wallet = trim((string) body($body, 'wallet_address', ''));
            if ($wallet === '') {
                jsonResponse(['success' => false, 'error' => 'wallet_address is required for CRYPTO_WALLET screening'], 400);
            }
            $payload['wallet_address'] = $wallet;
        } elseif ($type === 'INDIVIDUAL') {
            $name = trim((string) body($body, 'name', ''));
            $country = strtoupper(trim((string) body($body, 'country', 'NG')));
            if ($name === '') {
                jsonResponse(['success' => false, 'error' => 'name is required for INDIVIDUAL screening'], 400);
            }
            $payload['name'] = $name;
            $payload['country'] = $country;
            if (!empty($body['date_of_birth'])) {
                $payload['date_of_birth'] = trim((string) $body['date_of_birth']);
            }
        } elseif ($type === 'BUSINESS') {
            $name = trim((string) body($body, 'name', ''));
            $country = strtoupper(trim((string) body($body, 'country', 'NG')));
            if ($name === '') {
                jsonResponse(['success' => false, 'error' => 'name is required for BUSINESS screening'], 400);
            }
            $payload['name'] = $name;
            $payload['country'] = $country;
            if (!empty($body['registration_number'])) {
                $payload['registration_number'] = trim((string) $body['registration_number']);
            }
        } else {
            jsonResponse(['success' => false, 'error' => 'Invalid screening type. Allowed: CRYPTO_WALLET, INDIVIDUAL, BUSINESS'], 400);
        }

        try {
            $result = switchApi()->amlLookup($payload);
            auditLog('AML_LOOKUP', ['ip' => $ip, 'type' => $type, 'subject' => $payload]);
            jsonResponse($result);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
        }
    });

    $router->post('/api/admin/tools/resolve-bank', function () {
        requireAdminAuth();
        $body = getJsonBody();
        $provider = strtolower((string) body($body, 'provider', 'switch'));
        $country = strtoupper((string) body($body, 'country', 'NG'));
        $bankCode = trim((string) body($body, 'bank_code', ''));
        $accountNumber = trim((string) body($body, 'account_number', ''));

        if ($accountNumber === '' || $bankCode === '') {
            jsonResponse(['success' => false, 'error' => 'bank_code and account_number are required'], 400);
        }

        try {
            if ($provider === 'paj') {
                $res = pajApi()->resolveBankAccount($bankCode, $accountNumber);
                jsonResponse(['success' => true, 'data' => $res, 'provider' => 'paj']);
            } else {
                $res = switchApi()->lookupBeneficiary($country, [
                    'bank_code' => $bankCode,
                    'account_number' => $accountNumber,
                ]);
                jsonResponse($res);
            }
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
        }
    });

    $router->post('/api/admin/tools/check-status', function () {
        requireAdminAuth();
        $body = getJsonBody();
        $reference = trim((string) body($body, 'reference', ''));
        $provider = strtolower((string) body($body, 'provider', 'auto'));

        if ($reference === '') {
            jsonResponse(['success' => false, 'error' => 'reference is required'], 400);
        }

        $isPaj = ($provider === 'paj') || str_starts_with($reference, 'paj_');

        try {
            if ($isPaj) {
                $data = pajApi()->getTransactionStatus($reference);
                jsonResponse(['success' => true, 'provider' => 'paj', 'data' => $data]);
            } else {
                $data = switchApi()->getPaymentStatus($reference);
                jsonResponse($data);
            }
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
        }
    });

    $router->post('/api/admin/tools/quote', function () {
        requireAdminAuth();
        $body = getJsonBody();
        $provider = strtolower((string) body($body, 'provider', 'switch'));
        $direction = strtoupper((string) body($body, 'direction', 'OFFRAMP'));
        $amount = (float) body($body, 'amount', 100);
        $asset = (string) body($body, 'asset', 'base:usdc');
        $country = (string) body($body, 'country', 'NG');
        $currency = (string) body($body, 'currency', 'NGN');

        try {
            if ($provider === 'paj') {
                $rate = pajApi()->getRate($amount);
                jsonResponse(['success' => true, 'provider' => 'paj', 'data' => $rate]);
            } else {
                $res = switchApi()->getRate([
                    'direction' => $direction,
                    'asset' => $asset,
                    'country' => $country,
                    'currency' => $currency,
                    'channel' => ($country === 'GH' || $country === 'KE') ? 'MOBILEMONEY' : 'BANK',
                ]);
                jsonResponse($res);
            }
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
        }
    });

    $router->post('/api/admin/tools/fix-wallet-addresses', function () {
        requireAdminAuth();
        try {
            $rows = Database::safeSelect("SELECT `id`, `reference`, `wallet_address`, `beneficiary`, `meta` FROM `transactions` WHERE `wallet_address` IS NULL OR `wallet_address` = ''", [], []);
            $fixed = 0;
            foreach ($rows as $row) {
                $ben = !empty($row['beneficiary']) ? json_decode((string)$row['beneficiary'], true) : [];
                $meta = !empty($row['meta']) ? json_decode((string)$row['meta'], true) : [];
                $wallet = $ben['wallet_address'] ?? ($meta['beneficiary']['wallet_address'] ?? ($meta['recipient'] ?? ($meta['destination']['address'] ?? null)));
                if (!empty($wallet)) {
                    Database::safeExecute("UPDATE `transactions` SET `wallet_address` = :wallet WHERE `id` = :id", [
                        'wallet' => $wallet,
                        'id' => $row['id']
                    ]);
                    $fixed++;
                }
            }
            jsonResponse(['success' => true, 'fixed' => $fixed]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $updateHashHandler = function () {
        requireAdminAuth();
        $ip = clientIp();
        $body = getJsonBody();
        $reference = trim((string) body($body, 'reference', ''));
        $hash = trim((string) body($body, 'hash', ''));
        $newStatus = strtoupper(trim((string) body($body, 'status', '')));

        if ($reference === '') {
            jsonResponse(['success' => false, 'error' => 'reference is required'], 400);
        }

        try {
            $tx = Database::selectOne(
                'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
                ['ref1' => $reference, 'ref2' => $reference]
            );

            if (!$tx) {
                jsonResponse(['success' => false, 'error' => 'Transaction not found'], 404);
            }

            $explorerUrl = $tx['explorer_url'] ?? null;
            if ($hash !== '') {
                $explorerUrl = buildExplorerUrl($hash, $tx['asset'] ?? null);
            }

            $allowedStatuses = ['PENDING', 'AWAITING_DEPOSIT', 'DETECTED', 'PROCESSING', 'INITIATED', 'CONFIRMED', 'SCHEDULED', 'BLOCKED', 'COMPLETED', 'FAILED', 'REVERSED', 'CANCELLED', 'EXPIRED'];
            $statusToSet = null;
            if ($newStatus !== '' && in_array($newStatus, $allowedStatuses, true)) {
                $statusToSet = $newStatus;
            }

            $sql = 'UPDATE `transactions` SET `hash` = COALESCE(NULLIF(:hash, ""), `hash`), `explorer_url` = COALESCE(NULLIF(:explorer_url, ""), `explorer_url`)';
            $params = [
                'hash' => $hash !== '' ? $hash : null,
                'explorer_url' => $explorerUrl ?: null,
                'id' => $tx['id'],
            ];

            if ($statusToSet !== null) {
                $sql .= ', `status` = :status';
                $params['status'] = $statusToSet;
            }
            $sql .= ', `updated_at` = NOW() WHERE `id` = :id';

            Database::safeExecute($sql, $params);

            auditLog('ADMIN_TX_HASH_UPDATED', [
                'ip' => $ip,
                'reference' => $reference,
                'hash' => $hash !== '' ? $hash : ($tx['hash'] ?? null),
                'status' => $statusToSet ?? $tx['status'],
                'previous_status' => $tx['status'],
            ]);

            $updated = Database::selectOne('SELECT * FROM `transactions` WHERE `id` = :id', ['id' => $tx['id']]);

            if ($statusToSet === 'COMPLETED' && $updated) {
                try {
                    sendTransactionReceiptNow($updated);
                } catch (Throwable $e) {
                    error_log('Failed to send receipt upon admin status update: ' . $e->getMessage());
                }
            }

            jsonResponse([
                'success' => true,
                'message' => 'Transaction updated successfully',
                'transaction' => $updated,
            ]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    };

    $router->post('/api/admin/transactions/update-hash', $updateHashHandler);
    $router->post('/api/admin/transactions/resolve', $updateHashHandler);

    $router->post('/api/admin/transactions/send-receipt', function () {
        requireAdminAuth();
        $body = json_decode((string) file_get_contents('php://input'), true) ?? [];
        $reference = trim((string) ($body['reference'] ?? ''));
        $targetEmail = trim((string) ($body['email'] ?? ''));

        if ($reference === '') {
            jsonResponse(['success' => false, 'error' => 'Transaction reference is required'], 400);
        }

        try {
            $tx = Database::selectOne(
                'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
                ['ref1' => $reference, 'ref2' => $reference]
            );

            if (!$tx) {
                jsonResponse(['success' => false, 'error' => 'Transaction not found'], 404);
            }
            // A receipt tells the customer their money or crypto was sent, so only completed orders get one.
            if (strtoupper((string) $tx['status']) !== 'COMPLETED') {
                jsonResponse(['success' => false, 'error' => 'Only completed orders get a receipt. This one is ' . strtolower(str_replace('_', ' ', (string) $tx['status'])) . '.'], 400);
            }

            if ($targetEmail !== '' && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                $tx['email'] = $targetEmail;
                Database::safeExecute('UPDATE `transactions` SET `email` = :em WHERE `id` = :id', [
                    'em' => $targetEmail,
                    'id' => $tx['id'],
                ]);
            }

            if (empty($tx['email'])) {
                jsonResponse(['success' => false, 'error' => 'No email address on file for this transaction. Please provide an email.'], 400);
            }

            $sent = sendTransactionReceiptNow($tx, true);
            if ($sent) {
                jsonResponse(['success' => true, 'message' => "Receipt successfully dispatched to {$tx['email']}"]);
            } else {
                jsonResponse(['success' => false, 'error' => 'Email sending failed. Please check mail configuration.'], 500);
            }
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    $router->post('/api/admin/clean-spam', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $domain = strtolower(trim(ltrim(trim((string) body($b, 'domain', '')), '@')));
        if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $domain)) {
            jsonResponse(errorResponse('Enter a domain like spamsite.com'), 400);
        }
        // A typo here deletes real accounts, so the big shared providers (and our own domain) are refused.
        if (adminIsSharedEmailDomain($domain)) {
            jsonResponse(errorResponse("{$domain} is a shared email provider; real customers use it. Nothing was deleted."), 400);
        }
        $match = '%@' . $domain;
        $purged = [
            'store_customers' => 0,
            'merchant_accounts' => 0,
            'merchants' => 0,
            'referrers' => 0,
            'transactions' => 0,
        ];

        try {
            $purged['store_customers'] = Database::safeExecute('DELETE FROM `store_customers` WHERE `email` LIKE :m', ['m' => $match])->rowCount();
        } catch (Throwable $e) {}

        try {
            $purged['merchant_accounts'] = Database::safeExecute('DELETE FROM `merchant_accounts` WHERE `email` LIKE :m', ['m' => $match])->rowCount();
        } catch (Throwable $e) {}

        try {
            $purged['merchants'] = Database::safeExecute('DELETE FROM `merchants` WHERE `email` LIKE :m', ['m' => $match])->rowCount();
        } catch (Throwable $e) {}

        try {
            $purged['referrers'] = Database::safeExecute('DELETE FROM `referrers` WHERE `email` LIKE :m', ['m' => $match])->rowCount();
        } catch (Throwable $e) {}

        try {
            $purged['transactions'] = Database::safeExecute(
                "DELETE FROM `transactions` WHERE `email` LIKE :m AND `status` IN ('AWAITING_DEPOSIT', 'EXPIRED', 'CANCELLED')",
                ['m' => $match]
            )->rowCount();
        } catch (Throwable $e) {}

        auditLog('SPAM_CLEANUP', ['domain' => $domain, 'purged' => $purged, 'ip' => clientIp()]);
        jsonResponse(successResponse(['domain' => $domain, 'purged' => $purged], 'Spam cleanup completed successfully'));
    });
}

function executeWithdrawal(string $asset, string $ip, string $source): array
{
    $now = (int) (microtime(true) * 1000);
    $last = getLastWithdrawalTime();
    if ($now - $last < WITHDRAWAL_COOLDOWN_SECONDS * 1000) {
        $waitSec = (int) ceil((WITHDRAWAL_COOLDOWN_SECONDS * 1000 - ($now - $last)) / 1000);
        auditLog('WITHDRAW_BLOCKED_COOLDOWN', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'source' => $source]);
        return ['success' => false, 'error' => "Please wait {$waitSec}s before another withdrawal.", 'statusCode' => 429];
    }

    if (!isWithdrawalAllowed(DEVELOPER_RECIPIENT)) {
        auditLog('WITHDRAW_BLOCKED_WHITELIST', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'source' => $source]);
        return [
            'success' => false,
            'error' => 'Withdrawal blocked — recipient address is not in the allowed whitelist.',
            'recipient' => DEVELOPER_RECIPIENT,
            'allowed' => WITHDRAWAL_ALLOWED_RECIPIENTS,
            'statusCode' => 403,
        ];
    }

    auditLog('WITHDRAW_INITIATED', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'asset' => $asset, 'source' => $source]);

    $time = gmdate('j M Y, g:i A') . ' UTC';
    sendMail("Velcro — Withdrawal Initiated ({$source})", ...renderEmail([
        'eyebrow' => 'Admin',
        'title' => 'Fee withdrawal started',
        'intro' => "A platform fee withdrawal was started ({$source}).",
        'rows' => [['Recipient', DEVELOPER_RECIPIENT, true], ['Time', $time]],
        'outro' => 'If this was not you, change your admin password immediately.',
    ]));

    try {
        $data = switchApi()->withdraw($asset, DEVELOPER_RECIPIENT);
    } catch (Throwable $e) {
        auditLog('WITHDRAW_FAILED', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'error' => $e->getMessage(), 'source' => $source]);
        return ['success' => false, 'error' => $e->getMessage(), 'statusCode' => 400];
    }

    if (!empty($data['success'])) {
        setLastWithdrawalTime((int) (microtime(true) * 1000));
        $hash = $data['data']['hash'] ?? 'N/A';
        auditLog('WITHDRAW_SUCCESS', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'hash' => $hash, 'source' => $source]);
        sendMail("Velcro — Withdrawal Successful ({$source})", ...renderEmail([
            'eyebrow' => 'Admin',
            'title' => 'Fee withdrawal successful',
            'intro' => 'Your platform fees have been withdrawn.',
            'rows' => [['Transaction', (string) $hash, true], ['Recipient', DEVELOPER_RECIPIENT, true], ['Time', $time]],
        ]));
        return ['success' => true, 'data' => $data['data'] ?? $data];
    }

    auditLog('WITHDRAW_FAILED', ['ip' => $ip, 'recipient' => DEVELOPER_RECIPIENT, 'error' => $data['message'] ?? 'Unknown error', 'source' => $source]);
    sendMail("Velcro — Withdrawal Failed ({$source})", ...renderEmail([
        'eyebrow' => 'Admin',
        'title' => 'Fee withdrawal failed',
        'intro' => 'Error: ' . (string) ($data['message'] ?? 'Unknown error'),
        'rows' => [['Recipient', DEVELOPER_RECIPIENT, true], ['Time', $time]],
    ]));
    return ['success' => false, 'error' => $data['message'] ?? 'Unknown error', 'raw' => $data, 'statusCode' => 400];
}
