<?php

declare(strict_types=1);

/**
 * Deposit watcher for permanent addresses (dedicated addresses and payment links).
 *
 * A Switch static address credits one deposit per open payment. When two deposits land close together,
 * the second can find no open payment and sit on the address unprocessed (it happened on 4 Dec: two
 * $1 USDC deposits nine seconds apart, one swept, one left behind). So the cron reads every permanent
 * address's incoming USDT/USDC transfers on its own chain, and any transfer we still haven't recorded
 * a few minutes later is sent to Switch to be credited: the same flow as the owner's
 * "Sent something that isn't showing here?" (dedicatedConfirmDeposit / paymentLinkConfirmDeposit).
 *
 * Chains: Solana (JSON-RPC), Tron (TronGrid) and the EVM networks (eth_getLogs on public RPCs). The URLs
 * can be changed in .env: SOLANA_RPC_URL, TRONGRID_URL (+ TRONGRID_API_KEY), EVM_RPC_ETHEREUM, EVM_RPC_BSC,
 * EVM_RPC_POLYGON, EVM_RPC_ARBITRUM, EVM_RPC_BASE.
 *
 * Every transfer seen is kept in chain_deposits with what was done about it, so nothing is sent twice.
 */

const WATCH_GRACE_SECONDS = 300;   // Switch normally credits a deposit within a minute; give it five
const WATCH_MIN_AMOUNT = 0.5;      // dust (and the leftovers Switch's sweeps leave) is ignored
const WATCH_MAX_ATTEMPTS = 3;
const WATCH_RETRY_AFTER = 1800;    // seconds between attempts at the same transfer

