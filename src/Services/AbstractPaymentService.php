<?php

namespace Mak8Tech\MobileWalletZm\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mak8Tech\MobileWalletZm\Exceptions\AuthenticationException;
use Mak8Tech\MobileWalletZm\Exceptions\InvalidTransactionException;
use Mak8Tech\MobileWalletZm\Exceptions\PaymentRequestException;
use Mak8Tech\MobileWalletZm\Exceptions\PaymentStatusException;
use Mak8Tech\MobileWalletZm\Exceptions\WebhookException;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction as Transaction;

abstract class AbstractPaymentService
{
    /**
     * The API base URL.
     */
    protected string $baseUrl;

    /**
     * The API key.
     */
    protected string $apiKey;

    /**
     * The API secret.
     */
    protected string $apiSecret;

    /**
     * The provider name.
     */
    protected string $provider;

    /**
     * Create a new payment service instance.
     */
    public function __construct(string $baseUrl, string $apiKey, string $apiSecret)
    {
        $this->baseUrl = $baseUrl;
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret;
    }

    /**
     * Authenticate with the API.
     */
    abstract public function authenticate(): string;

    /**
     * Request a payment from a mobile money subscriber.
     */
    public function requestPayment(
        string $phoneNumber,
        float $amount,
        ?string $reference = null,
        ?string $narration = null
    ): array {
        return $this->submitCollection($this->createTransaction($phoneNumber, $amount, $reference, $narration));
    }

    /**
     * Use a stable, merchant-scoped key for a single checkout across all drivers.
     * A duplicate returns the existing local state without repeating the debit.
     */
    public function requestPaymentOnce(
        string $key,
        string $phoneNumber,
        float $amount,
        ?string $reference = null,
        ?string $narration = null
    ): array {
        if (trim($key) === '' || strlen($key) > 255) {
            throw new InvalidTransactionException('Invalid checkout key', $this->provider);
        }

        if ((new Transaction)->getConnection()->transactionLevel() > 0) {
            throw new InvalidTransactionException('Commit checkout changes before submitting a collection.', $this->provider);
        }

        $attributes = $this->collectionAttributes($phoneNumber, $amount, $reference, $narration);
        $attributes['phone_number'] = $this->formatPhoneNumber($phoneNumber);
        $fingerprint = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
        $transaction = Transaction::query()->firstOrCreate(
            ['collection_key' => hash('sha256', $key)],
            $attributes + ['collection_fingerprint' => $fingerprint]
        );

        if (! hash_equals((string) $transaction->collection_fingerprint, $fingerprint)) {
            throw new InvalidTransactionException('Checkout key already used with different details', $this->provider, null, 409);
        }

        if (! $transaction->wasRecentlyCreated) {
            return [
                'success' => $transaction->isSuccessful(),
                'transaction_id' => $transaction->transaction_id,
                'provider_transaction_id' => $transaction->provider_transaction_id,
                'status' => $transaction->status,
                'replayed' => true,
            ];
        }

        return $this->submitCollection($transaction);
    }

    protected function submitCollection(Transaction $transaction): array
    {
        throw new \LogicException('This driver does not support keyed collections.');
    }

    /**
     * Check the status of a transaction.
     */
    abstract public function checkTransactionStatus(string $transactionId): array;

    /**
     * Process a callback/webhook from the provider.
     */
    protected function verifyNotification(string $column, mixed $id): array
    {
        if (! is_string($id) || trim($id) === '') {
            throw new WebhookException('Missing collection reference', $this->provider);
        }

        $transaction = Transaction::query()->where('provider', $this->provider)->where($column, $id)->sole();
        if ($transaction->isPending()) {
            $this->checkTransactionStatus($transaction->transaction_id);
            $transaction->refresh();
        }

        return [
            'success' => true,
            'transaction_id' => $transaction->transaction_id,
            'status' => $transaction->status,
        ];
    }

    private function decimalAmount(mixed $value): ?string
    {
        if (! is_numeric($value) || ! preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', (string) $value, $parts)) {
            return null;
        }

        return (int) $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
    }

    protected function applyVerifiedStatus(Transaction $transaction, array $result, mixed $id, array $successCodes): array
    {
        $expected = $this->provider === 'mtn' ? $transaction->transaction_id : $transaction->provider_transaction_id;
        if (! is_string($id) || $id === '' || $id !== $expected
            || ($result['currency'] ?? null) !== $transaction->currency
            || $this->decimalAmount($result['amount'] ?? null) !== $transaction->amount
            || ! is_string($result['status'] ?? null)) {
            throw new PaymentStatusException('Incomplete or mismatched collection details', $this->provider);
        }

        $status = strtolower($result['status']);
        if (in_array($status, $successCodes, true)) {
            $transaction->markAsPaid();
        } elseif (in_array($status, ['failed', 'cancelled', 'rejected'], true)) {
            $transaction->markAsFailed('Provider declined collection');
        } else {
            $transaction->refresh();
        }

        return [
            'success' => true,
            'transaction_id' => $transaction->transaction_id,
            'status' => $transaction->status,
            'details' => $result,
        ];
    }

