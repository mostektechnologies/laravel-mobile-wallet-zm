<?php

namespace Mak8Tech\MobileWalletZm\Tests\Unit\Services;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction;
use Mak8Tech\MobileWalletZm\Services\AirtelService;
use Mak8Tech\MobileWalletZm\Tests\TestCase;

class AirtelServiceTest extends TestCase
{
    protected AirtelService $airtelService;

    protected function setUp(): void
    {
        parent::setUp();

        // Configure the Airtel settings
        config([
            'mobile_wallet.cache.store' => 'array',
            'mobile_wallet.airtel.base_url' => 'https://api.airtel.com',
            'mobile_wallet.airtel.api_key' => 'test-api-key',
            'mobile_wallet.airtel.api_secret' => 'test-api-secret',
            'mobile_wallet.airtel.environment' => 'sandbox',
            'mobile_wallet.airtel.endpoint_environment' => 'sandbox',
            'mobile_wallet.currency' => 'ZMW',
        ]);

        $this->airtelService = new AirtelService(
            config('mobile_wallet.airtel.base_url'),
            config('mobile_wallet.airtel.api_key'),
            config('mobile_wallet.airtel.api_secret')
        );
    }

    public function test_it_authenticates_successfully(): void
    {
        // Mock the HTTP response for authentication
        Http::fake([
            'https://api.airtel.com/auth/oauth2/token' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ], 200),
        ]);

        $accessToken = $this->airtelService->authenticate();

        // Verify the request matches the documented JSON body without Basic auth
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.airtel.com/auth/oauth2/token' &&
                   ! $request->hasHeader('Authorization') &&
                   $request['client_id'] === 'test-api-key' &&
                   $request['client_secret'] === 'test-api-secret' &&
                   $request['grant_type'] === 'client_credentials';
        });

        $this->assertEquals('test-access-token', $accessToken);
    }

    public function test_it_reuses_cached_token_within_expires_in(): void
    {
        Http::fake([
            'https://api.airtel.com/auth/oauth2/token' => Http::sequence()
                ->push(['access_token' => 'first-token', 'expires_in' => 180], 200)
                ->push(['access_token' => 'second-token', 'expires_in' => 180], 200),
        ]);

        $this->assertEquals('first-token', $this->airtelService->authenticate());
        $this->travel(179)->seconds();
        $this->assertEquals('first-token', $this->airtelService->authenticate());

        $tokenRequests = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->url() === 'https://api.airtel.com/auth/oauth2/token')
            ->count();
        $this->assertEquals(1, $tokenRequests);

        $this->travel(2)->seconds();
        $this->assertEquals('second-token', $this->airtelService->authenticate());

        $tokenRequests = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->url() === 'https://api.airtel.com/auth/oauth2/token')
            ->count();
        $this->assertEquals(2, $tokenRequests);
    }

    public function test_it_uses_one_token_for_collection_and_status_requests(): void
    {
        Http::fake([
            'https://api.airtel.com/auth/oauth2/token' => Http::response([
                'access_token' => 'shared-token',
                'expires_in' => 180,
            ], 200),
            'https://api.airtel.com/merchant/v1/payments/' => Http::response([
                'status' => ['success' => true, 'code' => '200'],
                'data' => ['transaction' => ['id' => 'provider-id', 'status' => 'SUCCESS']],
            ], 200),
            'https://api.airtel.com/standard/v1/payments/*' => fn () => Http::response([
                'data' => ['transaction' => [
                    'airtel_money_id' => 'MP210603.1234.L06941',
                    'id' => WalletTransaction::sole()->provider_transaction_id,
                    'message' => 'success',
                    'status' => 'TS',
                ]],
            ], 200),
        ]);

        $collection = $this->airtelService->requestPayment('0977123456', 100.00, 'REFERENCE123', 'Test payment');
        $status = $this->airtelService->checkTransactionStatus($collection['transaction_id']);

        $tokenRequests = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->url() === 'https://api.airtel.com/auth/oauth2/token')
            ->count();
        $this->assertEquals(1, $tokenRequests);
        $this->assertEquals('paid', $status['status']);
        $this->assertTrue(Cache::store('array')->has(
            'mobile_wallet:airtel:token:'.sha1('https://api.airtel.com|test-api-key')
        ));
    }

    public function test_it_requests_payment_successfully(): void
    {
        // Mock the HTTP responses for authentication and payment request
        Http::fake([
            'https://api.airtel.com/auth/oauth2/token' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ], 200),
            'https://api.airtel.com/merchant/v1/payments/' => Http::response([
                'data' => [
                    'transaction' => [
                        'id' => 'test-provider-transaction-id',
                        'status' => 'SUCCESS',
                    ],
                ],
                'status' => [
                    'code' => '200',
                    'message' => 'SUCCESS',
                    'response_code' => 'DP00800001006',
                    'success' => true,
                ],
            ], 200),
        ]);

        $response = $this->airtelService->requestPayment(
            '0977123456',
            100.00,
            'REFERENCE123',
            'Test payment'
        );

        // Verify the authentication request
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.airtel.com/auth/oauth2/token';
        });

        // Verify the payment request was sent with the documented headers and data
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.airtel.com/merchant/v1/payments/' &&
                   $request->header('Authorization')[0] === 'Bearer test-access-token' &&
                   $request->header('X-Country')[0] === 'ZM' &&
                   $request->header('X-Currency')[0] === 'ZMW' &&
                   $request['reference'] === WalletTransaction::sole()->transaction_id &&
                   $request['subscriber']['country'] === 'ZM' &&
                   $request['subscriber']['currency'] === 'ZMW' &&
                   $request['subscriber']['msisdn'] === '977123456' &&
                   (float) $request['transaction']['amount'] === 100.00;
        });

        $this->assertTrue($response['success']);
        $this->assertEquals('pending', $response['status']);
        $this->assertArrayHasKey('transaction_id', $response);
        $this->assertArrayHasKey('provider_transaction_id', $response);

        // Verify a transaction was created in the database
        $transaction = WalletTransaction::where('transaction_id', $response['transaction_id'])->first();
        $this->assertNotNull($transaction);
        $this->assertEquals('airtel', $transaction->provider);
        $this->assertEquals('0977123456', $transaction->phone_number);
        $this->assertEquals(100.00, $transaction->amount);
        $this->assertEquals('REFERENCE123', $transaction->reference);
        $this->assertEquals('Test payment', $transaction->narration);
    }

    public function test_it_checks_transaction_status_successfully(): void
    {
        // Create a test transaction
        $transaction = WalletTransaction::create([
            'provider' => 'airtel',
            'phone_number' => '0977123456',
            'amount' => 100.00,
            'currency' => 'ZMW',
            'reference' => 'REFERENCE123',
            'narration' => 'Test payment',
            'status' => 'pending',
            'transaction_id' => 'test-transaction-id',
            'provider_transaction_id' => 'test-provider-transaction-id',
        ]);

        // Mock the HTTP responses
        Http::fake([
            'https://api.airtel.com/auth/oauth2/token' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ], 200),
            'https://api.airtel.com/standard/v1/payments/test-provider-transaction-id' => Http::response([
                'data' => [
                    'transaction' => [
                        'airtel_money_id' => 'MP210603.1234.L06941',
                        'id' => 'test-provider-transaction-id',
                        'message' => 'success',
                        'status' => 'TS',
                    ],
                ],
                'status' => [
                    'code' => '200',
                    'message' => 'SUCCESS',
                    'response_code' => 'DP00800001006',
                    'success' => true,
                ],
            ], 200),
        ]);

        $response = $this->airtelService->checkTransactionStatus('test-transaction-id');

        // Verify the authentication request
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.airtel.com/auth/oauth2/token';
        });

        // Verify the status check request
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.airtel.com/standard/v1/payments/test-provider-transaction-id' &&
                   $request->header('Authorization')[0] === 'Bearer test-access-token' &&
                   $request->header('X-Country')[0] === 'ZM' &&
                   $request->header('X-Currency')[0] === 'ZMW';
        });

        $this->assertTrue($response['success']);
        $this->assertEquals('paid', $response['status']);
        $this->assertEquals('test-transaction-id', $response['transaction_id']);

        // Verify the transaction was updated
        $transaction->refresh();
        $this->assertEquals('paid', $transaction->status);
    }

    public function test_it_processes_callback_successfully(): void
    {
        // Create a test transaction
        $transaction = WalletTransaction::create([
            'provider' => 'airtel',
            'phone_number' => '0977123456',
            'amount' => 100.00,
            'currency' => 'ZMW',
            'reference' => 'REFERENCE123',
            'narration' => 'Test payment',
            'status' => 'pending',
            'transaction_id' => 'test-transaction-id',
            'provider_transaction_id' => 'test-provider-transaction-id',
        ]);

        // Prepare callback payload
        $payload = [
            'transaction' => [
                'id' => 'test-provider-transaction-id',
                'message' => 'Paid ZMW 100.00',
                'status_code' => 'TS',
                'airtel_money_id' => 'MP210603.1234.L06941',
            ],
        ];

        // Only an authenticated status enquiry can confirm this notification.
        Http::fakeSequence()
            ->push(['access_token' => 'fixture-token'])
            ->push(['data' => ['transaction' => [
                'airtel_money_id' => 'MP210603.1234.L06941',
                'id' => 'test-provider-transaction-id',
                'message' => 'success',
                'status' => 'TS',
            ]]]);

        $response = $this->airtelService->processCallback($payload);

        $this->assertTrue($response['success']);
        $this->assertEquals('test-transaction-id', $response['transaction_id']);
        $this->assertEquals('paid', $response['status']);

        // Verify the transaction was updated
        $transaction->refresh();
        $this->assertEquals('paid', $transaction->status);
        $this->assertNotNull($transaction->paid_at);
    }

    public function test_it_handles_failed_payment_in_callback(): void
    {
        // Create a test transaction
        $transaction = WalletTransaction::create([
            'provider' => 'airtel',
            'phone_number' => '0977123456',
            'amount' => 100.00,
            'currency' => 'ZMW',
            'reference' => 'REFERENCE123',
            'narration' => 'Test payment',
            'status' => 'pending',
            'transaction_id' => 'test-transaction-id',
            'provider_transaction_id' => 'test-provider-transaction-id',
        ]);

        // Prepare callback payload
        $payload = [
            'transaction' => [
                'id' => 'test-provider-transaction-id',
                'message' => 'Insufficient funds',
                'status_code' => 'TF',
                'airtel_money_id' => 'MP210603.1234.L06941',
            ],
        ];

        // Only an authenticated status enquiry can confirm this notification.
        Http::fakeSequence()
            ->push(['access_token' => 'fixture-token'])
            ->push(['data' => ['transaction' => [
                'airtel_money_id' => 'MP210603.1234.L06941',
                'id' => 'test-provider-transaction-id',
                'message' => 'Transaction failed',
                'status' => 'TF',
            ]]]);

        $response = $this->airtelService->processCallback($payload);

        $this->assertTrue($response['success']);
        $this->assertEquals('failed', $response['status']);

        // Verify the transaction was updated
        $transaction->refresh();
        $this->assertEquals('failed', $transaction->status);
        $this->assertNotNull($transaction->failed_at);
        $this->assertEquals('Provider declined collection', $transaction->message);
    }
}
