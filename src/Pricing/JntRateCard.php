<?php

namespace Deva7mad\LaravelCouriersEg\Pricing;

use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\ShipmentKind;

/**
 * J&T's contract: per zone (same city, 1–4) a first-kg price plus one per extra kg, partial kilograms
 * rounded up; RTO, delivery return and exchange as a percent of that; a postal fee (percent of the
 * shipping); COD a fixed fee up to a threshold and a percent of the whole amount above it (the two
 * meet at the threshold: 1% of 500 is 5), refused above `cod_max`; insurance a percent of the declared
 * value up to `insurance_cover`; VAT on all of it.
 */
class JntRateCard extends RateCard
{
    public static function carrier(): Carrier
    {
        return Carrier::Jnt;
    }

    public static function zoneOptions(): array
    {
        return ['same_city', '1', '2', '3', '4'];
    }

    public function quote(Parcel $parcel): Quote
    {
        $zone = $this->zoneFor($parcel);
        if ($zone === null) {
            return Quote::unavailable(Carrier::Jnt, 'not_served');
        }
        $cod = $parcel->cashOnDelivery->minor;
        if ($cod > self::minor($this->fee('cod_max'))) {
            return Quote::unavailable(Carrier::Jnt, 'cod_over_limit', zone: $zone);
        }
        $rate = $this->card['rates'][$zone] ?? null;
        if (! is_array($rate) || ($rate['first_kg'] ?? '') === '') {
            return Quote::unavailable(Carrier::Jnt, 'no_price', zone: $zone);
        }

        $kilos = max(1, (int) ceil($parcel->weightGrams / 1000));
        $base = self::minor((float) $rate['first_kg']) + ($kilos - 1) * self::minor((float) ($rate['extra_kg'] ?? 0));
        $shipping = self::percentOf($base, $this->kindPercent($parcel->kind));

        $lines = [
            'shipping' => $shipping,
            'postal' => self::percentOf($shipping, $this->fee('postal_percent')),
            'cod' => match (true) {
                $cod <= 0 => 0,
                $cod <= self::minor($this->fee('cod_fixed_up_to')) => self::minor($this->fee('cod_fixed')),
                default => self::percentOf($cod, $this->fee('cod_percent')),
            },
            'insurance' => $parcel->insure ? self::percentOf(min($parcel->declaredValue->minor, self::minor($this->fee('insurance_cover'))), $this->fee('insurance_percent')) : 0,
        ];
        $lines['vat'] = self::percentOf(array_sum($lines), $this->fee('vat_percent'));

        return Quote::priced(Carrier::Jnt, $lines, $parcel->declaredValue->currency, $zone, ! $parcel->weightKnown);
    }

    private function kindPercent(ShipmentKind $kind): float
    {
        return match ($kind) {
            ShipmentKind::Forward => 100.0,
            ShipmentKind::Rto => $this->fee('rto_percent'),
            ShipmentKind::ReturnPickup => $this->fee('return_percent'),
            ShipmentKind::Exchange => $this->fee('exchange_percent'),
        };
    }
}
