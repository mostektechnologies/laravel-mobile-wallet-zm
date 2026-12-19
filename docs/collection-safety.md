# Upgrading collection handling

This change affects the HTTP API, checkout component and database. Test on a copy of your database before deploying. The original facade methods remain available.

## Deployment

- Back up the transaction table. Use the same database connection for migrations and the wallet. Check that your selected Laravel/database combination supports changing columns (older Laravel/SQLite combinations may need doctrine/dbal). Run `php artisan migrate` before switching application traffic. The upgrade allows standalone transactions and adds a unique nullable checkout digest and request fingerprint. Existing rows have no idempotency history. Rolling back only the upgrade retains those columns and nullable links to preserve history. Never roll back the original create-table migration on a live database.
- Replace any previously published custom routes and frontend copies with reviewed equivalents. Avoid loading duplicate route files. Rebuild assets and refresh route/config caches. The former shared API token does not authorize checkout.
- Use separate databases for sandbox and live records. Set the correct provider credentials, currency and host before sending anything. MTN generic sandbox uses EUR, Zambia production uses ZMW and target mtnzambia. Confirm the host during onboarding. MTN_CALLBACK_URL is optional and must use HTTPS when supplied. The listener accepts PUT and POST. Existing signature checks are retained. Verify signing requirements with each provider before enabling callbacks. Poll independently of callback delivery.
- Airtel Zambia request formats, headers, authentication, status codes and callback hash now follow the Zambia developer documentation (reviewed December 2026). Zamtel request formats, lookup identifiers, authentication and final codes remain provisional. Neither is a certification claim. Verify sanitized Zambia UAT samples before enabling live processing. Never assume the environment flag alone chooses a test endpoint.

## Collection API

```php
$driver = MobileWallet::provider('mtn');
$result = $driver->requestPaymentOnce(
    "merchant/{$merchantId}/checkout/{$checkoutId}",
    $payerPhone,
    $serverCalculatedAmount,
    $checkoutReference
);
```

Use a globally unique, merchant-scoped key for each checkout. Send identical details on retries. The first committed insert owns submission. A duplicate reads existing state without a second debit. Changes to amount, normalized phone, currency, provider or metadata conflict. Original requestPayment calls remain unkeyed. Do not wrap provider submission in an outer database transaction that can roll back after network I/O.

Only a verified paid status can authorize fulfilment. The success field and React onSuccess indicate an HTTP operation, never a settlement guarantee. Terminal updates use conditional SQL and bypass Eloquent model update observers. Consumers should check stored state and deduplicate fulfilment by transaction ID. Conflicting final outcomes need manual investigation.

## Host application authorization

The web routes require a signed-in session and Laravel CSRF protection. Define both gates in the application. By default Laravel denies undefined abilities. The host must enforce a unique canonical checkout reference, scope ownership to the current merchant and user, check the provider and compare the server-side amount using exact decimal arithmetic. Scope wallet records by that same reference. Example using host-defined checkout policies:

```php
Gate::define('mobile-wallet.collect', fn ($user, array $input) =>
    app(CheckoutPolicy::class)->canCollect($user, $input)
);
Gate::define('mobile-wallet.view', fn ($user, WalletTransaction $transaction) =>
    app(CheckoutPolicy::class)->canViewPayment($user, $transaction)
);
```

Pass that stable reference to the React form. A checkout reference must never be shared between users. Browser retries reuse the user/reference pair. Status GET returns a local snapshot with no upstream response. Administrative updates may edit notes only.

## Recovery

Schedule `php artisan mobile-wallet:reconcile --limit=50` periodically with a non-overlapping scheduler. Start with a small batch appropriate for provider rate limits. It checks pending records older than one minute with a provider reference, rotates checked records and never initiates another debit. Use `php artisan mobile-wallet:reconcile UUID` for one pending record. Monitor failures and aged pending rows. Missing provider references (including failures before dispatch and lost Zamtel responses) require manual correlation against provider records. Do not generate a new checkout key until nonpayment is confirmed. There is no automatic settlement statement matching or payout support.

Notifications trigger authenticated status reads. Missing or inconsistent transaction identity leaves the record unresolved. Amount and currency are also checked when the provider returns them. Late notifications cannot reverse a terminal state. No network endpoint should be used for automated tests.
