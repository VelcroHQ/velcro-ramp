<?php

declare(strict_types=1);

/**
 * Automatic emails: a series about Velcro's features, sent to the marketing list three times a week
 * (Monday, Wednesday and Friday at 10:00 Lagos time unless the admin changes it).
 *
 * Each send is an ordinary campaign (email_campaigns), so it goes out in batches with the cron, carries the
 * unsubscribe link, and shows in the admin's campaign history. Emails about a feature that is switched off
 * (swaps, dedicated addresses, payment links, other countries) are skipped until it's on. After the last
 * email the series starts again from the first.
 *
 * Off until the admin turns it on (settings: email_series.enabled).
 */

// Body: paragraphs separated by a blank line. {referral_fee} is filled in when it's sent.
const EMAIL_SERIES = [
    [
        'key' => 'how-it-works',
        'subject' => 'Crypto to your bank in three steps',
        'preheader' => 'Pick the coin, add your bank, send. That is all.',
        'title' => 'Crypto to your bank in three steps',
        'body' => "Turning USDT, USDC, BTC, ETH or SOL into money in your bank account takes three steps on Velcro.\n\n1. Choose the coin and the network you are sending from.\n2. Pick your bank and enter your account number. We show the account name so you know it's right.\n3. Send to the deposit address we give you.\n\nIn Nigeria the money is usually in your account within about 30 seconds of your crypto arriving. No sign-up, no app to download.",
        'cta_label' => 'See today\'s rate',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'buy-with-transfer',
        'subject' => 'Buying crypto? A bank transfer is all it takes',
        'preheader' => 'Pay from your bank app and the coins go straight to your wallet.',
        'title' => 'Buy crypto with a simple bank transfer',
        'body' => "Velcro works both ways. Open the Bank to crypto tab, choose what you want (USDT, USDC, BTC, ETH or SOL) and paste your wallet address.\n\nWe give you an account to pay into from any bank app. Once your transfer lands, the coins are sent to your wallet and you get a receipt by email.\n\nNo cards, no peer-to-peer haggling, no waiting for someone to release your coins.",
        'cta_label' => 'Open Bank to crypto',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'networks',
        'subject' => 'TRON, BNB Chain or Solana: which should you send on?',
        'preheader' => 'The same USDT can travel on different networks. Here is how to choose.',
        'title' => 'Picking the right network',
        'body' => "USDT and USDC live on several blockchains, called networks. The coin is the same; the road it travels on is different.\n\nNetwork fees are charged by the blockchain, not by Velcro. Solana and BNB Chain are usually the cheapest to send on. TRON and Ethereum can cost more, so check your wallet's fee before you send.\n\nThe one rule that matters: send on the network you picked in Velcro. The deposit address only works on that network.",
        'cta_label' => 'Start an order',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'saved-accounts',
        'subject' => 'Paying the same account again? One tap.',
        'preheader' => 'Velcro remembers the accounts you have been paid to.',
        'title' => 'Your bank account, one tap away',
        'body' => "After your first order, Velcro saves the bank account you were paid to on your phone.\n\nNext time, it shows at the top of the form, like \"OPay ••6789\". Tap it and your bank and account number are filled in, and the name is checked again for you.\n\nVerified your email for order history? Accounts from your past orders show up on any device too. You can remove one any time with the × beside it.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'safety-seed',
        'subject' => 'We will never ask for your seed phrase',
        'preheader' => 'A few simple rules that keep your crypto safe.',
        'title' => 'Staying safe with crypto',
        'body' => "Velcro will never ask for your seed phrase, private key or wallet password. Anyone who does is trying to steal from you.\n\nOnly use Velcro at ramp.usevelcro.com. We don't send payment details by WhatsApp or DM, and we never ask you to \"verify\" your wallet.\n\nIf someone says they work for Velcro and asks you to pay them, stop and write to support@usevelcro.com first.",
        'cta_label' => 'Visit the official site',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'see-before-you-send',
        'subject' => 'Know exactly what you will get, before you send',
        'preheader' => 'The rate and the fee are on the screen before you commit.',
        'title' => 'No surprises at the end',
        'body' => "On Velcro you see the rate and the amount you will receive before you send anything. The fee is shown on screen too, so the number you see is the number you get.\n\nOnce your order is done you get a receipt by email with the amount, the account it went to, and a reference you can quote if you ever need help.\n\nWant to check the rate right now? It updates live on the homepage.",
        'cta_label' => 'Check the live rate',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'private-history',
        'subject' => 'Your order history, kept private',
        'preheader' => 'Only you can open it, with a code sent to your email.',
        'title' => 'Every order, in one place',
        'body' => "Open the menu on Velcro and tap History to see every order you have made: amounts, rates, status and receipts.\n\nTo keep it private, we send a short code to your email the first time you open it on a device. Nobody who just knows your email can see your orders.\n\nHandy for keeping records, or for checking an order while you wait for it to land.",
        'cta_label' => 'See my history',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'referrals',
        'subject' => 'Share Velcro and earn on every order',
        'preheader' => 'Get {referral_fee}% of every successful order your friends make.',
        'title' => 'Refer friends, earn USDC',
        'body' => "Know someone who changes crypto to naira? Share your Velcro link with them.\n\nYou earn {referral_fee}% of every successful order they make through your link, paid out to you in USDC. No limit on how many friends you invite.\n\nYou'll find your link under Rewards in the Velcro menu.",
        'cta_label' => 'Get my link',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'countries',
        'subject' => 'Velcro works beyond Nigeria',
        'preheader' => 'Get paid to mobile money and banks across Africa.',
        'title' => 'Paying family or friends in another country?',
        'body' => "Velcro pays out in many African countries, not just Nigeria: to mobile money in places like Ghana and Kenya, and to bank accounts where that's how people get paid.\n\nPick the country at the top of the form and Velcro shows its currency, its rate and how quickly money usually arrives there.\n\nIt's a simple way to send crypto home as local money.",
        'cta_label' => 'See the countries',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'countries',
    ],
    [
        'key' => 'merchant',
        'subject' => 'Run a business? Take crypto, get paid in naira',
        'preheader' => 'Velcro Merchant gives you your own branded payment page.',
        'title' => 'Your own crypto checkout, in your brand',
        'body' => "With Velcro Merchant, your business gets its own payment page with your name, logo and colours.\n\nCustomers pay in crypto. You are paid in naira to your bank account, and you can add your own markup on each order.\n\nYou can follow every customer order from your merchant dashboard.",
        'cta_label' => 'Apply for Velcro Merchant',
        'cta_url' => 'https://merchant.usevelcro.com/',
    ],
    [
        'key' => 'install-app',
        'subject' => 'Put Velcro on your home screen',
        'preheader' => 'Open it like an app, without the app store.',
        'title' => 'Velcro, one tap away',
        'body' => "You can add Velcro to your phone's home screen. It opens full screen, just like an app, and there's nothing to download from the app store.\n\nOpen ramp.usevelcro.com, tap the menu, then Install app. On iPhone, tap Share and then Add to Home Screen.\n\nNext time you need to cash out or top up, it's right there.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'track-order',
        'subject' => 'Watch your order, step by step',
        'preheader' => 'From deposit seen to money in your bank, live.',
        'title' => 'Always know where your money is',
        'body' => "After you send, Velcro shows each step as it happens: deposit seen, deposit confirmed, sending, and paid.\n\nYou can close the page; we email you when it's done. And if anything takes longer than usual, the order page tells you why instead of leaving you guessing.\n\nNeed a person? Our support team is a WhatsApp message away, right from the Velcro site.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'three-checks',
        'subject' => 'Three quick checks before you hit send',
        'preheader' => 'Ten seconds that save a lot of stress.',
        'title' => 'Three checks before you send',
        'body' => "1. The coin: sending USDT? Make sure it's USDT, not another token, leaving your wallet.\n\n2. The network: it must match the one you chose on Velcro, such as TRON or BNB Chain.\n\n3. The address: copy it with the copy button or scan the QR code. Never type it by hand.\n\nThat's it. Get those three right and your money lands where it should.",
        'cta_label' => 'Start an order',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'late-deposits',
        'subject' => 'Sent a little late? We still catch it.',
        'preheader' => 'Velcro watches your deposit address so your money isn\'t left behind.',
        'title' => 'We look out for late deposits',
        'body' => "Each Velcro order has a time window to send your crypto. Life happens, and sometimes a transfer lands after it closes.\n\nVelcro keeps watching your deposit address for a day. If your USDT or USDC arrives late, we spot it and ask for the order to be paid out automatically, so you don't have to message anyone.\n\nIf something still needs a hand, our team sees it and reaches out to you.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'stablecoins',
        'subject' => 'Why so many people hold USDT and USDC',
        'preheader' => 'Digital dollars you can turn into naira whenever you need.',
        'title' => 'Stablecoins, explained simply',
        'body' => "USDT and USDC are stablecoins: digital money designed to stay worth about one US dollar each.\n\nPeople use them to get paid from abroad, to hold dollars, or to move money quickly between wallets and countries.\n\nWhen you need local money, Velcro turns them into naira in your bank account, usually within about 30 seconds in Nigeria.",
        'cta_label' => 'See the rate',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'small-buys',
        'subject' => 'Small, regular buys add up',
        'preheader' => 'You don\'t need a big amount to get started.',
        'title' => 'Start small',
        'body' => "Many people buy a little crypto at a time, say every week or every payday, instead of one big purchase.\n\nOn Velcro you can buy with a simple bank transfer, so small amounts are just as easy as big ones. The coins go straight to your own wallet.\n\nThis isn't financial advice: only use money you're comfortable holding in crypto.",
        'cta_label' => 'Open Bank to crypto',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'speed',
        'subject' => 'From your wallet to your bank in about 30 seconds',
        'preheader' => 'What happens behind the scenes when you cash out.',
        'title' => 'What happens in those 30 seconds',
        'body' => "The moment your crypto arrives at your Velcro deposit address, we see it on the blockchain.\n\nWe confirm it, convert it to naira, and send it to the account you picked by instant bank transfer.\n\nIn Nigeria that usually takes about 30 seconds from start to finish, and you get an email receipt the moment it's paid.",
        'cta_label' => 'Try it',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'dedicated-address',
        'subject' => 'One address that always pays your bank',
        'preheader' => 'Send any time, without starting an order first.',
        'title' => 'Your own permanent deposit address',
        'body' => "With a dedicated address, you get one USDT or USDC address that is linked to your bank account for good.\n\nSend to it whenever you like, from any wallet or exchange. Each deposit is paid to your bank automatically, with no order to start first.\n\nIt's ideal if you get paid in crypto regularly. Find it in the Velcro menu.",
        'cta_label' => 'Get my address',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'dedicated',
    ],
    [
        'key' => 'payment-links',
        'subject' => 'Get paid in crypto with a link',
        'preheader' => 'Share a link. They pay in crypto. You get naira.',
        'title' => 'A payment link of your own',
        'body' => "Freelancer, seller or creator? Create a Velcro payment link and share it with whoever needs to pay you.\n\nThey pay in crypto through your link, and the money lands in your bank account as naira.\n\nYou can make one from the Velcro menu in a minute.",
        'cta_label' => 'Create a link',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'paylinks',
    ],
    [
        'key' => 'swaps',
        'subject' => 'Swap one stablecoin for another',
        'preheader' => 'USDT on TRON to USDC on Base, and more.',
        'title' => 'Swaps are here',
        'body' => "Need USDC on Base but holding USDT on TRON? Use the Swap tab on Velcro.\n\nPick what you send and what you want, paste the wallet to receive it, and send to the deposit address. Your new coins are sent to your wallet automatically.\n\nYou see what you'll get before you send, just like every other Velcro order.",
        'cta_label' => 'Open Swap',
        'cta_url' => 'https://ramp.usevelcro.com/',
        'requires' => 'swap',
    ],
    [
        'key' => 'support',
        'subject' => 'Real people, quick answers',
        'preheader' => 'Our team is a WhatsApp message away.',
        'title' => 'Here when you need us',
        'body' => "Questions about an order, a rate or a feature? Message our support team on WhatsApp from the Velcro site, or write to support@usevelcro.com.\n\nHave your order reference ready (it's on your receipt) and we can look it up straight away.\n\nAnd remember: real Velcro support will never ask for your seed phrase or for you to send crypto to \"fix\" anything.",
        'cta_label' => 'Visit Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/contact',
    ],
    [
        'key' => 'no-signup',
        'subject' => 'Do I need an account to use Velcro?',
        'preheader' => 'No. Your email is enough.',
        'title' => 'No account needed',
        'body' => "You don't need to sign up, set a password or upload documents to use Velcro for everyday orders.\n\nWe ask for your email so we can send your receipt and order updates, and so only you can open your order history.\n\nThat's why your first order can be done in about a minute.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'any-time',
        'subject' => 'Weekend? Late night? Velcro is open.',
        'preheader' => 'Place an order any time of day.',
        'title' => 'Open when you need it',
        'body' => "You can place a Velcro order any time of day, weekends included. There are no opening hours to wait for and nobody you need to wait on to release funds.\n\nSo when crypto lands in your wallet on a Saturday night, you can have naira in your account before you put your phone down.",
        'cta_label' => 'Open Velcro',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
    [
        'key' => 'receipts',
        'subject' => 'Every order comes with a receipt',
        'preheader' => 'Keep a clean record of what you sent and received.',
        'title' => 'Clean records, automatically',
        'body' => "Each time an order is paid, Velcro emails you a receipt: what you sent, what you received, the rate, and the account it went to.\n\nIt also has a reference number. Quote it if you ever need help, and we can find your order straight away.\n\nThey're useful for your own records, for your business, or for tax time.",
        'cta_label' => 'See my history',
        'cta_url' => 'https://ramp.usevelcro.com/',
    ],
];

const EMAIL_SERIES_DEFAULTS = ['enabled' => false, 'days' => [1, 3, 5], 'hour' => 10, 'audience' => 'all', 'next' => 0, 'off' => [], 'last_date' => '', 'history' => []];
const EMAIL_SERIES_TZ = 'Africa/Lagos';

function emailSeriesSettings(): array
{
    $s = loadSettings()['email_series'] ?? [];
    return array_merge(EMAIL_SERIES_DEFAULTS, is_array($s) ? $s : []);
}

function emailSeriesSave(array $series): bool
{
    $settings = loadSettings();
    $settings['email_series'] = $series;
    return saveSettings($settings);
}

/** Whether the feature an email is about is switched on. */
function emailSeriesAvailable(array $e): bool
{
    switch ($e['requires'] ?? '') {
        case 'swap':
            return function_exists('swapsEnabled') && swapsEnabled() && function_exists('swapAccess') && swapAccess()['ok'] === true;
        case 'dedicated':
            return function_exists('dedicatedEnabled') && dedicatedEnabled();
        case 'paylinks':
            return function_exists('paymentLinksEnabled') && paymentLinksEnabled();
        case 'countries':
            return count(array_filter((array) (loadSettings()['enabled_countries'] ?? []))) > 1;
        default:
            return true;
    }
}

/** The email with its placeholders filled in. */
function emailSeriesFill(array $e): array
{
    $fee = rtrim(rtrim(number_format((float) (loadSettings()['referral_fee'] ?? 0.3), 2), '0'), '.');
    foreach (['subject', 'preheader', 'title', 'body'] as $k) {
        $e[$k] = str_replace('{referral_fee}', $fee, (string) ($e[$k] ?? ''));
    }
    // Its header picture, made for each email: email-assets/series/<key>.jpg (?v= changes when the picture does).
    $file = __DIR__ . '/../email-assets/series/' . $e['key'] . '.jpg';
    $e['image_url'] = is_file($file) ? EMAIL_SITE_URL . '/email-assets/series/' . $e['key'] . '.jpg?v=' . filemtime($file) : null;
    return $e;
}

/** [index, email] of the next email to send from position $from, skipping ones switched off; null if none can go. */
function emailSeriesPickNext(array $s, ?int $from = null): ?array
{
    $count = count(EMAIL_SERIES);
    $start = (($from ?? (int) $s['next']) % $count + $count) % $count;
    for ($i = 0; $i < $count; $i++) {
        $idx = ($start + $i) % $count;
        $e = EMAIL_SERIES[$idx];
        if (!in_array($e['key'], (array) $s['off'], true) && emailSeriesAvailable($e)) {
            return [$idx, emailSeriesFill($e)];
        }
    }
    return null;
}

function emailSeriesFind(string $key): ?array
{
    foreach (EMAIL_SERIES as $e) {
        if ($e['key'] === $key) {
            return emailSeriesFill($e);
        }
    }
    return null;
}

/** Who gets the series: the campaign audience, minus throwaway inboxes and Velcro's own addresses. */
function emailSeriesAudience(string $source): array
{
    $source = in_array($source, ['all', 'uploaded', 'transactions'], true) ? $source : 'all';
    return array_values(array_filter(campaignAudience($source), static function (string $email): bool {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
        if (function_exists('isVelcroEmail') && isVelcroEmail($email)) {
            return false;
        }
        return !(function_exists('isDisposableDomain') && $domain !== '' && isDisposableDomain($domain));
    }));
}

/** Queues one email of the series as a campaign. Returns [campaign id, recipients]. */
function emailSeriesStart(array $e, string $audience): array
{
    ensureCampaignSchema();
    $emails = emailSeriesAudience($audience);
    if (!$emails) {
        return [0, 0];
    }
    $id = (int) Database::insert('email_campaigns', [
        'subject' => $e['subject'],
        'preheader' => $e['preheader'],
        'title' => $e['title'],
        'body' => $e['body'],
        'image_url' => $e['image_url'] ?? null,
        'cta_label' => $e['cta_label'],
        'cta_url' => $e['cta_url'],
    ]);
    $insert = str_contains((string) Database::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME), 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    foreach ($emails as $email) {
        Database::safeExecute("{$insert} INTO `email_campaign_recipients` (`campaign_id`, `email`) VALUES (:cid, :em)", ['cid' => $id, 'em' => $email]);
    }
    return [$id, count($emails)];
}

/** Sends the next email now (cron when it's due, or the admin's "Send the next one now"). Returns the campaign id, or 0. */
function emailSeriesSendNext(string $by = 'cron', ?int $now = null): int
{
    $s = emailSeriesSettings();
    $pick = emailSeriesPickNext($s);
    if (!$pick) {
        return 0;
    }
    [$idx, $e] = $pick;
    [$id, $recipients] = emailSeriesStart($e, (string) $s['audience']);
    $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone(EMAIL_SERIES_TZ))->format('Y-m-d');
    $s['next'] = ($idx + 1) % count(EMAIL_SERIES);
    $s['last_date'] = $today;
    array_unshift($s['history'], ['date' => $today, 'key' => $e['key'], 'subject' => $e['subject'], 'campaign_id' => $id, 'recipients' => $recipients, 'by' => $by]);
    $s['history'] = array_slice($s['history'], 0, 40);
    emailSeriesSave($s);
    auditLog('EMAIL_SERIES_SENT', ['key' => $e['key'], 'campaign_id' => $id, 'recipients' => $recipients, 'by' => $by]);
    return $id;
}

