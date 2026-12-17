<?php

namespace Mak8Tech\MobileWalletZm\Services;

use Mak8Tech\MobileWalletZm\Configuration\ProviderConfiguration;
use Mak8Tech\MobileWalletZm\Exceptions\PaymentStatusException;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction as Transaction;

class ZamtelService extends AbstractPaymentService
{
    /**
     * The API environment.
     */
    protected string $environment;

    /**
     * The provider name.
     */
    protected string $provider = 'zamtel';

    /**
     * Create a new Zamtel service instance.
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        string $apiSecret
    ) {
        parent::__construct($baseUrl, $apiKey, $apiSecret);

        $this->environment = ProviderConfiguration::stringConfig('mobile_wallet.zamtel.environment', 'sandbox');
    }

    protected function environmentSettings(): array
    {
        return ['environment' => $this->environment];
    }

    /**
     * Authenticate with Zamtel Kwacha API.
     */
    public function authenticate(): string
    {
        $this->validateConfiguration();

        $response = $this->getHttpClient()->withBasicAuth($this->apiKey, $this->apiSecret)
            ->post("{$this->baseUrl}/auth/token", [
                'grant_type' => 'client_credentials',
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
        $narration = $transaction->narration;

        // Get authentication token
        $accessToken = $this->authenticate();

        // Prepare request payload
        $payload = [
            'phone_number' => $phoneNumber,
            'amount' => (string) $amount,
            'currency' => $transaction->currency,
            'reference' => $transaction->transaction_id,
            'callback_url' => config('mobile_wallet.callback_url'),
            'narration' => $narration ?? "Payment of {$amount} ".config('mobile_wallet.currency', 'ZMW'),
        ];

        // Update transaction with request data
        $transaction->update([
            'raw_request' => $payload,
        ]);

        // Make API request
        $response = $this->getHttpClient()->withToken($accessToken)
            ->post("{$this->baseUrl}/payments/request", $payload);

        if (! $response->successful()) {
            $this->handlePaymentRequestException('Collection submission failed', $response, $transaction);
        }

        $result = $response->json();

        if (! is_string($result['transaction_id'] ?? null) || trim($result['transaction_id']) === '') {
            $this->handlePaymentRequestException('Missing collection reference', $response, $transaction);
        }

        // Update transaction with provider ID
        $transaction->update([
            'provider_transaction_id' => $result['transaction_id'] ?? null,
            'raw_response' => $result,
        ]);

        return [
            'success' => true,
            'transaction_id' => $transaction->transaction_id,
            'provider_transaction_id' => $result['transaction_id'] ?? null,
            'status' => 'pending',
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
            ->get("{$this->baseUrl}/payments/status/{$transaction->provider_transaction_id}");

        if (! $response->successful()) {
            $this->handlePaymentStatusException('Status enquiry failed', $response);
        }

        $result = $response->json();

        $result = is_array($result) ? $result : [];

        return $this->applyVerifiedStatus($transaction, $result, $result['transaction_id'] ?? null, ['successful', 'completed']);
    }

    public function processCallback(array $payload): array
    {
        return $this->verifyNotification('provider_transaction_id', $payload['transaction_id'] ?? null);
    }
}
