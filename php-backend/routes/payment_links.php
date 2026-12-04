<?php

declare(strict_types=1);

/**
 * Payment links: a customer with a verified email links a bank account and gets a permanent
 * address plus a shareable page (ramp.usevelcro.com/pay/{slug}). Anyone can send crypto to it,
 * and each payment is converted and paid to the linked bank. Switch assets only.
 *
 * Off until an admin turns it on (settings: payment_links_enabled); while off, the site shows
 * "Coming soon" and every customer endpoint here refuses. The permanent address comes from
 * Switch's static deposit addresses, which are connected once Switch confirms how they behave;
 * until then new links wait in SETTING_UP.
 */

const PAYMENT_LINK_ASSETS = [
    'solana:usdt' => ['symbol' => 'USDT', 'network' => 'Solana'],
    'solana:usdc' => ['symbol' => 'USDC', 'network' => 'Solana'],
];
const PAYMENT_LINK_MAX_ACTIVE = 5; // active links per email
const PAYMENT_LINK_RESERVED = ['admin', 'api', 'pay', 'velcro', 'support', 'help', 'about', 'contact', 'terms', 'privacy',
    'merchant', 'goat', 'ramp', 'www', 'login', 'signin', 'signup', 'official', 'team', 'security'];

function ensurePaymentLinksSchema(): void
{
    static $done = false;
    $flag = BASE_PATH . '/data/.payment_links_schema_v1';
    if ($done || file_exists($flag)) {
        $done = true;
        return;
    }
    Database::pdo()->exec("CREATE TABLE IF NOT EXISTS `payment_links` (
        `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `slug` VARCHAR(40) NOT NULL UNIQUE,
        `email` VARCHAR(255) NOT NULL,
        `display_name` VARCHAR(80) NOT NULL,
        `asset` VARCHAR(40) NOT NULL,
        `bank_code` VARCHAR(20) NOT NULL,
        `bank_name` VARCHAR(120) NOT NULL,
        `account_number` VARCHAR(20) NOT NULL,
        `account_name` VARCHAR(160) NOT NULL,
        `address` VARCHAR(255) DEFAULT NULL,
        `provider_ref` VARCHAR(100) DEFAULT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'SETTING_UP',
        `created_at` DATETIME DEFAULT NULL,
        `updated_at` DATETIME DEFAULT NULL,
        `retired_at` DATETIME DEFAULT NULL,
        KEY `idx_email` (`email`),
        KEY `idx_address` (`address`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    @file_put_contents($flag, gmdate('c'));
    $done = true;
}

function paymentLinksEnabled(): bool
{
    return (bool) (loadSettings()['payment_links_enabled'] ?? false);
}

/** Ends the request while payment links are switched off in the admin. */
function requirePaymentLinksOn(): void
{
    if (!paymentLinksEnabled()) {
        jsonResponse(errorResponse('Payment links are coming soon.', 403), 403);
    }
    ensurePaymentLinksSchema();
}

function paymentLinkUrl(string $slug): string
{
    return 'https://ramp.usevelcro.com/pay/' . $slug;
}

/** What the owner sees: everything about their link, with the account number masked. */
function paymentLinkForOwner(array $l): array
{
    $asset = PAYMENT_LINK_ASSETS[$l['asset']] ?? ['symbol' => strtoupper((string) $l['asset']), 'network' => ''];
    return [
        'slug' => $l['slug'],
        'url' => paymentLinkUrl((string) $l['slug']),
        'display_name' => $l['display_name'],
        'symbol' => $asset['symbol'],
        'network' => $asset['network'],
        'address' => $l['status'] === 'ACTIVE' ? $l['address'] : null,
        'status' => $l['status'],
        'bank_name' => $l['bank_name'],
        'account_last4' => substr((string) $l['account_number'], -4),
        'account_name' => $l['account_name'],
        'created_at' => $l['created_at'],
    ];
}

function registerPaymentLinkRoutes(Router $router): void
{
    // Whether the feature is on, and which coins it takes. The site uses this to show "Soon" or the feature.
    $router->get('/api/payment-links/config', function () {
        jsonResponse(successResponse([
            'enabled' => paymentLinksEnabled(),
            'max_active' => PAYMENT_LINK_MAX_ACTIVE,
            'assets' => array_map(
                static fn ($code, $a) => ['code' => $code, 'symbol' => $a['symbol'], 'network' => $a['network']],
                array_keys(PAYMENT_LINK_ASSETS),
                PAYMENT_LINK_ASSETS
            ),
        ]));
    });

    // The owner's links (verified email only).
    $router->get('/api/payment-links', function () {
        requirePaymentLinksOn();
        $email = referralEmailFrom(query('email'));
        requireReferralAuth($email);
        $rows = Database::select(
            "SELECT * FROM `payment_links` WHERE `email` = :e ORDER BY CASE WHEN `status` = 'RETIRED' THEN 1 ELSE 0 END, `id` DESC LIMIT 50",
            ['e' => $email]
        );
        jsonResponse(successResponse(array_map('paymentLinkForOwner', $rows)));
    });

    // Create a link. The bank account name is checked with Switch, which will pay it.
    $router->post('/api/payment-links', function () {
        requirePaymentLinksOn();
        $b = getJsonBody();
        $email = referralEmailFrom(body($b, 'email'));
        requireReferralAuth($email);
        if (!rateLimitCheck('paylink_create_' . $email, 10, 3600) || !rateLimitCheck('paylink_create_ip_' . clientIp(), 20, 3600)) {
            jsonResponse(errorResponse('Too many attempts. Try again in an hour.', 429), 429);
        }

        $slug = strtolower(trim((string) body($b, 'slug', '')));
        $displayName = trim(preg_replace('/\s+/', ' ', (string) body($b, 'display_name', '')) ?? '');
        $asset = strtolower(trim((string) body($b, 'asset', '')));
        $bankCode = trim((string) body($b, 'bank_code', ''));
        $bankName = trim((string) body($b, 'bank_name', ''));
        $accountNumber = preg_replace('/\D/', '', (string) body($b, 'account_number', '')) ?? '';

        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{1,28}[a-z0-9])$/', $slug) || str_contains($slug, '--')) {
            jsonResponse(errorResponse('Link names use 3 to 30 lowercase letters, numbers or single hyphens.'), 400);
        }
        if (in_array($slug, PAYMENT_LINK_RESERVED, true)) {
            jsonResponse(errorResponse('That link name is reserved. Try another.'), 400);
        }
        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 60 || preg_match('/[<>]/', $displayName)) {
            jsonResponse(errorResponse('Enter the name people will see, 2 to 60 characters.'), 400);
        }
        if (!isset(PAYMENT_LINK_ASSETS[$asset])) {
            jsonResponse(errorResponse('Choose a coin for this link.'), 400);
        }
        if ($bankCode === '' || $bankName === '' || strlen($accountNumber) !== 10) {
            jsonResponse(errorResponse('Choose your bank and enter your 10-digit account number.'), 400);
        }
        if (Database::selectOne('SELECT `id` FROM `payment_links` WHERE `slug` = :s', ['s' => $slug])) {
            jsonResponse(errorResponse('That link name is taken. Try another.'), 409);
        }
        $active = (int) (Database::selectOne(
            "SELECT COUNT(*) AS `n` FROM `payment_links` WHERE `email` = :e AND `status` <> 'RETIRED'",
            ['e' => $email]
        )['n'] ?? 0);
        if ($active >= PAYMENT_LINK_MAX_ACTIVE) {
            jsonResponse(errorResponse('You have ' . PAYMENT_LINK_MAX_ACTIVE . ' active links. Retire one to create another.'), 400);
        }

        try {
            $lookup = switchApi()->lookupBeneficiary('NG', ['account_number' => $accountNumber, 'bank_code' => $bankCode]);
            $accountName = trim((string) ($lookup['data']['account_name'] ?? ''));
        } catch (Throwable $e) {
            error_log('[Payment links] account check failed: ' . $e->getMessage());
            $accountName = '';
        }
        if ($accountName === '') {
            jsonResponse(errorResponse('We could not verify this bank account. Check the bank and number.'), 400);
        }

        $now = date('Y-m-d H:i:s');
        Database::insert('payment_links', [
            'slug' => $slug,
            'email' => $email,
            'display_name' => $displayName,
            'asset' => $asset,
            'bank_code' => $bankCode,
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'account_name' => $accountName,
            'status' => 'SETTING_UP', // the Switch static address is attached here once connected
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        auditLog('PAYMENT_LINK_CREATED', ['slug' => $slug, 'email' => $email, 'asset' => $asset, 'bank' => $bankName, 'account_last4' => substr($accountNumber, -4)]);
        $row = Database::selectOne('SELECT * FROM `payment_links` WHERE `slug` = :s', ['s' => $slug]);
        jsonResponse(successResponse(paymentLinkForOwner($row ?: [])));
    });

    // Retire a link: its page stops working and nothing more is paid out through it.
    $router->post('/api/payment-links/([a-z0-9-]{3,30})/retire', function (string $slug) {
        requirePaymentLinksOn();
        $email = referralEmailFrom(body(getJsonBody(), 'email'));
        requireReferralAuth($email);
        $done = Database::execute(
            "UPDATE `payment_links` SET `status` = 'RETIRED', `retired_at` = :t, `updated_at` = :t2 WHERE `slug` = :s AND `email` = :e AND `status` <> 'RETIRED'",
            ['t' => date('Y-m-d H:i:s'), 't2' => date('Y-m-d H:i:s'), 's' => $slug, 'e' => $email]
        );
        if ($done < 1) {
            jsonResponse(errorResponse('Link not found'), 404);
        }
        auditLog('PAYMENT_LINK_RETIRED', ['slug' => $slug, 'email' => $email]);
        jsonResponse(successResponse(['slug' => $slug, 'status' => 'RETIRED']));
    });

    // The public pay page. Only what a payer needs: the name, the coin and the address. Never bank details.
    $router->get('/api/pay/([a-z0-9-]{3,30})', function (string $slug) {
        requirePaymentLinksOn();
        $l = Database::selectOne("SELECT * FROM `payment_links` WHERE `slug` = :s AND `status` <> 'RETIRED'", ['s' => $slug]);
        if (!$l) {
            jsonResponse(errorResponse('This payment link is not available.', 404), 404);
        }
        $asset = PAYMENT_LINK_ASSETS[$l['asset']] ?? ['symbol' => '', 'network' => ''];
        jsonResponse(successResponse([
            'slug' => $l['slug'],
            'display_name' => $l['display_name'],
            'symbol' => $asset['symbol'],
            'network' => $asset['network'],
            'status' => $l['status'],
            'address' => $l['status'] === 'ACTIVE' ? $l['address'] : null,
        ]));
    });

    // ─── Admin ───

    $router->get('/api/admin/payment-links', function () {
        requireAdminAuth();
        ensurePaymentLinksSchema();
        $rows = Database::safeSelect('SELECT * FROM `payment_links` ORDER BY `id` DESC LIMIT 200', [], []);
        jsonResponse(['enabled' => paymentLinksEnabled(), 'links' => array_map(static fn ($l) => paymentLinkForOwner($l) + ['email' => $l['email']], $rows)]);
    });

    $router->post('/api/admin/payment-links/settings', function () {
        requireAdminAuth();
        $on = (bool) body(getJsonBody(), 'enabled', false);
        $settings = loadSettings();
        $settings['payment_links_enabled'] = $on;
        if (!saveSettings($settings)) {
            jsonResponse(['success' => false, 'error' => 'Could not save the setting'], 500);
        }
        auditLog('PAYMENT_LINKS_' . ($on ? 'ENABLED' : 'DISABLED'), []);
        jsonResponse(['success' => true, 'enabled' => $on]);
    });
}
