<?php

declare(strict_types=1);

// Router for `php -S`, started by tests/switch_features_test.php: a small Switch API.
// Every request is appended to <state>.log so the test can see what Velcro sent.
// The test sets answers with POST /__test/set: {"status": "...", "type": "OFFRAMP", "webhooks": [...], ...}.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$stateFile = (string) getenv('SWITCH_MOCK_STATE');
$state = json_decode((string) @file_get_contents($stateFile), true) ?: [];
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true) ?: [];
header('Content-Type: application/json');

if ($path === '/__test/set') {
    file_put_contents($stateFile, json_encode(array_merge($state, $body)));
    echo '{"ok":true}';
    exit;
}
if ($path === '/__test/log') {
    echo '[' . implode(',', array_filter(explode("\n", (string) @file_get_contents($stateFile . '.log')))) . ']';
    exit;
}
file_put_contents($stateFile . '.log', json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'query' => $_GET, 'body' => $body]) . "\n", FILE_APPEND);

$ok = static function (mixed $data): never {
    echo json_encode(['success' => true, 'message' => 'Success', 'data' => $data]);
    exit;
};

// Chains, for the sell-deposit watcher. state['chain'][address] = ['balance' => float, 'hash' => string].
$chain = (array) ($state['chain'] ?? []);
$rpcReply = static function (mixed $result): never {
    echo json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]);
    exit;
};
if ($path === '/solana') {
    $p = $body['params'] ?? [];
    switch ($body['method'] ?? '') {
        case 'getTokenAccountsByOwner':
            $owner = (string) ($p[0] ?? '');
            $rpcReply(['value' => isset($chain[$owner]) ? [['pubkey' => 'TA-' . $owner, 'account' => ['data' => ['parsed' => ['info' => ['tokenAmount' => ['uiAmountString' => (string) $chain[$owner]['balance']]]]]]]] : []]);
        case 'getSignaturesForAddress':
            $owner = substr((string) ($p[0] ?? ''), 3);
            $rpcReply(!empty($chain[$owner]['hash']) ? [['signature' => $chain[$owner]['hash'], 'blockTime' => time() - 60, 'err' => null]] : []);
        case 'getTransaction':
            foreach ($chain as $owner => $c) {
                if (($c['hash'] ?? '') === ($p[0] ?? '')) {
                    $rpcReply(['meta' => ['err' => null, 'preTokenBalances' => [['accountIndex' => 0, 'uiTokenAmount' => ['uiAmountString' => '0']]],
                        'postTokenBalances' => [['accountIndex' => 0, 'uiTokenAmount' => ['uiAmountString' => (string) ($c['amount'] ?? $c['balance'])]]]],
                        'transaction' => ['message' => ['accountKeys' => ['TA-' . $owner]]]]);
                }
            }
            $rpcReply(null);
    }
    $rpcReply(null);
}
if (str_starts_with($path, '/tron/v1/accounts/')) {
    $parts = explode('/', substr($path, strlen('/tron/v1/accounts/')));
    $addr = rawurldecode($parts[0]);
    if (($parts[1] ?? '') === 'transactions') {
        echo json_encode(['data' => !empty($chain[$addr]['hash']) ? [['to' => $addr, 'value' => (string) (int) round(($chain[$addr]['amount'] ?? $chain[$addr]['balance']) * 1e6),
            'token_info' => ['decimals' => 6], 'transaction_id' => $chain[$addr]['hash'], 'block_timestamp' => (time() - 60) * 1000]] : []]);
        exit;
    }
    echo json_encode(['data' => isset($chain[$addr]) ? [['trc20' => [['TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t' => (string) (int) round($chain[$addr]['balance'] * 1e6)]]]] : []]);
    exit;
}
if ($path === '/evm') {
    $p = $body['params'] ?? [];
    switch ($body['method'] ?? '') {
        case 'eth_blockNumber':
            $rpcReply('0x100000');
        case 'eth_call':
            $addr = '0x' . substr((string) ($p[0]['data'] ?? ''), -40);
            $rpcReply('0x' . dechex((int) round(($chain[$addr]['balance'] ?? 0) * 1e6)));
        case 'eth_getLogs':
            $addr = '0x' . substr((string) ($p[0]['topics'][2] ?? ''), -40);
            $rpcReply(!empty($chain[$addr]['hash']) ? [['transactionHash' => $chain[$addr]['hash']]] : []);
    }
    $rpcReply(null);
}

