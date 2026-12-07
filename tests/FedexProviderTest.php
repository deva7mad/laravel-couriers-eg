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
 * FedEx's REST APIs as the adapter speaks them: one OAuth token reused, a Ship API booking to EG with the cash
 * to collect and a label URL back, tracking by `latestStatusDetail.code`, cancelling, FedEx's error message back
 * to the admin, and the signed Advanced Integrated Visibility push. Bodies follow the portal's own examples.
 */
class FedexProviderTest extends TestCase
{
    private const API = 'https://fedex.test';

    private const SECRET = 'a-security-token-of-26-chars-or-more';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.sender' => ['name' => 'Home Hub', 'phone' => '01111111111', 'address' => '5 Tahrir St', 'area' => 'Downtown', 'city' => 'Cairo', 'governorate' => 'cairo'],
            'couriers-eg.carriers.fedex.sandbox' => [
                'base_url' => self::API,
                'client_id' => 'fedex-key',
                'client_secret' => 'fedex-secret',
                'account_number' => '740561073',
                'service_type' => 'STANDARD_OVERNIGHT',
                'webhook_secret' => self::SECRET,
            ],
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_booking_sends_the_parcel_to_egypt_with_the_cash_to_collect_and_returns_the_label_url(): void
    {
        Http::fake([
            self::API.'/oauth/token' => Http::response(['access_token' => 'tok-1', 'token_type' => 'bearer', 'expires_in' => 3600, 'scope' => 'CXS']),
            self::API.'/ship/v1/shipments' => Http::response(['transactionId' => '624deea6', 'output' => ['transactionShipments' => [[
                'serviceType' => 'STANDARD_OVERNIGHT',
                'masterTrackingNumber' => '794953535000',
                'pieceResponses' => [['trackingNumber' => '794953535000', 'packageDocuments' => [['contentType' => 'LABEL', 'docType' => 'PDF', 'url' => 'https://fedex.test/document/v2/document/retrieve/SH,794953535000_SHIPPING_P/isLabel=true&autoPrint=false']]]],
            ]]]]),
        ]);

        $booked = $this->fedex()->createShipment($this->request());
        $this->fedex()->createShipment($this->request());

        $this->assertSame([null, '794953535000'], [$booked->externalId, $booked->trackingNumber]);
        $this->assertStringContainsString('SH,794953535000_SHIPPING_P', (string) $booked->labelUrl);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/oauth/token'
            && $r['grant_type'] === 'client_credentials' && $r['client_id'] === 'fedex-key' && $r['client_secret'] === 'fedex-secret');
        Http::assertSent(function (Request $r) {
            if ($r->url() !== self::API.'/ship/v1/shipments') {
                return false;
            }
            $shipment = $r['requestedShipment'];
            $package = $shipment['requestedPackageLineItems'][0];

            return $r->hasHeader('Authorization', 'Bearer tok-1')
                && $r['labelResponseOptions'] === 'URL_ONLY'
                && $r['accountNumber'] === ['value' => '740561073']
                && $shipment['serviceType'] === 'STANDARD_OVERNIGHT'
                && $shipment['shippingChargesPayment'] === ['paymentType' => 'SENDER']
                && $shipment['recipients'][0]['address']['countryCode'] === 'EG'
                && $shipment['recipients'][0]['address']['city'] === 'Nasr City'
                && $shipment['recipients'][0]['address']['streetLines'] === ['12 Nile St', 'Bldg 4, Floor 2, Apt 7']
                && $shipment['shipper']['address']['streetLines'] === ['5 Tahrir St', 'Downtown']
                && $shipment['shipmentSpecialServices']['specialServiceTypes'] === ['COD']
                && $shipment['shipmentSpecialServices']['shipmentCODDetail']['codCollectionAmount'] === ['amount' => 475.0, 'currency' => 'EGP']
                && $package['weight'] === ['units' => 'KG', 'value' => 1.5]
                && $package['declaredValue'] === ['amount' => 400.0, 'currency' => 'EGP']
                && $package['customerReferences'] === [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => 'ORD-1-1']]
                && str_starts_with($package['itemDescription'], 'FRAGILE')
                && mb_strlen($package['itemDescription']) <= 50;
        });
    }

    public function test_a_prepaid_parcel_goes_without_the_cod_service(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/ship/v1/shipments' => Http::response(['output' => ['transactionShipments' => [['masterTrackingNumber' => '794953535001']]]])]);

        $this->fedex()->createShipment($this->request(cash: 0));

        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/ship/v1/shipments' && ! isset($r['requestedShipment']['shipmentSpecialServices']));
    }

    public function test_fedexs_error_message_reaches_the_admin_and_is_not_retried(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/ship/v1/shipments' => Http::response(['transactionId' => 'bc95c0e4', 'errors' => [[
            'code' => 'ACCOUNT.NUMBER.MISMATCH', 'message' => 'When payment Type is SENDER, ShippingChargesPayment Payor AccountNumber should match the shipper account number.',
        ]]], 400)]);

        try {
            $this->fedex()->createShipment($this->request());
            $this->fail('A 400 from FedEx must be refused.');
        } catch (CarrierException $e) {
            $this->assertSame([false, 'carrier_refused'], [$e->transient, $e->errorCode]);
            $this->assertStringContainsString('ShippingChargesPayment Payor AccountNumber', $e->getMessage());
        }
    }

    public function test_tracking_maps_the_latest_status_code(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/track/v1/trackingnumbers' => Http::response(['output' => ['completeTrackResults' => [[
            'trackingNumber' => '794953535000',
            'trackResults' => [['latestStatusDetail' => ['code' => 'OD', 'derivedCode' => 'OD', 'statusByLocale' => 'On FedEx vehicle for delivery', 'description' => 'On FedEx vehicle for delivery']]],
        ]]]])]);

        $update = $this->fedex()->track('794953535000', null);

        $this->assertSame(['OD', TrackingStatus::OutForDelivery], [$update->carrierStatus, $update->status]);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/track/v1/trackingnumbers'
            && $r['trackingInfo'] === [['trackingNumberInfo' => ['trackingNumber' => '794953535000']]]);
    }

    public function test_a_tracking_number_fedex_does_not_know_is_refused_with_its_message(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/track/v1/trackingnumbers' => Http::response(['output' => ['completeTrackResults' => [[
            'trackingNumber' => '123', 'trackResults' => [['trackingNumberInfo' => ['trackingNumber' => '123'], 'error' => ['code' => 'TRACKING.TRACKINGNUMBER.NOTFOUND', 'message' => 'Tracking number cannot be found. Please correct the tracking number and try again.']]],
        ]]]])]);

        $this->expectExceptionMessage('Tracking number cannot be found');

        $this->fedex()->track('123', null);
    }

    public function test_cancelling_puts_the_whole_shipment_and_a_refusal_carries_fedexs_message(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/ship/v1/shipments/cancel' => Http::sequence()
            ->push(['transactionId' => '624deea6', 'output' => ['cancelledShipment' => true, 'cancelledHistory' => true, 'message' => 'Shipment is successfully cancelled']])
            ->push(['transactionId' => '624deea6', 'output' => ['cancelledShipment' => false, 'message' => 'Shipment already picked up']])]);

        $this->fedex()->cancel('794953535000', null);

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::API.'/ship/v1/shipments/cancel'
            && $r['trackingNumber'] === '794953535000' && $r['accountNumber'] === ['value' => '740561073'] && $r['deletionControl'] === 'DELETE_ALL_PACKAGES');
        $this->expectExceptionMessage('Shipment already picked up');
        $this->fedex()->cancel('794953535000', null);
    }

    public function test_a_label_is_not_fetched_again_after_booking(): void
    {
        $this->expectExceptionMessage('getLabel is not implemented');

        $this->fedex()->getLabel('794953535000', null);
    }

    public function test_a_signed_push_is_accepted_and_parsed_and_a_bad_signature_is_refused(): void
    {
        $body = json_encode(['scanEvent' => [
            'eventCreateTime' => '2026-11-11T09:51:43-05:00', 'eventCode' => 'DL', 'eventDescription' => 'Delivered',
            'eventReasonCode' => '014', 'eventReasonDescription' => 'Signature Service not requested.',
        ], 'trackResult' => ['movement' => ['code' => 'DL', 'description' => 'Delivered'], 'trackingInfo' => ['currentTrackingInfo' => ['trackingNumber' => '123456789123']]]]);
        $signed = $this->push($body, base64_encode(hash_hmac('sha256', $body, self::SECRET, true)));

        $this->assertTrue($this->fedex()->verifyWebhook($signed));
        $this->assertTrue($this->fedex()->verifyWebhook($this->push($body, hash_hmac('sha256', $body, self::SECRET))));
        $this->assertFalse($this->fedex()->verifyWebhook($this->push($body, base64_encode(hash_hmac('sha256', $body, 'another-token', true)))));
        $this->assertFalse($this->fedex()->verifyWebhook($this->push($body, null)));

        [$update] = $this->fedex()->parseWebhook($signed);
        $this->assertSame(['123456789123', 'DL', TrackingStatus::Delivered], [$update->trackingNumber, $update->carrierStatus, $update->status]);
        $this->assertSame('123456789123:DL:2026-11-11T09:51:43-05:00', $update->eventKey);
        $this->assertSame('2026-11-11T14:51:43+00:00', $update->occurredAt?->utc()->toIso8601String());
    }

    private function fedex(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::Fedex);
    }

    private function fakeToken(): void
    {
        Http::fake([self::API.'/oauth/token' => Http::response(['access_token' => 'tok-1', 'token_type' => 'bearer', 'expires_in' => 3600, 'scope' => 'CXS'])]);
    }

    private function push(string $body, ?string $signature): IncomingRequest
    {
        $request = IncomingRequest::create('/couriers/webhooks/fedex', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        if ($signature !== null) {
            $request->headers->set('fdx-signature', $signature);
        }

        return $request;
    }

    private function request(int $cash = 47500): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla Hassan', receiverPhone: '01000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: '4', floor: '2', apartment: '7', area: null, city: 'Cairo', governorate: 'cairo',
            latitude: null, longitude: null, description: '2 × Vase', pieces: 2,
            cashOnDelivery: Money::of($cash, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: true,
            waybillNote: 'FRAGILE - GLASS', locality: 'Nasr City', weightGrams: 1500,
        );
    }
}
