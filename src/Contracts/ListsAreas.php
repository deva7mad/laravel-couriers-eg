<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

use Deva7mad\LaravelCouriersEg\Data\Area;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;

/**
 * A carrier that books only to places on its own list (Bosta districts, SideUp areas). Read the list
 * before booking, so a town the carrier does not know is settled by a person, not sent and refused later.
 */
interface ListsAreas
{
    /**
     * The places the carrier delivers to in one of our governorates (its key: "damietta"); empty when it
     * covers none there. Throws CarrierException when the carrier could not be asked.
     *
     * @return list<Area>
     *
     * @throws CarrierException
     */
    public function areas(string $governorate): array;
}
