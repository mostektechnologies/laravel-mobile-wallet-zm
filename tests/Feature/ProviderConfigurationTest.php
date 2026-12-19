<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Mak8Tech\MobileWalletZm\Capabilities\Capability;
use Mak8Tech\MobileWalletZm\Capabilities\CapabilityReport;
use Mak8Tech\MobileWalletZm\Capabilities\CapabilityStatus;
use Mak8Tech\MobileWalletZm\Configuration\ProviderConfiguration;
use Mak8Tech\MobileWalletZm\Contracts\PaymentProvider;
use Mak8Tech\MobileWalletZm\Exceptions\InvalidTransactionException;
use Mak8Tech\MobileWalletZm\Exceptions\PaymentStatusException;
use Mak8Tech\MobileWalletZm\Facades\MobileWallet;
use Mak8Tech\MobileWalletZm\MobileWalletManager;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction;
use Mak8Tech\MobileWalletZm\Services\AirtelService;
use Mak8Tech\MobileWalletZm\Services\MTNService;
use Mak8Tech\MobileWalletZm\Services\ZamtelService;

beforeEach(function () {
    config([
        'mobile_wallet.country_code' => 'ZM',
        'mobile_wallet.currency' => 'EUR',
        'mobile_wallet.mtn.base_url' => 'https://sandbox.momodeveloper.mtn.com',
        'mobile_wallet.mtn.environment' => 'sandbox',
        'mobile_wallet.mtn.api_key' => 'fixture-user',
        'mobile_wallet.mtn.api_secret' => 'fixture-secret',
        'mobile_wallet.mtn.collection_subscription_key' => 'fixture-subscription',
        'mobile_wallet.mtn.endpoint_environment' => null,
        'mobile_wallet.mtn.collection_enabled' => true,
        'mobile_wallet.mtn.callback_url' => null,
    ]);
});

it('uses EUR and the documented sandbox fixture without changing transaction currency', function () {
    Http::fakeSequence()->push(['access_token' => 'fixture'])->push([], 202);
    $result = MobileWallet::requestPaymentOnce('sandbox-fixture', '46733123450', 25);
    expect($result['status'])->toBe('pending')
        ->and(WalletTransaction::sole()->currency)->toBe('EUR');
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/requesttopay')
        && $request['currency'] === 'EUR'
        && $request['payer']['partyId'] === '46733123450'
        && $request->header('X-Target-Environment')[0] === 'sandbox');
    Http::assertSentCount(2);
});

it('rejects inconsistent MTN configuration before storing or sending a collection', function (array $configuration) {
    Http::fake();
    config($configuration);
    expect(fn () => MobileWallet::requestPaymentOnce('bad-environment', '0977123456', 25))
        ->toThrow(InvalidTransactionException::class);
    expect(WalletTransaction::count())->toBe(0);
    Http::assertNothingSent();
})->with([
    [['mobile_wallet.currency' => 'ZMW']],
    [['mobile_wallet.mtn.base_url' => 'https://proxy.momoapi.mtn.com']],
    [['mobile_wallet.mtn.base_url' => 'https://sandbox.momodeveloper.mtn.com:1234']],
    [['mobile_wallet.mtn.base_url' => 'http://sandbox.momodeveloper.mtn.com']],
    [['mobile_wallet.mtn.base_url' => 'https://example.invalid']],
    [['mobile_wallet.mtn.environment' => 'invalid']],
    [['mobile_wallet.country_code' => 'KE']],
    [['mobile_wallet.mtn.api_secret' => null]],
    [['mobile_wallet.mtn.api_secret' => ['invalid']]],
    [['mobile_wallet.mtn.collection_enabled' => 'false']],
    [['mobile_wallet.mtn.collection_enabled' => false]],
    [['mobile_wallet.mtn.callback_url' => 'http://example.invalid']],
]);

