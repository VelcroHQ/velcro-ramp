<?php

declare(strict_types=1);

/**
 * Swaps: one stablecoin for another (e.g. USDT on TRON for USDC on Base), through Switch.
 * The customer sends to a one-off deposit address and Switch sends the other coin to their wallet.
 * Our fee (the platform fee %) goes to our fee wallet on the sending chain; a deposit that fails or
 * expires is refunded to that same wallet so the admin can return it.
 *
 * Off until an admin turns it on (settings: swap_enabled).
 */

require_once __DIR__ . '/../switch_api.php';

// Coins customers can swap between: Switch's asset code => what we show.
const SWAP_ASSETS = [
    'tron:usdt' => ['symbol' => 'USDT', 'network' => 'TRON'],
    'ethereum:usdt' => ['symbol' => 'USDT', 'network' => 'Ethereum'],
    'ethereum:usdc' => ['symbol' => 'USDC', 'network' => 'Ethereum'],
    'bsc:usdt' => ['symbol' => 'USDT', 'network' => 'BNB Chain'],
    'bsc:usdc' => ['symbol' => 'USDC', 'network' => 'BNB Chain'],
    'solana:usdt' => ['symbol' => 'USDT', 'network' => 'Solana'],
    'solana:usdc' => ['symbol' => 'USDC', 'network' => 'Solana'],
    'base:usdc' => ['symbol' => 'USDC', 'network' => 'Base'],
    'polygon:usdt' => ['symbol' => 'USDT', 'network' => 'Polygon'],
    'polygon:usdc' => ['symbol' => 'USDC', 'network' => 'Polygon'],
    'arbitrum:usdt' => ['symbol' => 'USDT', 'network' => 'Arbitrum'],
    'arbitrum:usdc' => ['symbol' => 'USDC', 'network' => 'Arbitrum'],
    'optimism:usdc' => ['symbol' => 'USDC', 'network' => 'Optimism'],
    'avalanche:usdc' => ['symbol' => 'USDC', 'network' => 'Avalanche'],
];
const SWAP_FINAL_STATUSES = ['COMPLETED', 'FAILED', 'EXPIRED', 'REVERSED', 'CANCELLED'];
const SWAP_DEFAULT_MIN_USD = 10.0;
const SWAP_MAX_OPEN = 3; // unpaid swaps one email can have at once
const SWAP_UNPAID_EXPIRY_SECONDS = 7200; // the address lasts 30 minutes; give late deposits time to show up

function ensureSwapSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.swap_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS `swaps` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `reference` VARCHAR(64) NOT NULL UNIQUE,
        `status` VARCHAR(30) NOT NULL DEFAULT 'STARTING',
        `email` VARCHAR(255) NOT NULL,
        `from_asset` VARCHAR(40) NOT NULL,
        `to_asset` VARCHAR(40) NOT NULL,
        `amount` DECIMAL(24,8) NOT NULL,
        `destination_amount` DECIMAL(24,8) DEFAULT NULL,
        `fee_percent` DECIMAL(8,4) DEFAULT NULL,
        `fee_developer` DECIMAL(24,8) DEFAULT NULL,
        `rate` DECIMAL(24,10) DEFAULT NULL,
        `deposit_address` VARCHAR(255) DEFAULT NULL,
        `wallet_address` VARCHAR(255) NOT NULL,
        `refund_address` VARCHAR(255) DEFAULT NULL,
        `hash` VARCHAR(255) DEFAULT NULL,
        `explorer_url` VARCHAR(500) DEFAULT NULL,
        `meta` JSON DEFAULT NULL,
        `ip` VARCHAR(64) DEFAULT NULL,
        `receipt_sent_at` DATETIME DEFAULT NULL,
        `checked_at` DATETIME DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY `idx_status_created` (`status`, `created_at`),
        KEY `idx_email` (`email`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

function swapsEnabled(): bool
{
    return (bool) (loadSettings()['swap_enabled'] ?? false);
}

// ─── Whether Switch lets our key swap ───
// Switch opens swaps per access key. Until it does, every quote fails with "Access key not enabled for
// SWAP", so customers see Swap as coming soon. The cron asks again every 30 minutes and swaps open by
// themselves once Switch says yes (the admin's on/off switch still decides whether they're offered at all).

const SWAP_ACCESS_RECHECK_SECONDS = 1800;

function swapAccessFile(): string
{
    return BASE_PATH . '/data/.swap_access.json';
}

/** What Switch last said about swaps on our key. ok: true, false, or null when we haven't asked yet. */
function swapAccess(): array
{
    $d = is_file(swapAccessFile()) ? json_decode((string) @file_get_contents(swapAccessFile()), true) : null;
    $ok = is_array($d) && isset($d['ok']) && is_bool($d['ok']) ? $d['ok'] : null;
    return ['ok' => $ok, 'checked' => (int) ($d['checked'] ?? 0), 'reason' => (string) ($d['reason'] ?? '')];
}

/** Saves what Switch said. A refusal is re-saved each time (that's the clock for the next check); a yes only when it's news. */
function swapRecordAccess(?bool $ok, string $reason = ''): void
{
    $was = swapAccess()['ok'];
    if ($ok === true && $was === true) {
        return;
    }
    @file_put_contents(swapAccessFile(), json_encode(['ok' => $ok, 'checked' => time(), 'reason' => $reason], JSON_UNESCAPED_SLASHES), LOCK_EX);
    if ($ok === null || $ok === $was) {
        return;
    }
    auditLog($ok ? 'SWAP_ACCESS_OPEN' : 'SWAP_ACCESS_CLOSED', ['reason' => $reason]);
    if ($ok && $was === false) {
        try {
            sendTelegramAlert("✅ <b>Swaps are open</b>\n\nSwitch now accepts swaps on our access key, so the Swap tab is live for customers.");
        } catch (Throwable $e) {
        }
    }
}

/** Switch refusing swaps to our key itself, as opposed to this pair or amount. */
function swapIsAccessRefusal(Throwable $e): bool
{
    $msg = strtolower($e->getMessage());
    return str_contains($msg, 'not enabled for swap')
        || (in_array((int) $e->getCode(), [401, 403], true) && str_contains($msg, 'access'));
}

/** Customers can swap: the admin offers swaps and Switch hasn't refused our key. */
function swapsLive(): bool
{
    return swapsEnabled() && swapAccess()['ok'] !== false;
}

/** The admin offers swaps but Switch hasn't opened them to our key yet. */
function swapsComingSoon(): bool
{
    return swapsEnabled() && swapAccess()['ok'] === false;
}

/** Asks Switch for a small quote to learn whether our key may swap yet. Returns what we now know. */
function swapCheckAccess(): ?bool
{
    try {
        switchApi()->swapQuote('base:usdc', 'solana:usdc', 100);
        swapRecordAccess(true);
        return true;
    } catch (Throwable $e) {
        if (swapIsAccessRefusal($e)) {
            swapRecordAccess(false, $e->getMessage());
            return false;
        }
        $code = (int) $e->getCode();
        if ($code >= 400 && $code < 500) {
            swapRecordAccess(true); // Switch looked at the swap itself, so the key is allowed
            return true;
        }
        // Switch busy or unreachable: no news. Keep what we knew and try again later.
        $a = swapAccess();
        swapRecordAccess($a['ok'], $a['reason']);
        return $a['ok'];
    }
}

// ─── Which pairs Switch will actually swap ───
// Switch's docs list every coin here as swappable, but it refuses some pairs (in December 2026: anything
// from USDT on TRON, Base USDC to Solana USDC, BNB USDT to TRON USDT). The cron asks Switch to price each
// pair now and then, and customers are only offered pairs that priced. Customers' own quotes update it too.
// A pair nobody has asked about yet is offered, so nothing disappears before it has been checked.

const SWAP_PAIR_PROBE_AMOUNT = 100.0;
const SWAP_PAIR_OK_RECHECK = 6 * 3600;  // a working pair is asked about again every 6 hours
const SWAP_PAIR_BAD_RECHECK = 2 * 3600; // a refused one every 2 hours, so it comes back soon after Switch fixes it
// The pair the form opens on: the first of these that works.
const SWAP_DEFAULT_PAIRS = [
    ['tron:usdt', 'base:usdc'], ['tron:usdt', 'solana:usdc'], ['bsc:usdt', 'base:usdc'], ['bsc:usdt', 'solana:usdc'],
    ['solana:usdt', 'solana:usdc'], ['ethereum:usdc', 'base:usdc'], ['polygon:usdc', 'base:usdc'],
];

function swapPairsFile(): string
{
    return BASE_PATH . '/data/swap_pairs.json';
}

function swapPairKey(string $from, string $to): string
{
    return $from . '>' . $to;
}

/** What Switch last said about each pair: "from>to" => {ok, checked, reason, fails}. */
function swapPairsState(): array
{
    $d = is_file(swapPairsFile()) ? json_decode((string) @file_get_contents(swapPairsFile()), true) : null;
    return is_array($d) ? $d : [];
}

/** How a quote went: ok, no (Switch won't swap this pair), error (Switch failed) or unknown (no answer: tells us nothing). */
function swapQuoteOutcome(?Throwable $e, ?array $reply = null): string
{
    if ($e === null) {
        return swapQuoteDestination(is_array($reply['data'] ?? null) ? $reply['data'] : []) > 0 ? 'ok' : 'no';
    }
    $code = (int) $e->getCode();
    if ($code === 0 || $code === 429) {
        return 'unknown';
    }
    return $code >= 500 ? 'error' : 'no';
}

/** Saves how a quote for this pair went. One Switch hiccup doesn't hide a pair that was working; a second in a row does. */
function swapRecordPair(string $from, string $to, string $outcome, string $reason = ''): void
{
    if ($outcome === 'unknown' || !isset(SWAP_ASSETS[$from]) || !isset(SWAP_ASSETS[$to])) {
        return;
    }
    $fp = @fopen(swapPairsFile(), 'c+');
    if (!$fp) {
        return;
    }
    flock($fp, LOCK_EX);
    $all = json_decode((string) stream_get_contents($fp), true);
    $all = is_array($all) ? $all : [];
    $key = swapPairKey($from, $to);
    $was = $all[$key] ?? null;
    $fails = $outcome === 'ok' ? 0 : (int) ($was['fails'] ?? 0) + 1;
    $ok = $outcome === 'ok' || ($outcome === 'error' && ($was['ok'] ?? false) === true && $fails < 2);
    $all[$key] = ['ok' => $ok, 'checked' => time(), 'reason' => $ok ? '' : substr($reason !== '' ? $reason : 'no price in the reply', 0, 300), 'fails' => $fails];
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string) json_encode($all, JSON_UNESCAPED_SLASHES));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    if ($was !== null && (bool) $was['ok'] !== $ok) {
        auditLog($ok ? 'SWAP_PAIR_WORKS' : 'SWAP_PAIR_REFUSED', ['pair' => swapAssetLabel($from) . ' → ' . swapAssetLabel($to), 'reason' => $ok ? null : $reason]);
    }
}

/** Every pair we could offer (we need a fee wallet on the sending chain), as [from, to]. */
function swapAllPairs(): array
{
    $pairs = [];
    foreach (array_keys(SWAP_ASSETS) as $from) {
        if (refundAddressForAsset($from) === '') {
            continue;
        }
        foreach (array_keys(SWAP_ASSETS) as $to) {
            if ($to !== $from) {
                $pairs[] = [$from, $to];
            }
        }
    }
    return $pairs;
}

