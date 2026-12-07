<?php

namespace Deva7mad\LaravelCouriersEg\Enums;

/**
 * What a carrier is being paid to do, because each contract prices them differently: a delivery,
 * a parcel coming back undelivered (RTO), an exchange, or collecting a return from the customer.
 */
enum ShipmentKind: string
{
    case Forward = 'forward';
    case Rto = 'rto';
    case Exchange = 'exchange';
    case ReturnPickup = 'return_pickup';

    public function label(): string
    {
        return __("couriers-eg::couriers.kinds.{$this->value}");
    }
}
