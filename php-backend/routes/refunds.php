<?php

declare(strict_types=1);

/**
 * Admin → Refunds: customers who sent money but weren't paid, so nothing owed is forgotten.
 *
 * Cases are worked out from the orders themselves (nothing is copied):
 *  - sells through Switch that failed, expired, were cancelled or reversed after a deposit arrived (a deposit hash is on file)
 *  - swaps in the same state
 *  - deposits to a permanent address (dedicated address or payment link) that Switch never credited (chain_deposits)
 * Only the admin's decision on each case is stored (refund_cases): returned (with the refund's hash) or not owed.
 */

const REFUND_ORDER_STATUSES = ['FAILED', 'EXPIRED', 'CANCELLED', 'REVERSED'];
const REFUND_DECISIONS = ['RETURNED', 'NOT_OWED'];
// Sells started after this get our fee wallet as Switch's refund address (6026a56).
const REFUND_ADDRESS_SINCE = '2026-12-04 00:00:00';

function ensureRefundSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.refund_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS `refund_cases` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `case_key` VARCHAR(190) NOT NULL UNIQUE,
        `decision` VARCHAR(20) NOT NULL,
        `return_hash` VARCHAR(160) DEFAULT NULL,
        `note` VARCHAR(500) DEFAULT NULL,
        `decided_at` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

/** "tron:usdt" → ['USDT', 'TRON']. */
function refundCoin(string $asset): array
{
    [$net, $sym] = array_pad(explode(':', strtolower($asset), 2), 2, '');
    $names = ['tron' => 'TRON', 'solana' => 'Solana', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'base' => 'Base', 'polygon' => 'Polygon',
        'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism', 'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin'];
    return [strtoupper($sym !== '' ? $sym : $net), $names[$net] ?? ucfirst($net)];
}

/** Where the customer's money most likely is now, and what to do. */
function refundWhere(string $kind, string $status, string $asset, ?string $createdAt): string
{
    if ($kind === 'chain') {
        return "Still on the deposit address, which Switch controls. Ask Switch to credit or return it, quoting the deposit hash.";
    }
    if ($status === 'REVERSED') {
        return "The payout bounced back. Check the customer's bank details with them, then ask Switch to pay out again or refund.";
    }
    $wallet = refundAddressForAsset($asset);
    if ($wallet !== '' && $createdAt !== null && $createdAt >= REFUND_ADDRESS_SINCE) {
        return "Switch should return it to your fee wallet {$wallet}. Once it arrives there, send it back to the customer.";
    }
    return 'Ask Switch to refund it or pay it out (this order is older than the automatic refund address).';
}

/**
 * Every case, newest first. Each has: key, kind (order|swap|chain), reference, status, email, amount, coin, network,
 * asset, hash, explorer_url, created_at, payout (bank account for sells), where (what to do), decision (null while open).
 */
