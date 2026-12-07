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
use SimpleXMLElement;

/**
 * Naqel's SOAP service as the adapter speaks it: the envelopes its .asmx samples show (CreateWaybillAlt,
 * GetWaybillSticker, TraceByWaybillNo, CancelWaybill), ClientInfo in the body, its HasError / IsCanceled
 * answers and SOAP faults back to the admin.
 */
class NaqelProviderTest extends TestCase
{
    private const API = 'https://naqel.test/NaqelAPIServices/NaqelAPI/9.0/XMLShippingService.asmx';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.naqel.sandbox.base_url' => self::API,
            'couriers-eg.carriers.naqel.sandbox.client_id' => '9022477',
            'couriers-eg.carriers.naqel.sandbox.password' => 'naqel-secret',
            'couriers-eg.carriers.naqel.sandbox.api_version' => '9.0',
            'couriers-eg.carriers.naqel.sandbox.load_type_id' => '34',
            'couriers-eg.carriers.naqel.sandbox.sender_country_code' => 'EG',
            'couriers-eg.carriers.naqel.sandbox.sender_city_code' => 'CAI',
            'couriers-eg.carriers.naqel.sandbox.default_weight' => '1',
            'couriers-eg.sender' => ['name' => 'Home Hub', 'phone' => '01111111111', 'address' => '5 Abbas El Akkad', 'area' => 'Nasr City', 'city' => 'Cairo', 'governorate' => 'cairo'],
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_booking_posts_create_waybill_alt_with_cash_names_and_the_note(): void
    {
        Http::fake([self::API => Http::response($this->envelope('<CreateWaybillAltResponse xmlns="http://tempuri.org/"><CreateWaybillAltResult><HasError>false</HasError><WaybillNo>310052714</WaybillNo><BookingRefNo /><Key>8812</Key><Message /><TrackingUrl>https://naqel.test/t/310052714</TrackingUrl></CreateWaybillAltResult></CreateWaybillAltResponse>'), 200, ['Content-Type' => 'text/xml; charset=utf-8'])]);

        $booked = $this->naqel()->createShipment($this->request());

        $this->assertSame(['8812', '310052714'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSent(function (Request $r) {
            $d = $this->body($r)->CreateWaybillAlt->_ManifestShipmentDetailsAlt;

            return $r->url() === self::API
                && $r->hasHeader('SOAPAction', '"http://tempuri.org/CreateWaybillAlt"')
                && str_starts_with($r->header('Content-Type')[0], 'text/xml')
                && (string) $d->ClientInfo->ClientID === '9022477'
                && (string) $d->ClientInfo->Password === 'naqel-secret'
                && (string) $d->ClientInfo->ClientAddress->CityCode === 'CAI'
                && (string) $d->ConsigneeInfoAlt->CountryName === 'Egypt'
                && (string) $d->ConsigneeInfoAlt->ProvinceName === 'Damietta'
                && (string) $d->ConsigneeInfoAlt->CityName === 'الزرقا'
                && (string) $d->ConsigneeInfoAlt->PhoneNumber === '01000000000'
                && (string) $d->BillingType === '5'
                && (string) $d->CODCharge === '475'
                && (string) $d->Weight === '1.5'
                && (string) $d->PicesCount === '2'
                && (string) $d->LoadTypeID === '34'
                && (string) $d->DeclareValue === '0'
                && (string) $d->InsuredValue === '400'
                && (string) $d->RefNo === 'ORD-1-1'
                && str_starts_with((string) $d->DeliveryInstruction, 'FRAGILE - GLASS');
        });
    }

    public function test_a_prepaid_booking_is_billing_type_one_with_no_cash(): void
    {
        Http::fake([self::API => Http::response($this->envelope('<CreateWaybillAltResponse xmlns="http://tempuri.org/"><CreateWaybillAltResult><HasError>false</HasError><WaybillNo>310052715</WaybillNo><Key>0</Key></CreateWaybillAltResult></CreateWaybillAltResponse>'))]);

        $booked = $this->naqel()->createShipment($this->request(cod: 0));

        $this->assertSame([null, '310052715'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSent(fn (Request $r) => (string) $this->body($r)->CreateWaybillAlt->_ManifestShipmentDetailsAlt->BillingType === '1'
            && (string) $this->body($r)->CreateWaybillAlt->_ManifestShipmentDetailsAlt->CODCharge === '0');
    }

    public function test_naqels_has_error_message_reaches_the_admin_and_is_not_retried(): void
    {
        Http::fake([self::API => Http::response($this->envelope('<CreateWaybillAltResponse xmlns="http://tempuri.org/"><CreateWaybillAltResult><HasError>true</HasError><WaybillNo>0</WaybillNo><Key>0</Key><Message>City name is not mapped</Message></CreateWaybillAltResult></CreateWaybillAltResponse>'))]);

        try {
            $this->naqel()->createShipment($this->request());
            $this->fail('HasError must refuse the booking.');
        } catch (CarrierException $e) {
            $this->assertFalse($e->transient);
            $this->assertStringContainsString('City name is not mapped', $e->getMessage());
        }
    }

    public function test_a_4xx_soap_fault_is_a_refusal_with_its_faultstring(): void
    {
        Http::fake([self::API => Http::response($this->envelope('<soap:Fault><faultcode>soap:Client</faultcode><faultstring>Server did not recognize the value of HTTP Header SOAPAction.</faultstring></soap:Fault>'), 400)]);

        $this->expectExceptionMessage('Server did not recognize the value of HTTP Header SOAPAction.');

        $this->naqel()->cancel('310052714', null);
    }

    public function test_the_label_is_the_decoded_sticker_pdf(): void
    {
        Http::fake([self::API => Http::response($this->envelope('<GetWaybillStickerResponse xmlns="http://tempuri.org/"><GetWaybillStickerResult>'.base64_encode('%PDF-1.4 sticker').'</GetWaybillStickerResult></GetWaybillStickerResponse>'))]);

        $label = $this->naqel()->getLabel('310052714', '8812');

        $this->assertSame('%PDF-1.4 sticker', $label->contents);
        Http::assertSent(fn (Request $r) => $r->hasHeader('SOAPAction', '"http://tempuri.org/GetWaybillSticker"')
            && (string) $this->body($r)->GetWaybillSticker->WaybillNo === '310052714'
            && (string) $this->body($r)->GetWaybillSticker->StickerSize === 'FourMSixthInches');
    }

    public function test_tracking_reads_the_latest_event_and_keeps_its_unpublished_code_as_unknown(): void
    {
        Http::fake([self::API => Http::response($this->envelope('<TraceByWaybillNoResponse xmlns="http://tempuri.org/"><TraceByWaybillNoResult>'
            .'<Tracking><StationCode>CAI</StationCode><Date>2026-12-06T10:00:00</Date><ActivityCode>0</ActivityCode><Activity>Shipment picked up</Activity><WaybillNo>310052714</WaybillNo><HasError>false</HasError><EventCode>1</EventCode></Tracking>'
            .'<Tracking><StationCode>CAI</StationCode><Date>2026-12-07T09:30:00</Date><ActivityCode>0</ActivityCode><Activity>Out for delivery</Activity><WaybillNo>310052714</WaybillNo><HasError>false</HasError><EventCode>44</EventCode></Tracking>'
            .'</TraceByWaybillNoResult></TraceByWaybillNoResponse>'))]);

        $update = $this->naqel()->track('310052714', null);

        $this->assertSame(['44', TrackingStatus::Unknown, 'Out for delivery'], [$update->carrierStatus, $update->status, $update->note]);
        $this->assertSame('2026-12-07 09:30', $update->occurredAt?->format('Y-m-d H:i'));
        Http::assertSent(fn (Request $r) => (string) $this->body($r)->TraceByWaybillNo->WaybillNo === '310052714');
    }

    public function test_cancelling_posts_cancel_waybill_and_a_refusal_carries_naqels_reason(): void
    {
        Http::fake(fn (Request $r) => Http::response($this->envelope((string) $this->body($r)->CancelWaybill->WaybillNo === '1'
            ? '<CancelWaybillResponse xmlns="http://tempuri.org/"><CancelWaybillResult><IsCanceled>true</IsCanceled><Message /></CancelWaybillResult></CancelWaybillResponse>'
            : '<CancelWaybillResponse xmlns="http://tempuri.org/"><CancelWaybillResult><IsCanceled>false</IsCanceled><Message>Shipment already picked up</Message></CancelWaybillResult></CancelWaybillResponse>')));

        $this->naqel()->cancel('1', null);

        Http::assertSent(fn (Request $r) => $r->hasHeader('SOAPAction', '"http://tempuri.org/CancelWaybill"')
            && (string) $this->body($r)->CancelWaybill->CancelReason !== '');
        $this->expectExceptionMessage('Shipment already picked up');
        $this->naqel()->cancel('2', null);
    }

    public function test_naqel_documents_no_webhook(): void
    {
        $request = \Illuminate\Http\Request::create('/webhook', 'POST', ['WaybillNo' => 1]);

        $this->assertFalse($this->naqel()->verifyWebhook($request));
        $this->assertSame([], $this->naqel()->parseWebhook($request));
    }

    private function naqel(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::Naqel);
    }

    private function envelope(string $body): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema"><soap:Body>'.$body.'</soap:Body></soap:Envelope>';
    }

    /** The request's soap:Body, its children in Naqel's namespace. */
    private function body(Request $request): SimpleXMLElement
    {
        return (new SimpleXMLElement($request->body()))->children('http://schemas.xmlsoap.org/soap/envelope/')->Body->children('http://tempuri.org/');
    }

    private function request(int $cod = 47500): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'Layla', receiverPhone: '01000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: null, floor: null, apartment: null, area: null, city: 'Damietta', governorate: 'damietta',
            latitude: null, longitude: null, description: '2 × Vase', pieces: 2,
            cashOnDelivery: Money::of($cod, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: true,
            waybillNote: 'FRAGILE - GLASS', locality: 'الزرقا', weightGrams: 1500,
        );
    }
}
