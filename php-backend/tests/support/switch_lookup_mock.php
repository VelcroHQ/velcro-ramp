<?php

declare(strict_types=1);

// Router for `php -S`, started by tests/paylinks_test.php. A small Switch:
// - account name check: any account starting 01234 belongs to ADA LOVELACE; others aren't found;
// - offramp initiate: a static request gets the same address for the same account
//   (every request body is kept in switch_initiates.json; switch_initiate_fail makes it fail);
// - payment status by reference or address: answered from switch_payments.json, written by the test.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

header('Content-Type: application/json');
$base = (string) getenv('VELCRO_TEST_BASE');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];

if ($path === '/institution/lookup') {
    $acct = (string) ($body['beneficiary']['account_number'] ?? '');
    if (str_starts_with($acct, '01234')) {
        echo json_encode(['success' => true, 'message' => 'Institution lookup successful', 'data' => [
            'account_name' => 'ADA LOVELACE', 'account_number' => $acct, 'bank_code' => (string) ($body['beneficiary']['bank_code'] ?? ''),
        ]]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Account not found']);
    exit;
}

if ($path === '/offramp/initiate') {
    $log = $base . '/switch_initiates.json';
    $all = json_decode((string) @file_get_contents($log), true) ?: [];
    $all[] = $body;
    file_put_contents($log, json_encode($all));
    if (file_exists($base . '/switch_initiate_fail')) {
        http_response_code(503);
        echo json_encode(['success' => false, 'message' => 'Upstream liquidity provider unavailable']);
        exit;
    }
    // Static is kept on every network but Tron, which hands out a new address each time (as if unsupported).
    $acct = (string) ($body['beneficiary']['account_number'] ?? '');
    $asset = (string) ($body['asset'] ?? '');
    $prefix = str_starts_with($asset, 'solana:') ? 'SoL' : (str_starts_with($asset, 'tron:') ? 'T' : '0x');
    $address = !empty($body['static']) && !str_starts_with($asset, 'tron:') ? $prefix . 'Static' . $acct : $prefix . 'OneOff' . bin2hex(random_bytes(6));
    echo json_encode(['success' => true, 'message' => 'Offramp initiated successfully', 'data' => [
        'status' => 'AWAITING_DEPOSIT',
        'type' => 'OFFRAMP',
        'reference' => (string) ($body['reference'] ?? ''),
        'deposit' => ['amount' => $body['amount'] ?? 0, 'address' => $address, 'asset' => $body['asset'] ?? ''],
    ]]);
    exit;
}

// Confirm deposit: every request is kept in switch_confirms.json; a hash starting with "1111" isn't found.
if ($path === '/payment/confirm') {
    $log = $base . '/switch_confirms.json';
    $all = json_decode((string) @file_get_contents($log), true) ?: [];
    $all[] = $body;
    file_put_contents($log, json_encode($all));
    if (str_starts_with((string) ($body['hash'] ?? ''), '1111')) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Deposit transaction not found on chain']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'Payment confirmed successfully', 'data' => ['reference' => $body['reference'] ?? '']]);
    exit;
}

if ($path === '/payment/history') {
    $payments = json_decode((string) @file_get_contents($base . '/switch_payments.json'), true) ?: [];
    $list = $payments['history'] ?? [];
    echo json_encode(['success' => true, 'data' => ['data' => $list, 'page' => 1, 'limit' => 100, 'total' => count($list), 'pages' => 1]]);
    exit;
}

if ($path === '/payment/status') {
    $payments = json_decode((string) @file_get_contents($base . '/switch_payments.json'), true) ?: [];
    $d = isset($_GET['reference']) ? ($payments['by_reference'][$_GET['reference']] ?? null) : ($payments['by_address'][$_GET['address'] ?? ''] ?? null);
    if ($d === null) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Payment not found']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'Payment status fetched successfully', 'data' => $d]);
    exit;
}

// ── Chains, for the deposit watcher: answered from chain_state.json, written by the test ──
$chain = json_decode((string) @file_get_contents($base . '/chain_state.json'), true) ?: [];
$rpcReply = static function ($result): void {
    echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
    exit;
};

// Solana JSON-RPC. chain_state.solana[owner][mint] = [{sig, delta, time}]; the token account is "ATA-{owner}-{mint}";
// its balance is chain_state.balances[owner][mint] (0 if not set).
if ($path === '/solana') {
    $method = (string) ($body['method'] ?? '');
    $params = $body['params'] ?? [];
    $sol = $chain['solana'] ?? [];
    if ($method === 'getTokenAccountsByOwner') {
        $owner = (string) ($params[0] ?? '');
        $mint = (string) ($params[1]['mint'] ?? '');
        $bal = $chain['balances'][$owner][$mint] ?? null;
        $rpcReply(['value' => isset($sol[$owner][$mint]) || $bal !== null ? [['pubkey' => "ATA-{$owner}-{$mint}",
            'account' => ['data' => ['parsed' => ['info' => ['tokenAmount' => ['uiAmountString' => (string) ($bal ?? 0)]]]]]]] : []]);
    }
    $find = static function (callable $match) use ($sol) {
        foreach ($sol as $owner => $mints) {
            foreach ($mints as $mint => $txs) {
                $r = $match("ATA-{$owner}-{$mint}", $txs);
                if ($r !== null) {
                    return $r;
                }
            }
        }
        return null;
    };
    if ($method === 'getSignaturesForAddress') {
        $pubkey = (string) ($params[0] ?? '');
        $rpcReply($find(static fn ($ata, $txs) => $ata === $pubkey ? array_map(static fn ($t) => ['signature' => $t['sig'], 'blockTime' => $t['time'], 'err' => null], $txs) : null) ?? []);
    }
    if ($method === 'getTransaction') {
        $sig = (string) ($params[0] ?? '');
        $rpcReply($find(static function ($ata, $txs) use ($sig) {
            foreach ($txs as $t) {
                if ($t['sig'] === $sig) {
                    return [
                        'meta' => ['err' => null,
                            'preTokenBalances' => [['accountIndex' => 1, 'uiTokenAmount' => ['uiAmountString' => '0']]],
                            'postTokenBalances' => [['accountIndex' => 1, 'uiTokenAmount' => ['uiAmountString' => (string) $t['delta']]]]],
                        'transaction' => ['message' => ['accountKeys' => [['pubkey' => 'Sender111'], ['pubkey' => $ata]]]],
                    ];
                }
            }
            return null;
        }));
    }
    $rpcReply(null);
}

// TronGrid: chain_state.tron[address] = [TRC-20 transfer records]; chain_state.tron_balances[address] = {contract: raw}.
if (preg_match('#^/tron/v1/accounts/([^/]+)$#', $path, $m)) {
    echo json_encode(['success' => true, 'data' => [['trc20' => [$chain['tron_balances'][$m[1]] ?? (object) []]]]]);
    exit;
}
if (preg_match('#^/tron/v1/accounts/([^/]+)/transactions/trc20$#', $path, $m)) {
    echo json_encode(['success' => true, 'data' => $chain['tron'][$m[1]] ?? []]);
    exit;
}

// EVM JSON-RPC per chain: chain_state.evm[chain] = {latest, logs: [{blockNumber, address, topics, data, transactionHash}],
// balances: {lowercase address: raw units}}.
if (preg_match('#^/evm/([a-z]+)$#', $path, $m)) {
    $evm = $chain['evm'][$m[1]] ?? ['latest' => 0, 'logs' => []];
    $method = (string) ($body['method'] ?? '');
    if ($method === 'eth_blockNumber') {
        $rpcReply('0x' . dechex((int) $evm['latest']));
    }
    if ($method === 'eth_call') {
        $who = '0x' . substr((string) ($body['params'][0]['data'] ?? ''), -40);
        $rpcReply('0x' . dechex((int) ($evm['balances'][strtolower($who)] ?? 0)));
    }
    if ($method === 'eth_getLogs') {
        $f = $body['params'][0] ?? [];
        $from = hexdec((string) ($f['fromBlock'] ?? '0x0'));
        $to = hexdec((string) ($f['toBlock'] ?? '0x0'));
        $contracts = array_map('strtolower', (array) ($f['address'] ?? []));
        $recipients = array_map('strtolower', (array) ($f['topics'][2] ?? []));
        $rpcReply(array_values(array_map(
            static fn ($l) => array_merge($l, ['blockNumber' => '0x' . dechex((int) $l['blockNumber'])]),
            array_filter($evm['logs'], static fn ($l) => $l['blockNumber'] >= $from && $l['blockNumber'] <= $to
                && in_array(strtolower($l['address']), $contracts, true) && in_array(strtolower($l['topics'][2]), $recipients, true))
        )));
    }
    $rpcReply(null);
}

http_response_code(404);
echo json_encode(['success' => false, 'message' => "No mock for {$path}"]);
