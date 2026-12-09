<?php

declare(strict_types=1);

// Router for `php -S`, started by tests/swap_access_test.php: Switch's swap quote, which refuses our key
// until the test opens it. POST /__test/set {"access": "closed"|"open"|"pair_error"} changes the answer.
// Every other request is counted in <state>.log so the test can see when Velcro asked.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$stateFile = (string) getenv('SWITCH_MOCK_STATE');
$state = json_decode((string) @file_get_contents($stateFile), true) ?: [];
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
header('Content-Type: application/json');

if ($path === '/__test/set') {
    file_put_contents($stateFile, json_encode(array_merge($state, $body)));
    echo '{"ok":true}';
    exit;
}
if ($path === '/__test/count') {
    echo json_encode(['count' => count(array_filter(explode("\n", (string) @file_get_contents($stateFile . '.log'))))]);
    exit;
}
file_put_contents($stateFile . '.log', $path . "\n", FILE_APPEND);

$access = (string) ($state['access'] ?? 'closed');
if ($path === '/swap/quote' || $path === '/swap/initiate') {
    if ($access === 'closed') {
        http_response_code(401);
        echo '{"success":false,"message":"Access key not enabled for SWAP","data":null}';
        exit;
    }
    if ($access === 'pair_error') {
        http_response_code(400);
        echo '{"success":false,"message":"amount must be greater than 0 for the selected corridor","data":null}';
        exit;
    }
    // Pairs Switch refuses ("refuse": ["from>to", ...]) or fails on ("fail": [...]), for tests/swap_pairs_test.php.
    $pair = ($body['from_asset'] ?? '') . '>' . ($body['to_asset'] ?? '');
    if (in_array($pair, (array) ($state['refuse'] ?? []), true)) {
        http_response_code(400);
        echo '{"success":false,"message":"Swap corridor not supported","data":null}';
        exit;
    }
    if (in_array($pair, (array) ($state['fail'] ?? []), true)) {
        http_response_code(500);
        echo '{"success":false,"message":"Internal server error","data":null}';
        exit;
    }
    $amount = (float) ($body['amount'] ?? 0);
    echo json_encode(['success' => true, 'data' => [
        'expiry' => gmdate('c', time() + 300), 'rate' => 0.999,
        'source' => ['amount' => $amount, 'currency' => 'USDC'],
        'destination' => ['amount' => round($amount * 0.999, 6), 'currency' => 'USDC'],
    ]]);
    exit;
}
http_response_code(404);
echo '{"status":404,"message":"Resource does not exist","data":null}';
