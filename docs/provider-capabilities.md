# Provider capabilities and environment validation

This is an offline, configuration-based readiness assessment, **not** a provider certification, account entitlement lookup, network health check or guarantee of successful payments. No financial request is made during capability inspection.

## Upgrade checklist

1. Review the new provider keys in `config/mobile_wallet.php`. Laravel's config merge is shallow: previously published nested configuration arrays must be updated manually (do not overwrite local secrets or custom values).
2. Confirm the exact country, currency, API host, credential set and product entitlement for each provider and environment. Do not use production credentials in sandbox. Use separate application configuration, database, queue and credential stores for each environment. Existing records do not store an environment or account identifier.
3. Clear stale config caches as appropriate and restart queue workers/long-lived processes after changing settings. Drivers hold their constructor credentials and environment for the lifetime of the instance.
4. Run the offline commands below. Fix mismatches before initiating payment. A failed diagnostic never sends a request.

Existing facade, driver constructors, collection methods and response shapes remain available. **Intentional safety changes:** invalid environment, country, currency, endpoint or missing credentials now fail before outbound authentication or a new collection is inserted. Airtel has documented Zambia hosts (staging `https://openapiuat.airtel.co.zm`, production `https://openapi.airtel.co.zm`). Zamtel has no default API host and its contract remains unverified. A failure is not permission to generate another checkout key.

### MTN profiles

| Setting | Generic sandbox | Zambia production |
|---|---|---|
| `MOBILE_WALLET_COUNTRY_CODE` | ZM | ZM |
| `MOBILE_WALLET_CURRENCY` | EUR | ZMW |
| `MTN_API_BASE_URL` | https://sandbox.momodeveloper.mtn.com | https://proxy.momoapi.mtn.com |
| `MTN_ENVIRONMENT` | sandbox | mtnzambia |
| API user/key and collection subscription key | sandbox values | separately issued production values |

The legacy environment value `production` maps to the `mtnzambia` target header. The production host should be confirmed with your account manager. Changing just the environment is not sufficient. The global currency is not automatically converted or overwritten. Use a separate deployment for the EUR sandbox and ZMW operations. A stored currency that disagrees with the current configuration is not polled.

The official sandbox's `467331234xx` synthetic fixture family is accepted only in sandbox mode, alongside the existing local number formats. Production continues to require Zambian mobile numbers. Tests use fake HTTP responses and do not contact the provider.

For a merchant-confirmed nonstandard HTTPS origin, set `MTN_ENDPOINT_ENVIRONMENT` to the exact target (`sandbox` or `mtnzambia`), in addition to the endpoint and credentials. Known standard hosts cannot be overridden into the opposite environment using this setting. The confirmed base URL must match the configured URL, including when instantiating a provider directly. This operator declaration does not prove the endpoint belongs to MTN.

`MTN_COLLECTION_ENABLED=true` declares that the merchant has confirmed its product entitlement. Omit it if unknown; the capability remains unverified but the existing collection API continues to work with otherwise valid settings. Explicit `false` blocks new collections; existing keyed replays and status checks remain possible. The same collection flag is available for other built-in providers. Do not enable an unverified integration merely to bypass a diagnostic.

### Airtel profiles

The Zambia developer portal documents these hosts (reviewed December 2026):

| Setting | Staging (sandbox) | Production |
|---|---|---|
| `AIRTEL_API_BASE_URL` | https://openapiuat.airtel.co.zm | https://openapi.airtel.co.zm |
| `MOBILE_WALLET_CURRENCY` | ZMW | ZMW |
| `AIRTEL_ENVIRONMENT` | sandbox | production |

Standard hosts must match the environment and must be the HTTPS origin without a path or custom port. For a nonstandard HTTPS origin, set `AIRTEL_ENDPOINT_ENVIRONMENT` to match `AIRTEL_ENVIRONMENT`. The driver sends a JSON OAuth2 token request (`client_id`, `client_secret`, `grant_type=client_credentials`), sends `X-Country` and `X-Currency` headers on collection and enquiry calls, sends the MSISDN without a country code or leading zero, and reads status codes `TS` (success), `TF` (failed), `TE` (expired), `TA` (ambiguous) and `TIP` (in progress). Status responses do not include amount or currency; the driver checks them only when present. Authenticated callbacks carry a `hash` field: Base64(HMAC-SHA256(payload, private key)). Set the callback private key from the application settings in `AIRTEL_CALLBACK_SECRET`; `AIRTEL_API_SECRET` is used only as a fallback. `AIRTEL_COLLECTION_ENABLED=true` declares merchant-confirmed collection entitlement. No refund, balance or disbursement operation is implemented.

