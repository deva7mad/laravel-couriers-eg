<?php

namespace Deva7mad\LaravelCouriersEg\Data;

use Carbon\CarbonImmutable;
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
        /**
         * The carrier's own place for the drop-off, already resolved (an Area's `destination` from
         * ListsAreas::areas()): Bosta `districtId`, SideUp `area_id`, J&T `prov`/`city`/`area`. When set,
         * the adapter sends it as is and matches nothing itself.
         *
         * @var array<string, string>|null
         */
        public ?array $destination = null,
        /** the hours the carrier's courier may come to collect it (J&T sendStartTime/sendEndTime); both or neither */
        public ?CarbonImmutable $collectFrom = null,
        public ?CarbonImmutable $collectUntil = null,
        /**
         * Who hands this parcel over and where, when it isn't the `sender` in the carrier's settings. J&T and the
         * carriers that print a sender send all of it; SideUp takes the name and phone; Bosta none (its visit does).
         *
         * @var array{name: string, phone: string, address: string, area: string, city: string, governorate: string}|null
         */
        public ?array $sender = null,
        /** the carrier's own id for the collection place: Bosta's business location, SideUp's area. Null: the settings' one, or the account's default */
        public ?string $pickupLocationId = null,
    ) {}

    /**
     * A copy with some fields changed: `$request->with(courier: 'pdc')`.
     */
    public function with(mixed ...$changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
