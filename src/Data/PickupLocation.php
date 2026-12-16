<?php

namespace Deva7mad\LaravelCouriersEg\Data;

/** One of your own places the carrier collects from, as registered with it (a Bosta business location). `id` is ShipmentRequest::$pickupLocationId. */
final readonly class PickupLocation
{
    public function __construct(
        public string $id,
        public string $name,
        /** the one used when none is named */
        public bool $default = false,
    ) {}
}
