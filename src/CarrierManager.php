<?php

namespace Deva7mad\LaravelCouriersEg;

use Closure;
use Deva7mad\LaravelCouriersEg\Carriers\AramexProvider;
use Deva7mad\LaravelCouriersEg\Carriers\BostaProvider;
use Deva7mad\LaravelCouriersEg\Carriers\ConfigurableProvider;
use Deva7mad\LaravelCouriersEg\Carriers\DhlProvider;
use Deva7mad\LaravelCouriersEg\Carriers\EgyptPostProvider;
use Deva7mad\LaravelCouriersEg\Carriers\FedexProvider;
use Deva7mad\LaravelCouriersEg\Carriers\FincartProvider;
use Deva7mad\LaravelCouriersEg\Carriers\ImileProvider;
use Deva7mad\LaravelCouriersEg\Carriers\JntProvider;
use Deva7mad\LaravelCouriersEg\Carriers\KhazenlyProvider;
use Deva7mad\LaravelCouriersEg\Carriers\ManualProvider;
use Deva7mad\LaravelCouriersEg\Carriers\MylerzProvider;
use Deva7mad\LaravelCouriersEg\Carriers\NaqelProvider;
use Deva7mad\LaravelCouriersEg\Carriers\R2sProvider;
use Deva7mad\LaravelCouriersEg\Carriers\ShipBluProvider;
use Deva7mad\LaravelCouriersEg\Carriers\SideUpProvider;
use Deva7mad\LaravelCouriersEg\Carriers\SmsaProvider;
use Deva7mad\LaravelCouriersEg\Carriers\SpeedafProvider;
use Deva7mad\LaravelCouriersEg\Carriers\TurboProvider;
use Deva7mad\LaravelCouriersEg\Carriers\UpsProvider;
use Deva7mad\LaravelCouriersEg\Contracts\CarrierSettings;
use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Routing\CourierRouter;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Builds a carrier's adapter with the settings of the environment it should run in (CarrierSettings).
 * A built-in carrier switched to `by_hand` gets ManualProvider (no API calls, quotes from its rate card).
 * A carrier configured with `'driver' => 'config'` gets ConfigurableProvider. Register code-built
 * carriers with extend().
 *
 * Holds no per-request state: the adapters it builds get a fresh, scoped CarrierHttp each time.
 */
class CarrierManager
{
    /** @var array<string, Closure(array<string, mixed>, CarrierHttp, string): ShippingProvider> */
    private array $custom = [];

    public function __construct(private readonly Container $container) {}

    /** The carrier's adapter: a Carrier, its value ("bosta") or the name of one you registered. */
    public function carrier(Carrier|string $carrier): ShippingProvider
    {
        $name = $carrier instanceof Carrier ? $carrier->value : $carrier;
        $settings = $this->settings();
        $http = $this->container->make(CarrierHttp::class);

        if (isset($this->custom[$name])) {
            return ($this->custom[$name])($settings->for($name), $http, $name);
        }
        if (Carrier::tryFrom($name) === null && $this->isConfigOnly($name)) {
            return new ConfigurableProvider($name, $settings->for($name), $http);
        }

        $builtIn = Carrier::tryFrom($name) ?? throw new InvalidArgumentException("Unknown carrier [{$name}].");
        $class = $settings->booksByHand($name) ? ManualProvider::class : self::adapter($builtIn);

        return new $class($builtIn, $settings->for($name), $http);
    }

    /**
     * Register a carrier (or replace a built-in one).
     *
     * @param  Closure(array<string, mixed> $settings, CarrierHttp $http, string $name): ShippingProvider  $factory
     */
    public function extend(string $name, Closure $factory): static
    {
        $this->custom[$name] = $factory;

        return $this;
    }

    public function supports(string $name): bool
    {
        return isset($this->custom[$name]) || Carrier::tryFrom($name) !== null || $this->isConfigOnly($name);
    }

    /** @return list<string> every carrier this manager can build */
    public function names(): array
    {
        $configOnly = array_keys(array_filter((array) $this->container->make('config')->get('couriers-eg.carriers', []), fn ($c) => is_array($c) && ($c['driver'] ?? null) === 'config'));

        return array_values(array_unique([...array_column(Carrier::cases(), 'value'), ...array_keys($this->custom), ...$configOnly]));
    }

    /**
     * Picks the carrier for a parcel and books it, falling back on failure (see CourierRouter).
     *
     * @param  list<Carrier|string>|null  $carriers  the candidates; null uses couriers-eg.routing.carriers
     */
    public function router(?array $carriers = null): CourierRouter
    {
        $router = $this->container->make(CourierRouter::class);

        return $carriers === null ? $router : $router->using($carriers);
    }

    /** A carrier described in config alone (`'driver' => 'config'`, ConfigurableProvider). */
    private function isConfigOnly(string $name): bool
    {
        return ($this->settings()->for($name)['driver'] ?? null) === 'config';
    }

    /** 'sandbox' or 'production'. */
    public function environment(Carrier|string $carrier): string
    {
        return $this->settings()->environment($carrier instanceof Carrier ? $carrier->value : $carrier);
    }

    /**
     * Run carrier calls with every log entry tied to your record (a shipment id), for the callback only.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    public function withReference(int|string|null $reference, callable $call): mixed
    {
        return $this->container->make(CarrierHttp::class)->withReference($reference, $call);
    }

    /** @return class-string<ShippingProvider> */
    public static function adapter(Carrier $carrier): string
    {
        return match ($carrier) {
            Carrier::Bosta => BostaProvider::class,
            Carrier::Jnt => JntProvider::class,
            Carrier::Mylerz => MylerzProvider::class,
            Carrier::ShipBlu => ShipBluProvider::class,
            Carrier::Turbo => TurboProvider::class,
            Carrier::Aramex => AramexProvider::class,
            Carrier::SideUp => SideUpProvider::class,
            Carrier::Fincart => FincartProvider::class,
            Carrier::Khazenly => KhazenlyProvider::class,
            Carrier::EgyptPost => EgyptPostProvider::class,
            Carrier::R2s => R2sProvider::class,
            Carrier::Speedaf => SpeedafProvider::class,
            Carrier::Imile => ImileProvider::class,
            Carrier::Naqel => NaqelProvider::class,
            Carrier::Smsa => SmsaProvider::class,
            Carrier::Ups => UpsProvider::class,
            Carrier::Fedex => FedexProvider::class,
            Carrier::Dhl => DhlProvider::class,
        };
    }

    private function settings(): CarrierSettings
    {
        return $this->container->make(CarrierSettings::class);
    }
}