/** The pairs customers are offered: from => [to, ...]. A pair drops out once Switch has refused to price it. */
function swapRoutes(?array $state = null): array
{
    $state ??= swapPairsState();
    $routes = [];
    foreach (swapAllPairs() as [$from, $to]) {
        $p = $state[swapPairKey($from, $to)] ?? null;
        if ($p === null || !empty($p['ok'])) {
            $routes[$from][] = $to;
        }
    }
    return $routes;
}

/** The pair the swap form opens on: a well-known pair Switch has priced, else any offered one. */
function swapDefaultPair(array $routes, ?array $state = null): ?array
{
    $state ??= swapPairsState();
    $offered = static fn (array $p) => in_array($p[1], $routes[$p[0]] ?? [], true);
    foreach (SWAP_DEFAULT_PAIRS as $p) {
        if ($offered($p) && !empty($state[swapPairKey($p[0], $p[1])]['ok'])) {
            return ['from' => $p[0], 'to' => $p[1]];
        }
    }
    foreach (SWAP_DEFAULT_PAIRS as $p) {
        if ($offered($p)) {
            return ['from' => $p[0], 'to' => $p[1]];
        }
    }
    foreach ($routes as $from => $tos) {
        return ['from' => $from, 'to' => $tos[0]];
    }
    return null;
}

/** Cron: asks Switch to price the pairs that are due a check, a few per run. Returns how many it asked about. */
function swapProbePairs(int $limit = 8, int $pauseMs = 200): int
{
    if (!swapsEnabled() || swapAccess()['ok'] === false) {
        return 0;
    }
    $state = swapPairsState();
    $now = time();
    $due = [];
    foreach (swapAllPairs() as [$from, $to]) {
        $p = $state[swapPairKey($from, $to)] ?? null;
        $age = $p ? $now - (int) $p['checked'] : PHP_INT_MAX;
        if ($p === null || $age >= (!empty($p['ok']) ? SWAP_PAIR_OK_RECHECK : SWAP_PAIR_BAD_RECHECK)) {
            $due[] = [$age, $from, $to];
        }
    }
    usort($due, static fn ($a, $b) => $b[0] <=> $a[0]); // never asked first, then the longest ago
    $asked = 0;
    foreach (array_slice($due, 0, max(0, $limit)) as [, $from, $to]) {
        $asked++;
        try {
            swapRecordPair($from, $to, swapQuoteOutcome(null, switchApi()->swapQuote($from, $to, SWAP_PAIR_PROBE_AMOUNT)));
        } catch (Throwable $e) {
            if (swapIsAccessRefusal($e)) {
                swapRecordAccess(false, $e->getMessage());
                break;
            }
            $outcome = swapQuoteOutcome($e);
            if ($outcome === 'unknown') {
                break; // Switch isn't answering: try again next run
            }
            swapRecordPair($from, $to, $outcome, $e->getMessage());
        }
        usleep(max(0, $pauseMs) * 1000);
    }
    return $asked;
}

/** For the admin's Swaps page: how many pairs work, and the ones Switch refuses, with its reason. */
function swapPairsForAdmin(): array
{
    $state = swapPairsState();
    $out = ['working' => 0, 'refused' => [], 'unchecked' => 0, 'total' => 0];
    foreach (swapAllPairs() as [$from, $to]) {
        $out['total']++;
        $p = $state[swapPairKey($from, $to)] ?? null;
        if ($p === null) {
            $out['unchecked']++;
        } elseif (!empty($p['ok'])) {
            $out['working']++;
        } else {
            $out['refused'][] = ['from' => swapAssetLabel($from), 'to' => swapAssetLabel($to), 'reason' => (string) ($p['reason'] ?? ''),
                'checked_at' => gmdate('c', (int) $p['checked'])];
        }
    }
    return $out;
}

/** For the admin's Swaps page. state: open, closed (customers see "coming soon") or unknown (not asked yet). */
function swapAccessForAdmin(): array
{
    $a = swapAccess();
    return [
        'state' => $a['ok'] === true ? 'open' : ($a['ok'] === false ? 'closed' : 'unknown'),
        'checked_at' => $a['checked'] ? gmdate('c', $a['checked']) : null,
        'reason' => $a['reason'],
        'recheck_minutes' => intdiv(SWAP_ACCESS_RECHECK_SECONDS, 60),
    ];
}

/** What the customer's page gets when swaps aren't open yet. */
function swapComingSoonResponse(): never
{
    jsonResponse(errorResponse('Swaps are coming soon.', 403) + ['coming_soon' => true], 403);
}

/** [min, max] in dollars (stablecoins are ~$1). Max follows the admin's crypto-to-bank maximum unless set. */
function swapLimits(): array
{
    $s = loadSettings();
    $min = (float) ($s['swap_min_usd'] ?? SWAP_DEFAULT_MIN_USD);
    $max = (float) ($s['swap_max_usd'] ?? ($s['sell_max_limit'] ?? 10000));
    return [$min > 0 ? $min : SWAP_DEFAULT_MIN_USD, $max > 0 ? $max : 10000.0];
}

function swapAssetLabel(string $code): string
{
    $a = SWAP_ASSETS[$code] ?? null;
    return $a ? "{$a['symbol']} on {$a['network']}" : strtoupper($code);
}

function swapNow(): string
{
    return gmdate('Y-m-d H:i:s');
}

