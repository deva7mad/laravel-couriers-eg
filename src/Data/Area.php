<?php

namespace Deva7mad\LaravelCouriersEg\Data;

/**
 * One place a carrier delivers to inside a governorate, as the carrier lists it (a Bosta district, a
 * SideUp area). `destination` is what goes in ShipmentRequest::$destination to book to it.
 */
final readonly class Area
{
    /** @param  array<string, string>  $destination */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $otherName = null,
        /** the larger place it belongs to, when the carrier groups them (a Bosta zone) */
        public ?string $group = null,
        public array $destination = [],
    ) {}
}
