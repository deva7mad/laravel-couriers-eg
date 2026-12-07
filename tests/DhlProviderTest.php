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
 * DHL Express's MyDHL API as the adapter speaks it: a domestic Egyptian booking under Basic auth with the shipper
 * account, cash and insurance as value-added services, the label kept from the booking (else get-image), the
 * latest tracking event mapped, DHL's `detail` back to the admin, no cancel and no webhook.
 */
class DhlProviderTest extends TestCase
{
    private const API = 'https://dhl.test/mydhlapi/test';

    /** A tiny PDF, as base64 in `documents[].content`. */
    private const PDF = '%PDF-1.4 label';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.dhl.sandbox.base_url' => self::API,
            'couriers-eg.carriers.dhl.sandbox.username' => 'dhl-user',
            'couriers-eg.carriers.dhl.sandbox.password' => 'dhl-pass',
            'couriers-eg.carriers.dhl.sandbox.account_number' => '123456789',
            'couriers-eg.sender' => ['name' => 'Home Hub', 'phone' => '+201111111111', 'address' => '5 Tahrir Sq', 'area' => 'Downtown', 'city' => 'Cairo', 'governorate' => 'cairo'],
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_booking_sends_a_domestic_egyptian_shipment_and_keeps_the_label(): void
    {
        // shaped like the spec's domesticDocShipmentResponse
        Http::fake([self::API.'/shipments' => Http::response([
            'shipmentTrackingNumber' => '5374534546',
            'trackingUrl' => 'https://expressapi.dhl.com/mydhlapi/shipments/5374534546/tracking',
            'packages' => [['referenceNumber' => 1, 'trackingNumber' => 'JD014600004617230779']],
            'documents' => [['imageFormat' => 'PDF', 'content' => base64_encode(self::PDF), 'typeCode' => 'label']],
        ], 201)]);

        $booked = $this->dhl()->createShipment($this->request());

        $this->assertSame([null, '5374534546'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/shipments'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('dhl-user:dhl-pass'))
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2} GMT\+02:00$/', $r['plannedShippingDateAndTime'])
            && $r['productCode'] === 'N'
            && $r['pickup'] === ['isRequested' => false]
            && $r['accounts'] === [['typeCode' => 'shipper', 'number' => '123456789']]
            && $r['customerReferences'] === [['value' => 'ORD-1-1', 'typeCode' => 'CU']]
            && $r['customerDetails']['shipperDetails']['postalAddress']['countryCode'] === 'EG'
            && $r['customerDetails']['receiverDetails']['postalAddress'] === [
                'postalCode' => '', 'cityName' => 'Damietta', 'countryCode' => 'EG', 'addressLine1' => '12 Nile St',
                'addressLine2' => '4, 2, 7', 'countyName' => 'Ezbet El Borg',
            ]
            && $r['customerDetails']['receiverDetails']['contactInformation']['phone'] === '+201000000000'
            && $r['valueAddedServices'] === [
                ['serviceCode' => 'KB', 'value' => 475.0, 'currency' => 'EGP', 'method' => 'cash'],
                ['serviceCode' => 'II', 'value' => 400.0, 'currency' => 'EGP'],
            ]
            && $r['content']['packages'] === [['weight' => 1.5]]
            && $r['content']['isCustomsDeclarable'] === false
            && $r['content']['description'] === 'FRAGILE - GLASS - 2 Vase'
            && $r['content']['unitOfMeasurement'] === 'metric');

        // the label comes from the booking, with no further call
        $this->assertSame(self::PDF, $this->dhl()->getLabel('5374534546', null)->contents);
        Http::assertSentCount(1);
    }

    public function test_a_prepaid_uninsured_order_sends_no_value_added_services_and_arabic_is_transliterated(): void
    {
        Http::fake([self::API.'/shipments' => Http::response(['shipmentTrackingNumber' => '1', 'documents' => []], 201)]);

        $this->dhl()->createShipment($this->request(cod: 0, insure: false, description: 'مزهرية', note: ''));

        Http::assertSent(fn (Request $r) => ! isset($r['valueAddedServices']) && $r['content']['description'] === 'mzhry');
    }