it('maps legacy production to the Zambia target and uses ZMW without conversion', function () {
    config([
        'mobile_wallet.currency' => 'ZMW',
        'mobile_wallet.mtn.environment' => 'production',
        'mobile_wallet.mtn.base_url' => 'https://proxy.momoapi.mtn.com',
    ]);
    Http::fakeSequence()->push(['access_token' => 'fixture'])->push([], 202);
    MobileWallet::requestPaymentOnce('production-fixture-only', '0977123456', 25);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/requesttopay')
        && $request->header('X-Target-Environment')[0] === 'mtnzambia'
        && $request['currency'] === 'ZMW');
    expect(WalletTransaction::sole()->currency)->toBe('ZMW');
});

it('does not poll a transaction with a currency from a different environment', function () {
    Http::fake();
    $transaction = WalletTransaction::create([
        'provider' => 'mtn',
        'phone_number' => '0977123456',
        'amount' => 25,
        'currency' => 'ZMW',
        'provider_transaction_id' => 'fixture',
        'status' => 'pending',
    ]);
    expect(fn () => MobileWallet::checkTransactionStatus($transaction->transaction_id))->toThrow(PaymentStatusException::class);
    Http::assertNothingSent();
});

it('reports readiness separately from implementation and entitlement', function () {
    Http::fake();
    $manager = app(MobileWalletManager::class);
    expect($manager->supports(Capability::COLLECTION, 'mtn'))->toBeTrue()
        ->and($manager->capabilities('mtn')['disbursement']->status)->toBe(CapabilityStatus::NOT_IMPLEMENTED)
        ->and($manager->capabilities('mtn')['webhook']->status)->toBe(CapabilityStatus::UNVERIFIED)
        ->and($manager->capabilities('airtel')['collection']->status)->toBe(CapabilityStatus::NOT_CONFIGURED)
        ->and($manager->capabilities('zamtel')['collection']->implemented)->toBeTrue();
    config(['mobile_wallet.mtn.collection_enabled' => null]);
    expect($manager->supports(Capability::COLLECTION, 'mtn'))->toBeFalse();
    config(['mobile_wallet.mtn.collection_enabled' => false]);
    expect($manager->capabilities('mtn')['collection']->status)->toBe(CapabilityStatus::DISABLED);
    Http::assertNothingSent();
});

it('requires endpoint confirmation for custom and unverified provider endpoints', function (string $provider) {
    Http::fake();
    config([
        'mobile_wallet.currency' => 'ZMW',
        "mobile_wallet.{$provider}.base_url" => 'https://example.invalid',
        "mobile_wallet.{$provider}.api_key" => 'fixture',
        "mobile_wallet.{$provider}.api_secret" => 'fixture',
        "mobile_wallet.{$provider}.endpoint_environment" => null,
        "mobile_wallet.{$provider}.environment" => 'sandbox',
    ]);
    $driver = $provider === 'airtel' ? app(AirtelService::class) : app(ZamtelService::class);
    expect(fn () => $driver->requestPayment('0977123456', 25))
        ->toThrow(InvalidTransactionException::class);
    expect(WalletTransaction::count())->toBe(0);
    Http::assertNothingSent();
})->with(['airtel', 'zamtel']);

it('validates the documented Airtel Zambia hosts against the environment', function () {
    Http::fake();
    config([
        'mobile_wallet.currency' => 'ZMW',
        'mobile_wallet.airtel.api_key' => 'fixture',
        'mobile_wallet.airtel.api_secret' => 'fixture',
        'mobile_wallet.airtel.environment' => 'sandbox',
        'mobile_wallet.airtel.endpoint_environment' => null,
        'mobile_wallet.airtel.base_url' => 'https://openapiuat.airtel.co.zm',
        'mobile_wallet.airtel.collection_enabled' => true,
    ]);
    expect(app(ProviderConfiguration::class)->issues('airtel'))->toBeEmpty();
    expect(MobileWallet::capabilities('airtel')['collection']->status)->toBe(CapabilityStatus::AVAILABLE);

    config(['mobile_wallet.airtel.base_url' => 'https://openapi.airtel.co.zm']);
    expect(app(ProviderConfiguration::class)->issues('airtel'))->not->toBeEmpty();

    config([
        'mobile_wallet.airtel.environment' => 'production',
        'mobile_wallet.airtel.base_url' => 'https://openapi.airtel.co.zm',
    ]);
    expect(app(ProviderConfiguration::class)->issues('airtel'))->toBeEmpty();
    Http::assertNothingSent();
});

