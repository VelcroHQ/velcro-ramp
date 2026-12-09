<?php

declare(strict_types=1);

/**
 * Branded email layout + transaction receipts.
 * Tables and inline styles: the only markup Gmail, Outlook and Apple Mail all render the same way.
 */

const EMAIL_SITE_URL = 'https://ramp.usevelcro.com';
const MERCHANT_SITE_URL = 'https://merchant.usevelcro.com';
const GOAT_SITE_URL = 'https://goat.usevelcro.com';

/**
 * Renders the branded email. Every value is plain text (escaped here).
 *
 * @param array{
 *   title: string, preheader?: string, eyebrow?: string, intro?: string, code?: string,
 *   amount?: array{0: string, 1: string}, rows?: array<int, array{0: string, 1: string, 2?: bool}>,
 *   cta?: array{0: string, 1: string}, outro?: string
 * } $o
 * @return array{0: string, 1: string} [html, text]
 */
function renderEmail(array $o): array
{
    $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $font = "font-family:Inter,-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $mono = "font-family:'SFMono-Regular',Menlo,Consolas,monospace;";

    $body = '';
    if (!empty($o['eyebrow'])) {
        $body .= '<p style="margin:0 0 10px;font-size:12px;font-weight:700;letter-spacing:0.12em;text-transform:uppercase;color:#6f8f1f;">' . $e($o['eyebrow']) . '</p>';
    }

    if (!empty($o['image_url'])) {
        $imgSrc = $e($o['image_url']);
        $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr><td align="center">'
            . '<img src="' . $imgSrc . '" alt="" style="width:100%;max-width:100%;height:auto;border-radius:12px;display:block;border:0;">'
            . '</td></tr></table>';
    }

    $body .= '<h1 style="margin:0;font-size:24px;line-height:1.3;font-weight:800;color:#0D0D59;">' . $e($o['title']) . '</h1>';
    if (!empty($o['intro'])) {
        $body .= '<p style="margin:12px 0 0;font-size:15px;line-height:1.6;color:#4b5563;">' . $e($o['intro']) . '</p>';
    }
    foreach ($o['paragraphs'] ?? [] as $p) {
        $trimmed = trim($p);
        if (preg_match('/^!\[(.*?)\]\((https?:\/\/[^\s\)]+)\)$/i', $trimmed, $m)) {
            $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0;"><tr><td align="center">'
                . '<img src="' . $e($m[2]) . '" alt="' . $e($m[1]) . '" style="max-width:100%;height:auto;border-radius:10px;display:block;border:0;">'
                . '</td></tr></table>';
        } else {
            $parsed = preg_replace_callback('/!\[(.*?)\]\((https?:\/\/[^\s\)]+)\)/i', function ($m) use ($e) {
                return '<img src="' . $e($m[2]) . '" alt="' . $e($m[1]) . '" style="max-width:100%;height:auto;border-radius:8px;display:inline-block;margin:6px 0;border:0;">';
            }, $e($p));
            $body .= '<p style="margin:14px 0 0;font-size:15px;line-height:1.7;color:#374151;">' . nl2br($parsed) . '</p>';
        }
    }
    if (!empty($o['amount'])) {
        $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:28px;"><tr><td align="center" style="padding:22px 16px;border-radius:16px;background:#f6f9ec;">'
            . '<p style="margin:0;font-size:13px;color:#6b7280;">' . $e($o['amount'][0]) . '</p>'
            . '<p style="margin:6px 0 0;font-size:30px;line-height:1.2;font-weight:800;letter-spacing:-0.02em;color:#0D0D59;">' . $e($o['amount'][1]) . '</p>'
            . '</td></tr></table>';
    }
    if (!empty($o['code'])) {
        $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:28px;"><tr><td align="center" style="padding:20px 12px;border-radius:14px;background:#f6f9ec;border:1px dashed #c9dd8f;' . $mono . 'font-size:34px;font-weight:800;letter-spacing:10px;color:#0D0D59;">'
            . $e($o['code']) . '</td></tr></table>';
    }
    if (!empty($o['rows'])) {
        $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:24px;border-top:1px solid #eef0f4;">';
        foreach ($o['rows'] as $r) {
            $valueFont = !empty($r[2]) ? $mono . 'font-size:13px;word-break:break-all;' : 'font-size:14px;';
            $body .= '<tr><td style="padding:12px 0;border-bottom:1px solid #eef0f4;font-size:14px;color:#6b7280;white-space:nowrap;">' . $e($r[0]) . '</td>'
                . '<td align="right" style="padding:12px 0 12px 16px;border-bottom:1px solid #eef0f4;' . $valueFont . 'font-weight:600;color:#0D0D59;">' . $e($r[1]) . '</td></tr>';
        }
        $body .= '</table>';
    }
    if (!empty($o['cta'])) {
        $body .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:28px;"><tr><td bgcolor="#A8CF45" style="border-radius:12px;">'
            . '<a href="' . $e($o['cta'][1]) . '" style="display:inline-block;padding:14px 26px;' . $font . 'font-size:15px;font-weight:700;color:#0D0D59;text-decoration:none;">' . $e($o['cta'][0]) . ' &rarr;</a>'
            . '</td></tr></table>';
    }
    if (!empty($o['outro'])) {
        $body .= '<p style="margin:24px 0 0;font-size:13px;line-height:1.6;color:#9ca3af;">' . $e($o['outro']) . '</p>';
    }

    // A merchant store's email: its logo, name and colour up top, "Powered by Velcro" below.
    $store = is_array($o['store'] ?? null) ? $o['store'] : null;
    $accent = $store && preg_match('/^#[0-9a-f]{6}$/i', (string) ($store['color'] ?? '')) ? $store['color'] : '#A8CF45';
    if ($store) {
        $logo = (string) ($store['logo'] ?? '');
        $logoUrl = $logo !== '' ? (str_starts_with($logo, 'http') ? $logo : EMAIL_SITE_URL . $logo) : '';
        $header = '<tr><td style="padding:0 4px 18px;' . $font . '"><table role="presentation" cellpadding="0" cellspacing="0"><tr>'
            . ($logoUrl !== '' ? '<td style="padding-right:10px;"><img src="' . $e($logoUrl) . '" width="36" height="36" alt="" style="display:block;border:0;border-radius:10px;"></td>' : '')
            . '<td style="font-size:17px;font-weight:700;color:#0d0d59;">' . $e((string) $store['name']) . '</td></tr></table></td></tr>';
        $footer = $e((string) $store['name']) . ' &middot; Powered by <a href="' . EMAIL_SITE_URL . '" style="color:#6b7280;text-decoration:underline;">Velcro</a>';
    } else {
        $header = '<tr><td style="padding:0 4px 18px;"><img src="' . EMAIL_SITE_URL . '/velcro_logo.png" width="112" alt="Velcro" style="display:block;border:0;height:auto;"></td></tr>';
        $footer = 'Velcro &middot; Crypto to your bank account, and back<br><a href="' . EMAIL_SITE_URL . '" style="color:#6b7280;text-decoration:underline;">ramp.usevelcro.com</a>';
    }

    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light only"><title>' . $e($o['title']) . '</title>'
        . '<style>@media (max-width:600px){.card-pad{padding:28px 22px !important}}</style></head>'
        . '<body style="margin:0;padding:0;background:#f3f4f7;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $e($o['preheader'] ?? $o['title']) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f7;"><tr><td align="center" style="padding:32px 16px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;">'
        . $header
        . '<tr><td style="background:#ffffff;border:1px solid #e7e8ee;border-radius:20px;overflow:hidden;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="height:6px;line-height:6px;font-size:0;background:' . $accent . ';">&nbsp;</td></tr>'
        . '<tr><td class="card-pad" style="padding:36px;' . $font . '">' . $body . '</td></tr></table>'
        . '</td></tr>'
        . ($store ? '' : '<tr><td align="center" style="padding:26px 8px 0;">' . emailSocialRow() . '</td></tr>')
        . '<tr><td align="center" style="padding:14px 8px 0;' . $font . 'font-size:12px;line-height:1.6;color:#9ca3af;">'
        . $footer
        . (!empty($o['unsubscribe']) ? '<br>Don\'t want these emails? <a href="' . $e($o['unsubscribe']) . '" style="color:#6b7280;text-decoration:underline;">Unsubscribe</a>' : '')
        . '</td></tr></table></td></tr></table></body></html>';

    $text = [];
    if (!empty($o['image_url'])) {
        $text[] = '[Image: ' . $o['image_url'] . ']';
    }
    $text[] = $o['title'];
    if (!empty($o['intro'])) {
        $text[] = $o['intro'];
    }
    foreach ($o['paragraphs'] ?? [] as $p) {
        $text[] = $p;
    }
    if (!empty($o['amount'])) {
        $text[] = $o['amount'][0] . ': ' . $o['amount'][1];
    }
    if (!empty($o['code'])) {
        $text[] = 'Code: ' . $o['code'];
    }
    foreach ($o['rows'] ?? [] as $r) {
        $text[] = $r[0] . ': ' . $r[1];
    }
    if (!empty($o['cta'])) {
        $text[] = $o['cta'][0] . ': ' . $o['cta'][1];
    }
    if (!empty($o['outro'])) {
        $text[] = $o['outro'];
    }
    $text[] = ($store ? "--\n{$store['name']} · Powered by Velcro\n" : "--\nVelcro · Crypto to your bank account, and back\n") . EMAIL_SITE_URL . (!empty($o['unsubscribe']) ? "\nUnsubscribe: " . $o['unsubscribe'] : '');

    return [$html, implode("\n\n", $text)];
}

