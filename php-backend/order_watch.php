<?php

declare(strict_types=1);

/**
 * Deposit watcher for ordinary sells (Switch's one-time deposit addresses).
 *
 * Switch normally credits a deposit within seconds and sweeps it off the address. A customer who pays after the
 * order's window, or whose deposit Switch otherwise misses, would be left waiting until they reached out. So the
 * cron looks at the deposit address of every unfinished Switch sell from the last day: coins still sitting there
 * five minutes after we first see them mean Switch missed them, and we ask Switch to credit the order
 * (POST /payment/confirm with the deposit's hash) — up to three times, half an hour apart. If that never works,
 * the admin is alerted and the order shows on the Refunds page (its deposit hash is saved on the order).
 *
 * Reuses the chain readers in deposit_watch.php (Solana, TRON, the EVM networks). It reads balances rather than
 * scanning blocks, so it never moves deposit_watch.php's per-chain cursors.
 */

require_once __DIR__ . '/poll_helpers.php'; // pollSingleTransaction()
require_once __DIR__ . '/deposit_watch.php';

const ORDER_WATCH_WINDOW = 86400;       // watch an order's address for a day after it was created
const ORDER_WATCH_FIRST_LOOK = 300;     // and only once it's five minutes old
const ORDER_WATCH_EVERY = 600;          // each address at most every 10 minutes
const ORDER_WATCH_GRACE = 300;          // after first seeing coins, Switch gets five minutes to credit them by itself
const ORDER_WATCH_RETRY = 1800;
const ORDER_WATCH_MAX_ATTEMPTS = 3;
const ORDER_WATCH_PER_RUN = 20;
const ORDER_WATCH_STATUSES = ['AWAITING_DEPOSIT', 'PENDING', 'INITIATED', 'EXPIRED', 'CANCELLED'];
const ORDER_WATCH_EVM_LOOKBACK_BLOCKS = 20000;

function ensureOrderWatchSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.order_watch_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS `order_deposit_watch` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `reference` VARCHAR(255) NOT NULL UNIQUE,
        `state` VARCHAR(12) NOT NULL DEFAULT 'WATCHING',
        `balance` DECIMAL(24,8) DEFAULT NULL,
        `tx_hash` VARCHAR(160) DEFAULT NULL,
        `attempts` INT NOT NULL DEFAULT 0,
        `last_error` VARCHAR(255) DEFAULT NULL,
        `first_seen_at` DATETIME DEFAULT NULL,
        `last_try_at` DATETIME DEFAULT NULL,
        `checked_at` DATETIME DEFAULT NULL,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        KEY `idx_state` (`state`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

/** How much of the order's token sits on its deposit address now; null if the chain couldn't be read. */
function orderWatchBalance(string $asset, string $address): ?float
{
    $token = WATCH_TOKENS[$asset] ?? null;
    if (!$token) {
        return null;
    }
    $chain = explode(':', $asset)[0];
    if ($chain === 'solana') {
        $total = 0.0;
        $rpc = watchUrl('SOLANA_RPC_URL', 'https://api.mainnet-beta.solana.com');
        foreach (watchRpc($rpc, 'getTokenAccountsByOwner', [$address, ['mint' => $token['mint']], ['encoding' => 'jsonParsed']])['value'] ?? [] as $a) {
            $total += (float) ($a['account']['data']['parsed']['info']['tokenAmount']['uiAmountString'] ?? 0);
        }
        return $total;
    }
    if ($chain === 'tron') {
        $base = watchUrl('TRONGRID_URL', 'https://api.trongrid.io');
        $key = trim((string) (getenv('TRONGRID_API_KEY') ?: (function_exists('env') ? env('TRONGRID_API_KEY', '') : '')));
        $res = httpRequest('GET', "{$base}/v1/accounts/" . rawurlencode($address), [
            'headers' => array_merge(['Accept: application/json'], $key !== '' ? ['TRON-PRO-API-KEY: ' . $key] : []),
            'timeout' => 20,
            'retries' => 1,
        ]);
        if (!isset($res['data'])) {
            return null;
        }
        foreach ($res['data'][0]['trc20'] ?? [] as $entry) {
            foreach ((array) $entry as $contract => $raw) {
                if ($contract === $token['contract']) {
                    return ((float) $raw) / 1e6;
                }
            }
        }
        return 0.0; // an address that never received anything has no account yet
    }
    $rpc = watchUrl('EVM_RPC_' . strtoupper($chain), WATCH_EVM_RPC[$chain] ?? '');
    if ($rpc === '') {
        return null;
    }
    $hex = (string) watchRpc($rpc, 'eth_call', [[
        'to' => $token['contract'],
        'data' => '0x70a08231' . str_pad(substr(strtolower($address), 2), 64, '0', STR_PAD_LEFT), // balanceOf(address)
    ], 'latest']);
    return hexdec(ltrim(substr($hex, 2), '0') ?: '0') / (10 ** (int) $token['decimals']);
}

/** The hash of the latest deposit to the address since the order was made, or '' if it can't be found. */
function orderWatchFindHash(string $asset, string $address, int $since): string
{
    $token = WATCH_TOKENS[$asset] ?? null;
    if (!$token) {
        return '';
    }
    $chain = explode(':', $asset)[0];
    $transfers = [];
    if ($chain === 'solana') {
        $transfers = watchSolanaIncoming($address, $token['mint'], []);
    } elseif ($chain === 'tron') {
        $transfers = watchTronIncoming($address, $token['contract']);
    } else {
        $rpc = watchUrl('EVM_RPC_' . strtoupper($chain), WATCH_EVM_RPC[$chain] ?? '');
        if ($rpc === '') {
            return '';
        }
        $latest = hexdec((string) watchRpc($rpc, 'eth_blockNumber', []));
        $logs = watchRpc($rpc, 'eth_getLogs', [[
            'fromBlock' => '0x' . dechex(max(0, $latest - ORDER_WATCH_EVM_LOOKBACK_BLOCKS)),
            'toBlock' => '0x' . dechex($latest),
            'address' => $token['contract'],
            'topics' => [WATCH_TRANSFER_TOPIC, null, '0x' . str_pad(substr(strtolower($address), 2), 64, '0', STR_PAD_LEFT)],
        ]]) ?? [];
        foreach ($logs as $log) {
            $transfers[] = ['hash' => (string) ($log['transactionHash'] ?? ''), 'amount' => 0, 'time' => null];
        }
    }
    $transfers = array_values(array_filter($transfers, static fn ($t) => ($t['hash'] ?? '') !== '' && ($t['time'] === null || $t['time'] >= $since - 120)));
    usort($transfers, static fn ($a, $b) => ($b['time'] ?? PHP_INT_MAX) <=> ($a['time'] ?? PHP_INT_MAX));
    return (string) ($transfers[0]['hash'] ?? (end($transfers)['hash'] ?? ''));
}

/** Unfinished Switch sells from the last day whose deposit address is due a look. */
function orderWatchCandidates(): array
{
    $in = "'" . implode("','", ORDER_WATCH_STATUSES) . "'";
    $rows = Database::safeSelect(
        "SELECT t.*, w.`state` AS `w_state`, w.`checked_at` AS `w_checked`
         FROM `transactions` t LEFT JOIN `order_deposit_watch` w ON w.`reference` = t.`reference`
         WHERE t.`type` = 'OFFRAMP' AND t.`status` IN ({$in}) AND t.`deposit_address` IS NOT NULL AND t.`deposit_address` <> ''
           AND t.`created_at` >= :since AND t.`created_at` <= :ready AND (w.`state` IS NULL OR w.`state` IN ('WATCHING', 'SEEN', 'CONFIRMED'))
           AND (w.`checked_at` IS NULL OR w.`checked_at` <= :due)
         ORDER BY w.`checked_at` IS NOT NULL, w.`checked_at`, t.`id` DESC LIMIT 200",
        [
            'since' => date('Y-m-d H:i:s', time() - ORDER_WATCH_WINDOW),
            'ready' => date('Y-m-d H:i:s', time() - ORDER_WATCH_FIRST_LOOK),
            'due' => date('Y-m-d H:i:s', time() - ORDER_WATCH_EVERY),
        ],
        []
    );
    // A sell can be handed a bank account's permanent address (Switch mixes static and one-time requests for the
    // same account); those addresses belong to the permanent-address watcher in deposit_watch.php.
    $permanent = [];
    foreach (['dedicated_addresses', 'payment_links'] as $table) {
        foreach (Database::safeSelect("SELECT `address` FROM `{$table}` WHERE `address` IS NOT NULL AND `address` <> ''", [], []) as $r) {
            $permanent[strtolower((string) $r['address'])] = true;
        }
    }
    $rows = array_filter($rows, static fn ($t) => !isset($permanent[strtolower((string) $t['deposit_address'])]));
    return array_slice(array_values(array_filter($rows, static fn ($t) => function_exists('adminOrderProvider')
        ? adminOrderProvider($t) === 'Switch' && isset(WATCH_TOKENS[strtolower((string) $t['asset'])])
        : (!in_array(strtoupper((string) $t['channel']), ['HOSTFI', 'PAJ'], true) && isset(WATCH_TOKENS[strtolower((string) $t['asset'])])))), 0, ORDER_WATCH_PER_RUN);
}

/**
 * Cron: finds sells whose coins Switch missed and asks Switch to credit them.
 * @return array{checked: int, seen: int, confirmed: int, credited: int, gave_up: int}
 */
function watchOrderDeposits(int $budgetSeconds = 30): array
{
    $stats = ['checked' => 0, 'seen' => 0, 'confirmed' => 0, 'credited' => 0, 'gave_up' => 0];
    try {
        ensureOrderWatchSchema();
    } catch (Throwable $e) {
        return $stats;
    }
    $deadline = time() + max(5, $budgetSeconds);
    foreach (orderWatchCandidates() as $t) {
        if (time() >= $deadline) {
            break;
        }
        $ref = (string) $t['reference'];
        $asset = strtolower((string) $t['asset']);
        $address = (string) $t['deposit_address'];
        $now = date('Y-m-d H:i:s');
        $w = Database::selectOne('SELECT * FROM `order_deposit_watch` WHERE `reference` = :r', ['r' => $ref]);
        if (!$w) {
            Database::execute('INSERT INTO `order_deposit_watch` (`reference`, `state`, `created_at`, `updated_at`) VALUES (:r, :s, :c, :u)', ['r' => $ref, 's' => 'WATCHING', 'c' => $now, 'u' => $now]);
            $w = Database::selectOne('SELECT * FROM `order_deposit_watch` WHERE `reference` = :r', ['r' => $ref]);
        }
        $save = static function (array $fields) use ($ref): void {
            $fields['updated_at'] = date('Y-m-d H:i:s');
            $sets = implode(', ', array_map(static fn ($k) => "`{$k}` = :{$k}", array_keys($fields)));
            Database::execute("UPDATE `order_deposit_watch` SET {$sets} WHERE `reference` = :ref", $fields + ['ref' => $ref]);
        };
        $stats['checked']++;
        try {
            $balance = orderWatchBalance($asset, $address);
        } catch (Throwable $e) {
            $save(['checked_at' => $now, 'last_error' => substr($e->getMessage(), 0, 250)]);
            continue;
        }
        if ($balance === null) {
            $save(['checked_at' => $now, 'last_error' => 'Could not read the address']);
            continue;
        }

        if ($balance < WATCH_MIN_AMOUNT) {
            // Nothing sitting there. If we had seen coins, they've gone: Switch picked them up, so re-read the order.
            if (in_array($w['state'], ['SEEN', 'CONFIRMED'], true)) {
                pollSingleTransaction($t);
                $after = (string) (Database::selectOne('SELECT `status` FROM `transactions` WHERE `reference` = :r', ['r' => $ref])['status'] ?? '');
                if (!in_array($after, ORDER_WATCH_STATUSES, true)) {
                    $save(['state' => 'CREDITED', 'balance' => $balance, 'checked_at' => $now]);
                    auditLog('ORDER_DEPOSIT_CREDITED', ['reference' => $ref, 'status' => $after, 'hash' => $w['tx_hash'], 'attempts' => (int) $w['attempts']]);
                    $stats['credited']++;
                    continue;
                }
            }
            $save(['balance' => $balance, 'checked_at' => $now]);
            continue;
        }

        // Coins are on the address and the order hasn't moved: Switch hasn't picked them up.
        if ($w['first_seen_at'] === null) {
            $created = strtotime((string) $t['created_at']) ?: (time() - ORDER_WATCH_WINDOW);
            try {
                $hash = orderWatchFindHash($asset, $address, $created);
            } catch (Throwable $e) {
                $hash = '';
            }
            if ($hash !== '' && trim((string) ($t['hash'] ?? '')) === '') {
                // On the order, so the admin sees it (and the Refunds page lists it if it's never credited).
                Database::execute('UPDATE `transactions` SET `hash` = :h, `explorer_url` = COALESCE(`explorer_url`, :x) WHERE `reference` = :r',
                    ['h' => $hash, 'x' => buildExplorerUrl($hash, $asset), 'r' => $ref]);
            }
            $save(['state' => 'SEEN', 'balance' => $balance, 'tx_hash' => $hash !== '' ? $hash : null, 'first_seen_at' => $now, 'checked_at' => $now]);
            auditLog('ORDER_DEPOSIT_SEEN', ['reference' => $ref, 'status' => $t['status'], 'amount' => $balance, 'asset' => $asset, 'hash' => $hash ?: null]);
            $stats['seen']++;
            continue;
        }
        if (time() - (strtotime((string) $w['first_seen_at']) ?: time()) < ORDER_WATCH_GRACE) {
            $save(['balance' => $balance, 'checked_at' => $now]);
            continue;
        }
        if ((int) $w['attempts'] >= ORDER_WATCH_MAX_ATTEMPTS) {
            $save(['state' => 'GAVE_UP', 'balance' => $balance, 'checked_at' => $now]);
            auditLog('ORDER_DEPOSIT_NOT_CREDITED', ['reference' => $ref, 'email' => $t['email'] ?? null, 'amount' => $balance, 'asset' => $asset, 'hash' => $w['tx_hash'], 'last_error' => $w['last_error']]);
            try {
                sendTelegramAlert("⚠️ <b>Sell deposit not credited</b>\n\n" . htmlspecialchars((string) $balance) . ' ' . htmlspecialchars(strtoupper(explode(':', $asset)[1] ?? $asset))
                    . " is still on the deposit address after 3 requests to Switch. See Admin → Refunds.\n🆔 <b>Ref:</b> <code>" . htmlspecialchars($ref) . '</code>');
            } catch (Throwable $e) {
            }
            $stats['gave_up']++;
            continue;
        }
        if ($w['last_try_at'] !== null && time() - (strtotime((string) $w['last_try_at']) ?: 0) < ORDER_WATCH_RETRY) {
            $save(['balance' => $balance, 'checked_at' => $now]);
            continue;
        }
        $hash = (string) ($w['tx_hash'] ?? '') ?: trim((string) ($t['hash'] ?? ''));
        $switchRef = (string) ($t['switch_reference'] ?: $ref);
        $error = null;
        try {
            switchApi()->confirmPayment($switchRef, $hash !== '' ? $hash : null);
        } catch (Throwable $e) {
            $error = substr($e->getMessage(), 0, 250);
        }
        $save(['state' => 'CONFIRMED', 'balance' => $balance, 'attempts' => (int) $w['attempts'] + 1, 'last_try_at' => $now, 'checked_at' => $now, 'last_error' => $error]);
        auditLog($error === null ? 'ORDER_DEPOSIT_CONFIRM_SENT' : 'ORDER_DEPOSIT_CONFIRM_FAILED', ['reference' => $ref, 'attempt' => (int) $w['attempts'] + 1, 'hash' => $hash ?: null, 'error' => $error]);
        // Switch's answer shows in its status; read it now rather than waiting for the next round.
        pollSingleTransaction(Database::selectOne('SELECT * FROM `transactions` WHERE `reference` = :r', ['r' => $ref]) ?: $t);
        $stats['confirmed']++;
        $after = (string) (Database::selectOne('SELECT `status` FROM `transactions` WHERE `reference` = :r', ['r' => $ref])['status'] ?? '');
        if ($after !== '' && !in_array($after, ORDER_WATCH_STATUSES, true)) {
            $save(['state' => 'CREDITED']);
            auditLog('ORDER_DEPOSIT_CREDITED', ['reference' => $ref, 'status' => $after, 'hash' => $hash ?: null, 'attempts' => (int) $w['attempts'] + 1]);
            $stats['credited']++;
        }
    }
    return $stats;
}
