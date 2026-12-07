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
use Illuminate\Http\Request as IncomingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Fincart's API as the adapter speaks it (fincart.gitbook.io/fincart-api): Fincart's own city and area
 * names for the shopper's town, the default pickup location, the cash to collect, the courier's tracking
 * number back, the label PDF, tracking by status and sub-status, cancelling, its `errors` back to the
 * admin, and the token-authenticated status webhook.
 */
class FincartProviderTest extends TestCase
{
    private const API = 'https://fincart.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.fincart.sandbox.base_url' => self::API,
            'couriers-eg.carriers.fincart.sandbox.api_token' => 'fincart-token',
            'couriers-eg.carriers.fincart.webhook_secret' => 'hook-secret',
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_booking_names_fincarts_city_and_area_the_default_pickup_location_and_the_cash(): void
    {
        $this->fakeLookups();
        Http::fake([self::API.'/v4/orders/create' => Http::response(['statusCode' => 201, 'message' => 'Order Created Successfully', 'data' => [
            'orderCode' => 'DMA-EX-00001234', 'orderId' => '6877b613a665f49134ef0001', 'externalId' => 'JEG000336967001', 'courier' => 'J&T',
            'orderStatus' => 'pending', 'orderSubStatus' => 'new', 'shortId' => 'Ab3C', 'trackURL' => 'https://fincart.io/t/Ab3C', 'courierLogo' => 'images/jt.png',
        ]], 201)]);

        $booked = $this->fincart()->createShipment($this->request(locality: 'باب اللوق'));

        $this->assertSame(['6877b613a665f49134ef0001', 'JEG000336967001'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/v4/orders/create'
            && $r->hasHeader('Authorization', 'fincart-token')
            && $r['instaShip'] === true && $r['source'] === 's2s' && $r['orderType'] === 'delivery'
            && ! isset($r['courierID'])
            && $r['customerDetails']['phone'] === '01000000000'
            && $r['customerDetails']['address']['city'] === 'Cairo'
            && $r['customerDetails']['address']['area'] === 'Abdeen - Bab ElLouq'
            && $r['orderDetails']['paymentType'] === 'with_cash_collection'
            && $r['orderDetails']['pickupLocationId'] === '671f5a8c167f3e3eaec00001'
            && $r['orderDetails']['amount'] === 475.0
            && $r['orderDetails']['noOfItems'] === 2
            && $r['orderDetails']['openPackageAllowed'] === false
            && $r['orderDetails']['referenceNumber'] === 'ORD-1-1'
            && $r['orderDetails']['serviceType'] === 'standard'
            && str_starts_with($r['orderDetails']['description'], 'FRAGILE'));
    }

    public function test_a_booking_fincart_holds_without_a_courier_keeps_its_order_code(): void
    {
        $this->fakeLookups();
        Http::fake([self::API.'/v4/orders/create' => Http::response(['statusCode' => 201, 'message' => 'Order marked as Missing Tracking. Review in Fincart Action Center.', 'data' => [
            'orderCode' => 'DMA-DR-00005678', 'orderId' => '6877b613a665f49134ef0002', 'orderStatus' => 'pending', 'orderSubStatus' => 'missing tracking',
            'shortId' => 'Xy9Z', 'trackURL' => 'https://fincart.io/t/Xy9Z', 'courier' => null, 'courierLogo' => null,
        ]], 201)]);

        $booked = $this->fincart()->createShipment($this->request(locality: 'Abdeen'));

        $this->assertSame('DMA-DR-00005678', $booked->trackingNumber);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/v4/orders/create' && $r['customerDetails']['address']['area'] === 'Abdeen - Abdeen');
    }

    public function test_a_return_pickup_goes_to_the_return_location_without_cash(): void
    {
        $this->fakeLookups();
        Http::fake([self::API.'/v4/orders/create' => Http::response(['statusCode' => 201, 'data' => ['orderId' => '6877b613a665f49134ef0003', 'orderCode' => 'DMA-RT-1']], 201)]);

        $this->fincart()->createReturnPickup($this->request(locality: 'Abdeen'));

        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/v4/orders/create'
            && $r['orderType'] === 'return'
            && $r['orderDetails']['paymentType'] === 'without_cash_refund'
            && $r['orderDetails']['returnLocationId'] === '671f5a8c167f3e3eaec00001'
            && ! isset($r['orderDetails']['pickupLocationId'])
            && $r['orderDetails']['amount'] === 0);
    }

