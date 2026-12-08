<?php

namespace Deva7mad\LaravelCouriersEg\Facades;

use Deva7mad\LaravelCouriersEg\CarrierManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider carrier(\Deva7mad\LaravelCouriersEg\Enums\Carrier|string $carrier)
 * @method static CarrierManager extend(string $name, \Closure $factory)
 * @method static bool supports(string $name)
 * @method static list<string> names()
 * @method static string environment(\Deva7mad\LaravelCouriersEg\Enums\Carrier|string $carrier)
 * @method static \Deva7mad\LaravelCouriersEg\Routing\CourierRouter router(list<\Deva7mad\LaravelCouriersEg\Enums\Carrier|string>|null $carriers = null)
 * @method static mixed withReference(int|string|null $reference, callable $call)
 *
 * @see CarrierManager
 */
class Couriers extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return CarrierManager::class;
    }
}
