<?php

declare(strict_types=1);

require_once __DIR__ . '/../switch_api.php';
require_once __DIR__ . '/hostfi.php';

if (!function_exists('getPajFee')) {
    function getPajFee(): float
    {
        $settings = loadSettings();
        return (float) ($settings['paj_fee'] ?? DEVELOPER_FEE);
    }
}

if (!function_exists('getPajRateMargin')) {
    function getPajRateMargin(): float
    {
        $settings = loadSettings();
        return (float) ($settings['paj_rate_margin'] ?? 0.0);
    }
}

/**
 * Payments to dedicated (permanent) addresses and payment links, shaped like rows of `transactions` so the
 * order lists can show them. They live in their own tables, keyed by id: Switch can reuse one reference for
 * several deposits. $email = one owner (their order history), null = everyone (the admin's Orders).
 * $full keeps the owner's email and whole account number (admin only). Newest first.
 */
function permanentAddressOrders(?string $email, int $limit = 100, bool $full = false): array
{
    $sources = [
        // [kind, payments table, owner table, join column, owner columns]
        ['dedicated', 'dedicated_address_payments', 'dedicated_addresses', 'address_id', 'o.`label` AS `owner_label`'],
        ['payment_link', 'payment_link_payments', 'payment_links', 'link_id', 'o.`display_name` AS `owner_label`, o.`slug` AS `owner_slug`'],
    ];
    $out = [];
    foreach ($sources as [$kind, $payments, $owners, $key, $extra]) {
        $where = $email !== null ? 'WHERE LOWER(o.`email`) = :e' : '';
        $rows = Database::safeSelect(
            "SELECT p.*, o.`email` AS `owner_email`, o.`address` AS `owner_address`, o.`bank_code`, o.`bank_name`, o.`account_number`, o.`account_name`, {$extra}
             FROM `{$payments}` p JOIN `{$owners}` o ON o.`id` = p.`{$key}` {$where} ORDER BY p.`id` DESC LIMIT " . max(1, $limit),
            $email !== null ? ['e' => strtolower($email)] : [],
            []
        );
        foreach ($rows as $p) {
            $acct = (string) ($p['account_number'] ?? '');
            $fiat = $p['fiat_amount'] !== null ? (float) $p['fiat_amount'] : null;
            $crypto = $p['amount'] !== null ? (float) $p['amount'] : null;
            $currency = strtoupper((string) ($p['fiat_currency'] ?: 'NGN'));
            $row = [
                'reference' => (string) $p['switch_reference'],
                'payment_id' => (int) $p['id'],
                'source' => $kind,
                'source_label' => (string) ($p['owner_label'] ?? ''),
                'source_slug' => (string) ($p['owner_slug'] ?? ''),
                'type' => 'OFFRAMP',
                'status' => strtoupper((string) $p['status']),
                'channel' => $kind === 'dedicated' ? 'DEDICATED' : 'PAYMENT_LINK',
                'country' => $currency === 'NGN' ? 'NG' : null,
                'currency' => $currency,
                'destination_currency' => $currency,
                'asset' => (string) ($p['asset'] ?? ''),
                'amount' => $crypto,
                'source_amount' => $crypto,
                'destination_amount' => $fiat,
                'rate' => $p['rate'] !== null ? (float) $p['rate'] : null,
                'deposit_address' => (string) ($p['owner_address'] ?? ''),
                'hash' => (string) ($p['tx_hash'] ?? '') !== '' ? (string) $p['tx_hash'] : null,
                'beneficiary' => [
                    'bank_code' => (string) ($p['bank_code'] ?? ''),
                    'bank_name' => (string) ($p['bank_name'] ?? ''),
                    'account_number' => $full ? $acct : ($acct !== '' ? '******' . substr($acct, -4) : ''),
                    'holder_name' => (string) ($p['account_name'] ?? ''),
                ],
                'created_at' => $p['created_at'],
                'updated_at' => $p['updated_at'],
            ];
            if ($full) {
                $row['email'] = (string) ($p['owner_email'] ?? '');
            }
            $out[] = $row;
        }
    }
    // The lists find an order by its reference. When Switch reuses one, the first payment keeps it and each later
    // one gets its id on the end, so a payment's reference never changes as new ones arrive.
    usort($out, static fn ($a, $b) => [(string) $a['created_at'], $a['payment_id']] <=> [(string) $b['created_at'], $b['payment_id']]);
    $seen = [];
    foreach ($out as &$row) {
        if (isset($seen[$row['reference']])) {
            $row['reference'] .= '-' . $row['payment_id'];
        }
        $seen[$row['reference']] = true;
    }
    unset($row);
    return array_slice(array_reverse($out), 0, $limit);
}

/** Puts permanent-address payments among the orders, newest first, keeping at most $limit. */
/** An order as shown to whoever holds its reference: no email or IP, account numbers cut to the last 4 digits. */
function publicOrderView(array $row): array
{
    foreach (['email', 'ip', 'ip_address', 'user_agent', 'device_id'] as $k) {
        unset($row[$k]);
    }
    $mask = static function (&$b): void {
        if (is_array($b) && !empty($b['account_number'])) {
            $n = (string) $b['account_number'];
            $b['account_number'] = strlen($n) > 4 ? '******' . substr($n, -4) : $n;
        }
    };
    if (isset($row['beneficiary'])) {
        $mask($row['beneficiary']);
    }
    if (is_array($row['meta'] ?? null)) {
        unset($row['meta']['email'], $row['meta']['customer']);
        if (isset($row['meta']['beneficiary'])) {
            $mask($row['meta']['beneficiary']);
        }
        if (isset($row['meta']['destination'])) {
            $mask($row['meta']['destination']);
        }
    }
    return $row;
}

