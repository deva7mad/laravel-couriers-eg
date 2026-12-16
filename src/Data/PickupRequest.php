<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Carbon\CarbonImmutable;

/** Ask a carrier's courier to come to your business location on a day, for the parcels booked with it. */
final readonly class PickupRequest
{
    /** @param  list<string>  $trackingNumbers  the parcels known to be waiting so far (more may join before it comes) */
    public function __construct(
        public CarbonImmutable $date,
        public string $contactName,
        public ?string $contactPhone,
        public int $parcels,
        public array $trackingNumbers,
        public string $note,
        /** the parcels need careful handling (Bosta's hasFragileItems) */
        public bool $fragile = false,
        /** the carrier's own id for the place to come to (Bosta's business location); null: the settings' one, or the account's default */
        public ?string $locationId = null,
    ) {}
}