/** Social icons (PNGs in /email-assets; email apps don't render SVG). */
function emailSocialRow(): string
{
    $links = [
        'facebook' => 'https://www.facebook.com/share/189TAeNGS4/',
        'x' => 'https://x.com/usevelcro',
        'instagram' => 'https://www.instagram.com/usevelcro',
        'linkedin' => 'https://www.linkedin.com/company/velcrohq/',
    ];
    $cells = '';
    foreach ($links as $name => $url) {
        $cells .= '<td style="padding:0 6px;"><a href="' . $url . '" target="_blank"><img src="' . EMAIL_SITE_URL . '/email-assets/' . $name . '.png" width="32" height="32" alt="' . ucfirst($name) . '" style="display:block;border:0;"></a></td>';
    }
    return '<table role="presentation" cellpadding="0" cellspacing="0"><tr>' . $cells . '</tr></table>';
}

// ─── Transaction receipts ───

/** @return array{0: string, 1: string} [label, explorer tx url or ''] */
function receiptChain(array $t): array
{
    $asset = (string) $t['asset'];
    $chain = str_contains($asset, ':') ? strtolower(explode(':', $asset)[0]) : 'solana'; // PAJ assets are bare symbols on Solana
    $labels = ['bitcoin' => 'Bitcoin', 'solana' => 'Solana', 'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'base' => 'Base', 'polygon' => 'Polygon', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism', 'avalanche' => 'Avalanche'];
    $explorers = ['bitcoin' => 'https://mempool.space/tx/', 'solana' => 'https://solscan.io/tx/', 'ethereum' => 'https://etherscan.io/tx/', 'bsc' => 'https://bscscan.com/tx/', 'polygon' => 'https://polygonscan.com/tx/', 'arbitrum' => 'https://arbiscan.io/tx/', 'base' => 'https://basescan.org/tx/', 'tron' => 'https://tronscan.org/#/transaction/', 'optimism' => 'https://optimistic.etherscan.io/tx/', 'avalanche' => 'https://snowtrace.io/tx/'];
    $hash = (string) ($t['hash'] ?? '');
    $url = (string) ($t['explorer_url'] ?? '') ?: ($hash !== '' && isset($explorers[$chain]) ? $explorers[$chain] . $hash : '');
    return [$labels[$chain] ?? ucfirst($chain), $url];
}

