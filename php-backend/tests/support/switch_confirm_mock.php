<?php

declare(strict_types=1);

// Router for `php -S`, started by tests/confirm_test.php: a tiny Switch API.
// /payment/confirm always says the request went through ("SUCCESSFUL"), like the real one.
// /payment/status answers from the state file: {"status": "EXPIRED"} etc., or {"status": "down"} for a 503.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$stateFile = (string) getenv('SWITCH_MOCK_STATE');
$state = json_decode((string) @file_get_contents($stateFile), true) ?: [];
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');

if ($path === '/__test/set') {
    file_put_contents($stateFile, (string) file_get_contents('php://input'));
    echo '{"ok":true}';
    exit;
}
if ($path === '/payment/confirm') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    echo json_encode(['success' => true, 'message' => 'Success', 'data' => ['reference' => $body['reference'] ?? '', 'status' => 'SUCCESSFUL']]);
    exit;
}
if ($path === '/payment/status') {
    $status = (string) ($state['status'] ?? 'down');
    if ($status === 'down') {
        http_response_code(503);
        echo '{"success":false,"message":"Service unavailable"}';
        exit;
    }
    echo json_encode(['success' => true, 'data' => ['reference' => $_GET['reference'] ?? '', 'status' => $status, 'type' => 'OFFRAMP']]);
    exit;
}
http_response_code(404);
echo '{"success":false}';