    public function test_no_matching_area_refuses_the_booking_without_sending_it(): void
    {
        $this->fakeLookups();

        try {
            $this->fincart()->createShipment($this->request(locality: 'Unknown town'));
            $this->fail('A parcel with no Fincart area must be refused.');
        } catch (CarrierException $e) {
            $this->assertSame([false, 'carrier_refused'], [$e->transient, $e->errorCode]);
        }

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v4/orders/create'));
    }

    public function test_fincarts_errors_reach_the_admin(): void
    {
        $this->fakeLookups();
        Http::fake([self::API.'/v4/orders/create' => Http::response(['statusCode' => 400, 'timestamp' => '2025-07-16T14:35:59.275Z', 'path' => '/v4/orders/create', 'message' => 'Bad Request Exception', 'errors' => ['Invalid Phone']], 400)]);

        try {
            $this->fincart()->createShipment($this->request(locality: 'Abdeen'));
            $this->fail('A 400 must be refused.');
        } catch (CarrierException $e) {
            $this->assertFalse($e->transient);
            $this->assertStringContainsString('Invalid Phone', $e->getMessage());
        }
    }

    public function test_the_label_is_the_pdf_fincart_prints_for_the_order(): void
    {
        config(['couriers-eg.carriers.fincart.label_type' => 'a6']);
        Http::fake([self::API.'/v4/orders/awb' => Http::response('%PDF-1.4 label', 200, ['Content-Type' => 'application/pdf'])]);

        $label = $this->fincart()->getLabel('JEG000336967001', '6877b613a665f49134ef0001');

        $this->assertSame(['%PDF-1.4 label', 'application/pdf'], [$label->contents, $label->mimeType]);
        Http::assertSent(fn (Request $r) => $r['filters'] === ['ids' => ['6877b613a665f49134ef0001'], 'type' => 'a6']);
    }

    public function test_tracking_maps_status_and_sub_status_with_the_failed_attempts_reason(): void
    {
        Http::fake([self::API.'/v4/orders/external/6877b613a665f49134ef0001' => Http::response(['statusCode' => 200, 'data' => [
            'id' => '6877b613a665f49134ef0001', 'orderNumber' => 'TAC-DR-00000001', 'status' => 'processing', 'subStatus' => 'failed attempt',
            'externalId' => 'JEG000336967001', 'rejectionReason' => 'no answer',
        ]])]);

        $update = $this->fincart()->track('JEG000336967001', '6877b613a665f49134ef0001');

        $this->assertSame(['processing:failed attempt', TrackingStatus::DeliveryFailed, 'no answer'], [$update->carrierStatus, $update->status, $update->note]);
        $this->assertSame(TrackingStatus::OutForDelivery, $this->fincart()::mapStatus('processing:out for delivery'));
        $this->assertSame(TrackingStatus::Delivered, $this->fincart()::mapStatus('successful:delivered to customer'));
    }

