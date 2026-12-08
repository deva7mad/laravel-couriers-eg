<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\Data\Parcel;
use Deva7mad\LaravelCouriersEg\Enums\Governorate;
use Deva7mad\LaravelCouriersEg\Enums\ParcelSize;
use Deva7mad\LaravelCouriersEg\Enums\ShipmentKind;
use Deva7mad\LaravelCouriersEg\Money;
use Deva7mad\LaravelCouriersEg\Pricing\BostaRateCard;
use Deva7mad\LaravelCouriersEg\Pricing\JntRateCard;
use Deva7mad\LaravelCouriersEg\Pricing\RateCard;
use Deva7mad\LaravelCouriersEg\Pricing\SideUpRateCard;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The contracts' arithmetic, against the contract prices in Fixtures/rate_cards.php:
 * every line in piastres, VAT on top, zones by governorate and by town. No database.
 */
class RateCardTest extends TestCase
{
    public function test_bosta_prices_a_cairo_parcel_with_the_insurance_minimum_and_free_cod(): void
    {
        // zone 1: 60; COD 1,500 is at the free threshold; 0.5% of 600 is 3, raised to the 4 minimum; VAT 14% of 64
        $quote = $this->bosta()->quote($this->parcel(Governorate::Cairo, cod: 150000, declared: 60000));

        $this->assertSame(['shipping' => 6000, 'insurance' => 400, 'vat' => 896], $quote->lines);
        $this->assertSame([7296, '1'], [$quote->total()->minor, $quote->zone]);
    }

    public function test_bosta_adds_size_cod_above_threshold_capped_insurance_and_open_on_delivery(): void
    {
        // zone 5: 90; large +4; COD 1% of the 1,500 above 1,500 = 15; insurance 0.5% of 5,000 = 25, capped at 12; open 6; VAT 14% of 127
        $quote = $this->bosta()->quote($this->parcel(Governorate::Qena, size: ParcelSize::Large, cod: 300000, declared: 500000, allowOpen: true));

        $this->assertSame(['shipping' => 9000, 'size' => 400, 'cod' => 1500, 'insurance' => 1200, 'open' => 600, 'vat' => 1778], $quote->lines);
        $this->assertSame(14478, $quote->total()->minor);
    }

    public function test_bosta_prices_a_return_kind_from_its_own_row(): void
    {
        $rto = $this->bosta()->quote($this->parcel(Governorate::Damietta, insure: false, kind: ShipmentKind::Rto));
        $pickup = $this->bosta()->quote($this->parcel(Governorate::Damietta, insure: false, kind: ShipmentKind::ReturnPickup));

        $this->assertSame([6000, 8000], [$rto->lines['shipping'], $pickup->lines['shipping']]);
    }

    /** @return array<string, array{Governorate, list<string>, ?string}> */
    public static function bostaZones(): array
    {
        return [
            'a town priced apart from its governorate' => [Governorate::Qalyubia, ['El Obour City'], '2'],
            'the same town typed in Arabic' => [Governorate::Qalyubia, ['مدينة العبور'], '2'],
            'a name that only starts like a listed town' => [Governorate::Giza, ['Badrashin'], '1'],
            'the North Coast inside Matrouh' => [Governorate::Matrouh, ['الساحل الشمالي'], '6'],
            'Sharm El Sheikh in South Sinai' => [Governorate::SouthSinai, ['Sharm El-Sheikh'], '7'],
            'the rest of South Sinai' => [Governorate::SouthSinai, ['Dahab'], null],
        ];
    }

    /** @param  list<string>  $localities */
    #[DataProvider('bostaZones')]
    public function test_bosta_finds_the_zone_by_town_before_governorate(Governorate $governorate, array $localities, ?string $zone): void
    {
        $this->assertSame($zone, $this->bosta()->zoneFor($this->parcel($governorate, localities: $localities)));
    }

    public function test_bosta_does_not_price_what_it_does_not_serve_or_is_over_its_weight(): void
    {
        $this->assertSame('not_served', $this->bosta()->quote($this->parcel(Governorate::NorthSinai))->reason);
        $this->assertSame('over_weight', $this->bosta()->quote($this->parcel(Governorate::Cairo, grams: 20001))->reason);
    }

    public function test_jnt_rounds_partial_kilos_up_and_adds_postal_cod_insurance_and_vat(): void
    {
        // zone 2, 2.3 kg → 3 kg: 65 + 2 × 6 = 77; postal 10% = 7.70; COD 400 ≤ 400 → 4; insurance 1% of 1,000 = 10; VAT 14% of 98.70
        $quote = $this->jnt()->quote($this->parcel(Governorate::Dakahlia, grams: 2300, cod: 40000, declared: 100000));

        $this->assertSame(['shipping' => 7700, 'postal' => 770, 'cod' => 400, 'insurance' => 1000, 'vat' => 1382], $quote->lines);
        $this->assertSame(11252, $quote->total()->minor);
    }

    public function test_jnt_takes_one_percent_of_the_whole_cod_above_its_fixed_fee_threshold(): void
    {
        $this->assertSame(1000, $this->jnt()->quote($this->parcel(Governorate::Cairo, cod: 100000))->lines['cod']);
    }

    public function test_jnt_insures_only_up_to_its_cover(): void
    {
        // 1% of the 25,000 it covers, not of 50,000
        $this->assertSame(25000, $this->jnt()->quote($this->parcel(Governorate::Cairo, declared: 5000000))->lines['insurance']);
    }

    public function test_jnt_refuses_cash_above_its_limit(): void
    {
        $this->assertSame('cod_over_limit', $this->jnt()->quote($this->parcel(Governorate::Cairo, cod: 2500001))->reason);
    }

