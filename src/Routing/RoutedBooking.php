<?php

namespace Deva7mad\LaravelCouriersEg\Routing;

use Deva7mad\LaravelCouriersEg\Data\BookedShipment;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;

/** What CourierRouter booked: with whom, at what quoted price, and every carrier that failed first. */
final readonly class RoutedBooking
{
    /** @param  array<string, CarrierException>  $failures  candidate key => why it failed, in the order tried */
    public function __construct(
        public Candidate $chosen,
        public BookedShipment $booked,
        public array $failures = [],
    ) {}

    public function carrier(): string
    {
        return $this->chosen->carrier;
    }

    public function courier(): ?string
    {
        return $this->chosen->courier;
    }
}
