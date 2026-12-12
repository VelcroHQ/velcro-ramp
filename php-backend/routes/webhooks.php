<?php

declare(strict_types=1);

require_once __DIR__ . '/../paj_api.php';
require_once __DIR__ . '/../switch_api.php';

function registerWebhookRoutes(Router $router): void
{
    $router->post('/webhook/switch', function () {
        $rawBody = file_get_contents('php://input') ?: '';
        $payload = json_decode($rawBody, true) ?: [];
        $ip = clientIp();

        $switchKey = trim(SWITCH_SERVICE_KEY !== '' ? SWITCH_SERVICE_KEY : SWITCH_WEBHOOK_SECRET);
        $isPlaceholder = ($switchKey === '' || str_starts_with($switchKey, 'your_'));
        
        $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
        $sig = $_SERVER['HTTP_X_SWITCH_SIGNATURE'] 
            ?? $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] 
            ?? $_SERVER['HTTP_X_SIGNATURE'] 
            ?? $_SERVER['HTTP_SWITCH_SIGNATURE'] 
            ?? $_SERVER['HTTP_SIGNATURE']
            ?? ($headers['x-switch-signature'] ?? ($headers['switch-signature'] ?? ($headers['x-webhook-signature'] ?? ($headers['x-signature'] ?? ($headers['signature'] ?? '')))));

        $hasValidSignature = false;
        if (!$isPlaceholder && $sig !== '') {
            if (!verifySwitchWebhook($rawBody, $sig, $switchKey)) {
                error_log('[Switch Webhook] Invalid Switch signature rejected');
                auditLog('WEBHOOK_REJECTED', ['ip' => $ip, 'reason' => 'invalid_signature', 'provider' => 'switch']);
                jsonResponse(['success' => false, 'error' => 'Invalid signature'], 401);
            }
            $hasValidSignature = true;
        }

        error_log('[Switch Webhook Received] ' . json_encode($payload));

        // Gather all candidate references from the webhook payload (supporting multi-currency order events)
        $pData = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $candidates = array_values(array_unique(array_filter([
            (string) ($payload['reference'] ?? ''),
            (string) ($pData['reference'] ?? ''),
            (string) ($payload['id'] ?? ''),
            (string) ($pData['id'] ?? ''),
            (string) ($payload['order_id'] ?? ''),
            (string) ($pData['order_id'] ?? ''),
            (string) ($payload['orderId'] ?? ''),
            (string) ($pData['orderId'] ?? ''),
            (string) ($payload['payment_id'] ?? ''),
            (string) ($pData['payment_id'] ?? ''),
            (string) ($payload['paymentId'] ?? ''),
            (string) ($pData['paymentId'] ?? ''),
            (string) ($payload['tx_ref'] ?? ''),
            (string) ($pData['tx_ref'] ?? ''),
            (string) ($payload['transaction_id'] ?? ''),
            (string) ($pData['transaction_id'] ?? ''),
            (string) ($payload['deposit_reference'] ?? ''),
            (string) ($pData['deposit_reference'] ?? ''),
        ], static fn ($v) => $v !== '')));

        if (!empty($candidates)) {
            // Find existing order in DB
            $tx = null;
            foreach ($candidates as $cand) {
                $tx = Database::selectOne(
                    'SELECT * FROM `transactions` WHERE `reference` = :c1 OR `switch_reference` = :c2 LIMIT 1',
                    ['c1' => $cand, 'c2' => $cand]
                );
                if ($tx) break;
            }

            // A swap's update (normally sent to /webhook/switch/swap): re-read it from Switch there.
            if (!$tx && function_exists('swapByReference')) {
                foreach ($candidates as $cand) {
                    try {
                        $swap = preg_match('/^[0-9a-f-]{36}$/i', $cand) ? swapByReference($cand) : null;
                    } catch (Throwable $e) {
                        $swap = null; // no swaps table yet
                    }
                    if ($swap) {
                        swapRefresh($swap, 8);
                        jsonResponse(['success' => true, 'received' => true]);
                    }
                }
            }

            $refToQuery = $tx ? (!empty($tx['switch_reference']) ? (string)$tx['switch_reference'] : (string)$tx['reference']) : $candidates[0];
            $refSecondary = $tx ? (string)$tx['reference'] : null;

            $statusData = null;
            $statusFromLive = false;
            // 1. Try authoritative live status from Switch API
            try {
                $live = switchApi()->getPaymentStatus($refToQuery);
                if (!empty($live['data']['status'])) {
                    $statusData = $live['data'];
                    $statusFromLive = true;
                } elseif ($refSecondary && $refSecondary !== $refToQuery) {
                    $live2 = switchApi()->getPaymentStatus($refSecondary);
                    if (!empty($live2['data']['status'])) {
                        $statusData = $live2['data'];
                        $statusFromLive = true;
                    }
                }
            } catch (Throwable $e) {
                error_log("[Switch Webhook] Live status check failed for {$refToQuery}: " . $e->getMessage());
            }

            // 2. Fallback to webhook payload data if live query was empty or failed (safe when signature verified or order matched)
            if (!$statusData) {
                if (!empty($pData['status'])) {
                    $statusData = $pData;
                } elseif (!empty($payload['status'])) {
                    $statusData = $payload;
                }
            }

            // 3. Map event names (e.g. payout.successful, order.completed, payment.failed) if status is implicit
            if ($statusData && empty($statusData['status']) && !empty($payload['event'])) {
                $ev = strtolower((string)$payload['event']);
                if (str_contains($ev, 'success') || str_contains($ev, 'complete')) {
                    $statusData['status'] = 'COMPLETED';
                } elseif (str_contains($ev, 'fail')) {
                    $statusData['status'] = 'FAILED';
                }
            }

            // Not an order: a payment to a permanent address (a dedicated address, or a payment link's),
            // matched by the address. Only Switch's own data or a signed webhook is recorded. Dedicated
            // addresses go first: a retired payment link's address can live on as a dedicated address.
            if (!$tx && $statusData) {
                $forLink = $statusData;
                if (empty($forLink['deposit']['address']) && !empty($pData['deposit']['address']) && ($statusFromLive || $hasValidSignature)) {
                    $forLink['deposit'] = (is_array($forLink['deposit'] ?? null) ? $forLink['deposit'] : []) + ['address' => $pData['deposit']['address']];
                }
                $trusted = $statusFromLive || $hasValidSignature;
                if ((function_exists('recordDedicatedPayment') && recordDedicatedPayment($forLink, $trusted))
                    || (function_exists('recordPaymentLinkPayment') && recordPaymentLinkPayment($forLink, $trusted))) {
                    jsonResponse(['success' => true, 'received' => true]);
                }
            }

            // Only Switch's own record or a signed webhook may change an order: an unsigned payload is just a nudge.
            if ($statusData && !empty($statusData['status']) && ($statusFromLive || $hasValidSignature)) {
                $updatedTx = updateSwitchTransactionFromData($refToQuery, $statusData);
                if ($updatedTx) {
                    error_log("[Switch Webhook] Updated transaction {$refToQuery} → status: " . ($updatedTx['status'] ?? '') . ", currency: " . ($updatedTx['currency'] ?? '') . ", amount: " . ($updatedTx['amount'] ?? '') . ", dest_amount: " . ($updatedTx['destination_amount'] ?? ''));
                }
            }
        }

        jsonResponse(['success' => true, 'received' => true]);
    });

    $router->post('/webhook/paj', function () {
        $rawBody = file_get_contents('php://input') ?: '';
        $payload = json_decode($rawBody, true) ?: getJsonBody();
        $ip = clientIp();

        $pajSecret = trim(PAJ_WEBHOOK_SECRET);
        $isPlaceholder = ($pajSecret === '' || str_starts_with($pajSecret, 'your_'));
        $sig = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? $_SERVER['HTTP_X_PAJ_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? $_SERVER['HTTP_SIGNATURE'] ?? '';

        if (!$isPlaceholder && $sig !== '') {
            $validHmac = hash_equals(hash_hmac('sha256', $rawBody, $pajSecret), $sig);
            $validHash = verifyWebhookSignature($pajSecret, $payload, $sig);
            if (!$validHmac && !$validHash) {
                error_log('[PAJ Webhook] Invalid signature rejected');
                auditLog('WEBHOOK_REJECTED', ['ip' => $ip, 'reason' => 'invalid_signature', 'provider' => 'paj']);
                jsonResponse(['success' => false, 'error' => 'Invalid signature'], 401);
            }
        }

        error_log('[PAJ Webhook Received] ' . json_encode($payload));

        $txId = $payload['id']
            ?? ($payload['data']['id']
            ?? ($payload['reference']
            ?? ($payload['data']['reference']
            ?? ($payload['orderId']
            ?? ($payload['data']['orderId']
            ?? ($payload['transactionId']
            ?? ($payload['data']['transactionId'] ?? null)))))));

        if ($txId) {
            // The payload is unauthenticated when no signature is sent, so only live data
            // from PAJ is written. If that lookup fails, the poller picks the transaction up later.
            $status = null;
            try {
                if (pajApi()->isConfigured()) {
                    $liveData = pajApi()->getTransactionStatus((string)$txId);
                    if (!empty($liveData['status'])) {
                        $status = $liveData['status'];
                        $hash = $liveData['signature'] ?? ($liveData['hash'] ?? null);
                        $recipient = $liveData['recipient'] ?? ($liveData['address'] ?? null);
                        $payload = $liveData;
                    }
                }
            } catch (Throwable $e) {
                error_log("Failed to fetch live status in PAJ webhook for {$txId}: " . $e->getMessage());
            }

            if ($status) {
                $mappedStatus = mapPajStatus((string)$status);
                $count = Database::safeExecute(
                    'UPDATE `transactions` SET `status` = :status, `meta` = :meta, `hash` = COALESCE(:hash, `hash`), `wallet_address` = COALESCE(:wallet_address, `wallet_address`), `updated_at` = NOW() WHERE `reference` = :id1 OR `switch_reference` = :id2',
                    [
                        'status' => $mappedStatus,
                        'meta' => jsonEncodeNullable($payload),
                        'hash' => $hash,
                        'wallet_address' => $recipient,
                        'id1' => (string)$txId,
                        'id2' => (string)$txId,
                    ]
                );
                if ($count > 0) {
                    error_log("✅ PAJ webhook updated tx {$txId} → {$mappedStatus}");
                    if ($mappedStatus === 'COMPLETED') {
                        $pajTx = Database::selectOne('SELECT * FROM `transactions` WHERE `reference` = :id1 OR `switch_reference` = :id2', ['id1' => (string)$txId, 'id2' => (string)$txId]);
                        if ($pajTx) {
                            sendTransactionReceiptNow($pajTx);
                        }
                    }
                } else {
                    error_log("⚠️ PAJ webhook: no tx updated for {$txId} (mapped status: {$mappedStatus})");
                }
            }
        } else {
            error_log('⚠️ PAJ webhook: missing transaction id or reference');
        }

        jsonResponse(['success' => true, 'received' => true]);
    });
}
