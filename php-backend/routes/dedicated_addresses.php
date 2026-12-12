<?php

declare(strict_types=1);

/**
 * Dedicated addresses: a customer with a verified email creates a permanent USDT or USDC address on
 * the network they choose, attached for good to one of their Nigerian bank accounts. Whatever arrives
 * at the address is converted and paid into that account automatically. A customer can create as many
 * as they like; a bank account has one address per coin and network, and belongs to one email.
 *
 * Off until an admin turns it on (settings: dedicated_addresses_enabled); while off, the menu shows
 * "Soon" and every customer endpoint here refuses.
 *
 * The address is a Switch static deposit address: an offramp started with `static: true` gets the same
 * address every time for the same bank account, never expires, and pays out whatever amount arrives
 * (within Switch's limits). Switch documents static addresses for Solana only, so every creation asks
 * twice and keeps the address only if both answers match. A network that hands out a different address
 * each time is hidden for everyone (settings: dedicated_unsupported_assets) until the admin retries it.
 *
 * Payments reach us as Switch webhooks for the address (routes/webhooks.php calls
 * recordDedicatedPayment); the cron also asks Switch about a few addresses each run in case a webhook
 * was missed.
 */

const DEDICATED_ASSETS = [
    'tron:usdt' => ['USDT', 'Tron'],
    'solana:usdt' => ['USDT', 'Solana'],
    'bsc:usdt' => ['USDT', 'BNB Smart Chain'],
    'ethereum:usdt' => ['USDT', 'Ethereum'],
    'polygon:usdt' => ['USDT', 'Polygon'],
    'arbitrum:usdt' => ['USDT', 'Arbitrum'],
    'solana:usdc' => ['USDC', 'Solana'],
    'base:usdc' => ['USDC', 'Base'],
    'ethereum:usdc' => ['USDC', 'Ethereum'],
    'polygon:usdc' => ['USDC', 'Polygon'],
    'arbitrum:usdc' => ['USDC', 'Arbitrum'],
    'bsc:usdc' => ['USDC', 'BNB Smart Chain'],
];
const DEDICATED_MAX_PER_EMAIL = 100; // a ceiling against abuse, not a product limit
// Switch needs an amount to create the address. Senders can send any amount; Switch pays out what arrives.
const DEDICATED_SETUP_USD = 10;
const DEDICATED_FAILED_STATUSES = ['FAILED', 'REVERSED', 'BLOCKED'];

function ensureDedicatedSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.dedicated_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    $pdo = Database::pdo();
    $pdo->exec("CREATE TABLE IF NOT EXISTS `dedicated_addresses` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `email` VARCHAR(255) NOT NULL,
        `label` VARCHAR(40) DEFAULT NULL,
        `asset` VARCHAR(40) NOT NULL,
        `bank_code` VARCHAR(20) NOT NULL,
        `bank_name` VARCHAR(120) NOT NULL,
        `account_number` VARCHAR(20) NOT NULL,
        `account_name` VARCHAR(160) NOT NULL,
        `address` VARCHAR(255) NOT NULL,
        `provider_ref` VARCHAR(100) DEFAULT NULL,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        UNIQUE KEY `uniq_account_asset` (`bank_code`, `account_number`, `asset`),
        KEY `idx_email` (`email`),
        KEY `idx_address` (`address`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `dedicated_address_payments` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `address_id` BIGINT UNSIGNED NOT NULL,
        `switch_reference` VARCHAR(100) NOT NULL,
        `tx_hash` VARCHAR(160) NOT NULL DEFAULT '',
        `status` VARCHAR(20) NOT NULL,
        `asset` VARCHAR(40) DEFAULT NULL,
        `amount` DECIMAL(24,8) DEFAULT NULL,
        `amount_usd` DECIMAL(18,2) DEFAULT NULL,
        `fiat_amount` DECIMAL(20,2) DEFAULT NULL,
        `fiat_currency` VARCHAR(10) DEFAULT NULL,
        `rate` DECIMAL(20,6) DEFAULT NULL,
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        UNIQUE KEY `uniq_payment` (`switch_reference`, `tx_hash`),
        KEY `idx_address` (`address_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

function dedicatedEnabled(): bool
{
    return (bool) (loadSettings()['dedicated_addresses_enabled'] ?? false);
}

/** Ends the request while dedicated addresses are switched off in the admin. */
function requireDedicatedOn(): void
{
    if (!dedicatedEnabled()) {
        jsonResponse(errorResponse('Dedicated addresses are coming soon.', 403), 403);
    }
    ensureDedicatedSchema();
}

/** Networks found not to keep a fixed address. */
function dedicatedUnsupported(): array
{
    $list = loadSettings()['dedicated_unsupported_assets'] ?? [];
    return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
}

/** @return array<int, array{code: string, symbol: string, network: string}> */
function dedicatedAssets(): array
{
    $hidden = dedicatedUnsupported();
    $out = [];
    foreach (DEDICATED_ASSETS as $code => [$symbol, $network]) {
        if (!in_array($code, $hidden, true)) {
            $out[] = ['code' => $code, 'symbol' => $symbol, 'network' => $network];
        }
    }
    return $out;
}

function dedicatedCoin(string $asset): array
{
    if (isset(DEDICATED_ASSETS[$asset])) {
        return DEDICATED_ASSETS[$asset];
    }
    $parts = explode(':', $asset);
    return [strtoupper($parts[1] ?? $asset), ucfirst($parts[0] ?? '')];
}

function dedicatedForOwner(array $r): array
{
    [$symbol, $network] = dedicatedCoin((string) $r['asset']);
    return [
        'id' => (int) $r['id'],
        'label' => $r['label'],
        'asset' => $r['asset'],
        'symbol' => $symbol,
        'network' => $network,
        'address' => $r['address'],
        'bank_name' => $r['bank_name'],
        'bank_code' => $r['bank_code'], // for the bank's logo
        'account_last4' => substr((string) $r['account_number'], -4),
        'account_name' => $r['account_name'],
        'created_at' => $r['created_at'],
    ];
}

function dedicatedShortAddress(string $a): string
{
    return strlen($a) > 14 ? substr($a, 0, 6) . '…' . substr($a, -6) : $a;
}

/**
 * Our fee on each deposit to a dedicated address, in % (settings: dedicated_fee; 0.9 unless changed). Switch fixes it
 * when the address is created, so a change applies to new addresses only. Customers aren't shown it.
 */
function dedicatedFee(): float
{
    $fee = (float) (loadSettings()['dedicated_fee'] ?? 0.9);
    return $fee >= 0 && $fee < 10 ? $fee : 0.9;
}

/** One request to Switch for the bank account's static address. Throws with Switch's reason. */
function dedicatedRequestStatic(string $asset, string $bankCode, string $accountNumber, string $accountName): array
{
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    $reference = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    $res = switchApi()->initiateOrder([
        'direction' => 'OFFRAMP',
        'amount' => DEDICATED_SETUP_USD,
        'country' => 'NG',
        'currency' => 'NGN',
        'channel' => 'BANK',
        'asset' => $asset,
        'beneficiary' => [
            'holder_type' => 'INDIVIDUAL',
            'holder_name' => $accountName,
            'account_number' => $accountNumber,
            'bank_code' => $bankCode,
        ],
        'reference' => $reference,
        'static' => true,
        'developer_fee' => dedicatedFee(),
        // Nobody to refund when a payout fails, so the coins come back to our own wallet and the admin is alerted.
        'refund_address' => refundAddressForAsset($asset) ?: null,
    ]);
    $d = $res['data'] ?? [];
    $address = trim((string) ($d['deposit']['address'] ?? ''));
    if ($address === '') {
        throw new RuntimeException('No deposit address in the reply: ' . substr((string) json_encode($res), 0, 300));
    }
    return ['address' => $address, 'reference' => (string) ($d['reference'] ?? $reference)];
}

/**
 * Opens a payment on the address, for an address that has no reference yet. Once a static address has been
 * paid into, Switch answers a new request for the same bank account with a different address, so this is
 * not used to open "the next" payment. Returns the reference, or null (the reason is in the audit log).
 */
function dedicatedOpenPayment(array $row): ?string
{
    try {
        $p = dedicatedRequestStatic((string) $row['asset'], (string) $row['bank_code'], (string) $row['account_number'], (string) $row['account_name']);
    } catch (Throwable $e) {
        auditLog('DEDICATED_OPEN_PAYMENT_FAILED', ['address_id' => $row['id'], 'error' => $e->getMessage()]);
        return null;
    }
    if (strcasecmp($p['address'], (string) $row['address']) !== 0) {
        auditLog('DEDICATED_ADDRESS_CHANGED', ['address_id' => $row['id'], 'expected' => $row['address'], 'got' => $p['address']]);
        return null;
    }
    Database::execute('UPDATE `dedicated_addresses` SET `provider_ref` = :r WHERE `id` = :id', ['r' => $p['reference'], 'id' => $row['id']]);
    return $p['reference'];
}

/**
 * A deposit that didn't show up on its own: opens a fresh payment on the address and asks Switch to credit
 * the given transaction to it (POST /payment/confirm). What Switch then reports comes in like any payment.
 * @return array{0: int, 1: string} HTTP status and the message for the customer
 */
function dedicatedConfirmDeposit(array $row, string $input, string $by): array
{
    [, $network] = dedicatedCoin((string) $row['asset']);
    $hash = txHashFromInput($input);
    if (!isTxHashForFamily($hash, chainFamily((string) $row['asset']))) {
        return [400, "That doesn't look like a {$network} transaction. Paste the transaction hash or the explorer link from the wallet you sent from."];
    }
    if (Database::selectOne('SELECT `id` FROM `dedicated_address_payments` WHERE `tx_hash` = :h LIMIT 1', ['h' => $hash])) {
        return [200, 'We already have this payment. It shows under the address.'];
    }
    // Nothing waiting on the address means Switch already swept (and paid) it: confirming again could pay twice.
    if (function_exists('watchAddressBalance')) {
        $waiting = watchAddressBalance((string) $row['asset'], (string) $row['address']);
        if ($waiting !== null && $waiting < WATCH_MIN_AMOUNT) {
            auditLog('DEDICATED_CONFIRM_NOTHING_WAITING', ['address_id' => $row['id'], 'hash' => $hash, 'by' => $by, 'balance' => $waiting]);
            return [400, "There's nothing waiting on this address, so this payment looks like it has already been paid out. If it hasn't reached your bank, contact us with the transaction."];
        }
    }
    // Confirmed against the address's own payment: Switch credits a later deposit that way (5 Dec: the second
    // $1 to an address was paid about 12 minutes after a confirm on the first, already completed, payment).
    $ref = ((string) ($row['provider_ref'] ?? '')) ?: dedicatedOpenPayment($row);
    if ($ref === null) {
        return [502, "We couldn't check this payment right now. Try again in a few minutes."];
    }
    try {
        switchApi()->confirmPayment($ref, $hash);
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), 'DUPLICATE_REQUEST_EXISTS')) {
            auditLog('DEDICATED_CONFIRM_REFUSED', ['address_id' => $row['id'], 'hash' => $hash, 'by' => $by, 'reference' => $ref, 'error' => $e->getMessage()]);
            return [400, "We couldn't match that transaction to this address. Check it was sent to this address on {$network}, then try again or contact us."];
        }
    }
    $now = date('Y-m-d H:i:s');
    try {
        $seen = Database::safeSelect('SELECT `amount` FROM `chain_deposits` WHERE `tx_hash` = :h LIMIT 1', ['h' => $hash], []);
        Database::insert('dedicated_address_payments', [
            'address_id' => $row['id'], 'switch_reference' => $ref, 'tx_hash' => $hash, 'status' => 'PROCESSING',
            'asset' => $row['asset'], 'amount' => isset($seen[0]['amount']) ? (float) $seen[0]['amount'] : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    } catch (Throwable $e) {
        // Already recorded by a webhook that beat us here.
    }
    auditLog('DEDICATED_DEPOSIT_CONFIRMED', ['address_id' => $row['id'], 'email' => $row['email'], 'hash' => $hash, 'reference' => $ref, 'by' => $by]);
    // The confirm reply only says Switch got the request; the payment's status comes from Switch's status lookup.
    try {
        $live = switchApi()->getPaymentStatus($ref, 10)['data'] ?? null;
        if (is_array($live) && !empty($live['status'])) {
            $live['deposit'] = (is_array($live['deposit'] ?? null) ? $live['deposit'] : []) + ['address' => $row['address']];
            recordDedicatedPayment($live, true);
        }
    } catch (Throwable $e) {
        // The webhook and the cron bring the status in.
    }
    return [200, "Got it. We've asked for this payment to be credited. It's paid to your bank as soon as it's confirmed."];
}

/**
 * Records a payment to a dedicated address from Switch payment data (a webhook, or a status check).
 * Returns true when the address is a dedicated address, so the caller doesn't treat it as an order.
 * $trusted: the data came from Switch's API or a signed webhook. Anything else is only logged.
 */
function recordDedicatedPayment(array $d, bool $trusted): bool
{
    $address = trim((string) ($d['deposit']['address'] ?? ''));
    if ($address === '') {
        return false;
    }
    $asset = strtolower(trim((string) ($d['deposit']['asset'] ?? '')));
    try {
        ensureDedicatedSchema();
        // One bank account can share an address across coins on a network; the coin sent picks the row.
        $row = Database::selectOne(
            'SELECT * FROM `dedicated_addresses` WHERE `address` = :a ORDER BY CASE WHEN `asset` = :asset THEN 0 ELSE 1 END, `id` LIMIT 1',
            ['a' => $address, 'asset' => $asset]
        );
    } catch (Throwable $e) {
        error_log('[Dedicated] lookup by address failed: ' . $e->getMessage());
        return false;
    }
    if (!$row) {
        return false;
    }

    $ref = trim((string) ($d['reference'] ?? ''));
    $hash = trim((string) ($d['meta']['hash'] ?? ''));
    $status = strtoupper(trim((string) ($d['status'] ?? '')));
    if ($status === 'SUCCESS' || $status === 'SUCCESSFUL') {
        $status = 'COMPLETED';
    }
    if (!$trusted) {
        auditLog('DEDICATED_WEBHOOK_UNVERIFIED', ['address_id' => $row['id'], 'reference' => $ref, 'status' => $status]);
        return true;
    }
    if ($ref === '' || $status === '' || ($status === 'AWAITING_DEPOSIT' && $hash === '')) {
        return true; // the address being created, or nothing sent yet
    }

    $num = static fn ($v) => is_numeric($v) ? (float) $v : null;
    $fields = [
        'status' => $status,
        'asset' => $asset !== '' ? $asset : (string) $row['asset'],
        'amount' => $num($d['source']['amount'] ?? ($d['deposit']['amount'] ?? null)),
        'amount_usd' => $num($d['source']['amount_usd'] ?? null),
        'fiat_amount' => $num($d['destination']['amount'] ?? null),
        'fiat_currency' => strtoupper((string) ($d['destination']['currency'] ?? 'NGN')),
        'rate' => $num($d['rate'] ?? null),
    ];
    $now = date('Y-m-d H:i:s');

    // One deposit is one on-chain transaction: a row with this hash is this payment, whatever reference Switch
    // reports it under (a confirm's placeholder sits on the address's own reference). Without a hash, the
    // reference decides; if Switch reuses a reference for several deposits, the hash tells them apart.
    $existing = $hash !== '' ? Database::selectOne('SELECT * FROM `dedicated_address_payments` WHERE `tx_hash` = :h ORDER BY `id` LIMIT 1', ['h' => $hash]) : null;
    $existing ??= $hash !== ''
        ? Database::selectOne("SELECT * FROM `dedicated_address_payments` WHERE `switch_reference` = :r AND `tx_hash` = '' LIMIT 1", ['r' => $ref])
        : Database::selectOne('SELECT * FROM `dedicated_address_payments` WHERE `switch_reference` = :r ORDER BY `id` DESC LIMIT 1', ['r' => $ref]);

    $rank = static fn (string $s): int => ['AWAITING_DEPOSIT' => 0, 'PROCESSING' => 1, 'SCHEDULED' => 1, 'COMPLETED' => 2, 'FAILED' => 2, 'BLOCKED' => 2, 'REVERSED' => 3][$s] ?? 1;
    if ($existing) {
        $prev = (string) $existing['status'];
        if ($rank($status) < $rank($prev)) {
            $fields['status'] = $prev; // a late webhook never moves a payment backwards
        }
        $sql = 'UPDATE `dedicated_address_payments` SET `status` = :status, `asset` = :asset, `amount` = COALESCE(:amount, `amount`), `amount_usd` = COALESCE(:amount_usd, `amount_usd`),
                `fiat_amount` = COALESCE(:fiat_amount, `fiat_amount`), `fiat_currency` = :fiat_currency, `rate` = COALESCE(:rate, `rate`),
                `tx_hash` = CASE WHEN `tx_hash` = \'\' THEN :hash ELSE `tx_hash` END, `updated_at` = :t%s WHERE `id` = :id';
        $args = $fields + ['hash' => $hash, 't' => $now, 'id' => $existing['id']];
        try {
            // Take Switch's reference for it (a placeholder had the address's own).
            Database::execute(sprintf($sql, ', `switch_reference` = :ref'), $args + ['ref' => $ref]);
        } catch (Throwable $e) {
            Database::execute(sprintf($sql, ''), $args);
        }
    } else {
        $prev = '';
        try {
            Database::insert('dedicated_address_payments', [
                'address_id' => $row['id'],
                'switch_reference' => $ref,
                'tx_hash' => $hash,
                'created_at' => $now,
                'updated_at' => $now,
            ] + $fields);
        } catch (Throwable $e) {
            return true; // a retry of the same notification got here first
        }
    }

    $final = $fields['status'];
    if ($final !== $prev) {
        auditLog('DEDICATED_PAYMENT_' . $final, ['address_id' => $row['id'], 'email' => $row['email'], 'reference' => $ref, 'hash' => $hash, 'amount' => $fields['amount'], 'asset' => $fields['asset'], 'fiat_amount' => $fields['fiat_amount']]);
        $payment = $fields + ['reference' => $ref, 'hash' => $hash];
        if ($final === 'COMPLETED') {
            runAfterResponse(static fn () => dedicatedEmailPaid($row, $payment), 'Dedicated address paid email');
        } elseif (in_array($final, DEDICATED_FAILED_STATUSES, true)) {
            runAfterResponse(static fn () => dedicatedAlertAdmin($row, $payment), 'Dedicated address failure alert');
        }
    }
    return true;
}

function dedicatedCryptoAmount(array $p, array $row): string
{
    [$symbol] = dedicatedCoin((string) ($p['asset'] ?: $row['asset']));
    if (($p['amount'] ?? null) === null) {
        return $symbol; // the amount comes with Switch's record
    }
    return rtrim(rtrim(number_format((float) ($p['amount'] ?? 0), 6, '.', ''), '0'), '.') . ' ' . $symbol;
}

function dedicatedPaysTo(array $row): string
{
    return $row['bank_name'] . ' ••••' . substr((string) $row['account_number'], -4) . ' · ' . $row['account_name'];
}

/** Tells the owner their bank has been paid. */
function dedicatedEmailPaid(array $row, array $p): void
{
    $to = strtolower(trim((string) $row['email']));
    if (!isValidEmail($to) || !function_exists('renderEmail')) {
        return;
    }
    [, $network] = dedicatedCoin((string) $row['asset']);
    $fiat = $p['fiat_amount'] !== null ? formatFiatAmount($p['fiat_amount'], $p['fiat_currency'] ?: 'NGN') : null;
    $crypto = dedicatedCryptoAmount($p, $row);
    $where = ($row['label'] ? "your {$row['label']} address" : "your {$network} address") . ' (' . dedicatedShortAddress((string) $row['address']) . ')';
    try {
        [$html, $text] = renderEmail([
            'preheader' => ($fiat ?? $crypto) . ' from your dedicated address is in your bank.',
            'eyebrow' => 'Dedicated address',
            'title' => $fiat ? "You've been paid {$fiat}" : "You've been paid",
            'intro' => "{$crypto} arrived at {$where}. We converted it and paid it into your account.",
            'rows' => [
                ['Received', $crypto . ' on ' . $network],
                ['Paid to', dedicatedPaysTo($row)],
                ['Reference', (string) $p['reference'], true],
            ],
            'cta' => ['Open Velcro', 'https://ramp.usevelcro.com/'],
            'outro' => "Didn't expect this payment? Reply to this email and we'll look into it.",
        ]);
        sendEmailTo($to, ($fiat ? "You've been paid {$fiat}" : "You've been paid") . ' through your dedicated address', $html, $text);
    } catch (Throwable $e) {
        error_log('[Dedicated] paid email failed: ' . $e->getMessage());
    }
}

/** A payment to a dedicated address didn't reach the bank: the admin sorts it out. */
function dedicatedAlertAdmin(array $row, array $p): void
{
    if (!function_exists('renderEmail')) {
        return;
    }
    try {
        sendMail("Velcro — dedicated address payment {$p['status']} ({$row['email']})", ...renderEmail([
            'eyebrow' => 'Dedicated address',
            'title' => "A payment to a dedicated address didn't reach the bank",
            'intro' => "Switch reports {$p['status']}. If Switch refunds it, the coins go to our fee wallet (the refund address on every dedicated address). Pay the owner by hand, or return the coins to the sender.",
            'rows' => [
                ['Owner', (string) $row['email']],
                ['Address', (string) $row['address'], true],
                ['Amount', dedicatedCryptoAmount($p, $row)],
                ['Pays to', dedicatedPaysTo($row)],
                ['Switch reference', (string) $p['reference'], true],
                ['Transaction hash', (string) ($p['hash'] ?: 'not given'), true],
            ],
        ]));
    } catch (Throwable $e) {
        error_log('[Dedicated] admin alert failed: ' . $e->getMessage());
    }
}

/** Cron: asks Switch for the latest payment on a few addresses each run, in case a webhook never arrived. */
function dedicatedCheckPayments(int $max = 10): int
{
    try {
        ensureDedicatedSchema();
    } catch (Throwable $e) {
        return 0;
    }
    // Rows sharing an address are checked once.
    $rows = Database::safeSelect(
        'SELECT MIN(`id`) AS `id`, `address`, MIN(`updated_at`) AS `seen` FROM `dedicated_addresses` GROUP BY `address` ORDER BY `seen` ASC LIMIT ' . max(1, $max),
        [],
        []
    );
    $n = 0;
    foreach ($rows as $r) {
        try {
            $d = switchApi()->getPaymentStatusByAddress((string) $r['address'])['data'] ?? null;
            if (is_array($d) && !empty($d['status'])) {
                $d['deposit'] = (is_array($d['deposit'] ?? null) ? $d['deposit'] : []) + ['address' => $r['address']];
                if (strcasecmp((string) $d['deposit']['address'], (string) $r['address']) === 0) {
                    recordDedicatedPayment($d, true);
                }
            }
            $n++;
        } catch (Throwable $e) {
            error_log("[Dedicated] status check failed for address {$r['id']}: " . $e->getMessage());
        }
        Database::execute('UPDATE `dedicated_addresses` SET `updated_at` = :t WHERE `address` = :a', ['t' => date('Y-m-d H:i:s'), 'a' => $r['address']]);
    }
    return $n;
}

/**
 * Payments per address: total paid to the bank and the latest few.
 * @param array<int, array<string, mixed>> $rows dedicated_addresses rows
 * @return array<int, array{paid_count: int, paid_total: float, currency: string, recent: array<int, array<string, mixed>>}>
 */
function dedicatedPaymentsFor(array $rows, int $recent = 5): array
{
    $ids = array_values(array_filter(array_map(static fn ($r) => (int) ($r['id'] ?? 0), $rows)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $out = [];
    $byId = [];
    foreach ($rows as $r) {
        $out[(int) $r['id']] = ['paid_count' => 0, 'paid_total' => 0.0, 'currency' => 'NGN', 'recent' => []];
        $byId[(int) $r['id']] = $r;
    }
    foreach (Database::safeSelect("SELECT `address_id`, `fiat_currency`, COUNT(*) AS `n`, SUM(`fiat_amount`) AS `total` FROM `dedicated_address_payments` WHERE `address_id` IN ({$in}) AND `status` = 'COMPLETED' GROUP BY `address_id`, `fiat_currency`", [], []) as $t) {
        $id = (int) $t['address_id'];
        $out[$id]['paid_count'] += (int) $t['n'];
        $out[$id]['paid_total'] += (float) $t['total'];
        $out[$id]['currency'] = (string) ($t['fiat_currency'] ?: 'NGN');
    }
    $latest = $recent > 0 ? Database::safeSelect("SELECT * FROM `dedicated_address_payments` WHERE `address_id` IN ({$in}) ORDER BY `id` DESC LIMIT 500", [], []) : [];
    foreach ($latest as $p) {
        $id = (int) $p['address_id'];
        if (count($out[$id]['recent']) >= $recent) {
            continue;
        }
        $s = (string) $p['status'];
        $out[$id]['recent'][] = [
            'amount' => dedicatedCryptoAmount($p, $byId[$id]),
            'fiat_amount' => $p['fiat_amount'] !== null ? (float) $p['fiat_amount'] : null,
            'fiat_currency' => (string) ($p['fiat_currency'] ?: 'NGN'),
            'status' => $s === 'COMPLETED' ? 'paid' : (in_array($s, DEDICATED_FAILED_STATUSES, true) ? 'failed' : 'on_the_way'),
            'created_at' => $p['created_at'],
        ];
    }
    return $out;
}

function registerDedicatedAddressRoutes(Router $router): void
{
    // Whether the feature is on, and the coins and networks on offer.
    $router->get('/api/dedicated-addresses/config', function () {
        jsonResponse(successResponse(['enabled' => dedicatedEnabled(), 'assets' => dedicatedAssets()]));
    });

    // The owner's addresses (verified email only), with what each has received.
    $router->get('/api/dedicated-addresses', function () {
        requireDedicatedOn();
        $email = referralEmailFrom(query('email'));
        requireReferralAuth($email);
        $rows = Database::select('SELECT * FROM `dedicated_addresses` WHERE `email` = :e ORDER BY `id` DESC LIMIT ' . DEDICATED_MAX_PER_EMAIL, ['e' => $email]);
        $payments = dedicatedPaymentsFor($rows);
        jsonResponse(successResponse(array_map(
            static fn ($r) => dedicatedForOwner($r) + ['payments' => $payments[(int) $r['id']] ?? null],
            $rows
        )));
    });

    // Create an address. The bank account name is checked with Switch, which pays it out.
    $router->post('/api/dedicated-addresses', function () {
        requireDedicatedOn();
        $b = getJsonBody();
        $email = referralEmailFrom(body($b, 'email'));
        requireReferralAuth($email);
        if (!rateLimitCheck('dedicated_create_' . $email, 20, 3600) || !rateLimitCheck('dedicated_create_ip_' . clientIp(), 40, 3600)) {
            jsonResponse(errorResponse('Too many attempts. Try again in an hour.', 429), 429);
        }

        $asset = strtolower(trim((string) body($b, 'asset', '')));
        $bankCode = trim((string) body($b, 'bank_code', ''));
        $bankName = mb_substr(trim(str_replace(['<', '>'], '', (string) body($b, 'bank_name', ''))), 0, 80);
        $accountNumber = preg_replace('/\D/', '', (string) body($b, 'account_number', '')) ?? '';
        $label = mb_substr(trim(str_replace(['<', '>'], '', preg_replace('/\s+/', ' ', (string) body($b, 'label', '')) ?? '')), 0, 60);

        if (!in_array($asset, array_column(dedicatedAssets(), 'code'), true)) {
            jsonResponse(errorResponse('Choose a coin and network.'), 400);
        }
        if ($bankCode === '' || $bankName === '' || strlen($accountNumber) !== 10) {
            jsonResponse(errorResponse('Choose your bank and enter your 10-digit account number.'), 400);
        }
        if (mb_strlen($label) > 40 || preg_match('/[<>]/', $label)) {
            jsonResponse(errorResponse('Keep the name under 40 characters.'), 400);
        }

        // A bank account belongs to one Velcro account, and has one address per coin and network.
        $owner = Database::selectOne(
            'SELECT `email` FROM `dedicated_addresses` WHERE `bank_code` = :b AND `account_number` = :a LIMIT 1',
            ['b' => $bankCode, 'a' => $accountNumber]
        );
        if ($owner && $owner['email'] !== $email) {
            jsonResponse(errorResponse('This bank account is linked to another Velcro account. Contact us if it is yours.'), 409);
        }
        $same = Database::selectOne(
            'SELECT * FROM `dedicated_addresses` WHERE `bank_code` = :b AND `account_number` = :a AND `asset` = :s LIMIT 1',
            ['b' => $bankCode, 'a' => $accountNumber, 's' => $asset]
        );
        if ($same) {
            jsonResponse(successResponse(dedicatedForOwner($same) + ['existing' => true]));
        }
        // Payment links use the same Switch addresses (Solana): a live link for this account already owns it.
        if (str_starts_with($asset, 'solana:') && Database::safeSelect(
            "SELECT `id` FROM `payment_links` WHERE `bank_code` = :b AND `account_number` = :a AND `status` <> 'RETIRED' LIMIT 1",
            ['b' => $bankCode, 'a' => $accountNumber],
            []
        )) {
            jsonResponse(errorResponse('This bank account already receives Solana payments through a payment link. Choose another network, or retire the link first.'), 409);
        }
        $count = (int) (Database::selectOne('SELECT COUNT(*) AS `n` FROM `dedicated_addresses` WHERE `email` = :e', ['e' => $email])['n'] ?? 0);
        if ($count >= DEDICATED_MAX_PER_EMAIL) {
            jsonResponse(errorResponse('You have reached the number of addresses one account can hold. Contact us to raise it.'), 400);
        }

        try {
            $lookup = switchApi()->lookupBeneficiary('NG', ['account_number' => $accountNumber, 'bank_code' => $bankCode]);
            $accountName = trim((string) ($lookup['data']['account_name'] ?? ''));
        } catch (Throwable $e) {
            error_log('[Dedicated] account check failed: ' . $e->getMessage());
            $accountName = '';
        }
        if ($accountName === '') {
            jsonResponse(errorResponse('We could not verify this bank account. Check the bank and number.'), 400);
        }

        [$symbol, $network] = dedicatedCoin($asset);
        try {
            $first = dedicatedRequestStatic($asset, $bankCode, $accountNumber, $accountName);
            $second = dedicatedRequestStatic($asset, $bankCode, $accountNumber, $accountName);
        } catch (Throwable $e) {
            auditLog('DEDICATED_ADDRESS_FAILED', ['email' => $email, 'asset' => $asset, 'error' => $e->getMessage()]);
            jsonResponse(errorResponse("We couldn't create your address right now. Try again in a few minutes.", 502), 502);
        }
        if ($first['address'] !== $second['address']) {
            // This network hands out a new address each time: it can't be a dedicated address. Hide it for everyone.
            $settings = loadSettings();
            $settings['dedicated_unsupported_assets'] = array_values(array_unique(array_merge(dedicatedUnsupported(), [$asset])));
            saveSettings($settings);
            auditLog('DEDICATED_NETWORK_NOT_FIXED', ['asset' => $asset, 'first' => $first['address'], 'second' => $second['address']]);
            jsonResponse(errorResponse("{$symbol} on {$network} can't have a dedicated address yet. Choose another network."), 400);
        }
        // Switch keys the address to the bank account; it must never already pay somewhere else.
        $clash = Database::selectOne(
            'SELECT `id` FROM `dedicated_addresses` WHERE `address` = :a AND NOT (`bank_code` = :b AND `account_number` = :n) LIMIT 1',
            ['a' => $first['address'], 'b' => $bankCode, 'n' => $accountNumber]
        ) ?: (Database::safeSelect(
            "SELECT `id` FROM `payment_links` WHERE `address` = :a AND `status` <> 'RETIRED' LIMIT 1",
            ['a' => $first['address']],
            []
        )[0] ?? null);
        if ($clash) {
            auditLog('DEDICATED_ADDRESS_CLASH', ['email' => $email, 'asset' => $asset, 'address' => $first['address'], 'other_id' => $clash['id']]);
            jsonResponse(errorResponse("We couldn't create your address right now. Try again in a few minutes.", 502), 502);
        }

        $now = date('Y-m-d H:i:s');
        try {
            Database::insert('dedicated_addresses', [
                'email' => $email,
                'label' => $label !== '' ? $label : null,
                'asset' => $asset,
                'bank_code' => $bankCode,
                'bank_name' => $bankName,
                'account_number' => $accountNumber,
                'account_name' => $accountName,
                'address' => $first['address'],
                'provider_ref' => $first['reference'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $e) {
            // Two taps at once: the other request saved it.
            $same = Database::selectOne(
                'SELECT * FROM `dedicated_addresses` WHERE `bank_code` = :b AND `account_number` = :a AND `asset` = :s LIMIT 1',
                ['b' => $bankCode, 'a' => $accountNumber, 's' => $asset]
            );
            if ($same && $same['email'] === $email) {
                jsonResponse(successResponse(dedicatedForOwner($same) + ['existing' => true]));
            }
            throw $e;
        }
        auditLog('DEDICATED_ADDRESS_CREATED', ['email' => $email, 'asset' => $asset, 'address' => $first['address'], 'bank' => $bankName, 'account_last4' => substr($accountNumber, -4)]);
        $row = Database::selectOne(
            'SELECT * FROM `dedicated_addresses` WHERE `bank_code` = :b AND `account_number` = :a AND `asset` = :s LIMIT 1',
            ['b' => $bankCode, 'a' => $accountNumber, 's' => $asset]
        );
        jsonResponse(successResponse(dedicatedForOwner($row ?: [])));
    });

    // A payment the owner sent that isn't showing: they paste its transaction hash or explorer link.
    $router->post('/api/dedicated-addresses/(\d+)/confirm', function (string $id) {
        requireDedicatedOn();
        $b = getJsonBody();
        $email = referralEmailFrom(body($b, 'email'));
        requireReferralAuth($email);
        if (!rateLimitCheck('dedicated_confirm_' . $email, 8, 3600)) {
            jsonResponse(errorResponse('Too many attempts. Try again in an hour.', 429), 429);
        }
        $row = Database::selectOne('SELECT * FROM `dedicated_addresses` WHERE `id` = :id AND `email` = :e', ['id' => (int) $id, 'e' => $email]);
        if (!$row) {
            jsonResponse(errorResponse('Address not found', 404), 404);
        }
        [$code, $message] = dedicatedConfirmDeposit($row, (string) body($b, 'hash', ''), $email);
        jsonResponse($code === 200 ? successResponse(['message' => $message]) : errorResponse($message, $code), $code);
    });

    // ─── Admin ───

    $router->post('/api/admin/dedicated-addresses/(\d+)/confirm', function (string $id) {
        requireAdminAuth();
        ensureDedicatedSchema();
        $row = Database::selectOne('SELECT * FROM `dedicated_addresses` WHERE `id` = :id', ['id' => (int) $id]);
        if (!$row) {
            jsonResponse(['success' => false, 'error' => 'Address not found'], 404);
        }
        [$code, $message] = dedicatedConfirmDeposit($row, (string) body(getJsonBody(), 'hash', ''), 'admin');
        jsonResponse(['success' => $code === 200, 'message' => $message, 'error' => $code === 200 ? null : $message], $code);
    });

    $router->get('/api/admin/dedicated-addresses', function () {
        requireAdminAuth();
        ensureDedicatedSchema();
        $rows = Database::safeSelect('SELECT * FROM `dedicated_addresses` ORDER BY `id` DESC LIMIT 300', [], []);
        $payments = dedicatedPaymentsFor($rows, 0);
        jsonResponse([
            'enabled' => dedicatedEnabled(),
            'hidden_networks' => array_map(static fn ($a) => implode(' on ', dedicatedCoin($a)), dedicatedUnsupported()),
            'addresses' => array_map(static fn ($r) => dedicatedForOwner($r) + [
                'email' => $r['email'],
                'paid_count' => $payments[(int) $r['id']]['paid_count'] ?? 0,
                'paid_total' => $payments[(int) $r['id']]['paid_total'] ?? 0,
            ], $rows),
        ]);
    });

    // {enabled: bool} switches the feature; {retry_networks: true} offers hidden networks again.
    $router->post('/api/admin/dedicated-addresses/settings', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $settings = loadSettings();
        if (array_key_exists('enabled', $b)) {
            $settings['dedicated_addresses_enabled'] = (bool) $b['enabled'];
        }
        if (!empty($b['retry_networks'])) {
            $settings['dedicated_unsupported_assets'] = [];
        }
        if (!saveSettings($settings)) {
            jsonResponse(['success' => false, 'error' => 'Could not save the setting'], 500);
        }
        if (array_key_exists('enabled', $b)) {
            auditLog('DEDICATED_ADDRESSES_' . ($b['enabled'] ? 'ENABLED' : 'DISABLED'), []);
        }
        if (!empty($b['retry_networks'])) {
            auditLog('DEDICATED_NETWORKS_RETRY', []);
        }
        jsonResponse(['success' => true, 'enabled' => (bool) ($settings['dedicated_addresses_enabled'] ?? false)]);
    });
}
