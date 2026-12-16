<?php

namespace Deva7mad\LaravelCouriersEg\Contracts;

use Carbon\CarbonImmutable;
use Deva7mad\LaravelCouriersEg\Data\PickupRequest;
use Deva7mad\LaravelCouriersEg\Data\PickupState;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;

/**
 * A carrier whose courier comes to your business location only when asked (Bosta): one visit a day collects
 * every parcel booked with it. Ask for one when a parcel is booked and follow it with pickupState(). Every call throws
 * CarrierException on failure, as ShippingProvider's do.
 */
interface SchedulesPickups
{
    /**
     * The days the courier can come, earliest first: the carrier decides whether today is still possible.
     *
     * @return list<CarbonImmutable>
     */
    public function pickupDates(): array;

    /**
     * A visit already on the carrier's books for that day and place, and still to happen, whoever asked for it (the
     * carrier's app too). `$locationId`: PickupRequest::$locationId.
     */
    public function findPickup(CarbonImmutable $date, ?string $locationId = null): ?PickupState;

    public function requestPickup(PickupRequest $request): PickupState;

    public function pickupState(string $id): PickupState;

    public function cancelPickup(string $id): void;
}
