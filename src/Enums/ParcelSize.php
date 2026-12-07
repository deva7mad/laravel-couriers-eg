<?php

namespace Deva7mad\LaravelCouriersEg\Enums;

/**
 * A parcel's size class as carriers price it (Bosta's contract: small and medium free, then large,
 * XL, white bag and bulky with a fee each). A product names the class of its own box; an order's
 * parcel is its largest product's class (largest()).
 */
enum ParcelSize: string
{
    case Small = 'small';
    case Medium = 'medium';
    case Large = 'large';
    case Xl = 'xl';
    case WhiteBag = 'white_bag';
    case Bulky = 'bulky';

    public function label(): string
    {
        return __("couriers-eg::couriers.sizes.{$this->value}");
    }

    /** Bigger is later in the list: the parcel takes its biggest piece's class. */
    public function rank(): int
    {
        return array_search($this, self::cases(), true);
    }

    /** @param  iterable<?self>  $sizes */
    public static function largest(iterable $sizes): ?self
    {
        $largest = null;
        foreach ($sizes as $size) {
            if ($size !== null && ($largest === null || $size->rank() > $largest->rank())) {
                $largest = $size;
            }
        }

        return $largest;
    }
}
