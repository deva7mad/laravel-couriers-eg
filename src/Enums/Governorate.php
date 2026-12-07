<?php

namespace Deva7mad\LaravelCouriersEg\Enums;

/**
 * Egypt's 27 governorates: what rate cards zone by. Labels come from `couriers-eg::governorates`.
 */
enum Governorate: string
{
    case Cairo = 'cairo';
    case Giza = 'giza';
    case Alexandria = 'alexandria';
    case Qalyubia = 'qalyubia';
    case Sharqia = 'sharqia';
    case Dakahlia = 'dakahlia';
    case Gharbia = 'gharbia';
    case Monufia = 'monufia';
    case Beheira = 'beheira';
    case KafrElSheikh = 'kafr_el_sheikh';
    case Damietta = 'damietta';
    case PortSaid = 'port_said';
    case Ismailia = 'ismailia';
    case Suez = 'suez';
    case NorthSinai = 'north_sinai';
    case SouthSinai = 'south_sinai';
    case RedSea = 'red_sea';
    case Matrouh = 'matrouh';
    case Faiyum = 'faiyum';
    case BeniSuef = 'beni_suef';
    case Minya = 'minya';
    case Asyut = 'asyut';
    case Sohag = 'sohag';
    case Qena = 'qena';
    case Luxor = 'luxor';
    case Aswan = 'aswan';
    case NewValley = 'new_valley';

    public function label(?string $locale = null): string
    {
        return __("couriers-eg::governorates.{$this->value}", [], $locale);
    }

    /** The governorate a free-text city names in either language ("Cairo", "القاهرة"), if any. */
    public static function fromCity(?string $city): ?self
    {
        $city = mb_strtolower(trim((string) $city));
        foreach (self::cases() as $g) {
            if ($city !== '' && in_array($city, [mb_strtolower($g->label('en')), $g->label('ar')], true)) {
                return $g;
            }
        }

        return null;
    }
}