/** @return array{0: string, 1: string, 2: string} [subject, html, text] */
function receiptEmail(array $t): array
{
    $asset = (string) $t['asset'];
    $symbol = strtoupper(str_contains($asset, ':') ? explode(':', $asset)[1] : $asset);
    $curr = txFiatCurrency($t);
    $fiat = static fn ($v): string => formatFiatAmount($v, $curr);
    $crypto = static fn ($v): string => rtrim(rtrim(number_format((float) $v, 6, '.', ','), '0'), '.') . ' ' . $symbol;
    $short = static fn (string $s): string => strlen($s) > 18 ? substr($s, 0, 8) . '…' . substr($s, -6) : $s;
    $isPaj = strtoupper((string) ($t['channel'] ?? '')) === 'PAJ';
    [$chainLabel, $explorer] = receiptChain($t);
    $date = date('j M Y, g:i A', strtotime((string) ($t['updated_at'] ?? $t['created_at'] ?? 'now')) ?: time());
    $ref = (string) $t['reference'];

    if (strtoupper((string) $t['type']) === 'ONRAMP') {
        $received = (float) ($t['destination_amount'] ?? 0) > 0 ? $crypto($t['destination_amount']) : $symbol;
        $rows = [['You paid', $fiat($t['amount'])], ['Network', $chainLabel]];
        if (!empty($t['wallet_address'])) {
            $rows[] = ['Wallet', $short((string) $t['wallet_address']), true];
        }
        if (!empty($t['hash'])) {
            $rows[] = ['Transaction', $short((string) $t['hash']), true];
        }
        $rows[] = ['Reference', $short($ref), true];
        $rows[] = ['Date', $date];
        $subject = "Receipt: {$received} delivered";
        [$html, $text] = renderOrderEmail($t, [
            'preheader' => "Your {$received} has arrived in your wallet.",
            'eyebrow' => 'Receipt',
            'title' => 'Your crypto has arrived',
            'intro' => "We've sent {$received} to your wallet. Thanks for using Velcro.",
            'amount' => ['You received', $received],
            'rows' => $rows,
            'cta' => $explorer !== '' ? ['View on explorer', $explorer] : ['Open Velcro', EMAIL_SITE_URL],
            'outro' => 'Keep this email as your receipt. Questions? Tap the help button on ramp.usevelcro.com.',
        ]);
        return [$subject, $html, $text];
    }

    // Sell: PAJ stores the fiat amount in `amount`; Switch stores crypto in `amount` and the fiat payout in destination_amount.
    $paid = $isPaj ? $t['amount'] : ($t['destination_amount'] ?? null);
    $currWord = ($curr === 'NGN') ? 'Naira' : $curr;
    $received = $paid !== null && (float) $paid > 0 ? $fiat($paid) : $currWord;
    $ben = is_array($t['beneficiary'] ?? null) ? $t['beneficiary'] : (json_decode((string) ($t['beneficiary'] ?? ''), true) ?: []);
    $banks = ['100004' => 'OPay', '000014' => 'Access Bank', '000013' => 'GTBank', '000015' => 'Zenith Bank', '000016' => 'First Bank', '000004' => 'UBA', '000007' => 'Fidelity Bank', '000017' => 'Wema Bank', '090286' => 'Safehaven MFB', '100033' => 'PalmPay', '100026' => 'Kuda Bank'];
    $bank = (string) ($ben['bank_name'] ?? $ben['bankName'] ?? $ben['institution'] ?? ($banks[$ben['bank_code'] ?? ''] ?? ''));
    $account = (string) ($ben['account_number'] ?? $ben['accountNumber'] ?? '');
    $rows = [];
    if (!$isPaj && (float) $t['amount'] > 0) {
        $rows[] = ['You sold', $crypto($t['amount'])];
    }
    if ($bank !== '') {
        $rows[] = ['Account / Bank', $bank];
    }
    if ($account !== '') {
        $holder = (string) ($ben['holder_name'] ?? '');
        $rows[] = ['Account', '•••• ' . substr($account, -4) . ($holder !== '' && $holder !== 'Customer' ? ' · ' . $holder : '')];
    }
    $rows[] = ['Reference', $short($ref), true];
    $rows[] = ['Date', $date];
    $subject = "Receipt: {$received} sent to your account";
    [$html, $text] = renderOrderEmail($t, [
        'preheader' => "Your {$received} payout is complete.",
        'eyebrow' => 'Receipt',
        'title' => 'Your payout is complete',
        'intro' => "We've sent {$received} to your account" . ($bank !== '' ? " at {$bank}" : '') . '. It usually lands within minutes.',
        'amount' => ['You received', $received],
        'rows' => $rows,
        'cta' => ['Open Velcro', EMAIL_SITE_URL],
        'outro' => "Keep this email as your receipt. If the money hasn't arrived within an hour, contact us from the help button on ramp.usevelcro.com with your reference.",
    ]);
    return [$subject, $html, $text];
}

/** Adds receipt tracking. Orders already completed at migration time are marked sent so nobody gets old receipts. */
function ensureReceiptSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.receipt_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    try {
        Database::pdo()->exec('ALTER TABLE `transactions` ADD COLUMN `receipt_sent_at` DATETIME DEFAULT NULL');
        Database::pdo()->exec("UPDATE `transactions` SET `receipt_sent_at` = NOW(), `updated_at` = `updated_at` WHERE `status` = 'COMPLETED'");
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1060) { // 1060: column already exists
            throw $e;
        }
    }
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

/** How long a sell order stays open: the HostFi order's own timer (BTC 2 hours), else 60 minutes. */
function orderWindowLabel(array $t): string
{
    $meta = is_array($t['meta'] ?? null) ? $t['meta'] : (json_decode((string) ($t['meta'] ?? ''), true) ?: []);
    $min = (int) ($meta['hostfi']['timer_minutes'] ?? 60);
    return $min >= 120 && $min % 60 === 0 ? ($min / 60) . ' hours' : max(1, $min) . ' minutes';
}