    public function test_without_a_kept_label_the_waybill_document_comes_from_get_image(): void
    {
        Http::fake([self::API.'/shipments/9356579890/get-image*' => Http::response(['documents' => [
            ['shipmentTrackingNumber' => '9356579890', 'typeCode' => 'waybill', 'encodingFormat' => 'PDF', 'content' => base64_encode(self::PDF)],
        ]])]);

        $label = $this->dhl()->getLabel('9356579890', null);

        $this->assertSame([self::PDF, 'application/pdf'], [$label->contents, $label->mimeType]);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r['shipperAccountNumber'] === '123456789'
            && $r['typeCode'] === 'waybill'
            && $r['pickupYearAndMonth'] === now('Africa/Cairo')->format('Y-m')
            && $r['encodingFormat'] === 'pdf');
    }

    public function test_tracking_reads_the_latest_event(): void
    {
        // shaped like the spec's tracking example
        Http::fake([self::API.'/shipments/9356579890/tracking*' => Http::response(['shipments' => [[
            'shipmentTrackingNumber' => '9356579890',
            'status' => 'Success',
            'events' => [
                ['date' => '2026-12-06', 'time' => '13:56:21', 'typeCode' => 'PU', 'description' => 'Shipment picked up'],
                ['date' => '2026-12-07', 'time' => '10:50:14', 'typeCode' => 'WC', 'description' => 'Shipment is out with courier for delivery'],
            ],
        ]]])]);

        $update = $this->dhl()->track('9356579890', null);

        $this->assertSame(['WC', TrackingStatus::OutForDelivery], [$update->carrierStatus, $update->status]);
        $this->assertSame('2026-12-07 10:50:14', $update->occurredAt?->format('Y-m-d H:i:s'));
        $this->assertSame('9356579890:WC:2026-12-07:10:50:14', $update->eventKey);
        $this->assertSame(TrackingStatus::Delivered, $this->dhl()::mapStatus('OK'));
        $this->assertSame(TrackingStatus::Unknown, $this->dhl()::mapStatus('ZZ'));
    }

    public function test_dhls_detail_reaches_the_admin_and_is_not_retried(): void
    {
        Http::fake([self::API.'/shipments' => Http::response([
            'instance' => '/expressapi/shipments',
            'detail' => "7008: The requested Special Service Code #/valueAddedServices/0/serviceCode 'KB' is not available between this origin and destination.",
            'title' => 'Bad request', 'message' => 'Bad request', 'status' => '400',
        ], 400)]);

        try {
            $this->dhl()->createShipment($this->request());
            $this->fail('A 400 must be refused.');
        } catch (CarrierException $e) {
            $this->assertSame([false, 'carrier_refused'], [$e->transient, $e->errorCode]);
            $this->assertStringContainsString("7008: The requested Special Service Code #/valueAddedServices/0/serviceCode 'KB'", $e->getMessage());
        }
    }

    public function test_cancel_is_not_implemented_and_webhooks_are_refused(): void
    {
        $this->assertFalse($this->dhl()->verifyWebhook(IncomingRequest::create('/webhook', 'POST')));
        $this->assertSame([], $this->dhl()->parseWebhook(IncomingRequest::create('/webhook', 'POST')));

        $this->expectExceptionObject(CarrierException::notImplemented('dhl', 'cancel'));
        $this->dhl()->cancel('5374534546', null);
    }

    private function dhl(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::Dhl);
    }

    private function request(int $cod = 47500, bool $insure = true, string $description = '2 × Vase', string $note = 'FRAGILE - GLASS'): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla', receiverPhone: '+201000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: '4', floor: '2', apartment: '7', area: null, city: 'Damietta', governorate: 'damietta',
            latitude: null, longitude: null, description: $description, pieces: 2,
            cashOnDelivery: Money::of($cod, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: $insure,
            waybillNote: $note, locality: 'Ezbet El Borg', weightGrams: 1500,
        );
    }
}
