<?php

declare(strict_types=1);

/**
 * Payment links: a customer with a verified email links a bank account and gets a permanent
 * address plus a shareable page (ramp.usevelcro.com/pay/{slug}). Anyone can send crypto to it,
 * and each payment is converted and paid to the linked bank. Switch assets only.
 *
 * Off until an admin turns it on (settings: payment_links_enabled); while off, the site shows
 * "Coming soon" and every customer endpoint here refuses.
 *
 * The permanent address is a Switch static deposit address: an offramp started with `static: true`
 * always gets the same address for the same bank account, never expires, and pays out whatever
 * amount arrives (within Switch's limits) to that account. Switch documents static addresses for
 * Solana only, hence the coins below. Because the address belongs to the bank account, one bank
 * account can have only one live link, and retiring a link can't stop Switch paying out what is
 * still sent to its address (it still reaches the owner's bank).
 *
 * Each payment reaches us as a Switch webhook for that address (routes/webhooks.php calls
 * recordPaymentLinkPayment); the cron re-checks addresses in case a webhook is missed and retries
 * links whose address couldn't be created straight away.
 */

const PAYMENT_LINK_ASSETS = [
    'solana:usdt' => ['symbol' => 'USDT', 'network' => 'Solana'],
    'solana:usdc' => ['symbol' => 'USDC', 'network' => 'Solana'],
];
const PAYMENT_LINK_MAX_ACTIVE = 5; // active links per email
const PAYMENT_LINK_RESERVED = ['admin', 'api', 'pay', 'velcro', 'support', 'help', 'about', 'contact', 'terms', 'privacy',
    'merchant', 'goat', 'ramp', 'www', 'login', 'signin', 'signup', 'official', 'team', 'security'];
// Switch needs an amount to create the address. Payers can send any amount; Switch pays out what arrives.
const PAYMENT_LINK_SETUP_USD = 10;
const PAYMENT_LINK_FAILED_STATUSES = ['FAILED', 'REVERSED', 'BLOCKED'];

function ensurePaymentLinksSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.payment_links_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS `payment_links` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `slug` VARCHAR(40) NOT NULL UNIQUE,
        `email` VARCHAR(255) NOT NULL,
        `display_name` VARCHAR(80) NOT NULL,
        `asset` VARCHAR(40) NOT NULL,
        `bank_code` VARCHAR(20) NOT NULL,
        `bank_name` VARCHAR(120) NOT NULL,
        `account_number` VARCHAR(20) NOT NULL,
        `account_name` VARCHAR(160) NOT NULL,
        `address` VARCHAR(255) DEFAULT NULL,
        `provider_ref` VARCHAR(100) DEFAULT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'SETTING_UP',
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        `retired_at` DATETIME DEFAULT NULL,
        KEY `idx_email` (`email`),
        KEY `idx_address` (`address`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

/** One row per payment sent to a link's address (one Switch payment, or one deposit within it). */
function ensurePaymentLinkPaymentsSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.payment_link_payments_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS `payment_link_payments` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `link_id` BIGINT UNSIGNED NOT NULL,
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
        KEY `idx_link` (`link_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

/**
 * Asks Switch for the link's permanent address and makes the link ACTIVE. On failure the link stays
 * SETTING_UP (the cron retries it) and the real reason goes to the audit log.
 */
function paymentLinkRequestAddress(array $l): bool
{
    $touch = static fn () => Database::execute('UPDATE `payment_links` SET `updated_at` = :t WHERE `id` = :id', ['t' => date('Y-m-d H:i:s'), 'id' => $l['id']]);
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    $reference = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    try {
        $res = switchApi()->initiateOrder([
            'direction' => 'OFFRAMP',
            'amount' => PAYMENT_LINK_SETUP_USD,
            'country' => 'NG',
            'currency' => 'NGN',
            'channel' => 'BANK',
            'asset' => $l['asset'],
            'beneficiary' => [
                'holder_type' => 'INDIVIDUAL',
                'holder_name' => $l['account_name'],
                'account_number' => $l['account_number'],
                'bank_code' => $l['bank_code'],
            ],
            'reference' => $reference,
            'static' => true,
            // Nobody to refund on a payment link, so a failed payout comes back to our own wallet and the admin is alerted.
            'refund_address' => refundAddressForAsset((string) $l['asset']) ?: null,
        ]);
        $d = $res['data'] ?? [];
        $address = trim((string) ($d['deposit']['address'] ?? ''));
        if ($address === '') {
            throw new RuntimeException('No deposit address in the reply: ' . substr((string) json_encode($res), 0, 300));
        }
    } catch (Throwable $e) {
        auditLog('PAYMENT_LINK_ADDRESS_FAILED', ['slug' => $l['slug'], 'asset' => $l['asset'], 'error' => $e->getMessage()]);
        $touch();
        return false;
    }
    // Switch keys the address to the bank account; a second live link must never share it.
    $clash = Database::selectOne(
        "SELECT `slug` FROM `payment_links` WHERE `address` = :a AND `id` <> :id AND `status` <> 'RETIRED' LIMIT 1",
        ['a' => $address, 'id' => $l['id']]
    );
    if ($clash) {
        auditLog('PAYMENT_LINK_ADDRESS_CLASH', ['slug' => $l['slug'], 'other_slug' => $clash['slug'], 'address' => $address]);
        $touch();
        return false;
    }
    $done = Database::execute(
        "UPDATE `payment_links` SET `address` = :a, `provider_ref` = :r, `status` = 'ACTIVE', `updated_at` = :t WHERE `id` = :id AND `status` = 'SETTING_UP'",
        ['a' => $address, 'r' => (string) ($d['reference'] ?? $reference), 't' => date('Y-m-d H:i:s'), 'id' => $l['id']]
    );
    if ($done > 0) {
        auditLog('PAYMENT_LINK_ACTIVE', ['slug' => $l['slug'], 'asset' => $l['asset'], 'address' => $address]);
    }
    return $done > 0;
}

/**
 * Opens a payment on the link's address, for a link that has no reference yet (see dedicatedOpenPayment:
 * after a deposit Switch answers with a different address, so this never opens "the next" payment).
 */
function paymentLinkOpenPayment(array $l): ?string
{
    if (empty($l['address']) || !function_exists('dedicatedRequestStatic')) {
        return null;
    }
    try {
        $p = dedicatedRequestStatic((string) $l['asset'], (string) $l['bank_code'], (string) $l['account_number'], (string) $l['account_name']);
    } catch (Throwable $e) {
        auditLog('PAYMENT_LINK_OPEN_PAYMENT_FAILED', ['slug' => $l['slug'], 'error' => $e->getMessage()]);
        return null;
    }
    if (strcasecmp($p['address'], (string) $l['address']) !== 0) {
        auditLog('PAYMENT_LINK_ADDRESS_CHANGED', ['slug' => $l['slug'], 'expected' => $l['address'], 'got' => $p['address']]);
        return null;
    }
    Database::execute('UPDATE `payment_links` SET `provider_ref` = :r WHERE `id` = :id', ['r' => $p['reference'], 'id' => $l['id']]);
    return $p['reference'];
}

/**
 * A deposit that didn't show up on its own: opens a fresh payment on the address and asks Switch to credit
 * the given transaction to it.
 * @return array{0: int, 1: string} HTTP status and the message for the customer
 */
function paymentLinkConfirmDeposit(array $l, string $input, string $by): array
{
    $network = PAYMENT_LINK_ASSETS[$l['asset']]['network'] ?? 'Solana';
    $hash = txHashFromInput($input);
    if (!isTxHashForFamily($hash, chainFamily((string) $l['asset']))) {
        return [400, "That doesn't look like a {$network} transaction. Paste the transaction hash or the explorer link from the wallet it was sent from."];
    }
    ensurePaymentLinkPaymentsSchema();
    if (Database::selectOne('SELECT `id` FROM `payment_link_payments` WHERE `tx_hash` = :h LIMIT 1', ['h' => $hash])) {
        return [200, 'We already have this payment. It shows under the link.'];
    }
    // Nothing waiting on the address means Switch already swept (and paid) it: confirming again could pay twice.
    if (function_exists('watchAddressBalance')) {
        $waiting = watchAddressBalance((string) $l['asset'], (string) $l['address']);
        if ($waiting !== null && $waiting < WATCH_MIN_AMOUNT) {
            auditLog('PAYMENT_LINK_CONFIRM_NOTHING_WAITING', ['slug' => $l['slug'], 'hash' => $hash, 'by' => $by, 'balance' => $waiting]);
            return [400, "There's nothing waiting on this link's address, so this payment looks like it has already been paid out. If it hasn't reached your bank, contact us with the transaction."];
        }
    }
    // Confirmed against the address's own payment: Switch credits a later deposit that way (see dedicatedConfirmDeposit).
    $ref = ((string) ($l['provider_ref'] ?? '')) ?: paymentLinkOpenPayment($l);
    if ($ref === null) {
        return [502, "We couldn't check this payment right now. Try again in a few minutes."];
    }
    try {
        switchApi()->confirmPayment($ref, $hash);
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), 'DUPLICATE_REQUEST_EXISTS')) {
            auditLog('PAYMENT_LINK_CONFIRM_REFUSED', ['slug' => $l['slug'], 'hash' => $hash, 'by' => $by, 'reference' => $ref, 'error' => $e->getMessage()]);
            return [400, "We couldn't match that transaction to this link's address. Check it was sent there on {$network}, then try again or contact us."];
        }
    }
    $now = date('Y-m-d H:i:s');
    try {
        $seen = Database::safeSelect('SELECT `amount` FROM `chain_deposits` WHERE `tx_hash` = :h LIMIT 1', ['h' => $hash], []);
        Database::insert('payment_link_payments', [
            'link_id' => $l['id'], 'switch_reference' => $ref, 'tx_hash' => $hash, 'status' => 'PROCESSING',
            'asset' => $l['asset'], 'amount' => isset($seen[0]['amount']) ? (float) $seen[0]['amount'] : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    } catch (Throwable $e) {
        // Already recorded by a webhook that beat us here.
    }
    auditLog('PAYMENT_LINK_DEPOSIT_CONFIRMED', ['slug' => $l['slug'], 'email' => $l['email'], 'hash' => $hash, 'reference' => $ref, 'by' => $by]);
    // The confirm reply only says Switch got the request; the payment's status comes from Switch's status lookup.
    try {
        $live = switchApi()->getPaymentStatus($ref, 10)['data'] ?? null;
        if (is_array($live) && !empty($live['status'])) {
            $live['deposit'] = (is_array($live['deposit'] ?? null) ? $live['deposit'] : []) + ['address' => $l['address']];
            recordPaymentLinkPayment($live, true);
        }
    } catch (Throwable $e) {
        // The webhook and the cron bring the status in.
    }
    return [200, "Got it. We've asked for this payment to be credited. It's paid to your bank as soon as it's confirmed."];
}

/**
 * Records a payment to a link's address from Switch payment data (a webhook, or a status check).
 * Returns true when the address belongs to a payment link, so the caller doesn't treat it as an order.
 * $trusted: the data came from Switch's API or a signed webhook. Anything else is only logged.
 */
function recordPaymentLinkPayment(array $d, bool $trusted): bool
{
    $address = trim((string) ($d['deposit']['address'] ?? ''));
    if ($address === '') {
        return false;
    }
    try {
        ensurePaymentLinksSchema();
        ensurePaymentLinkPaymentsSchema();
        $link = Database::selectOne(
            "SELECT * FROM `payment_links` WHERE `address` = :a ORDER BY CASE WHEN `status` = 'RETIRED' THEN 1 ELSE 0 END, `id` DESC LIMIT 1",
            ['a' => $address]
        );
    } catch (Throwable $e) {
        error_log('[Payment links] lookup by address failed: ' . $e->getMessage());
        return false;
    }
    if (!$link) {
        return false;
    }

    $ref = trim((string) ($d['reference'] ?? ''));
    $hash = trim((string) ($d['meta']['hash'] ?? ''));
    $status = strtoupper(trim((string) ($d['status'] ?? '')));
    if ($status === 'SUCCESS' || $status === 'SUCCESSFUL') {
        $status = 'COMPLETED';
    }
    if (!$trusted) {
        auditLog('PAYMENT_LINK_WEBHOOK_UNVERIFIED', ['slug' => $link['slug'], 'reference' => $ref, 'status' => $status]);
        return true;
    }
    if ($ref === '' || $status === '' || ($status === 'AWAITING_DEPOSIT' && $hash === '')) {
        return true; // the address being set up, or nothing sent yet
    }

    $num = static fn ($v) => is_numeric($v) ? (float) $v : null;
    $fields = [
        'status' => $status,
        'asset' => (string) ($d['deposit']['asset'] ?? $link['asset']),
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
    $existing = $hash !== '' ? Database::selectOne('SELECT * FROM `payment_link_payments` WHERE `tx_hash` = :h ORDER BY `id` LIMIT 1', ['h' => $hash]) : null;
    $existing ??= $hash !== ''
        ? Database::selectOne("SELECT * FROM `payment_link_payments` WHERE `switch_reference` = :r AND `tx_hash` = '' LIMIT 1", ['r' => $ref])
        : Database::selectOne('SELECT * FROM `payment_link_payments` WHERE `switch_reference` = :r ORDER BY `id` DESC LIMIT 1', ['r' => $ref]);

    $rank = static fn (string $s): int => ['AWAITING_DEPOSIT' => 0, 'PROCESSING' => 1, 'SCHEDULED' => 1, 'COMPLETED' => 2, 'FAILED' => 2, 'BLOCKED' => 2, 'REVERSED' => 3][$s] ?? 1;
    if ($existing) {
        $prev = (string) $existing['status'];
        if ($rank($status) < $rank($prev)) {
            $fields['status'] = $prev; // a late webhook never moves a payment backwards
        }
        $sql = 'UPDATE `payment_link_payments` SET `status` = :status, `asset` = :asset, `amount` = COALESCE(:amount, `amount`), `amount_usd` = COALESCE(:amount_usd, `amount_usd`),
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
            Database::insert('payment_link_payments', [
                'link_id' => $link['id'],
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
        auditLog('PAYMENT_LINK_PAYMENT_' . $final, ['slug' => $link['slug'], 'reference' => $ref, 'hash' => $hash, 'amount' => $fields['amount'], 'asset' => $fields['asset'], 'fiat_amount' => $fields['fiat_amount']]);
        $payment = $fields + ['reference' => $ref, 'hash' => $hash];
        if ($final === 'COMPLETED') {
            runAfterResponse(static fn () => paymentLinkEmailPaid($link, $payment), 'Payment link paid email');
        } elseif (in_array($final, PAYMENT_LINK_FAILED_STATUSES, true)) {
            runAfterResponse(static fn () => paymentLinkAlertAdmin($link, $payment), 'Payment link failure alert');
        }
    }
    return true;
}

function paymentLinkCoin(array $p, array $l): string
{
    $asset = (string) ($p['asset'] ?? $l['asset']);
    return PAYMENT_LINK_ASSETS[$asset]['symbol'] ?? strtoupper(str_contains($asset, ':') ? explode(':', $asset)[1] : $asset);
}

function paymentLinkCryptoAmount(array $p, array $l): string
{
    if (($p['amount'] ?? null) === null) {
        return paymentLinkCoin($p, $l); // the amount comes with Switch's record
    }
    return rtrim(rtrim(number_format((float) ($p['amount'] ?? 0), 6, '.', ''), '0'), '.') . ' ' . paymentLinkCoin($p, $l);
}

/** Tells the owner their bank has been paid. */
function paymentLinkEmailPaid(array $l, array $p): void
{
    $to = strtolower(trim((string) $l['email']));
    if (!isValidEmail($to) || !function_exists('renderEmail')) {
        return;
    }
    $fiat = $p['fiat_amount'] !== null ? formatFiatAmount($p['fiat_amount'], $p['fiat_currency'] ?: 'NGN') : null;
    $page = 'ramp.usevelcro.com/pay/' . $l['slug'];
    $crypto = paymentLinkCryptoAmount($p, $l);
    try {
        [$html, $text] = renderEmail([
            'preheader' => ($fiat ?? $crypto) . " from your payment link is in your bank.",
            'eyebrow' => 'Payment link',
            'title' => $fiat ? "You've been paid {$fiat}" : "You've been paid",
            'intro' => "Someone sent {$crypto} to {$page}. We converted it and paid it into your account.",
            'rows' => [
                ['Received', $crypto],
                ['Paid to', $l['bank_name'] . ' ••••' . substr((string) $l['account_number'], -4) . ' · ' . $l['account_name']],
                ['Link', $page],
                ['Reference', (string) $p['reference'], true],
            ],
            'cta' => ['Open your payment links', 'https://ramp.usevelcro.com/'],
            'outro' => "Didn't expect this payment? Reply to this email and we'll look into it.",
        ]);
        sendEmailTo($to, ($fiat ? "You've been paid {$fiat}" : "You've been paid") . ' through your payment link', $html, $text);
    } catch (Throwable $e) {
        error_log('[Payment links] paid email failed: ' . $e->getMessage());
    }
}

/** A payment to a link didn't reach the bank: the admin sorts it out (a refund comes back to our fee wallet). */
function paymentLinkAlertAdmin(array $l, array $p): void
{
    if (!function_exists('renderEmail')) {
        return;
    }
    try {
        sendMail("Velcro — payment link payment {$p['status']} ({$l['slug']})", ...renderEmail([
            'eyebrow' => 'Payment link',
            'title' => "A payment to /pay/{$l['slug']} didn't reach the bank",
            'intro' => "Switch reports {$p['status']}. If Switch refunds it, the coins go to our fee wallet (the refund address on every payment link). Pay the owner or the sender by hand.",
            'rows' => [
                ['Owner', (string) $l['email']],
                ['Amount', paymentLinkCryptoAmount($p, $l)],
                ['Pays to', $l['bank_name'] . ' ••••' . substr((string) $l['account_number'], -4) . ' · ' . $l['account_name']],
                ['Switch reference', (string) $p['reference'], true],
                ['Transaction hash', (string) ($p['hash'] ?: 'not given'), true],
            ],
        ]));
    } catch (Throwable $e) {
        error_log('[Payment links] admin alert failed: ' . $e->getMessage());
    }
}

/** Cron: retries links whose address couldn't be created, at most every 5 minutes each, for a week. */
function paymentLinksFinishSetup(int $max = 5): int
{
    try {
        ensurePaymentLinksSchema();
    } catch (Throwable $e) {
        return 0;
    }
    $rows = Database::safeSelect(
        "SELECT * FROM `payment_links` WHERE `status` = 'SETTING_UP' AND `updated_at` < :t AND `created_at` > :since ORDER BY `updated_at` ASC LIMIT " . max(1, $max),
        ['t' => date('Y-m-d H:i:s', time() - 300), 'since' => date('Y-m-d H:i:s', time() - 7 * 86400)],
        []
    );
    $n = 0;
    foreach ($rows as $l) {
        $n += paymentLinkRequestAddress($l) ? 1 : 0;
    }
    return $n;
}

/** Cron: asks Switch for the latest payment on a few addresses each run, in case a webhook never arrived. */
function paymentLinksCheckPayments(int $max = 10): int
{
    try {
        ensurePaymentLinksSchema();
    } catch (Throwable $e) {
        return 0;
    }
    $rows = Database::safeSelect(
        "SELECT * FROM `payment_links` WHERE `status` = 'ACTIVE' AND `address` IS NOT NULL ORDER BY `updated_at` ASC LIMIT " . max(1, $max),
        [],
        []
    );
    $n = 0;
    foreach ($rows as $l) {
        try {
            $d = switchApi()->getPaymentStatusByAddress((string) $l['address'])['data'] ?? null;
            if (is_array($d) && !empty($d['status'])) {
                $d['deposit'] = (is_array($d['deposit'] ?? null) ? $d['deposit'] : []) + ['address' => $l['address']];
                if (strcasecmp((string) $d['deposit']['address'], (string) $l['address']) === 0) {
                    recordPaymentLinkPayment($d, true);
                }
            }
            $n++;
        } catch (Throwable $e) {
            error_log("[Payment links] status check failed for {$l['slug']}: " . $e->getMessage());
        }
        Database::execute('UPDATE `payment_links` SET `updated_at` = :t WHERE `id` = :id', ['t' => date('Y-m-d H:i:s'), 'id' => $l['id']]);
    }
    return $n;
}

/**
 * Payments per link for the owner's list: totals paid and the latest few.
 * @param array<int, array<string, mixed>> $links payment_links rows
 * @return array<int, array{paid_count: int, paid_total: float, currency: string, recent: array<int, array<string, mixed>>}>
 */
function paymentLinkPaymentsFor(array $links, int $recent = 5): array
{
    $ids = array_values(array_filter(array_map(static fn ($l) => (int) ($l['id'] ?? 0), $links)));
    if (!$ids) {
        return [];
    }
    try {
        ensurePaymentLinkPaymentsSchema();
    } catch (Throwable $e) {
        return [];
    }
    $in = implode(',', $ids);
    $out = [];
    foreach ($ids as $id) {
        $out[$id] = ['paid_count' => 0, 'paid_total' => 0.0, 'currency' => 'NGN', 'recent' => []];
    }
    foreach (Database::safeSelect("SELECT `link_id`, `fiat_currency`, COUNT(*) AS `n`, SUM(`fiat_amount`) AS `total` FROM `payment_link_payments` WHERE `link_id` IN ({$in}) AND `status` = 'COMPLETED' GROUP BY `link_id`, `fiat_currency`", [], []) as $t) {
        $out[(int) $t['link_id']]['paid_count'] += (int) $t['n'];
        $out[(int) $t['link_id']]['paid_total'] += (float) $t['total'];
        $out[(int) $t['link_id']]['currency'] = (string) ($t['fiat_currency'] ?: 'NGN');
    }
    $byId = [];
    foreach ($links as $l) {
        $byId[(int) $l['id']] = $l;
    }
    $latest = $recent > 0 ? Database::safeSelect("SELECT * FROM `payment_link_payments` WHERE `link_id` IN ({$in}) ORDER BY `id` DESC LIMIT 300", [], []) : [];
    foreach ($latest as $p) {
        $id = (int) $p['link_id'];
        if (count($out[$id]['recent']) >= $recent) {
            continue;
        }
        $s = (string) $p['status'];
        $out[$id]['recent'][] = [
            'amount' => paymentLinkCryptoAmount($p, $byId[$id] ?? []),
            'fiat_amount' => $p['fiat_amount'] !== null ? (float) $p['fiat_amount'] : null,
            'fiat_currency' => (string) ($p['fiat_currency'] ?: 'NGN'),
            'status' => $s === 'COMPLETED' ? 'paid' : (in_array($s, PAYMENT_LINK_FAILED_STATUSES, true) ? 'failed' : 'on_the_way'),
            'created_at' => $p['created_at'],
        ];
    }
    return $out;
}

function paymentLinksEnabled(): bool
{
    return (bool) (loadSettings()['payment_links_enabled'] ?? false);
}

/** Ends the request while payment links are switched off in the admin. */
function requirePaymentLinksOn(): void
{
    if (!paymentLinksEnabled()) {
        jsonResponse(errorResponse('Payment links are coming soon.', 403), 403);
    }
    ensurePaymentLinksSchema();
}

function paymentLinkUrl(string $slug): string
{
    return 'https://ramp.usevelcro.com/pay/' . $slug;
}

/** What the owner sees: everything about their link, with the account number masked. */
function paymentLinkForOwner(array $l): array
{
    $asset = PAYMENT_LINK_ASSETS[$l['asset']] ?? ['symbol' => strtoupper((string) $l['asset']), 'network' => ''];
    return [
        'slug' => $l['slug'],
        'url' => paymentLinkUrl((string) $l['slug']),
        'display_name' => $l['display_name'],
        'symbol' => $asset['symbol'],
        'network' => $asset['network'],
        'address' => $l['status'] === 'ACTIVE' ? $l['address'] : null,
        'status' => $l['status'],
        'bank_name' => $l['bank_name'],
        'bank_code' => $l['bank_code'], // for the bank's logo
        'account_last4' => substr((string) $l['account_number'], -4),
        'account_name' => $l['account_name'],
        'created_at' => $l['created_at'],
    ];
}

function registerPaymentLinkRoutes(Router $router): void
{
    // Whether the feature is on, and which coins it takes. The site uses this to show "Soon" or the feature.
    $router->get('/api/payment-links/config', function () {
        jsonResponse(successResponse([
            'enabled' => paymentLinksEnabled(),
            'max_active' => PAYMENT_LINK_MAX_ACTIVE,
            'assets' => array_map(
                static fn ($code, $a) => ['code' => $code, 'symbol' => $a['symbol'], 'network' => $a['network']],
                array_keys(PAYMENT_LINK_ASSETS),
                PAYMENT_LINK_ASSETS
            ),
        ]));
    });

    // The owner's links (verified email only).
    $router->get('/api/payment-links', function () {
        requirePaymentLinksOn();
        $email = referralEmailFrom(query('email'));
        requireReferralAuth($email);
        $rows = Database::select(
            "SELECT * FROM `payment_links` WHERE `email` = :e ORDER BY CASE WHEN `status` = 'RETIRED' THEN 1 ELSE 0 END, `id` DESC LIMIT 50",
            ['e' => $email]
        );
        $payments = paymentLinkPaymentsFor($rows);
        jsonResponse(successResponse(array_map(
            static fn ($l) => paymentLinkForOwner($l) + ['payments' => $payments[(int) $l['id']] ?? null],
            $rows
        )));
    });

    // Create a link. The bank account name is checked with Switch, which will pay it.
    $router->post('/api/payment-links', function () {
        requirePaymentLinksOn();
        $b = getJsonBody();
        $email = referralEmailFrom(body($b, 'email'));
        requireReferralAuth($email);
        if (!rateLimitCheck('paylink_create_' . $email, 10, 3600) || !rateLimitCheck('paylink_create_ip_' . clientIp(), 20, 3600)) {
            jsonResponse(errorResponse('Too many attempts. Try again in an hour.', 429), 429);
        }

        $slug = strtolower(trim((string) body($b, 'slug', '')));
        $displayName = mb_substr(trim(str_replace(['<', '>'], '', preg_replace('/\s+/', ' ', (string) body($b, 'display_name', '')) ?? '')), 0, 60);
        $asset = strtolower(trim((string) body($b, 'asset', '')));
        $bankCode = trim((string) body($b, 'bank_code', ''));
        $bankName = mb_substr(trim(str_replace(['<', '>'], '', (string) body($b, 'bank_name', ''))), 0, 80);
        $accountNumber = preg_replace('/\D/', '', (string) body($b, 'account_number', '')) ?? '';

        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{1,28}[a-z0-9])$/', $slug) || str_contains($slug, '--')) {
            jsonResponse(errorResponse('Link names use 3 to 30 lowercase letters, numbers or single hyphens.'), 400);
        }
        if (in_array($slug, PAYMENT_LINK_RESERVED, true)) {
            jsonResponse(errorResponse('That link name is reserved. Try another.'), 400);
        }
        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 60 || preg_match('/[<>]/', $displayName)) {
            jsonResponse(errorResponse('Enter the name people will see, 2 to 60 characters.'), 400);
        }
        if (!isset(PAYMENT_LINK_ASSETS[$asset])) {
            jsonResponse(errorResponse('Choose a coin for this link.'), 400);
        }
        if ($bankCode === '' || $bankName === '' || strlen($accountNumber) !== 10) {
            jsonResponse(errorResponse('Choose your bank and enter your 10-digit account number.'), 400);
        }
        if (Database::selectOne('SELECT `id` FROM `payment_links` WHERE `slug` = :s', ['s' => $slug])) {
            jsonResponse(errorResponse('That link name is taken. Try another.'), 409);
        }
        // The permanent address belongs to the bank account, so an account can only have one live link.
        if (Database::selectOne(
            "SELECT `id` FROM `payment_links` WHERE `bank_code` = :b AND `account_number` = :a AND `status` <> 'RETIRED' LIMIT 1",
            ['b' => $bankCode, 'a' => $accountNumber]
        )) {
            jsonResponse(errorResponse('This bank account already has a payment link. Use that one, or retire it first.'), 409);
        }
        // Dedicated addresses use the same Switch addresses: one on Solana for this account already owns it.
        if (Database::safeSelect(
            "SELECT `id` FROM `dedicated_addresses` WHERE `bank_code` = :b AND `account_number` = :a AND `asset` LIKE 'solana:%' LIMIT 1",
            ['b' => $bankCode, 'a' => $accountNumber],
            []
        )) {
            jsonResponse(errorResponse('This bank account already has a dedicated Solana address, which payments can go to. Use another bank account for a link.'), 409);
        }
        $active = (int) (Database::selectOne(
            "SELECT COUNT(*) AS `n` FROM `payment_links` WHERE `email` = :e AND `status` <> 'RETIRED'",
            ['e' => $email]
        )['n'] ?? 0);
        if ($active >= PAYMENT_LINK_MAX_ACTIVE) {
            jsonResponse(errorResponse('You have ' . PAYMENT_LINK_MAX_ACTIVE . ' active links. Retire one to create another.'), 400);
        }

        try {
            $lookup = switchApi()->lookupBeneficiary('NG', ['account_number' => $accountNumber, 'bank_code' => $bankCode]);
            $accountName = trim((string) ($lookup['data']['account_name'] ?? ''));
        } catch (Throwable $e) {
            error_log('[Payment links] account check failed: ' . $e->getMessage());
            $accountName = '';
        }
        if ($accountName === '') {
            jsonResponse(errorResponse('We could not verify this bank account. Check the bank and number.'), 400);
        }

        $now = date('Y-m-d H:i:s');
        Database::insert('payment_links', [
            'slug' => $slug,
            'email' => $email,
            'display_name' => $displayName,
            'asset' => $asset,
            'bank_code' => $bankCode,
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'account_name' => $accountName,
            'status' => 'SETTING_UP', // ACTIVE once Switch gives the permanent address
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        auditLog('PAYMENT_LINK_CREATED', ['slug' => $slug, 'email' => $email, 'asset' => $asset, 'bank' => $bankName, 'account_last4' => substr($accountNumber, -4)]);
        $row = Database::selectOne('SELECT * FROM `payment_links` WHERE `slug` = :s', ['s' => $slug]);
        if ($row && paymentLinkRequestAddress($row)) {
            $row = Database::selectOne('SELECT * FROM `payment_links` WHERE `slug` = :s', ['s' => $slug]);
        }
        jsonResponse(successResponse(paymentLinkForOwner($row ?: [])));
    });

    // Retire a link: its page stops working. Switch keeps paying out anything still sent to the
    // address (to the same bank account); a new link for that account gets the same address back.
    $router->post('/api/payment-links/([a-z0-9-]{3,30})/retire', function (string $slug) {
        requirePaymentLinksOn();
        $email = referralEmailFrom(body(getJsonBody(), 'email'));
        requireReferralAuth($email);
        $done = Database::execute(
            "UPDATE `payment_links` SET `status` = 'RETIRED', `retired_at` = :t, `updated_at` = :t2 WHERE `slug` = :s AND `email` = :e AND `status` <> 'RETIRED'",
            ['t' => date('Y-m-d H:i:s'), 't2' => date('Y-m-d H:i:s'), 's' => $slug, 'e' => $email]
        );
        if ($done < 1) {
            jsonResponse(errorResponse('Link not found'), 404);
        }
        auditLog('PAYMENT_LINK_RETIRED', ['slug' => $slug, 'email' => $email]);
        jsonResponse(successResponse(['slug' => $slug, 'status' => 'RETIRED']));
    });

    // The public pay page. Only what a payer needs: the name, the coin and the address. Never bank details.
    $router->get('/api/pay/([a-z0-9-]{3,30})', function (string $slug) {
        requirePaymentLinksOn();
        $l = Database::selectOne("SELECT * FROM `payment_links` WHERE `slug` = :s AND `status` <> 'RETIRED'", ['s' => $slug]);
        if (!$l) {
            jsonResponse(errorResponse('This payment link is not available.', 404), 404);
        }
        $asset = PAYMENT_LINK_ASSETS[$l['asset']] ?? ['symbol' => '', 'network' => ''];
        jsonResponse(successResponse([
            'slug' => $l['slug'],
            'display_name' => $l['display_name'],
            'symbol' => $asset['symbol'],
            'network' => $asset['network'],
            'status' => $l['status'],
            'address' => $l['status'] === 'ACTIVE' ? $l['address'] : null,
        ]));
    });

    // A payment sent to the link that isn't showing: the owner pastes its transaction hash or explorer link.
    $router->post('/api/payment-links/([a-z0-9-]{3,30})/confirm', function (string $slug) {
        requirePaymentLinksOn();
        $b = getJsonBody();
        $email = referralEmailFrom(body($b, 'email'));
        requireReferralAuth($email);
        if (!rateLimitCheck('paylink_confirm_' . $email, 8, 3600)) {
            jsonResponse(errorResponse('Too many attempts. Try again in an hour.', 429), 429);
        }
        $l = Database::selectOne('SELECT * FROM `payment_links` WHERE `slug` = :s AND `email` = :e', ['s' => $slug, 'e' => $email]);
        if (!$l || empty($l['address'])) {
            jsonResponse(errorResponse('Link not found', 404), 404);
        }
        [$code, $message] = paymentLinkConfirmDeposit($l, (string) body($b, 'hash', ''), $email);
        jsonResponse($code === 200 ? successResponse(['message' => $message]) : errorResponse($message, $code), $code);
    });

    // ─── Admin ───

    $router->post('/api/admin/payment-links/([a-z0-9-]{3,30})/confirm', function (string $slug) {
        requireAdminAuth();
        ensurePaymentLinksSchema();
        $l = Database::selectOne('SELECT * FROM `payment_links` WHERE `slug` = :s', ['s' => $slug]);
        if (!$l || empty($l['address'])) {
            jsonResponse(['success' => false, 'error' => 'Link not found'], 404);
        }
        [$code, $message] = paymentLinkConfirmDeposit($l, (string) body(getJsonBody(), 'hash', ''), 'admin');
        jsonResponse(['success' => $code === 200, 'message' => $message, 'error' => $code === 200 ? null : $message], $code);
    });

    $router->get('/api/admin/payment-links', function () {
        requireAdminAuth();
        ensurePaymentLinksSchema();
        $rows = Database::safeSelect('SELECT * FROM `payment_links` ORDER BY `id` DESC LIMIT 200', [], []);
        $payments = paymentLinkPaymentsFor($rows, 0);
        jsonResponse(['enabled' => paymentLinksEnabled(), 'links' => array_map(static fn ($l) => paymentLinkForOwner($l) + [
            'email' => $l['email'],
            'address_any' => $l['address'], // shown to the admin even while setting up or retired
            'paid_count' => $payments[(int) $l['id']]['paid_count'] ?? 0,
            'paid_total' => $payments[(int) $l['id']]['paid_total'] ?? 0,
        ], $rows)]);
    });

    $router->post('/api/admin/payment-links/settings', function () {
        requireAdminAuth();
        $on = (bool) body(getJsonBody(), 'enabled', false);
        $settings = loadSettings();
        $settings['payment_links_enabled'] = $on;
        if (!saveSettings($settings)) {
            jsonResponse(['success' => false, 'error' => 'Could not save the setting'], 500);
        }
        auditLog('PAYMENT_LINKS_' . ($on ? 'ENABLED' : 'DISABLED'), []);
        jsonResponse(['success' => true, 'enabled' => $on]);
    });
}