/** @return array{0: string, 1: string, 2: string} [subject, html, text] */
/**
 * A mobile money buy with no bank account to pay into: Switch bills the buyer's own wallet.
 * Returns that wallet as "MTN · 0241234567", or null for every other order.
 */
function momoPayerLabel(array $t): ?string
{
    if (strtoupper((string) ($t['type'] ?? '')) !== 'ONRAMP'
        || strtoupper((string) ($t['channel'] ?? '')) !== 'MOBILEMONEY'
        || !empty($t['deposit_account_number'])) {
        return null;
    }
    $meta = is_array($t['meta'] ?? null) ? $t['meta'] : (json_decode((string) ($t['meta'] ?? ''), true) ?: []);
    $p = is_array($meta['payer'] ?? null) ? $meta['payer'] : [];
    $label = trim(((string) ($p['mobile_network'] ?? '')) . ' · ' . ((string) ($p['mobile_number'] ?? '')), ' ·');
    return $label !== '' ? $label : 'your mobile money wallet';
}

function orderInitiatedEmail(array $t): array
{
    $asset = (string) ($t['asset'] ?? 'USDT');
    $symbol = strtoupper(str_contains($asset, ':') ? explode(':', $asset)[1] : $asset);
    $curr = txFiatCurrency($t);
    $fiat = static fn ($v): string => formatFiatAmount($v, $curr);
    $crypto = static fn ($v): string => rtrim(rtrim(number_format((float) $v, 6, '.', ','), '0'), '.') . ' ' . $symbol;
    $short = static fn (string $s): string => strlen($s) > 18 ? substr($s, 0, 8) . '…' . substr($s, -6) : $s;
    [$chainLabel] = receiptChain($t);
    $ref = (string) $t['reference'];

    if (strtoupper((string) $t['type']) === 'ONRAMP') {
        $expected = (float) ($t['destination_amount'] ?? 0) > 0 ? $crypto($t['destination_amount']) : $symbol;
        $fiatPay = $fiat($t['amount']);
        $bankName = (string) ($t['deposit_bank_name'] ?? '-');
        $accountNum = (string) ($t['deposit_account_number'] ?? '-');
        $accountName = (string) ($t['deposit_account_name'] ?? 'Velcro Checkout');
        $momo = momoPayerLabel($t);

        $rows = $momo !== null ? [
            ['Amount to approve', $fiatPay],
            ['Crypto to receive', $expected],
            ['Paying from', $momo],
            ['Validity Window', '60 minutes'],
        ] : [
            ['Amount to transfer', $fiatPay],
            ['Crypto to receive', $expected],
            ['Bank Name', $bankName],
            ['Account Number', $accountNum],
            ['Account Name', $accountName],
            ['Validity Window', '60 minutes'],
        ];
        if (!empty($t['wallet_address'])) {
            $rows[] = ['Receiving Wallet', $short((string) $t['wallet_address']), true];
        }
        $rows[] = ['Reference', $short($ref), true];

        $subject = $momo !== null ? "Order started: approve {$fiatPay} for {$expected}" : "Order started: pay {$fiatPay} for {$expected}";
        [$html, $text] = renderOrderEmail($t, $momo !== null ? [
            'preheader' => "Approve the {$fiatPay} mobile money request within 60 minutes to complete your order.",
            'eyebrow' => 'Order started',
            'title' => 'Complete your order',
            'intro' => "We've created your order. Approve the {$fiatPay} mobile money request on your phone ({$momo}) within 60 minutes. Once it's paid, {$expected} will be sent to your wallet automatically.",
            'amount' => ['Approve exactly', $fiatPay],
            'rows' => $rows,
            'cta' => ['View Order Status', EMAIL_SITE_URL],
            'outro' => 'If no prompt appeared on your phone, open your order on Velcro for the payment steps.',
        ] : [
            'preheader' => "Please transfer {$fiatPay} within 60 minutes to complete your order.",
            'eyebrow' => 'Order started',
            'title' => 'Complete your order',
            'intro' => "We've created your order. Please transfer {$fiatPay} to the dedicated account below within 60 minutes. Once detected, {$expected} will be sent to your wallet automatically.",
            'amount' => ['Transfer exactly', $fiatPay],
            'rows' => $rows,
            'cta' => ['View Order Status', EMAIL_SITE_URL],
            'outro' => 'Make sure to transfer from an account in your name within 60 minutes. Once your transfer is sent, your crypto will be delivered automatically.',
        ]);
        return [$subject, $html, $text];
    }

    // Sell / OFFRAMP
    $cryptoAmt = (float) ($t['amount'] ?? 0) > 0 ? $crypto($t['amount']) : $symbol;
    $payoutFiat = (float) ($t['destination_amount'] ?? 0) > 0 ? $fiat($t['destination_amount']) : $curr;
    $depositAddress = (string) ($t['deposit_address'] ?? '-');
    $window = orderWindowLabel($t);
    $isHostfi = strtoupper((string) ($t['channel'] ?? '')) === 'HOSTFI';
    $payoutWord = $isHostfi ? "about {$payoutFiat}" : $payoutFiat; // HostFi's final amount is set when the deposit confirms
    $open = $isHostfi && (float) ($t['amount'] ?? 0) <= 0; // HostFi orders take any amount; the payout follows what arrives
    if ($open) {
        $currWord = ($curr === 'NGN') ? 'your naira' : "your {$curr}";
        $payoutFiat = $payoutWord = $currWord;
    }

    $ben = is_array($t['beneficiary'] ?? null) ? $t['beneficiary'] : (json_decode((string) ($t['beneficiary'] ?? ''), true) ?: []);
    $bank = (string) ($ben['bank_name'] ?? $ben['bankName'] ?? $ben['institution'] ?? '');
    $account = (string) ($ben['account_number'] ?? $ben['accountNumber'] ?? '');

    $rows = [
        ['Amount to send', $open ? 'Any amount' : $cryptoAmt],
        ['Network', $chainLabel],
        ['Deposit Address', $depositAddress, true],
        ...(!empty($t['deposit_note']) ? [['Memo / tag (required)', preg_replace('/^Memo:\s*/', '', (string) $t['deposit_note']), true]] : []),
        ...($open ? [] : [[$isHostfi ? 'Estimated payout' : 'Payout Amount', $payoutFiat]]),
        ['Validity Window', $window],
    ];
    if ($bank !== '') {
        $rows[] = ['Payout Bank', $bank];
    }
    if ($account !== '') {
        $rows[] = ['Account', '•••• ' . substr($account, -4)];
    }
    $rows[] = ['Reference', $short($ref), true];

    $subject = "Order started: send {$cryptoAmt} to get {$payoutFiat}";
    [$html, $text] = renderOrderEmail($t, [
        'preheader' => "Send {$cryptoAmt} to deposit address within {$window} to receive payout.",
        'eyebrow' => 'Order started',
        'title' => 'Send your crypto to get paid',
        'intro' => "We've created your order. Please send {$cryptoAmt} on the {$chainLabel} network to the deposit address below within {$window}. Once confirmed, {$payoutWord} will be sent directly to your bank account.",
        'amount' => $open ? ['Send', "Any amount of {$symbol}"] : ['Send exactly', $cryptoAmt],
        'rows' => $rows,
        'cta' => ['View Order Status', EMAIL_SITE_URL],
        'outro' => "Please send within {$window}. Only send {$symbol} on the {$chainLabel} network. Sending to the wrong network may result in loss of funds.",
    ]);
    return [$subject, $html, $text];
}

