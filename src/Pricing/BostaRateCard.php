<?php

namespace Deva7mad\LaravelCouriersEg\Pricing;

use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;

/**
 * Bosta's contract: a flat price per zone (1–7) and kind up to `max_weight_kg`, plus the parcel's size
 * fee, COD (free up to a threshold, a percent of the amount above it), insurance (a percent of the
 * declared value, clamped to a minimum and maximum, covering up to `insurance_cover`), the
 * allow-open-on-delivery fee, and VAT on all of it.
 *
 * TODO(bosta): the contract gives no price above `max_weight_kg` (20 kg); such a parcel is not priced
 *              ("over_weight") until Bosta states one.
 */
class BostaRateCard extends RateCard
{
    public static function carrier(): Carrier
    {
        return Carrier::Bosta;
    }

    public static function zoneOptions(): array
    {
        return ['1', '2', '3', '4', '5', '6', '7'];
    }

    public function quote(Parcel $parcel): Quote
    {
        $zone = $this->zoneFor($parcel);
        if ($zone === null) {
            return Quote::unavailable(Carrier::Bosta, 'not_served');
        }
        if ($parcel->weightGrams > $this->fee('max_weight_kg') * 1000) {
            return Quote::unavailable(Carrier::Bosta, 'over_weight', zone: $zone);
        }
        $price = $this->card['rates'][$parcel->kind->value][$zone] ?? null;
        if ($price === null || $price === '') {
            return Quote::unavailable(Carrier::Bosta, 'no_price', zone: $zone);
        }

        $cod = max(0, $parcel->cashOnDelivery->minor - self::minor($this->fee('cod_free_up_to')));
        $lines = [
            'shipping' => self::minor((float) $price),
            'size' => self::minor($this->fee('size_'.$parcel->size->value)),
            'cod' => self::percentOf($cod, $this->fee('cod_percent')),
            'insurance' => $parcel->insure ? $this->insurance($parcel->declaredValue->minor) : 0,
            'open' => $parcel->allowOpen ? self::minor($this->fee('open_fee')) : 0,
        ];
        $lines['vat'] = self::percentOf(array_sum($lines), $this->fee('vat_percent'));

        return Quote::priced(Carrier::Bosta, $lines, $parcel->declaredValue->currency, $zone, ! $parcel->sizeKnown || ! $parcel->weightKnown);
    }

    private function insurance(int $declared): int
    {
        $covered = min($declared, self::minor($this->fee('insurance_cover')));
        $fee = self::percentOf($covered, $this->fee('insurance_percent'));

        return min(max($fee, self::minor($this->fee('insurance_min'))), self::minor($this->fee('insurance_max')));
    }
}