const WATCH_TOKENS = [
    'solana:usdt' => ['mint' => 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB'],
    'solana:usdc' => ['mint' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v'],
    'tron:usdt' => ['contract' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'],
    'ethereum:usdt' => ['contract' => '0xdAC17F958D2ee523a2206206994597C13D831ec7', 'decimals' => 6],
    'ethereum:usdc' => ['contract' => '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48', 'decimals' => 6],
    'bsc:usdt' => ['contract' => '0x55d398326f99059fF775485246999027B3197955', 'decimals' => 18],
    'bsc:usdc' => ['contract' => '0x8AC76a51cc950d9822D68b83fE1Ad97B32Cd580d', 'decimals' => 18],
    'polygon:usdt' => ['contract' => '0xc2132D05D31c914a87C6611C10748AEb04B58e8F', 'decimals' => 6],
    'polygon:usdc' => ['contract' => '0x3c499c542cEF5E3811e1192ce70d8cC03d5c3359', 'decimals' => 6],
    'arbitrum:usdt' => ['contract' => '0xFd086bC7CD5C481DCC9C85ebE478A1C0b69FCbb9', 'decimals' => 6],
    'arbitrum:usdc' => ['contract' => '0xaf88d065e77c8cC2239327C5EDb3A432268e5831', 'decimals' => 6],
    'base:usdc' => ['contract' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', 'decimals' => 6],
];
const WATCH_EVM_RPC = [
    'ethereum' => 'https://ethereum-rpc.publicnode.com',
    'bsc' => 'https://bsc-rpc.publicnode.com',
    'polygon' => 'https://polygon-bor-rpc.publicnode.com',
    'arbitrum' => 'https://arbitrum-one-rpc.publicnode.com',
    'base' => 'https://base-rpc.publicnode.com',
];
// The first scan of a chain looks back about two hours; after that each run carries on from where the last stopped.
const WATCH_EVM_LOOKBACK = ['ethereum' => 600, 'bsc' => 9600, 'polygon' => 3600, 'arbitrum' => 28800, 'base' => 3600];
const WATCH_EVM_CHUNK = 2000;
const WATCH_TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

function ensureChainDepositsSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.chain_deposits_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS `chain_deposits` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `chain` VARCHAR(20) NOT NULL,
        `tx_hash` VARCHAR(160) NOT NULL,
        `address` VARCHAR(255) NOT NULL,
        `kind` VARCHAR(12) NOT NULL,
        `target_id` BIGINT UNSIGNED NOT NULL,
        `asset` VARCHAR(40) NOT NULL,
        `amount` DECIMAL(24,8) DEFAULT NULL,
        `sent_at` DATETIME DEFAULT NULL,
        `state` VARCHAR(12) NOT NULL DEFAULT 'SEEN',
        `attempts` INT NOT NULL DEFAULT 0,
        `last_error` VARCHAR(255) DEFAULT NULL,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        UNIQUE KEY `uniq_transfer` (`chain`, `tx_hash`, `address`),
        KEY `idx_state` (`state`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

function watchUrl(string $name, string $default): string
{
    $v = trim((string) (getenv($name) ?: (function_exists('env') ? env($name, '') : '')));
    return rtrim($v !== '' ? $v : $default, '/');
}

function watchRpc(string $url, string $method, array $params): mixed
{
    $res = httpRequest('POST', $url, [
        'headers' => ['Accept: application/json'],
        'body' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params],
        'timeout' => 20,
        'retries' => 1,
    ]);
    if (isset($res['error'])) {
        throw new RuntimeException("{$method}: " . json_encode($res['error']));
    }
    return $res['result'] ?? null;
}

/** Every permanent address to watch, by asset and address. A dedicated address wins over a payment link. */
function watchTargets(): array
{
    $targets = [];
    foreach (Database::safeSelect("SELECT `id`, `asset`, `address` FROM `payment_links` WHERE `address` IS NOT NULL AND `address` <> ''", [], []) as $l) {
        $targets[$l['asset']][$l['address']] = ['kind' => 'paylink', 'id' => (int) $l['id']];
    }
    foreach (Database::safeSelect('SELECT `id`, `asset`, `address` FROM `dedicated_addresses`', [], []) as $d) {
        $targets[$d['asset']][$d['address']] = ['kind' => 'dedicated', 'id' => (int) $d['id']];
    }
    return array_intersect_key($targets, WATCH_TOKENS);
}

/** Hashes already noted, so the readers skip fetching their details again. */
function watchKnownHashes(string $chain): array
{
    $known = [];
    foreach (Database::safeSelect('SELECT `tx_hash` FROM `chain_deposits` WHERE `chain` = :c', ['c' => $chain], []) as $r) {
        $known[$r['tx_hash']] = true;
    }
    return $known;
}

// ── Readers: each returns incoming transfers as [['hash', 'amount', 'time' (unix or null)], ...] ──

function watchSolanaIncoming(string $owner, string $mint, array $known): array
{
    $rpc = watchUrl('SOLANA_RPC_URL', 'https://api.mainnet-beta.solana.com');
    $accounts = watchRpc($rpc, 'getTokenAccountsByOwner', [$owner, ['mint' => $mint], ['encoding' => 'jsonParsed']])['value'] ?? [];
    $out = [];
    foreach ($accounts as $acct) {
        $pubkey = (string) ($acct['pubkey'] ?? '');
        if ($pubkey === '') {
            continue;
        }
        foreach (watchRpc($rpc, 'getSignaturesForAddress', [$pubkey, ['limit' => 25]]) ?? [] as $sig) {
            $hash = (string) ($sig['signature'] ?? '');
            if ($hash === '' || !empty($sig['err']) || isset($known[$hash])) {
                continue;
            }
            $tx = watchRpc($rpc, 'getTransaction', [$hash, ['encoding' => 'jsonParsed', 'maxSupportedTransactionVersion' => 0]]);
            if (!is_array($tx) || !empty($tx['meta']['err'])) {
                continue;
            }
            $keys = array_map(static fn ($k) => is_array($k) ? (string) ($k['pubkey'] ?? '') : (string) $k, $tx['transaction']['message']['accountKeys'] ?? []);
            $idx = array_search($pubkey, $keys, true);
            if ($idx === false) {
                continue;
            }
            $bal = static function (array $list) use ($idx): float {
                foreach ($list as $b) {
                    if ((int) ($b['accountIndex'] ?? -1) === $idx) {
                        return (float) ($b['uiTokenAmount']['uiAmountString'] ?? 0);
                    }
                }
                return 0.0;
            };
            $delta = $bal($tx['meta']['postTokenBalances'] ?? []) - $bal($tx['meta']['preTokenBalances'] ?? []);
            if ($delta > 0) {
                $out[] = ['hash' => $hash, 'amount' => round($delta, 8), 'time' => isset($sig['blockTime']) ? (int) $sig['blockTime'] : null];
            }
        }
    }
    return $out;
}

function watchTronIncoming(string $address, string $contract): array
{
    $base = watchUrl('TRONGRID_URL', 'https://api.trongrid.io');
    $key = trim((string) (getenv('TRONGRID_API_KEY') ?: (function_exists('env') ? env('TRONGRID_API_KEY', '') : '')));
    $res = httpRequest('GET', "{$base}/v1/accounts/" . rawurlencode($address) . '/transactions/trc20?only_to=true&limit=50&contract_address=' . rawurlencode($contract), [
        'headers' => array_merge(['Accept: application/json'], $key !== '' ? ['TRON-PRO-API-KEY: ' . $key] : []),
        'timeout' => 20,
        'retries' => 1,
    ]);
    $out = [];
    foreach ($res['data'] ?? [] as $t) {
        if (strcasecmp((string) ($t['to'] ?? ''), $address) !== 0) {
            continue;
        }
        $decimals = (int) ($t['token_info']['decimals'] ?? 6);
        $out[] = [
            'hash' => (string) ($t['transaction_id'] ?? ''),
            'amount' => round(((float) ($t['value'] ?? 0)) / (10 ** $decimals), 8),
            'time' => isset($t['block_timestamp']) ? (int) floor(((int) $t['block_timestamp']) / 1000) : null,
        ];
    }
    return array_values(array_filter($out, static fn ($t) => $t['hash'] !== ''));
}

/**
 * Token transfers to any of the given addresses on one EVM chain since the last run.
 * @param array<string, array{contract: string, decimals: int}> $tokens asset => token
 * @param string[] $addresses lowercase
 * @return array<int, array{asset: string, address: string, hash: string, amount: float, time: null}>
 */
function watchEvmIncoming(string $chain, array $tokens, array $addresses, int $deadline): array
{
    $rpc = watchUrl('EVM_RPC_' . strtoupper($chain), WATCH_EVM_RPC[$chain] ?? '');
    if ($rpc === '' || !$tokens || !$addresses) {
        return [];
    }
    $cursorFile = BASE_PATH . '/data/chain_cursors.json';
    $cursors = json_decode((string) @file_get_contents($cursorFile), true) ?: [];
    $latest = hexdec((string) watchRpc($rpc, 'eth_blockNumber', []));
    $from = isset($cursors[$chain]) ? ((int) $cursors[$chain]) + 1 : max(0, $latest - (WATCH_EVM_LOOKBACK[$chain] ?? 2000));
    $byContract = [];
    foreach ($tokens as $asset => $t) {
        $byContract[strtolower($t['contract'])] = ['asset' => $asset, 'decimals' => (int) $t['decimals']];
    }
    $topicAddrs = array_map(static fn ($a) => '0x' . str_pad(substr(strtolower($a), 2), 64, '0', STR_PAD_LEFT), $addresses);
    $out = [];
    $chunk = WATCH_EVM_CHUNK;
    while ($from <= $latest && time() < $deadline) {
        $to = min($latest, $from + $chunk - 1);
        try {
            foreach (array_chunk($topicAddrs, 50) as $group) {
                $logs = watchRpc($rpc, 'eth_getLogs', [[
                    'fromBlock' => '0x' . dechex($from),
                    'toBlock' => '0x' . dechex($to),
                    'address' => array_keys($byContract),
                    'topics' => [WATCH_TRANSFER_TOPIC, null, $group],
                ]]) ?? [];
                foreach ($logs as $log) {
                    $token = $byContract[strtolower((string) ($log['address'] ?? ''))] ?? null;
                    $recipient = '0x' . substr((string) ($log['topics'][2] ?? ''), 26);
                    if (!$token || !in_array(strtolower($recipient), $addresses, true)) {
                        continue;
                    }
                    $out[] = [
                        'asset' => $token['asset'],
                        'address' => strtolower($recipient),
                        'hash' => (string) ($log['transactionHash'] ?? ''),
                        'amount' => round(hexdec(ltrim(substr((string) ($log['data'] ?? '0x0'), 2), '0') ?: '0') / (10 ** $token['decimals']), 8),
                        'time' => null,
                    ];
                }
            }
        } catch (Throwable $e) {
            if ($chunk > 100) {
                $chunk = intdiv($chunk, 4); // the RPC refused the range; ask for less
                continue;
            }
            throw $e;
        }
        $cursors[$chain] = $to;
        $from = $to + 1;
    }
    @file_put_contents($cursorFile, json_encode($cursors), LOCK_EX);
    return $out;
}

/**
 * How much of the token the address holds right now, or null if the chain couldn't be read. Switch sweeps a
 * deposit it credits within seconds, so coins still sitting on the address are the sign of a missed deposit;
 * an empty address means there is nothing left to credit (and confirming again could pay it twice).
 */
function watchAddressBalance(string $asset, string $address): ?float
{
    $token = WATCH_TOKENS[$asset] ?? null;
    if (!$token) {
        return null;
    }
    $chain = explode(':', $asset)[0];
    try {
        if ($chain === 'solana') {
            $rpc = watchUrl('SOLANA_RPC_URL', 'https://api.mainnet-beta.solana.com');
            $total = 0.0;
            foreach (watchRpc($rpc, 'getTokenAccountsByOwner', [$address, ['mint' => $token['mint']], ['encoding' => 'jsonParsed']])['value'] ?? [] as $a) {
                $total += (float) ($a['account']['data']['parsed']['info']['tokenAmount']['uiAmountString'] ?? 0);
            }
            return $total;
        }
        if ($chain === 'tron') {
            $base = watchUrl('TRONGRID_URL', 'https://api.trongrid.io');
            $res = httpRequest('GET', "{$base}/v1/accounts/" . rawurlencode($address), ['headers' => ['Accept: application/json'], 'timeout' => 20, 'retries' => 1]);
            foreach ($res['data'][0]['trc20'] ?? [] as $entry) {
                foreach ((array) $entry as $contract => $raw) {
                    if ($contract === $token['contract']) {
                        return ((float) $raw) / 1e6;
                    }
                }
            }
            return isset($res['data']) ? 0.0 : null;
        }
        $rpc = watchUrl('EVM_RPC_' . strtoupper($chain), WATCH_EVM_RPC[$chain] ?? '');
        $hex = (string) watchRpc($rpc, 'eth_call', [[
            'to' => $token['contract'],
            'data' => '0x70a08231' . str_pad(substr(strtolower($address), 2), 64, '0', STR_PAD_LEFT), // balanceOf(address)
        ], 'latest']);
        return hexdec(ltrim(substr($hex, 2), '0') ?: '0') / (10 ** (int) $token['decimals']);
    } catch (Throwable $e) {
        error_log("[Deposit watch] balance of {$address} ({$asset}): " . $e->getMessage());
        return null;
    }
}

/**
 * Switch's own records of the payments on an address, each recorded as if its notice had arrived. Used when
 * coins left an address but we never heard about the payment (5 Dec: 1.4 USDC paid in seconds, no notice,
 * so it was missing from the owner's history). Switch's history search first, then the last three days.
 */
function watchSyncSwitchPayments(string $address): int
{
    static $done = [];
    if (isset($done[$address])) {
        return 0;
    }
    $done[$address] = true;
    $n = 0;
    $seen = [];
    $take = static function (array $list) use ($address, &$seen, &$n): void {
        foreach ($list as $p) {
            if (!is_array($p) || strcasecmp((string) ($p['deposit']['address'] ?? ''), $address) !== 0) {
                continue;
            }
            $ref = (string) ($p['reference'] ?? '');
            if ($ref === '' || isset($seen[$ref])) {
                continue;
            }
            $seen[$ref] = true;
            if ((function_exists('recordDedicatedPayment') && recordDedicatedPayment($p, true))
                || (function_exists('recordPaymentLinkPayment') && recordPaymentLinkPayment($p, true))) {
                $n++;
            }
        }
    };
    try {
        $take((array) (switchApi()->getHistory(['search' => $address, 'limit' => 100])['data']['data'] ?? []));
        if (!$seen) {
            $start = gmdate('Y-m-d', time() - 3 * 86400);
            for ($page = 1; $page <= 5; $page++) {
                $res = switchApi()->getHistory(['start_date' => $start, 'page' => $page, 'limit' => 100])['data'] ?? [];
                $take((array) ($res['data'] ?? []));
                if ($page >= (int) ($res['pages'] ?? 1)) {
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        error_log("[Deposit watch] Switch history for {$address}: " . $e->getMessage());
    }
    return $n;
}

/**
 * Payments still unfinished ten minutes on (a confirm's placeholder, or a notice that never came): read
 * Switch's history for their address so its real record settles them (matched by the deposit hash). A
 * placeholder still open after two hours, when Switch's own record of the same deposit amount is already
 * there, is a leftover and is removed (5 Dec: "0 USDC · On the way" next to the 1.4 USDC Switch had paid).
 */
function watchSettlePending(int $max = 10): int
{
    $cut = date('Y-m-d H:i:s', time() - 600);
    $since = date('Y-m-d H:i:s', time() - 7 * 86400);
    $open = "('AWAITING_DEPOSIT', 'PROCESSING', 'SCHEDULED')";
    $sets = [
        ['dedicated_address_payments', 'address_id', 'dedicated_addresses'],
        ['payment_link_payments', 'link_id', 'payment_links'],
    ];
    $n = 0;
    foreach ($sets as [$table, $fk, $owners]) {
        $rows = Database::safeSelect(
            "SELECT DISTINCT o.`address` FROM `{$table}` p JOIN `{$owners}` o ON o.`id` = p.`{$fk}`
             WHERE p.`status` IN {$open} AND p.`updated_at` < :cut AND p.`created_at` > :since LIMIT " . max(1, $max),
            ['cut' => $cut, 'since' => $since],
            []
        );
        foreach ($rows as $r) {
            if (!empty($r['address'])) {
                $n += watchSyncSwitchPayments((string) $r['address']);
            }
        }
        // Leftover placeholders: the deposit (by its on-chain amount) is already paid under Switch's own record.
        $stale = Database::safeSelect(
            "SELECT p.`id`, p.`{$fk}` AS `owner`, p.`tx_hash`, c.`amount` FROM `{$table}` p JOIN `chain_deposits` c ON c.`tx_hash` = p.`tx_hash`
             WHERE p.`status` IN {$open} AND p.`tx_hash` <> '' AND p.`created_at` < :old AND p.`created_at` > :since",
            ['old' => date('Y-m-d H:i:s', time() - 7200), 'since' => $since],
            []
        );
        foreach ($stale as $p) {
            $paid = Database::safeSelect(
                "SELECT `id` FROM `{$table}` WHERE `{$fk}` = :o AND `id` <> :id AND `status` = 'COMPLETED' AND `amount` BETWEEN :lo AND :hi LIMIT 1",
                ['o' => $p['owner'], 'id' => $p['id'], 'lo' => (float) $p['amount'] - 0.000001, 'hi' => (float) $p['amount'] + 0.000001],
                []
            );
            if ($paid) {
                Database::execute("DELETE FROM `{$table}` WHERE `id` = :id", ['id' => $p['id']]);
                auditLog('PAYMENT_PLACEHOLDER_REMOVED', ['table' => $table, 'id' => (int) $p['id'], 'hash' => $p['tx_hash'], 'paid_as' => (int) $paid[0]['id']]);
            }
        }
    }
    return $n;
}

// ── Deciding ──

/** Whether Switch already credited this transfer: its hash, or a payment of the same amount around the same time. */
function watchAlreadyCredited(string $kind, int $targetId, string $hash, float $amount, ?int $time): bool
{
    [$table, $fk] = $kind === 'dedicated' ? ['dedicated_address_payments', 'address_id'] : ['payment_link_payments', 'link_id'];
    if (Database::safeSelect("SELECT `id` FROM `{$table}` WHERE `tx_hash` = :h LIMIT 1", ['h' => $hash], [])) {
        return true;
    }
    $at = $time ?? time();
    return (bool) Database::safeSelect(
        "SELECT `id` FROM `{$table}` WHERE `{$fk}` = :id AND `amount` BETWEEN :lo AND :hi AND `created_at` BETWEEN :t1 AND :t2 LIMIT 1",
        ['id' => $targetId, 'lo' => $amount - 0.000001, 'hi' => $amount + 0.000001, 't1' => date('Y-m-d H:i:s', $at - 1800), 't2' => date('Y-m-d H:i:s', $at + 7200)],
        []
    );
}

/** A transfer the readers found: remember it (already credited, or waiting for Switch). Returns what happened. */
function watchNoteTransfer(string $chain, string $asset, string $address, array $target, array $t): string
{
    $hash = $t['hash'];
    $amount = (float) $t['amount'];
    if ($hash === '' || $amount < WATCH_MIN_AMOUNT) {
        return 'ignored';
    }
    if (Database::selectOne('SELECT `id` FROM `chain_deposits` WHERE `chain` = :c AND `tx_hash` = :h AND `address` = :a LIMIT 1', ['c' => $chain, 'h' => $hash, 'a' => $address])) {
        return 'known';
    }
    $credited = watchAlreadyCredited($target['kind'], $target['id'], $hash, $amount, $t['time']);
    $now = date('Y-m-d H:i:s');
    try {
        Database::insert('chain_deposits', [
            'chain' => $chain, 'tx_hash' => $hash, 'address' => $address, 'kind' => $target['kind'], 'target_id' => $target['id'],
            'asset' => $asset, 'amount' => $amount, 'sent_at' => $t['time'] ? date('Y-m-d H:i:s', $t['time']) : null,
            'state' => $credited ? 'RECORDED' : 'SEEN', 'created_at' => $now, 'updated_at' => $now,
        ]);
    } catch (Throwable $e) {
        return 'known'; // another run got here first
    }
    return $credited ? 'recorded' : 'seen';
}

/** Transfers still waiting: once Switch has had its few minutes and still hasn't credited one, have it credited. */
function watchProcessPending(int $deadline): array
{
    $counts = [];
    $now = time();
    $balances = [];
    foreach (Database::safeSelect("SELECT * FROM `chain_deposits` WHERE `state` = 'SEEN' ORDER BY `id` LIMIT 50", [], []) as $row) {
        if (time() >= $deadline) {
            break;
        }
        $setState = static fn (string $state, ?string $err = null, ?int $attempts = null) => Database::execute(
            'UPDATE `chain_deposits` SET `state` = :s, `last_error` = COALESCE(:e, `last_error`), `attempts` = COALESCE(:a, `attempts`), `updated_at` = :t WHERE `id` = :id',
            ['s' => $state, 'e' => $err, 'a' => $attempts, 't' => date('Y-m-d H:i:s'), 'id' => $row['id']]
        );
        $time = $row['sent_at'] ? strtotime((string) $row['sent_at']) : null;
        if (watchAlreadyCredited((string) $row['kind'], (int) $row['target_id'], (string) $row['tx_hash'], (float) $row['amount'], $time ?: null)) {
            $setState('RECORDED');
            $counts['recorded'] = ($counts['recorded'] ?? 0) + 1;
            continue;
        }
        // Switch credits a deposit without telling us at times (5 Dec: 1.4 USDC swept and paid in seconds, no
        // notice). If the coins have already left the address, it was paid: record Switch's own account of the
        // payment for the owner's history, and never ask for it to be credited again.
        $key = $row['asset'] . '|' . $row['address'];
        $balances[$key] ??= watchAddressBalance((string) $row['asset'], (string) $row['address']);
        $balance = $balances[$key];
        if ($balance === null) {
            continue; // can't tell right now; next run
        }
        if ($balance + 0.000001 < (float) $row['amount']) {
            watchSyncSwitchPayments((string) $row['address']);
            $time = $row['sent_at'] ? strtotime((string) $row['sent_at']) : null;
            $inHistory = watchAlreadyCredited((string) $row['kind'], (int) $row['target_id'], (string) $row['tx_hash'], (float) $row['amount'], $time ?: null);
            $tries = (int) $row['attempts'] + 1;
            if ($inHistory || $tries >= WATCH_MAX_ATTEMPTS) {
                // Never sent to be credited again. If Switch's history still has no record after a few runs, the
                // owner's list just won't show it (the money did leave the address).
                $setState('RECORDED', $inHistory ? "Swept; recorded from Switch's history" : "Swept; not in Switch's history", $tries);
                auditLog('DEPOSIT_WATCH_ALREADY_SWEPT', ['chain' => $row['chain'], 'hash' => $row['tx_hash'], 'address' => $row['address'], 'amount' => (float) $row['amount'], 'balance' => $balance, 'in_history' => $inHistory]);
                $counts['already_paid'] = ($counts['already_paid'] ?? 0) + 1;
            } else {
                $setState('SEEN', "Swept; waiting for it in Switch's history", $tries);
            }
            continue;
        }
        // Coins still waiting: give Switch its own few minutes first, and space out retries.
        if ($now - strtotime((string) $row['created_at']) < WATCH_GRACE_SECONDS
            || ((int) $row['attempts'] > 0 && $now - strtotime((string) $row['updated_at']) < WATCH_RETRY_AFTER)) {
            continue;
        }
        $hash = (string) $row['tx_hash'];
        if ($row['kind'] === 'dedicated') {
            $owner = Database::selectOne('SELECT * FROM `dedicated_addresses` WHERE `id` = :id', ['id' => $row['target_id']]);
            [$code, $message] = $owner ? dedicatedConfirmDeposit($owner, $hash, 'watcher') : [404, 'The address is gone'];
        } else {
            $owner = Database::selectOne('SELECT * FROM `payment_links` WHERE `id` = :id', ['id' => $row['target_id']]);
            [$code, $message] = $owner ? paymentLinkConfirmDeposit($owner, $hash, 'watcher') : [404, 'The link is gone'];
        }
        $detail = ['chain' => $row['chain'], 'hash' => $hash, 'address' => $row['address'], 'amount' => (float) $row['amount'], 'kind' => $row['kind'], 'target_id' => (int) $row['target_id']];
        if ($code === 200) {
            $setState(str_contains($message, 'already') ? 'RECORDED' : 'CONFIRMED');
            auditLog('DEPOSIT_WATCH_CONFIRMED', $detail);
            $counts['confirmed'] = ($counts['confirmed'] ?? 0) + 1;
            continue;
        }
        $attempts = (int) $row['attempts'] + 1;
        if ($attempts >= WATCH_MAX_ATTEMPTS) {
            $setState('GAVE_UP', substr($message, 0, 250), $attempts);
            auditLog('DEPOSIT_WATCH_GAVE_UP', $detail);
            watchAlertAdmin((string) $row['chain'], (string) $row['asset'], (string) $row['address'], $hash, (float) $row['amount'], ['kind' => $row['kind']]);
            $counts['gave_up'] = ($counts['gave_up'] ?? 0) + 1;
        } else {
            $setState('SEEN', substr($message, 0, 250), $attempts);
            $counts['retry'] = ($counts['retry'] ?? 0) + 1;
        }
    }
    return $counts;
}

function watchAlertAdmin(string $chain, string $asset, string $address, string $hash, float $amount, array $target): void
{
    if (!function_exists('renderEmail') || !function_exists('sendMail')) {
        return;
    }
    try {
        sendMail('Velcro — a deposit to a permanent address is stuck', ...renderEmail([
            'eyebrow' => $target['kind'] === 'dedicated' ? 'Dedicated address' : 'Payment link',
            'title' => 'A deposit Switch hasn\'t credited',
            'intro' => 'The cron found this transfer on-chain and asked Switch to credit it three times, without success. The reasons are in Audit logs (DEDICATED_CONFIRM_REFUSED / PAYMENT_LINK_CONFIRM_REFUSED). It needs a person: Switch support, or a refund to the sender.',
            'rows' => [
                ['Amount', rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.') . ' ' . strtoupper(explode(':', $asset)[1] ?? '')],
                ['Network', $chain],
                ['Address', $address, true],
                ['Transaction', $hash, true],
            ],
        ]));
    } catch (Throwable $e) {
        error_log('[Deposit watch] alert failed: ' . $e->getMessage());
    }
}

/**
 * Cron: scan every permanent address for transfers Switch hasn't credited. Each chain is read
 * independently, so one RPC being down doesn't stop the others.
 * @return array<string, int> counts by outcome
 */
function watchPermanentDeposits(int $budgetSeconds = 60): array
{
    $counts = [];
    try {
        ensureChainDepositsSchema();
        $targets = watchTargets();
    } catch (Throwable $e) {
        error_log('[Deposit watch] ' . $e->getMessage());
        return $counts;
    }
    if (!$targets) {
        return $counts;
    }
    $deadline = time() + $budgetSeconds;
    $tally = static function (string $what) use (&$counts): void { $counts[$what] = ($counts[$what] ?? 0) + 1; };

    // Solana and Tron: one address at a time.
    foreach ($targets as $asset => $addresses) {
        $chain = explode(':', $asset)[0];
        if (!in_array($chain, ['solana', 'tron'], true)) {
            continue;
        }
        $known = watchKnownHashes($chain);
        foreach ($addresses as $address => $target) {
            if (time() >= $deadline) {
                break 2;
            }
            try {
                $found = $chain === 'solana'
                    ? watchSolanaIncoming((string) $address, WATCH_TOKENS[$asset]['mint'], $known)
                    : watchTronIncoming((string) $address, WATCH_TOKENS[$asset]['contract']);
                foreach ($found as $t) {
                    $tally(watchNoteTransfer($chain, $asset, (string) $address, $target, $t));
                }
            } catch (Throwable $e) {
                $tally('error');
                error_log("[Deposit watch] {$chain} {$address}: " . $e->getMessage());
            }
        }
    }

    // EVM: one scan per chain covers every address and token on it.
    $evm = [];
    foreach ($targets as $asset => $addresses) {
        $chain = explode(':', $asset)[0];
        if (isset(WATCH_EVM_RPC[$chain])) {
            $evm[$chain]['tokens'][$asset] = WATCH_TOKENS[$asset];
            foreach ($addresses as $address => $target) {
                $evm[$chain]['targets'][$asset][strtolower((string) $address)] = [(string) $address, $target];
            }
        }
    }
    foreach ($evm as $chain => $set) {
        if (time() >= $deadline) {
            break;
        }
        $all = [];
        foreach ($set['targets'] as $byAddr) {
            $all = array_merge($all, array_keys($byAddr));
        }
        try {
            foreach (watchEvmIncoming($chain, $set['tokens'], array_values(array_unique($all)), $deadline) as $t) {
                $hit = $set['targets'][$t['asset']][$t['address']] ?? null;
                if ($hit) {
                    $tally(watchNoteTransfer($chain, $t['asset'], $hit[0], $hit[1], $t));
                }
            }
        } catch (Throwable $e) {
            $tally('error');
            error_log("[Deposit watch] {$chain}: " . $e->getMessage());
        }
    }

    // Then act on everything still waiting, whichever chain and run found it.
    foreach (watchProcessPending($deadline + 30) as $what => $n) {
        $counts[$what] = ($counts[$what] ?? 0) + $n;
    }
    // And settle payments left unfinished (placeholders, missing notices) from Switch's own records.
    try {
        $settled = watchSettlePending();
        if ($settled) {
            $counts['settled'] = $settled;
        }
    } catch (Throwable $e) {
        error_log('[Deposit watch] settle: ' . $e->getMessage());
    }
    return $counts;
}
