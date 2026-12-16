<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

use Deva7mad\LaravelCouriersEg\Data\PickupLocation;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;

/** A carrier that collects only from places registered with it first (Bosta's business locations). */
interface ListsPickupLocations
{
    /**
     * @return list<PickupLocation>
     *
     * @throws CarrierException
     */
    public function pickupLocations(): array;
}