/**
 * The store an order was placed on, for its emails: the merchant row and its branding. Null for a
 * normal Velcro order.
 *
 * @return array{merchant:array,brand:array,url:string}|null
 */
function orderStore(array $t): ?array
{
    static $cache = [];
    $id = (int) ($t['merchant_id'] ?? 0);
    if ($id <= 0 || !function_exists('storeBranding')) {
        return null;
    }
    if (!array_key_exists($id, $cache)) {
        $m = Database::safeSelect('SELECT * FROM `merchants` WHERE `id` = :id', ['id' => $id], [])[0] ?? null;
        $cache[$id] = $m ? ['merchant' => $m, 'brand' => storeBranding($m), 'url' => EMAIL_SITE_URL . '/m/' . $m['slug']] : null;
    }
    return $cache[$id];
}

/** renderEmail for a customer's order email: in the store's name ("Powered by Velcro") when it's a store order. */
function renderOrderEmail(array $t, array $o): array
{
    $s = orderStore($t);
    if ($s) {
        $o['store'] = $s['brand'];
        if (!empty($o['cta']) && str_starts_with((string) $o['cta'][1], EMAIL_SITE_URL) && !str_contains((string) $o['cta'][1], '/goat')) {
            $o['cta'] = [str_replace([' on Velcro', 'Open Velcro'], ['', 'Open ' . $s['brand']['name']], (string) $o['cta'][0]), $s['url']];
        }
        foreach (['intro', 'outro'] as $k) {
            if (isset($o[$k])) {
                $o[$k] = str_replace(['History on Velcro', 'on Velcro'], ['My orders on ' . $s['brand']['name'], 'on ' . $s['brand']['name']], (string) $o[$k]);
            }
        }
    }
    return renderEmail($o);
}

/** Sender name for a customer's order email: "Northline Exchange via Velcro" on store orders. */
function orderFromName(array $t): string
{
    $s = orderStore($t);
    return $s ? $s['brand']['name'] . ' via Velcro' : 'Velcro';
}

/**
 * Tells the merchant when one of their customers' orders needs attention (failed, held for review,
 * unconfirmed). Velcro handles it; the merchant hears so they can reassure their customer.
 */
function notifyMerchantOrderIssue(array $t, string $what): void
{
    $s = orderStore($t);
    if (!$s || !function_exists('merchantMail') || !isValidEmail((string) $s['merchant']['email'])) {
        return;
    }
    $buy = strtoupper((string) ($t['type'] ?? '')) === 'ONRAMP';
    $asset = (string) ($t['asset'] ?? '');
    $coin = strtoupper(str_contains($asset, ':') ? explode(':', $asset)[1] : $asset);
    $customer = (string) ($t['email'] ?? '') ?: 'a customer';
    $curr = txFiatCurrency($t);
    try {
        merchantMail((string) $s['merchant']['email'], "{$s['brand']['name']}: a customer's order {$what}", [
            'preheader' => "{$customer}'s {$coin} order (" . ($buy ? 'bank to crypto' : 'crypto to bank') . ") {$what}. We're on it.",
            'eyebrow' => 'Order update',
            'title' => "A customer's order {$what}",
            'intro' => "One of your customers' orders {$what}. Velcro's team is handling it and your customer's money is safe. "
                . "If they reach out to you, let them know it's being looked into; they'll get an email from us when it's sorted.",
            'rows' => [
                ['Customer', $customer],
                ['Order', $coin . ($buy ? ', bank to crypto' : ', crypto to bank')],
                ['Amount', $buy ? formatFiatAmount($t['amount'] ?? 0, $curr) : rtrim(rtrim(number_format((float) ($t['amount'] ?? 0), 8, '.', ''), '0'), '.') . ' ' . $coin],
                ['Reference', (string) ($t['reference'] ?? ''), true],
            ],
            'cta' => ['Open your orders', MERCHANT_SITE_URL . '/#orders'],
        ], 'order_issue');
    } catch (Throwable $e) {
        error_log('[Merchant] order issue email failed: ' . $e->getMessage());
    }
}