### Zamtel

Set the explicit merchant-confirmed API URL and `ZAMTEL_ENDPOINT_ENVIRONMENT` to match `ZAMTEL_ENVIRONMENT` (`sandbox` or `production`). The URL must use HTTPS. Contract verification remains unresolved even if all configuration checks pass. No guessed host, endpoint, refund, balance or disbursement operation has been added.

### Offline commands

```bash
php artisan mobile-wallet:providers
php artisan mobile-wallet:capabilities
php artisan mobile-wallet:capabilities mtn
php artisan mobile-wallet:doctor
php artisan mobile-wallet:doctor mtn
php artisan mobile-wallet:doctor --all
```

`doctor` returns nonzero for invalid configuration or locally unavailable/unverified collections. Without an argument it checks the default driver; `--all` also reports inactive or unconfigured drivers. `capabilities` is informational. Neither command resolves built-in or custom driver instances, displays credential values, opens the database, or sends HTTP requests. Custom capability metadata is supplied by the host application and must not contain credentials.

### PHP API

```php
use Mak8Tech\MobileWalletZm\Capabilities\Capability;
use Mak8Tech\MobileWalletZm\Facades\MobileWallet;

$reports = MobileWallet::capabilities('mtn');
$collection = $reports[Capability::COLLECTION->value];

$ready = MobileWallet::supports(Capability::COLLECTION, 'mtn');
// On a resolved built-in driver:
$ready = MobileWallet::provider('mtn')->supports(Capability::COLLECTION);
```

Each report has a capability, status, implementation flag and reason. Available means locally configured, documented in principle and merchant-declared; it is not live certification. Unsupported is reserved for evidence of non-support. Not implemented is distinct from unknown provider availability. MTN and Zamtel webhook signing requirements remain unverified; Airtel callback hash checks follow the Zambia documentation. No signature checks have been disabled.

Custom integrations can register a new named backend driver with the manager:

```php
use Illuminate\Contracts\Foundation\Application;
use Mak8Tech\MobileWalletZm\Capabilities\{Capability, CapabilityReport, CapabilityStatus};
use Mak8Tech\MobileWalletZm\Contracts\PaymentProvider;
use Mak8Tech\MobileWalletZm\Facades\MobileWallet;

MobileWallet::extend(
    'custom-wallet',
    fn (Application $app): PaymentProvider => $app->make(CustomWallet::class),
    [new CapabilityReport(Capability::COLLECTION, CapabilityStatus::UNVERIFIED,
        'Awaiting merchant verification.', true)],
);
```

The factory is lazy; capability queries use its supplied metadata without constructing the driver. Unspecified custom capabilities are unverified. Built-in names cannot be replaced. Custom drivers implement `PaymentProvider`; the host is responsible for their validation, status verification, authorization, idempotency and webhooks. The built-in HTTP checkout and frontend still list the original three providers; custom drivers are a backend extension point.

## Evidence and limitations

- [MTN production configuration](https://momodevelopercommunity.mtn.com/how-to-59/momo-api-production-configuration-101) identifies sandbox EUR and Zambia production ZMW / mtnzambia. [MTN common errors](https://momodeveloper.mtn.com/content/html_widgets/1vu7v.html) documents distinct product keys and target environment values.
- [MTN sandbox cases](https://momodeveloper.mtn.com/content/html_widgets/6kfu8.html) documents synthetic MSISDN fixtures. [MTN Zambia collections](https://momodeveloper.mtn.com/Zambia_Collection_productDetails) describes the product, not a guarantee of merchant access.
- [Airtel Zambia developer documentation](https://developers.airtel.co.zm/documentation/getting-started/1.0) documents the Zambia hosts, OAuth2 token request, Collection API, transaction enquiry, callback hash and error codes. It requires a signed-in account. [Zamtel website](https://www.zamtel.zm/) confirms wallet services, not a current merchant API specification.
- Endpoint validation is not network isolation. A merchant must verify custom host ownership, environment and credentials; the package cannot infer them from an arbitrary HTTPS URL. Keep environments in separate databases.
- No provider contract certification, new disbursement, refund or reversal functionality, or live transaction testing is included in this change.
