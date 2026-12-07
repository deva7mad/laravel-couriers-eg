<?php

namespace Deva7mad\LaravelCouriersEg\Data;

/** What a carrier answered when it accepted a parcel. */
final readonly class BookedShipment
{
    public function __construct(
        /** the carrier's own id for the shipment, when it has one apart from the tracking number */
        public ?string $externalId,
        public string $trackingNumber,
        /** a link to the label the carrier hosts, if it gave one; it may expire, so we keep a copy */
        public ?string $labelUrl = null,
    ) {}
}
