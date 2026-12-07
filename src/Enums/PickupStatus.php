<?php

namespace Deva7mad\LaravelCouriersEg\Enums;

/** Where a courier's visit to your location stands (SchedulesPickups). */
enum PickupStatus: string
{
    /** asked for, the courier hasn't come yet (the carrier may have routed it) */
    case Requested = 'requested';

    /** the courier came and took the parcels */
    case PickedUp = 'picked_up';

    /** called off, at the carrier or by us */
    case Cancelled = 'cancelled';

    /** its day passed and the courier never came */
    case Missed = 'missed';

    public function label(): string
    {
        return __("couriers-eg::couriers.pickup_status.{$this->value}");
    }

    /** Still to happen: parcels booked for its day ride on it. */
    public function isOpen(): bool
    {
        return $this === self::Requested;
    }
}