    public function test_cancelling_posts_the_order_id_and_a_refusal_is_not_retried(): void
    {
        Http::fake([self::API.'/v4/orders/cancel' => Http::sequence()
            ->push(['statusCode' => 200, 'message' => 'Bulk Orders cancelled successfully', 'data' => ['status' => 'success', 'msg' => 'Orders have been successfully canceled.']])
            ->push(['statusCode' => 403, 'message' => 'User is not authorized', 'errors' => ['User is not authorized']], 403)]);

        $this->fincart()->cancel('JEG000336967001', '6877b613a665f49134ef0001');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['filters'] === ['ids' => ['6877b613a665f49134ef0001']]);
        $this->expectExceptionMessage('User is not authorized');
        $this->fincart()->cancel('JEG000336967002', '6877b613a665f49134ef0002');
    }

    public function test_a_webhook_is_accepted_only_with_the_token_and_reads_as_one_update(): void
    {
        $body = [
            'status' => 'processing', 'subStatus' => 'out for delivery', 'rejectionReason' => null, 'supportNote' => 'Customer requested a delay',
            'trackingNumber' => 'ARX123456001', 'returnTrackingNumber' => null, 'statusUpdatedDate' => 1738336796675,
            'orderId' => '67387ce18aa2230090e00001', 'orderNumber' => 'ZZZ-DR-0013001', 'courier' => 'J&T', 'courierLogo' => 'logo',
            'action' => 'Order Status Changed', 'refNumber' => 'ORD-1-1',
        ];

        $this->assertTrue($this->fincart()->verifyWebhook($this->push($body, 'hook-secret')));
        $this->assertFalse($this->fincart()->verifyWebhook($this->push($body, 'wrong')));
        $this->assertFalse($this->fincart()->verifyWebhook($this->push($body, null)));

        [$update] = $this->fincart()->parseWebhook($this->push($body, 'hook-secret'));

        $this->assertSame(['ARX123456001', 'processing:out for delivery', TrackingStatus::OutForDelivery, 'Customer requested a delay'], [$update->trackingNumber, $update->carrierStatus, $update->status, $update->note]);
        $this->assertSame('67387ce18aa2230090e00001:processing:out for delivery:1738336796675', $update->eventKey);
        $this->assertSame(1738336796675, $update->occurredAt?->getTimestampMs());
    }

    private function fincart(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::Fincart);
    }

    /** @param  array<string, mixed>  $body */
    private function push(array $body, ?string $token): IncomingRequest
    {
        $server = ['CONTENT_TYPE' => 'application/json'] + ($token !== null ? ['HTTP_AUTHORIZATION' => $token] : []);

        return IncomingRequest::create('/couriers/webhooks/fincart', 'POST', [], [], [], $server, json_encode($body));
    }

    /** GET /merchant/config/gov and GET /merchant/locations, shaped as the docs show them. */
    private function fakeLookups(): void
    {
        Http::fake([
            self::API.'/merchant/config/gov' => Http::response(['status' => 'success', 'msg' => 'Govs lookups', 'body' => ['governorates' => [
                ['name' => 'Giza', 'name_ar' => 'الجيزة', 'areas' => [['name_en' => 'Dokki - Dokki', 'name_ar' => 'الدقي - الدقي', 'label_en' => 'Dokki', 'label_ar' => 'الدقي', 'label' => 'Dokki']]],
                ['name' => 'Cairo', 'name_ar' => 'القاهرة', 'areas' => [
                    ['name_en' => '15 May - 15-May', 'name_ar' => '١٥ مايو - ١٥ مايو', 'label_en' => '15 May', 'label_ar' => '١٥ مايو', 'label' => '15 May'],
                    ['name_en' => 'Abdeen - Abdeen', 'name_ar' => 'عابدين - عابدين', 'label_en' => 'Abdeen', 'label_ar' => 'عابدين', 'label' => 'Abdeen'],
                    ['name_en' => 'Abdeen - Bab ElLouq', 'name_ar' => 'عابدين - باب اللوق', 'label_en' => 'Abdeen - Bab ElLouq', 'label_ar' => 'عابدين - باب اللوق', 'label' => 'Abdeen - Bab ElLouq'],
                ]],
            ]]]),
            self::API.'/merchant/locations' => Http::response(['status' => 'success', 'msg' => 'Get merchant pickup locations', 'body' => [
                ['country' => 'EG', '_id' => '671f5a8c167f3e3eaec00009', 'name' => 'Second', 'is_default' => false, 'contacts' => []],
                ['country' => 'EG', '_id' => '671f5a8c167f3e3eaec00001', 'name' => 'Default Location', 'city' => 'Cairo', 'area' => 'Abdeen - Abdeen', 'address_line' => 'Address', 'landmark' => '', 'is_default' => true,
                    'contacts' => [['name' => 'Contact Person Name', 'phone' => '0112XXXXXXX', 'is_default' => true]]],
            ]]),
        ]);
    }

    private function request(?string $locality = null): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla', receiverPhone: '+201000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: null, floor: null, apartment: null, area: null, city: 'Cairo', governorate: 'cairo',
            latitude: null, longitude: null, description: '2 × Vase', pieces: 2,
            cashOnDelivery: Money::of(47500, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: true,
            waybillNote: 'FRAGILE - GLASS', locality: $locality, weightGrams: 1500,
        );
    }
}
