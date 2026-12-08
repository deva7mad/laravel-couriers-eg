<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Deva7mad\LaravelCouriersEg\Money;

/**
 * Everything an adapter needs to book one parcel, carrier-neutral. Your app builds it from its order;
 * each adapter translates it into its own fields and leaves out what its API has no place for.
 *
 * `waybillNote` is printed on the waybill by every carrier (a "FRAGILE" warning, say), `fragile` sets the
 * carrier's own flag where it has one, and `declaredValue` is what the parcel is worth so carriers that
 * insure by value can.
 */
final readonly class ShipmentRequest
{
    /**
     * @param  string  $reference  your order number: the carrier's "business reference"
     * @param  array<string>  $photoUrls
     */
    public function __construct(
        public string $reference,
        public string $receiverName,
        public string $receiverPhone,
        public ?string $receiverSecondPhone,
        public ?string $receiverEmail,
        public string $addressLine,
        public ?string $building,
        public ?string $floor,
        public ?string $apartment,
        public ?string $area,
        public string $city,
        public ?string $governorate,
        public ?float $latitude,
        public ?float $longitude,
        public string $description,
        public int $pieces,
        /** zero when the order was paid online */
        public Money $cashOnDelivery,
        public Money $declaredValue,
        public bool $fragile = false,
        public bool $insure = false,
        public string $waybillNote = '',
        /** the town or district as the shopper typed it ("العبور"); `city` is the governorate */
        public ?string $locality = null,
        /** the packed parcel: its weight, for carriers that price or book by weight */
        public ?int $weightGrams = null,
        /** the shopper may open the parcel before accepting it (Bosta's allow-open-on-delivery) */
        public bool $allowOpen = false,
        /** behind an aggregator (SideUp): which courier books it */
        public ?string $courier = null,
        /** public links to the products' photos, for carriers that show the courier what is inside (Bosta's allow-open needs 1–10) */
        public array $photoUrls = [],
    ) {}

    /**
     * A copy with some fields changed: `$request->with(courier: 'pdc')`.
     */
    public function with(mixed ...$changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