function mergeOrdersByDate(array $orders, array $more, int $limit): array
{
    if (!$more) {
        return $orders;
    }
    $all = array_merge($orders, $more);
    usort($all, static fn ($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    return array_slice($all, 0, $limit);
}

// ─── Public API Routes ───

function registerPublicRoutes(Router $router): void
{
    $router->get('/api/health', function () {
        $cronFile = BASE_PATH . '/data/.last_cron_run';
        $cronData = is_file($cronFile) ? json_decode((string) @file_get_contents($cronFile), true) : null;
        $cronTime = is_array($cronData) ? ($cronData['time'] ?? null) : null;
        jsonResponse(successResponse([
            'service' => APP_NAME,
            'version' => APP_VERSION,
            'db' => Database::isConnected() ? 'mysql' : 'offline',
            'dbConnected' => Database::isConnected(),
            'cron' => [
                'active' => $cronTime ? ((time() - $cronTime) < 300) : false,
                'last_run' => $cronTime ? gmdate('Y-m-d H:i:s', $cronTime) . ' UTC' : 'waiting for next tick',
                'seconds_ago' => $cronTime ? (time() - $cronTime) : null,
            ],
        ]));
    });

    $router->get('/api/assets', function () {
        $cacheFile = BASE_PATH . '/data/switch_assets_cache.json';
        $cacheTtl = 600; // 10 minutes cache
        $force = query('refresh') === '1';

        // 1. Check if valid fresh cache exists
        if (!$force && file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
            $cached = @json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['offramp'])) {
                jsonResponse(successResponse($cached));
                return;
            }
        }

        // 2. Fetch live assets from Switch API
        try {
            $data = switchApi()->getAssets();
            $assets = $data['data'] ?? [];
        } catch (Throwable $e) {
            error_log('Switch /asset failed: ' . $e->getMessage());
            $assets = [];
        }

        // 3. Fallback to cached file if live fetch returned empty
        if (empty($assets) && file_exists($cacheFile)) {
            $cached = @json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['offramp'])) {
                jsonResponse(successResponse($cached));
                return;
            }
        }

        $blockchains = [];
        $offramp = [];
        $onramp = [];

        foreach ($assets as $asset) {
            $chainId = strtolower($asset['blockchain']['name'] ?? 'unknown');
            $chainName = $asset['blockchain']['name'] ?? 'Unknown';
            $symbol = $asset['code'] ?? '';
            $name = $asset['name'] ?? '';

            if (!isset($blockchains[$chainId])) {
                $blockchains[$chainId] = [
                    'id' => $chainId,
                    'name' => $chainName,
                    'type' => $asset['blockchain']['type'] ?? '',
                ];
            }

            if (!empty($asset['offramp_supported'])) {
                $offramp[$symbol] = $offramp[$symbol] ?? ['name' => $name, 'chains' => []];
                if (!in_array($chainId, $offramp[$symbol]['chains'], true)) {
                    $offramp[$symbol]['chains'][] = $chainId;
                }
            }
            if (!empty($asset['onramp_supported'])) {
                $onramp[$symbol] = $onramp[$symbol] ?? ['name' => $name, 'chains' => []];
                if (!in_array($chainId, $onramp[$symbol]['chains'], true)) {
                    $onramp[$symbol]['chains'][] = $chainId;
                }
            }
        }

        foreach ($offramp as $sym => &$info) {
            sort($info['chains']);
        }
        foreach ($onramp as $sym => &$info) {
            sort($info['chains']);
        }
        unset($info);

        $result = ['offramp' => $offramp, 'onramp' => $onramp, 'blockchains' => $blockchains];

        // Save fresh cache if result contains valid data
        if (!empty($offramp) || !empty($onramp)) {
            $dir = dirname($cacheFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            @file_put_contents($cacheFile, json_encode($result, JSON_PRETTY_PRINT), LOCK_EX);
        }

        jsonResponse(successResponse($result));
    });

    $router->get('/api/rates', function () {
        $cacheFile = BASE_PATH . '/data/rates_global_cache.json';
        $cacheTtl = 60; // 60 seconds TTL

        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
            $cached = @json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['data'])) {
                jsonResponse($cached);
                return;
            }
        }

        try {
            $data = switchApi()->getRates([
                'country' => query('country'),
                'currency' => query('currency'),
            ]);
            if (!empty($data['data']) && is_array($data['data'])) {
                $dir = dirname($cacheFile);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                @file_put_contents($cacheFile, json_encode($data), LOCK_EX);
            }
            jsonResponse($data);
        } catch (Throwable $e) {
            error_log('Switch /rates failed: ' . $e->getMessage());
            if (is_file($cacheFile)) {
                $cached = @json_decode((string) file_get_contents($cacheFile), true);
                if (is_array($cached) && !empty($cached['data'])) {
                    jsonResponse($cached);
                    return;
                }
            }
            jsonResponse(successResponse([], 'Switch rates unavailable'));
        }
    });

    $router->get('/api/institutions', function () {
        $country = strtoupper(query('country') ?: 'NG');
        $currency = strtoupper(query('currency') ?: 'NGN');
        $channel = switchChannel($country, query('channel'));

        // One saved list per country, currency and channel; only letters and digits reach the file name.
        $cacheKey = preg_replace('/[^a-z0-9]/', '', strtolower($country) . '_' . strtolower($currency) . '_' . strtolower($channel));
        $cacheFile = BASE_PATH . '/data/institutions_cache_' . $cacheKey . '.json';
        $cacheTtl = 86400; // 24 hours

        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
            $cached = @json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['data'])) {
                jsonResponse($cached);
                return;
            }
        }

        try {
            $data = switchApi()->getInstitutions([
                'country' => $country,
                'currency' => $currency,
                'channel' => $channel,
            ]);
            if (!empty($data['data']) && is_array($data['data'])) {
                @file_put_contents($cacheFile, json_encode($data), LOCK_EX);
            }
            jsonResponse($data);
        } catch (Throwable $e) {
            error_log('Switch /institutions failed: ' . $e->getMessage());
            if (is_file($cacheFile)) {
                $cached = @json_decode((string) file_get_contents($cacheFile), true);
                if (is_array($cached) && !empty($cached['data'])) {
                    jsonResponse($cached);
                    return;
                }
            }
            jsonResponse(successResponse([], 'Switch institutions unavailable'));
        }
    });

    $router->post('/api/resolve', function () {
        $body = getJsonBody();
        $country = body($body, 'country');
        $beneficiary = body($body, 'beneficiary');
        if (!$country || !is_array($beneficiary)) {
            jsonResponse(errorResponse('country and beneficiary are required'), 400);
        }

        $channel = switchChannel((string) $country, (string) body($body, 'channel', ''));

        // Clean beneficiary based on channel so Switch schema validator does not reject it
        if ($channel === 'BANK') {
            unset($beneficiary['mobile_network'], $beneficiary['mobile_number']);
            if (empty($beneficiary['account_number']) && !empty($beneficiary['mobile_number'])) {
                $beneficiary['account_number'] = $beneficiary['mobile_number'];
            }
            if (empty($beneficiary['bank_code']) && !empty($beneficiary['mobile_network'])) {
                $beneficiary['bank_code'] = $beneficiary['mobile_network'];
            }
        } else {
            // MOBILEMONEY
            unset($beneficiary['account_number'], $beneficiary['bank_code']);
            if (empty($beneficiary['mobile_number']) && !empty($beneficiary['account_number'])) {
                $beneficiary['mobile_number'] = $beneficiary['account_number'];
            }
            if (empty($beneficiary['mobile_network']) && !empty($beneficiary['bank_code'])) {
                $beneficiary['mobile_network'] = $beneficiary['bank_code'];
            }
        }

        try {
            $data = switchApi()->lookupBeneficiary((string) $country, $beneficiary);
            jsonResponse($data);
        } catch (Throwable $e) {
            $status = $e->getCode() >= 400 ? $e->getCode() : 400;
            jsonResponse([
                'status' => 'ERROR',
                'message' => publicError($e)
            ], $status);
        }
    });

    $router->get('/api/requirements', function () {
        $direction = query('direction');
        $country = query('country');
        if (!$direction || !$country) {
            jsonResponse(errorResponse('direction and country are required'), 400);
        }
        $channel = switchChannel((string) $country, query('channel'));
        try {
            $data = switchApi()->getRequirements([
                'direction' => $direction,
                'country' => $country,
                'currency' => query('currency'),
                'type' => query('type'),
                'channel' => $channel,
            ]);
            jsonResponse($data);
        } catch (Throwable $e) {
            error_log('Switch /requirements failed: ' . $e->getMessage());
            jsonResponse(successResponse([], 'Switch requirements unavailable'));
        }
    });

    $router->post('/api/rate', function () {
        $body = getJsonBody();
        $direction = body($body, 'direction');
        $country = body($body, 'country');
        if (!$direction || !$country) {
            jsonResponse(errorResponse('direction and country are required'), 400);
        }

        $currency = (string) body($body, 'currency', 'NGN');
        $asset = (string) body($body, 'asset', '');
        // The same channel the order will use, so the quoted rate matches the order's rate.
        $channel = switchChannel((string) $country, (string) body($body, 'channel', ''));
        $body['channel'] = $channel;

        // Cache rate for 30s to absorb rapid polling/tab-switching without hitting Switch rate limits
        $cacheKey = preg_replace('/[^a-zA-Z0-9_]/', '', strtoupper("{$direction}_{$country}_{$currency}_{$asset}_{$channel}"));
        $cacheFile = BASE_PATH . '/data/rate_cache_' . $cacheKey . '.json';
        $cacheTtl = 30; // 30 seconds

        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
            $cached = @json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['data']['rate'])) {
                jsonResponse($cached);
                return;
            }
        }

        try {
            $data = null;
            try {
                $data = switchApi()->getRate($body);
            } catch (Throwable $firstErr) {
                // If Switch rejected due to channel mismatch, auto-correct and retry
                $msg = $firstErr->getMessage();
                if (stripos($msg, 'try MOBILEMONEY') !== false) {
                    $body['channel'] = 'MOBILEMONEY';
                    $data = switchApi()->getRate($body);
                } elseif (stripos($msg, 'try BANK') !== false) {
                    $body['channel'] = 'BANK';
                    $data = switchApi()->getRate($body);
                } else {
                    throw $firstErr;
                }
            }

            $feePercent = getPlatformFee();
            if (!empty($data['data']['rate'])) {
                $effRate = (float) $data['data']['rate'];
                if (strtoupper((string) $direction) === 'OFFRAMP') {
                    $directRate = round($effRate / (1 - ($feePercent / 100)), 4);
                } else {
                    $directRate = round($effRate * (1 - ($feePercent / 100)), 4);
                }
                $data['data']['effective_rate'] = $effRate;
                $data['data']['direct_rate'] = $directRate;
                $data['data']['fee_percent'] = $feePercent;

                // Cache fresh rate
                $dir = dirname($cacheFile);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                @file_put_contents($cacheFile, json_encode($data), LOCK_EX);
            }
            jsonResponse($data);
        } catch (Throwable $e) {
            error_log('Switch /rate failed: ' . $e->getMessage());

            // Graceful fallback to recent cached rate (up to 1 hour old) on transient upstream error
            if (is_file($cacheFile)) {
                $stale = @json_decode((string) file_get_contents($cacheFile), true);
                if (is_array($stale) && !empty($stale['data']['rate'])) {
                    $stale['fallback'] = true;
                    jsonResponse($stale);
                    return;
                }
            }

            $status = $e->getCode() >= 400 ? $e->getCode() : 400;
            jsonResponse([
                'status' => 'ERROR',
                'message' => publicError($e)
            ], $status);
        }
    });

    $quoteHandler = function () {
        $body = getJsonBody();
        $direction = strtoupper((string) body($body, 'direction', 'OFFRAMP'));
        $provider = strtolower((string) body($body, 'provider', 'switch'));
        $asset = strtoupper((string) body($body, 'asset', 'USDT'));
        $network = strtolower((string) body($body, 'network', 'solana'));
        $amount = (float) body($body, 'amount', 0);
        $country = (string) body($body, 'country', 'NG');
        $currency = (string) body($body, 'currency', 'NGN');
        $feePercent = getPlatformFee(); // 0.5%

        if ($provider === 'paj') {
            try {
                $pajFeePercent = getPajFee();
                $margin = getPajRateMargin();
                $pajRateData = pajApi()->getPajRate();
                $onrampRate = (float) ($pajRateData['onramp']['rate'] ?? 1369.56) + $margin;
                $offrampRate = (float) ($pajRateData['offramp']['rate'] ?? 1343.52) - $margin;

                if ($direction === 'ONRAMP') {
                    $mint = body($body, 'mint');
                    $tokenRate = null;
                    if ($mint) {
                        try {
                            $val = pajApi()->getTokenValue($amount > 0 ? $amount : 10000, $mint);
                            $tokenRate = (float) ($val['tokenRate'] ?? 0);
                        } catch (Throwable $e) {}
                    }
                    if (!$tokenRate || $tokenRate <= 0) {
                        $tokenRate = $onrampRate;
                    }
                    $directRate = $tokenRate;
                    $grossCrypto = $amount > 0 ? ($amount / $tokenRate) : 0.0;
                    $feeCrypto = $grossCrypto * ($pajFeePercent / 100);
                    $receiveCrypto = $grossCrypto - $feeCrypto;

                    jsonResponse(successResponse([
                        'provider' => 'paj',
                        'direction' => 'ONRAMP',
                        'asset' => $asset,
                        'network' => $network,
                        'amount' => $amount,
                        'direct_rate' => $directRate,
                        'effective_rate' => round($directRate / (1 - $pajFeePercent / 100), 4),
                        'fee_percent' => $pajFeePercent,
                        'receive_amount' => round($receiveCrypto, 6),
                        'receive_currency' => $asset,
                    ]));
                } else {
                    $directRate = $offrampRate;
                    $grossFiat = $amount * $directRate;
                    $feeFiat = $grossFiat * ($pajFeePercent / 100);
                    $receiveFiat = $grossFiat - $feeFiat;

                    jsonResponse(successResponse([
                        'provider' => 'paj',
                        'direction' => 'OFFRAMP',
                        'asset' => $asset,
                        'network' => $network,
                        'amount' => $amount,
                        'direct_rate' => $directRate,
                        'effective_rate' => round($directRate * (1 - $pajFeePercent / 100), 2),
                        'fee_percent' => $pajFeePercent,
                        'receive_amount' => round($receiveFiat, 2),
                        'receive_currency' => 'NGN',
                    ]));
                }
            } catch (Throwable $e) {
                jsonResponse(errorResponse(publicError($e)), 500);
            }
        } else {
            try {
                $switchAsset = body($body, 'switch_asset');
                if (!$switchAsset) {
                    $switchAsset = strtolower($network) . ':' . strtolower($asset);
                }

                $channel = switchChannel($country, (string) body($body, 'channel', ''));

                $ratePayload = [
                    'direction' => $direction,
                    'asset' => $switchAsset,
                    'country' => $country,
                    'currency' => $currency,
                    'channel' => $channel,
                ];

                $rateWithFeeData = null;
                try {
                    $rateWithFeeData = switchApi()->getRate($ratePayload);
                } catch (Throwable $firstErr) {
                    $msg = $firstErr->getMessage();
                    if (stripos($msg, 'try MOBILEMONEY') !== false) {
                        $ratePayload['channel'] = 'MOBILEMONEY';
                        $rateWithFeeData = switchApi()->getRate($ratePayload);
                    } elseif (stripos($msg, 'try BANK') !== false) {
                        $ratePayload['channel'] = 'BANK';
                        $rateWithFeeData = switchApi()->getRate($ratePayload);
                    } else {
                        throw $firstErr;
                    }
                }
                $effectiveRate = (float) ($rateWithFeeData['data']['rate'] ?? 0);

                if ($direction === 'OFFRAMP') {
                    $directRate = round($effectiveRate / (1 - ($feePercent / 100)), 2);
                    $receiveFiat = $amount > 0 ? ($amount * $effectiveRate) : 0.0;

                    jsonResponse(successResponse([
                        'provider' => 'switch',
                        'direction' => 'OFFRAMP',
                        'asset' => $asset,
                        'network' => $network,
                        'amount' => $amount,
                        'direct_rate' => $directRate,
                        'effective_rate' => round($effectiveRate, 2),
                        'fee_percent' => $feePercent,
                        'receive_amount' => round($receiveFiat, 2),
                        'receive_currency' => $currency ?: 'NGN',
                    ]));
                } else {
                    $directRate = round($effectiveRate * (1 - ($feePercent / 100)), 2);
                    $receiveCrypto = ($amount > 0 && $effectiveRate > 0) ? ($amount / $effectiveRate) : 0.0;

                    jsonResponse(successResponse([
                        'provider' => 'switch',
                        'direction' => 'ONRAMP',
                        'asset' => $asset,
                        'network' => $network,
                        'amount' => $amount,
                        'direct_rate' => $directRate,
                        'effective_rate' => round($effectiveRate, 2),
                        'fee_percent' => $feePercent,
                        'receive_amount' => round($receiveCrypto, 6),
                        'receive_currency' => $asset,
                    ]));
                }
            } catch (Throwable $e) {
                jsonResponse(errorResponse(publicError($e)), 500);
            }
        }
    };

    $router->post('/api/rate/calculate', $quoteHandler);
    $router->post('/api/quote', $quoteHandler);

    $router->post('/api/initiate', function () {
        if (!rateLimitCheck('order_initiate_' . clientIp(), 15, 600)) {
            jsonResponse(errorResponse('Too many order attempts. Please wait a few minutes before trying again.'), 429);
        }
        $body = getJsonBody();
        $direction = body($body, 'direction');
        $amount = body($body, 'amount');
        $country = body($body, 'country');
        $asset = body($body, 'asset');

        if (!$direction || !$amount || !$country || !$asset) {
            jsonResponse(errorResponse('direction, amount, country, and asset are required'), 400);
        }
        if (!is_numeric($amount) || !is_finite((float) $amount) || (float) $amount <= 0) {
            jsonResponse(errorResponse('Enter an amount greater than zero.'), 400);
        }
        // Switch assets look like "base:usdc".
        $assetSymbol = strtoupper((string) (explode(':', (string) $asset)[1] ?? $asset));
        $side = strtoupper((string) $direction) === 'ONRAMP' ? 'buy' : 'sell';
        // A store order: the store decides the coins, the customer's email is used, and the
        // merchant's markup is added to our fee.
        $store = storeOrderContext($side, $assetSymbol, 'switch');
        if (!$store) {
            requireRouteEnabled($side, 'switch', $assetSymbol);
        }
        $fee = getPlatformFee() + ($store['markup'] ?? 0.0);

        // Always server-generated: a client-chosen reference could collide with another user's.
        $txRef = generateUuid();
        $callbackUrl = body($body, 'callback_url');
        $walletAddress = body($body, 'wallet_address');
        $email = $store ? (string) $store['customer']['email'] : strtolower(trim((string) body($body, 'email', '')));
        if ($email !== '' && (($problem = isSuspiciousEmail($email)) !== null)) {
            jsonResponse(errorResponse($problem), 400);
        }
        $beneficiary = body($body, 'beneficiary');

        // If wallet_address wasn't at root, extract from beneficiary (used by onramp)
        if (empty($walletAddress) && is_array($beneficiary) && !empty($beneficiary['wallet_address'])) {
            $walletAddress = $beneficiary['wallet_address'];
        }
        // Blocklist, Velcro's own emails and the unpaid-order cap. Buys are checked by the wallet the
        // crypto goes to, sells by the bank account the money goes to.
        $buying = strtoupper((string) $direction) === 'ONRAMP';
        screenNewOrder(
            $email,
            $buying ? (string) $walletAddress : null,
            !$buying && is_array($beneficiary) ? (string) ($beneficiary['account_number'] ?? ($beneficiary['accountNumber'] ?? '')) : null
        );

        $country = strtoupper(trim((string) $country));
        $switchCountry = SWITCH_COUNTRIES[$country] ?? null;
        if (!$switchCountry) {
            jsonResponse(errorResponse('This country is not supported'), 400);
        }
        if ($country !== 'NG' && empty(((array) (loadSettings()['enabled_countries'] ?? []))[$country])) {
            jsonResponse(errorResponse("Payments in {$switchCountry['currency']} are not available yet"), 400);
        }
        $isOnramp = strtoupper((string) $direction) === 'ONRAMP';
        if ($isOnramp && !$switchCountry['buy']) {
            jsonResponse(errorResponse("{$switchCountry['currency']} isn't available for bank to crypto yet. You can still send crypto and get paid in {$switchCountry['currency']}."), 400);
        }
        // The admin's limits: naira for Nigerian buys; dollars for stablecoin sells (other coins have
        // no dollar amount here, Switch's own limits apply to them).
        enforceOrderLimits(
            $isOnramp && $country === 'NG' && !body($body, 'exact_output') ? (float) $amount : null,
            !$isOnramp && in_array($assetSymbol, STABLECOINS, true) ? (float) $amount : null
        );
        $initiateChannel = switchChannel($country, (string) body($body, 'channel', ''));
        // Switch's own payout limits for the country (its live coverage list), in dollars.
        if (!$isOnramp && !body($body, 'exact_output') && in_array($assetSymbol, STABLECOINS, true)) {
            enforceSwitchCountryLimits($country, $initiateChannel, (float) $amount);
        }

        // Mobile money buys charge the buyer's own wallet, so Switch needs the number and network to bill.
        $payer = null;
        if ($isOnramp && $initiateChannel === 'MOBILEMONEY') {
            $p = body($body, 'payer');
            $p = is_array($p) ? $p : [];
            $payerNumber = preg_replace('/\D+/', '', (string) ($p['mobile_number'] ?? ''));
            $payerNetwork = strtoupper(trim((string) ($p['mobile_network'] ?? '')));
            if ($payerNetwork === '' || !preg_match('/^[A-Z0-9_-]{2,30}$/', $payerNetwork)) {
                jsonResponse(errorResponse('Choose the mobile money network you will pay from'), 400);
            }
            if (strlen($payerNumber) < 9 || strlen($payerNumber) > 15) {
                jsonResponse(errorResponse('Enter the mobile money number you will pay from'), 400);
            }
            $payer = ['mobile_number' => $payerNumber, 'mobile_network' => $payerNetwork];
        }

        // Clean beneficiary based on channel so Switch schema validator does not reject it
        if (is_array($beneficiary)) {
            if ($initiateChannel === 'BANK') {
                unset($beneficiary['mobile_network'], $beneficiary['mobile_number']);
                if (empty($beneficiary['account_number']) && !empty($beneficiary['mobile_number'])) {
                    $beneficiary['account_number'] = $beneficiary['mobile_number'];
                }
                if (empty($beneficiary['bank_code']) && !empty($beneficiary['mobile_network'])) {
                    $beneficiary['bank_code'] = $beneficiary['mobile_network'];
                }
            } else {
                unset($beneficiary['account_number'], $beneficiary['bank_code']);
                if (empty($beneficiary['mobile_number']) && !empty($beneficiary['account_number'])) {
                    $beneficiary['mobile_number'] = $beneficiary['account_number'];
                }
                if (empty($beneficiary['mobile_network']) && !empty($beneficiary['bank_code'])) {
                    $beneficiary['mobile_network'] = $beneficiary['bank_code'];
                }
            }
        }

        try {
            $data = switchApi()->initiateOrder([
                'direction' => $direction,
                'amount' => $amount,
                'country' => $country,
                'asset' => $asset,
                'currency' => body($body, 'currency') ?: $switchCountry['currency'],
                'channel' => $initiateChannel,
                'beneficiary' => $beneficiary,
                'payer' => $payer,
                'reference' => $txRef,
                'reason' => body($body, 'reason'),
                'exact_output' => body($body, 'exact_output'),
                'callback_url' => $callbackUrl,
                'wallet_address' => $walletAddress,
                // A deposit that fails or expires (wrong coin, paid too late) comes back to our fee wallet on that chain.
                'refund_address' => $direction === 'OFFRAMP' ? (refundAddressForAsset($asset) ?: null) : null,
            ] + ($store ? ['developer_fee' => $fee] : []));
        } catch (Throwable $e) {
            // The provider's reason goes to Admin → Audit Logs; the customer gets a plain message.
            auditLog('ORDER_START_FAILED', ['direction' => $direction, 'country' => $country, 'asset' => $asset, 'channel' => $initiateChannel, 'error' => $e->getMessage()]);
            $status = $e->getCode() >= 400 && $e->getCode() < 500 ? 400 : 502;
            jsonResponse([
                'status' => 'ERROR',
                'message' => 'We could not start your order. Please try again shortly.'
            ], $status);
        }

        $d = $data['data'] ?? [];
        if ($direction === 'ONRAMP') {
            $d = normalizeSwitchOnrampAmount($d, $fee);
            $data['data'] = $d;
        }
        $dep = $d['deposit'] ?? [];
        $fee = $d['fee'] ?? [];
        $src = $d['source'] ?? [];
        $dst = $d['destination'] ?? [];

        // Final fallback if Switch returned beneficiary wallet address
        if (empty($walletAddress) && $direction === 'ONRAMP') {
            $walletAddress = $d['beneficiary']['wallet_address']
                ?? ($d['destination']['address']
                ?? ($beneficiary['wallet_address'] ?? null));
        }

        $depositNote = $dep['note'] ?? null;
        if (is_array($depositNote)) {
            $depositNote = implode("\n", $depositNote);
        }
        if (is_string($depositNote)) {
            $depositNote = str_replace(['30 minutes', '30 minute', '30-minute', '30 mins'], '60 minutes', $depositNote);
        }
        if (isset($data['data']['deposit'])) {
            if (isset($data['data']['deposit']['note'])) {
                if (is_array($data['data']['deposit']['note'])) {
                    $data['data']['deposit']['note'] = array_map(
                        static fn ($n) => is_string($n) ? str_replace(['30 minutes', '30 minute', '30-minute', '30 mins'], '60 minutes', $n) : $n,
                        $data['data']['deposit']['note']
                    );
                } elseif (is_string($data['data']['deposit']['note'])) {
                    $data['data']['deposit']['note'] = str_replace(['30 minutes', '30 minute', '30-minute', '30 mins'], '60 minutes', $data['data']['deposit']['note']);
                }
            }
            if (!empty($data['data']['deposit']['expires_at'])) {
                $data['data']['deposit']['expires_at'] = gmdate('Y-m-d\TH:i:s.v\Z', time() + 3600);
            }
        }

        try {
            $txRecord = [
                'reference' => $txRef,
                'switch_reference' => $d['id'] ?? ($d['reference'] ?? null),
                'type' => $direction,
                'status' => strtoupper($d['status'] ?? 'AWAITING_DEPOSIT'),
                'country' => $country,
                'currency' => body($body, 'currency') ?? ($direction === 'ONRAMP' ? ($src['currency'] ?? null) : ($dst['currency'] ?? null)) ?? $switchCountry['currency'],
                'asset' => $asset,
                'channel' => $initiateChannel,
                'amount' => $amount,
                'rate' => $d['rate'] ?? null,
                'fee_total' => $fee['total'] ?? null,
                'fee_platform' => $fee['platform'] ?? null,
                'fee_developer' => $d['developer_fee']['amount'] ?? ($fee['developer'] ?? null),
                'source_amount' => $src['amount'] ?? null,
                'source_currency' => $src['currency'] ?? null,
                'destination_amount' => $dst['amount'] ?? null,
                'destination_currency' => $dst['currency'] ?? null,
                'deposit_address' => $dep['address'] ?? null,
                'deposit_bank_name' => $dep['bank_name'] ?? null,
                'deposit_account_number' => $dep['account_number'] ?? null,
                'deposit_account_name' => $dep['account_name'] ?? null,
                'deposit_note' => $depositNote,
                'beneficiary' => jsonEncodeNullable($beneficiary),
                'wallet_address' => $walletAddress,
                'callback_url' => $callbackUrl,
                'email' => $email !== '' ? $email : null,
                'meta' => jsonEncodeNullable((is_array($d) ? $d : []) + ($payer ? ['payer' => $payer] : []) + ($store ? ['store' => $store['merchant']['slug']] : (body($body, 'store') ? ['store' => strtolower(trim((string) body($body, 'store')))] : []))),
            ] + ($store ? storeOrderFields($store, getPlatformFee()) : referralFieldsFor(body($body, 'ref'), $email));

            Database::safeInsert('transactions', $txRecord);

            if ($email !== '') {
                try {
                    $insertedTx = Database::selectOne('SELECT * FROM `transactions` WHERE `reference` = :ref', ['ref' => $txRef]);
                    sendOrderInitiatedEmailNow($insertedTx ?: $txRecord);
                } catch (Throwable $mailErr) {
                    error_log('Failed sending initiation email in /api/initiate: ' . $mailErr->getMessage());
                }
            }
        } catch (Throwable $e) {
            // The Switch order already exists, so still hand the user their deposit details.
            // Log the full order so the missing row can be recovered by hand.
            error_log('DB write failed in /api/initiate for ' . $txRef . ': ' . $e->getMessage() . ' order=' . json_encode($data));
        }

        // The store page polls /api/transactions/{reference}, so it needs our reference back.
        $data['data']['velcro_reference'] = $txRef;
        jsonResponse($data);
    });

    $router->get('/api/status', function () {
        $reference = query('reference');
        if (!$reference) {
            jsonResponse(errorResponse('reference is required'), 400);
        }
        try {
            $data = switchApi()->getPaymentStatus($reference);
            $d = $data['data'] ?? [];
            if (!empty($d['status'])) {
                $updatedTx = updateSwitchTransactionFromData($reference, $d);
                if ($updatedTx && strtoupper((string) ($updatedTx['type'] ?? '')) === 'ONRAMP') {
                    $d = normalizeSwitchOnrampAmount($d, getPlatformFee());
                    $data['data'] = $d;
                }
            }
            jsonResponse($data);
        } catch (Throwable $e) {
            $status = $e->getCode() >= 400 ? $e->getCode() : 400;
            jsonResponse([
                'status' => 'ERROR',
                'message' => publicError($e)
            ], $status);
        }
    });

    $router->post('/api/cancel', function () {
        $body = getJsonBody();
        $reference = body($body, 'reference');
        if (!$reference) {
            jsonResponse(errorResponse('reference is required'), 400);
        }
        // Only orders still waiting for a deposit can be cancelled; never overwrite a completed/processing one.
        Database::safeExecute(
            "UPDATE `transactions` SET `status` = :status, `updated_at` = NOW() WHERE (`reference` = :ref1 OR `switch_reference` = :ref2) AND `status` IN ('AWAITING_DEPOSIT', 'PENDING', 'INITIATED')",
            ['status' => 'CANCELLED', 'ref1' => $reference, 'ref2' => $reference]
        );
        jsonResponse(['success' => true, 'message' => 'Transaction cancelled']);
    });

    $router->post('/api/confirm', function () {
        $body = getJsonBody();
        $reference = body($body, 'reference');
        $hash = body($body, 'hash');
        if (!$reference) {
            jsonResponse(errorResponse('reference is required'), 400);
        }

        // Check if PAJ transaction
        $isPaj = str_starts_with($reference, 'paj_');
        $tx = Database::selectOne(
            'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
            ['ref1' => $reference, 'ref2' => $reference]
        );
        if ($tx && ($tx['channel'] === 'PAJ' || str_starts_with((string)$tx['reference'], 'paj_'))) {
            $isPaj = true;
        }

        if ($tx && ($tx['channel'] ?? '') === 'HOSTFI') {
            if ($hash && strtoupper((string) $tx['type']) === 'OFFRAMP' && !in_array($tx['status'], ['COMPLETED', 'CANCELLED', 'FAILED'], true)) {
                try {
                    jsonResponse(['success' => true, 'status' => (string) $tx['status'], 'message' => hostfiReportDepositHash($tx, trim((string) $hash))]);
                } catch (InvalidArgumentException $e) {
                    jsonResponse(errorResponse($e->getMessage()), 400);
                }
            }
            jsonResponse([
                'success' => true,
                'status' => (string) $tx['status'],
                'message' => strtoupper((string) $tx['type']) === 'ONRAMP'
                    ? 'We send your crypto automatically as soon as your payment is confirmed'
                    : 'We pay out automatically as soon as your deposit confirms on the network',
            ]);
        }

        if ($isPaj && $tx) {
            // The client cannot complete an order: re-check PAJ and take whatever status it reports.
            pollSingleTransaction($tx);
            $updated = Database::selectOne('SELECT `status` FROM `transactions` WHERE `id` = :id', ['id' => $tx['id']]);
            $status = (string) ($updated['status'] ?? $tx['status']);
            jsonResponse([
                'success' => true,
                'status' => $status,
                'message' => $status === 'COMPLETED' ? 'Payment confirmed' : 'We are still waiting for your payment to arrive',
            ]);
        }

        try {
            try {
                $data = switchApi()->confirmPayment($reference, $hash);
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'DUPLICATE_REQUEST_EXISTS')) {
                    $data = switchApi()->getPaymentStatus($reference);
                } else {
                    throw $e;
                }
            }
            // The confirm reply only says Switch got the request; the order's status comes from Switch's
            // status lookup alone. Reading it from the confirm reply once marked an unpaid sell (the
            // customer had sent the wrong coin) Completed, which emailed them a "paid" receipt. If the
            // lookup doesn't answer, the status stays as it was and the next check updates it.
            $live = null;
            foreach ([10, 15] as $timeout) {
                try {
                    $res = switchApi()->getPaymentStatus($reference, $timeout);
                    if (!empty($res['data']['status'])) {
                        $live = $res;
                        break;
                    }
                } catch (Throwable $e) {
                    error_log("Status lookup after confirm failed for {$reference}: " . $e->getMessage());
                }
            }
            if ($live) {
                updateSwitchTransactionFromData($reference, $live['data']);
                $data = $live;
            }

            if ($hash && $tx) {
                $exp = buildExplorerUrl($hash, $tx['asset'] ?? null);
                Database::safeExecute(
                    'UPDATE `transactions` SET `hash` = COALESCE(NULLIF(:hash, ""), `hash`), `explorer_url` = COALESCE(NULLIF(:exp, ""), `explorer_url`) WHERE `id` = :id',
                    ['hash' => $hash, 'exp' => $exp ?: null, 'id' => $tx['id']]
                );
            }

            jsonResponse($data);
        } catch (Throwable $e) {
            $status = $e->getCode() >= 400 ? $e->getCode() : 400;
            jsonResponse([
                'status' => 'ERROR',
                'message' => publicError($e)
            ], $status);
        }
    });

    $router->get('/api/transactions', function () {
        $email = strtolower(trim((string) query('email')));
        if (!$email) {
            jsonResponse(successResponse([]));
        }
        // Order history needs the emailed-code token (the same one Rewards uses), so an email alone shows nothing.
        requireReferralAuth($email);
        repairOrderCurrencies();
        $type = query('type');
        $country = query('country');
        $status = query('status');
        $limit = max(1, min((int) query('limit', 50), 100));
        $offset = max(0, (int) query('offset', 0));

        $where = ['email = :email'];
        $params = ['email' => $email];
        if ($type) {
            $where[] = 'type = :type';
            $params['type'] = $type;
        }
        if ($country) {
            $where[] = 'country = :country';
            $params['country'] = $country;
        }
        if ($status) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }

        $sql = 'SELECT * FROM `transactions` WHERE ' . implode(' AND ', $where) .
               " ORDER BY `created_at` DESC LIMIT {$limit} OFFSET {$offset}";

        try {
            $rows = Database::select($sql, $params);
            $now = time();
            $polledCount = 0;
            foreach ($rows as &$row) {
                $st = strtoupper((string)($row['status'] ?? ''));
                if (!in_array($st, FINAL_STATUSES, true)) {
                    $createdAt = !empty($row['created_at']) ? strtotime($row['created_at']) : 0;
                    $ageSeconds = $now - $createdAt;

                    // Clean up old abandoned orders (> 2 hours old) as EXPIRED so they are never polled
                    if ($ageSeconds > 7200 && in_array($st, ['AWAITING_DEPOSIT', 'PENDING'], true)) {
                        Database::safeExecute('UPDATE `transactions` SET `status` = "EXPIRED", `updated_at` = NOW() WHERE `id` = :id', ['id' => $row['id']]);
                        $row['status'] = 'EXPIRED';
                        $st = 'EXPIRED';
                    }

                    // Only proactively poll at most 1 very recent pending transaction (< 30 minutes old)
                    if ($polledCount < 1 && $ageSeconds <= 1800 && !in_array($row['channel'] ?? '', ['PAJ', 'HOSTFI'], true)) {
                        try {
                            $refToQuery = !empty($row['switch_reference']) ? (string)$row['switch_reference'] : (string)$row['reference'];
                            $live = switchApi()->getPaymentStatus($refToQuery, 3);
                            $polledCount++;
                            if (!empty($live['data']['status'])) {
                                $synced = updateSwitchTransactionFromData($refToQuery, $live['data']);
                                if ($synced) {
                                    $row = $synced;
                                }
                            }
                        } catch (Throwable $e) {}
                    }
                }
                $row = decodeJsonColumns($row, ['beneficiary', 'meta']);
                $ben = is_array($row['beneficiary'] ?? null) ? $row['beneficiary'] : [];
                $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
                $metaBen = is_array($meta['beneficiary'] ?? null) ? $meta['beneficiary'] : [];
                $metaDest = is_array($meta['destination'] ?? null) ? $meta['destination'] : [];

                if (empty($row['wallet_address'])) {
                    $row['wallet_address'] = $ben['wallet_address']
                        ?? ($metaBen['wallet_address']
                        ?? ($meta['recipient']
                        ?? ($metaDest['address'] ?? null)));
                }

                if (($row['channel'] ?? '') === 'HOSTFI') {
                    try {
                        $row['hostfi_rate'] = hostfiOrderRate($row);
                    } catch (Throwable $e) {}
                }

                // Return only what the history UI needs: no raw provider payload, masked bank account.
                $row['meta'] = array_filter([
                    'chain' => $meta['chain'] ?? null,
                    'network' => $meta['network'] ?? null,
                    'recipient' => $meta['recipient'] ?? null,
                    'destination' => !empty($metaDest['address']) ? ['address' => $metaDest['address']] : null,
                ]);

                if (!empty($ben)) {
                    foreach (['account_number', 'accountNumber'] as $k) {
                        if (!empty($ben[$k])) {
                            $ben[$k] = '******' . substr((string) $ben[$k], -4);
                        }
                    }
                    $row['beneficiary'] = $ben;
                }

                unset($row['callback_url']);
                if (($row['channel'] ?? '') === 'HOSTFI') {
                    try {
                        $row['hostfi_progress'] = hostfiProgress((string) $row['reference']);
                    } catch (Throwable $e) {}
                }
            }
            unset($row);
            // Payments to their permanent addresses and payment links are sales too (first page only).
            if ($offset === 0 && (!$type || strtoupper((string) $type) === 'OFFRAMP') && (!$country || strtoupper((string) $country) === 'NG')) {
                $more = permanentAddressOrders($email, $limit);
                if ($status) {
                    $more = array_values(array_filter($more, static fn ($r) => $r['status'] === strtoupper((string) $status)));
                }
                $rows = mergeOrdersByDate($rows, $more, $limit);
            }
            jsonResponse(successResponse($rows));
        } catch (Throwable $e) {
            jsonResponse(errorResponse(publicError($e)), 500);
        }
    });

    $router->get('/api/transactions/([a-zA-Z0-9_-]+)', function (string $reference) {
        try {
            $row = Database::selectOne(
                'SELECT * FROM `transactions` WHERE `reference` = :ref1 OR `switch_reference` = :ref2',
                ['ref1' => $reference, 'ref2' => $reference]
            );
            if ($row === null) {
                jsonResponse(errorResponse('Transaction not found', 404), 404);
            }

            // Proactively sync if in any non-terminal state
            $currentStatus = strtoupper((string)($row['status'] ?? ''));
            if (($row['channel'] ?? '') === 'HOSTFI') {
                if (in_array($currentStatus, ['PROCESSING', 'CONFIRMED', 'AWAITING_DEPOSIT'], true)) {
                    try {
                        hostfiReconcileOrder((string) $row['reference']);
                        $row = Database::selectOne('SELECT * FROM `transactions` WHERE `id` = :id', ['id' => $row['id']]) ?: $row;
                    } catch (Throwable $e) {
                        error_log('[HostFi] Reconcile failed for ' . $row['reference'] . ': ' . $e->getMessage());
                    }
                }
            } elseif (!in_array($currentStatus, FINAL_STATUSES, true)) {
                if (($row['channel'] ?? '') === 'PAJ') {
                    if (pajApi()->isConfigured()) {
                        try {
                            $pajRef = !empty($row['reference']) ? $row['reference'] : ($row['switch_reference'] ?? $reference);
                            $res = pajApi()->getTransactionStatus((string)$pajRef);
                            if (!empty($res['status'])) {
                                $newStatus = mapPajStatus($res['status']);
                                Database::safeExecute('UPDATE `transactions` SET `status` = :s, `meta` = :m WHERE `id` = :id', [
                                    's' => $newStatus,
                                    'm' => jsonEncodeNullable($res),
                                    'id' => $row['id']
                                ]);
                                if ($newStatus === 'FAILED' && strtoupper((string) $row['status']) !== 'FAILED') {
                                    notifyMerchantOrderIssue($row, 'failed');
                                }
                                $row['status'] = $newStatus;
                            }
                        } catch (Throwable $e) {}
                    }
                } else {
                    try {
                        $refToQuery = !empty($row['switch_reference']) ? (string)$row['switch_reference'] : $reference;
                        $live = switchApi()->getPaymentStatus($refToQuery);
                        if (empty($live['data']['status']) && !empty($row['reference']) && (string)$row['reference'] !== $refToQuery) {
                            $live = switchApi()->getPaymentStatus((string)$row['reference']);
                        }
                        if (!empty($live['data']['status'])) {
                            $synced = updateSwitchTransactionFromData($refToQuery, $live['data']);
                            if ($synced) {
                                $row = $synced;
                            }
                        }
                    } catch (Throwable $e) {}
                }
            }

            $row = decodeJsonColumns($row, ['beneficiary', 'meta']);
            if (empty($row['wallet_address'])) {
                $ben = $row['beneficiary'] ?? [];
                $meta = $row['meta'] ?? [];
                $row['wallet_address'] = $ben['wallet_address']
                    ?? ($meta['beneficiary']['wallet_address']
                    ?? ($meta['recipient']
                    ?? ($meta['destination']['address'] ?? null)));
            }
            if (($row['channel'] ?? '') === 'HOSTFI') {
                // The payout bank stays server-side; the status page only needs coin and network.
                $row['hostfi_rate'] = hostfiOrderRate($row);
                $row['meta'] = ['network' => $row['meta']['hostfi']['network'] ?? null, 'chain' => explode(':', (string) $row['asset'])[0]];
                $row['hostfi_progress'] = hostfiProgress((string) $row['reference']);
            }
            // Anyone holding the reference can poll this, so it never shows who placed the order or their full account.
            jsonResponse(successResponse(publicOrderView($row)));
        } catch (Throwable $e) {
            $status = $e->getCode() >= 400 ? $e->getCode() : 500;
            jsonResponse([
                'status' => 'ERROR',
                'message' => publicError($e)
            ], $status);
        }
    });

    $router->get('/api/settings', function () {
        $settings = loadSettings();
        jsonResponse(successResponse([
            'platform_fee' => (float) ($settings['platform_fee'] ?? DEVELOPER_FEE),
            'paj_fee' => (float) ($settings['paj_fee'] ?? DEVELOPER_FEE),
            'paj_rate_margin' => (float) ($settings['paj_rate_margin'] ?? 0.0),
            'buy_max_limit' => (int) ($settings['buy_max_limit'] ?? 1000000),
            'sell_min_limit' => (float) ($settings['sell_min_limit'] ?? 1),
            'sell_max_limit' => (float) ($settings['sell_max_limit'] ?? 10000),
            'paj_usdt_enabled' => (bool) ($settings['paj_usdt_enabled'] ?? false),
            'paj_usdc_enabled' => (bool) ($settings['paj_usdc_enabled'] ?? false),
            'referral_fee' => (float) ($settings['referral_fee'] ?? 0.3),
            'hostfi_assets' => hostfiEnabledAssets('sell'),
            'hostfi_buy_assets' => hostfiEnabledAssets('buy'),
            // Switch/PAJ coins switched off in admin, as "side:provider:SYM".
            'routes_off' => routesOff(),
            'hostfi_fee' => hostfiFee(),
            'sell_timer_minutes' => (object) ($settings['sell_timer_minutes'] ?? ['default' => 60]),
            'enabled_countries' => $settings['enabled_countries'] ?? ['NG' => true],
            // Switch's payout limits ($ per order) and payout times per country and channel, from its coverage list.
            'country_limits' => (object) switchCoverage()['countries'],
        ]));
    });
}

// Simple UUID v4 generator
function generateUuid(): string
{
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}
