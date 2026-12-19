# Mobile Wallet ZM

> **Collection safety update — migration required.** See [upgrade instructions](docs/collection-safety.md) before deploying. The built-in checkout now requires a session, host authorization gates and a stable checkout reference. The status endpoint reads local state. Schedule reconciliation. Provider contracts still need Zambia UAT verification.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/Mak8Tech/mobile-wallet-zm.svg?style=flat-square)](https://packagist.org/packages/Mak8Tech/mobile-wallet-zm)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/mostektechnologies/laravel-mobile-wallet-zm/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/mostektechnologies/laravel-mobile-wallet-zm/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/mostektechnologies/laravel-mobile-wallet-zm/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/mostektechnologies/laravel-mobile-wallet-zm/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/Mak8Tech/mobile-wallet-zm.svg?style=flat-square)](https://packagist.org/packages/Mak8Tech/mobile-wallet-zm)

A comprehensive Laravel package for integrating mobile money payment services in Zambia. This package supports MTN Mobile Money, Airtel Money, and Zamtel Kwacha, providing a unified API for all three providers.

## Features

-   **Multi-provider Support**: Seamlessly integrate with MTN, Airtel, and Zamtel
-   **Laravel Integration**: Requires PHP 8.4+ and Laravel 13.48+ (13.x) and includes a service provider, facade, and middleware
-   **Inertia.js & React Components**: Ready-to-use TypeScript React components for payment forms
-   **Transaction Management**: Complete lifecycle management for payment transactions
-   **Webhook Handling**: Process payment notifications from all providers
-   **Configuration**: Flexible configuration options for each provider

## Installation

You can install the package via composer:

```bash
composer require mak8tech/mobile-wallet-zm
```

After installation, run the package installation command:

```bash
php artisan mobile-wallet:install
```

This will publish the necessary configuration files, migrations, and frontend components.

### Manual Setup

You can also publish and run the migrations manually:

```bash
php artisan vendor:publish --tag="mobile-wallet-migrations"
php artisan migrate
```

Publish the configuration file:

```bash
php artisan vendor:publish --tag="mobile-wallet-config"
```

Publish the frontend components:

```bash
php artisan vendor:publish --tag="mobile-wallet-assets"
```

## Configuration

> **Provider safety:** MTN generic sandbox uses EUR; Zambia production uses ZMW. Airtel Zambia endpoints follow the Zambia developer documentation; Zamtel contract remains unverified. See [provider capabilities and environment validation](docs/provider-capabilities.md) before configuring or upgrading. Do not copy sandbox settings into a live application.

After publishing the configuration file, you can find it at `config/mobile_wallet.php`. You'll need to set up your API credentials for each provider:

```php
return [
    // Default mobile money provider
    'default' => env('MOBILE_WALLET_PROVIDER', 'mtn'),

    // Default currency
    'currency' => env('MOBILE_WALLET_CURRENCY', 'ZMW'),

    // Default country code
    'country_code' => env('MOBILE_WALLET_COUNTRY_CODE', 'ZM'),

    // MTN MoMo Configuration
    'mtn' => [
        'base_url' => env('MTN_API_BASE_URL', 'https://sandbox.momodeveloper.mtn.com'),
        'api_key' => env('MTN_API_KEY'),
        'api_secret' => env('MTN_API_SECRET'),
        'collection_subscription_key' => env('MTN_COLLECTION_SUBSCRIPTION_KEY'),
        'disbursement_subscription_key' => env('MTN_DISBURSEMENT_SUBSCRIPTION_KEY'),
        'environment' => env('MTN_ENVIRONMENT', 'sandbox'),
        'endpoint_environment' => env('MTN_ENDPOINT_ENVIRONMENT'),
        'collection_enabled' => env('MTN_COLLECTION_ENABLED'),
    ],

    // Airtel Money Configuration
    'airtel' => [
        'base_url' => env('AIRTEL_API_BASE_URL', 'https://openapiuat.airtel.co.zm'),
        'api_key' => env('AIRTEL_API_KEY'),
        'api_secret' => env('AIRTEL_API_SECRET'),
        'callback_secret' => env('AIRTEL_CALLBACK_SECRET'),
        'environment' => env('AIRTEL_ENVIRONMENT', 'sandbox'),
        'endpoint_environment' => env('AIRTEL_ENDPOINT_ENVIRONMENT'),
        'collection_enabled' => env('AIRTEL_COLLECTION_ENABLED'),
    ],

    // Zamtel Kwacha Configuration
    'zamtel' => [
        'base_url' => env('ZAMTEL_API_BASE_URL'),
        'api_key' => env('ZAMTEL_API_KEY'),
        'api_secret' => env('ZAMTEL_API_SECRET'),
        'environment' => env('ZAMTEL_ENVIRONMENT', 'sandbox'),
        'endpoint_environment' => env('ZAMTEL_ENDPOINT_ENVIRONMENT'),
        'collection_enabled' => env('ZAMTEL_COLLECTION_ENABLED'),
    ],

    // Webhook Configuration
    'webhook' => [
        'secret' => env('MOBILE_WALLET_WEBHOOK_SECRET'),
        'url_path' => env('MOBILE_WALLET_WEBHOOK_PATH', 'api/mobile-wallet/webhook'),
    ],
];
```

Add the corresponding environment variables to your `.env` file:

```
# Mobile Wallet General Config
MOBILE_WALLET_PROVIDER=mtn
MOBILE_WALLET_CURRENCY=EUR # MTN generic sandbox only; use ZMW in Zambia production
MOBILE_WALLET_COUNTRY_CODE=ZM
MOBILE_WALLET_WEBHOOK_SECRET=your-webhook-secret

# MTN MoMo Config
MTN_API_BASE_URL=https://sandbox.momodeveloper.mtn.com
MTN_API_KEY=your-mtn-api-key
MTN_API_SECRET=your-mtn-api-secret
MTN_COLLECTION_SUBSCRIPTION_KEY=your-mtn-collection-key
MTN_ENVIRONMENT=sandbox
# Set only after confirming the sandbox collection subscription.
MTN_COLLECTION_ENABLED=true

# Airtel Money Config
AIRTEL_API_BASE_URL=https://openapiuat.airtel.co.zm # production: https://openapi.airtel.co.zm
AIRTEL_API_KEY=your-airtel-api-key
AIRTEL_API_SECRET=your-airtel-api-secret
AIRTEL_CALLBACK_SECRET=your-airtel-callback-private-key
AIRTEL_ENVIRONMENT=sandbox
AIRTEL_ENDPOINT_ENVIRONMENT= # only needed for a nonstandard HTTPS endpoint

# Zamtel Kwacha Config
ZAMTEL_API_BASE_URL= # supply the merchant-confirmed URL for this environment
ZAMTEL_API_KEY=your-zamtel-api-key
ZAMTEL_API_SECRET=your-zamtel-api-secret
ZAMTEL_ENVIRONMENT=sandbox
ZAMTEL_ENDPOINT_ENVIRONMENT= # set to sandbox only after verifying the endpoint with the provider
```

## Usage

### Backend Usage

You can use the facade to interact with the default provider:

```php
use Mak8Tech\MobileWalletZm\Facades\MobileWallet;

// Request a payment
$result = MobileWallet::requestPayment(
    '0977123456',  // Phone number
    100.00,        // Amount
    'REF123',      // Reference (optional)
    'Payment for order #123' // Narration (optional)
);

// Check transaction status
$status = MobileWallet::checkTransactionStatus($result['transaction_id']);
```

To use a specific provider:

```php
// Using a specific provider
$result = MobileWallet::provider('airtel')->requestPayment(
    '0977123456',
    100.00
);
```

### Frontend Usage

The package includes a React component for payment forms. After publishing the assets, you can import and use the component:

```tsx
import PaymentForm from "@/vendor/mobile-wallet-zm/components/payment-form";

function CheckoutPage({ checkoutReference }: { checkoutReference: string }) {
    const handleSuccess = (data) => {
        console.log("Payment initiated", data);
        // Handle successful payment initiation
    };

    const handleError = (error) => {
        console.error("Payment failed", error);
        // Handle payment error
    };

    return (
        <div>
            <h1>Checkout</h1>
            <PaymentForm
                reference={checkoutReference}
                amount={100.0}
                onSuccess={handleSuccess}
                onError={handleError}
                providers={[
                    { id: "mtn", name: "MTN Mobile Money" },
                    { id: "airtel", name: "Airtel Money" },
                    { id: "zamtel", name: "Zamtel Kwacha" },
                ]}
            />
        </div>
    );
}
```

### Handling Webhooks

The package automatically registers routes to handle webhooks from all providers. Make sure your webhook URL is properly configured in your provider dashboard:

```
https://your-app.com/api/mobile-wallet/webhook/mtn
https://your-app.com/api/mobile-wallet/webhook/airtel
https://your-app.com/api/mobile-wallet/webhook/zamtel
```

Use a provider-specific endpoint only after confirming its authentication requirements. See [collection safety](docs/collection-safety.md).

## Development and testing

This major upgrade requires PHP 8.4 or later in the 8.x series and Laravel 13.48 or later in the 13.x series. Applications on Laravel 12 or earlier should stay on the previous release until upgraded. Use Composer 2, SQLite with PDO for tests, and Node 24 with Yarn Classic 1.22.22 for frontend development.

```bash
composer install
composer check
yarn install --frozen-lockfile
yarn test
yarn build
```

`composer check` runs Pint in check mode, Rector in dry-run mode, PHPStan with Larastan, and Pest. Run `composer refactor` and then `composer format` to apply changes locally. Use `composer analyse` or `composer test` for individual checks. Pest runs both Pest tests and existing PHPUnit classes. The test harness uses a disposable encryption key, SQLite and HTTP fakes. Never configure merchant credentials for unit tests.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

-   [Innocent Makusa](https://github.com/makusa-the)
-   [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