it('rejects actual constructor endpoint mismatches even if config is valid', function () {
    Http::fake();
    $driver = new MTNService('https://proxy.momoapi.mtn.com', 'fixture', 'fixture');
    expect(fn () => $driver->authenticate())->toThrow(InvalidTransactionException::class);
    Http::assertNothingSent();
});

it('lists custom capability metadata without constructing the driver', function () {
    Http::fake();
    $manager = app(MobileWalletManager::class);
    $driver = Mockery::mock(PaymentProvider::class);
    $calls = 0;
    $manager->extend('custom', function () use ($driver, &$calls): PaymentProvider {
        $calls++;

        return $driver;
    }, [new CapabilityReport(Capability::COLLECTION, CapabilityStatus::AVAILABLE, 'Custom merchant declaration.', true)]);
    expect($manager->providers())->toContain('custom')
        ->and($manager->supports(Capability::COLLECTION, 'custom'))->toBeTrue()
        ->and($manager->supports(Capability::REFUND, 'custom'))->toBeFalse()
        ->and($calls)->toBe(0);
    expect($manager->provider('custom'))->toBe($driver)
        ->and($manager->provider('custom'))->toBe($driver)
        ->and($calls)->toBe(1);
    expect(fn () => $manager->extend('mtn', fn () => $driver))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('provides offline diagnostics with sanitized error messages', function () {
    Http::fake();
    expect(Artisan::call('mobile-wallet:providers'))->toBe(0)
        ->and(Artisan::output())->toContain('mtn');
    expect(Artisan::call('mobile-wallet:capabilities', ['provider' => 'mtn']))->toBe(0)
        ->and(Artisan::output())->toContain('available');
    expect(Artisan::call('mobile-wallet:doctor', ['provider' => 'mtn']))->toBe(0)
        ->and(Artisan::output())->toContain('Local configuration valid.');
    config(['mobile_wallet.mtn.base_url' => 'https://secret:password@example.invalid']);
    expect(Artisan::call('mobile-wallet:doctor', ['provider' => 'mtn']))->toBe(1)
        ->and(Artisan::output())->toContain('Configure a valid HTTPS API endpoint')
        ->and(str_contains(Artisan::output(), 'secret:password'))->toBeFalse();
    expect(app(ProviderConfiguration::class)->issues('mtn'))->not->toBeEmpty();
    Http::assertNothingSent();
});

it('does not carry a custom sandbox endpoint confirmation into production', function () {
    Http::fake();
    config([
        'mobile_wallet.currency' => 'ZMW',
        'mobile_wallet.mtn.environment' => 'mtnzambia',
        'mobile_wallet.mtn.base_url' => 'https://example.invalid',
        'mobile_wallet.mtn.endpoint_environment' => 'sandbox',
    ]);
    expect(fn () => MobileWallet::requestPaymentOnce('unconfirmed-production', '0977123456', 25))
        ->toThrow(InvalidTransactionException::class);
    expect(WalletTransaction::count())->toBe(0);
    Http::assertNothingSent();
});

it('still returns local keyed replays after new collections are disabled', function () {
    Http::fakeSequence()->push(['access_token' => 'fixture'])->push([], 202);
    $first = MobileWallet::requestPaymentOnce('disable-after-accept', '0977123456', 25);
    config(['mobile_wallet.mtn.collection_enabled' => false]);
    $replay = MobileWallet::requestPaymentOnce('disable-after-accept', '0977123456', 25);
    expect($replay['replayed'])->toBeTrue()
        ->and($replay['transaction_id'])->toBe($first['transaction_id']);
    Http::assertSentCount(2);
});
