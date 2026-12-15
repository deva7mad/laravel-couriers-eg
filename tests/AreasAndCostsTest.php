<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\Contracts\ListsAreas;
use Deva7mad\LaravelCouriersEg\Data\Area;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Facades\Couriers;
use Deva7mad\LaravelCouriersEg\Money;
use Deva7mad\LaravelCouriersEg\Support\PlaceName;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The places Bosta and SideUp deliver to, listed before booking so an unknown town is settled by a person;
 * a resolved place booked as is; Bosta's shipment fees read on tracking; Arabic place names matched loosely.
 */
class AreasAndCostsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.bosta.sandbox.api_key' => 'k',
            'couriers-eg.carriers.sideup.sandbox.base_url' => 'https://sideup.test/api/merchants',
            'couriers-eg.carriers.sideup.sandbox.api_token' => 't',
        ]);
        Http::preventStrayRequests();
    }

    public function test_bosta_lists_a_governorates_districts_bookable_by_id(): void
    {
        $this->fakeBostaDamietta();

        $bosta = Couriers::carrier('bosta');
        $this->assertInstanceOf(ListsAreas::class, $bosta);
        $areas = $bosta->areas('damietta');

        $this->assertSame(['D1', 'D2'], array_map(fn (Area $a) => $a->id, $areas));
        $this->assertSame('كفر سعد', $areas[0]->otherName);
        $this->assertSame(['districtId' => 'D1'], $areas[0]->destination);
        $this->assertSame([], $bosta->areas('atlantis'));
    }

    public function test_bosta_books_a_resolved_district_and_never_the_typed_town(): void
    {
        $this->fakeBostaDamietta();
        Http::fake(['stg-app.bosta.co/api/v2/deliveries*' => Http::response(['success' => true, 'data' => ['_id' => 'x', 'trackingNumber' => '777']])]);

        Couriers::carrier('bosta')->createShipment($this->request(destination: ['districtId' => 'D2'], locality: 'مكان لا تعرفه بوسطة'));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'deliveries') && $r->method() === 'POST'
            && $r['dropOffAddress']['districtId'] === 'D2' && ! isset($r['dropOffAddress']['districtName']));
    }

    public function test_bosta_tracking_carries_the_shipment_fees_when_it_has_them(): void
    {
        Http::fake(['stg-app.bosta.co/api/v2/deliveries/business/111' => Http::response(['data' => ['state' => ['code' => 45], 'shipmentFees' => 63.949]]),
            'stg-app.bosta.co/api/v2/deliveries/business/222' => Http::response(['data' => ['state' => ['code' => 24]]])]);

        $this->assertSame(6395, Couriers::carrier('bosta')->track('111', null)->cost?->minor);
        $this->assertNull(Couriers::carrier('bosta')->track('222', null)->cost);
        // the whole route (TracksHistory) carries it on where the parcel is now
        $route = Couriers::carrier('bosta')->history('111', null);
        $this->assertSame(6395, $route[array_key_last($route)]->cost?->minor);
    }

    public function test_sideup_lists_areas_and_books_a_resolved_one_as_is(): void
    {
        Http::fake([
            'https://sideup.test/api/merchants/city/10/areas' => Http::response(['data' => [['id' => 54, 'name' => 'دمياط'], ['id' => 206, 'name' => 'الزرقا']]]),
            'https://sideup.test/api/merchants/order/store' => Http::response(['data' => ['order_id' => 9, 'shipment_code' => 'ORD-1-1']]),
        ]);
        $sideup = Couriers::carrier('sideup');

        $this->assertSame([['54', 'دمياط'], ['206', 'الزرقا']], array_map(fn (Area $a) => [$a->id, $a->name], $sideup->areas('damietta')));
        $sideup->createShipment($this->request(destination: ['area_id' => '206'], locality: 'مكان آخر'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/order/store') && $r['area_id'] === 206);
    }

    public function test_arabic_place_names_match_however_they_are_spelt(): void
    {
        $names = fn (array $area) => $area;
        $list = [['دمياط الجديدة'], ['كفر سعد البلد'], ['الزرقا'], ['ميت أبو غالب']];

        $this->assertSame(['دمياط الجديدة'], PlaceName::match('مدينة دمياط الجديده', $list, $names));
        $this->assertSame(['الزرقا'], PlaceName::match('  زرقا ', $list, $names));
        $this->assertSame(['ميت أبو غالب'], PlaceName::match('ميت ابو غالب', $list, $names));
        $this->assertSame(['كفر سعد البلد'], PlaceName::match('مركز كفر سعد البلد', $list, $names));
        $this->assertNull(PlaceName::match('كفر', $list, $names));
        $this->assertNull(PlaceName::match('', $list, $names));
        // two loose matches are no match: a person picks
        $this->assertNull(PlaceName::match('سعد', [['مدينة سعد'], ['قرية سعد']], $names));
    }

    private function fakeBostaDamietta(): void
    {
        Http::fake([
            'stg-app.bosta.co/api/v2/cities' => Http::response(['data' => ['list' => [['_id' => 'C14', 'code' => 'EG-14']]]]),
            'stg-app.bosta.co/api/v2/cities/C14/districts' => Http::response(['data' => [
                ['districtId' => 'D1', 'districtName' => 'Kafr Saad', 'districtOtherName' => 'كفر سعد', 'zoneName' => 'Damietta'],
                ['districtId' => 'D2', 'districtName' => 'El Zarqa', 'districtOtherName' => 'الزرقا', 'zoneName' => 'Damietta'],
                ['districtId' => 'D3', 'districtName' => 'Closed', 'dropOffAvailability' => false],
            ]]),
        ]);
    }

    /** @param  array<string, string>|null  $destination */
    private function request(?array $destination, ?string $locality): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla Ali', receiverPhone: '01000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: null, floor: null, apartment: null, area: null, city: 'Damietta', governorate: 'damietta',
            latitude: null, longitude: null, description: 'Vase', pieces: 1,
            cashOnDelivery: Money::of(10000, 'EGP'), declaredValue: Money::of(10000, 'EGP'), locality: $locality, destination: $destination,
        );
    }
}
