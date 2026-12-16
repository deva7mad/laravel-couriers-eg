<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Money;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * SideUp's Merchant API as the adapter speaks it: SideUp's own area id for the shopper's town (or the
 * governorate's own area), the waybill note and the cash to collect, the courier by SideUp's name, its
 * validation messages back to the admin, tracking by the order's id, cancelling.
 */
class SideUpProviderTest extends TestCase
{
    private const API = 'https://sideup.test/api/merchants';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.sideup.sandbox.base_url' => self::API,
            'couriers-eg.carriers.sideup.sandbox.api_token' => 'sideup-token',
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_booking_names_sideups_area_for_the_town_and_sends_glass_cash_and_a_local_phone(): void
    {
        $this->fakeDamiettaAreas();
        // the live answer (order 1205059): `order_id`, no tracking code yet
        Http::fake([self::API.'/order/store' => Http::response(['data' => ['order_id' => 1205059, 'payment_link' => null, 'shipment_code' => 'ORD-1-1', 'tracking_code' => null, 'cod_limit_exceeded' => false], 'status' => ['code' => 200, 'message' => null]])]);

        $booked = $this->sideup()->createShipment($this->request(locality: 'الزرقاء'));

        $this->assertSame(['1205059', 'ORD-1-1'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/order/store'
            && $r->hasHeader('Authorization', 'Bearer sideup-token')
            && $r['area_id'] === 206
            && $r['phone'] === '01000000000'
            && $r['total_cash_collection'] === 475.0
            && $r['zero_cash_collection'] === false
            && $r['weight'] === 1.5
            && str_starts_with($r['item_description'], 'FRAGILE')
            && $r['shipment_code'] === 'ORD-1-1'
            && array_intersect(['courier', 'pickup_area_id', 'pickup_phone', 'senderDetails'], array_keys($r->data())) === []);
    }

    public function test_a_chosen_pickup_person_and_area_go_with_the_booking(): void
    {
        $this->fakeDamiettaAreas();
        Http::fake([self::API.'/order/store' => Http::response(['data' => ['order_id' => 1205060, 'shipment_code' => 'ORD-1-1'], 'status' => ['code' => 200, 'message' => null]])]);
        $sender = ['name' => 'Second hub', 'phone' => '+201222222222', 'address' => '5 Port St', 'area' => 'Al Manakh', 'city' => 'Port Said', 'governorate' => 'Port Said'];

        $this->sideup()->createShipment($this->request(locality: 'الزرقاء', sender: $sender, pickupLocationId: '311'));

        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/order/store'
            && [$r['pickup_area_id'], $r['pickup_phone'], $r['senderDetails']] === [311, '01222222222', 'Second hub']);
    }

    public function test_a_town_sideup_does_not_list_goes_to_the_governorates_own_area_with_the_couriers_name(): void
    {
        $this->fakeDamiettaAreas();
        Http::fake([self::API.'/order/store' => Http::response(['status' => 200, 'data' => ['id' => 1, 'shipment_code' => 'ORD-1-1']])]);

        $booked = $this->sideup()->createShipment($this->request(locality: 'كفر المياسرة', courier: 'jnt'));

        $this->assertSame('ORD-1-1', $booked->trackingNumber);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/order/store' && $r['area_id'] === 54 && $r['courier'] === 'Jt');
    }

    public function test_no_matching_area_refuses_the_booking_without_sending_it(): void
    {
        Http::fake([self::API.'/city/30/areas' => Http::response(['data' => [['id' => 12, 'name' => 'مدينة نصر']]])]);

        try {
            $this->sideup()->createShipment($this->request(governorate: 'giza', locality: 'Unknown town'));
            $this->fail('A parcel with no SideUp area must be refused.');
        } catch (CarrierException $e) {
            $this->assertSame([false, 'carrier_refused'], [$e->transient, $e->errorCode]);
        }

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/order/store'));
    }

