<?php

namespace Deva7mad\LaravelCouriersEg\Tests;

use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Carriers\ImileProvider;
use Deva7mad\LaravelCouriersEg\Contracts\ShippingProvider;
use Deva7mad\LaravelCouriersEg\Data\ShipmentRequest;
use Deva7mad\LaravelCouriersEg\Enums\Carrier;
use Deva7mad\LaravelCouriersEg\Enums\TrackingStatus;
use Deva7mad\LaravelCouriersEg\Exceptions\CarrierException;
use Deva7mad\LaravelCouriersEg\Money;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * iMile's open platform as the adapter speaks it: the signature exactly as the Signature rules page works
 * it out, a signed token asked for once, then every call signed with it; the order, the AWB label, the
 * track, the cancel, and iMile's own refusal codes (HTTP 200 with a non-"200" `code`) back to the admin.
 * Response bodies are shaped like the portal's examples.
 */
class ImileProviderTest extends TestCase
{
    private const API = 'https://uat-openapi.52imile.cn';

    private const SECRET = 'imile-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'couriers-eg.carriers.imile.sandbox.base_url' => self::API,
            'couriers-eg.carriers.imile.sandbox.customer_id' => 'C2102192601',
            'couriers-eg.carriers.imile.sandbox.secret_key' => self::SECRET,
            'couriers-eg.carriers.imile.sandbox.logistics_product_code' => 'LP21017503',
            'couriers-eg.carriers.imile.sandbox.default_volume' => '6000',
            'couriers-eg.sender' => ['name' => 'Home Hub', 'phone' => '01111111111', 'address' => '5 Tahrir Sq', 'area' => 'Downtown', 'city' => 'Cairo', 'governorate' => 'cairo'],
        ]);
        Http::preventStrayRequests();
    }

    public function test_the_signature_matches_the_worked_example_in_imiles_signature_rules(): void
    {
        $common = [
            'customerId' => 'C21018141', 'signMethod' => 'MD5', 'format' => 'json', 'version' => '1.0.0',
            'timeZone' => '+8', 'timestamp' => '1655438036695', 'accessToken' => '9d269815-e928-41a0-8653-608ff0d9ee6c',
        ];

        $sign = ImileProvider::signature($common, '{"orderType":"1","orderNo":"6082824250179","language":"2"}', 'MIICdwIBADANBgkqhkiG9w0BAQEFAASCAmEwggJdAgEAAoGBAMfSz+7WGuw8nwu9');

        $this->assertSame('45858AABA92082D9AF784E05EBE6368C', $sign);
    }

    public function test_a_booking_asks_for_a_token_once_and_signs_the_order_it_sends(): void
    {
        Http::fake([
            self::API.'/auth/accessToken/grant' => Http::response(['code' => '200', 'message' => 'success', 'traceId' => 't1', 'timeZone' => '+4', 'data' => ['accessToken' => 'tok-1', 'expiresIn' => 7200]]),
            self::API.'/client/order/v2/createOrder' => Http::response(['code' => '200', 'message' => 'success', 'traceId' => 't2', 'data' => ['expressNo' => '6081624415713', 'imileAwb' => base64_encode('%PDF-1.5'), 'isValuables' => 0, 'subWaybillNo' => []], 'timeZone' => 'GMT+8']),
        ]);

        $booked = $this->imile()->createShipment($this->request());
        $this->imile()->createShipment($this->request());

        $this->assertSame(['ORD-1-1', '6081624415713'], [$booked->externalId, $booked->trackingNumber]);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/auth/accessToken/grant'
            && ! isset($r['accessToken']) && $r['param'] === ['grantType' => 'clientCredential'] && $this->signedCorrectly($r));
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/client/order/v2/createOrder'
            && $r['accessToken'] === 'tok-1' && $r['customerId'] === 'C2102192601' && $r['signMethod'] === 'MD5'
            && $this->signedCorrectly($r)
            && $r['param']['orderNo'] === 'ORD-1-1' && $r['param']['orderType'] === '100'
            && $r['param']['serviceInfo']['logisticsProductCode'] === 'LP21017503'
            && $r['param']['serviceInfo']['deliveryRequirements'] === 'FRAGILE - GLASS'
            && $r['param']['packageInfo']['paymentMethod'] === 'Cash'
            && $r['param']['packageInfo']['collectingMoney'] == 475
            && $r['param']['packageInfo']['codCurrency'] === 'EGP'
            && $r['param']['packageInfo']['clientDeclaredValue'] == 400
            && $r['param']['packageInfo']['grossWeight'] === 1.5
            && $r['param']['packageInfo']['totalVolume'] == 6000
            && $r['param']['consigneeInfo']['country'] === 'EGY'
            && $r['param']['consigneeInfo']['province'] === 'Damietta'
            && $r['param']['consigneeInfo']['contacts'] === 'ليلى'
            && $r['param']['senderInfo']['contacts'] === 'Home Hub');
    }

    public function test_the_label_is_the_base64_awb_imile_reprints(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/client/order/reprintOrder' => Http::response(['code' => '200', 'message' => 'success', 'traceId' => 't', 'data' => ['expressNo' => '6081624415713', 'imileAwb' => base64_encode('%PDF-1.5 label')], 'timeZone' => '8'])]);

        $label = $this->imile()->getLabel('6081624415713', 'ORD-1-1');

        $this->assertSame('%PDF-1.5 label', $label->contents);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/client/order/reprintOrder') && $r['param'] === ['orderCode' => '6081624415713']);
    }

    public function test_tracking_reads_the_latest_status_by_waybill_number(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/client/track/getOne' => Http::response(['code' => '200', 'message' => 'success', 'traceId' => '', 'data' => [
            'billNo' => '6082824250179', 'orderType' => '100', 'orderNo' => 'ORD-1-1', 'oldOrderNo' => '',
            'latestStatus' => 'SubmitOrder', 'latestStatusTime' => '2024-08-27 16:27:57', 'latestSite' => null, 'locusType' => 'submitted',
            'locus' => [['latestStatus' => 'SubmitOrder', 'latestStatusTime' => '2024-08-27 16:27:57', 'latestSite' => null, 'locusDetailed' => 'Order Submited.', 'locusType' => 'submitted', 'timeZone' => 'GMT-06:00']],
            'latestLocus' => 'Order Submitted.', 'timeZone' => 'GMT-06:00',
        ], 'timeZone' => '+4'])]);

        $update = $this->imile()->track('6082824250179', 'ORD-1-1');

        $this->assertSame(['SubmitOrder', TrackingStatus::Created, 'Order Submitted.'], [$update->carrierStatus, $update->status, $update->note]);
        $this->assertSame('2024-08-27T22:27:57+00:00', $update->occurredAt?->utc()->toIso8601String());
        $this->assertSame(TrackingStatus::Returning, ImileProvider::mapStatus('ReturnArrive'));
        $this->assertSame(TrackingStatus::Unknown, ImileProvider::mapStatus('SomethingElse'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/client/track/getOne') && $r['param'] === ['orderType' => '1', 'language' => '2', 'orderNo' => '6082824250179']);
    }

    public function test_cancelling_names_our_order_and_the_waybill(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/client/order/deleteOrder' => Http::response(['code' => '200', 'message' => 'success', 'traceId' => 't', 'timeZone' => '+8'])]);

        $this->imile()->cancel('6060922379623', 'ORD-1-1');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/client/order/deleteOrder') && $r['param'] === ['orderCode' => 'ORD-1-1', 'waybillNo' => '6060922379623']);
    }

    public function test_imiles_refusal_code_reaches_the_admin_with_its_message_and_is_not_retried(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/client/order/v2/createOrder' => Http::response(['code' => '30001', 'message' => 'Duplicate customer order number', 'traceId' => 't', 'timeZone' => '+8'])]);

        try {
            $this->imile()->createShipment($this->request());
            $this->fail('A refused order must throw.');
        } catch (CarrierException $e) {
            $this->assertSame([false, 'carrier_refused'], [$e->transient, $e->errorCode]);
            $this->assertStringContainsString('Duplicate customer order number', $e->getMessage());
        }
    }

    public function test_a_busy_code_is_transient(): void
    {
        $this->fakeToken();
        Http::fake([self::API.'/client/track/getOne' => Http::response(['code' => '501', 'message' => 'Server is busy', 'traceId' => 't'])]);

        try {
            $this->imile()->track('6082824250179', null);
            $this->fail('A busy iMile must throw.');
        } catch (CarrierException $e) {
            $this->assertTrue($e->transient);
        }
    }

    public function test_no_webhook_is_accepted(): void
    {
        $this->assertFalse($this->imile()->verifyWebhook(\Illuminate\Http\Request::create('/', 'POST')));
    }

    private function signedCorrectly(Request $request): bool
    {
        $envelope = json_decode($request->body(), true);
        $param = json_encode($envelope['param'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $envelope['sign'] === ImileProvider::signature($envelope, $param, self::SECRET)
            && str_contains($request->body(), '"param":'.$param.'}');
    }

    private function fakeToken(): void
    {
        Http::fake([self::API.'/auth/accessToken/grant' => Http::response(['code' => '200', 'message' => 'success', 'traceId' => 't', 'timeZone' => '+4', 'data' => ['accessToken' => 'tok-1', 'expiresIn' => 7200]])]);
    }

    private function imile(): ShippingProvider
    {
        return app(CarrierManager::class)->carrier(Carrier::Imile);
    }

    private function request(): ShipmentRequest
    {
        return new ShipmentRequest(
            reference: 'ORD-1-1', receiverName: 'ليلى', receiverPhone: '01000000000', receiverSecondPhone: null, receiverEmail: null,
            addressLine: '12 Nile St', building: null, floor: null, apartment: null, area: null, city: 'Damietta', governorate: 'damietta',
            latitude: null, longitude: null, description: '2 × Vase', pieces: 2,
            cashOnDelivery: Money::of(47500, 'EGP'), declaredValue: Money::of(40000, 'EGP'), fragile: true, insure: true,
            waybillNote: 'FRAGILE - GLASS', weightGrams: 1500,
        );
    }
}
