<?php

declare(strict_types=1);

/**
 * Admin → Switch tools:
 *  - Missed status updates: the webhooks Switch sent us (or failed to), each matched to our order or
 *    swap, with a resend button and a flag when our record disagrees with what Switch sent.
 *  - Reconciliation: Switch's own totals for a date range next to Velcro's, plus every payment whose
 *    status differs between the two.
 */

require_once __DIR__ . '/../switch_api.php';
require_once __DIR__ . '/swap.php';

const SWITCH_RECONCILE_MAX_PAGES = 10; // 100 payments a page

/** Our order or swap for a Switch payment reference: ['kind' => 'order'|'swap', 'status' => ..., 'row' => ...] or null. */
function switchAdminFindRecord(string $reference): ?array
{
    if ($reference === '') {
        return null;
    }
    $tx = Database::safeSelect('SELECT * FROM `transactions` WHERE `reference` = :r1 OR `switch_reference` = :r2 LIMIT 1', ['r1' => $reference, 'r2' => $reference], []);
    if ($tx) {
        return ['kind' => 'order', 'status' => (string) $tx[0]['status'], 'row' => $tx[0]];
    }
    try {
        $s = swapByReference($reference);
    } catch (Throwable $e) {
        $s = null;
    }
    return $s ? ['kind' => 'swap', 'status' => (string) $s['status'], 'row' => $s] : null;
}

/** The payment a webhook was about, from the body Switch sent: [reference, status]. */
function switchAdminWebhookPayment(array $w): array
{
    $req = is_array($w['request'] ?? null) ? $w['request'] : [];
    $data = is_array($req['data'] ?? null) ? $req['data'] : $req;
    return [(string) ($data['reference'] ?? ($req['reference'] ?? '')), strtoupper((string) ($data['status'] ?? ($req['status'] ?? '')))];
}

/** 'YYYY-MM-DD' from the query, or $default. */
function switchAdminDate(string $key, string $default): string
{
    $v = trim((string) query($key, ''));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : $default;
}

/** One Switch payment, trimmed to what the address lookup shows. */
function switchAdminPaymentSummary(array $p): array
{
    $status = strtoupper((string) ($p['status'] ?? ''));
    return [
        'reference' => (string) ($p['reference'] ?? ''),
        'status' => $status === 'SUCCESS' || $status === 'SUCCESSFUL' ? 'COMPLETED' : $status,
        'type' => (string) ($p['type'] ?? ''),
        'deposit_address' => (string) ($p['deposit']['address'] ?? ''),
        'asset' => (string) ($p['deposit']['asset'] ?? ''),
        'expected' => is_numeric($p['deposit']['amount'] ?? null) ? (float) $p['deposit']['amount'] : null,
        'received' => is_numeric($p['source']['amount'] ?? null) ? (float) $p['source']['amount'] : null,
        'paid_out' => is_numeric($p['destination']['amount'] ?? null) ? (float) $p['destination']['amount'] : null,
        'paid_out_currency' => (string) ($p['destination']['currency'] ?? ''),
        'beneficiary' => is_scalar($p['beneficiary'] ?? null) ? (string) $p['beneficiary'] : '',
        'hash' => (string) ($p['meta']['hash'] ?? ''),
        'created_at' => $p['created_at'] ?? null,
        'updated_at' => $p['updated_at'] ?? null,
    ];
}