/** Cron: starts today's email when the series is on, today is a send day, and it's past the send hour (Lagos time). */
function emailSeriesTick(?int $now = null): int
{
    $s = emailSeriesSettings();
    if (empty($s['enabled']) || !mailConfigured()) {
        return 0;
    }
    $t = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone(EMAIL_SERIES_TZ));
    if (!in_array((int) $t->format('N'), array_map('intval', (array) $s['days']), true)
        || (int) $t->format('G') < (int) $s['hour']
        || $s['last_date'] === $t->format('Y-m-d')) {
        return 0;
    }
    return emailSeriesSendNext('cron', $now ?? time());
}

function registerEmailSeriesRoutes(Router $router): void
{
    $router->get('/api/admin/email-series', function () {
        requireAdminAuth();
        $s = emailSeriesSettings();
        $next = emailSeriesPickNext($s);
        jsonResponse([
            'success' => true,
            'enabled' => (bool) $s['enabled'],
            'days' => array_map('intval', (array) $s['days']),
            'hour' => (int) $s['hour'],
            'audience' => (string) $s['audience'],
            'audience_size' => count(emailSeriesAudience((string) $s['audience'])),
            'mail_ready' => mailConfigured(),
            'next_key' => $next[1]['key'] ?? null,
            'history' => $s['history'],
            'emails' => array_map(static function ($e) use ($s) {
                $e = emailSeriesFill($e);
                return [
                    'key' => $e['key'],
                    'subject' => $e['subject'],
                    'preheader' => $e['preheader'],
                    'requires' => $e['requires'] ?? null,
                    'image_url' => $e['image_url'] ?? null,
                    'available' => emailSeriesAvailable($e),
                    'off' => in_array($e['key'], (array) $s['off'], true),
                ];
            }, EMAIL_SERIES),
        ]);
    });

    $router->post('/api/admin/email-series/settings', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $s = emailSeriesSettings();
        $s['enabled'] = (bool) body($b, 'enabled', $s['enabled']);
        $days = array_values(array_unique(array_filter(array_map('intval', (array) body($b, 'days', $s['days'])), static fn ($d) => $d >= 1 && $d <= 7)));
        if (!$days) {
            jsonResponse(['success' => false, 'error' => 'Choose at least one day.'], 400);
        }
        sort($days);
        $s['days'] = $days;
        $hour = (int) body($b, 'hour', $s['hour']);
        $s['hour'] = $hour >= 0 && $hour <= 23 ? $hour : 10;
        $audience = (string) body($b, 'audience', $s['audience']);
        $s['audience'] = in_array($audience, ['all', 'uploaded', 'transactions'], true) ? $audience : 'all';
        if (!emailSeriesSave($s)) {
            jsonResponse(['success' => false, 'error' => 'Could not save the settings'], 500);
        }
        auditLog('EMAIL_SERIES_SETTINGS', ['enabled' => $s['enabled'], 'days' => $s['days'], 'hour' => $s['hour'], 'audience' => $s['audience']]);
        jsonResponse(['success' => true]);
    });

    // Leave one email out of the series (or put it back).
    $router->post('/api/admin/email-series/email', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $key = (string) body($b, 'key', '');
        if (!emailSeriesFind($key)) {
            jsonResponse(['success' => false, 'error' => 'Unknown email.'], 404);
        }
        $s = emailSeriesSettings();
        $off = array_values(array_diff((array) $s['off'], [$key]));
        if ((bool) body($b, 'off', false)) {
            $off[] = $key;
        }
        $s['off'] = $off;
        emailSeriesSave($s);
        jsonResponse(['success' => true]);
    });

    $router->get('/api/admin/email-series/preview', function () {
        requireAdminAuth();
        $e = emailSeriesFind((string) query('key', ''));
        if (!$e) {
            jsonResponse(['success' => false, 'error' => 'Unknown email.'], 404);
        }
        [$html] = renderCampaign($e, 'preview@usevelcro.com');
        jsonResponse(['success' => true, 'subject' => $e['subject'], 'html' => $html]);
    });

    $router->post('/api/admin/email-series/test', function () {
        requireAdminAuth();
        $b = getJsonBody();
        $e = emailSeriesFind((string) body($b, 'key', ''));
        $to = strtolower(trim((string) body($b, 'email', '')));
        if (!$e) {
            jsonResponse(['success' => false, 'error' => 'Unknown email.'], 404);
        }
        if (!isValidEmail($to)) {
            jsonResponse(['success' => false, 'error' => 'Enter an email address to send the test to.'], 400);
        }
        if (!mailConfigured()) {
            jsonResponse(['success' => false, 'error' => 'Email is not configured on the server'], 503);
        }
        [$html, $text] = renderCampaign($e, $to);
        if (!sendEmailTo($to, '[Test] ' . $e['subject'], $html, $text)) {
            jsonResponse(['success' => false, 'error' => 'The test email could not be sent.'], 502);
        }
        jsonResponse(['success' => true]);
    });

    $router->post('/api/admin/email-series/send-now', function () {
        requireAdminAuth();
        if (!mailConfigured()) {
            jsonResponse(['success' => false, 'error' => 'Email is not configured on the server'], 503);
        }
        $id = emailSeriesSendNext('admin');
        if ($id === 0) {
            jsonResponse(['success' => false, 'error' => 'Nothing to send: no recipients, or every email is switched off.'], 400);
        }
        jsonResponse(['success' => true, 'campaign_id' => $id]);
    });
}
