<?php

use Mak8Tech\MobileWalletZm\MobileWalletManager;
use Mak8Tech\MobileWalletZm\Services\AirtelService;
use Mak8Tech\MobileWalletZm\Services\MTNService;
use Mak8Tech\MobileWalletZm\Services\ZamtelService;

beforeEach(function () {
    config(['mobile_wallet.default' => 'mtn']);

});

it('uses and changes the default driver', function () {
    expect(app(MobileWalletManager::class)->getDefaultProvider())->toBe('mtn');
    app(MobileWalletManager::class)->setDefaultProvider('airtel');
    expect(app(MobileWalletManager::class)->getDefaultProvider())->toBe('airtel');
});

it('resolves and reuses a provider', function (string $name, string $class) {
    $driver = Mockery::mock($class);
    app()->instance($class, $driver);
    expect(app(MobileWalletManager::class)->provider($name))->toBe($driver);
    app()->forgetInstance($class);
    expect(app(MobileWalletManager::class)->provider($name))->toBe($driver);
})->with([
    ['mtn', MTNService::class],
    ['airtel', AirtelService::class],
    ['zamtel', ZamtelService::class],
]);

it('rejects unknown drivers', function () {
    app(MobileWalletManager::class)->provider('invalid');
})->throws(InvalidArgumentException::class);

it('delegates calls to the default provider', function () {
    $driver = Mockery::mock(MTNService::class);
    $driver->shouldReceive('authenticate')->once()->andReturn('fixture-token');
    app()->instance(MTNService::class, $driver);
    expect(app(MobileWalletManager::class)->authenticate())->toBe('fixture-token');
});
