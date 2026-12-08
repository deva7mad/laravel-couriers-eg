<?php

namespace Deva7mad\LaravelCouriersEg\Pricing;

use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Data\Quote;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;

/**
 * A carrier's contract prices (the `rate_card` setting: config('couriers-eg.rate_cards.<carrier>')),
 * stated the way the contract states them: EGP and percent. The arithmetic turns them into minor units,
 * rounding each line to the piastre. Shape:
 *
 *   rates       a price table (per carrier: kind × zone, or zone × first/extra kg)
 *   fees        flat numbers: size fees, COD, insurance, postal, VAT…
 *   zones       governorate value => zone id ('' = not served)
 *   city_zones  list of {zone, names}: towns priced apart from their governorate (Obour, North Coast…)
 *
 * Pure: no I/O, so every price is unit-tested.
 */
abstract class RateCard
{
    /** @param  array{rates?: array<string, mixed>, fees?: array<string, int|float|string>, zones?: array<string, ?string>, city_zones?: list<array{zone: string, names: list<string>}>}  $card */
    public function __construct(protected readonly array $card) {}

    /** @return list<string> the zone ids this contract has, in order */
    public static function zoneOptions(): array
    {
        return [];
    }

    abstract public function quote(Parcel $parcel): Quote;

    /**
     * The rate card for a carrier priced from its contract, if it is one: the carrier's own contract
     * arithmetic (Bosta, J&T, SideUp), or for any carrier a card with `'type' => 'zone'` (ZoneRateCard).
     *
     * @param  array<string, mixed>|null  $card
     */
    public static function for(Carrier|string $carrier, ?array $card): ?self
    {
        if (! $card) {
            return null;
        }
        $name = $carrier instanceof Carrier ? $carrier->value : $carrier;
        if (($card['type'] ?? null) === 'zone') {
            return new ZoneRateCard($card, $name);
        }
        $class = ($builtIn = Carrier::tryFrom($name)) ? self::classFor($builtIn) : null;

        return $class ? new $class($card) : null;
    }

    /** @return class-string<self>|null */
    public static function classFor(Carrier $carrier): ?string
    {
        return match ($carrier) {
            Carrier::Bosta => BostaRateCard::class,
            Carrier::Jnt => JntRateCard::class,
            Carrier::SideUp => SideUpRateCard::class,
            default => null,
        };
    }

    /** A town named in `city_zones` wins over its governorate; '' or a missing governorate is not served. */
    public function zoneFor(Parcel $parcel): ?string
    {
        $typed = array_values(array_filter(array_map(self::normalize(...), $parcel->localities)));
        foreach ($this->card['city_zones'] ?? [] as $row) {
            foreach ($row['names'] as $name) {
                $name = self::normalize($name);
                foreach ($typed as $locality) {
                    if ($name !== '' && ($locality === $name || str_starts_with($locality, "$name "))) {
                        return (string) $row['zone'];
                    }
                }
            }
        }
        $zone = $parcel->governorate ? ($this->card['zones'][$parcel->governorate->value] ?? null) : null;

        return $zone === null || $zone === '' ? null : (string) $zone;
    }

    protected function fee(string $key): float
    {
        return (float) ($this->card['fees'][$key] ?? 0);
    }

    protected static function minor(float $egp): int
    {
        return (int) round($egp * 100);
    }

    protected static function percentOf(int $minor, float $percent): int
    {
        return (int) round($minor * $percent / 100);
    }

    /**
     * A town's name for matching, in either language and however it was typed: "El-Obour City",
     * "مدينة العبور" and "obour" all read "obour"/"عبور". Drops the article, "city" and hamza forms.
     */
    public static function normalize(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ـ' => '']);
        $name = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
        $words = [];
        foreach (explode(' ', $name) as $word) {
            if ($word === '' || in_array($word, ['el', 'al', 'city', 'madinat', 'مدينه'], true)) {
                continue;
            }
            $words[] = mb_strlen($word) > 3 && str_starts_with($word, 'ال') ? mb_substr($word, 2) : $word;
        }

        return implode(' ', $words);
    }

    /**
     * A towns text box (for an admin form), one zone per line: "2: Obour, العبور, Badr".
     *
     * Both splits run in UTF-8 mode: in byte mode `\R` also matches the byte 0x85, which sits inside
     * Arabic letters such as "م" (D9 85), and cut lines there.
     *
     * @return list<array{zone: string, names: list<string>}>
     */
    public static function parseCityZones(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$zone, $names] = array_map('trim', explode(':', $line, 2));
            $names = array_values(array_filter(array_map('trim', preg_split('/[,،]/u', $names) ?: [])));
            if ($zone !== '' && $names !== []) {
                $rows[] = ['zone' => $zone, 'names' => $names];
            }
        }

        return $rows;
    }

    /** @param  list<array{zone: string, names: list<string>}>  $rows */
    public static function formatCityZones(array $rows): string
    {
        return implode("\n", array_map(fn (array $row) => $row['zone'].': '.implode(', ', $row['names']), $rows));
    }
}