    public function test_jnt_prices_the_pickup_town_as_same_city_and_an_exchange_at_190_percent(): void
    {
        $sameCity = $this->jnt()->quote($this->parcel(Governorate::Dakahlia, localities: ['طلخا'], insure: false));
        $exchange = $this->jnt()->quote($this->parcel(Governorate::Cairo, insure: false, kind: ShipmentKind::Exchange));

        $this->assertSame(['same_city', 5000], [$sameCity->zone, $sameCity->lines['shipping']]);
        $this->assertSame(10450, $exchange->lines['shipping']);
    }

    public function test_a_price_from_a_default_weight_or_size_is_marked_as_an_estimate(): void
    {
        $this->assertTrue($this->jnt()->quote($this->parcel(Governorate::Cairo, weightKnown: false))->estimated);
        $this->assertFalse($this->jnt()->quote($this->parcel(Governorate::Cairo))->estimated);
    }

    public function test_a_towns_box_with_arabic_names_keeps_one_zone_per_line(): void
    {
        // "الشمالي" holds the byte 0x85 ("م" is D9 85): a byte-mode \R used to cut the line there
        $text = "2: Borg El Arab, برج العرب, Obour, العبور، الخانكة\n6: North Coast, الساحل الشمالي\r\n7: Sharm El Sheikh, شرم الشيخ";

        $zones = RateCard::parseCityZones($text);

        $this->assertSame([
            ['zone' => '2', 'names' => ['Borg El Arab', 'برج العرب', 'Obour', 'العبور', 'الخانكة']],
            ['zone' => '6', 'names' => ['North Coast', 'الساحل الشمالي']],
            ['zone' => '7', 'names' => ['Sharm El Sheikh', 'شرم الشيخ']],
        ], $zones);
        $this->assertSame($zones, RateCard::parseCityZones(RateCard::formatCityZones($zones)));
    }

    public function test_sideup_prices_each_courier_with_vat_and_free_cod_under_its_threshold(): void
    {
        // Delta (Damietta), 1 kg, COD 1,000 (free for all): PDC 85, J&T 75, FedEx 78.50, Aramex 90, each +14% VAT; Mylerz and SMSA unlisted
        $quotes = $this->sideup()->quotes($this->parcel(Governorate::Damietta, cod: 100000));

        $this->assertSame(['pdc', 'jnt', 'fedex', 'aramex', 'mylerz', 'smsa'], array_map(fn ($q) => $q->courier, $quotes));
        $this->assertSame([9690, 8550, 8949, 10260, null, null], array_map(fn ($q) => $q->total()?->minor, $quotes));
        $this->assertSame(['shipping' => 8500, 'vat' => 1190], $quotes[0]->lines);
        $this->assertSame(['delta', 'no_price'], [$quotes[0]->zone, $quotes[4]->reason]);
    }

    public function test_sideup_charges_one_percent_cod_and_extra_kilos_past_two(): void
    {
        // Cairo, 3.2 kg = 4 kg: 2 extra kg (J&T 8 each, Aramex 12 each); COD 3,000: 1% = 30
        $quotes = $this->sideup()->quotes($this->parcel(Governorate::Cairo, grams: 3200, cod: 300000));

        $this->assertSame(['shipping' => 9100, 'cod' => 3000, 'vat' => 1694], $quotes[1]->lines);
        $this->assertSame(['shipping' => 11400, 'cod' => 3000, 'vat' => 2016], $quotes[3]->lines);
    }

    public function test_sideup_fedex_charges_cod_earlier_and_takes_its_minimum(): void
    {
        // COD 1,100: above FedEx's 1,000, 1% is 11, raised to its 12 minimum; the others still free up to 1,500
        $quotes = $this->sideup()->quotes($this->parcel(Governorate::Cairo, cod: 110000));

        $this->assertSame([1200, 0], [$quotes[2]->lines['cod'], $quotes[1]->lines['cod'] ?? 0]);
    }

    public function test_sideup_prices_an_outer_cairo_town_as_delta_and_does_not_serve_north_sinai(): void
    {
        $outer = $this->sideup()->quote($this->parcel(Governorate::Giza, ['كرداسة']));
        $sinai = $this->sideup()->quote($this->parcel(Governorate::NorthSinai));

        $this->assertSame(['delta', 'not_served'], [$outer->zone, $sinai->reason]);
    }

    public function test_sideup_states_no_price_for_a_return(): void
    {
        $quote = $this->sideup()->quote($this->parcel(Governorate::Cairo, kind: ShipmentKind::ReturnPickup));

        $this->assertSame([false, 'no_price'], [$quote->available, $quote->reason]);
    }

    private function sideup(): SideUpRateCard
    {
        return new SideUpRateCard(self::rateCards()['sideup']);
    }

    private function bosta(): BostaRateCard
    {
        return new BostaRateCard(self::rateCards()['bosta']);
    }

    private function jnt(): JntRateCard
    {
        return new JntRateCard(self::rateCards()['jnt']);
    }

    /** @param  list<string>  $localities */
    private function parcel(
        Governorate $governorate,
        array $localities = [],
        int $grams = 1000,
        bool $weightKnown = true,
        ParcelSize $size = ParcelSize::Medium,
        int $cod = 0,
        int $declared = 0,
        bool $insure = true,
        bool $allowOpen = false,
        ShipmentKind $kind = ShipmentKind::Forward,
    ): Parcel {
        return new Parcel($governorate, $localities, $grams, $weightKnown, $size, true, Money::of($declared, 'EGP'), Money::of($cod, 'EGP'), $insure, $allowOpen, $kind);
    }
}