    public function test_sideups_validation_messages_reach_the_admin(): void
    {
        $this->fakeDamiettaAreas();
        Http::fake([self::API.'/order/store' => Http::response(['status' => 422, 'message' => 'Validation failed', 'errors' => ['phone' => ['The phone field is required.']]], 422)]);

        $this->expectExceptionMessage('The phone field is required.');

        $this->sideup()->createShipment($this->request());
    }

    public function test_an_account_refusal_reaches_the_admin_with_sideups_reason(): void
    {
        $this->fakeDamiettaAreas();
        Http::fake([self::API.'/order/store' => Http::response(['code' => 'agreements_required', 'error' => 'Accept the SIDEUP platform agreement first.', 'status' => ['code' => 403, 'message' => 'Accept the SIDEUP platform agreement first.'], 'missing' => ['platform_agreement']], 403)]);

        $this->expectExceptionMessage('Accept the SIDEUP platform agreement first.');

        $this->sideup()->createShipment($this->request());
    }

    public function test_a_route_sideup_cannot_price_reaches_the_admin_with_its_reason(): void
    {
        $this->fakeDamiettaAreas();
        Http::fake([self::API.'/order/store' => Http::response(['data' => ['zone not Found , 3 from area: El Zarqa to area: El Zarqa'], 'status' => ['code' => 400, 'message' => null]], 400)]);

        $this->expectExceptionMessage('zone not Found');

        $this->sideup()->createShipment($this->request());
    }

    public function test_tracking_reads_this_orders_status_from_the_order_list(): void
    {
        Http::fake([self::API.'/order*' => Http::response(['status' => 200, 'data' => ['items' => [
            ['id' => 7, 'shipment_code' => 'ORD-1-10', 'status' => 'Delivered'],
            ['id' => 90341, 'shipment_code' => 'ORD-1-1', 'status' => 'To Be Delivered', 'courier_track_code' => 'JEG000590469922'],
        ]]])]);

        $update = $this->sideup()->track('ORD-1-1', '90341');

        $this->assertSame(['To Be Delivered', TrackingStatus::InTransit], [$update->carrierStatus, $update->status]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'keyword=ORD-1-1'));
    }

    public function test_cancelling_posts_to_the_orders_cancel_and_a_refusal_is_not_retried(): void
    {
        Http::fake([
            self::API.'/orders/90341/cancelNormalOrder' => Http::response(['status' => 200, 'data' => []]),
            self::API.'/orders/5/cancelNormalOrder' => Http::response(['status' => 400, 'message' => 'Order already picked'], 400),
        ]);

        $this->sideup()->cancel('ORD-1-1', '90341');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === self::API.'/orders/90341/cancelNormalOrder');
        $this->expectExceptionMessage('Order already picked');
        $this->sideup()->cancel('ORD-1-2', '5');
    }

    private function sideup(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::SideUp);
    }

    /** Damietta's areas as GET /city/10/areas answers them (live, 2026-11-24). */
    private function fakeDamiettaAreas(): void
    {
        Http::fake([self::API.'/city/10/areas' => Http::response(['data' => [
            ['id' => 54, 'name' => 'دمياط', 'zone' => ['id' => 55, 'name' => 'delta']],
            ['id' => 206, 'name' => 'الزرقا', 'zone' => ['id' => 55, 'name' => 'delta']],
            ['id' => 207, 'name' => 'دمياط الجديدة', 'zone' => ['id' => 55, 'name' => 'delta']],
        ]])]);
    }

    private function request(string $governorate = 'damietta', ?string $locality = null, ?string $courier = null, ?array $sender = null, ?string $pickupLocationId = null): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla', receiverPhone: '+201000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: null, floor: null, apartment: null, area: null, city: 'Damietta', governorate: $governorate,
            latitude: null, longitude: null, description: '2 × Vase', pieces: 2,
            cashOnDelivery: Money::of(47500, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: true,
            waybillNote: 'FRAGILE - GLASS', locality: $locality, weightGrams: 1500, courier: $courier,
            sender: $sender, pickupLocationId: $pickupLocationId,
        );
    }
}
