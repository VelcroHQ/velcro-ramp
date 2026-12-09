<?php

declare(strict_types=1);

/**
 * Cron-safe status poller.
 * Recommended cron: every 10 minutes.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../poll_helpers.php';
require_once __DIR__ . '/../routes/payment_links.php';
require_once __DIR__ . '/../routes/dedicated_addresses.php';
require_once __DIR__ . '/../deposit_watch.php';
require_once __DIR__ . '/../order_watch.php';
require_once __DIR__ . '/../email_series.php';

// Allow CLI access OR web access with valid admin key
$isCli = (php_sapi_name() === 'cli');
$key = (string) ($_GET['key'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));

if (!$isCli && !verifyAdminPassword($key)) {
    http_response_code(403);
    exit('Forbidden');
}

$lockFile = __DIR__ . '/../data/poll.lock';
$fp = fopen($lockFile, 'c');
if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
    echo "[" . gmdate('c') . "] Another poll is already running.\n";
    exit(0);
}

try {
    echo "[" . gmdate('c') . "] Starting poll...\n";
    @file_put_contents(__DIR__ . '/../data/.last_cron_run', json_encode(['time' => time(), 'source' => 'cli_cron']));
    runBackgroundPoller();
    $receipts = sendPendingReceipts(50);
    $seriesCampaign = emailSeriesTick(); // the automatic feature emails: starts today's when it's due
    $campaigns = sendCampaignBatch(100);
    $reminders = sendAbandonedOrderReminders(20);
    $disposable = refreshDisposableDomains(); // weekly: the throwaway-email list
    $stocked = hostfiTopUpAddressPool(); // keep HostFi deposit addresses ready before sells need them
    $linksReady = paymentLinksFinishSetup(); // payment links whose permanent address wasn't created at once
    $linksChecked = paymentLinksCheckPayments(); // in case a payment link webhook never arrived
    $dedicatedChecked = dedicatedCheckPayments(); // the same for dedicated addresses
    $watched = watchPermanentDeposits(60); // deposits on-chain that Switch hasn't credited (several close together)
    $watchedText = $watched ? implode(', ', array_map(static fn ($k, $v) => "{$k} {$v}", array_keys($watched), $watched)) : 'nothing new';
    $orders = watchOrderDeposits(30); // sells whose coins Switch missed (paid late, or not picked up)
    $pairsAsked = swapProbePairs(12); // which swap pairs Switch will price: customers are only offered those
    $watchedText .= "; sell deposits: checked {$orders['checked']}, seen {$orders['seen']}, sent to be credited {$orders['confirmed']}, credited {$orders['credited']}, given up {$orders['gave_up']}";
    echo "[" . gmdate('c') . "] Poll complete. Receipts sent: {$receipts}, reminders sent: {$reminders}, campaign emails sent: {$campaigns}, disposable-email list: {$disposable}, HostFi addresses requested: {$stocked}, payment links set up: {$linksReady}, payment link addresses checked: {$linksChecked}, dedicated addresses checked: {$dedicatedChecked}, swap pairs checked: {$pairsAsked}, deposit watch: {$watchedText}\n";
} finally {
    flock($fp, LOCK_UN);
    fclose($fp);
}
