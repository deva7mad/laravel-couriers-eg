<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

use Deva7mad\LaravelCouriersEg\Data\TrackingUpdate;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;

/**
 * A carrier that tells a parcel's whole route, not only where it is now (Bosta): every status it went
 * through, when, and where when the carrier says (a hub). Throws CarrierException on failure, as
 * ShippingProvider's calls do.
 */
interface TracksHistory
{
    /**
     * Every status the parcel went through, oldest first. The last one is where it is now, so it stands
     * in for track(): one call gives both.
     *
     * @return list<TrackingUpdate>
     *
     * @throws CarrierException
     */
    public function history(string $trackingNumber, ?string $externalId): array;
}