function refundCases(): array
{
    ensureRefundSchema();
    $cases = [];
    $in = "'" . implode("','", REFUND_ORDER_STATUSES) . "'";

    // Sells through Switch where crypto arrived but the order didn't complete.
    foreach (Database::safeSelect(
        "SELECT `reference`, `status`, `email`, `asset`, `amount`, `hash`, `explorer_url`, `beneficiary`, `channel`, `deposit_bank_name`, `created_at`
         FROM `transactions` WHERE `type` = 'OFFRAMP' AND `status` IN ({$in}) AND `hash` IS NOT NULL AND `hash` <> '' ORDER BY `id` DESC LIMIT 500",
        [],
        []
    ) as $t) {
        if (adminOrderProvider($t) !== 'Switch') {
            continue; // HostFi and PAJ have their own review screens
        }
        $b = json_decode((string) ($t['beneficiary'] ?? ''), true) ?: [];
        [$sym, $net] = refundCoin((string) $t['asset']);
        $cases[] = [
            'key' => 'order:' . $t['reference'],
            'kind' => 'order',
            'reference' => (string) $t['reference'],
            'status' => (string) $t['status'],
            'email' => (string) ($t['email'] ?? ''),
            'amount' => (float) $t['amount'],
            'coin' => $sym,
            'network' => $net,
            'asset' => (string) $t['asset'],
            'hash' => (string) $t['hash'],
            'explorer_url' => (string) ($t['explorer_url'] ?: buildExplorerUrl((string) $t['hash'], (string) $t['asset'])),
            'created_at' => $t['created_at'],
            'payout' => trim((string) ($b['holder_name'] ?? '') . ' · ' . (string) ($b['account_number'] ?? ($b['mobile_number'] ?? '')), ' ·'),
            'where' => refundWhere('order', (string) $t['status'], (string) $t['asset'], $t['created_at']),
        ];
    }

    // Swaps where coins arrived but nothing was sent on.
    try {
        ensureSwapSchema();
        $swaps = Database::safeSelect(
            "SELECT `reference`, `status`, `email`, `from_asset`, `amount`, `hash`, `explorer_url`, `wallet_address`, `created_at`
             FROM `swaps` WHERE `status` IN ({$in}) AND `hash` IS NOT NULL AND `hash` <> '' ORDER BY `id` DESC LIMIT 500",
            [],
            []
        );
    } catch (Throwable $e) {
        $swaps = [];
    }
    foreach ($swaps as $s) {
        [$sym, $net] = refundCoin((string) $s['from_asset']);
        $cases[] = [
            'key' => 'swap:' . $s['reference'],
            'kind' => 'swap',
            'reference' => (string) $s['reference'],
            'status' => (string) $s['status'],
            'email' => (string) $s['email'],
            'amount' => (float) $s['amount'],
            'coin' => $sym,
            'network' => $net,
            'asset' => (string) $s['from_asset'],
            'hash' => (string) $s['hash'],
            'explorer_url' => (string) ($s['explorer_url'] ?: buildExplorerUrl((string) $s['hash'], (string) $s['from_asset'])),
            'created_at' => $s['created_at'],
            'payout' => 'Swap to ' . (string) $s['wallet_address'],
            'where' => refundWhere('swap', (string) $s['status'], (string) $s['from_asset'], $s['created_at']),
        ];
    }

    // Deposits to permanent addresses that Switch never credited: the on-chain watcher gave up (3 tries), is still
    // retrying after 6 hours, or asked Switch to credit it over an hour ago and the payment never completed.
    $chain = Database::safeSelect(
        "SELECT * FROM `chain_deposits` WHERE `state` = 'GAVE_UP' OR (`state` = 'SEEN' AND `created_at` < :old) OR (`state` = 'CONFIRMED' AND `updated_at` < :hour)
         ORDER BY `id` DESC LIMIT 500",
        ['old' => date('Y-m-d H:i:s', time() - 6 * 3600), 'hour' => date('Y-m-d H:i:s', time() - 3600)],
        []
    );
    $paidHash = static function (array $c): bool {
        $table = (string) $c['kind'] === 'paylink' ? 'payment_link_payments' : 'dedicated_address_payments';
        return (bool) Database::safeSelect("SELECT 1 FROM `{$table}` WHERE `tx_hash` = :h AND `status` = 'COMPLETED' LIMIT 1", ['h' => $c['tx_hash']], []);
    };
    foreach ($chain as $c) {
        if ((string) $c['state'] === 'CONFIRMED' && $paidHash($c)) {
            continue; // Switch credited it after all
        }
        $owner = (string) $c['kind'] === 'paylink'
            ? (Database::safeSelect('SELECT `email`, `slug` AS `label`, `bank_name`, `account_number`, `account_name` FROM `payment_links` WHERE `id` = :id', ['id' => $c['target_id']], [])[0] ?? [])
            : (Database::safeSelect('SELECT `email`, `label`, `bank_name`, `account_number`, `account_name` FROM `dedicated_addresses` WHERE `id` = :id', ['id' => $c['target_id']], [])[0] ?? []);
        [$sym, $net] = refundCoin((string) $c['asset']);
        $cases[] = [
            'key' => 'chain:' . $c['chain'] . ':' . $c['tx_hash'] . ':' . $c['address'],
            'kind' => 'chain',
            'reference' => ((string) $c['kind'] === 'paylink' ? 'Payment link ' : 'Dedicated address ') . ($owner['label'] ?? ('#' . $c['target_id'])),
            'status' => ['GAVE_UP' => 'NOT_CREDITED', 'CONFIRMED' => 'NOT_COLLECTED'][(string) $c['state']] ?? 'WAITING',
            'email' => (string) ($owner['email'] ?? ''),
            'amount' => (float) $c['amount'],
            'coin' => $sym,
            'network' => $net,
            'asset' => (string) $c['asset'],
            'hash' => (string) $c['tx_hash'],
            'explorer_url' => buildExplorerUrl((string) $c['tx_hash'], (string) $c['asset']),
            'created_at' => $c['sent_at'] ?: $c['created_at'],
            'payout' => trim((string) ($owner['account_name'] ?? '') . ' · ' . (string) ($owner['bank_name'] ?? '') . ' ' . (string) ($owner['account_number'] ?? ''), ' ·'),
            'where' => refundWhere('chain', '', (string) $c['asset'], null) . ((string) ($c['last_error'] ?? '') !== '' ? ' Last answer: ' . $c['last_error'] : ''),
        ];
    }

    // The admin's decisions.
    $decisions = [];
    foreach (Database::safeSelect('SELECT * FROM `refund_cases`', [], []) as $d) {
        $decisions[(string) $d['case_key']] = $d;
    }
    foreach ($cases as &$c) {
        $d = $decisions[$c['key']] ?? null;
        $c['decision'] = $d['decision'] ?? null;
        $c['return_hash'] = $d['return_hash'] ?? null;
        $c['note'] = $d['note'] ?? null;
        $c['decided_at'] = $d['decided_at'] ?? null;
    }
    unset($c);
    usort($cases, static fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
    return $cases;
}

/** Cases still waiting on the admin (for the dashboard's attention list). */
function refundOpenCount(): int
{
    try {
        return count(array_filter(refundCases(), static fn ($c) => $c['decision'] === null));
    } catch (Throwable $e) {
        return 0;
    }
}

function registerRefundRoutes(Router $router): void
{
    $router->get('/api/admin/refunds', function () {
        requireAdminAuth();
        $cases = refundCases();
        $open = array_values(array_filter($cases, static fn ($c) => $c['decision'] === null));
        jsonResponse(['success' => true, 'open' => count($open), 'cases' => query('show') === 'all' ? $cases : $open, 'fee_wallets' => [
            'evm' => refundAddressForAsset('base:usdc'), 'svm' => refundAddressForAsset('solana:usdc'), 'tron' => refundAddressForAsset('tron:usdt'),
        ]]);
    });

    // decision: RETURNED (with the refund's hash), NOT_OWED (with a note), or OPEN to undo.
    $router->post('/api/admin/refunds/decide', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $key = trim((string) body($b, 'key', ''));
        $decision = strtoupper(trim((string) body($b, 'decision', '')));
        $hash = trim((string) body($b, 'return_hash', ''));
        $note = trim((string) body($b, 'note', ''));
        if (!preg_match('/^(order|swap|chain):[A-Za-z0-9:_.-]{3,180}$/', $key)) {
            jsonResponse(['success' => false, 'error' => 'Unknown case.'], 400);
        }
        if (!in_array($decision, array_merge(REFUND_DECISIONS, ['OPEN']), true)) {
            jsonResponse(['success' => false, 'error' => 'Choose returned or not owed.'], 400);
        }
        if ($decision === 'RETURNED' && !preg_match('/^[A-Za-z0-9]{20,160}$/', $hash)) {
            jsonResponse(['success' => false, 'error' => 'Paste the hash of the refund you sent the customer.'], 400);
        }
        if ($decision === 'NOT_OWED' && mb_strlen($note) < 3) {
            jsonResponse(['success' => false, 'error' => 'Say why nothing is owed.'], 400);
        }
        $known = array_column(refundCases(), null, 'key');
        if (!isset($known[$key])) {
            jsonResponse(['success' => false, 'error' => 'Unknown case.'], 404);
        }
        ensureRefundSchema();
        Database::execute('DELETE FROM `refund_cases` WHERE `case_key` = :k', ['k' => $key]);
        if ($decision !== 'OPEN') {
            Database::execute(
                'INSERT INTO `refund_cases` (`case_key`, `decision`, `return_hash`, `note`, `decided_at`) VALUES (:k, :d, :h, :n, :t)',
                ['k' => $key, 'd' => $decision, 'h' => $hash !== '' ? $hash : null, 'n' => $note !== '' ? mb_substr($note, 0, 500) : null, 't' => date('Y-m-d H:i:s')]
            );
        }
        auditLog('REFUND_' . $decision, ['case' => $key, 'email' => $known[$key]['email'], 'amount' => $known[$key]['amount'], 'coin' => $known[$key]['coin'], 'return_hash' => $hash ?: null, 'note' => $note ?: null]);
        jsonResponse(['success' => true]);
    });
}
