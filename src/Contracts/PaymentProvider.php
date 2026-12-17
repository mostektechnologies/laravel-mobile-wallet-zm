<?php

namespace Mak8Tech\MobileWalletZm\Contracts;

interface PaymentProvider
{
    public function authenticate(): string;

    public function requestPayment(string $phoneNumber, float $amount, ?string $reference = null, ?string $narration = null): array;

    public function requestPaymentOnce(string $key, string $phoneNumber, float $amount, ?string $reference = null, ?string $narration = null): array;

    public function checkTransactionStatus(string $transactionId): array;

    public function processCallback(array $payload): array;
}