    abstract public function processCallback(array $payload): array;

    /**
     * Create a transaction record.
     */
    public function createTransaction(
        string $phoneNumber,
        float $amount,
        ?string $reference = null,
        ?string $narration = null,
        $transactionable = null
    ): Transaction {
        $transaction = new Transaction($this->collectionAttributes($phoneNumber, $amount, $reference, $narration));

        if ($transactionable) {
            $transaction->transactionable()->associate($transactionable);
        }

        $transaction->save();

        return $transaction;
    }

    /**
     * @return array{
     *     provider: string,
     *     phone_number: string,
     *     amount: float,
     *     currency: mixed,
     *     reference: string,
     *     narration: string,
     *     status: string
     * }
     */
    private function collectionAttributes(string $phoneNumber, float $amount, ?string $reference, ?string $narration): array
    {
        $this->formatPhoneNumber($phoneNumber);
        if (! is_finite($amount) || $amount < 0.01 || $amount > 99999999.99 || round($amount, 2) !== $amount) {
            throw new InvalidTransactionException('Invalid collection amount', $this->provider);
        }

        return [
            'provider' => $this->provider,
            'phone_number' => $phoneNumber,
            'amount' => $amount,
            'currency' => config('mobile_wallet.currency', 'ZMW'),
            'reference' => $reference ?? 'Payment of '.$amount.' '.config('mobile_wallet.currency', 'ZMW'),
            'narration' => $narration ?? 'Mobile wallet payment',
            'status' => 'pending',
        ];
    }

    /**
     * Update a transaction with a response.
     */
    protected function updateTransactionWithResponse(Transaction $transaction, array $response, ?string $status = null): Transaction
    {
        $data = [
            'raw_response' => $response,
        ];

        if ($status) {
            throw new \LogicException('Use verified status transitions.');
        }

        $transaction->update($data);

        return $transaction;
    }

    /**
     * Get the HTTP client with appropriate headers.
     */
    protected function getHttpClient(?string $accessToken = null): \Illuminate\Http\Client\PendingRequest
    {
        $client = Http::acceptJson()
            ->contentType('application/json')
            ->withoutRedirecting()
            ->timeout((int) config('mobile_wallet.request.timeout', 30));

        if ($accessToken) {
            $client->withToken($accessToken);
        }

        return $client;
    }

    /**
     * Format the phone number for the provider.
     */
    protected function formatPhoneNumber(string $phoneNumber): string
    {
        $number = preg_replace('/[\s()-]+/', '', $phoneNumber);
        if (! preg_match('/^(?:\+?260|0)?([79][0-9]{8})$/D', $number, $match)) {
            throw new InvalidTransactionException('Invalid Zambian mobile number', $this->provider);
        }

        return '260'.$match[1];
    }

    /**
     * Handle authentication exception.
     */
    protected function handleAuthenticationException(string $message, $response): never
    {
        $this->logError('Authentication error', $message, $response);

        throw new AuthenticationException(
            $message,
            $this->provider,
            $response instanceof \Illuminate\Http\Client\Response ? $response->json() : $response
        );
    }

    /**
     * Handle payment request exception.
     */
    protected function handlePaymentRequestException(string $message, $response, ?Transaction $transaction = null): never
    {
        // Transport errors do not establish the final financial outcome.

        $this->logError('Payment request error', $message, $response);

        throw new PaymentRequestException(
            $message,
            $this->provider,
            $response instanceof \Illuminate\Http\Client\Response ? $response->json() : $response
        );
    }

    /**
     * Handle payment status exception.
     */
    protected function handlePaymentStatusException(string $message, $response): never
    {
        $this->logError('Payment status error', $message, $response);

        throw new PaymentStatusException(
            $message,
            $this->provider,
            $response instanceof \Illuminate\Http\Client\Response ? $response->json() : $response
        );
    }

    /**
     * Handle webhook exception.
     */
    protected function handleWebhookException(string $message, $response): never
    {
        $this->logError('Webhook error', $message, $response);

        throw new WebhookException(
            $message,
            $this->provider,
            $response instanceof \Illuminate\Http\Client\Response ? $response->json() : $response
        );
    }

    /**
     * Handle invalid transaction exception.
     */
    protected function handleInvalidTransactionException(string $message, $details = null): never
    {
        $this->logError('Invalid transaction', $message, $details);

        throw new InvalidTransactionException(
            $message,
            $this->provider,
            $details
        );
    }

    /**
     * Log an error with context.
     */
    protected function logError(string $type, string $message, $details = null): void
    {
        Log::error("Mobile Wallet [{$this->provider}] {$type}: {$message}", [
            'provider' => $this->provider,
            'http_status' => $details instanceof \Illuminate\Http\Client\Response ? $details->status() : null,
        ]);
    }

    /**
     * Log information with context.
     */
    protected function logInfo(string $message, array $context = []): void
    {
        Log::info("Mobile Wallet [{$this->provider}]: {$message}", array_merge(['provider' => $this->provider], $context));
    }
}
