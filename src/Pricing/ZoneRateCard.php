<?php

namespace Deva7mad\LaravelCouriersEg\Pricing;

use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;

/**
 * The common shape of an Egyptian courier contract, for any carrier (a config-only one too): a price
 * per zone covering the first `free_kg`, a fee per extra kg, COD (fixed and/or a percent above a free
 * threshold), insurance (a percent of the declared value, optional minimum), and VAT on all of it.
 *
 *   'type'  => 'zone',
 *   'rates' => ['1' => 70, '2' => 85],                         // forward only
 *           or ['forward' => ['1' => 70], 'rto' => ['1' => 50]]  // per ShipmentKind
 *   'fees'  => ['free_kg' => 1, 'extra_kg_fee' => 5, 'max_weight_kg' => 30, 'cod_fixed' => 0,
 *               'cod_free_up_to' => 0, 'cod_percent' => 1, 'insurance_percent' => 1, 'insurance_min' => 0,
 *               'vat_percent' => 14],
 *   'zones' => ['cairo' => '1', 'giza' => '1', 'north_sinai' => ''],
 *   'city_zones' => [['zone' => '2', 'names' => ['Obour', 'العبور']]],
 */
class ZoneRateCard extends RateCard
{
    /** @param  array<string, mixed>  $card */
    public function __construct(array $card, private readonly string $carrier)
    {
        parent::__construct($card);
    }

    public function quote(Parcel $parcel): Quote
    {
        $zone = $this->zoneFor($parcel);
        if ($zone === null) {
            return Quote::unavailable($this->carrier, 'not_served');
        }
        $maxKg = $this->fee('max_weight_kg');
        if ($maxKg > 0 && $parcel->weightGrams > $maxKg * 1000) {
            return Quote::unavailable($this->carrier, 'over_weight', zone: $zone);
        }
        $price = $this->priceFor($parcel, $zone);
        if ($price === null) {
            return Quote::unavailable($this->carrier, 'no_price', zone: $zone);
        }

        $extraKg = max(0, (int) ceil($parcel->weightGrams / 1000) - max(1, (int) $this->fee('free_kg')));
        $codAbove = max(0, $parcel->cashOnDelivery->minor - self::minor($this->fee('cod_free_up_to')));
        $insurance = $parcel->insure ? self::percentOf($parcel->declaredValue->minor, $this->fee('insurance_percent')) : 0;
        $lines = [
            'shipping' => self::minor($price),
            'weight' => self::minor($extraKg * $this->fee('extra_kg_fee')),
            'cod' => $parcel->cashOnDelivery->minor > 0 ? self::minor($this->fee('cod_fixed')) + self::percentOf($codAbove, $this->fee('cod_percent')) : 0,
            'insurance' => $parcel->insure && $insurance > 0 ? max($insurance, self::minor($this->fee('insurance_min'))) : 0,
        ];
        $lines['vat'] = self::percentOf(array_sum($lines), $this->fee('vat_percent'));

        return Quote::priced($this->carrier, $lines, $parcel->declaredValue->currency, $zone, ! $parcel->weightKnown);
    }

    private function priceFor(Parcel $parcel, string $zone): ?float
    {
        $rates = (array) ($this->card['rates'] ?? []);
        $byKind = is_array(reset($rates));
        $row = $byKind ? (array) ($rates[$parcel->kind->value] ?? []) : ($parcel->kind->value === 'forward' ? $rates : []);
        $price = $row[$zone] ?? null;

        return $price === null || $price === '' ? null : (float) $price;
    }
}