/** Sends an immediate order initiation email to the user if email is valid. */
function sendOrderInitiatedEmailNow(array $t): bool
{
    $email = strtolower(trim((string) ($t['email'] ?? '')));
    if (!isValidEmail($email)) {
        return false;
    }
    try {
        [$subject, $html, $text] = orderInitiatedEmail($t);
        $sent = sendEmailTo($email, $subject, $html, $text, orderFromName($t));
        if ($sent) {
            error_log("Order initiation email sent to {$email} for tx {$t['reference']}");
        }
        return $sent;
    } catch (Throwable $e) {
        error_log("Failed to send order initiation email for {$t['reference']}: " . $e->getMessage());
        return false;
    }
}

/** @return array{0: string, 1: string, 2: string} [subject, html, text] */
function orderReminderEmail(array $t): array
{
    $asset = (string) ($t['asset'] ?? 'USDT');
    $symbol = strtoupper(str_contains($asset, ':') ? explode(':', $asset)[1] : $asset);
    $curr = txFiatCurrency($t);
    $fiat = static fn ($v): string => formatFiatAmount($v, $curr);
    $crypto = static fn ($v): string => rtrim(rtrim(number_format((float) $v, 6, '.', ','), '0'), '.') . ' ' . $symbol;
    $short = static fn (string $s): string => strlen($s) > 18 ? substr($s, 0, 8) . '…' . substr($s, -6) : $s;
    [$chainLabel] = receiptChain($t);
    $ref = (string) $t['reference'];

    if (strtoupper((string) $t['type']) === 'ONRAMP') {
        $expected = (float) ($t['destination_amount'] ?? 0) > 0 ? $crypto($t['destination_amount']) : $symbol;
        $fiatPay = $fiat($t['amount']);
        $bankName = (string) ($t['deposit_bank_name'] ?? '-');
        $accountNum = (string) ($t['deposit_account_number'] ?? '-');
        $accountName = (string) ($t['deposit_account_name'] ?? 'Velcro Checkout');
        $momo = momoPayerLabel($t);

        if ($momo !== null) {
            $subject = "Reminder: Approve your payment for {$expected}";
            [$html, $text] = renderOrderEmail($t, [
                'preheader' => "Friendly reminder: your order of {$fiatPay} for {$expected} is awaiting payment.",
                'eyebrow' => 'Action needed',
                'title' => 'Your order is waiting for payment',
                'intro' => "We noticed your order for {$expected} hasn't been paid yet. Approve the {$fiatPay} mobile money request on your phone ({$momo}) before your order window expires.",
                'amount' => ['Approve exactly', $fiatPay],
                'rows' => [
                    ['Amount to approve', $fiatPay],
                    ['Crypto you receive', $expected],
                    ['Paying from', $momo],
                    ['Validity Window', '60 minutes'],
                    ['Reference', $short($ref), true],
                ],
                'cta' => ['Complete Order on Velcro', EMAIL_SITE_URL],
                'outro' => 'If you have already approved the payment, please allow a few moments for it to confirm.',
            ]);
            return [$subject, $html, $text];
        }

        $rows = [
            ['Amount to transfer', $fiatPay],
            ['Crypto you receive', $expected],
            ['Bank Name', $bankName],
            ['Account Number', $accountNum],
            ['Account Name', $accountName],
            ['Validity Window', '60 minutes'],
            ['Reference', $short($ref), true],
        ];

        $subject = "Reminder: Complete your transfer for {$expected}";
        [$html, $text] = renderOrderEmail($t, [
            'preheader' => "Friendly reminder: your order of {$fiatPay} for {$expected} is awaiting payment.",
            'eyebrow' => 'Action needed',
            'title' => 'Your order is waiting for payment',
            'intro' => "We noticed your order for {$expected} hasn't been paid yet. Transfer {$fiatPay} to the account below before your order window expires.",
            'amount' => ['Transfer exactly', $fiatPay],
            'rows' => $rows,
            'cta' => ['Complete Order on Velcro', EMAIL_SITE_URL],
            'outro' => 'If you have already sent the transfer, please allow a few moments for the bank network to confirm.',
        ]);
        return [$subject, $html, $text];
    }

    // Sell / OFFRAMP
    $cryptoAmt = (float) ($t['amount'] ?? 0) > 0 ? $crypto($t['amount']) : $symbol;
    $payoutFiat = (float) ($t['destination_amount'] ?? 0) > 0 ? $fiat($t['destination_amount']) : $curr;
    $depositAddress = (string) ($t['deposit_address'] ?? '-');
    $window = orderWindowLabel($t);
    $isHostfi = strtoupper((string) ($t['channel'] ?? '')) === 'HOSTFI';
    $payoutWord = $isHostfi ? "about {$payoutFiat}" : $payoutFiat; // HostFi's final amount is set when the deposit confirms
    $open = $isHostfi && (float) ($t['amount'] ?? 0) <= 0; // HostFi orders take any amount; the payout follows what arrives
    if ($open) {
        $currWord = ($curr === 'NGN') ? 'your naira' : "your {$curr}";
        $payoutFiat = $payoutWord = $currWord;
    }

    $rows = [
        ['Crypto to send', $open ? 'Any amount' : $cryptoAmt],
        ['Network', $chainLabel],
        ['Deposit Address', $depositAddress, true],
        ...(!empty($t['deposit_note']) ? [['Memo / tag (required)', preg_replace('/^Memo:\s*/', '', (string) $t['deposit_note']), true]] : []),
        ...($open ? [] : [[$isHostfi ? 'Estimated payout' : 'Payout Amount', $payoutFiat]]),
        ['Validity Window', $window],
        ['Reference', $short($ref), true],
    ];

    $subject = "Reminder: Send {$cryptoAmt} for {$payoutFiat} payout";
    [$html, $text] = renderOrderEmail($t, [
        'preheader' => "Your order is still waiting for {$cryptoAmt}.",
        'eyebrow' => 'Action needed',
        'title' => 'Your payout is waiting for your crypto',
        'intro' => "We noticed you haven't deposited your {$cryptoAmt} yet. Send to the deposit address below before the order expires to receive {$payoutWord} in your bank account.",
        'amount' => $open ? ['Send', "Any amount of {$symbol}"] : ['Send exactly', $cryptoAmt],
        'rows' => $rows,
        'cta' => ['Complete Order on Velcro', EMAIL_SITE_URL],
        'outro' => "Please ensure you send {$symbol} on the {$chainLabel} network. If you already sent the transfer, it will be credited once block confirmations complete.",
    ]);
    return [$subject, $html, $text];
}

