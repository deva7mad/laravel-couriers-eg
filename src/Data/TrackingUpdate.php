<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Money;

/**
 * One status a carrier reported, from a webhook or a tracking call. `carrierStatus` is the raw code
 * as the carrier sent it (kept for the record and the admin); `status` is our mapping of it.
 */
final readonly class TrackingUpdate
{
    public function __construct(
        public string $trackingNumber,
        public string $carrierStatus,
        public TrackingStatus $status,
        public ?CarbonImmutable $occurredAt = null,
        /**
         * What makes this update unique at the carrier, for idempotency: the carrier's event id when it
         * sends one, else what the adapter documents as the next best thing (tracking + status + time).
         */
        public ?string $eventKey = null,
        public ?string $note = null,
        /** Where the parcel was when it happened, as the carrier names it (a hub: "Domiatta Hub"), when it says. */
        public ?string $location = null,
        /** what the carrier charges for the parcel so far, when its tracking says (Bosta `shipmentFees`); not necessarily final */
        public ?Money $cost = null,
    ) {}
}
