<?php

namespace Deva7mad\LaravelCouriersEg\Pricing;

use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\ShipmentKind;

/**
 * SideUp's price list (portal → Pricing & Rates, the merchant's tier): one row per courier, one price per
 * SideUp zone, VAT on top. COD is free up to a threshold and a percent of the whole amount above it (FedEx:
 * its own threshold and a minimum); the first kilograms are free, then a fee per extra kg (Aramex its own).
 * A courier the list doesn't price (Mylerz, SMSA on the Starter tier) is unavailable, and so is any kind
 * other than a forward delivery: the list states no return prices.
 */
class SideUpRateCard extends RateCard
{
    public static function carrier(): Carrier
    {
        return Carrier::SideUp;
    }

    /** The price list's columns, in its order. */
    public static function zoneOptions(): array
    {
        return ['cairo_giza', 'alexandria', 'canal', 'delta', 'central', 'upper', 'borders', 'red_sea'];
    }

    /** The cheapest courier: what a single price for SideUp means. */
    public function quote(Parcel $parcel): Quote
    {
        $quotes = $this->quotes($parcel);
        $available = array_filter($quotes, fn (Quote $q) => $q->available);
        usort($available, fn (Quote $a, Quote $b) => $a->total()->minor <=> $b->total()->minor);

        return $available[0] ?? $quotes[0];
    }

    /** @return list<Quote> one per courier SideUp books (Carrier::couriers), in that order */
    public function quotes(Parcel $parcel): array
    {
        return array_map(fn (string $courier) => $this->quoteFor($courier, $parcel), Carrier::SideUp->couriers());
    }

    private function quoteFor(string $courier, Parcel $parcel): Quote
    {
        $zone = $this->zoneFor($parcel);
        if ($zone === null) {
            return Quote::unavailable(Carrier::SideUp, 'not_served', $courier);
        }
        $price = $this->card['rates'][$courier][$zone] ?? null;
        if ($parcel->kind !== ShipmentKind::Forward || $price === null || $price === '') {
            return Quote::unavailable(Carrier::SideUp, 'no_price', $courier, $zone);
        }

        $kilos = max(1, (int) ceil($parcel->weightGrams / 1000));
        $extraKg = $courier === 'aramex' ? $this->fee('aramex_extra_kg_fee') : $this->fee('extra_kg_fee');
        $lines = [
            'shipping' => self::minor((float) $price) + max(0, $kilos - (int) $this->fee('free_kg')) * self::minor($extraKg),
            'cod' => $this->codFee($courier, $parcel->cashOnDelivery->minor),
        ];
        $lines['vat'] = self::percentOf(array_sum($lines), $this->fee('vat_percent'));

        return Quote::priced(Carrier::SideUp, $lines, $parcel->declaredValue->currency, $zone, ! $parcel->weightKnown, $courier);
    }

    private function codFee(string $courier, int $cod): int
    {
        $fedex = $courier === 'fedex';
        if ($cod <= self::minor($this->fee($fedex ? 'fedex_cod_free_up_to' : 'cod_free_up_to'))) {
            return 0;
        }
        $fee = self::percentOf($cod, $this->fee('cod_percent'));

        return $fedex ? max($fee, self::minor($this->fee('fedex_cod_min'))) : $fee;
    }
}