/**
 * Sends a reminder email for orders that have been pending/awaiting deposit for 15-50 minutes.
 * Each order is claimed with a conditional UPDATE first to prevent duplicate sends.
 */
function sendAbandonedOrderReminders(int $limit = 10): int
{
    if (!mailConfigured()) {
        return 0;
    }
    ensureReminderSchema();
    $rows = Database::safeSelect(
        "SELECT * FROM `transactions` 
         WHERE `status` IN ('PENDING', 'AWAITING_DEPOSIT') 
           AND `reminder_sent_at` IS NULL 
           AND `email` IS NOT NULL AND `email` <> '' 
         ORDER BY `id` DESC LIMIT 100",
        [],
        []
    );

    $now = time();
    $sent = 0;
    foreach ($rows as $t) {
        $createdAt = strtotime((string) ($t['created_at'] ?? ''));
        if ($createdAt <= 0) {
            continue;
        }
        $ageMinutes = ($now - $createdAt) / 60;
        if ($ageMinutes < 15 || $ageMinutes > 55) {
            continue;
        }

        if (Database::execute(
            "UPDATE `transactions` SET `reminder_sent_at` = NOW(), `updated_at` = `updated_at` WHERE `id` = :id AND `reminder_sent_at` IS NULL",
            ['id' => $t['id']]
        ) !== 1) {
            continue;
        }

        try {
            [$subject, $html, $text] = orderReminderEmail($t);
            if (sendEmailTo($t['email'], $subject, $html, $text, orderFromName($t))) {
                $sent++;
            }
        } catch (Throwable $e) {
            error_log('Failed sending abandoned reminder for tx ' . ($t['id'] ?? '') . ': ' . $e->getMessage());
        }

        if ($sent >= $limit) {
            break;
        }
    }
    return $sent;
}

/** Sends an immediate completion receipt to the user. Marks receipt_sent_at on success. */
function sendTransactionReceiptNow(array $t, bool $force = false): bool
{
    $email = strtolower(trim((string) ($t['email'] ?? '')));
    if (!isValidEmail($email)) {
        return false;
    }
    if (!$force && !empty($t['receipt_sent_at'])) {
        return true;
    }
    if (!empty($t['id'])) {
        Database::safeExecute(
            "UPDATE `transactions` SET `receipt_sent_at` = NOW(), `updated_at` = `updated_at` WHERE `id` = :id" . ($force ? '' : ' AND `receipt_sent_at` IS NULL'),
            ['id' => $t['id']]
        );
    }
    try {
        [$subject, $html, $text] = receiptEmail($t);
        $sent = sendEmailTo($email, $subject, $html, $text, orderFromName($t));
        if ($sent) {
            error_log("Transaction receipt sent to {$email} for tx {$t['reference']}");
        }
        return $sent;
    } catch (Throwable $e) {
        error_log("Failed to send transaction receipt for {$t['reference']}: " . $e->getMessage());
        return false;
    }
}

/**
 * Emails a receipt for each newly completed order that has an email.
 * Each row is claimed with a conditional UPDATE first, so concurrent requests never double-send.
 */
function sendPendingReceipts(int $limit = 5): int
{
    if (!mailConfigured()) {
        return 0;
    }
    ensureReceiptSchema();
    $rows = Database::select(
        "SELECT * FROM `transactions` WHERE `status` = 'COMPLETED' AND `receipt_sent_at` IS NULL AND `email` IS NOT NULL AND `email` <> '' ORDER BY `id` LIMIT " . max(1, $limit)
    );
    $sent = 0;
    foreach ($rows as $t) {
        if (Database::execute("UPDATE `transactions` SET `receipt_sent_at` = NOW(), `updated_at` = `updated_at` WHERE `id` = :id AND `receipt_sent_at` IS NULL", ['id' => $t['id']]) !== 1) {
            continue;
        }
        try {
            [$subject, $html, $text] = receiptEmail($t);
            if (sendEmailTo($t['email'], $subject, $html, $text, orderFromName($t))) {
                $sent++;
            }
        } catch (Throwable $e) {
            error_log('Failed sending receipt in batch for tx ' . ($t['id'] ?? '') . ': ' . $e->getMessage());
        }
    }
    return $sent;
}

// ─── Signing key (referral tokens, unsubscribe links) ───

function unsubscribeToken(string $email): string
{
    return substr(hash_hmac('sha256', 'unsub|' . strtolower(trim($email)), appKey()), 0, 32);
}

function unsubscribeUrl(string $email): string
{
    $email = strtolower(trim($email));
    return EMAIL_SITE_URL . '/api/unsubscribe?e=' . rawurlencode($email) . '&t=' . unsubscribeToken($email);
}

// ─── Marketing campaigns ───

