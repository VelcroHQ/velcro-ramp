<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Order currency checks against an in-memory SQLite DB (no MySQL needed): Switch status updates must
 * never store the coin (USDT) as an order's fiat currency, and old rows that got it are repaired.
 * Run with: php tests/currency_test.php
 */

$tmp = sys_get_temp_dir() . '/velcro_currency_test_' . getmypid();
@mkdir($tmp . '/data', 0777, true);
define('BASE_PATH', $tmp);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../emails.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', static fn (): string => gmdate('Y-m-d H:i:s'), 0);
(new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $pdo);
$pdo->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY, reference TEXT UNIQUE, switch_reference TEXT, type TEXT, status TEXT,
    country TEXT, currency TEXT, asset TEXT, channel TEXT, amount REAL, rate REAL, fee_developer REAL, source_amount REAL, source_currency TEXT,
    destination_amount REAL, destination_currency TEXT, hash TEXT, explorer_url TEXT, meta TEXT, email TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, action TEXT, ip TEXT, user_agent TEXT, details TEXT)');

$failed = 0;
function check(bool $ok, string $msg): void
{
    global $failed;
    echo ($ok ? '✅' : '❌') . " {$msg}\n";
    $failed += $ok ? 0 : 1;
}
function row(string $ref): array
{
    return Database::selectOne('SELECT * FROM `transactions` WHERE `reference` = :r', ['r' => $ref]) ?: [];
}

// --- helpers ---
check(isFiatCurrency('ngn') && isFiatCurrency('GHS') && !isFiatCurrency('USDT') && !isFiatCurrency('SOL') && !isFiatCurrency(null), 'fiat codes are told apart from coins');
check(txFiatCurrency(['type' => 'ONRAMP', 'currency' => 'USDT', 'source_currency' => 'NGN']) === 'NGN', 'buy with coin in currency reads the source fiat');
check(txFiatCurrency(['type' => 'ONRAMP', 'currency' => 'USDT']) === 'NGN', 'buy with nothing usable falls back to NGN');
check(txFiatCurrency(['type' => 'ONRAMP', 'currency' => 'GHS']) === 'GHS', 'a real fiat currency is kept');
check(txFiatCurrency(['type' => 'OFFRAMP', 'currency' => 'USDT', 'destination_currency' => 'KES']) === 'KES', 'sell reads the payout fiat');

// --- a Switch status update on a buy keeps NGN ---
$pdo->exec("INSERT INTO transactions (reference, switch_reference, type, status, currency, asset, amount, created_at)
    VALUES ('buy-1', 'sw-1', 'ONRAMP', 'AWAITING_DEPOSIT', 'NGN', 'solana:usdt', 5000, '2026-12-03 10:00:00')");
updateSwitchTransactionFromData('sw-1', [
    'id' => 'sw-1', 'type' => 'ONRAMP', 'status' => 'COMPLETED', 'rate' => 1466,
    'source' => ['amount' => 5000, 'currency' => 'NGN'],
    'destination' => ['amount' => 3.41, 'currency' => 'USDT'],
]);
$r = row('buy-1');
check($r['status'] === 'COMPLETED', 'buy update applied');
check($r['currency'] === 'NGN', 'buy keeps NGN after Switch says destination currency is USDT (was overwritten before)');
check($r['destination_currency'] === 'USDT' && $r['source_currency'] === 'NGN', 'coin and fiat still recorded on their own sides');

// A payload with no fiat anywhere leaves the stored currency alone
updateSwitchTransactionFromData('sw-1', ['id' => 'sw-1', 'type' => 'ONRAMP', 'status' => 'COMPLETED', 'destination' => ['amount' => 3.41, 'currency' => 'USDT']]);
check(row('buy-1')['currency'] === 'NGN', 'update without any fiat code does not touch currency');

// --- a sell still records its payout currency ---
$pdo->exec("INSERT INTO transactions (reference, switch_reference, type, status, currency, asset, amount, created_at)
    VALUES ('sell-1', 'sw-2', 'OFFRAMP', 'AWAITING_DEPOSIT', 'NGN', 'solana:usdt', 50, '2026-12-03 10:00:00')");
updateSwitchTransactionFromData('sw-2', [
    'id' => 'sw-2', 'type' => 'OFFRAMP', 'status' => 'COMPLETED',
    'source' => ['amount' => 50, 'currency' => 'USDT'],
    'destination' => ['amount' => 72000, 'currency' => 'NGN'],
]);
check(row('sell-1')['currency'] === 'NGN', 'sell keeps its payout currency');

// --- repair of rows damaged before the fix ---
$pdo->exec("INSERT INTO transactions (reference, type, status, currency, source_currency, destination_currency, amount) VALUES
    ('old-buy-ngn', 'ONRAMP', 'COMPLETED', 'USDT', 'NGN', 'USDT', 5000),
    ('old-buy-ghs', 'ONRAMP', 'COMPLETED', 'USDC', 'GHS', 'USDC', 300),
    ('old-buy-none', 'ONRAMP', 'COMPLETED', 'USDT', NULL, NULL, 9990),
    ('old-sell', 'OFFRAMP', 'COMPLETED', 'USDT', 'USDT', 'KES', 20),
    ('fine-buy', 'ONRAMP', 'COMPLETED', 'NGN', 'NGN', 'USDT', 1475)");
repairOrderCurrencies();
check(row('old-buy-ngn')['currency'] === 'NGN', 'repair: buy gets NGN back from source_currency');
check(row('old-buy-ghs')['currency'] === 'GHS', 'repair: buy in cedis gets GHS');
check(row('old-buy-none')['currency'] === 'NGN', 'repair: buy with no fiat recorded defaults to NGN');
check(row('old-sell')['currency'] === 'KES', 'repair: sell gets its payout currency');
check(row('fine-buy')['currency'] === 'NGN' && row('buy-1')['currency'] === 'NGN', 'repair: correct rows untouched');
check(file_exists($tmp . '/data/.currency_repair_v1'), 'repair runs once (flag written)');
$pdo->exec("UPDATE transactions SET currency = 'USDT' WHERE reference = 'fine-buy'");
repairOrderCurrencies();
check(row('fine-buy')['currency'] === 'USDT', 'repair does not run a second time');

// --- receipts label naira as naira even if a row still carries the coin ---
[, $html] = receiptEmail(['type' => 'ONRAMP', 'status' => 'COMPLETED', 'currency' => 'USDT', 'source_currency' => 'NGN', 'asset' => 'solana:usdt',
    'amount' => 5000, 'destination_amount' => 3.41, 'reference' => 'buy-x', 'email' => 'a@example.com', 'wallet_address' => 'Wallet1', 'created_at' => '2026-12-03 10:00:00']);
check(str_contains($html, '₦5,000.00') && !str_contains($html, 'USDT 5,000'), 'buy receipt shows ₦5,000.00, not USDT 5,000');

array_map('unlink', array_filter(glob($tmp . '/data/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
@rmdir($tmp . '/data');
@rmdir($tmp);

echo $failed === 0 ? "\nAll currency checks passed.\n" : "\n{$failed} currency check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
