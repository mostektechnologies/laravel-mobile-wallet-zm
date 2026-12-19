<?php

namespace Mak8Tech\MobileWalletZm\Configuration;

use Mak8Tech\MobileWalletZm\Exceptions\InvalidTransactionException;

final class ProviderConfiguration
{
    public const string MTN_SANDBOX_HOST = 'sandbox.momodeveloper.mtn.com';

    public const string MTN_PRODUCTION_HOST = 'proxy.momoapi.mtn.com';

    public const string AIRTEL_SANDBOX_HOST = 'openapiuat.airtel.co.zm';

    public const string AIRTEL_PRODUCTION_HOST = 'openapi.airtel.co.zm';

    public static function stringConfig(string $key, string $default = ''): string
    {
        $value = config($key, $default);

        return is_string($value) ? $value : '';
    }

    /** @return array<string, mixed> */
    public function settings(string $provider): array
    {
        $settings = config("mobile_wallet.{$provider}", []);

        return is_array($settings) ? $settings : [];
    }

    /** Validate without resolving a driver or contacting a provider.
     *
     * @param  array<string, mixed>  $overrides  Actual driver settings when validating a request.
     * @return list<string>
     */
    public function issues(string $provider, array $overrides = []): array
    {
        $configured = $this->settings($provider);
        $settings = array_replace($configured, $overrides);
        $issues = [];
        $country = config('mobile_wallet.country_code', 'ZM');
        $currency = config('mobile_wallet.currency', 'ZMW');
        $environment = array_key_exists('environment', $settings) ? $settings['environment'] : 'sandbox';
        $url = $settings['base_url'] ?? null;
        $target = $provider === 'mtn' && $environment === 'production' ? 'mtnzambia' : $environment;
        $confirmedEndpoint = is_string($configured['base_url'] ?? null) && is_string($url)
            && rtrim($configured['base_url'], '/') === rtrim($url, '/')
            && ($settings['endpoint_environment'] ?? null) === $target;

        if ($country !== 'ZM') {
            $issues[] = 'Country must be ZM.';
        }

        if (! in_array($environment, $provider === 'mtn' ? ['sandbox', 'mtnzambia', 'production'] : ['sandbox', 'production'], true)) {
            $issues[] = 'Invalid provider environment.';
        }

        $expectedCurrency = $provider === 'mtn' && $environment === 'sandbox' ? 'EUR' : 'ZMW';
        if ($currency !== $expectedCurrency) {
            $issues[] = "Currency must be {$expectedCurrency} for this environment; no conversion is performed.";
        }

        $host = self::httpsHost($url);
        if ($host === null) {
            $issues[] = 'Configure a valid HTTPS API endpoint without credentials, query or fragment.';
        } elseif (in_array($provider, ['mtn', 'airtel'], true)) {
            $label = $provider === 'mtn' ? 'MTN' : 'Airtel';
            $standardHosts = $provider === 'mtn'
                ? [self::MTN_SANDBOX_HOST, self::MTN_PRODUCTION_HOST]
                : [self::AIRTEL_SANDBOX_HOST, self::AIRTEL_PRODUCTION_HOST];
            $expectedHost = $environment === 'sandbox' ? $standardHosts[0] : $standardHosts[1];
            if (in_array($host, $standardHosts, true)) {
                if ($host !== $expectedHost) {
                    $issues[] = "{$label} endpoint does not match the environment.";
                }
                if (rtrim($url, '/') !== 'https://'.$host) {
                    $issues[] = "{$label} standard endpoint must be the HTTPS origin without a path or custom port.";
                }
            } elseif (! $confirmedEndpoint) {
                $issues[] = "Explicitly confirm the custom {$label} endpoint environment before use.";
            }
        } elseif (! $confirmedEndpoint) {
            $issues[] = 'Explicitly confirm the provider endpoint environment before use; the public contract is unverified.';
        }

        if (isset($settings['collection_enabled']) && ! is_bool($settings['collection_enabled'])) {
            $issues[] = 'Collection entitlement must be true, false or unset.';
        }

        foreach (['api_key', 'api_secret', ...($provider === 'mtn' ? ['collection_subscription_key'] : [])] as $key) {
            if (! is_string($settings[$key] ?? null) || trim($settings[$key]) === '') {
                $issues[] = "Missing {$key}.";
            }
        }
        if ($provider === 'mtn' && ! empty($settings['callback_url']) && self::httpsHost($settings['callback_url'], true) === null) {
            $issues[] = 'MTN callback URL must use HTTPS without embedded credentials or fragment.';
        }

        return $issues;
    }

    /** @param array<string, mixed> $overrides */
    public function ensureValid(string $provider, array $overrides = []): void
    {
        $issues = $this->issues($provider, $overrides);
        if ($issues !== []) {
            throw new InvalidTransactionException(implode(' ', $issues), $provider);
        }
    }

    private static function httpsHost(mixed $url, bool $allowQuery = false): ?string
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || (! $allowQuery && isset($parts['query'])) || isset($parts['fragment'])) {
            return null;
        }

        return strtolower($parts['host']);
    }
}