function ensureCampaignSchema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $flag2 = BASE_PATH . '/data/.campaign_schema_v2';
    $pdo = Database::pdo();
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $isMysql = str_contains($driver, 'mysql');

    if ($isMysql) {
        if (!file_exists($flag2)) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `email_campaigns` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `subject` VARCHAR(150) NOT NULL,
                `preheader` VARCHAR(200) DEFAULT NULL,
                `title` VARCHAR(150) NOT NULL,
                `body` TEXT NOT NULL,
                `image_url` VARCHAR(500) DEFAULT NULL,
                `cta_label` VARCHAR(60) DEFAULT NULL,
                `cta_url` VARCHAR(500) DEFAULT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'SENDING',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `finished_at` DATETIME DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            try {
                $pdo->exec("ALTER TABLE `email_campaigns` ADD COLUMN `image_url` VARCHAR(500) DEFAULT NULL AFTER `body`");
            } catch (Throwable $e) {}

            $pdo->exec("CREATE TABLE IF NOT EXISTS `email_campaign_recipients` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `campaign_id` INT UNSIGNED NOT NULL,
                `email` VARCHAR(255) NOT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'PENDING',
                `sent_at` DATETIME DEFAULT NULL,
                UNIQUE KEY `uniq_campaign_email` (`campaign_id`, `email`),
                KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS `email_unsubscribes` (
                `email` VARCHAR(255) NOT NULL PRIMARY KEY,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS `email_subscribers` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `email` VARCHAR(255) NOT NULL,
                `name` VARCHAR(150) DEFAULT NULL,
                `source` VARCHAR(50) DEFAULT 'manual_upload',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_sub_email` (`email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            @file_put_contents($flag2, gmdate('c'));
        }
    } else {
        // SQLite (e.g. test environment)
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS email_subscribers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                name TEXT DEFAULT NULL,
                source TEXT DEFAULT 'manual_upload',
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            )");
        } catch (Throwable $e) {}
    }
    $done = true;
}

/**
 * Everyone who gave us an email (orders + referrers + uploaded subscribers), minus unsubscribes.
 *
 * @param string $source 'all', 'transactions', or 'uploaded'
 * @return array<int,string>
 */
function campaignAudience(string $source = 'all'): array
{
    ensureCampaignSchema();
    $emails = [];

    if ($source !== 'uploaded') {
        foreach (Database::select("SELECT DISTINCT LOWER(TRIM(`email`)) AS e FROM `transactions` WHERE `email` IS NOT NULL AND `email` <> ''") as $r) {
            $emails[$r['e']] = true;
        }
        try {
            foreach (Database::select('SELECT `email` AS e FROM `referrers`') as $r) {
                $emails[strtolower($r['e'])] = true;
            }
        } catch (Throwable $e) {
            // referral tables not created yet
        }
    }

    if ($source !== 'transactions') {
        try {
            foreach (Database::select('SELECT `email` AS e FROM `email_subscribers`') as $r) {
                $emails[strtolower($r['e'])] = true;
            }
        } catch (Throwable $e) {}
    }

    foreach (Database::select('SELECT `email` AS e FROM `email_unsubscribes`') as $r) {
        unset($emails[strtolower($r['e'])]);
    }
    return array_values(array_filter(array_keys($emails), 'isValidEmail'));
}

// Campaigns and the automatic emails come from a person, not just "Velcro": Gmail and readers treat that as
// more personal. Receipts and order emails keep "Velcro".
const CAMPAIGN_FROM_NAME = 'Bolu from Velcro';
// Gmail files newsletters under Promotions; one drag to Primary and Gmail offers to keep all of ours there.
const CAMPAIGN_PRIMARY_TIP = "Using Gmail? Drag this email to your Primary tab so you don't miss updates.";

/**
 * @param array<string,mixed> $c campaign fields (subject, preheader, title, body, image_url, cta_label, cta_url)
 * @return array{0: string, 1: string} [html, text]
 */
function renderCampaign(array $c, string $email): array
{
    $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\R\s*\R/', trim((string) ($c['body'] ?? ''))) ?: [])));
    return renderEmail([
        'preheader' => (string) ($c['preheader'] ?? '') ?: (string) ($c['title'] ?? ''),
        'title' => (string) ($c['title'] ?? ''),
        'image_url' => !empty($c['image_url']) ? (string) $c['image_url'] : null,
        'paragraphs' => $paragraphs,
        'cta' => !empty($c['cta_label']) && !empty($c['cta_url']) ? [(string) $c['cta_label'], (string) $c['cta_url']] : null,
        'outro' => CAMPAIGN_PRIMARY_TIP,
        'unsubscribe' => unsubscribeUrl($email),
    ]);
}

/**
 * Sends the next batch of pending campaign emails. Each recipient is claimed with a conditional
 * UPDATE first, so overlapping runs (request hook, cron, admin page) never send twice.
 */
function sendCampaignBatch(int $limit = 20): int
{
    if (!mailConfigured()) {
        return 0;
    }
    ensureCampaignSchema();
    $rows = Database::select(
        "SELECT r.`id` AS rid, r.`email`, c.`subject`, c.`preheader`, c.`title`, c.`body`, c.`image_url`, c.`cta_label`, c.`cta_url`
         FROM `email_campaign_recipients` r JOIN `email_campaigns` c ON c.`id` = r.`campaign_id`
         WHERE r.`status` = 'PENDING' AND c.`status` = 'SENDING' ORDER BY r.`id` LIMIT " . max(1, $limit)
    );
    $sent = 0;
    foreach ($rows as $r) {
        if (Database::execute("UPDATE `email_campaign_recipients` SET `status` = 'SENT', `sent_at` = NOW() WHERE `id` = :id AND `status` = 'PENDING'", ['id' => $r['rid']]) !== 1) {
            continue;
        }
        if (Database::selectOne('SELECT 1 AS x FROM `email_unsubscribes` WHERE `email` = :e', ['e' => $r['email']])) {
            Database::execute("UPDATE `email_campaign_recipients` SET `status` = 'SKIPPED' WHERE `id` = :id", ['id' => $r['rid']]);
            continue; // unsubscribed after the campaign started
        }
        [$html, $text] = renderCampaign($r, $r['email']);
        if (sendEmailTo($r['email'], (string) $r['subject'], $html, $text, CAMPAIGN_FROM_NAME)) {
            $sent++;
        } else {
            Database::execute("UPDATE `email_campaign_recipients` SET `status` = 'FAILED' WHERE `id` = :id", ['id' => $r['rid']]);
        }
    }
    Database::execute(
        "UPDATE `email_campaigns` SET `status` = 'SENT', `finished_at` = NOW()
         WHERE `status` = 'SENDING' AND NOT EXISTS (SELECT 1 FROM `email_campaign_recipients` r WHERE r.`campaign_id` = `email_campaigns`.`id` AND r.`status` = 'PENDING')"
    );
    return $sent;
}
