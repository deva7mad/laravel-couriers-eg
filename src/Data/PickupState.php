<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Enums\PickupStatus;

/** A courier's visit to your location as the carrier reads it: its id, where it stands, and the day (and hours) it is on. */
final readonly class PickupState
{
    public function __construct(
        public string $id,
        public PickupStatus $status,
        /** the carrier's own word ("Route Assigned"), kept as is */
        public string $carrierState,
        public ?CarbonImmutable $date,
        public ?string $timeSlot = null,
    ) {}
}
