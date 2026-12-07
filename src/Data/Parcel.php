<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Deva7mad\LaravelCouriersEg\Enums\Governorate;
use Deva7mad\LaravelCouriersEg\Enums\ParcelSize;
use Deva7mad\LaravelCouriersEg\Enums\ShipmentKind;
use Deva7mad\LaravelCouriersEg\Money;

/**
 * Everything a price depends on, carrier-neutral.
 * `weightKnown` / `sizeKnown` are false when some product had none and a default stood in:
 * the quote is then an estimate, and says so.
 */
final readonly class Parcel
{
    /** @param  list<string>  $localities  the town and area as the shopper typed them, for carriers that price some towns apart */
    public function __construct(
        public ?Governorate $governorate,
        public array $localities,
        public int $weightGrams,
        public bool $weightKnown,
        public ParcelSize $size,
        public bool $sizeKnown,
        public Money $declaredValue,
        public Money $cashOnDelivery,
        public bool $insure,
        public bool $allowOpen = false,
        public ShipmentKind $kind = ShipmentKind::Forward,
    ) {}
}
