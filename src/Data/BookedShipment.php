<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Deva7mad\LaravelCouriersEg\Money;

/** What a carrier answered when it accepted a parcel. */
final readonly class BookedShipment
{
    public function __construct(
        /** the carrier's own id for the shipment, when it has one apart from the tracking number */
        public ?string $externalId,
        public string $trackingNumber,
        /** a link to the label the carrier hosts, if it gave one; it may expire, so we keep a copy */
        public ?string $labelUrl = null,
        /** what the carrier says the parcel will cost, when it says (J&T `sumFreight`: a reference amount, not an invoice) */
        public ?Money $cost = null,
        /** the carrier's routing code its hubs sort by, when it gives one (J&T `sortingCode`): a label of your own must carry it */
        public ?string $sortingCode = null,
    ) {}
}
