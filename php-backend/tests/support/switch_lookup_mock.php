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

http_response_code(404);
echo json_encode(['success' => false, 'message' => "No mock for {$path}"]);
