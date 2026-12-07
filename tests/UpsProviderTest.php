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
 * UPS's REST APIs as the adapter speaks them (responses shaped on UPS's OpenAPI schemas): one OAuth token for
 * every call, a shipment billed to the account and addressed in Egypt, the label from Label Recovery, the Track
 * API's status type, voiding, UPS's error message back to the admin, and no cash on delivery.
 */
class UpsProviderTest extends TestCase
{
    private const API = 'https://wwwcie.ups.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.ups.sandbox.base_url' => self::API,
            'couriers-eg.carriers.ups.sandbox.client_id' => 'ups-client',
            'couriers-eg.carriers.ups.sandbox.client_secret' => 'ups-secret',
            'couriers-eg.carriers.ups.sandbox.account_number' => 'A1B2C3',
            'couriers-eg.carriers.ups.sandbox.service_code' => '11',
            'couriers-eg.sender' => ['name' => 'Home Hub', 'phone' => '01111111111', 'address' => '5 Tahrir Sq', 'area' => 'Downtown', 'city' => 'Cairo', 'governorate' => 'cairo'],
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_booking_takes_one_token_and_ships_to_egypt_on_the_account(): void
    {
        Http::fake([
            self::API.'/security/v1/oauth/token' => Http::response(['token_type' => 'Bearer', 'access_token' => 'tok-1', 'expires_in' => '14399', 'status' => 'approved']),
            self::API.'/api/shipments/v2409/ship' => Http::response(['ShipmentResponse' => [
                'Response' => ['ResponseStatus' => ['Code' => '1', 'Description' => 'Success']],
                'ShipmentResults' => [
                    'ShipmentIdentificationNumber' => '1ZA1B2C30000000001',
                    'PackageResults' => [['TrackingNumber' => '1ZA1B2C30000000001', 'ShippingLabel' => ['ImageFormat' => ['Code' => 'GIF'], 'GraphicImage' => base64_encode('GIF89a')]]],
                ],
            ]]),
        ]);

        $booked = $this->ups()->createShipment($this->request());
        $this->ups()->createShipment($this->request());

        $this->assertSame(['1ZA1B2C30000000001', '1ZA1B2C30000000001'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/security/v1/oauth/token'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('ups-client:ups-secret'))
            && $r->hasHeader('x-merchant-id', 'A1B2C3')
            && $r['grant_type'] === 'client_credentials');
        Http::assertSent(function (Request $r) {
            if ($r->url() !== self::API.'/api/shipments/v2409/ship') {
                return false;
            }
            $shipment = $r['ShipmentRequest']['Shipment'];

            return $r->hasHeader('Authorization', 'Bearer tok-1') && $r->hasHeader('transactionSrc')
                && $shipment['Shipper']['ShipperNumber'] === 'A1B2C3'
                && $shipment['Shipper']['Address']['CountryCode'] === 'EG'
                && $shipment['ShipTo']['Address']['CountryCode'] === 'EG'
                && $shipment['ShipTo']['Address']['City'] === 'Damietta'
                && $shipment['ShipTo']['Address']['AddressLine'] === ['12 Nile St', 'Bldg 4, 2', 'El Zarqa']
                && $shipment['ShipTo']['Phone']['Number'] === '201000000000'
                && $shipment['PaymentInformation']['ShipmentCharge'][0] === ['Type' => '01', 'BillShipper' => ['AccountNumber' => 'A1B2C3']]
                && $shipment['Service']['Code'] === '11'
                && $shipment['ReferenceNumber'][0]['Value'] === 'ORD-1-1'
                && str_starts_with($shipment['Description'], 'FRAGILE - GLASS')
                && $shipment['Package'][0]['PackageWeight'] === ['UnitOfMeasurement' => ['Code' => 'KGS'], 'Weight' => '1.5']
                && $shipment['Package'][0]['PackageServiceOptions']['DeclaredValue'] === ['CurrencyCode' => 'EGP', 'MonetaryValue' => '400.00']
                && ! isset($shipment['ShipmentServiceOptions']);
        });
    }

    public function test_a_parcel_with_cash_to_collect_is_refused_without_calling_ups(): void
    {
        try {
            $this->ups()->createShipment($this->request(cash: 47500));
            $this->fail('UPS documents no COD from Egypt.');
        } catch (CarrierException $e) {
            $this->assertSame([false, 'carrier_refused'], [$e->transient, $e->errorCode]);
        }

        Http::assertNothingSent();
    }

    public function test_ups_error_message_reaches_the_admin(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/api/shipments/v2409/ship' => Http::response(['response' => ['errors' => [['code' => '120802', 'message' => 'Address Validation Error on ShipTo address']]]], 400)]);

        $this->expectExceptionMessage('ups create: Address Validation Error on ShipTo address');

        $this->ups()->createShipment($this->request());
    }

    public function test_the_label_comes_from_label_recovery_as_a_pdf(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/api/labels/v1/recovery' => Http::response(['LabelRecoveryResponse' => [
            'Response' => ['ResponseStatus' => ['Code' => '1', 'Description' => 'Success']],
            'ShipmentIdentificationNumber' => '1ZA1B2C30000000001',
            'LabelResults' => [['TrackingNumber' => '1ZA1B2C30000000001', 'LabelImage' => ['LabelImageFormat' => ['Code' => 'PDF'], 'GraphicImage' => base64_encode('%PDF-1.4 label')]]],
        ]])]);

        $label = $this->ups()->getLabel('1ZA1B2C30000000001', '1ZA1B2C30000000001');

        $this->assertSame(['%PDF-1.4 label', 'application/pdf'], [$label->contents, $label->mimeType]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/labels/v1/recovery')
            && $r['LabelRecoveryRequest']['TrackingNumber'] === '1ZA1B2C30000000001'
            && $r['LabelRecoveryRequest']['LabelSpecification']['LabelImageFormat']['Code'] === 'PDF');
    }

    public function test_tracking_maps_the_current_status_type(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/api/track/v1/details/*' => Http::response(['trackResponse' => ['shipment' => [['inquiryNumber' => '1ZA1B2C30000000001', 'package' => [[
            'trackingNumber' => '1ZA1B2C30000000001',
            'currentStatus' => ['type' => 'D', 'code' => 'FS', 'description' => 'Delivered', 'statusCode' => '011'],
            'activity' => [['date' => '20261207', 'time' => '141500', 'gmtDate' => '20261207', 'gmtTime' => '121500', 'status' => ['type' => 'D', 'code' => 'FS', 'description' => 'Delivered']]],
        ]]]]]])]);

        $update = $this->ups()->track('1ZA1B2C30000000001', null);

        $this->assertSame(['D', TrackingStatus::Delivered, 'Delivered'], [$update->carrierStatus, $update->status, $update->note]);
        $this->assertSame('2026-12-07 12:15:00', $update->occurredAt?->format('Y-m-d H:i:s'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/track/v1/details/1ZA1B2C30000000001') && $r->hasHeader('transId'));
        $this->assertSame(TrackingStatus::DeliveryFailed, $this->ups()::mapStatus('X'));
        $this->assertSame(TrackingStatus::Unknown, $this->ups()::mapStatus('P'));
    }

    public function test_cancelling_voids_the_shipment_and_a_refusal_carries_ups_reason(): void
    {
        $this->fakeToken();
        Http::fake([
            self::API.'/api/shipments/v2409/void/cancel/1ZA1B2C30000000001' => Http::response(['VoidShipmentResponse' => [
                'Response' => ['ResponseStatus' => ['Code' => '1', 'Description' => 'Success']],
                'SummaryResult' => ['Status' => ['Code' => '1', 'Description' => 'Voided']],
            ]]),
            self::API.'/api/shipments/v2409/void/cancel/1ZA1B2C30000000002' => Http::response(['response' => ['errors' => [['code' => '190117', 'message' => 'The shipment has already been picked up']]]], 400),
        ]);

        $this->ups()->cancel('1ZA1B2C30000000001', '1ZA1B2C30000000001');

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/void/cancel/1ZA1B2C30000000001'));
        $this->expectExceptionMessage('already been picked up');
        $this->ups()->cancel('1ZA1B2C30000000002', null);
    }

    public function test_a_rejected_token_is_forgotten_so_the_next_call_asks_again(): void
    {
        Http::fake([
            self::API.'/security/v1/oauth/token' => Http::sequence()
                ->push(['access_token' => 'tok-old', 'expires_in' => '14399'])
                ->push(['access_token' => 'tok-new', 'expires_in' => '14399']),
            self::API.'/api/track/v1/details/*' => Http::sequence()
                ->push(['response' => ['errors' => [['code' => '250002', 'message' => 'Invalid Authentication Information']]]], 401)
                ->push(['trackResponse' => ['shipment' => [['package' => [['currentStatus' => ['type' => 'I', 'description' => 'On the Way']]]]]]]),
        ]);

        try {
            $this->ups()->track('1ZA1B2C30000000001', null);
            $this->fail('A 401 is a refusal.');
        } catch (CarrierException $e) {
            $this->assertStringContainsString('Invalid Authentication Information', $e->getMessage());
        }

        $this->assertSame(TrackingStatus::InTransit, $this->ups()->track('1ZA1B2C30000000001', null)->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/details/') && $r->hasHeader('Authorization', 'Bearer tok-new'));
    }

    public function test_webhooks_are_refused_until_track_alert_can_be_verified(): void
    {
        $request = IncomingRequest::create('/couriers/ups', 'POST', ['trackingNumber' => '1ZA1B2C30000000001', 'activityStatus' => ['type' => 'D']]);

        $this->assertFalse($this->ups()->verifyWebhook($request));
        $this->assertSame([], $this->ups()->parseWebhook($request));
    }

    private function ups(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::Ups);
    }

    private function fakeToken(): void
    {
        Http::fake([self::API.'/security/v1/oauth/token' => Http::response(['token_type' => 'Bearer', 'access_token' => 'tok-1', 'expires_in' => '14399'])]);
    }

    private function request(int $cash = 0): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla', receiverPhone: '+201000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: 'Bldg 4', floor: '2', apartment: null, area: null, city: 'Damietta', governorate: 'damietta',
            latitude: null, longitude: null, description: '2 × Vase', pieces: 2,
            cashOnDelivery: Money::of($cash, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: true,
            waybillNote: 'FRAGILE - GLASS', locality: 'El Zarqa', weightGrams: 1500,
        );
    }
}