switch ($path) {
    case '/payment/confirm':
        // Switch credits the order when the test says so (state['confirm_credits'] lists references).
        $ref = (string) ($body['reference'] ?? '');
        if (in_array($ref, (array) ($state['confirm_credits'] ?? []), true)) {
            $state['statuses'][$ref] = 'PROCESSING';
            file_put_contents($stateFile, json_encode($state));
        }
        $ok(['reference' => $ref, 'status' => 'SUCCESSFUL']);
    case '/payment/status':
        if (isset($_GET['address'])) {
            $ok($state['by_address'][(string) $_GET['address']] ?? null);
        }
        $ref = (string) ($_GET['reference'] ?? '');
        $status = (string) ($state['statuses'][$ref] ?? ($state['status'] ?? 'down'));
        if ($status === 'down') {
            http_response_code(503);
            echo '{"success":false,"message":"Service unavailable"}';
            exit;
        }
        $ok(['reference' => $ref, 'status' => $status, 'type' => $state['type'] ?? 'OFFRAMP'] + ($state['payment'] ?? []));
    case '/swap/quote':
        $amount = (float) ($body['amount'] ?? 0);
        $ok([
            'expiry' => gmdate('c', time() + 300), 'settlement' => 'instant', 'channel' => 'SWAP', 'rate' => 0.999,
            'fee' => ['total' => 0.2, 'platform' => 0.2, 'developer' => 0, 'currency' => 'USDT'], 'fee_inclusive' => true,
            'source' => ['amount' => $amount, 'currency' => 'USDT'],
            'destination' => ['amount' => round($amount * 0.999 - 0.2, 6), 'currency' => 'USDC'],
        ]);
    case '/swap/initiate':
        if (!empty($state['swap_fail'])) {
            http_response_code(400);
            echo '{"success":false,"message":"Asset pair not supported"}';
            exit;
        }
        $amount = (float) ($body['amount'] ?? 0);
        $ok([
            'status' => 'AWAITING_DEPOSIT', 'type' => 'SWAP', 'reference' => $body['reference'] ?? '', 'rate' => 0.999,
            'fee' => ['total' => 0.7, 'platform' => 0.2, 'developer' => round($amount * (float) ($body['developer_fee'] ?? 0) / 100, 6), 'currency' => 'USDT'],
            'source' => ['amount' => $amount, 'currency' => 'USDT'],
            'destination' => ['amount' => round($amount * 0.99, 6), 'currency' => 'USDC'],
            'deposit' => ['amount' => $amount, 'address' => 'TXmockDepositAddress1111111111111111', 'asset' => $body['from_asset'] ?? '',
                'note' => ['Kindly send the exact amount to the wallet address to complete the transaction.', 'This dynamic wallet address has a 30 minutes expiry window and can only be used once.']],
        ]);
    case '/webhook/history':
        $items = $state['webhooks'] ?? [];
        if (!empty($_GET['status'])) {
            $items = array_values(array_filter($items, static fn ($w) => ($w['status'] ?? '') === $_GET['status']));
        }
        $ok(['data' => $items, 'page' => 1, 'limit' => 50, 'total' => count($items), 'pages' => 1]);
    case '/webhook/resend':
        $ok(['successful' => true]);
    case '/payment/summary':
        $ok($state['summary'] ?? null);
    case '/payment/history':
        $items = $state['history'] ?? [];
        if (!empty($_GET['search']) && !empty($state['history_search_works'])) {
            $items = array_values(array_filter($items, static fn ($p) => ($p['deposit']['address'] ?? '') === $_GET['search'] || ($p['reference'] ?? '') === $_GET['search']));
        } elseif (!empty($_GET['search'])) {
            $items = []; // like a search that only matches references
        }
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = max(1, (int) ($_GET['limit'] ?? 10));
        $ok(['data' => array_slice($items, ($page - 1) * $limit, $limit), 'page' => $page, 'limit' => $limit, 'total' => count($items), 'pages' => (int) ceil(count($items) / $limit)]);
    case '/coverage':
        if (($state['coverage'] ?? null) === 'down') {
            http_response_code(503);
            echo '{"success":false,"message":"Service unavailable"}';
            exit;
        }
        $ok($state['coverage'] ?? []);
    case '/developer/fees':
        $ok(['amount' => (float) ($state['fees'] ?? 0), 'currency' => 'USD']);
}
http_response_code(404);
echo '{"success":false,"message":"Not found"}';