/** Checks a swap request's coins and amount. Ends the request with a plain message when something's wrong. */
function swapValidatePair(string $from, string $to, float $amount): void
{
    if (!isset(SWAP_ASSETS[$from]) || !isset(SWAP_ASSETS[$to])) {
        jsonResponse(errorResponse('Choose the coins to swap.'), 400);
    }
    if ($from === $to) {
        jsonResponse(errorResponse('Choose two different coins or networks.'), 400);
    }
    if (refundAddressForAsset($from) === '') {
        // No fee wallet of ours on that chain: we couldn't take the fee or receive a refund there.
        jsonResponse(errorResponse(swapAssetLabel($from) . " can't be swapped right now."), 400);
    }
    [$min, $max] = swapLimits();
    if (!is_finite($amount) || $amount <= 0) {
        jsonResponse(errorResponse('Enter an amount.'), 400);
    }
    if ($amount < $min) {
        jsonResponse(errorResponse('The minimum swap is ' . rtrim(rtrim(number_format($min, 2), '0'), '.') . ' ' . SWAP_ASSETS[$from]['symbol'] . '.'), 400);
    }
    if ($amount > $max) {
        jsonResponse(errorResponse('The maximum swap is ' . number_format($max) . ' ' . SWAP_ASSETS[$from]['symbol'] . '.'), 400);
    }
}

/** What the customer gets, before network costs: Switch's quote is before our fee. */
function swapReceiveAfterFee(float $destination, float $feePercent): float
{
    $factor = $feePercent > 0 && $feePercent < 100 ? 1 - $feePercent / 100 : 1;
    return round($destination * $factor, 6);
}

/** The amount out of a swap quote. Switch's reference puts it at destination.amount; its guide's examples vary. */
function swapQuoteDestination(array $q): float
{
    foreach ([$q['destination']['amount'] ?? null, $q['destination_amount'] ?? null, $q['amount_out'] ?? null] as $v) {
        if (is_numeric($v) && (float) $v > 0) {
            return (float) $v;
        }
    }
    return 0.0;
}

/** What to tell the customer when Switch won't price a swap. Its own wording stays in the audit log. */
function swapQuoteProblem(Throwable $e): string
{
    $msg = strtolower($e->getMessage());
    $code = (int) $e->getCode();
    if ($code === 400 || $code === 422) {
        if (str_contains($msg, 'amount') && (str_contains($msg, 'minimum') || str_contains($msg, 'greater') || str_contains($msg, 'least') || str_contains($msg, 'low'))) {
            return 'That amount is too small for this pair. Try a larger amount.';
        }
        if (str_contains($msg, 'corridor') || str_contains($msg, 'support') || str_contains($msg, 'pair') || str_contains($msg, 'route')) {
            return "This pair can't be swapped right now. Try another coin or network.";
        }
    }
    return "We couldn't price this swap right now. Try another pair or try again shortly.";
}

/** The customer-facing view of a swap (no email or IP). */
function swapPublic(array $s): array
{
    $meta = is_array($s['meta'] ?? null) ? $s['meta'] : (json_decode((string) ($s['meta'] ?? ''), true) ?: []);
    return [
        'reference' => $s['reference'],
        'status' => $s['status'],
        'from' => ['code' => $s['from_asset']] + (SWAP_ASSETS[$s['from_asset']] ?? []),
        'to' => ['code' => $s['to_asset']] + (SWAP_ASSETS[$s['to_asset']] ?? []),
        'amount' => (float) $s['amount'],
        'receive_amount' => $s['destination_amount'] !== null ? (float) $s['destination_amount'] : null,
        'deposit_address' => $s['deposit_address'],
        'wallet_address' => $s['wallet_address'],
        'hash' => $s['hash'],
        'explorer_url' => $s['explorer_url'],
        'expires_at' => !empty($s['created_at']) ? gmdate('c', (strtotime((string) $s['created_at'] . ' UTC') ?: time()) + 1800) : null,
        'notes' => array_values(array_filter((array) ($meta['deposit']['note'] ?? []), 'is_string')),
        'created_at' => $s['created_at'],
    ];
}

function swapByReference(string $reference): ?array
{
    ensureSwapSchema();
    return Database::selectOne('SELECT * FROM `swaps` WHERE `reference` = :r', ['r' => $reference]);
}

/** Saves what Switch says about a swap. Returns the updated row. Never moves a finished swap backwards except to say it was paid. */
function swapApplyStatus(array $s, array $d): array
{
    $status = strtoupper(trim((string) ($d['status'] ?? '')));
    if ($status === 'SUCCESS' || $status === 'SUCCESSFUL') {
        $status = 'COMPLETED';
    }
    $was = (string) $s['status'];
    if ($status === '' || (in_array($was, SWAP_FINAL_STATUSES, true) && $was !== 'REVERSED' && $status !== 'COMPLETED')) {
        $status = $was;
    }
    $dest = $d['destination']['amount'] ?? null;
    $feeDev = $d['developer_fee']['amount'] ?? ($d['fee']['developer'] ?? null);
    $meta = $d['meta'] ?? [];
    $hash = $meta['hash'] ?? ($d['hash'] ?? null);
    $explorer = $meta['explorer_url'] ?? ($d['explorer_url'] ?? null);
    $old = json_decode((string) ($s['meta'] ?? ''), true) ?: [];
    Database::execute(
        'UPDATE `swaps` SET `status` = :st, `destination_amount` = COALESCE(:dest, `destination_amount`), `fee_developer` = COALESCE(:fee, `fee_developer`),
            `rate` = COALESCE(:rate, `rate`), `hash` = COALESCE(:hash, `hash`), `explorer_url` = COALESCE(:ex, `explorer_url`), `meta` = :meta,
            `checked_at` = :now, `updated_at` = :now2 WHERE `id` = :id',
        [
            'st' => $status,
            'dest' => is_numeric($dest) && (float) $dest > 0 ? (float) $dest : null,
            'fee' => is_numeric($feeDev) ? (float) $feeDev : null,
            'rate' => is_numeric($d['rate'] ?? null) ? (float) $d['rate'] : null,
            'hash' => $hash ? (string) $hash : null,
            'ex' => $explorer ? (string) $explorer : null,
            'meta' => json_encode(array_merge($old, ['last_status' => $d]), JSON_UNESCAPED_SLASHES),
            'now' => swapNow(),
            'now2' => swapNow(),
            'id' => $s['id'],
        ]
    );
    $new = Database::selectOne('SELECT * FROM `swaps` WHERE `id` = :id', ['id' => $s['id']]) ?: $s;
    if ($status !== $was) {
        swapStatusChanged($new, $was);
    }
    return $new;
}

