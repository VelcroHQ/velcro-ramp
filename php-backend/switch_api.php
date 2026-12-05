<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class SwitchApiClient
{
    private string $baseUrl;
    private string $serviceKey;

    public function __construct()
    {
        $this->baseUrl = rtrim(SWITCH_BASE_URL, '/');
        $this->serviceKey = SWITCH_SERVICE_KEY;
    }

    /**
     * Make a request to the Switch API with retries.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function request(string $endpoint, array $options = [], int $retries = 2): array
    {
        $url = $this->baseUrl . $endpoint;
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'x-service-key: ' . $this->serviceKey,
        ];
        if (isset($options['headers'])) {
            foreach ($options['headers'] as $k => $v) {
                if (is_int($k)) {
                    $headers[] = $v;
                } else {
                    $headers[] = "{$k}: {$v}";
                }
            }
            unset($options['headers']);
        }
        $options['headers'] = $headers;
        $options['retries'] = $retries;
        $options['timeout'] = $options['timeout'] ?? 30;

        return httpRequest($options['method'] ?? 'GET', $url, $options);
    }

    public function getAssets(): array
    {
        return $this->request('/asset');
    }

    public function getRates(array $query = []): array
    {
        $qs = http_build_query($query);
        return $this->request('/rates' . ($qs ? '?' . $qs : ''));
    }

    public function getInstitutions(array $query = []): array
    {
        $qs = http_build_query($query);
        return $this->request('/institution' . ($qs ? '?' . $qs : ''));
    }

    public function lookupBeneficiary(string $country, array $beneficiary): array
    {
        return $this->request('/institution/lookup', [
            'method' => 'POST',
            'body' => ['country' => $country, 'beneficiary' => $beneficiary],
        ]);
    }

    public function amlLookup(array $payload): array
    {
        return $this->request('/compliance/aml/lookup', [
            'method' => 'POST',
            'body' => $payload,
        ]);
    }

    public function getAmlHistories(array $query = []): array
    {
        $qs = http_build_query($query);
        return $this->request('/compliance/aml' . ($qs ? '?' . $qs : ''));
    }

    public function getRequirements(array $query): array
    {
        $qs = http_build_query($query);
        return $this->request('/requirement?' . $qs);
    }

    public function getRate(array $payload): array
    {
        $direction = $payload['direction'];
        $endpoint = $direction === 'ONRAMP' ? '/onramp/rate' : '/offramp/rate';
        $body = array_filter([
            'asset' => $payload['asset'] ?? null,
            'country' => $payload['country'],
            'currency' => $payload['currency'] ?? null,
            'channel' => $payload['channel'] ?? null,
            'developer_fee' => getPlatformFee(),
            'developer_recipient' => getDeveloperRecipientForAsset($payload['asset'] ?? null),
        ], static fn ($v) => $v !== null && $v !== '');
        return $this->request($endpoint, ['method' => 'POST', 'body' => $body]);
    }

    public function initiateOrder(array $payload): array
    {
        $direction = $payload['direction'];
        $endpoint = $direction === 'ONRAMP' ? '/onramp/initiate' : '/offramp/initiate';
        $body = [
            'amount' => $payload['amount'],
            'country' => $payload['country'],
            'asset' => $payload['asset'],
            'currency' => $payload['currency'] ?? null,
            'channel' => $payload['channel'] ?? null,
            'beneficiary' => $payload['beneficiary'] ?? null,
            'exact_output' => $payload['exact_output'] ?? false,
            'reference' => $payload['reference'],
            'reason' => $payload['reason'] ?? 'PERSONAL_TRANSFER',
            'narration' => 'Velcro Settlement',
        ];
        $recipient = getDeveloperRecipientForAsset($payload['asset'] ?? null);
        if ($recipient !== '') {
            // A store order passes its own fee: ours plus the merchant's markup.
            $body['developer_fee'] = $payload['developer_fee'] ?? getPlatformFee();
            $body['developer_recipient'] = $recipient;
        }
        $callbackUrl = !empty($payload['callback_url'])
            ? $payload['callback_url']
            : (CALLBACK_URL !== '' ? (CALLBACK_URL . '/webhook/switch') : null);
        if ($callbackUrl !== null) {
            $body['callback_url'] = $callbackUrl;
        }
        if ($direction === 'OFFRAMP') {
            // static: the same permanent address for the same bank account (payment links). Orders use one-off addresses.
            $body['static'] = !empty($payload['static']);
            $body['sender_name'] = 'Velcro Ramp';
            if (!empty($payload['refund_address'])) {
                $body['refund_address'] = $payload['refund_address'];
            }
        } elseif ($direction === 'ONRAMP') {
            // Required by Switch for MOBILEMONEY buys: the wallet it sends the payment request to.
            if (!empty($payload['payer'])) {
                $body['payer'] = $payload['payer'];
            }
            if (empty($body['beneficiary']) && !empty($payload['wallet_address'])) {
                $body['beneficiary'] = [
                    'holder_type' => 'INDIVIDUAL',
                    'holder_name' => $payload['holder_name'] ?? 'Customer',
                    'wallet_address' => $payload['wallet_address'],
                ];
            }
        }
        // Remove null/empty optional fields before sending
        $body = array_filter($body, static function ($v, $k) {
            if ($k === 'exact_output' || $k === 'static') {
                return true;
            }
            return $v !== null && $v !== '';
        }, ARRAY_FILTER_USE_BOTH);
        return $this->request($endpoint, ['method' => 'POST', 'body' => $body]);
    }

    public function getPaymentStatus(string $reference, int $timeout = 4): array
    {
        return $this->request('/payment/status?reference=' . urlencode($reference), [
            'timeout' => $timeout,
        ], 0);
    }

    /** The latest payment made to a deposit address (used for payment links' permanent addresses). */
    public function getPaymentStatusByAddress(string $address, int $timeout = 8): array
    {
        return $this->request('/payment/status?address=' . urlencode($address), [
            'timeout' => $timeout,
        ], 0);
    }

    public function confirmPayment(string $reference, ?string $hash = null): array
    {
        $body = ['reference' => $reference];
        if ($hash !== null) {
            $body['hash'] = $hash;
        }
        return $this->request('/payment/confirm', ['method' => 'POST', 'body' => $body]);
    }

    public function getHistory(array $query = []): array
    {
        $qs = http_build_query($query);
        return $this->request('/payment/history' . ($qs ? '?' . $qs : ''));
    }

    /** Countries, channels, payout limits and payout times. direction: OFFRAMP or ONRAMP. */
    public function getCoverage(string $direction = 'OFFRAMP'): array
    {
        return $this->request('/coverage?direction=' . urlencode($direction), ['timeout' => 15], 1);
    }

    public function getDeveloperFees(): array
    {
        return $this->request('/developer/fees');
    }

    public function withdraw(string $asset, string $recipientAddress): array
    {
        return $this->request('/developer/withdraw', [
            'method' => 'POST',
            'body' => [
                'asset' => $asset,
                'beneficiary' => ['wallet_address' => $recipientAddress],
            ],
        ]);
    }

    // ─── Swaps (one stablecoin to another, e.g. USDT on TRON to USDC on Base) ───

    /** Price for a swap. Switch's quote has no developer-fee field, so its destination is before our fee. */
    public function swapQuote(string $fromAsset, string $toAsset, float $amount): array
    {
        return $this->request('/swap/quote', ['method' => 'POST', 'body' => [
            'amount' => $amount,
            'from_asset' => $fromAsset,
            'to_asset' => $toAsset,
            'exact_output' => false,
        ], 'timeout' => 15], 1);
    }

    /** Starts a swap. Sent once (no retries): a timed-out retry could open a second order. */
    public function initiateSwap(array $p): array
    {
        $body = array_filter([
            'amount' => $p['amount'],
            'from_asset' => $p['from_asset'],
            'to_asset' => $p['to_asset'],
            'beneficiary' => ['wallet_address' => $p['wallet_address']],
            'exact_output' => false,
            'reference' => $p['reference'],
            'callback_url' => $p['callback_url'] ?? null,
            'developer_fee' => $p['developer_fee'] ?? null,
            'developer_recipient' => $p['developer_recipient'] ?? null,
            'refund_address' => $p['refund_address'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');
        return $this->request('/swap/initiate', ['method' => 'POST', 'body' => $body], 0);
    }

    // ─── Admin: missed status updates and reconciliation ───

    /** Status updates Switch sent us (or failed to). Filters: type, status (SUCCESSFUL|FAILED), search, start_date, end_date, page, limit. */
    public function getWebhookHistory(array $query = []): array
    {
        $qs = http_build_query(array_filter($query, static fn ($v) => $v !== null && $v !== ''));
        return $this->request('/webhook/history' . ($qs ? '?' . $qs : ''), ['timeout' => 20], 0);
    }

    /** Asks Switch to send a payment's status update again. */
    public function resendWebhook(string $reference): array
    {
        return $this->request('/webhook/resend', ['method' => 'POST', 'body' => ['reference' => $reference], 'timeout' => 20], 0);
    }

    /** Switch's own totals for a date range (YYYY-MM-DD): volume, count, fees, and breakdowns. */
    public function getPaymentSummary(?string $start = null, ?string $end = null): array
    {
        $qs = http_build_query(array_filter(['start_date' => $start, 'end_date' => $end]));
        return $this->request('/payment/summary' . ($qs ? '?' . $qs : ''), ['timeout' => 20], 0);
    }
}

// Singleton accessor for shared-hosting simplicity
function switchApi(): SwitchApiClient
{
    static $client;
    if (!isset($client)) {
        $client = new SwitchApiClient();
    }
    return $client;
}