/** Velcro's own rows for a deposit address: dedicated addresses, payment links, orders, and what the on-chain watcher saw. */
function switchAdminAddressRecords(string $address): array
{
    $q = static function (string $sql, array $params): array {
        try {
            return Database::safeSelect($sql, $params, []);
        } catch (Throwable $e) {
            return []; // that feature's table doesn't exist yet
        }
    };
    $dedicated = $q('SELECT `id`, `email`, `asset`, `bank_name`, `account_number`, `account_name`, `provider_ref`, `created_at` FROM `dedicated_addresses` WHERE `address` = :a', ['a' => $address]);
    $ids = array_map(static fn ($r) => (int) $r['id'], $dedicated);
    $dedicatedPayments = $ids ? $q('SELECT `address_id`, `switch_reference`, `tx_hash`, `status`, `asset`, `amount`, `fiat_amount`, `fiat_currency`, `created_at` FROM `dedicated_address_payments` WHERE `address_id` IN (' . implode(',', $ids) . ') ORDER BY `id`', []) : [];
    $links = $q('SELECT `id`, `slug`, `email`, `asset`, `bank_name`, `account_number`, `status`, `created_at` FROM `payment_links` WHERE `address` = :a', ['a' => $address]);
    $linkIds = array_map(static fn ($r) => (int) $r['id'], $links);
    $linkPayments = $linkIds ? $q('SELECT `link_id`, `switch_reference`, `tx_hash`, `status`, `asset`, `amount`, `fiat_amount`, `fiat_currency`, `created_at` FROM `payment_link_payments` WHERE `link_id` IN (' . implode(',', $linkIds) . ') ORDER BY `id`', []) : [];
    $orders = $q('SELECT `reference`, `type`, `status`, `asset`, `amount`, `email`, `created_at` FROM `transactions` WHERE `deposit_address` = :a ORDER BY `id` DESC LIMIT 20', ['a' => $address]);
    $chain = $q('SELECT `chain`, `tx_hash`, `kind`, `target_id`, `asset`, `amount`, `sent_at`, `state`, `attempts`, `last_error` FROM `chain_deposits` WHERE `address` = :a ORDER BY `id`', ['a' => $address]);
    $last4 = static fn (array $rows) => array_map(static function ($r) {
        if (isset($r['account_number'])) {
            $r['account_number'] = '••' . substr((string) $r['account_number'], -4);
        }
        return $r;
    }, $rows);
    return [
        'dedicated' => $last4($dedicated),
        'dedicated_payments' => $dedicatedPayments,
        'payment_links' => $last4($links),
        'payment_link_payments' => $linkPayments,
        'orders' => $orders,
        'chain_deposits' => $chain,
    ];
}

