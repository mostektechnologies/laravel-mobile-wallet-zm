<?php

namespace Mak8Tech\MobileWalletZm\Services;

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

        $response = $this->getHttpClient()->withBasicAuth($this->apiKey, $this->apiSecret)
            ->post("{$this->baseUrl}/auth/oauth2/token", [
                'grant_type' => 'client_credentials',
                'client_id' => $this->apiKey,
                'client_secret' => $this->apiSecret,
            ]);

        if (! $response->successful()) {
            $this->handleAuthenticationException('Authentication failed', $response);
        }

        $data = $response->json();

        if (! is_string($data['access_token'] ?? null) || trim($data['access_token']) === '') {
            $this->handleAuthenticationException('Missing access token', $response);
        }

        return $data['access_token'];
    }

    /**
     * Request a payment from a mobile money subscriber.
     */
    protected function submitCollection(Transaction $transaction): array
    {
        $phoneNumber = $this->formatPhoneNumber($transaction->phone_number);
        $amount = (float) $transaction->amount;

        // Get authentication token
        $accessToken = $this->authenticate();

        // Prepare request payload
        $payload = [
            'reference' => $transaction->transaction_id,
            'subscriber' => [
                'country' => config('mobile_wallet.country_code', 'ZM'),
                'currency' => $transaction->currency,
                'msisdn' => $phoneNumber,
            ],
            'transaction' => [
                'amount' => $amount,
                'currency' => $transaction->currency,
                'id' => (string) Str::uuid(),
                'country' => config('mobile_wallet.country_code', 'ZM'),
            ],
        ];

        // Update transaction with request data
        $transaction->update([
            'provider_transaction_id' => $payload['transaction']['id'],
            'raw_request' => $payload,
        ]);

        // Make API request
        $response = $this->getHttpClient()->withToken($accessToken)
            ->post("{$this->baseUrl}/merchant/v1/payments/", $payload);

        if (! $response->successful()) {
            $this->handlePaymentRequestException('Collection submission failed', $response, $transaction);
        }

        $result = $response->json();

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
            ->get("{$this->baseUrl}/standard/v1/payments/{$transaction->provider_transaction_id}");

        if (! $response->successful()) {
            $this->handlePaymentStatusException('Status enquiry failed', $response);
        }

        $result = $response->json();

        $result = is_array($result) ? $result : [];
        $payment = $result['data']['transaction'] ?? $result['transaction'] ?? [];
        $payment = is_array($payment) ? $payment : [];

        return $this->applyVerifiedStatus($transaction, $payment, $payment['id'] ?? null, ['successful', 'completed']);
    }

    public function processCallback(array $payload): array
    {
        return $this->verifyNotification('provider_transaction_id', $payload['transaction']['id'] ?? null);
    }
}
