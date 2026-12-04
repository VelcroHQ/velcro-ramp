<?php

declare(strict_types=1);

/**
 * Saved payout accounts for a verified email: the bank accounts and mobile money numbers its past
 * paid sells went to, newest first, so the sell form can offer "Pay to my OPay ••6789" on any device.
 * Read from completed orders: nothing extra is stored.
 */

const SAVED_ACCOUNTS_LIMIT = 6;

/** One account per country + bank + number, from completed sells, newest first. */
function savedAccountsFor(string $email): array
{
    $rows = Database::safeSelect(
        "SELECT `country`, `beneficiary`, `meta`, `channel`, `deposit_bank_name`, `created_at` FROM `transactions`
         WHERE LOWER(`email`) = :e AND `type` = 'OFFRAMP' AND `status` = 'COMPLETED' ORDER BY `id` DESC LIMIT 200",
        ['e' => strtolower($email)],
        []
    );
    $out = [];
    foreach ($rows as $r) {
        $b = json_decode((string) ($r['beneficiary'] ?? ''), true);
        if (!is_array($b)) {
            continue;
        }
        $number = preg_replace('/\D/', '', (string) ($b['account_number'] ?? ($b['mobile_number'] ?? ($b['accountNumber'] ?? ''))));
        $code = (string) ($b['bank_code'] ?? ($b['mobile_network'] ?? ($b['bankCode'] ?? '')));
        if ($number === '' || str_contains($number, '*')) {
            continue;
        }
        $country = strtoupper((string) ($r['country'] ?? 'NG')) ?: 'NG';
        $key = $country . '|' . strtolower($code !== '' ? $code : (string) ($b['bank_name'] ?? '')) . '|' . $number;
        if (isset($out[$key])) {
            continue;
        }
        $out[$key] = [
            'country' => $country,
            'bank_name' => (string) ($b['bank_name'] ?? ($b['bankName'] ?? '')),
            'bank_code' => $code,
            'number' => $number,
            'name' => (string) ($b['holder_name'] ?? ($b['account_name'] ?? ($b['accountName'] ?? ''))),
        ];
        if (count($out) >= SAVED_ACCOUNTS_LIMIT) {
            break;
        }
    }
    return array_values($out);
}

function registerSavedAccountRoutes(Router $router): void
{
    $router->get('/api/saved-accounts', function () {
        $email = referralEmailFrom(query('email'));
        requireReferralAuth($email); // only for an email verified on this device
        jsonResponse(successResponse(['accounts' => savedAccountsFor($email)]));
    });
}
