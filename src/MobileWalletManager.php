<?php

namespace Mak8Tech\MobileWalletZm;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Mak8Tech\MobileWalletZm\Capabilities\Capability;
use Mak8Tech\MobileWalletZm\Capabilities\CapabilityReport;
use Mak8Tech\MobileWalletZm\Capabilities\ProviderCapabilities;
use Mak8Tech\MobileWalletZm\Contracts\PaymentProvider;
use Mak8Tech\MobileWalletZm\Services\AirtelService;
use Mak8Tech\MobileWalletZm\Services\MTNService;
use Mak8Tech\MobileWalletZm\Services\ZamtelService;

/** @method string authenticate() */
class MobileWalletManager
{
    /**
     * The application instance.
     */
    protected Application $app;

    /**
     * The default provider.
     */
    protected string $default;

    /**
     * The array of resolved providers.
     */
    protected array $providers = [];

    /** @var array<string, Closure(Application): PaymentProvider> */
    private array $extensions = [];

    private const array BUILT_INS = [
        'mtn' => MTNService::class,
        'airtel' => AirtelService::class,
        'zamtel' => ZamtelService::class,
    ];

    /** @return list<string> */
    public function providers(): array
    {
        return array_keys(self::BUILT_INS + $this->extensions);
    }

    /** @param Closure(Application): PaymentProvider $factory
     * @param  list<CapabilityReport>  $capabilities
     */
    public function extend(string $name, Closure $factory, array $capabilities = []): void
    {
        if (! preg_match('/^[a-z][a-z0-9_-]*$/D', $name) || in_array($name, $this->providers(), true)) {
            throw new \InvalidArgumentException('Invalid or already registered provider name.');
        }

        $this->extensions[$name] = $factory;
        $this->app->make(ProviderCapabilities::class)->register($name, $capabilities);
    }

    /** @return array<string, CapabilityReport> */
    public function capabilities(?string $provider = null): array
    {
        $name = $provider ?? $this->getDefaultProvider();
        if (! in_array($name, $this->providers(), true)) {
            throw new \InvalidArgumentException('Unknown provider.');
        }

        return $this->app->make(ProviderCapabilities::class)->forProvider($name);
    }

    public function supports(Capability $capability, ?string $provider = null): bool
    {
        return $this->capabilities($provider)[$capability->value]->available();
    }

    /**
     * Create a new mobile wallet manager instance.
     */
    public function __construct(Application $app)
    {
        $this->app = $app;
        $this->default = $app->make('config')->get('mobile_wallet.default', 'mtn');
    }

    /**
     * Get a payment provider instance.
     */
    public function provider(?string $name = null): object
    {
        $name = $name ?: $this->getDefaultProvider();

        return $this->providers[$name] = $this->get($name);
    }

    /**
     * Get the default provider name.
     */
    public function getDefaultProvider(): string
    {
        return $this->default;
    }

    /**
     * Set the default provider name.
     */
    public function setDefaultProvider(string $name): void
    {
        $this->default = $name;
    }

    /**
     * Get a provider instance.
     */
    protected function get(string $name): object
    {
        return $this->providers[$name] ?? $this->resolve($name);
    }

    /**
     * Resolve the given provider.
     */
    protected function resolve(string $name): object
    {
        if (isset($this->extensions[$name])) {
            return $this->resolveExtension($name);
        }

        $providerClass = self::BUILT_INS[$name] ?? throw new \InvalidArgumentException("Provider [{$name}] is not supported.");

        return $this->app->make($providerClass);
    }

    private function resolveExtension(string $name): PaymentProvider
    {
        return ($this->extensions[$name])($this->app);
    }

    /**
     * Dynamically call the default provider instance.
     */
    public function __call(string $method, array $parameters)
    {
        return $this->provider()->$method(...$parameters);
    }
}
