<?php

namespace Mak8Tech\MobileWalletZm\Facades;

use Illuminate\Support\Facades\Facade;
use Mak8Tech\MobileWalletZm\MobileWalletManager;

/**
 * @mixin MobileWalletManager
 *
 * @method static array requestPayment(string $phoneNumber, float $amount, ?string $reference = null, ?string $narration = null)
 * @method static array requestPaymentOnce(string $key, string $phoneNumber, float $amount, ?string $reference = null, ?string $narration = null)
 * @method static array checkTransactionStatus(string $transactionId)
 */
class MobileWallet extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'mobile-wallet';
    }
}
