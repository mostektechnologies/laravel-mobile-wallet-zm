<?php

namespace Mak8Tech\MobileWalletZm\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mak8Tech\MobileWalletZm\Configuration\ProviderConfiguration;
use Mak8Tech\MobileWalletZm\Exceptions\PaymentStatusException;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction as Transaction;

class AirtelService extends AbstractPaymentService
{
    /**
     * The API environment.
     */
    protected string $environment;

    /**
     * The provider name.
     */
    protected string $provider = 'airtel';

    /**
     * Create a new Airtel service instance.
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        string $apiSecret
    ) {
        parent::__construct($baseUrl, $apiKey, $apiSecret);

        $this->environment = ProviderConfiguration::stringConfig('mobile_wallet.airtel.environment', 'sandbox');
    }

    protected function environmentSettings(): array
    {
        return ['environment' => $this->environment];
    }

    /**
     * Authenticate with Airtel Money API.
     */
    public function authenticate(): string
    {
        $this->validateConfiguration();

        $cache = Cache::store(config('mobile_wallet.cache.store'));
        $cacheKey = $this->tokenCacheKey();
        $cachedToken = $cache->get($cacheKey);

        if (is_string($cachedToken) && trim($cachedToken) !== '') {
            return $cachedToken;
        }

        // Airtel Zambia documents a JSON body with no Basic authentication header.
        $response = $this->getHttpClient()
            ->post("{$this->baseUrl}/auth/oauth2/token", [
                'client_id' => $this->apiKey,
                'client_secret' => $this->apiSecret,
                'grant_type' => 'client_credentials',
            ]);

        if (! $response->successful()) {
            $this->handleAuthenticationException('Authentication failed', $response);
        }

        $data = $response->json();

        if (! is_string($data['access_token'] ?? null) || trim($data['access_token']) === '') {
            $this->handleAuthenticationException('Missing access token', $response);
        }

        $ttl = (int) ($data['expires_in'] ?? config('mobile_wallet.airtel.token_ttl', 3600));
        if ($ttl > 0) {
            $cache->put($cacheKey, $data['access_token'], $ttl);
        }

        return $data['access_token'];
    }

    private function tokenCacheKey(): string
    {
        return 'mobile_wallet:airtel:token:'.sha1($this->baseUrl.'|'.$this->apiKey);
    }

    /**
     * Request a payment from a mobile money subscriber.
     */
    protected function submitCollection(Transaction $transaction): array
    {
        $country = (string) config('mobile_wallet.country_code', 'ZM');
        $amount = (float) $transaction->amount;
        // Airtel Zambia requires the MSISDN without the 260 country code.
        $msisdn = substr($this->formatPhoneNumber($transaction->phone_number), 3);

        // Get authentication token
        $accessToken = $this->authenticate();

        // Prepare request payload
        $payload = [
            'reference' => $transaction->transaction_id,
            'subscriber' => [
                'country' => $country,
                'currency' => $transaction->currency,
                'msisdn' => $msisdn,
            ],
            'transaction' => [
                'amount' => $amount,
                'country' => $country,
                'currency' => $transaction->currency,
                'id' => (string) Str::uuid(),
            ],
        ];

        // Update transaction with request data
        $transaction->update([
            'provider_transaction_id' => $payload['transaction']['id'],
            'raw_request' => $payload,
        ]);

        // Make API request
        $response = $this->getHttpClient()->withToken($accessToken)
            ->withHeaders([
                'X-Country' => $country,
                'X-Currency' => $transaction->currency,
            ])
            ->post("{$this->baseUrl}/merchant/v1/payments/", $payload);

        if (! $response->successful()) {
            $this->handlePaymentRequestException('Collection submission failed', $response, $transaction);
        }

        $result = $response->json();
        if (is_array($result) && (($result['status']['success'] ?? true) === false)) {
            $this->handlePaymentRequestException('Collection submission failed', $response, $transaction);
        }

        // An accepted submission is never proof of payment.
        $transaction->update(['raw_response' => $result]);

        return [
            'success' => true,
            'transaction_id' => $transaction->transaction_id,
            'provider_transaction_id' => $transaction->provider_transaction_id,
            'status' => $transaction->status,
        ];
    }

    /**
     * Check the status of a transaction.
     */
    public function checkTransactionStatus(string $transactionId): array
    {
        // Find the transaction
        $transaction = Transaction::where('transaction_id', $transactionId)
            ->where('provider', $this->provider)
            ->firstOrFail();

        if (! is_string($transaction->provider_transaction_id) || $transaction->provider_transaction_id === '') {
            throw new PaymentStatusException('Missing provider reference', $this->provider);
        }

        $this->validateStatusCurrency($transaction);
        $accessToken = $this->authenticate();

        // Make API request
        $response = $this->getHttpClient()->withToken($accessToken)
            ->withHeaders([
                'X-Country' => (string) config('mobile_wallet.country_code', 'ZM'),
                'X-Currency' => $transaction->currency,
            ])
            ->get("{$this->baseUrl}/standard/v1/payments/{$transaction->provider_transaction_id}");

        if (! $response->successful()) {
            $this->handlePaymentStatusException('Status enquiry failed', $response);
        }

        $result = $response->json();

        $result = is_array($result) ? $result : [];
        $payment = $result['data']['transaction'] ?? [];
        $payment = is_array($payment) ? $payment : [];

        // Airtel status codes: TS success, TF failed, TE expired, TA ambiguous, TIP in progress.
        return $this->applyVerifiedStatus($transaction, $payment, $payment['id'] ?? null, ['ts']);
    }

    public function processCallback(array $payload): array
    {
        return $this->verifyNotification('provider_transaction_id', $payload['transaction']['id'] ?? null);
    }
}