/** Asks Switch for a swap's latest status and saves it. Unpaid swaps past their window expire here. */
function swapRefresh(array $s, int $timeout = 6): array
{
    if (in_array($s['status'], SWAP_FINAL_STATUSES, true) && $s['status'] !== 'REVERSED') {
        return $s;
    }
    try {
        $res = switchApi()->getPaymentStatus((string) $s['reference'], $timeout);
        $d = $res['data'] ?? [];
        if (!empty($d['status'])) {
            $s = swapApplyStatus($s, $d);
        } else {
            Database::execute('UPDATE `swaps` SET `checked_at` = :now WHERE `id` = :id', ['now' => swapNow(), 'id' => $s['id']]);
        }
    } catch (Throwable $e) {
        error_log('[Swap] status check failed for ' . $s['reference'] . ': ' . $e->getMessage());
    }
    $age = time() - (strtotime((string) $s['created_at'] . ' UTC') ?: time());
    if (in_array($s['status'], ['AWAITING_DEPOSIT', 'STARTING'], true) && $age > SWAP_UNPAID_EXPIRY_SECONDS) {
        Database::execute("UPDATE `swaps` SET `status` = 'EXPIRED', `updated_at` = :now WHERE `id` = :id", ['now' => swapNow(), 'id' => $s['id']]);
        $s['status'] = 'EXPIRED';
    }
    return $s;
}

/** Emails and alerts when a swap moves on. */
function swapStatusChanged(array $s, string $was): void
{
    $status = (string) $s['status'];
    $flow = rtrim(rtrim(number_format((float) $s['amount'], 6, '.', ''), '0'), '.') . ' ' . swapAssetLabel((string) $s['from_asset'])
        . ' → ' . swapAssetLabel((string) $s['to_asset']);
    if ($status === 'COMPLETED') {
        if (empty($s['receipt_sent_at']) && sendSwapEmail($s, 'completed')) {
            Database::execute('UPDATE `swaps` SET `receipt_sent_at` = :now WHERE `id` = :id', ['now' => swapNow(), 'id' => $s['id']]);
        }
        try {
            sendTelegramAlert("🔁 <b>Velcro Swap Completed!</b>\n\n💵 <b>Swap:</b> " . htmlspecialchars($flow)
                . (!empty($s['fee_developer']) ? "\n💰 <b>Platform Fee:</b> " . number_format((float) $s['fee_developer'], 4) : '')
                . "\n👤 <b>User:</b> " . htmlspecialchars((string) $s['email']) . "\n🆔 <b>Ref:</b> <code>" . htmlspecialchars((string) $s['reference']) . '</code>');
        } catch (Throwable $e) {
        }
    }
    if (in_array($status, ATTENTION_STATUSES, true) || ($status === 'FAILED' && $was !== 'STARTING')) {
        auditLog('SWAP_NEEDS_ATTENTION', ['reference' => $s['reference'], 'status' => $status, 'email' => $s['email']]);
        try {
            sendTelegramAlert('⚠️ <b>Swap ' . strtolower($status) . "</b>\n\n" . htmlspecialchars($flow)
                . "\nOur fee wallet on the sending chain is the refund address. Check the admin's Swaps page.\n👤 <b>User:</b> "
                . htmlspecialchars((string) $s['email']) . "\n🆔 <b>Ref:</b> <code>" . htmlspecialchars((string) $s['reference']) . '</code>');
        } catch (Throwable $e) {
        }
    }
}

/** "started" (where to send) or "completed" (it's in your wallet). */
function sendSwapEmail(array $s, string $kind): bool
{
    $email = strtolower(trim((string) $s['email']));
    if (!isValidEmail($email) || !function_exists('renderEmail')) {
        return false;
    }
    $from = SWAP_ASSETS[$s['from_asset']] ?? ['symbol' => '', 'network' => ''];
    $to = SWAP_ASSETS[$s['to_asset']] ?? ['symbol' => '', 'network' => ''];
    $amt = static fn ($v) => rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');
    $rows = [
        ['You send', $amt($s['amount']) . " {$from['symbol']} on {$from['network']}"],
        ['You get', ($s['destination_amount'] !== null ? $amt($s['destination_amount']) . ' ' : '') . "{$to['symbol']} on {$to['network']}"],
        ['To wallet', (string) $s['wallet_address'], true],
        ['Reference', (string) $s['reference'], true],
    ];
    if ($kind === 'started') {
        array_splice($rows, 2, 0, [['Send to', (string) $s['deposit_address'], true]]);
        $subject = "Send {$amt($s['amount'])} {$from['symbol']} to complete your swap";
        $o = [
            'preheader' => "Send {$from['symbol']} on {$from['network']} only, within 30 minutes.",
            'eyebrow' => 'Swap started',
            'title' => 'Send your ' . $from['symbol'] . ' to finish the swap',
            'intro' => "Send exactly {$amt($s['amount'])} {$from['symbol']} on the {$from['network']} network to the address below within 30 minutes. "
                . 'Sending another coin or network can lose your money.',
        ];
    } else {
        $subject = "Your swap is complete: {$to['symbol']} sent";
        $o = [
            'preheader' => "Your {$to['symbol']} is on its way to your wallet.",
            'eyebrow' => 'Swap complete',
            'title' => "Your {$to['symbol']} has been sent",
            'intro' => "We've sent your {$to['symbol']} on {$to['network']} to your wallet.",
        ];
        if (!empty($s['explorer_url'])) {
            $o['cta'] = ['View on explorer', (string) $s['explorer_url']];
        }
    }
    try {
        [$html, $text] = renderEmail($o + ['title' => '', 'rows' => $rows]);
        return sendEmailTo($email, $subject, $html, $text);
    } catch (Throwable $e) {
        error_log('[Swap] email failed for ' . $s['reference'] . ': ' . $e->getMessage());
        return false;
    }
}

