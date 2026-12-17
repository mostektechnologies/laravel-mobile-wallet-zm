<?php

namespace Mak8Tech\MobileWalletZm\Services;

use Illuminate\Support\Str;
use Mak8Tech\MobileWalletZm\Configuration\ProviderConfiguration;
use Mak8Tech\MobileWalletZm\Exceptions\PaymentStatusException;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction as Transaction;

class MTNService extends AbstractPaymentService
{
    /**
     * The collection subscription key.
     */
    protected string $collectionSubscriptionKey;

    /**
     * The API environment.
     */
    protected string $environment;

    /**
     * The provider name.
     */
    protected string $provider = 'mtn';

    /**
     * Create a new MTN service instance.
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        string $apiSecret
    ) {
        parent::__construct($baseUrl, $apiKey, $apiSecret);

        $this->collectionSubscriptionKey = ProviderConfiguration::stringConfig('mobile_wallet.mtn.collection_subscription_key');
        $this->environment = ProviderConfiguration::stringConfig('mobile_wallet.mtn.environment', 'sandbox');
    }

    protected function environmentSettings(): array
    {
        return ['environment' => $this->environment, 'collection_subscription_key' => $this->collectionSubscriptionKey];
    }

    /**
     * Authenticate with MTN MoMo API.
     */
    public function authenticate(): string
    {
        $this->validateConfiguration();

        $response = $this->getHttpClient()->withHeaders([
            'Ocp-Apim-Subscription-Key' => $this->collectionSubscriptionKey,
        ])->withBasicAuth($this->apiKey, $this->apiSecret)
            ->post("{$this->baseUrl}/collection/token/", [
                'grant_type' => 'client_credentials',
            ]);

        if (! $response->successful()) {
            $this->handleAuthenticationException(
                'MTN MoMo authentication failed',
                $response
            );
        }

        $data = $response->json();

        $this->logInfo('Successfully authenticated with MTN MoMo');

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
        $reference = $transaction->reference;
        $narration = $transaction->narration;

        // Get authentication token
        $accessToken = $this->authenticate();

        // Create a UUID for the transaction
        $externalTransactionId = (string) Str::uuid();

        // Prepare request payload
        $payload = [
            'amount' => (string) $amount,
            'currency' => $transaction->currency,
            'externalId' => $transaction->transaction_id,
            'payer' => [
                'partyIdType' => 'MSISDN',
                'partyId' => $phoneNumber,
            ],
            'payerMessage' => $narration ?? 'Payment',
            'payeeNote' => $reference ?? "Payment of {$amount} ".config('mobile_wallet.currency', 'ZMW'),
        ];

        // Update transaction with request data
        $transaction->update([
            'provider_transaction_id' => $externalTransactionId,
            'raw_request' => $payload,
        ]);

        $headers = [
            'Authorization' => "Bearer {$accessToken}",
            'X-Reference-Id' => $externalTransactionId,
            'X-Target-Environment' => $this->environment === 'production' ? 'mtnzambia' : $this->environment,
            'Ocp-Apim-Subscription-Key' => $this->collectionSubscriptionKey,
        ];
        $callback = config('mobile_wallet.mtn.callback_url');
        if ($callback) {
            if (! filter_var($callback, FILTER_VALIDATE_URL) || parse_url($callback, PHP_URL_SCHEME) !== 'https') {
                throw new \InvalidArgumentException('An HTTPS MTN callback URL is required.');
            }
            $headers['X-Callback-Url'] = $callback;
        }

        $response = $this->getHttpClient()->withHeaders($headers)
            ->post("{$this->baseUrl}/collection/v1_0/requesttopay", $payload);

        if ($response->status() !== 202) {
            $this->handlePaymentRequestException(
                'MTN MoMo payment request failed',
                $response,
                $transaction
            );
        }

        // Update transaction with provider ID
        $transaction->update([
            'provider_transaction_id' => $externalTransactionId,
            'raw_response' => [
                'status_code' => $response->status(),
                'headers' => $response->headers(),
            ],
        ]);

        return [
            'success' => true,
            'transaction_id' => $transaction->transaction_id,
            'provider_transaction_id' => $externalTransactionId,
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
        $response = $this->getHttpClient()->withHeaders([
            'Authorization' => "Bearer {$accessToken}",
            'X-Target-Environment' => $this->environment === 'production' ? 'mtnzambia' : $this->environment,
            'Ocp-Apim-Subscription-Key' => $this->collectionSubscriptionKey,
        ])->get("{$this->baseUrl}/collection/v1_0/requesttopay/{$transaction->provider_transaction_id}");

        if (! $response->successful()) {
            $this->handlePaymentStatusException(
                'MTN MoMo status check failed',
                $response
            );
        }

        $result = $response->json();

        $result = is_array($result) ? $result : [];

        return $this->applyVerifiedStatus($transaction, $result, $result['externalId'] ?? null, ['successful']);
    }

    protected function formatPhoneNumber(string $phoneNumber): string
    {
        if ($this->environment === 'sandbox' && preg_match('/^\+?467331234[0-9]{2}$/D', $phoneNumber)) {
            return ltrim($phoneNumber, '+');
        }

        return parent::formatPhoneNumber($phoneNumber);
    }

    public function processCallback(array $payload): array
    {
        if (isset($payload['externalId'])) {
            return $this->verifyNotification('transaction_id', $payload['externalId']);
        }

        return $this->verifyNotification('provider_transaction_id', $payload['referenceId'] ?? null);
    }
}
