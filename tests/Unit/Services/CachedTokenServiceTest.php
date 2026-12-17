<?php

use Mak8Tech\MobileWalletZm\Services\CachedTokenService;

it('invalidates provider tokens without flushing other cache entries', function () {
    config(['mobile_wallet.cache.store' => 'array']);
    $calls = 0;
    $tokens = new CachedTokenService('sample', function () use (&$calls) {
        return 'token-'.++$calls;
    });
    $other = new CachedTokenService('other', fn () => 'unrelated');
    expect($tokens->getToken())->toBe('token-1')
        ->and($tokens->getToken('second'))->toBe('token-2')
        ->and($tokens->getToken())->toBe('token-1')
        ->and($other->getToken())->toBe('unrelated')
        ->and($tokens->clearTokens())->toBeTrue()
        ->and($tokens->getToken())->toBe('token-3')
        ->and($tokens->getToken('second'))->toBe('token-4')
        ->and($other->getToken())->toBe('unrelated');
});