/** Cron: checks swaps that aren't finished (last 3 days), in case a status update never arrived. */
function swapPollOpen(int $limit = 50): int
{
    $access = swapAccess();
    if (swapsEnabled() && $access['ok'] === false && time() - $access['checked'] >= SWAP_ACCESS_RECHECK_SECONDS) {
        swapCheckAccess();
    }
    try {
        ensureSwapSchema();
        $since = gmdate('Y-m-d H:i:s', time() - 72 * 3600);
        $rows = Database::safeSelect(
            "SELECT * FROM `swaps` WHERE `status` IN ('STARTING', 'AWAITING_DEPOSIT', 'PROCESSING', 'SCHEDULED', 'BLOCKED') AND `created_at` >= :since ORDER BY `id` DESC LIMIT " . max(1, $limit),
            ['since' => $since],
            []
        );
    } catch (Throwable $e) {
        return 0;
    }
    foreach ($rows as $s) {
        if ($s['status'] === 'STARTING') {
            continue; // the request that made it is still talking to Switch, or failed before Switch knew of it
        }
        swapRefresh($s);
        usleep(300000);
    }
    return count($rows);
}

function registerSwapRoutes(Router $router): void
{
    $router->get('/api/swap/config', function () {
        [$min, $max] = swapLimits();
        $state = swapPairsState();
        $routes = swapRoutes($state);
        $live = swapsLive() && $routes !== []; // every pair refused: swaps are "coming soon" until one works again
        jsonResponse(successResponse([
            'enabled' => $live,
            'coming_soon' => swapsComingSoon() || (swapsLive() && !$live),
            'routes' => $routes, // the pairs on offer: from => [to, ...]
            'default' => swapDefaultPair($routes, $state),
            'min' => $min,
            'max' => $max,
            'fee_percent' => getPlatformFee(),
            'assets' => array_values(array_map(
                static fn ($code, $a) => ['code' => $code, 'symbol' => $a['symbol'], 'network' => $a['network']],
                array_keys(SWAP_ASSETS),
                SWAP_ASSETS
            )),
        ]));
    });

    $router->post('/api/swap/quote', function () {
        if (!swapsLive()) {
            swapComingSoonResponse();
        }
        if (!rateLimitCheck('swap_quote_' . clientIp(), 60, 300)) {
            jsonResponse(errorResponse('Too many requests. Wait a minute and try again.', 429), 429);
        }
        $b = getJsonBody();
        $from = strtolower(trim((string) body($b, 'from_asset', '')));
        $to = strtolower(trim((string) body($b, 'to_asset', '')));
        $amount = (float) body($b, 'amount', 0);
        swapValidatePair($from, $to, $amount);
        try {
            $reply = switchApi()->swapQuote($from, $to, $amount);
        } catch (Throwable $e) {
            auditLog('SWAP_QUOTE_FAILED', ['from' => $from, 'to' => $to, 'amount' => $amount, 'http' => $e->getCode(), 'error' => $e->getMessage()]);
            if (swapIsAccessRefusal($e)) {
                swapRecordAccess(false, $e->getMessage());
                swapComingSoonResponse();
            }
            swapRecordPair($from, $to, swapQuoteOutcome($e), $e->getMessage());
            jsonResponse(errorResponse(swapQuoteProblem($e), 502), 502);
        }
        swapRecordAccess(true);
        $q = is_array($reply['data'] ?? null) ? $reply['data'] : [];
        $dest = swapQuoteDestination($q);
        swapRecordPair($from, $to, $dest > 0 ? 'ok' : 'no');
        if ($dest <= 0) {
            // Switch answered but without a price we can read: keep its reply so the admin can see why.
            auditLog('SWAP_QUOTE_FAILED', ['from' => $from, 'to' => $to, 'amount' => $amount, 'error' => 'no destination amount in reply',
                'reply' => substr((string) json_encode($reply, JSON_UNESCAPED_SLASHES), 0, 1500)]);
            jsonResponse(errorResponse("We couldn't price this swap right now. Try another pair or try again shortly.", 502), 502);
        }
        $fee = getPlatformFee();
        $receive = swapReceiveAfterFee($dest, $fee);
        jsonResponse(successResponse([
            'send' => $amount,
            'receive' => $receive,
            'rate' => $amount > 0 ? round($receive / $amount, 6) : null,
            'fee_percent' => $fee,
            'expires_at' => $q['expiry'] ?? null,
        ]));
    });

    $router->post('/api/swap/initiate', function () {
        if (!swapsLive()) {
            swapComingSoonResponse();
        }
        $ip = clientIp();
        if (!rateLimitCheck('swap_start_' . $ip, 10, 3600)) {
            jsonResponse(errorResponse('Too many swaps started. Try again in an hour.', 429), 429);
        }
        $b = getJsonBody();
        $from = strtolower(trim((string) body($b, 'from_asset', '')));
        $to = strtolower(trim((string) body($b, 'to_asset', '')));
        $amount = round((float) body($b, 'amount', 0), 6);
        $wallet = trim((string) body($b, 'wallet_address', ''));
        $email = strtolower(trim((string) body($b, 'email', '')));

        if (($problem = isSuspiciousEmail($email)) !== null) {
            jsonResponse(errorResponse($problem), 400);
        }
        swapValidatePair($from, $to, $amount);
        $toFamily = chainFamily($to);
        if (!isAddressForFamily($wallet, $toFamily)) {
            jsonResponse(errorResponse('Enter your ' . SWAP_ASSETS[$to]['network'] . ' wallet address to receive ' . SWAP_ASSETS[$to]['symbol'] . '.'), 400);
        }
        if (in_array(strtolower($wallet), array_map('strtolower', [DEVELOPER_RECIPIENT, DEVELOPER_RECIPIENT_EVM, DEVELOPER_RECIPIENT_SVM, DEVELOPER_RECIPIENT_TRON]), true)) {
            jsonResponse(errorResponse('Enter your own wallet address.'), 400);
        }
        screenNewOrder($email, $wallet); // Velcro emails, blocklists, too many unpaid orders
        ensureSwapSchema();
        $open = Database::safeSelect(
            "SELECT COUNT(*) AS n FROM `swaps` WHERE LOWER(`email`) = :e AND `status` IN ('STARTING', 'AWAITING_DEPOSIT') AND `created_at` >= :since",
            ['e' => $email, 'since' => gmdate('Y-m-d H:i:s', time() - 3 * 3600)],
            []
        );
        if ((int) ($open[0]['n'] ?? 0) >= SWAP_MAX_OPEN) {
            auditLog('ORDER_BLOCKED', ['reason' => 'too_many_unpaid_swaps', 'email' => $email]);
            jsonResponse(errorResponse('You already have ' . SWAP_MAX_OPEN . ' unpaid swaps. Pay one, or wait for them to expire, before starting another.'), 429);
        }

        $reference = generateUuid();
        $fee = getPlatformFee();
        $feeWallet = refundAddressForAsset($from); // our wallet on the sending chain: fee and refunds
        $now = swapNow();
        Database::execute(
            'INSERT INTO `swaps` (`reference`, `status`, `email`, `from_asset`, `to_asset`, `amount`, `fee_percent`, `wallet_address`, `refund_address`, `ip`, `created_at`, `updated_at`)
             VALUES (:r, :st, :e, :f, :t, :a, :fee, :w, :rf, :ip, :c, :u)',
            ['r' => $reference, 'st' => 'STARTING', 'e' => $email, 'f' => $from, 't' => $to, 'a' => $amount, 'fee' => $fee, 'w' => $wallet, 'rf' => $feeWallet, 'ip' => $ip, 'c' => $now, 'u' => $now]
        );
        try {
            $res = switchApi()->initiateSwap([
                'amount' => $amount,
                'from_asset' => $from,
                'to_asset' => $to,
                'wallet_address' => $wallet,
                'reference' => $reference,
                'callback_url' => CALLBACK_URL !== '' ? CALLBACK_URL . '/webhook/switch/swap' : null,
                'developer_fee' => $fee > 0 ? $fee : null,
                'developer_recipient' => $fee > 0 ? $feeWallet : null,
                'refund_address' => $feeWallet,
            ]);
        } catch (Throwable $e) {
            Database::execute("UPDATE `swaps` SET `status` = 'FAILED', `meta` = :m, `updated_at` = :u WHERE `reference` = :r",
                ['m' => json_encode(['start_error' => $e->getMessage()]), 'u' => swapNow(), 'r' => $reference]);
            auditLog('SWAP_START_FAILED', ['from' => $from, 'to' => $to, 'amount' => $amount, 'error' => $e->getMessage()]);
            if (swapIsAccessRefusal($e)) {
                swapRecordAccess(false, $e->getMessage());
                swapComingSoonResponse();
            }
            jsonResponse(errorResponse("We couldn't start this swap. Try another pair, or try again shortly.", 502), 502);
        }
        $d = $res['data'] ?? [];
        $address = trim((string) ($d['deposit']['address'] ?? ''));
        if ($address === '') {
            Database::execute("UPDATE `swaps` SET `status` = 'FAILED', `meta` = :m, `updated_at` = :u WHERE `reference` = :r",
                ['m' => json_encode(['start_reply' => $d]), 'u' => swapNow(), 'r' => $reference]);
            auditLog('SWAP_START_FAILED', ['from' => $from, 'to' => $to, 'amount' => $amount, 'error' => 'no deposit address']);
            jsonResponse(errorResponse("We couldn't start this swap. Try again shortly.", 502), 502);
        }
        $depositAmount = is_numeric($d['deposit']['amount'] ?? null) && (float) $d['deposit']['amount'] > 0 ? (float) $d['deposit']['amount'] : $amount;
        $dest = swapQuoteDestination($d);
        Database::execute(
            "UPDATE `swaps` SET `status` = 'AWAITING_DEPOSIT', `deposit_address` = :addr, `amount` = :a, `destination_amount` = :dest, `fee_developer` = :fd,
                `rate` = :rate, `meta` = :m, `updated_at` = :u WHERE `reference` = :r",
            [
                'addr' => $address,
                'a' => $depositAmount,
                'dest' => $dest > 0 ? $dest : null,
                'fd' => is_numeric($d['fee']['developer'] ?? null) ? (float) $d['fee']['developer'] : null,
                'rate' => is_numeric($d['rate'] ?? null) ? (float) $d['rate'] : null,
                'm' => json_encode(['deposit' => $d['deposit'] ?? [], 'fee' => $d['fee'] ?? null], JSON_UNESCAPED_SLASHES),
                'u' => swapNow(),
                'r' => $reference,
            ]
        );
        $s = swapByReference($reference);
        auditLog('SWAP_STARTED', ['reference' => $reference, 'email' => $email, 'from' => $from, 'to' => $to, 'amount' => $depositAmount]);
        sendSwapEmail($s, 'started');
        jsonResponse(successResponse(swapPublic($s)));
    });

    // The customer's swap page polls this. Asks Switch at most every 8 seconds per swap.
    $router->get('/api/swap/status', function () {
        $reference = trim((string) query('reference', ''));
        if (!preg_match('/^[0-9a-f-]{36}$/i', $reference)) {
            jsonResponse(errorResponse('reference is required'), 400);
        }
        $s = swapByReference($reference);
        if (!$s) {
            jsonResponse(errorResponse('Swap not found', 404), 404);
        }
        $checked = !empty($s['checked_at']) ? (strtotime((string) $s['checked_at'] . ' UTC') ?: 0) : 0;
        if ($s['status'] !== 'STARTING' && time() - $checked >= 8) {
            $s = swapRefresh($s, 4);
        }
        jsonResponse(successResponse(swapPublic($s)));
    });

    // Switch's status update for a swap. The payload is only a hint: the status is read back from Switch.
    $router->post('/webhook/switch/swap', function () {
        $raw = file_get_contents('php://input') ?: '';
        $key = trim(SWITCH_SERVICE_KEY !== '' ? SWITCH_SERVICE_KEY : SWITCH_WEBHOOK_SECRET);
        $sig = (string) ($_SERVER['HTTP_X_SWITCH_SIGNATURE'] ?? '');
        if ($key !== '' && $sig !== '' && !verifySwitchWebhook($raw, $sig, $key)) {
            auditLog('WEBHOOK_REJECTED', ['ip' => clientIp(), 'reason' => 'invalid_signature', 'provider' => 'switch_swap']);
            jsonResponse(['success' => false, 'error' => 'Invalid signature'], 401);
        }
        $p = json_decode($raw, true) ?: [];
        $data = is_array($p['data'] ?? null) ? $p['data'] : $p;
        $reference = (string) ($data['reference'] ?? ($p['reference'] ?? ''));
        $s = $reference !== '' ? swapByReference($reference) : null;
        if ($s) {
            swapRefresh($s, 8);
        }
        jsonResponse(['success' => true]);
    });

    // ─── Admin ───

    $router->get('/api/admin/swaps', function () {
        requireAdminAuth();
        ensureSwapSchema();
        $rows = Database::safeSelect("SELECT * FROM `swaps` WHERE `status` <> 'STARTING' OR `created_at` < :old ORDER BY `id` DESC LIMIT 500",
            ['old' => gmdate('Y-m-d H:i:s', time() - 600)], []);
        $totals = ['completed' => 0, 'volume' => 0.0, 'fees' => 0.0, 'attention' => 0];
        foreach ($rows as $r) {
            if ($r['status'] === 'COMPLETED') {
                $totals['completed']++;
                $totals['volume'] += (float) $r['amount'];
                $totals['fees'] += (float) ($r['fee_developer'] ?? 0);
            }
            if (in_array($r['status'], ATTENTION_STATUSES, true)) {
                $totals['attention']++;
            }
        }
        [$min, $max] = swapLimits();
        jsonResponse([
            'success' => true,
            'enabled' => swapsEnabled(),
            'switch_access' => swapAccessForAdmin(),
            'pairs' => swapPairsForAdmin(),
            'min' => $min,
            'max' => $max,
            'fee_percent' => getPlatformFee(),
            'fee_wallets' => ['evm' => refundAddressForAsset('base:usdc'), 'svm' => refundAddressForAsset('solana:usdc'), 'tron' => refundAddressForAsset('tron:usdt')],
            'totals' => ['completed' => $totals['completed'], 'volume' => round($totals['volume'], 2), 'fees' => round($totals['fees'], 4), 'attention' => $totals['attention']],
            'swaps' => array_map(static fn ($r) => swapPublic($r) + [
                'email' => $r['email'],
                'fee_developer' => $r['fee_developer'] !== null ? (float) $r['fee_developer'] : null,
                'refund_address' => $r['refund_address'],
                'from_label' => swapAssetLabel((string) $r['from_asset']),
                'to_label' => swapAssetLabel((string) $r['to_asset']),
            ], $rows),
        ]);
    });

    $router->post('/api/admin/swaps/settings', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $settings = loadSettings();
        $settings['swap_enabled'] = (bool) body($b, 'enabled', false);
        foreach (['min' => 'swap_min_usd', 'max' => 'swap_max_usd'] as $field => $key) {
            $v = body($b, $field);
            if ($v !== null && $v !== '') {
                if (!is_numeric($v) || (float) $v <= 0) {
                    jsonResponse(['success' => false, 'error' => 'Limits must be amounts above zero.'], 400);
                }
                $settings[$key] = (float) $v;
            }
        }
        if ((float) ($settings['swap_min_usd'] ?? SWAP_DEFAULT_MIN_USD) > (float) ($settings['swap_max_usd'] ?? PHP_FLOAT_MAX)) {
            jsonResponse(['success' => false, 'error' => 'The minimum must be below the maximum.'], 400);
        }
        if (!saveSettings($settings)) {
            jsonResponse(['success' => false, 'error' => 'Could not save the setting'], 500);
        }
        auditLog('SWAPS_SETTINGS', ['enabled' => $settings['swap_enabled'], 'min' => $settings['swap_min_usd'] ?? null, 'max' => $settings['swap_max_usd'] ?? null]);
        [$min, $max] = swapLimits();
        jsonResponse(['success' => true, 'enabled' => $settings['swap_enabled'], 'min' => $min, 'max' => $max]);
    });

    // "Check now": asks Switch whether our key may swap yet.
    $router->post('/api/admin/swaps/check-access', function () {
        requireAdminAuth();
        swapCheckAccess();
        jsonResponse(['success' => true, 'switch_access' => swapAccessForAdmin()]);
    });

    $router->post('/api/admin/swaps/([0-9a-fA-F-]{36})/refresh', function (string $reference) {
        requireAdminAuth();
        $s = swapByReference($reference);
        if (!$s) {
            jsonResponse(['success' => false, 'error' => 'Swap not found'], 404);
        }
        $before = $s['status'];
        $s = swapRefresh($s, 10);
        jsonResponse(['success' => true, 'previousStatus' => $before, 'status' => $s['status']]);
    });
}
