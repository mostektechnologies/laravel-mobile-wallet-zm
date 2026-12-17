<?php

use Illuminate\Http\Request;
use Mak8Tech\MobileWalletZm\Http\Middleware\VerifyCsrfToken;

it('limits the legacy CSRF exception to configured tokens and wallet API routes', function () {
    $middleware = app(VerifyCsrfToken::class);
    $request = Request::create('/api/mobile-wallet/payment', 'POST');
    $request->headers->set('X-API-Token', 'fixture');
    config(['mobile_wallet.api_token' => null]);
    expect((new ReflectionMethod($middleware, 'hasValidApiToken'))->invoke($middleware, $request))->toBeFalse();
    config(['mobile_wallet.api_token' => 'fixture']);
    expect((new ReflectionMethod($middleware, 'hasValidApiToken'))->invoke($middleware, $request))->toBeTrue()
        ->and((new ReflectionMethod($middleware, 'isApiRequest'))->invoke($middleware, $request))->toBeTrue()
        ->and((new ReflectionMethod($middleware, 'isApiRequest'))->invoke($middleware, Request::create('/api/mobile-wallet/webhook/mtn')))->toBeFalse();
});