function registerSwitchAdminRoutes(Router $router): void
{
    // Everything Switch and Velcro know about one deposit address: Switch's latest payment on it, every payment in
    // Switch's history that used it, and Velcro's own rows. For checking what happened to deposits on permanent addresses.
    $router->get('/api/admin/switch/address', function () {
        requireAdminAuth();
        $address = trim((string) query('address', ''));
        if (!preg_match('/^[A-Za-z0-9]{20,100}$/', $address)) {
            jsonResponse(['success' => false, 'error' => 'Paste a deposit address.'], 400);
        }
        $out = ['success' => true, 'address' => $address, 'latest' => null, 'latest_error' => null, 'payments' => [], 'history_error' => null, 'history_scanned' => 0];
        try {
            $d = switchApi()->getPaymentStatusByAddress($address, 15)['data'] ?? null;
            $out['latest'] = is_array($d) && $d ? switchAdminPaymentSummary($d) : null;
        } catch (Throwable $e) {
            $out['latest_error'] = $e->getMessage();
        }
        // Switch's history: first its search, then (if that finds nothing) the last 14 days page by page.
        $seen = [];
        $collect = static function (array $page) use ($address, &$out, &$seen): void {
            foreach ((array) ($page['data'] ?? []) as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $out['history_scanned']++;
                $ref = (string) ($p['reference'] ?? '');
                if (strcasecmp((string) ($p['deposit']['address'] ?? ''), $address) === 0 && !isset($seen[$ref])) {
                    $seen[$ref] = true;
                    $out['payments'][] = switchAdminPaymentSummary($p);
                }
            }
        };
        try {
            $collect(switchApi()->getHistory(['search' => $address, 'limit' => 100])['data'] ?? []);
            if (!$out['payments']) {
                $start = gmdate('Y-m-d', time() - 14 * 86400);
                for ($page = 1; $page <= SWITCH_RECONCILE_MAX_PAGES; $page++) {
                    $p = switchApi()->getHistory(['start_date' => $start, 'page' => $page, 'limit' => 100])['data'] ?? [];
                    $collect($p);
                    if ($page >= (int) ($p['pages'] ?? 1)) {
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $out['history_error'] = $e->getMessage();
        }
        usort($out['payments'], static fn ($a, $b) => strcmp((string) $a['created_at'], (string) $b['created_at']));
        $out['velcro'] = switchAdminAddressRecords($address);
        jsonResponse($out);
    });
    $router->get('/api/admin/switch/webhooks', function () {
        requireAdminAuth();
        $status = strtoupper(trim((string) query('status', 'FAILED')));
        try {
            $res = switchApi()->getWebhookHistory([
                'status' => in_array($status, ['SUCCESSFUL', 'FAILED'], true) ? $status : null,
                'search' => substr(trim((string) query('search', '')), 0, 200) ?: null,
                'page' => max(1, (int) query('page', 1)),
                'limit' => 50,
            ]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'error' => 'Could not load the status updates from Switch: ' . $e->getMessage()], 502);
        }
        $page = $res['data'] ?? [];
        $items = [];
        foreach ((array) ($page['data'] ?? []) as $w) {
            if (!is_array($w)) {
                continue;
            }
            [$payRef, $payStatus] = switchAdminWebhookPayment($w);
            $ours = switchAdminFindRecord($payRef);
            $sentStatus = $payStatus === 'SUCCESSFUL' || $payStatus === 'SUCCESS' ? 'COMPLETED' : $payStatus;
            $items[] = [
                'webhook_reference' => (string) ($w['reference'] ?? ''),
                'payment_reference' => $payRef,
                'type' => (string) ($w['type'] ?? ''),
                'delivery' => (string) ($w['status'] ?? ''),
                'retry_count' => (int) ($w['retry_count'] ?? 0),
                'error' => $w['error'] ?? null,
                'http_status' => is_array($w['response'] ?? null) ? ($w['response']['http_status'] ?? null) : null,
                'sent_status' => $sentStatus ?: null,
                'our_kind' => $ours['kind'] ?? null,
                'our_status' => $ours['status'] ?? null,
                // Switch said one thing and our record says another: the update may never have landed.
                'out_of_sync' => $ours !== null && $sentStatus !== '' && $sentStatus !== $ours['status'],
                'created_at' => $w['created_at'] ?? null,
            ];
        }
        jsonResponse(['success' => true, 'items' => $items, 'page' => (int) ($page['page'] ?? 1), 'pages' => (int) ($page['pages'] ?? 1), 'total' => (int) ($page['total'] ?? count($items))]);
    });

    // Asks Switch to send a payment's status update again, then re-reads the status ourselves either way.
    $router->post('/api/admin/switch/webhooks/resend', function () {
        requireAdminAuth();
        $reference = trim((string) body(getJsonBody(), 'reference', ''));
        if (!preg_match('/^[0-9a-fA-F-]{36}$/', $reference)) {
            jsonResponse(['success' => false, 'error' => 'A payment reference is required.'], 400);
        }
        $resent = false;
        $error = null;
        try {
            $resent = (bool) (switchApi()->resendWebhook($reference)['data']['successful'] ?? false);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
        $ours = switchAdminFindRecord($reference);
        if ($ours && $ours['kind'] === 'order') {
            pollSingleTransaction($ours['row']);
        } elseif ($ours && $ours['kind'] === 'swap') {
            swapRefresh($ours['row'], 10);
        }
        $after = switchAdminFindRecord($reference);
        auditLog('SWITCH_WEBHOOK_RESENT', ['reference' => $reference, 'resent' => $resent, 'error' => $error, 'status' => $after['status'] ?? null]);
        jsonResponse(['success' => true, 'resent' => $resent, 'error' => $error, 'our_status' => $after['status'] ?? null, 'previous_status' => $ours['status'] ?? null]);
    });

    $router->get('/api/admin/switch/reconcile', function () {
        requireAdminAuth();
        $end = switchAdminDate('end', gmdate('Y-m-d'));
        $start = switchAdminDate('start', gmdate('Y-m-d', strtotime($end . ' -6 days')));
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }
        $out = ['success' => true, 'start' => $start, 'end' => $end, 'switch' => null, 'switch_error' => null, 'velcro' => null, 'differences' => [], 'checked' => 0, 'truncated' => false];

        try {
            $sum = switchApi()->getPaymentSummary($start, $end)['data'] ?? null;
            $out['switch'] = is_array($sum) ? [
                'volume_usd' => (float) ($sum['payment_summary']['payment_volume'] ?? 0),
                'payments' => (int) ($sum['payment_summary']['no_of_payment'] ?? 0),
                'fees' => (float) ($sum['payment_summary']['fee_collected'] ?? 0),
                'by_status' => array_map(static fn ($b) => (int) ($b['count'] ?? 0), (array) ($sum['status_breakdown']['breakdown'] ?? [])),
            ] : null;
        } catch (Throwable $e) {
            $out['switch_error'] = $e->getMessage();
        }
        try {
            $out['fees_to_withdraw'] = (float) (switchApi()->getDeveloperFees()['data']['amount'] ?? 0);
        } catch (Throwable $e) {
            $out['fees_to_withdraw'] = null;
        }

        // Velcro's side: Switch orders and swaps created in the range.
        $from = $start . ' 00:00:00';
        $to = $end . ' 23:59:59';
        $orders = array_values(array_filter(
            Database::safeSelect('SELECT * FROM `transactions` WHERE `created_at` BETWEEN :a AND :b', ['a' => $from, 'b' => $to], []),
            static fn ($t) => adminOrderProvider($t) === 'Switch'
        ));
        try {
            ensureSwapSchema();
            $swaps = Database::safeSelect("SELECT * FROM `swaps` WHERE `status` <> 'STARTING' AND `created_at` BETWEEN :a AND :b", ['a' => $from, 'b' => $to], []);
        } catch (Throwable $e) {
            $swaps = [];
        }
        $v = ['volume_usd' => 0.0, 'completed' => 0, 'orders' => count($orders), 'swaps' => count($swaps), 'by_status' => []];
        $ours = [];
        $alias = []; // Switch's own id for an order, when it differs from our reference
        foreach ($orders as $t) {
            $st = strtoupper((string) $t['status']);
            $v['by_status'][$st] = ($v['by_status'][$st] ?? 0) + 1;
            $ours[(string) $t['reference']] = ['kind' => 'order', 'status' => $st, 'type' => $t['type'], 'created_at' => $t['created_at']];
            if (!empty($t['switch_reference']) && $t['switch_reference'] !== $t['reference']) {
                $alias[(string) $t['switch_reference']] = (string) $t['reference'];
            }
            if ($st === 'COMPLETED') {
                $v['completed']++;
                $v['volume_usd'] += calculateTxVolumes($t)['usd'];
            }
        }
        foreach ($swaps as $s) {
            $st = strtoupper((string) $s['status']);
            $v['by_status'][$st] = ($v['by_status'][$st] ?? 0) + 1;
            $ours[(string) $s['reference']] = ['kind' => 'swap', 'status' => $st, 'type' => 'SWAP', 'created_at' => $s['created_at']];
            if ($st === 'COMPLETED') {
                $v['completed']++;
                $v['volume_usd'] += (float) $s['amount'];
            }
        }
        $v['volume_usd'] = round($v['volume_usd'], 2);
        $out['velcro'] = $v;

        // Payment by payment: every status that differs, and payments only one side knows about.
        $seen = [];
        try {
            for ($page = 1; $page <= SWITCH_RECONCILE_MAX_PAGES; $page++) {
                $res = switchApi()->getHistory(['start_date' => $start, 'end_date' => $end, 'page' => $page, 'limit' => 100]);
                $p = $res['data'] ?? [];
                foreach ((array) ($p['data'] ?? []) as $pay) {
                    $ref = (string) ($pay['reference'] ?? '');
                    if ($ref === '') {
                        continue;
                    }
                    $out['checked']++;
                    $ref = $alias[$ref] ?? $ref;
                    $seen[$ref] = true;
                    $sw = strtoupper((string) ($pay['status'] ?? ''));
                    if ($sw === 'SUCCESS' || $sw === 'SUCCESSFUL') {
                        $sw = 'COMPLETED';
                    }
                    $mine = $ours[$ref] ?? null;
                    if ($mine === null) {
                        $known = switchAdminFindRecord($ref); // created just outside the range on our clock
                        if ($known) {
                            $mine = ['kind' => $known['kind'], 'status' => $known['status']];
                        }
                    }
                    if ($mine !== null && $mine['status'] === $sw) {
                        continue;
                    }
                    $out['differences'][] = [
                        'reference' => $ref,
                        'kind' => $mine['kind'] ?? null,
                        'type' => (string) ($pay['type'] ?? ''),
                        'switch_status' => $sw,
                        'our_status' => $mine['status'] ?? null,
                        'amount_usd' => (float) ($pay['source']['amount_usd'] ?? ($pay['destination']['amount_usd'] ?? 0)),
                        'created_at' => $pay['created_at'] ?? null,
                        'note' => $mine === null ? 'Not a Velcro order or swap (a payment link or dedicated address payment, or made outside Velcro)'
                            : ($sw === 'COMPLETED' ? 'Switch says paid; Velcro does not'
                            : ($mine['status'] === 'COMPLETED' ? 'Velcro says paid; Switch does not' : 'Statuses differ')),
                    ];
                }
                if ($page >= (int) ($p['pages'] ?? 1)) {
                    break;
                }
                if ($page === SWITCH_RECONCILE_MAX_PAGES) {
                    $out['truncated'] = true;
                }
            }
        } catch (Throwable $e) {
            $out['history_error'] = $e->getMessage();
        }
        if (!isset($out['history_error']) && !$out['truncated']) {
            foreach ($ours as $ref => $mine) {
                // Ours but not in Switch's list: only worth flagging once the customer has paid.
                if (!isset($seen[$ref]) && in_array($mine['status'], ['COMPLETED', 'PROCESSING', 'SCHEDULED', 'BLOCKED'], true)) {
                    $seen[$ref] = true;
                    $out['differences'][] = ['reference' => $ref, 'kind' => $mine['kind'], 'type' => $mine['type'], 'switch_status' => null,
                        'our_status' => $mine['status'], 'amount_usd' => null, 'created_at' => $mine['created_at'], 'note' => 'Switch has no record of it on these dates'];
                }
            }
        }
        $out['differences'] = array_slice($out['differences'], 0, 300);
        jsonResponse($out);
    });
}
