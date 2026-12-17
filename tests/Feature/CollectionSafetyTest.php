<?php

namespace Mak8Tech\MobileWalletZm\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Mak8Tech\MobileWalletZm\Exceptions\InvalidTransactionException;
use Mak8Tech\MobileWalletZm\Exceptions\PaymentStatusException;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction;
use Mak8Tech\MobileWalletZm\Services\MTNService;
use Mak8Tech\MobileWalletZm\Tests\TestCase;

class CollectionSafetyTest extends TestCase
{
    private MTNService $driver;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mobile_wallet.mtn.collection_subscription_key' => 'fixture',
            'mobile_wallet.mtn.base_url' => 'https://example.invalid',
            'mobile_wallet.mtn.environment' => 'mtnzambia',
            'mobile_wallet.mtn.endpoint_environment' => 'mtnzambia',
            'mobile_wallet.currency' => 'ZMW',
        ]);
        $this->driver = new MTNService('https://example.invalid', 'fixture', 'fixture');
    }

    public function test_same_checkout_is_submitted_only_once_and_conflicts_are_rejected(): void
    {
        Http::fakeSequence()->push(['access_token' => 'fixture'])->push([], 202);
        $first = $this->driver->requestPaymentOnce('order-1', '0977123456', 100);
        $second = $this->driver->requestPaymentOnce('order-1', '+260977123456', 100);

        $this->assertSame($first['transaction_id'], $second['transaction_id']);
        $this->assertTrue($second['replayed']);
        $this->assertSame('pending', $second['status']);
        Http::assertSentCount(2);

        $this->expectException(InvalidTransactionException::class);
        $this->driver->requestPaymentOnce('order-1', '0977123456', 101);
    }

    public function test_lost_response_preserves_the_reference_and_does_not_resubmit(): void
    {
        Http::fake([
            '*/token/' => Http::response(['access_token' => 'fixture']),
            '*/requesttopay' => function ($request) {
                $this->assertSame(WalletTransaction::sole()->provider_transaction_id, $request->header('X-Reference-Id')[0]);
                throw new ConnectionException('Simulated timeout');
            },
        ]);

        try {
            $this->driver->requestPaymentOnce('order-2', '0977123456', 100);
            $this->fail('Expected a connection failure');
        } catch (ConnectionException) {
            $this->assertTrue(WalletTransaction::sole()->isPending());
        }

        $retry = $this->driver->requestPaymentOnce('order-2', '0977123456', 100);
        $this->assertTrue($retry['replayed']);
        $this->assertNotEmpty($retry['provider_transaction_id']);
    }

    public function test_notification_cannot_override_a_mismatched_provider_amount(): void
    {
        $payment = $this->driver->createTransaction('0977123456', 100);
        $payment->update(['provider_transaction_id' => 'fixture-id']);
        Http::fakeSequence()->push(['access_token' => 'fixture'])->push([
            'externalId' => $payment->transaction_id,
            'currency' => 'ZMW',
            'amount' => '1.00',
            'status' => 'SUCCESSFUL',
        ]);

        try {
            $this->driver->processCallback(['referenceId' => 'fixture-id', 'status' => 'SUCCESSFUL']);
            $this->fail('Expected amount mismatch');
        } catch (PaymentStatusException) {
            $this->assertTrue($payment->refresh()->isPending());
        }
    }

    public function test_late_failure_cannot_replace_a_confirmed_payment(): void
    {
        $payment = $this->driver->createTransaction('0977123456', 100);
        $stale = $payment->fresh();
        $payment->markAsPaid('fixture-id');
        $stale->markAsFailed('Late event');
        $this->assertTrue($stale->isSuccessful());
        $this->assertNull($stale->failed_at);
    }

    public function test_missing_checkout_authorization_prevents_submission(): void
    {
        Http::fake();
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->postJson(route('mobile-wallet.payment.initiate'), [
            'reference' => 'order-3', 'amount' => 100, 'phone_number' => '0977123456',
        ])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_reconciliation_checks_the_original_reference_without_resubmitting(): void
    {
        config([
            'mobile_wallet.mtn.base_url' => 'https://example.invalid',
            'mobile_wallet.mtn.api_key' => 'fixture',
            'mobile_wallet.mtn.api_secret' => 'fixture',
        ]);
        $payment = $this->driver->createTransaction('0977123456', 100);
        $payment->update(['provider_transaction_id' => 'fixture-id']);
        Http::fake([
            '*/token/' => Http::response(['access_token' => 'fixture']),
            '*/requesttopay/fixture-id' => Http::response([
                'externalId' => $payment->transaction_id,
                'currency' => 'ZMW',
                'amount' => '100.00',
                'status' => 'SUCCESSFUL',
            ]),
        ]);

        $this->artisan('mobile-wallet:reconcile', ['transaction' => $payment->transaction_id])->assertSuccessful();
        $this->assertTrue($payment->refresh()->isSuccessful());
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/fixture-id'));
    }
}
