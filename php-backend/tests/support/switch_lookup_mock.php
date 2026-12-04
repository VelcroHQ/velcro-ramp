<?php

declare(strict_types=1);

// Router for `php -S`, started by tests/paylinks_test.php: Switch's bank account name check.
// Account 0123456789 belongs to ADA LOVELACE; any other number isn't found.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];

if ($path === '/institution/lookup') {
    $acct = (string) ($body['beneficiary']['account_number'] ?? '');
    if ($acct === '0123456789') {
        echo json_encode(['success' => true, 'message' => 'Institution lookup successful', 'data' => [
            'account_name' => 'ADA LOVELACE', 'account_number' => $acct, 'bank_code' => (string) ($body['beneficiary']['bank_code'] ?? ''),
        ]]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Account not found']);
    exit;
}

http_response_code(404);
echo json_encode(['success' => false, 'message' => "No mock for {$path}"]);
